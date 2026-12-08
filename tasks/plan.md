# Rencana Implementasi: Reusable Pagination System — V1

**Spec Referensi:** `docs/specs/reusable-pagination-spec.md`  
**Environment:** Docker (`fordigis-app/docker-compose.yml`, service `sitaliti.app`, app port `8088`)

---

## 1. Arsitektur & Dependency Graph

Implementasi mengikuti pendekatan *bottom-up* yang dibagi menjadi 3 fase:

```
Phase 1: Backend Foundation
  └── Task 1: Macro paginateFromRequest() (Eloquent\Builder & Query\Builder) + PHPUnit tests
        │
Phase 2: Frontend Foundation
  ├── Task 2: Komponen UI GovPagination.vue (transport-agnostic)
  └── Task 3: Composable useTableQuery.js (mode Inertia & Axios + URL sync)
        │
  [Checkpoint 1: Pint, PHPUnit, Vite Build via Docker]
        │
Phase 3: Pilot Page Migrations (Vertical Slices)
  ├── Task 4: Migrasi halaman Inertia (Receipts/Index.vue + ReceiptQueryService)
  └── Task 5: Migrasi halaman Axios API (SppdAssignments/Index.vue + SppdAssignmentApiController)
        │
  [Checkpoint 2: Full Verification & Browser Smoke Test]
```

---

## 2. Detail Desain per Fase

### Phase 1: Fondasi Backend (`AppServiceProvider` & Testing)
- Daftarkan macro `paginateFromRequest(int $defaultPerPage = 15, int $maxPerPage = 100)` pada **kedua** kelas:
  - `Illuminate\Database\Eloquent\Builder` (menjaga return berupa Eloquent Model & relasi `with(...)`).
  - `Illuminate\Database\Query\Builder` (mendukung query `DB::table(...)`).
- Logika *clamping*: `min(max((int) request()->integer('per_page', $defaultPerPage), 1), $maxPerPage)` lalu `->paginate($perPage)->withQueryString()`.
- Jangan mengubah struktur `ApiResponseTrait::successResponse()`.

### Phase 2: Fondasi Frontend (`GovPagination.vue` & `useTableQuery.js`)
- **Konvensi Direktori:**
  - `resources/js/Components/UI/GovPagination.vue` (mengikuti pola `GovButton.vue`, `GovBadge.vue`).
  - `resources/js/Composables/useTableQuery.js` (huruf `C` kapital, mengikuti `useToast.js`, `useConfirm.js`).
- **`GovPagination.vue` (Transport-Agnostic):**
  - Menerima prop `paginator` (objek standar Laravel: `current_page`, `last_page`, `from`, `to`, `total`, `per_page`, `links`).
  - Menggunakan `<button>` (bukan Inertia `<Link>`) dan memancarkan event `@page-change(page)` serta `@per-page-change(perPage)`.
  - Opsi `per_page`: `[10, 15, 25, 50, 100]`.
  - Selalu menampilkan info *"Menampilkan X–Y dari Z data"* dan dropdown `per_page` meskipun `last_page <= 1`.
  - Label navigasi Bahasa Indonesia (*"Sebelumnya"*, *"Berikutnya"*).
- **`useTableQuery.js`:**
  - Mendukung 2 mode:
    1. **Inertia mode:** menggunakan `router.get(url, params, { preserveState: true, preserveScroll: true, only, replace })`.
    2. **Axios/Callback mode:** memanggil `onFetch(params)` serta menyinkronkan query ke URL via `window.history.replaceState` / `pushState`.
  - Otomatis me-reset `page` ke `1` ketika `search`, `filters`, atau `per_page` berubah.
  - Menggunakan `replace: true` hanya saat `search`/`filters` berubah; `replace: false` saat berpindah halaman (`page`) agar tombol *Back/Forward* browser tetap berfungsi.
  - Menyediakan `debounce` (default `400ms`) dan state `isLoading`.

### Phase 3: Migrasi Halaman Percontohan
- **Inertia Slice (`Receipts/Index.vue`):** Pertahankan `only: ['receipts', 'tabCounts']`, `dateRangeError` guard, dan ganti komponen pagination lama ke `GovPagination` + `useTableQuery`.
- **Axios API Slice (`SppdAssignments/Index.vue`):** Hubungkan `GET /api/v1/sppd-assignments` dengan `useTableQuery` (mode callback/Axios) dan `GovPagination`, serta gunakan `paginateFromRequest()` di controller.

---

## 3. Perintah Docker Standar

Semua perintah dijalankan dari direktori `fordigis-app/`:

```bash
# Menjalankan PHPUnit
docker compose exec sitaliti.app php artisan test

# Menjalankan PHPUnit untuk file test spesifik
docker compose exec sitaliti.app php artisan test tests/Feature/PaginationMacroTest.php

# Cek code style PHP (Laravel Pint)
docker compose exec sitaliti.app ./vendor/bin/pint --test

# Build aset frontend (Vite)
docker compose exec sitaliti.app npm run build
```

---

## 4. Risiko & Mitigasi
- **Case-sensitivity Linux vs macOS:** Pastikan impor selalu `@/Composables/useTableQuery` (huruf `C` kapital) dan `@/Components/UI/GovPagination.vue`.
- **Out-of-bounds `page` (misal `?page=999`):** Jika `total > 0` namun `data.length === 0` dan `current_page > last_page`, arahkan ulang ke `last_page` agar tabel tidak tampak kosong membingungkan.
- **Query berat di Inertia:** Pastikan opsi `only` pada `useTableQuery` tetap diteruskan di `Receipts/Index.vue` agar query agregasi lain tidak ikut dijalankan ulang.
