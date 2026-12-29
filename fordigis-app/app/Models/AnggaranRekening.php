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
        'tahun_anggaran',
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
            'tahun_anggaran' => 'integer',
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
    public static function normalizeKategoriBelanja(?string $kategori, bool $longFormat = false, bool $defaultToB1 = true): string
    {
        $upper = strtoupper(trim((string) $kategori));

        $short = match (true) {
            preg_match('/^B\.?1(?:_|$)/', $upper) === 1 => 'B.1',
            preg_match('/^B\.?2(?:_|$)/', $upper) === 1 => 'B.2',
            preg_match('/^B\.?3(?:_|$)/', $upper) === 1 => 'B.3',
            preg_match('/^B\.?4(?:_|$)/', $upper) === 1 => 'B.4',
            preg_match('/^B\.?5(?:_|$)/', $upper) === 1 => 'B.5',
            preg_match('/^B\.?6(?:_|$)/', $upper) === 1 => 'B.6',
            default => $upper !== '' ? $upper : ($defaultToB1 ? 'B.1' : ''),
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
