<?php

namespace App\Models;

use App\Models\Concerns\ResolvesByIdOrNumber;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PengajuanSpj extends Model
{
    use HasFactory;
    use ResolvesByIdOrNumber;

    protected static function numberColumn(): string
    {
        return 'nomor_bundel';
    }

    protected $table = 'pengajuan_spj';

    protected $fillable = [
        'nomor_bundel',
        'unit_kerja_id',
        'user_id',
        'jenis_bundel',
        'tahun_anggaran',
        'bulan_periode',
        'total_bruto',
        'total_pajak',
        'total_neto',
        'status_bundel',
        'ppk_skpd_id',
        'nomor_spp_sipd',
        'nomor_sp2d_sipd',
        'tanggal_sp2d',
        'checklist_bagian_a',
    ];

    protected function casts(): array
    {
        return [
            'tahun_anggaran' => 'integer',
            'bulan_periode' => 'integer',
            'total_bruto' => 'decimal:2',
            'total_pajak' => 'decimal:2',
            'total_neto' => 'decimal:2',
            'tanggal_sp2d' => 'date:Y-m-d',
            'checklist_bagian_a' => 'array',
        ];
    }

    public function unitKerja(): BelongsTo
    {
        return $this->belongsTo(UnitKerja::class, 'unit_kerja_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function ppk(): BelongsTo
    {
        return $this->belongsTo(User::class, 'ppk_skpd_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PengajuanSpjItem::class, 'pengajuan_spj_id');
    }

    public function activeItems(): HasMany
    {
        return $this->hasMany(PengajuanSpjItem::class, 'pengajuan_spj_id')->where('status_item', 'AKTIF');
    }

    public function dokumen(): HasMany
    {
        return $this->hasMany(PengajuanSpjDokumen::class, 'pengajuan_spj_id');
    }

    /**
     * Menghitung ulang total nominal kuitansi aktif di dalam bundel ini.
     */
    public function recalculateTotals(): void
    {
        $this->load(['activeItems.kuitansi']);

        $totalBrutoCents = 0;
        $totalPajakCents = 0;
        $totalNetoCents = 0;

        foreach ($this->activeItems as $item) {
            if ($item->kuitansi) {
                $totalBrutoCents += (int) round((float) $item->kuitansi->nominal_bruto * 100);
                $totalPajakCents += (int) round((float) $item->kuitansi->total_pajak * 100);
                $totalNetoCents += (int) round((float) $item->kuitansi->nominal_neto * 100);
            }
        }

        $this->update([
            'total_bruto' => $totalBrutoCents / 100,
            'total_pajak' => $totalPajakCents / 100,
            'total_neto' => $totalNetoCents / 100,
        ]);
    }
}
