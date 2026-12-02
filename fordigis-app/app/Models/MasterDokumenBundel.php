<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MasterDokumenBundel extends Model
{
    public const JENIS_BUNDEL_LIST = ['SPP_GU', 'SPP_TU', 'SPP_LS', 'LPJ_BPP'];

    protected $table = 'master_dokumen_bundel';

    protected $fillable = [
        'jenis_bundel',
        'kode_dokumen',
        'nama_dokumen',
        'is_required',
        'is_active',
        'urutan',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'is_required' => 'boolean',
            'is_active' => 'boolean',
            'urutan' => 'integer',
        ];
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeForJenisBundel(Builder $query, string $jenisBundel): Builder
    {
        return $query->where('jenis_bundel', $jenisBundel)
            ->orderBy('urutan')
            ->orderBy('id');
    }
}
