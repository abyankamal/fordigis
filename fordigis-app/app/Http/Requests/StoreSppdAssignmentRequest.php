<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreSppdAssignmentRequest extends FormRequest
{
    public const MAX_DECIMAL_15_2 = '9999999999999.99';

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'unit_kerja_id' => ['nullable', 'integer', 'exists:master_unit_kerja,id'],
            'anggaran_rekening_id' => ['nullable', 'integer', 'exists:anggaran_rekening,id'],
            'nomor_surat_tugas' => ['nullable', 'string', 'max:100'],
            'maksud_perjalanan' => ['required', 'string', 'max:2000'],
            'alat_angkut' => ['nullable', 'string', 'max:150'],
            'tempat_berangkat' => ['required', 'string', 'max:200'],
            'tempat_tujuan' => ['required', 'string', 'max:255'],
            'tanggal_berangkat' => ['required', 'date'],
            'tanggal_kembali' => ['required', 'date', 'after_or_equal:tanggal_berangkat'],
            'pemberi_perintah_nama' => ['nullable', 'string', 'max:200'],
            'pemberi_perintah_nip' => ['nullable', 'string', 'max:30'],
            'pemberi_perintah_jabatan' => ['nullable', 'string', 'max:150'],
            'dikeluarkan_di' => ['nullable', 'string', 'max:100'],
            'tanggal_penetapan' => ['nullable', 'date'],
            'laporan_hasil' => ['nullable', 'string', 'max:5000'],
            'status' => ['nullable', 'string', Rule::in(['DRAFT', 'TERBIT'])],

            'peserta' => ['required', 'array', 'min:1'],
            'peserta.*.pegawai_id' => [
                'required',
                'integer',
                Rule::exists('pegawai', 'id')->where('is_active', true),
                'distinct',
            ],
            'peserta.*.urutan' => ['nullable', 'integer', 'min:1'],
            'peserta.*.nomor_spd' => ['nullable', 'string', 'max:100'],
            'peserta.*.tingkat_biaya' => ['nullable', 'string', 'max:100'],
            'peserta.*.pengikut' => ['nullable', 'array'],
            'peserta.*.pengikut.*.nama' => ['required_with:peserta.*.pengikut', 'string', 'max:200'],
            'peserta.*.pengikut.*.tanggal_lahir' => ['nullable', 'string', 'max:50'],
            'peserta.*.pengikut.*.keterangan' => ['nullable', 'string', 'max:150'],
            'peserta.*.dibayar_semula' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.self::MAX_DECIMAL_15_2],
            'peserta.*.keterangan_lain' => ['nullable', 'string', 'max:500'],

            'peserta.*.biaya_items' => ['nullable', 'array'],
            'peserta.*.biaya_items.*.uraian_biaya' => ['required', 'string', 'max:255'],
            'peserta.*.biaya_items.*.nominal' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:'.self::MAX_DECIMAL_15_2],
            'peserta.*.biaya_items.*.keterangan' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $peserta = $this->input('peserta');
            if (! is_array($peserta)) {
                return;
            }

            $total = '0.00';
            foreach ($peserta as $row) {
                if (! is_array($row['biaya_items'] ?? null)) {
                    continue;
                }

                foreach ($row['biaya_items'] as $biaya) {
                    $rawNominal = $biaya['nominal'] ?? null;
                    if (! is_numeric($rawNominal)) {
                        continue;
                    }

                    $nominalStr = number_format((float) $rawNominal, 2, '.', '');
                    if (is_string($rawNominal) && preg_match('/^\d+(\.\d{1,2})?$/', trim($rawNominal)) === 1) {
                        $nominalStr = trim($rawNominal);
                    }

                    $total = bcadd($total, $nominalStr, 2);
                    if (bccomp($total, self::MAX_DECIMAL_15_2, 2) === 1) {
                        $validator->errors()->add(
                            'peserta',
                            'Total seluruh rincian biaya perjalanan dinas melebihi batas maksimum sistem (Rp 9.999.999.999.999,99).'
                        );

                        return;
                    }
                }
            }
        });
    }
}
