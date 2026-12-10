<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AnggaranRekening extends Model
{
    use HasFactory;

    protected $table = 'anggaran_rekening';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'unit_kerja_id',
        'kode_sub_kegiatan',
        'nama_sub_kegiatan',
        'kode_rekening',
        'nama_rekening',
        'pagu_murni',
        'pagu_perubahan',
        'kategori_belanja',
        'is_leaf',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'pagu_murni' => 'decimal:2',
            'pagu_perubahan' => 'decimal:2',
            'is_leaf' => 'boolean',
        ];
    }

    /**
     * Relasi ke unit kerja pemilik rekening anggaran.
     */
    public function unitKerja(): BelongsTo
    {
        return $this->belongsTo(UnitKerja::class, 'unit_kerja_id');
    }

    /**
     * Relasi ke alokasi jadwal kas 12 bulan RAK.
     */
    public function kasBulanan(): HasMany
    {
        return $this->hasMany(AnggaranKasBulanan::class, 'anggaran_rekening_id');
    }

    /**
     * Scope rekening belanja SPPD / perjalanan dinas (B.4 / 5.1.02.04.*).
     */
    public function scopeSppd(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereIn('kategori_belanja', ['B.4', 'B4', 'B4_PERJADIN'])
                ->orWhere('kode_rekening', 'like', '5.1.02.04%');
        });
    }

    /**
     * Normalisasi kode kategori belanja (B.1..B.6) ke format pendek ('B.1') atau panjang ('B1_ATK').
     */
    public static function normalizeKategoriBelanja(?string $kategori, bool $longFormat = false): string
    {
        $upper = strtoupper(trim((string) $kategori));

        $short = match (true) {
            str_starts_with($upper, 'B.1'), str_starts_with($upper, 'B1') => 'B.1',
            str_starts_with($upper, 'B.2'), str_starts_with($upper, 'B2') => 'B.2',
            str_starts_with($upper, 'B.3'), str_starts_with($upper, 'B3') => 'B.3',
            str_starts_with($upper, 'B.4'), str_starts_with($upper, 'B4') => 'B.4',
            str_starts_with($upper, 'B.5'), str_starts_with($upper, 'B5') => 'B.5',
            str_starts_with($upper, 'B.6'), str_starts_with($upper, 'B6') => 'B.6',
            default => $upper !== '' ? $upper : 'B.1',
        };

        if (! $longFormat) {
            return $short;
        }

        return match ($short) {
            'B.1' => 'B1_ATK',
            'B.2' => 'B2_MAMIN',
            'B.3' => 'B3_HONOR',
            'B.4' => 'B4_PERJADIN',
            'B.5' => 'B5_PEMELIHARAAN',
            'B.6' => 'B6_MODAL',
            default => $short,
        };
    }

    /**
     * Scope rekening yang dapat diakses PPTK ber-assignment (termasuk SPPD Kecamatan untuk PPTK Kelurahan).
     *
     * @param  list<string>  $assignedCodes
     */
    public function scopeVisibleToPptk(Builder $query, User $user, array $assignedCodes): Builder
    {
        if ($assignedCodes === []) {
            return $query->whereRaw('1 = 0');
        }

        $user->loadMissing('unitKerja');
        $kecamatanIds = $user->unitKerja?->tipe === 'KELURAHAN'
            ? UnitKerja::where('tipe', 'KECAMATAN')->pluck('id')->all()
            : [];

        return $query->where(function (Builder $q) use ($assignedCodes, $kecamatanIds) {
            $q->whereIn('kode_sub_kegiatan', $assignedCodes);
            if ($kecamatanIds !== []) {
                $q->orWhere(function (Builder $kq) use ($kecamatanIds) {
                    $kq->whereIn('unit_kerja_id', $kecamatanIds)->sppd();
                });
            }
        });
    }
}
