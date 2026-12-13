<?php

namespace App\Services\Concerns;

trait FormatsSpreadsheetExport
{
    /**
     * Mencegah Formula Injection di Excel/CSV dengan tetap mempertahankan placeholder '-'.
     */
    private function sanitizeSpreadsheetCell(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if ($str !== '' && $str !== '-' && preg_match('/^[\s]*[=+\-@]|^[\t\r\n]/', $str) === 1) {
            return "'".$str;
        }

        return $str;
    }

    /**
     * Merangkum filter aktif menjadi teks informatif untuk header laporan.
     *
     * @param  array<string, mixed>  $filters
     */
    private function formatFilterSummary(array $filters, bool $includeKodeRekening = false): string
    {
        $parts = [];
        $parts[] = 'Sub Kegiatan: '.(! empty($filters['kode_sub_kegiatan']) ? $filters['kode_sub_kegiatan'] : 'Semua');

        if ($includeKodeRekening) {
            $parts[] = 'Kode Rekening: '.(! empty($filters['kode_rekening']) ? $filters['kode_rekening'] : 'Semua');
        }

        $dari = $filters['tanggal_dari'] ?? null;
        $sampai = $filters['tanggal_sampai'] ?? null;
        if ($dari && $sampai) {
            $parts[] = "Periode: {$dari} s.d. {$sampai}";
        } elseif ($dari) {
            $parts[] = "Periode: >= {$dari}";
        } elseif ($sampai) {
            $parts[] = "Periode: <= {$sampai}";
        } else {
            $parts[] = 'Periode: Semua';
        }

        $parts[] = 'Status: '.(! empty($filters['status']) ? $filters['status'] : 'Semua');

        return implode(' | ', $parts);
    }
}
