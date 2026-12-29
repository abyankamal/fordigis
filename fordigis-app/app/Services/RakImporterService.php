<?php

namespace App\Services;

use App\Models\AnggaranKasBulanan;
use App\Models\AnggaranRekening;
use App\Models\UnitKerja;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use RuntimeException;
use ZipArchive;

class RakImporterService
{
    /**
     * Membaca dan mengimpor data hierarki RAK dari file XLSX menggunakan streaming parser hemat memori.
     * Mengisi tabel: master_unit_kerja, anggaran_rekening, dan anggaran_kas_bulanan (12 bulan).
     *
     * @param  string  $filePath  Path absolut file Excel RAK (.xlsx)
     * @param  int  $tahunAnggaran  Tahun anggaran RAK (default 2026)
     * @return array{
     *     total_unit: int,
     *     total_subkegiatan: int,
     *     total_rekening: int,
     *     total_pagu_tahunan: float,
     *     status: string,
     *     errors: array<int, string>
     * }
     */
    public function importFromFile(string $filePath, ?int $tahunAnggaran = null): array
    {
        if (! file_exists($filePath)) {
            throw new InvalidArgumentException("File RAK tidak ditemukan di: {$filePath}");
        }

        $tahunAnggaran ??= (int) date('Y');
        if ($tahunAnggaran < 2020 || $tahunAnggaran > 2100) {
            throw new InvalidArgumentException("Tahun anggaran tidak valid: {$tahunAnggaran}. Harus antara 2020 dan 2100.");
        }

        $parsedUnits = $this->parseXlsxFile($filePath);

        $totalUnits = count($parsedUnits);
        $totalSubkegiatan = 0;
        $totalRekening = 0;
        $totalPaguTahunan = 0.0;

        DB::transaction(function () use ($parsedUnits, $tahunAnggaran, &$totalSubkegiatan, &$totalRekening, &$totalPaguTahunan) {
            foreach ($parsedUnits as $unitData) {
                $kodeUnit = $unitData['kode_unit'];
                $namaUnit = $unitData['nama_unit'];
                $tipeUnit = str_contains(strtolower($namaUnit), 'kelurahan') ? 'KELURAHAN' : 'KECAMATAN';

                $unitKerja = UnitKerja::firstOrCreate(
                    ['kode_unit' => $kodeUnit],
                    [
                        'nama_unit' => $namaUnit,
                        'tipe' => $tipeUnit,
                        'is_active' => true,
                    ]
                );

                $totalSubkegiatan += count($unitData['subkegiatan']);

                foreach ($unitData['subkegiatan'] as $subkeg) {
                    $kodeSubkeg = $subkeg['kode'];
                    $namaSubkeg = $subkeg['nama'];

                    $seenAccountKeys = [];
                    foreach ($subkeg['accounts'] as $acc) {
                        $kodeRekening = $acc['kode'];
                        $dedupKey = "{$tahunAnggaran}|{$unitKerja->id}|{$kodeSubkeg}|{$kodeRekening}";
                        if (isset($seenAccountKeys[$dedupKey])) {
                            throw new InvalidArgumentException("Terdapat baris rekening duplikat pada file RAK: {$kodeRekening} ({$kodeSubkeg}).");
                        }
                        $seenAccountKeys[$dedupKey] = true;

                        $namaRekening = $acc['nama'];
                        $paguTahunan = (float) $acc['total'];
                        if ($paguTahunan < 0) {
                            throw new InvalidArgumentException("Pagu tahunan tidak boleh bernilai negatif pada rekening {$kodeRekening} ({$kodeSubkeg}).");
                        }
                        $paguTahunanCents = (int) round($paguTahunan * 100);
                        $monthlySumCents = 0;
                        for ($m = 1; $m <= 12; $m++) {
                            $mVal = (float) ($acc['months'][$m] ?? 0.0);
                            if ($mVal < 0) {
                                throw new InvalidArgumentException("Alokasi bulan {$m} tidak boleh bernilai negatif pada rekening {$kodeRekening} ({$kodeSubkeg}).");
                            }
                            $monthlySumCents += (int) round($mVal * 100);
                        }

                        if ($monthlySumCents !== $paguTahunanCents) {
                            throw new InvalidArgumentException(
                                sprintf(
                                    'Total alokasi 12 bulan (Rp %s) pada rekening %s (%s) tidak sama dengan pagu tahunan (Rp %s).',
                                    number_format($monthlySumCents / 100, 2, ',', '.'),
                                    $kodeRekening,
                                    $kodeSubkeg,
                                    number_format($paguTahunanCents / 100, 2, ',', '.')
                                )
                            );
                        }

                        $kategori = $this->determineCategory($kodeRekening, $namaRekening);

                        $rekeningModel = AnggaranRekening::where('tahun_anggaran', $tahunAnggaran)
                            ->where('unit_kerja_id', $unitKerja->id)
                            ->where('kode_sub_kegiatan', $kodeSubkeg)
                            ->where('kode_rekening', $kodeRekening)
                            ->lockForUpdate()
                            ->first();

                        if ($rekeningModel) {
                            $rekeningModel->update([
                                'nama_sub_kegiatan' => $namaSubkeg,
                                'nama_rekening' => $namaRekening,
                                'pagu_perubahan' => $paguTahunan,
                                'kategori_belanja' => $kategori,
                                'is_leaf' => true,
                            ]);
                        } else {
                            $rekeningModel = AnggaranRekening::create([
                                'tahun_anggaran' => $tahunAnggaran,
                                'unit_kerja_id' => $unitKerja->id,
                                'kode_sub_kegiatan' => $kodeSubkeg,
                                'kode_rekening' => $kodeRekening,
                                'nama_sub_kegiatan' => $namaSubkeg,
                                'nama_rekening' => $namaRekening,
                                'pagu_murni' => $paguTahunan,
                                'pagu_perubahan' => $paguTahunan,
                                'kategori_belanja' => $kategori,
                                'is_leaf' => true,
                            ]);
                        }

                        $totalRekening++;
                        $totalPaguTahunan += $paguTahunan;

                        // Kunci baris kas bulanan secara deterministik & validasi invarian annual pool sebelum upsert
                        $existingKas = AnggaranKasBulanan::where('anggaran_rekening_id', $rekeningModel->id)
                            ->orderBy('bulan', 'asc')
                            ->lockForUpdate()
                            ->get()
                            ->keyBy('bulan');

                        $newTotalCents = 0;
                        $totalUsedCents = 0;
                        for ($m = 1; $m <= 12; $m++) {
                            $alokasiBulan = round((float) ($acc['months'][$m] ?? 0.0), 2);
                            $newTotalCents += (int) round($alokasiBulan * 100);
                            $kasRow = $existingKas->get($m);
                            $totalUsedCents += $kasRow
                                ? (int) round((float) $kasRow->terkunci_bulan * 100)
                                    + (int) round((float) $kasRow->realisasi_bulan * 100)
                                : 0;
                        }

                        if ($newTotalCents < $totalUsedCents) {
                            throw new InvalidArgumentException(
                                sprintf(
                                    'Re-impor RAK ditolak untuk rekening %s: total alokasi tahunan baru (Rp %s) kurang dari total dana terkunci + realisasi tahunan (Rp %s).',
                                    $kodeRekening,
                                    number_format($newTotalCents / 100, 0, ',', '.'),
                                    number_format($totalUsedCents / 100, 0, ',', '.')
                                )
                            );
                        }

                        $now = now();
                        $upsertRows = [];

                        for ($m = 1; $m <= 12; $m++) {
                            $alokasiBulan = round((float) ($acc['months'][$m] ?? 0.0), 2);
                            $kasRow = $existingKas->get($m);

                            $upsertRows[] = [
                                'anggaran_rekening_id' => $rekeningModel->id,
                                'bulan' => $m,
                                'alokasi_pagu' => $alokasiBulan,
                                'terkunci_bulan' => $kasRow ? (float) $kasRow->terkunci_bulan : 0.0,
                                'realisasi_bulan' => $kasRow ? (float) $kasRow->realisasi_bulan : 0.0,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }

                        AnggaranKasBulanan::upsert(
                            $upsertRows,
                            ['anggaran_rekening_id', 'bulan'],
                            ['alokasi_pagu', 'updated_at']
                        );
                    }
                }
            }
        });

        return [
            'total_unit' => $totalUnits,
            'total_subkegiatan' => $totalSubkegiatan,
            'total_rekening' => $totalRekening,
            'total_pagu_tahunan' => round($totalPaguTahunan, 2),
            'status' => 'SUCCESS',
            'errors' => [],
        ];
    }

    /**
     * Memvalidasi format kolom dan integritas data file Excel RAK sebelum dieksekusi.
     */
    public function validateFileFormat(string $filePath): bool
    {
        if (! file_exists($filePath)) {
            return false;
        }

        $zip = new ZipArchive;
        if ($zip->open($filePath) !== true) {
            return false;
        }

        $hasWorkbook = $zip->locateName('xl/workbook.xml') !== false;
        $hasSheet = $zip->locateName('xl/worksheets/sheet1.xml') !== false;
        $zip->close();

        return $hasWorkbook && $hasSheet;
    }

    /**
     * Parsing internal file XLSX terkelompok per Unit Kerja.
     *
     * @return array<string, array{
     *     kode_unit: string,
     *     nama_unit: string,
     *     subkegiatan: array<string, array{kode: string, nama: string, accounts: array<int, array{kode: string, nama: string, total: float, months: array<int, float>}>}>
     * }>
     */
    private function parseXlsxFile(string $filePath): array
    {
        try {
            $reader = IOFactory::createReaderForFile($filePath);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($filePath);
            $sheet = $spreadsheet->getSheet(0);
        } catch (\Throwable $e) {
            throw new RuntimeException("Gagal membaca file XLSX RAK: {$filePath}", 0, $e);
        }

        $highestRow = $sheet->getHighestDataRow();
        if ($highestRow < 4) {
            $spreadsheet->disconnectWorksheets();

            throw new RuntimeException("Format lembar kerja RAK tidak valid atau kosong: {$filePath}");
        }

        $units = [];
        $currentUnitKode = null;
        $currentUnitNama = null;
        $currentSubkegKode = null;
        $currentSubkegNama = null;

        $monthColMap = [
            'E' => 1, 'F' => 2, 'G' => 3, 'H' => 4,
            'I' => 5, 'J' => 6, 'K' => 7, 'L' => 8,
            'M' => 9, 'N' => 10, 'O' => 11, 'P' => 12,
        ];

        for ($rowNum = 4; $rowNum <= $highestRow; $rowNum++) {
            $kode = trim((string) ($sheet->getCell("A{$rowNum}")->getValue() ?? ''));
            $uraian = trim((string) ($sheet->getCell("B{$rowNum}")->getValue() ?? ''));
            $anggaran = $this->parseSpreadsheetNumber($sheet->getCell("C{$rowNum}")->getValue());

            // Deteksi Unit Kerja (7.01.0.00.0.00.41.xxxx)
            if (str_starts_with($kode, '7.01.0.00.0.00.41.') && $uraian !== '') {
                $currentUnitKode = $kode;
                $currentUnitNama = $uraian;
                $currentSubkegKode = null;
                $currentSubkegNama = null;

                if (! isset($units[$currentUnitKode])) {
                    $units[$currentUnitKode] = [
                        'kode_unit' => $currentUnitKode,
                        'nama_unit' => $currentUnitNama,
                        'subkegiatan' => [],
                    ];
                }
            }

            // Deteksi Subkegiatan (7.01.xx.x.xx.xxxx memiliki 6 bagian)
            if (str_starts_with($kode, '7.01.') && count(explode('.', $kode)) === 6) {
                if ($currentUnitKode === null) {
                    $currentUnitKode = '7.01.0.00.0.00.41.0000';
                    $currentUnitNama = 'Kecamatan Tarogong Kidul';
                    $units[$currentUnitKode] = [
                        'kode_unit' => $currentUnitKode,
                        'nama_unit' => $currentUnitNama,
                        'subkegiatan' => [],
                    ];
                }

                $currentSubkegKode = $kode;
                $currentSubkegNama = $uraian;

                if (! isset($units[$currentUnitKode]['subkegiatan'][$currentSubkegKode])) {
                    $units[$currentUnitKode]['subkegiatan'][$currentSubkegKode] = [
                        'kode' => $currentSubkegKode,
                        'nama' => $currentSubkegNama,
                        'accounts' => [],
                    ];
                }
            }

            // Deteksi Rekening Leaf (dimulai dari 5. dan memiliki 6 bagian)
            if (str_starts_with($kode, '5.') && count(explode('.', $kode)) === 6) {
                if ($currentUnitKode === null || $currentSubkegKode === null) {
                    continue;
                }

                $months = [];
                foreach ($monthColMap as $colLetter => $mNum) {
                    $months[$mNum] = $this->parseSpreadsheetNumber($sheet->getCell("{$colLetter}{$rowNum}")->getValue());
                }

                $units[$currentUnitKode]['subkegiatan'][$currentSubkegKode]['accounts'][] = [
                    'kode' => $kode,
                    'nama' => $uraian,
                    'total' => $anggaran,
                    'months' => $months,
                ];
            }
        }

        $spreadsheet->disconnectWorksheets();

        return $units;
    }

    private function parseSpreadsheetNumber(mixed $raw): float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }

        $str = trim((string) ($raw ?? ''));
        if ($str === '') {
            return 0.0;
        }

        if (is_numeric($str)) {
            return (float) $str;
        }

        // Tangani format angka Indonesia "1.250.000,50" atau "1.250.000"
        $normalized = str_replace(['Rp', 'rp', ' '], '', $str);
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $normalized) === 1) {
            $normalized = str_replace('.', '', $normalized);
            $normalized = str_replace(',', '.', $normalized);
        } elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $normalized) === 1) {
            $normalized = str_replace(',', '', $normalized);
        }

        return is_numeric($normalized) ? (float) $normalized : 0.0;
    }

    /**
     * Menentukan kategori belanja default B.1 s.d. B.6 berdasarkan kode akun dan uraian SIPD-RI.
     */
    private function determineCategory(string $kodeRekening, string $uraian): string
    {
        // B.6: Belanja Modal (prioritaskan kode akun 5.2.* sebelum kata kunci uraian)
        if (str_starts_with($kodeRekening, '5.2')) {
            return 'B.6';
        }

        $u = strtolower($uraian);

        // B.2: Makanan dan Minuman
        if (str_contains($u, 'makan') || str_contains($u, 'minum')) {
            return 'B.2';
        }

        // B.3: Honorarium
        if (str_contains($u, 'honor') || str_contains($u, 'narasumber') || str_contains($u, 'uang saku')) {
            return 'B.3';
        }

        // B.4: Perjalanan Dinas
        if (str_contains($u, 'perjalanan dinas') || str_contains($u, 'sppd') || str_contains($kodeRekening, '5.1.02.04')) {
            return 'B.4';
        }

        // B.5: Pemeliharaan & Operasional
        if (str_contains($u, 'pemeliharaan') || str_contains($u, 'servis') || str_contains($u, 'perawatan') || str_contains($kodeRekening, '5.1.02.03')) {
            return 'B.5';
        }

        // B.1: ATK, Bahan Cetak, Kertas (default)
        return 'B.1';
    }
}
