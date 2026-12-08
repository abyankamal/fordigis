# Todo: Reusable Pagination System — V1

**Spec:** `docs/specs/reusable-pagination-spec.md`  
**Plan:** `tasks/plan.md`  
**Docker Service:** `sitaliti.app` (jalankan dari `fordigis-app/`)

---

## Phase 1: Fondasi Backend

### Task 1: Registrasi Macro `paginateFromRequest()` & Feature Test
**Description:** Mendaftarkan macro `paginateFromRequest(int $defaultPerPage = 15, int $maxPerPage = 100)` pada `Illuminate\Database\Eloquent\Builder` dan `Illuminate\Database\Query\Builder` di `AppServiceProvider.php`, serta menulis feature test PHPUnit untuk memastikan clamping `1..100`, preservasi model/relasi Eloquent, dan `withQueryString()`.

**Acceptance criteria:**
- [x] `Builder::paginateFromRequest()` tersedia di `Eloquent\Builder` (mengembalikan model Eloquent & menjaga `with()`).
- [x] `Builder::paginateFromRequest()` tersedia di `Query\Builder` (`DB::table(...)`).
- [x] Nilai `per_page` di-clamp antara `1` dan `$maxPerPage` (`100`), default `15`, dan `withQueryString()` mempertahankan parameter filter/search.

**Verification:**
- [x] Tests pass: `docker compose exec sitaliti.app php artisan test tests/Feature/PaginationMacroTest.php`
- [x] Lint pass: `docker compose exec sitaliti.app ./vendor/bin/pint --test`

**Dependencies:** None

**Files likely touched:**
- `fordigis-app/app/Providers/AppServiceProvider.php`
- `fordigis-app/tests/Feature/PaginationMacroTest.php`

**Estimated scope:** Small (2 files)

---

## Phase 2: Fondasi Frontend

### Task 2: Buat Komponen `GovPagination.vue`
**Description:** Membuat komponen UI pagination yang *transport-agnostic* di `resources/js/Components/UI/GovPagination.vue` menggunakan `<button>` dan emit event, lengkap dengan info jumlah data, selector `per_page` (`[10, 15, 25, 50, 100]`), dan label Bahasa Indonesia.

**Acceptance criteria:**
- [x] Komponen menerima prop `paginator` standar Laravel dan memancarkan `@page-change(page)` serta `@per-page-change(perPage)`.
- [x] Menampilkan teks *"Menampilkan X–Y dari Z data"* dan selector `per_page` tetap tampil meskipun `last_page <= 1`.
- [x] Label navigasi menggunakan Bahasa Indonesia (*"Sebelumnya"*, *"Berikutnya"*) dan responsif di layar kecil.

**Verification:**
- [x] Build succeeds: `docker compose exec sitaliti.app npm run build`
- [x] Manual check: Tidak ada hardcoded Inertia `<Link>` atau import path huruf kecil yang salah.

**Dependencies:** None (dapat dikerjakan paralel dengan Task 1)

**Files likely touched:**
- `fordigis-app/resources/js/Components/UI/GovPagination.vue`

**Estimated scope:** Small (1 file)

---

### Task 3: Buat Composable `useTableQuery.js`
**Description:** Membuat composable `resources/js/Composables/useTableQuery.js` yang menyinkronkan `search`, `filters`, `per_page`, dan `page` dengan URL untuk kedua mode (Inertia `router.get` maupun Axios/callback).

**Acceptance criteria:**
- [x] Mendukung mode Inertia (`router.get` dengan opsi `only`, `preserveState: true`, `preserveScroll: true`) dan mode callback/Axios (`onFetch`).
- [x] Otomatis me-reset `page` ke `1` ketika `search`, `filters`, atau `per_page` berubah.
- [x] Menggunakan `replace: true` hanya saat `search`/`filters` berubah; `replace: false` saat `page` berubah agar tombol *Back/Forward* browser bekerja.
- [x] Mendukung `debounce` (default `400ms`) dan expose state `isLoading`.

**Verification:**
- [x] Build succeeds: `docker compose exec sitaliti.app npm run build`

**Dependencies:** None (dapat dikerjakan paralel dengan Task 1 & 2)

**Files likely touched:**
- `fordigis-app/resources/js/Composables/useTableQuery.js`

**Estimated scope:** Small (1 file)

---

## Checkpoint 1: Setelah Tasks 1–3
- [ ] `docker compose exec sitaliti.app ./vendor/bin/pint --test` lulus tanpa error
- [ ] `docker compose exec sitaliti.app php artisan test` lulus semua test
- [ ] `docker compose exec sitaliti.app npm run build` berhasil tanpa error/warning casing

---

## Phase 3: Migrasi Halaman Percontohan

### Task 4: Migrasi Halaman Inertia (`Receipts/Index.vue`)
**Description:** Menerapkan `paginateFromRequest()` pada query receipt serta menggunakan `useTableQuery` dan `GovPagination` di `Receipts/Index.vue` tanpa menghilangkan `only: ['receipts', 'tabCounts']` dan validasi `dateRangeError`.

**Acceptance criteria:**
- [ ] Backend memakai `paginateFromRequest()` dengan tetap menjaga eager loading dan filter query.
- [ ] Frontend memakai `useTableQuery` + `GovPagination`, mempertahankan `only: ['receipts', 'tabCounts']` dan `dateRangeError`.
- [ ] Mengubah filter/search atau `per_page` me-reset `page` ke `1` dan URL tetap sinkron saat di-refresh.

**Verification:**
- [ ] Tests pass: `docker compose exec sitaliti.app php artisan test`
- [ ] Build succeeds: `docker compose exec sitaliti.app npm run build`
- [ ] Manual check: Buka halaman Receipts di browser (`http://localhost:8088`), uji pindah halaman, ubah `per_page`, filter, dan tombol Back browser.

**Dependencies:** Task 1, Task 2, Task 3

**Files likely touched:**
- `fordigis-app/app/Services/ReceiptQueryService.php` (atau `ReceiptWebController.php`)
- `fordigis-app/resources/js/Pages/Receipts/Index.vue`

**Estimated scope:** Small (2 files)

---

### Task 5: Migrasi Halaman Axios API (`SppdAssignments/Index.vue`)
**Description:** Menerapkan `paginateFromRequest()` di `SppdAssignmentApiController` dan mengintegrasikan `useTableQuery` (mode callback/Axios) + `GovPagination` pada `SppdAssignments/Index.vue`.

**Acceptance criteria:**
- [ ] `SppdAssignmentApiController@index` menggunakan `paginateFromRequest()` dan tetap mengembalikan format `ApiResponseTrait::successResponse()`.
- [ ] `SppdAssignments/Index.vue` menggunakan `useTableQuery` + `GovPagination` untuk fetch `/api/v1/sppd-assignments` dengan URL query sync.
- [ ] Penanganan out-of-bounds `page` (jika `total > 0` dan `data.length === 0`, redirect ke `last_page`) berjalan mulus.

**Verification:**
- [ ] Tests pass: `docker compose exec sitaliti.app php artisan test`
- [ ] Build succeeds: `docker compose exec sitaliti.app npm run build`
- [ ] Manual check: Buka halaman SPPD Assignments di browser (`http://localhost:8088`), uji pindah halaman, ubah `per_page`, dan refresh halaman.

**Dependencies:** Task 1, Task 2, Task 3

**Files likely touched:**
- `fordigis-app/app/Http/Controllers/Api/V1/SppdAssignmentApiController.php` (atau path controller terkait)
- `fordigis-app/resources/js/Pages/SppdAssignments/Index.vue`

**Estimated scope:** Small (2 files)

---

## Checkpoint 2: Setelah Tasks 4–5 (Final)
- [ ] `docker compose exec sitaliti.app ./vendor/bin/pint --test` lulus
- [ ] `docker compose exec sitaliti.app php artisan test` lulus 100%
- [ ] `docker compose exec sitaliti.app npm run build` sukses
- [ ] Verifikasi manual di browser (`http://localhost:8088`) untuk halaman Inertia dan Axios
- [ ] Review hasil akhir bersama user sebelum lanjut migrasi halaman lain
