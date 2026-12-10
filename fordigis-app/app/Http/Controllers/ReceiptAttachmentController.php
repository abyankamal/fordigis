<?php

namespace App\Http\Controllers;

use App\Models\Kuitansi;
use App\Models\KuitansiLampiran;
use App\Models\KuitansiPajak;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReceiptAttachmentController extends Controller
{
    /**
     * Mengalirkan file lampiran kuitansi secara aman dari local private storage.
     */
    public function preview(Request $request, string|int $kuitansiId, int $attachmentId): StreamedResponse
    {
        $kuitansi = Kuitansi::resolveOrFailByIdOrNumber($kuitansiId);

        $user = $request->user();
        if (! $user || ! $user->canAccessReceipt($kuitansi)) {
            abort(403, 'Anda tidak memiliki hak akses untuk lampiran kuitansi ini.');
        }

        $lampiran = KuitansiLampiran::where('kuitansi_id', $kuitansi->id)
            ->where('id', $attachmentId)
            ->firstOrFail();

        if (! Storage::disk('local')->exists($lampiran->file_path)) {
            abort(404, 'File lampiran tidak ditemukan pada storage.');
        }

        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($lampiran->file_name)) ?: 'document';
        $disposition = $this->safeDisposition($lampiran->file_path);
        $headers = [
            'Content-Disposition' => $disposition.'; filename="'.$safeName.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'self'",
        ];

        return Storage::disk('local')->response($lampiran->file_path, $safeName, $headers);
    }

    /**
     * Mengalirkan file bukti setor pajak (Billing/NTPN) secara aman dari private storage.
     */
    public function previewTaxReceipt(Request $request, string|int $kuitansiId, int $pajakId): StreamedResponse
    {
        $kuitansi = Kuitansi::resolveOrFailByIdOrNumber($kuitansiId);

        $user = $request->user();
        if (! $user || ! $user->canAccessReceipt($kuitansi)) {
            abort(403, 'Anda tidak memiliki hak akses untuk bukti setor pajak kuitansi ini.');
        }

        $pajak = KuitansiPajak::where('kuitansi_id', $kuitansi->id)
            ->where('id', $pajakId)
            ->firstOrFail();

        if (! $pajak->bukti_setor_path || ! Storage::disk('local')->exists($pajak->bukti_setor_path)) {
            abort(404, 'File bukti setor pajak tidak ditemukan pada storage.');
        }

        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($pajak->bukti_setor_path)) ?: 'tax-receipt';
        $disposition = $this->safeDisposition($pajak->bukti_setor_path);

        return Storage::disk('local')->response($pajak->bukti_setor_path, $safeName, [
            'Content-Disposition' => $disposition.'; filename="'.$safeName.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'self'",
        ]);
    }

    private function safeDisposition(string $path): string
    {
        $mime = Storage::disk('local')->mimeType($path);

        return in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true) ? 'inline' : 'attachment';
    }
}
