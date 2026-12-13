<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

trait StreamsPrivateFiles
{
    private function streamPrivateFile(string $filePath, string $downloadName, array $inlineMimes = ['application/pdf', 'image/jpeg', 'image/png']): StreamedResponse
    {
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', basename($downloadName)) ?: 'document';
        $mime = Storage::disk('local')->mimeType($filePath);
        $disposition = in_array($mime, $inlineMimes, true) ? 'inline' : 'attachment';

        return Storage::disk('local')->response($filePath, $safeName, [
            'Content-Disposition' => $disposition.'; filename="'.$safeName.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store, max-age=0',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'self'",
        ]);
    }
}
