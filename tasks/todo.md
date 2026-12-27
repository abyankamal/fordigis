# Checklist Eksekusi: Perbaikan 12 Temuan Audit SI-TALITI

**Plan Referensi:** [plan.md](file:///Users/muhammadabyankamal/proyek/fordigis/tasks/plan.md)  
**Artifact Referensi:** [implementation_plan.md](file:///Users/muhammadabyankamal/.gemini/antigravity/brain/6d7bcad6-1eca-42dd-b585-36ef4dd14724/implementation_plan.md)

---

## Phase 1: Must Fix Keamanan, Data & Crash Navigasi

### Task 1: Perbaiki Crash `popstate`, Timer Basi & Duplikasi Unmount di `useTableQuery.js`
**Temuan:** `#1` (*Must fix*), `#11` (*Nice to have*)  
**Description:**
Perbaiki `syncStateFromUrl()` dan `handlePopState()` di `useTableQuery.js` agar navigasi Back/Forward browser tidak memicu `ReferenceError`, tidak membiarkan timer debounce basi menimpa state, tidak menghapus query param asing di URL, dan hapus hook `onBeforeUnmount` duplikat.

**Acceptance criteria:**
- [x] `syncStateFromUrl()` menggunakan `defaultPerPage` (bukan `initialPerPage`), `Object.keys(state.filters)` (bukan `filterKeys`), membatasi `per_page` pada rentang integer `1..100`, dan memakai `initialFilters.search ?? ''` sebagai fallback `search`.
- [x] `syncStateFromUrl()` membersihkan `searchTimer` (`clearTimeout` + set `null`) dan mengembalikan `suppressWatch = false` melalui `nextTick()` di dalam blok `finally`.
- [x] `handlePopState()` memanggil `executeQuery({ replace: true, syncUrl: false })` sehingga tidak memanggil `window.history.replaceState(...)` ulang saat navigasi history.
- [x] Hanya ada satu blok `onBeforeUnmount` yang membersihkan `popstate` listener sekaligus `searchTimer`.

**Verification:**
- [x] Build frontend: `cd fordigis-app && npm run build`
- [x] Diverifikasi otomatis oleh `useTableQuery.test.js` pada Task 5
- [ ] Manual check: Di halaman Penugasan SPPD, ubah filter/halaman lalu tekan Back dan Forward browser tanpa error di Console

**Dependencies:** None  
**Files likely touched:**
- `fordigis-app/resources/js/Composables/useTableQuery.js`

**Estimated scope:** Small (1 file)

---

### Task 2: Tambahkan Batas `max`, Presisi `decimal:0,2` & Validasi Agregat Biaya SPPD
**Temuan:** `#2` (*Must fix*)  
**Description:**
Tambahkan batas atas kolom `DECIMAL(15,2)` dan aturan presisi `decimal:0,2` pada `StoreSppdAssignmentRequest` (diwarisi `UpdateSppdAssignmentRequest`), serta validasi agregat total `biaya_items` lintas peserta agar input berlebih menghasilkan HTTP `422` alih-alih `SQLSTATE[22003]` (HTTP `500`).

**Acceptance criteria:**
- [x] `peserta.*.dibayar_semula` memiliki rule `['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99']`.
- [x] `peserta.*.biaya_items.*.nominal` memiliki rule `['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99']`.
- [x] Validasi `withValidator()` menolak penjumlahan total `biaya_items` lintas peserta yang melebihi `9999999999999.99` (menggunakan integer sen / BCMath agar bebas rounding float).
- [x] Test regresi memastikan nilai melebihi batas, nilai > 2 desimal, dan total agregat berlebih mengembalikan HTTP `422`.

**Verification:**
- [x] Tests pass: `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/SppdAssignmentTest.php --compact`
- [x] Lint pass: `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`

**Dependencies:** None  
**Files likely touched:**
- `fordigis-app/app/Http/Requests/StoreSppdAssignmentRequest.php`
- `fordigis-app/app/Services/SppdAssignmentService.php`
- `fordigis-app/tests/Feature/SppdAssignmentTest.php`

**Estimated scope:** Small (3 files)

---

### Task 3: Perketat Guard Rekening Lintas Unit SPPD pada `updateReceipt()` & `createDraft()`
**Temuan:** `#3` (*Must fix*)  
**Description:**
Samakan aturan rekening lintas unit di `ReceiptApiController::update()`, `ReceiptService::updateReceipt()`, dan `ReceiptService::createDraft()` agar hanya kuitansi unit `KELURAHAN` dengan rekening SPPD yang boleh memakai/berpindah ke rekening SPPD milik `KECAMATAN`. Pertahankan cek rekening asal SPPD, muat relasi dengan `loadMissing(['unitKerja', 'rekening'])`, dan petakan pelanggaran di controller ke kode error `INVALID_REKENING_CROSS_UNIT`.

**Acceptance criteria:**
- [x] Pemindahan lintas unit saat `update` hanya diizinkan bila unit kuitansi bertipe `KELURAHAN`, rekening asal SPPD, **dan** rekening tujuan milik `KECAMATAN` bertipe SPPD (`B.4` / `5.1.02.04.*`).
- [x] Kombinasi Kecamatan → Kelurahan, Kelurahan A → Kelurahan B, dan non-SPPD → SPPD ditolak dengan HTTP `422` dan `error.code = 'INVALID_REKENING_CROSS_UNIT'` (baik dari controller maupun service).
- [x] `ReceiptService::createDraft()` menolak pembuatan kuitansi dengan `unit_kerja_id` berbeda dari `rekening->unit_kerja_id` di luar kombinasi valid Kelurahan + SPPD Kecamatan.
- [x] Test eksisting `SppdKelurahanKecamatanRekeningTest` tetap lulus dan diperluas untuk kasus `VERIFIKATOR`/`SEKMAT`.

**Verification:**
- [x] Tests pass: `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/SppdKelurahanKecamatanRekeningTest.php --compact`
- [x] Lint pass: `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`

**Dependencies:** None  
**Files likely touched:**
- `fordigis-app/app/Http/Controllers/Api/ReceiptApiController.php`
- `fordigis-app/app/Services/ReceiptService.php`
- `fordigis-app/tests/Feature/SppdKelurahanKecamatanRekeningTest.php`

**Estimated scope:** Medium (3 files)

---

### Task 4: Perkuat Guard Null-Safe `isKelurahanScoped()` pada `SettlementService`
**Temuan:** `#4` (*Must fix*)  
**Description:**
Cegah BPP Kelurahan memodifikasi bundel non-`LPJ_BPP` (misalnya `SPP_GU` yang dibuat dengan `unit_kerja_id` kelurahan) dengan menambahkan pengecekan `$actor && $actor->isKelurahanScoped() && $bundle->jenis_bundel !== 'LPJ_BPP'` di `SettlementService::assertCanMutateUnitBundle()`.

**Acceptance criteria:**
- [x] `assertCanMutateUnitBundle(?User $actor, ...)` melempar `ForbiddenActionException` jika `$actor && $actor->isKelurahanScoped() && $bundle->jenis_bundel !== 'LPJ_BPP'`.
- [x] Pemanggilan dengan `$actor = null` tidak memicu PHP Error / null-pointer.
- [x] Test regresi memastikan BPP Kelurahan mendapat HTTP `403` saat mencoba `unbundle`, `submit-ppk`, atau `upload-document` pada bundel `SPP_GU` yang memiliki `unit_kerja_id` kelurahannya.

**Verification:**
- [x] Tests pass: `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Settlement/SettlementBundlingTest.php tests/Feature/Settlement/KelurahanLpjBppTest.php --compact`
- [x] Lint pass: `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`

**Dependencies:** None  
**Files likely touched:**
- `fordigis-app/app/Services/SettlementService.php`
- `fordigis-app/tests/Feature/Settlement/KelurahanLpjBppTest.php`

**Estimated scope:** Small (2 files)

---

## Checkpoint 1: Phase 1 (Must Fix)
- [x] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test` lulus
- [x] Test regresi Tasks 2, 3, dan 4 lulus
- [x] `cd fordigis-app && npm run build` lulus

---

## Phase 2: Tooling Test Frontend & Pembersihan Kode Mati

### Task 5: Setup Vitest + `happy-dom` dan Unit Test Composables Frontend
**Temuan:** `#5` (*Should fix*)  
**Description:**
Tambahkan `vitest`, `happy-dom`, dan `@vue/test-utils` ke `devDependencies`, buat `vitest.config.js` dengan alias `@` eksplisit dan plugin Vue, tambahkan skrip `"test:js": "vitest run"`, dan tulis unit test untuk `useTableQuery.js`, `useLatestRequest.js`, dan `apiError.js`.

**Acceptance criteria:**
- [x] `vitest.config.js` mendefinisikan `plugins: [vue()]`, `resolve.alias['@']` ke `resources/js`, `environment: 'happy-dom'`, dan `globals: true`.
- [x] `useTableQuery.test.js` dijalankan di dalam host komponen Vue dengan mock `@inertiajs/vue3`, menguji `PopStateEvent` (no `ReferenceError`, timer debounce basi dibersihkan, watcher aktif lagi setelah `nextTick`, query param tak dikenal tidak terhapus).
- [x] `useLatestRequest.test.js` menguji skenario latest-request-wins dan `invalidate()`.
- [x] `apiError.test.js` menguji error Laravel nested, `error.message`, dan fallback.

**Verification:**
- [x] Tests pass: `cd fordigis-app && npm run test:js`
- [x] Build succeeds: `cd fordigis-app && npm run build`

**Dependencies:** Task 1  
**Files likely touched:**
- `fordigis-app/package.json`
- `fordigis-app/vitest.config.js` (baru)
- `fordigis-app/resources/js/__tests__/useTableQuery.test.js` (baru)
- `fordigis-app/resources/js/__tests__/useLatestRequest.test.js` (baru)
- `fordigis-app/resources/js/__tests__/apiError.test.js` (baru)

**Estimated scope:** Medium (5 files)

---

### Task 6: Hapus Override Lokal `ensureVerifierSkpd()` di `MasterComplianceApiController`
**Temuan:** `#6` (*Should fix*)  
**Description:**
Hapus method lokal `private function ensureVerifierSkpd(Request $request)` di `MasterComplianceApiController.php` agar trait `AuthorizesVerifierSkpd` tidak tertimpa, sambil mempertahankan pesan error 403 eksisting pada 5 endpoint yang belum mengirim argumen kedua.

**Acceptance criteria:**
- [x] Method lokal `ensureVerifierSkpd()` dihapus dari `MasterComplianceApiController.php`.
- [x] `storeBundleDocument()` dan `updateBundleDocument()` menampilkan pesan error custom dari trait saat diakses role non-PPK.
- [x] Kelima endpoint lain (`index`, `updateSetting`, `upsertTaxRate`, `upsertSbmItem`, `bundleDocuments`) tetap mengembalikan pesan `'Hanya PPK Kecamatan (Verifikator / Sekmat) yang berwenang mengubah pengaturan kepatuhan.'`.

**Verification:**
- [x] Tests pass: `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/ComplianceSettingsApiTest.php --compact`
- [x] Lint pass: `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`

**Dependencies:** None  
**Files likely touched:**
- `fordigis-app/app/Http/Controllers/Api/MasterComplianceApiController.php`
- `fordigis-app/tests/Feature/ComplianceSettingsApiTest.php`

**Estimated scope:** Small (2 files)

---

### Task 7A: Migrasi Pengaman & Pembersihan `MENUNGGU_LURAH` di Backend
**Temuan:** `#7` (*Should fix*)  
**Description:**
Tambahkan migrasi data idempoten untuk memindahkan sisa baris `kuitansi` berstatus `MENUNGGU_LURAH` ke `MENUNGGU_VERIFIKASI`, lalu hapus konstanta/cabang/counter `MENUNGGU_LURAH` di `BudgetApiController`, `ReceiptQueryService`, `ReceiptWorkflowService`, dan `VerificationService`. Pertahankan guard kolom historis `lurah_user_id`.

**Acceptance criteria:**
- [x] Migrasi baru memindahkan seluruh baris `kuitansi` berstatus `MENUNGGU_LURAH` ke `MENUNGGU_VERIFIKASI` (mengikuti pola `2026_12_10_000002_migrate_legacy_terverifikasi_status.php`).
- [x] `pending_lurah_count`, `queue_counts.menunggu_lurah`, dan `tabCounts.menunggu_lurah` tidak lagi dikembalikan oleh API/Inertia.
- [x] Cabang `MENUNGGU_LURAH` di `recallByOperator()` dan `VerificationService::processAction()` dihapus, namun pengecekan kolom historis `lurah_user_id` di `User::canDeleteReceipt()`, `ReceiptService::deleteReceipt()`, dan `UserManagementApiController::destroy()` tetap utuh.
- [x] Test `KelurahanBudgetDashboardScopeTest.php` dan `KelurahanLurahWorkflowTest.php` diperbarui dan lulus.

**Verification:**
- [x] Tests pass: `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Dashboard/KelurahanBudgetDashboardScopeTest.php tests/Feature/Workflow/KelurahanLurahWorkflowTest.php tests/Feature/Workflow/KelurahanVerificationScopeTest.php --compact`
- [x] Lint pass: `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`

**Dependencies:** None  
**Files likely touched:**
- `fordigis-app/database/migrations/2026_12_27_000001_migrate_legacy_menunggu_lurah_status.php` (baru)
- `fordigis-app/app/Http/Controllers/Api/BudgetApiController.php`
- `fordigis-app/app/Services/ReceiptQueryService.php`
- `fordigis-app/app/Services/ReceiptWorkflowService.php`
- `fordigis-app/app/Services/VerificationService.php`
- `fordigis-app/tests/Feature/Dashboard/KelurahanBudgetDashboardScopeTest.php`
- `fordigis-app/tests/Feature/Workflow/KelurahanLurahWorkflowTest.php`

**Estimated scope:** Medium (7 files — pisah perubahan backend & frontend ke Task 7A/7B agar kecil)

---

### Task 7B: Pembersihan `MENUNGGU_LURAH` & Cabang Mati `LURAH` di Frontend
**Temuan:** `#7` (*Should fix*)  
**Description:**
Hapus seluruh referensi `MENUNGGU_LURAH` dan counter `menunggu_lurah` dari UI serta bersihkan cabang mati `role === 'LURAH'` di `Verification/Index.vue`.

**Acceptance criteria:**
- [x] `workflowStatus.js` tidak lagi mengekspor `MENUNGGU_LURAH` di `WORKFLOW_STATUS`, `STATUS_LABELS`, dan `STATUS_VARIANTS`.
- [x] `Sppd/Index.vue` tidak lagi menampilkan opsi filter *Menunggu Lurah* maupun cabang badge-nya.
- [x] `ReceiptDetailDrawer.vue`, `Dashboard.vue`, `Receipts/Index.vue`, dan `budgetService.js` tidak lagi mereferensikan `MENUNGGU_LURAH` / `menunggu_lurah`.
- [x] `Verification/Index.vue` tidak lagi memiliki cabang mati `role === 'LURAH'` pada judul/pesan modal (baris 78–90).

**Verification:**
- [x] Build succeeds: `cd fordigis-app && npm run build`
- [x] Tests pass: `cd fordigis-app && npm run test:js`
- [ ] Manual check: Dropdown status di `/sppd-report` tidak memuat *Menunggu Lurah*

**Dependencies:** Task 7A  
**Files likely touched:**
- `fordigis-app/resources/js/Constants/workflowStatus.js`
- `fordigis-app/resources/js/Pages/Sppd/Index.vue`
- `fordigis-app/resources/js/Pages/Receipts/Partials/ReceiptDetailDrawer.vue`
- `fordigis-app/resources/js/Pages/Verification/Index.vue`
- `fordigis-app/resources/js/Pages/Dashboard.vue`
- `fordigis-app/resources/js/Pages/Receipts/Index.vue`
- `fordigis-app/resources/js/Services/budgetService.js`

**Estimated scope:** Medium (penghapusan referensi 1–3 baris per file)

---

### Task 8: Hapus Macro Mati `paginateFromRequest` & Testnya
**Temuan:** `#8` (*Should fix*)  
**Description:**
Hapus registrasi macro `paginateFromRequest` di `AppServiceProvider.php` beserta import builder yang tidak terpakai, lalu hapus file `tests/Feature/PaginationMacroTest.php`.

**Acceptance criteria:**
- [x] Tidak ada lagi referensi `paginateFromRequest` di `app/` maupun `tests/`.
- [x] `tests/Feature/PaginationMacroTest.php` terhapus.

**Verification:**
- [x] Lint pass: `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`

**Dependencies:** None  
**Files likely touched:**
- `fordigis-app/app/Providers/AppServiceProvider.php`
- `fordigis-app/tests/Feature/PaginationMacroTest.php` (hapus)

**Estimated scope:** Small (2 files)

---

## Checkpoint 2: Phase 2 (Tooling & Pembersihan)
- [x] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test` lulus
- [x] Test Tasks 6, 7A, dan seluruh test `Kelurahan*` lulus
- [x] `cd fordigis-app && npm run test:js && npm run build` lulus

---

## Phase 3: Sentralisasi & Refactor Service Inti

### Task 9: Sentralisasi Normalisasi Kategori Belanja `B.1`–`B.6`
**Temuan:** `#9` (*Should fix*)  
**Description:**
Ganti blok `match` kategori lokal di `TaxCalculationService`, `VerificationService`, `ReceiptService`, dan `MasterDataApiController` dengan panggilan ke `AnggaranRekening::normalizeKategoriBelanja()`, sambil memastikan input kosong/null dan prefix tak dikenal tidak diam-diam berubah menjadi `B.1`/`B1_ATK`.

**Acceptance criteria:**
- [x] `AnggaranRekening::normalizeKategoriBelanja()` tidak mencocokkan prefix yang tidak disengaja (mis. `B10`).
- [x] `TaxCalculationService::calculateTax()` tetap jatuh ke `default` (0% pajak) untuk kategori kosong/null.
- [x] `ReceiptService::resolveCukupKuitansiFlag()` tetap melempar `InvalidArgumentException` untuk kategori kosong/null.
- [x] `MasterDataApiController::checklist('')` dan `VerificationService::normalizeChecklistCategory('')` tetap tidak mengembalikan checklist `B.1`.
- [x] Ditambahkan test unit untuk keempat skenario edge-case di atas.

**Verification:**
- [x] Tests pass: `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Unit/Services/TaxCalculationTest.php tests/Feature/ChecklistSeederTest.php tests/Feature/Receipt/ReceiptTaxOptionsPersistenceTest.php --compact`
- [x] Lint pass: `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`

**Dependencies:** None  
**Files likely touched:**
- `fordigis-app/app/Models/AnggaranRekening.php`
- `fordigis-app/app/Services/TaxCalculationService.php`
- `fordigis-app/app/Services/VerificationService.php`
- `fordigis-app/app/Services/ReceiptService.php`
- `fordigis-app/app/Http/Controllers/Api/MasterDataApiController.php`

**Estimated scope:** Medium (5 files)

---

### Task 10A: Ekstrak `TaxSettlementService` dari `ReceiptService`
**Temuan:** `#10` (*Should fix*)  
**Description:**
Pindahkan `recordTaxSettlement()` beserta dependency `AuditTrailService` dari `ReceiptService` ke `TaxSettlementService` baru tanpa mengubah kontrak API atau skema database, dan perbaiki PHPDoc return type agar sesuai implementasi aktual (`['pajak' => ...]` atau `['error' => ...]`).

**Acceptance criteria:**
- [x] `TaxSettlementService::recordTaxSettlement()` menangani transaksi setoran pajak (Kode Billing/NTPN) dengan PHPDoc return type yang akurat.
- [x] `ReceiptApiController::taxSettlement()` memanggil `TaxSettlementService::recordTaxSettlement()`.
- [x] Seluruh kontrak JSON & status HTTP tidak berubah.

**Verification:**
- [x] Tests pass: `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/BundleNtpnGateTest.php tests/Feature/TaxSettlementAndSbmIntegrationTest.php --compact`
- [x] Lint pass: `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`

**Dependencies:** Task 9  
**Files likely touched:**
- `fordigis-app/app/Services/TaxSettlementService.php` (baru)
- `fordigis-app/app/Services/ReceiptService.php`
- `fordigis-app/app/Http/Controllers/Api/ReceiptApiController.php`

**Estimated scope:** Small (3 files)

---

### Task 10B: Ekstrak `BundleDocumentService` dari `SettlementService`
**Temuan:** `#10` (*Should fix*)  
**Description:**
Pindahkan `uploadBundleDocument()`, `deleteBundleDocument()`, `getBundleDocumentForPreview()`, `resolveChecklistForBundle()`, `defaultChecklistBagianA`, serta satu sumber kebenaran `assertCanAccessUnitBundle()` & `assertCanMutateUnitBundle()` (termasuk fix null-safety #4) dari `SettlementService` ke `BundleDocumentService`. Injeksikan secara nullable `?BundleDocumentService $bundleDocumentService = null` ke `SettlementService::__construct`.

**Acceptance criteria:**
- [ ] `SettlementApiController` memanggil `BundleDocumentService` untuk upload/delete/preview dokumen bundel.
- [ ] `SettlementService` mendelegasikan checklist & guard unit ke `BundleDocumentService` melalui constructor nullable (kompatibel dengan instansiasi langsung).
- [ ] Tidak ada duplikasi `assertCanAccessUnitBundle()` / `assertCanMutateUnitBundle()`.
- [ ] Seluruh kontrak JSON & status HTTP tidak berubah.

**Verification:**
- [ ] Tests pass: `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Settlement/BundleDocumentConfigTest.php tests/Feature/Settlement/SettlementBundlingTest.php tests/Feature/Settlement/KelurahanLpjBppTest.php --compact`
- [ ] Lint pass: `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`

**Dependencies:** Task 4  
**Files likely touched:**
- `fordigis-app/app/Services/BundleDocumentService.php` (baru)
- `fordigis-app/app/Services/SettlementService.php`
- `fordigis-app/app/Http/Controllers/Api/SettlementApiController.php`

**Estimated scope:** Small (3 files)

---

## Phase 4: Konsistensi Frontend & Verifikasi Akhir

### Task 11: Gunakan `receiptService.js` secara Konsisten
**Temuan:** `#12` (*Nice to have*)  
**Description:**
Hapus duplikasi URL `/api/v1/receipts/*` dan properti mati di `ReceiptDetailDrawer.vue`, `Receipts/Edit.vue`, dan `Receipts/Index.vue` dengan memakai method dari `receiptService.js`, lalu jalankan verifikasi akhir menyeluruh.

**Acceptance criteria:**
- [ ] Di `ReceiptDetailDrawer.vue`, properti `endpoint` mati dan `payload: {}` yang tidak dipakai pada `SUBMIT_PPTK` dihapus.
- [ ] Di `Receipts/Edit.vue`, pemanggilan `axios.get('/api/v1/receipts/' + props.id)` diganti `receiptService.getReceipt(props.id)`, baris berikutnya disesuaikan ke `const data = res?.data;`, dan `import axios from 'axios';` yang tidak terpakai dihapus.
- [ ] Di `Receipts/Index.vue`, `buildExportUrl()` manual diganti `receiptService.getExportUrl(exportParams)` **tanpa menyertakan `per_page`** dan tetap menyertakan `format`.

**Verification:**
- [ ] Build succeeds: `cd fordigis-app && npm run build`
- [ ] Tests pass: `cd fordigis-app && npm run test:js`
- [ ] Manual check: Ekspor Excel/PDF/CSV di `/receipts` dan buka `/receipts/{id}/edit` untuk draft SPPD

**Dependencies:** Task 7B  
**Files likely touched:**
- `fordigis-app/resources/js/Pages/Receipts/Partials/ReceiptDetailDrawer.vue`
- `fordigis-app/resources/js/Pages/Receipts/Edit.vue`
- `fordigis-app/resources/js/Pages/Receipts/Index.vue`

**Estimated scope:** Small (3 files)

---

## Checkpoint 3: Verifikasi Akhir
- [ ] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test` lulus (0 error)
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan test --compact` lulus (`0 failed`)
- [ ] `cd fordigis-app && npm run test:js` lulus
- [ ] `cd fordigis-app && npm run build` lulus tanpa error
