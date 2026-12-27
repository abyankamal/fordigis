<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\ApiResponseTrait;
use App\Models\AnggaranRekening;
use App\Models\MasterChecklistItem;
use Illuminate\Http\JsonResponse;

class MasterDataApiController extends Controller
{
    use ApiResponseTrait;

    /**
     * Mengembalikan daftar item MasterChecklistItem aktif berdasarkan kategori belanja.
     */
    public function checklist(string $category): JsonResponse
    {
        $normalizedCategory = AnggaranRekening::normalizeKategoriBelanja($category, defaultToB1: false);

        $items = MasterChecklistItem::where('kategori_belanja', $normalizedCategory)
            ->where('is_active', true)
            ->orderBy('urutan')
            ->get();

        return $this->successResponse($items, 'Daftar master checklist berhasil dimuat');
    }
}
