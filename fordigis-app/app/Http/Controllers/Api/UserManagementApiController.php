<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AnggaranAuditLog;
use App\Models\AnggaranRekening;
use App\Models\Kuitansi;
use App\Models\KuitansiPajak;
use App\Models\KuitansiRiwayat;
use App\Models\KuitansiVerifikasiChecklist;
use App\Models\MasterDokumenBundel;
use App\Models\PengajuanSpj;
use App\Models\PengajuanSpjDokumen;
use App\Models\PengaturanKepatuhan;
use App\Models\PptkSubkegiatanAssignment;
use App\Models\SppdAssignment;
use App\Models\UnitKerja;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserManagementApiController extends Controller
{
    /**
     * Menampilkan daftar seluruh pengguna beserta unit kerja dan penugasan PPTK.
     */
    public function index(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureSkpdAdmin($request)) {
            return $forbidden;
        }

        $query = User::with(['unitKerja', 'pptkSubkegiatanAssignments']);

        if ($request->filled('q')) {
            $keyword = '%'.$request->q.'%';
            $query->where(function ($q) use ($keyword) {
                $likeOperator = $q->getConnection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
                $q->where('name', $likeOperator, $keyword)
                    ->orWhere('username', $likeOperator, $keyword)
                    ->orWhere('email', $likeOperator, $keyword)
                    ->orWhere('nip', $likeOperator, $keyword)
                    ->orWhere('jabatan', $likeOperator, $keyword);
            });
        }

        if ($request->filled('unit_kerja_id')) {
            $unitId = filter_var($request->input('unit_kerja_id'), FILTER_VALIDATE_INT);
            $unitId !== false
                ? $query->where('unit_kerja_id', $unitId)
                : $query->whereRaw('1 = 0');
        }

        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }

        $users = $query->orderBy('name', 'asc')->get();

        return response()->json([
            'success' => true,
            'data' => $users,
        ]);
    }

    /**
     * Mengambil daftar opsi subkegiatan untuk penugasan PPTK berdasarkan unit kerja.
     */
    public function subActivitiesOptions(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureSkpdAdmin($request)) {
            return $forbidden;
        }

        $query = AnggaranRekening::select('unit_kerja_id', 'kode_sub_kegiatan', 'nama_sub_kegiatan')
            ->distinct();

        if ($request->filled('unit_kerja_id')) {
            $unitId = filter_var($request->input('unit_kerja_id'), FILTER_VALIDATE_INT);
            $unitId !== false
                ? $query->where('unit_kerja_id', $unitId)
                : $query->whereRaw('1 = 0');
        }

        $items = $query->orderBy('kode_sub_kegiatan')->get();

        return response()->json([
            'success' => true,
            'data' => $items,
        ]);
    }

    /**
     * Menyimpan pengguna baru dan penugasan subkegiatan jika peran PPTK.
     */
    public function store(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureSkpdAdmin($request)) {
            return $forbidden;
        }

        if ($request->has('username')) {
            $request->merge(['username' => strtolower(trim((string) $request->input('username')))]);
        }

        $rawUnitId = filter_var($request->input('unit_kerja_id'), FILTER_VALIDATE_INT);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'username' => ['required', 'string', 'max:60', 'regex:/^[a-zA-Z0-9._-]+$/', 'unique:users,username'],
            'email' => 'nullable|email|max:255|unique:users,email',
            'password' => 'required|string|min:8',
            'role' => ['required', 'string', Rule::in(['BPP', 'BP', 'PPTK_KEC', 'PPTK_KEL', 'VERIFIKATOR', 'LURAH', 'KPA', 'INSPEKTORAT', 'SEKMAT'])],
            'unit_kerja_id' => ['bail', 'required', 'integer', Rule::exists('master_unit_kerja', 'id')->where('is_active', true)],
            'nip' => 'nullable|string|max:50',
            'jabatan' => 'nullable|string|max:100',
            'sub_kegiatan_codes' => 'nullable|array',
            'sub_kegiatan_codes.*' => [
                'string',
                Rule::exists('anggaran_rekening', 'kode_sub_kegiatan')
                    ->where('unit_kerja_id', $rawUnitId !== false ? $rawUnitId : -1),
            ],
        ]);

        $this->validateRoleUnitCompatibility($validated['role'], (int) $validated['unit_kerja_id']);
        $hasSubKegiatanCodes = $request->exists('sub_kegiatan_codes');
        $subKegiatanCodes = array_values(array_unique($validated['sub_kegiatan_codes'] ?? []));

        return DB::transaction(function () use ($validated, $subKegiatanCodes) {
            $user = User::create([
                'name' => $validated['name'],
                'username' => $validated['username'],
                'email' => $validated['email'] ?? null,
                'password' => Hash::make($validated['password']),
                'role' => $validated['role'],
                'unit_kerja_id' => $validated['unit_kerja_id'],
                'nip' => $validated['nip'] ?? null,
                'jabatan' => $validated['jabatan'] ?? null,
            ]);

            if ($user->isPptkRole() && ! empty($subKegiatanCodes)) {
                foreach ($subKegiatanCodes as $code) {
                    PptkSubkegiatanAssignment::create([
                        'user_id' => $user->id,
                        'unit_kerja_id' => $user->unit_kerja_id,
                        'kode_sub_kegiatan' => $code,
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Pengguna baru berhasil ditambahkan.',
                'data' => $user->load(['unitKerja', 'pptkSubkegiatanAssignments']),
            ], 201);
        });
    }

    /**
     * Memperbarui data pengguna dan sinkronisasi penugasan PPTK.
     */
    public function update(Request $request, int|string $id): JsonResponse
    {
        if ($forbidden = $this->ensureSkpdAdmin($request)) {
            return $forbidden;
        }

        $user = User::findOrFail($id);

        if ($request->has('username')) {
            $request->merge(['username' => strtolower(trim((string) $request->input('username')))]);
        }

        $rawUnitId = filter_var($request->input('unit_kerja_id'), FILTER_VALIDATE_INT);
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'username' => ['required', 'string', 'max:60', 'regex:/^[a-zA-Z0-9._-]+$/', Rule::unique('users', 'username')->ignore($user->id)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique('users', 'email')->ignore($user->id)],
            'password' => 'nullable|string|min:8',
            'role' => ['required', 'string', Rule::in(['BPP', 'BP', 'PPTK_KEC', 'PPTK_KEL', 'VERIFIKATOR', 'LURAH', 'KPA', 'INSPEKTORAT', 'SEKMAT'])],
            'unit_kerja_id' => ['bail', 'required', 'integer', Rule::exists('master_unit_kerja', 'id')->where('is_active', true)],
            'nip' => 'nullable|string|max:50',
            'jabatan' => 'nullable|string|max:100',
            'sub_kegiatan_codes' => 'nullable|array',
            'sub_kegiatan_codes.*' => [
                'string',
                Rule::exists('anggaran_rekening', 'kode_sub_kegiatan')
                    ->where('unit_kerja_id', $rawUnitId !== false ? $rawUnitId : -1),
            ],
        ]);

        $this->validateRoleUnitCompatibility($validated['role'], (int) $validated['unit_kerja_id']);
        $hasSubKegiatanCodes = $request->exists('sub_kegiatan_codes');
        $subKegiatanCodes = array_values(array_unique($validated['sub_kegiatan_codes'] ?? []));

        if ($user->id === $request->user()->id
            && ($validated['role'] !== $user->role || (int) $validated['unit_kerja_id'] !== (int) $user->unit_kerja_id)
        ) {
            return response()->json([
                'success' => false,
                'error' => [
                    'message' => 'Anda tidak dapat mengubah peran atau unit kerja akun Anda sendiri.',
                ],
            ], 422);
        }

        return DB::transaction(function () use ($user, $validated, $subKegiatanCodes, $hasSubKegiatanCodes) {
            [$lockedUser, $remainingAdmins] = $this->lockTargetAndAdmins((int) $user->id);

            if ($lockedUser->isVerifierSkpdRole() && ! in_array($validated['role'], ['VERIFIKATOR', 'SEKMAT'], true) && $remainingAdmins === 0) {
                return response()->json([
                    'success' => false,
                    'error' => [
                        'message' => 'Tidak dapat menurunkan peran administrator terakhir (VERIFIKATOR/SEKMAT).',
                    ],
                ], 422);
            }

            $unitChanged = (int) $validated['unit_kerja_id'] !== (int) $lockedUser->unit_kerja_id;
            $shouldInvalidateSessions = ! empty($validated['password'])
                || $validated['role'] !== $lockedUser->role
                || $unitChanged;

            $updateData = [
                'name' => $validated['name'],
                'username' => $validated['username'],
                'email' => $validated['email'] ?? null,
                'role' => $validated['role'],
                'unit_kerja_id' => $validated['unit_kerja_id'],
                'nip' => $validated['nip'] ?? null,
                'jabatan' => $validated['jabatan'] ?? null,
            ];

            if (! empty($validated['password'])) {
                $updateData['password'] = Hash::make($validated['password']);
            }

            $lockedUser->update($updateData);

            if ($shouldInvalidateSessions) {
                $lockedUser->forceFill(['remember_token' => Str::random(60)])->save();
                DB::table('sessions')->where('user_id', $lockedUser->id)->delete();
            }

            if ($lockedUser->isPptkRole()) {
                if ($hasSubKegiatanCodes || $unitChanged) {
                    PptkSubkegiatanAssignment::where('user_id', $lockedUser->id)->delete();

                    if (! empty($subKegiatanCodes)) {
                        foreach ($subKegiatanCodes as $code) {
                            PptkSubkegiatanAssignment::create([
                                'user_id' => $lockedUser->id,
                                'unit_kerja_id' => $lockedUser->unit_kerja_id,
                                'kode_sub_kegiatan' => $code,
                            ]);
                        }
                    }
                }
            } else {
                PptkSubkegiatanAssignment::where('user_id', $lockedUser->id)->delete();
            }

            return response()->json([
                'success' => true,
                'message' => 'Data pengguna berhasil diperbarui.',
                'data' => $lockedUser->load(['unitKerja', 'pptkSubkegiatanAssignments']),
            ]);
        });
    }

    /**
     * Menghapus pengguna dengan proteksi jejak audit BPK & integritas transaksi.
     */
    public function destroy(Request $request, int|string $id): JsonResponse
    {
        if ($forbidden = $this->ensureSkpdAdmin($request)) {
            return $forbidden;
        }

        $user = User::findOrFail($id);

        if ($user->id === $request->user()->id) {
            return response()->json([
                'success' => false,
                'error' => [
                    'message' => 'Anda tidak dapat menghapus akun Anda sendiri.',
                ],
            ], 422);
        }

        $result = DB::transaction(function () use ($user) {
            [$lockedUser, $remainingAdmins] = $this->lockTargetAndAdmins((int) $user->id);

            if ($lockedUser->isVerifierSkpdRole() && $remainingAdmins === 0) {
                return 'LAST_ADMIN';
            }

            $hasTransactions = Kuitansi::where('user_id', $lockedUser->id)
                ->orWhere('pptk_user_id', $lockedUser->id)
                ->orWhere('lurah_user_id', $lockedUser->id)
                ->orWhere('verifikator_id', $lockedUser->id)
                ->exists()
                || PengajuanSpj::where('user_id', $lockedUser->id)
                    ->orWhere('ppk_skpd_id', $lockedUser->id)
                    ->exists()
                || KuitansiRiwayat::where('user_id', $lockedUser->id)->exists()
                || KuitansiVerifikasiChecklist::where('verified_by', $lockedUser->id)->exists()
                || AnggaranAuditLog::where('user_id', $lockedUser->id)->exists()
                || SppdAssignment::where('user_id', $lockedUser->id)->exists()
                || PengajuanSpjDokumen::where('uploaded_by', $lockedUser->id)->exists()
                || KuitansiPajak::where('ntpn_updated_by', $lockedUser->id)->exists()
                || PengaturanKepatuhan::where('updated_by', $lockedUser->id)->exists()
                || MasterDokumenBundel::where('updated_by', $lockedUser->id)->exists();

            if ($hasTransactions) {
                return 'HAS_TRANSACTIONS';
            }

            PptkSubkegiatanAssignment::where('user_id', $lockedUser->id)->delete();
            DB::table('sessions')->where('user_id', $lockedUser->id)->delete();
            $lockedUser->delete();

            return 'DELETED';
        });

        if ($result === 'LAST_ADMIN') {
            return response()->json([
                'success' => false,
                'error' => [
                    'message' => 'Tidak dapat menghapus administrator terakhir (VERIFIKATOR/SEKMAT).',
                ],
            ], 422);
        }

        if ($result !== 'DELETED') {
            return response()->json([
                'success' => false,
                'error' => [
                    'message' => 'Pengguna tidak dapat dihapus karena tercatat dalam jejak audit kuitansi atau anggaran. Anda dapat mengubah perannya jika dinonaktifkan.',
                ],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Pengguna berhasil dihapus.',
        ]);
    }

    /**
     * Menampilkan daftar profil pejabat & kop surat unit kerja untuk sinkronisasi oleh Kecamatan.
     */
    public function unitProfiles(Request $request): JsonResponse
    {
        if ($forbidden = $this->ensureSkpdAdmin($request)) {
            return $forbidden;
        }

        $units = UnitKerja::orderBy('id')->get([
            'id', 'kode_unit', 'nama_unit', 'tipe',
            'pejabat_nama', 'pejabat_nip', 'pejabat_jabatan',
            'bendahara_nama', 'bendahara_nip',
            'kop_alamat', 'kop_telepon_email', 'kop_kode_pos',
        ]);

        return response()->json([
            'success' => true,
            'data' => $units,
        ]);
    }

    /**
     * Memperbarui nama/NIP pejabat (Lurah/Camat), bendahara (BPP/BP), dan alamat kop unit kerja.
     */
    public function updateUnitProfile(Request $request, int $unitId): JsonResponse
    {
        if ($forbidden = $this->ensureSkpdAdmin($request)) {
            return $forbidden;
        }

        $unit = UnitKerja::findOrFail($unitId);

        $validated = $request->validate([
            'pejabat_nama' => ['nullable', 'string', 'max:150'],
            'pejabat_nip' => ['nullable', 'string', 'max:30'],
            'pejabat_jabatan' => ['nullable', 'string', 'max:150'],
            'bendahara_nama' => ['nullable', 'string', 'max:150'],
            'bendahara_nip' => ['nullable', 'string', 'max:30'],
            'kop_alamat' => ['nullable', 'string', 'max:255'],
            'kop_telepon_email' => ['nullable', 'string', 'max:255'],
            'kop_kode_pos' => ['nullable', 'string', 'max:20'],
        ]);

        $unit->update($validated);

        return response()->json([
            'success' => true,
            'message' => "Profil pejabat & kop {$unit->nama_unit} berhasil diperbarui.",
            'data' => $unit->fresh(),
        ]);
    }

    /**
     * Mengunci target user beserta seluruh administrator SKPD dalam urutan ID deterministik untuk mencegah AB-BA deadlock.
     *
     * @return array{0: User, 1: int}
     */
    private function lockTargetAndAdmins(int $targetUserId): array
    {
        $lockedUsers = User::query()
            ->where(fn ($q) => $q->whereKey($targetUserId)->orWhereIn('role', ['VERIFIKATOR', 'SEKMAT']))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $lockedUser = $lockedUsers->firstWhere('id', $targetUserId);
        if (! $lockedUser instanceof User) {
            abort(404, 'Pengguna tidak ditemukan.');
        }

        $remainingAdmins = $lockedUsers
            ->filter(fn (User $u) => (int) $u->id !== (int) $lockedUser->id && $u->isVerifierSkpdRole())
            ->count();

        return [$lockedUser, $remainingAdmins];
    }

    private function ensureSkpdAdmin(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (! $user || $user->isReadOnlyRole() || $user->isKelurahanScoped() || ! $user->isSkpdWide() || $user->unitKerja?->tipe === 'KELURAHAN' || ! $user->can('user.manage')) {
            return response()->json([
                'success' => false,
                'error' => [
                    'code' => 'FORBIDDEN',
                    'message' => 'Hanya administrator tingkat SKPD yang berwenang mengelola pengguna.',
                ],
            ], 403);
        }

        return null;
    }

    private function validateRoleUnitCompatibility(string $role, int $unitKerjaId): void
    {
        $unit = UnitKerja::findOrFail($unitKerjaId);

        if (in_array($role, ['BP', 'PPTK_KEC', 'VERIFIKATOR', 'KPA', 'INSPEKTORAT', 'SEKMAT'], true) && $unit->tipe !== 'KECAMATAN') {
            throw ValidationException::withMessages([
                'role' => ['Peran BP, PPTK_KEC, VERIFIKATOR, KPA, INSPEKTORAT, atau SEKMAT hanya dapat ditetapkan pada unit kerja tipe KECAMATAN.'],
            ]);
        }

        if (in_array($role, ['BPP', 'PPTK_KEL', 'LURAH'], true) && $unit->tipe !== 'KELURAHAN') {
            throw ValidationException::withMessages([
                'role' => ['Peran BPP, PPTK_KEL, atau LURAH hanya dapat ditetapkan pada unit kerja tipe KELURAHAN.'],
            ]);
        }
    }
}
