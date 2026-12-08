# Spec: Reusable Pagination System — V1

## Objective
Menyediakan sistem pagination yang seragam, sinkron dengan URL, dan aman terhadap filter/pencarian untuk seluruh halaman daftar/tabel di aplikasi web `fordigis-app` — baik halaman **Inertia props** (`Receipts/Index.vue`) maupun halaman **Axios `/api/v1/...`** (`SppdAssignments/Index.vue`, `Pegawai/Index.vue`, `Bundles/Index.vue`, `Verification/Index.vue`, `Users/Index.vue`, dll.).

**User Stories:**
- Sebagai operator/pengguna, saya ingin berpindah halaman, mengubah jumlah baris per halaman (`10`, `15`, `25`, `50`, `100`), dan tetap melihat filter/pencarian yang aktif meskipun halaman di-refresh atau di-bookmark, serta tombol *Back/Forward* browser tetap berfungsi normal.
- Sebagai developer, saya ingin menambahkan pagination ke halaman Inertia maupun halaman Axios `/api/v1/...` cukup dengan 1 helper di backend, 1 composable `useTableQuery`, dan 1 komponen `<GovPagination />` tanpa menulis ulang logika query string atau UI navigasi.

## Tech Stack
- **Backend:** PHP 8.2+, Laravel 12, Inertia Laravel v2.0
- **Frontend:** Vue 3.4+, `@inertiajs/vue3` v2.0, `axios`, Tailwind CSS v3, `lucide-vue-next`
- **Testing & Linting:** PHPUnit 11.5 (`php artisan test`), Laravel Pint (`./vendor/bin/pint --test`), Vite (`npm run build`)

## Commands
Jalankan dari direktori `fordigis-app/`:
- **Dev:** `composer dev` (atau `npm run dev`)
- **Build:** `npm run build`
- **Lint (PHP):** `./vendor/bin/pint --test`
- **Test (PHP):** `php artisan test`

## Project Structure
```
fordigis-app/
├── app/Providers/AppServiceProvider.php       → Registrasi macro paginateFromRequest() di Eloquent\Builder & Query\Builder
├── resources/js/
│   ├── Composables/useTableQuery.js           → Composable sinkronisasi search, filter, per_page, page (Inertia & Axios)
│   └── Components/UI/GovPagination.vue        → Komponen UI pagination reusable (transport-agnostic)
└── tests/Feature/                             → Feature tests untuk validasi macro & pagination
```

## Code Style

### 1. Backend (`AppServiceProvider.php`)
Daftarkan macro pada **kedua** `Illuminate\Database\Eloquent\Builder` dan `Illuminate\Database\Query\Builder` agar model Eloquent dan eager-loading (`with(...)`) tetap terjaga. Gunakan *clamping* `1..100` (konsisten dengan endpoint existing) agar tidak mematahkan caller/test yang mengirim nilai selain kelipatan standar:

```php
$paginateMacro = function (int $defaultPerPage = 15, int $maxPerPage = 100) {
    $perPage = (int) request()->integer('per_page', $defaultPerPage);
    $perPage = min(max($perPage, 1), $maxPerPage);

    return $this->paginate($perPage)->withQueryString();
};

\Illuminate\Database\Eloquent\Builder::macro('paginateFromRequest', $paginateMacro);
\Illuminate\Database\Query\Builder::macro('paginateFromRequest', $paginateMacro);
```

### 2. Frontend Composable (`resources/js/Composables/useTableQuery.js`)
- Mendukung 2 mode:
  - **Inertia mode:** memanggil `router.get(url, params, { preserveState: true, preserveScroll: true, only, replace })`.
  - **API/Callback mode:** memanggil `onFetch(params)` (untuk halaman `axios` `/api/v1/...`) dan menyinkronkan query ke URL browser.
- **Aturan `page` & history:**
  - Reset `page` ke `1` setiap kali `search`, `filters`, **atau `per_page`** berubah.
  - Gunakan `replace: true` hanya saat `search`/`filters` berubah; gunakan `replace: false` saat berpindah halaman (`page`) agar tombol *Back/Forward* browser tetap bekerja.
- Mendukung `debounce` (default `400ms` untuk search), opsi `only` (untuk Inertia partial reload), dan state `isLoading` / `isFiltering`.

### 3. Frontend Component (`resources/js/Components/UI/GovPagination.vue`)
- **Transport-agnostic:** menggunakan `<button>` dan emit `@page-change(page)` serta `@per-page-change(perPage)` (bukan hardcoded Inertia `<Link>`), sehingga bisa dipakai di halaman Inertia maupun Axios.
- Menerima objek paginator standar Laravel (`current_page`, `last_page`, `from`, `to`, `total`, `per_page`, `links`).
- Opsi `per_page` default: `[10, 15, 25, 50, 100]` (selaras dengan default backend `15`).
- Tetap menampilkan info jumlah data (*"Menampilkan X–Y dari Z data"*) dan selector `per_page` meskipun `last_page <= 1`, agar user tetap bisa mengubah `per_page` kembali ke nilai lebih kecil.
- Label navigasi menggunakan Bahasa Indonesia (`Sebelumnya`, `Berikutnya`), bukan entitas Inggris bawaan Laravel (`&laquo; Previous`, `Next &raquo;`).

## Testing Strategy
- **Framework:** PHPUnit (`tests/Feature/`)
- **Cakupan V1:**
  - `paginateFromRequest()` pada `Eloquent\Builder` mengembalikan model Eloquent (bukan `stdClass`) dan menjaga relasi `with()`.
  - `paginateFromRequest()` pada `Query\Builder` (`DB::table(...)`) berjalan normal.
  - Nilai `per_page` di luar batas (`0`, `-5`, `9999`) di-clamp ke `1..100`, dan default `15` dipakai saat `per_page` tidak dikirim.
  - Query string filter (`search`, dll.) tetap dipertahankan pada link pagination (`withQueryString()`).
  - Build frontend (`npm run build`) dan lint (`./vendor/bin/pint --test`) sukses tanpa error.

## Boundaries
- **Always:** Jalankan `./vendor/bin/pint --test`, `php artisan test`, dan `npm run build` sebelum selesai.
- **Ask first:** Menambah dependency npm/composer baru, mengubah struktur `ApiResponseTrait::successResponse()`, atau memigrasikan semua controller sekaligus di luar halaman percontohan.
- **Never:** Menghapus test yang gagal tanpa izin, atau mengizinkan `per_page` tanpa batas maksimal (risiko memory/query overload).

## Success Criteria
1. Macro `paginateFromRequest()` tersedia di `Eloquent\Builder` maupun `Query\Builder` dan teruji oleh PHPUnit.
2. Composable `resources/js/Composables/useTableQuery.js` mendukung mode Inertia (`only`, `debounce`, `isLoading`) dan mode Axios/callback, serta me-reset `page` ke `1` saat `search`, `filters`, atau `per_page` berubah.
3. Komponen `resources/js/Components/UI/GovPagination.vue` bersifat transport-agnostic, menampilkan info jumlah data, selector `per_page` (`[10, 15, 25, 50, 100]`), dan tombol navigasi berbahasa Indonesia.
4. Minimal 1 halaman Inertia (`Receipts/Index.vue`) dan 1 halaman Axios `/api/v1/...` (misal `SppdAssignments/Index.vue`) berhasil dimigrasi sebagai percontohan dan terverifikasi lewat `npm run build` serta `php artisan test`.

## Out of Scope (Deferred — V2)
- **Cursor Pagination / Infinite Scroll (`WhenVisible`):** Ditunda sampai ada tabel dengan volume jutaan baris.
- **Full `<DataTable>` Wrapper:** Ditunda agar tidak membatasi fleksibilitas layout tiap modul.
- **Multi-table pagination dalam 1 URL (`pageName` dinamis):** Ditunda sampai ada kebutuhan nyata 2 tabel independen di 1 halaman.

## Open Questions
- Apakah ada halaman Axios `/api/v1/...` tertentu selain `SppdAssignments/Index.vue` yang ingin diprioritaskan sebagai percontohan pertama?
