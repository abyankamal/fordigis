<?php

namespace App\Services\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

trait GeneratesSequentialNumber
{
    /**
     * Menghasilkan nomor urut berikutnya yang unik secara berurutan di dalam transaksi.
     *
     * @param  class-string<Model>  $modelClass
     */
    protected function generateSequentialNumber(string $modelClass, string $column, string $prefix): string
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', [$prefix]);
        }

        $prefixLen = strlen($prefix);
        $maxSeq = 0;
        $existingNumbers = $modelClass::query()
            ->where($column, 'like', "{$prefix}%")
            ->pluck($column);

        foreach ($existingNumbers as $nomor) {
            if (is_string($nomor) && str_starts_with($nomor, $prefix)) {
                $suffix = substr($nomor, $prefixLen);
                if (ctype_digit($suffix)) {
                    $maxSeq = max($maxSeq, (int) $suffix);
                }
            }
        }

        $nextSeq = $maxSeq + 1;

        do {
            $candidate = $prefix.str_pad((string) $nextSeq, 4, '0', STR_PAD_LEFT);
            $exists = $modelClass::query()->where($column, $candidate)->exists();
            $nextSeq++;
        } while ($exists);

        return $candidate;
    }

    /**
     * Mendeteksi pelanggaran unique constraint untuk kolom penomoran otomatis maupun file hash.
     */
    protected function isAutoNumberUniqueViolation(QueryException $e, string $column): bool
    {
        $isUniqueCode = in_array((string) $e->getCode(), ['23000', '23505'], true);
        if (! $isUniqueCode) {
            return false;
        }

        $msg = $e->getMessage();
        if (str_contains($msg, $column)) {
            return true;
        }

        return $column === 'uq_rekening_file_hash'
            && str_contains($msg, 'anggaran_rekening_id')
            && str_contains($msg, 'file_hash');
    }
}
