<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;

class TrustProxies extends Middleware
{
    /**
     * Mengambil daftar proxy tepercaya dari konfigurasi yang sudah di-cache.
     *
     * @return array<int, string>|string|null
     */
    protected function proxies()
    {
        return config('app.trusted_proxies', ['127.0.0.1']);
    }
}
