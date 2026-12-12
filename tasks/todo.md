# Checklist Eksekusi: Remediasi Menyeluruh Hasil Audit Codebase

**Plan Referensi:** [plan.md](file:///Users/muhammadabyankamal/proyek/fordigis/tasks/plan.md)  
**Spec Referensi:** [full-audit-remediation-spec.md](file:///Users/muhammadabyankamal/proyek/fordigis/docs/specs/full-audit-remediation-spec.md)

---

## Phase 1: Integritas Tanggal, Keamanan Sesi, Baseline Test & Otorisasi Backend

### Task 1: Hijaukan 7 Test Merah & Perbaiki Serialisasi Tanggal `-1 Day`
**Temuan:** `#3`, `#1` (*Must fix*)  
**Description:**
1. Pisahkan user pembuat kuitansi (`BPP`/`PPTK_KEC`) dari `$verifier` pada 6 kasus di `VerificationActionTest` dan 1 kasus di `DashboardApiTest`, serta tambahkan 1 test eksplisit bahwa self-verification tetap ditolak HTTP 422.
2. Ubah cast `'date'` menjadi `'date:Y-m-d'` pada 5 model: `Kuitansi`, `KuitansiSppdPeserta`, `SppdAssignment`, `PengajuanSpj`, dan `KuitansiPajak`.
3. Pastikan pemformatan tampilan tanggal di `Receipts/Edit.vue`, `SppdAssignments/{Form,Index,Show}.vue`, dan `ReceiptDetailDrawer.vue` konsisten menggunakan `Y-m-d` / `formatTanggalIndo()`.

**Acceptance criteria:**
- [x] `VerificationActionTest` dan `DashboardApiTest` lulus 100% tanpa melemahkan assertion.
- [x] Seluruh 5 model menserialisasi kolom tanggal sebagai `"YYYY-MM-DD"` (tanpa pergeseran UTC `-1 day`).
- [x] Edit & simpan ulang Kuitansi maupun Penugasan SPPD mempertahankan tanggal persis sama.

**Verification:**
- [x] `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Api/VerificationActionTest.php tests/Feature/Dashboard/DashboardApiTest.php tests/Feature/SppdAssignmentTest.php tests/Feature/Api/ReceiptApiTest.php`
- [x] `cd fordigis-app && npm run build`

**Dependencies:** Tidak ada  
**Files likely touched:**
- `fordigis-app/tests/Feature/Api/VerificationActionTest.php`
- `fordigis-app/tests/Feature/Dashboard/DashboardApiTest.php`
- `fordigis-app/app/Models/{Kuitansi,KuitansiSppdPeserta,SppdAssignment,PengajuanSpj,KuitansiPajak}.php`
- `fordigis-app/resources/js/Pages/Receipts/{Edit.vue,Partials/ReceiptDetailDrawer.vue}`
- `fordigis-app/resources/js/Pages/SppdAssignments/{Form,Index,Show}.vue`

---

### Task 2: Rotasi `remember_token`, Rate Limit Login & Whitelist Props Inertia
**Temuan:** `#2`, `#15` (login throttle), `M9`  
**Description:**
1. Ganti `$user->update(['remember_token' => ...])` di `PasswordController::update()` dan `UserManagementApiController::update()` menggunakan `$user->forceFill(['remember_token' => Str::random(60)])->save()` (atau `setRememberToken()`).
2. Tambahkan `throttle:20,1` pada rute `POST /login` di `routes/auth.php`.
3. Whitelist atribut user di `HandleInertiaRequests::share()` agar relasi Spatie (`roles`, `permissions`) tidak ikut terserialisasi ke frontend, dan hapus pembacaan prop mati `rak_phase` di `GovAppLayout.vue`.

**Acceptance criteria:**
- [x] Perubahan password, reset password, atau perubahan peran/unit merotasi `users.remember_token` di database.
- [x] `POST /login` membatasi maksimal 20 percobaan per menit per IP.
- [x] `page.props.auth.user` tidak lagi mengandung array `roles`/`permissions` Spatie mentah.

**Verification:**
- [x] `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Auth/ tests/Feature/Security/UserManagementTest.php tests/Feature/Security/InertiaUserContextTest.php`

**Dependencies:** Tidak ada  
**Files likely touched:**
- `fordigis-app/app/Http/Controllers/Auth/PasswordController.php`
- `fordigis-app/app/Http/Controllers/Api/UserManagementApiController.php`
- `fordigis-app/routes/auth.php`
- `fordigis-app/app/Http/Middleware/HandleInertiaRequests.php`
- `fordigis-app/resources/js/Layouts/GovAppLayout.vue`

---

### Task 3: Tutup Celah Tenant Scoping, Oracle SPPD & Assignment PPTK
**Temuan:** `#6`, `#7`, `#8`, `M7`  
**Description:**
1. Di `PegawaiApiController` (`store`, `update`, `destroy`), ganti pengecekan `$user->isSkpdWide()` dengan `$user->canInputCrossUnit()` agar `BP` tidak bisa memutasi pegawai Kelurahan.
2. Di `SppdAssignmentApiController`: tambahkan cek `hasForeignUnitPegawai()` di `convertToKuitansi()` dan `linkKuitansi()`; pada `checkConflicts()`, nol-kan `exclude_sppd_assignment_id` dan `exclude_kuitansi_id` jika tidak lolos `canAccess()`/`canAccessReceipt()`.
3. Di `SppdReportApiController::checkConflict()`, nol-kan `exclude_kuitansi_id` jika user tidak lolos `canAccessReceipt()`.
4. Di `UpdateSppdAssignmentRequest::authorize()`, jalankan `canMutate()` sebelum `rules()` (kembalikan `true` bila `SppdAssignment::find(...)` bernilai `null` agar controller mengembalikan **404**, bukan **403**).
5. Di `UserManagementApiController::update()`, sinkronkan `PptkSubkegiatanAssignment` hanya bila `$request->has('sub_kegiatan_codes')` atau `unit_kerja_id` berubah.
6. Selaraskan middleware permission edit/delete di `routes/web.php` (`/receipts/{id}/edit` -> `kuitansi.edit`, `sppd-assignments/{id}/edit` -> `kuitansi.edit`) dan `routes/api.php` (`PUT sppd-assignments/{id}` -> `kuitansi.edit`, `DELETE sppd-assignments/{id}` -> `kuitansi.delete`); pertahankan `isSkpdWide()` di `/budget-management`.

**Acceptance criteria:**
- [x] `BP` ditolak HTTP 403 saat mencoba create/edit/delete pegawai Kelurahan.
- [x] `convertToKuitansi()` & `linkKuitansi()` menolak pegawai lintas unit dengan HTTP 403.
- [x] Probing `exclude_*` milik unit lain di endpoint cek konflik tidak mengubah hasil `has_conflicts`.
- [x] `UpdateSppdAssignmentRequest` memblokir unit lain (403) sebelum validasi pegawai, dan tetap 404 jika ID tidak ada.
- [x] `PUT /api/v1/users/{id}` tanpa `sub_kegiatan_codes` mempertahankan assignment PPTK eksisting.

**Verification:**
- [x] `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Security/ tests/Feature/Sppd/PegawaiCrudTest.php tests/Feature/Sppd/SppdScheduleConflictTest.php tests/Feature/SppdAssignmentTest.php`

**Dependencies:** Tidak ada  
**Files likely touched:**
- `fordigis-app/app/Http/Controllers/Api/{PegawaiApiController,SppdAssignmentApiController,SppdReportApiController,UserManagementApiController}.php`
- `fordigis-app/app/Http/Requests/UpdateSppdAssignmentRequest.php`
- `fordigis-app/routes/{web,api}.php`

---

### Task 4: Perbaiki Bug Validasi, Race Condition, Route Bounds & Error Envelope API
**Temuan:** `#4`, `#5`, `#9`, `#19` (error envelope), `M1`–`M6`  
**Description:**
1. `VerificationApiController::processAction()`: tangkap `ValidationException` -> HTTP 422 `SPPD_SCHEDULE_CONFLICT` + batas `max:2000` pada `notes` & `checklist_results.*.notes`.
2. `BudgetApiController`: kembalikan `'id' => "{$first->unit_kerja_id}|{$first->kode_sub_kegiatan}"` di `subActivities()`; gunakan `$request->filled('month')` di `rakContext()`.
3. `MasterComplianceApiController`: pakai `$request->filled('tahun_anggaran')`; normalisasi `strtoupper(trim(...))` sebelum validasi dan bungkus `storeBundleDocument()` dengan `DB::transaction()` + tangkap `UniqueConstraintViolationException`.
4. `PegawaiApiController`: bungkus `destroy()` dalam `DB::transaction()` + `lockForUpdate()`; perbaiki `is_active` agar `null` tidak dianggap `false` (`$request->input('is_active') !== null`).
5. `SppdAssignmentApiController::store()`: tangkap `InvalidArgumentException` -> HTTP 422 dan bedakan `VALIDATION_ERROR` vs `SPPD_SCHEDULE_CONFLICT`.
6. `ReceiptService::updateReceipt()`: perluas blok `try/catch` cleanup `$newlyStoredPaths` hingga akhir transaksi (`auditTrailService->log()`). `ReceiptApiController::update()`: tambahkan kode `DUPLICATE_RECEIPT_ATTACHMENT` & pisahkan error non-konflik `sppd_peserta`; `validateDraft()`: tambah batas `max:9999999999.99`/`max:9999999999999.99`.
7. `SettlementApiController` & `ReceiptWorkflowApiController::recall()`: ganti deteksi 403 berbasis `str_contains(..., 'tidak berwenang')` dengan pengecekan/exception eksplisit (403 untuk tidak berwenang, 422 untuk validasi format/state).
8. `routes/api.php` & `routes/web.php`: ganti `->whereNumber(...)` menjadi `->where('...', '[0-9]{1,18}')` agar angka >64-bit mengembalikan 404; pastikan rute `bundles/{id}` tidak menelan `bundles/{id}/documents/...`.
9. `UserManagementApiController` & `RekapBelanjaOperasiReportApiController`: seragamkan respons JSON error menggunakan `ApiResponseTrait::errorResponse()`.

**Acceptance criteria:**
- [x] `REVISI_MINOR` bentrok SPPD saat verifikasi mengembalikan HTTP 422 `SPPD_SCHEDULE_CONFLICT`.
- [x] `BudgetApiController::subActivities()` menghasilkan `id` unik per `unit_kerja_id|kode_sub_kegiatan`.
- [x] Parameter `?month=` atau `?tahun_anggaran=` kosong memakai nilai default, bukan `0`.
- [x] ID numerik >18 digit di route mengembalikan 404, bukan HTTP 500.
- [x] Seluruh error API memiliki format `error.code` konsisten.

**Verification:**
- [x] `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Api/ tests/Feature/ComplianceSettingsApiTest.php tests/Feature/Settlement/ tests/Feature/Receipt/`

**Dependencies:** Task 1, Task 3  
**Files likely touched:**
- `fordigis-app/app/Http/Controllers/Api/{VerificationApiController,BudgetApiController,MasterComplianceApiController,PegawaiApiController,SppdAssignmentApiController,ReceiptApiController,SettlementApiController,ReceiptWorkflowApiController,UserManagementApiController,RekapBelanjaOperasiReportApiController}.php`
- `fordigis-app/app/Services/{ReceiptService,SettlementService,ReceiptWorkflowService}.php`
- `fordigis-app/routes/{api,web}.php`

---

## Checkpoint 1: Verifikasi Phase 1
- [x] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test` lulus
- [x] `docker exec fordigis-app-sitaliti.app-1 php artisan test --compact` (`0 failed`)

---

## Phase 2: Database Migrations, Indexes & Infrastruktur Docker Produksi

### Task 5: Tambah Index Performa, Validasi Constraint & Perbaiki Rollback Migrasi
**Temuan:** `#13` (indexes), `M15`  
**Description:**
1. Buat migrasi baru `database/migrations/2026_12_12_000001_add_performance_indexes_and_validate_constraints.php`:
   - Tambah index: `kuitansi(status, tenggat_sla)`, `kuitansi_riwayat(kuitansi_id, action, created_at)`, `kuitansi_sppd_peserta(tanggal_berangkat, tanggal_pulang)`, `kuitansi(anggaran_rekening_id, status, tanggal_transaksi)`.
   - Khusus `DB::getDriverName() === 'pgsql'`:
     - Tambah index `anggaran_rekening(kode_rekening varchar_pattern_ops)`.
     - Untuk 4 constraint `NOT VALID` (`chk_kas_bulan_valid`, `chk_kas_non_negative`, `chk_kuitansi_bulan_valid`, `chk_spj_bulan_valid`), jalankan query pra-cek terlebih dahulu; jalankan `VALIDATE CONSTRAINT` hanya jika 0 baris melanggar (jika ada baris kotor, log peringatan dan lewati agar deploy prod tidak gagal).
     - Ubah FK `anggaran_audit_logs.anggaran_rekening_id` dari `CASCADE` ke `RESTRICT`.
2. Perbaiki **hanya blok `down()`** pada migrasi `2026_11_25_000002`, `2026_11_28_000001`, `2026_01_01_000021`, dan `2026_12_10_000001` agar rollback di SQLite & PostgreSQL bersih, serta pastikan backfill username `2026_11_17_000001` memotong panjang maksimal 60 karakter.

**Acceptance criteria:**
- [ ] Migrasi baru berjalan bersih di PostgreSQL maupun SQLite.
- [ ] `migrate:rollback` berjalan tanpa error index/constraint di SQLite.

**Verification:**
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan migrate:fresh --env=testing`
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/BundleNtpnGateTest.php tests/Feature/Security/UserManagementTest.php`

**Dependencies:** Checkpoint 1  
**Files likely touched:**
- `fordigis-app/database/migrations/2026_12_12_000001_add_performance_indexes_and_validate_constraints.php` (baru)
- `fordigis-app/database/migrations/{2026_01_01_000021,2026_11_17_000001,2026_11_25_000002,2026_11_28_000001,2026_12_10_000001}_*.php`

---

### Task 6: Header Keamanan PDF, Scheduler Lock & Konfigurasi Docker Produksi
**Temuan:** `#10`, `#15` (PDF headers), `#16`  
**Description:**
1. Tambahkan `Cache-Control: private, no-store, max-age=0` dan `Pragma: no-cache` pada respons PDF di `ControlSheetPdfController::download()` dan `SppdAssignmentController::pdf()`.
2. Ubah `withoutOverlapping()` menjadi `withoutOverlapping(10)` di `routes/console.php`.
3. Dokumentasikan `TRUSTED_PROXIES` (subnet bridge Docker) di `.env.production.example`.
4. Perbarui `docker/prod/Dockerfile` menjadi multi-stage build (buat `storage/fonts` sebelum cache, tanpa `git`/`composer`/`nodejs` di final stage) dan perbarui `docker-compose.prod.yml` agar menggunakan **shared named volume** `fordigis-storage:/var/www/html/storage/app` pada `fordigis.app`, `fordigis.scheduler`, dan `fordigis.queue` tanpa bind-mount `.:/var/www/html` read-write.

**Acceptance criteria:**
- [ ] Header `Cache-Control: private, no-store` hadir di unduhan PDF Lembar Kendali & SPPD.
- [ ] Konfigurasi `docker-compose.prod.yml` membagi volume persisten `storage/app` antar ketiga container produksi.

**Verification:**
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Pdf/ tests/Feature/SppdPdfGenerationTest.php`

**Dependencies:** Checkpoint 1 (paralel dengan Task 5)  
**Files likely touched:**
- `fordigis-app/app/Http/Controllers/{ControlSheetPdfController,SppdAssignmentController}.php`
- `fordigis-app/routes/console.php`
- `fordigis-app/.env.production.example`
- `fordigis-app/docker/prod/Dockerfile`
- `fordigis-app/docker-compose.prod.yml`

---

## Checkpoint 2: Verifikasi Phase 2
- [ ] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test` lulus
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan migrate:fresh --env=testing` lulus

---

## Phase 3: PDF, Laporan, Ekspor, SLA & RAK Importer Backend

### Task 7: Perbaikan PDF SPPD/Lembar Kendali & Perhitungan Rekap/Durasi
**Temuan:** `#11`, `#18` (kop PDF), `M14` (PDF & Rekap)  
**Description:**
1. Di `resources/views/pdf/sppd/daftar-nominatif.blade.php`, selesaikan Bendahara dari `$payingUnit = $assignment->rekening?->unitKerja ?? $unit` (konsisten dengan `kwitansi.blade.php`).
2. Di `resources/views/pdf/lembar-kendali.blade.php` dan `rekap-kuitansi.blade.php`, ambil alamat/email kop surat dari `UnitKerja` terkait dan format waktu memakai `Carbon` sesuai `APP_TIMEZONE` (hilangkan hardcode alamat lama dan `date()` manual).
3. Di `SppdPdfService`, `SppdReportService`, dan `SppdReportExportService`, gunakan `diffInDays(..., true)` agar durasi tidak pernah negatif di SQLite (mencegah crash `TerbilangService`).
4. Di `RekapBelanjaOperasiReportService` & controller-nya, validasi `master_rekap_id` / `pos_key` secara ketat (`ctype_digit`/422 bila non-numerik) dan tampilkan 2 desimal pada PDF/Excel Rekap Belanja Operasi saat nilai memiliki pecahan sen.

**Acceptance criteria:**
- [ ] Daftar Nominatif SPPD Kelurahan yang memakai rekening Kecamatan menampilkan nama & NIP Bendahara Kecamatan.
- [ ] Tidak ada crash `TerbilangService` atau perbedaan angka total vs baris pada Rekap Belanja Operasi.

**Verification:**
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/SppdPdfGenerationTest.php tests/Feature/Pdf/ tests/Feature/Budget/RekapBelanjaOperasiReportAndExportTest.php tests/Feature/Sppd/SppdReportAndExportTest.php`

**Dependencies:** Checkpoint 2  
**Files likely touched:**
- `fordigis-app/resources/views/pdf/sppd/daftar-nominatif.blade.php`
- `fordigis-app/resources/views/pdf/{lembar-kendali,rekap-kuitansi,rekap-belanja-operasi}.blade.php`
- `fordigis-app/app/Services/{SppdPdfService,SppdReportService,SppdReportExportService,RekapBelanjaOperasiReportService,RekapBelanjaOperasiExportService}.php`

---

### Task 8: Ekspor Excel Aman Memori, Query SQLite, SLA, Audit & RAK Importer
**Temuan:** `#13` (ekspor/SLA/query), `#14`, `#19` (SQLite date), `M8`, `M10`  
**Description:**
1. Batasi `streamExcelExport()` di `ReceiptExportService` & `SppdReportExportService` (mis. maks 5.000 baris; kembalikan 422 yang mengarahkan ke CSV bila melebihi batas) dan ganti chunking berbasis `OFFSET` menjadi `chunkById` / keyset yang aman.
2. Gunakan `whereDate` pada driver non-`pgsql` di `ReceiptQueryService` dan `RekapBelanjaOperasiReportService::applyKuitansiPeriodFilter()`.
3. Perbaiki `CheckSlaBreachCommand`: hapus N+1 query (`->with('unitKerja')` & preload `riwayat`), gunakan `->locale('id')` pada `translatedFormat`, dan cek duplikasi `SLA_BREACHED` berdasarkan `metadata->tenggat_sla` (bukan `tanggal_verifikasi`). Tambahkan `AuditTrailService::logSystem()` agar event cron selalu mencatat `user_id = null` meski dipanggil saat ada session auth.
4. Ganti parser XML manual di `RakImporterService::parseXlsxFile()` dengan `PhpOffice\PhpSpreadsheet\IOFactory::load()` (mendukung `inlineStr`, angka terformat, sheet pertama dinamis) dan terapkan parameter `$tahunAnggaran`.
5. Optimalkan `User::canDeleteReceipt()` agar memanfaatkan relasi yang sudah di-load (`relationLoaded('pajak')`/`relationLoaded('riwayat')`), dan konsolidasikan subquery `EXISTS` di `SppdReportService::buildFilteredQuery()`.

**Acceptance criteria:**
- [ ] `RakImporterService` mengimpor `.xlsx` dengan sel `inlineStr`, sheet non-`sheet1.xml`, dan angka berformat tanpa korupsi data.
- [ ] `CheckSlaBreachCommand` tidak membuat entri `SLA_BREACHED` ganda pada revisi minor berulang dan memakai bahasa Indonesia + `user_id = null`.
- [ ] Filter rentang tanggal di SQLite menyertakan transaksi pada hari `tanggal_sampai`.

**Verification:**
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Export/ tests/Feature/Console/ tests/Feature/RakImportTest.php tests/Feature/Receipt/ReceiptQueryTest.php tests/Feature/Workflow/SlaMonitoringTest.php`

**Dependencies:** Checkpoint 2 (paralel dengan Task 7)  
**Files likely touched:**
- `fordigis-app/app/Services/{ReceiptExportService,SppdReportExportService,ReceiptQueryService,RekapBelanjaOperasiReportService,AuditTrailService,RakImporterService,SppdReportService}.php`
- `fordigis-app/app/Console/Commands/CheckSlaBreachCommand.php`
- `fordigis-app/app/Models/User.php`

---

## Checkpoint 3: Verifikasi Phase 3
- [ ] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test` lulus
- [ ] Seluruh test Phase 3 lulus tanpa regresi

---

## Phase 4: Stabilitas Frontend, Race Guard, UX & Utilitas

### Task 9: Race Guard Async, Perbaikan Form Kuitansi/SPPD/RAK & Guard Double-Submit
**Temuan:** `#12`, `M11`  
**Description:**
1. Tambahkan `reqSeq` guard pada loader async di `ReceiptDetailDrawer.vue`, `useTableQuery.js` (termasuk `popstate` listener), `RekapBelanjaOperasi/Index.vue`, `Users/Index.vue`, `Budget/Manage.vue`, `Pegawai/Index.vue`, `MasterRekapBelanjaOperasi/Index.vue`, `Sppd/Index.vue`, dan `Compliance/Index.vue`.
2. Di `Receipts/Create.vue`, kirim `validItems` yang sama ke `storeReceipt()` (hilangkan penyisipan baris kosong `"Barang Belanja"` Rp 0).
3. Di `SppdParticipantsSection.vue`, sertakan pegawai yang sedang terpilih pada opsi `<select>` baris masing-masing meski `pegawaiSearch` aktif, dan revoke/clear `groupPhotoPreviewUrl` saat `props.groupPhoto` menjadi `null`.
4. Di `RAKSelectorModal.vue`, gunakan `id` komposit `unit_id|code` dari `BudgetApiController::subActivities()`, tambah `try/catch`, dan sinkronkan `onMounted`.
5. Tambahkan loading/disabled guard & perbaikan dialog: `Bundles/Index.vue` (`Ajukan ke PPK`, reset `selected_kuitansi_ids` & `nomor_spp_sipd`, validasi `https://` pada `external_url`, fallback badge, warning/paginasi >100), `SppdAssignments/Show.vue` (`openConvertModal`), `SppdAssignments/Form.vue` (debounce `runConflictCheck` 300ms + `:min`), `Compliance/Index.vue` & `Pegawai/Index.vue` (toggle/save guard), `ReceiptDetailDrawer.vue` (abaikan `Escape` saat ada `<dialog open>` di atasnya, hapus `console.error`), `RevisionDrawer.vue` (blokir close saat `loading`), dan `Receipts/Edit.vue` (`doc.file_name = null`).

**Acceptance criteria:**
- [ ] Klik/filter cepat tidak menimpa state tabel atau drawer dengan respons API yang lebih lambat.
- [ ] Sub-kegiatan dengan kode kembar antara Kelurahan & Kecamatan tetap dapat dipilih di `RAKSelectorModal`.
- [ ] Seluruh tombol aksi kritis kebal *double-click*.

**Verification:**
- [ ] `cd fordigis-app && npm run build`

**Dependencies:** Task 1, Task 4  
**Files likely touched:**
- `fordigis-app/resources/js/Components/SppdParticipantsSection.vue`
- `fordigis-app/resources/js/Composables/useTableQuery.js`
- `fordigis-app/resources/js/Modules/Gatekeeper/RAKSelectorModal.vue`
- `fordigis-app/resources/js/Modules/Verification/RevisionDrawer.vue`
- `fordigis-app/resources/js/Pages/Receipts/{Create.vue,Edit.vue,Partials/ReceiptDetailDrawer.vue}`
- `fordigis-app/resources/js/Pages/{Bundles,Compliance,Pegawai,Sppd,Users,MasterRekapBelanjaOperasi,RekapBelanjaOperasi}/Index.vue`
- `fordigis-app/resources/js/Pages/Budget/Manage.vue`
- `fordigis-app/resources/js/Pages/SppdAssignments/{Form,Show}.vue`

---

### Task 10: Perbaiki Utilitas Currency/Date/Checklist & Label Hardcode Frontend
**Temuan:** `#18` (filter/tahun UI), `M12`, `M13`  
**Description:**
1. `Pages/Sppd/Index.vue`: tambahkan `SELESAI_SP2D` ke `statusOptions` dan `getStatusBadgeVariant()`.
2. `Pages/Dashboard.vue`, `Pages/Receipts/Create.vue`, `Pages/Public/VerifyReceipt.vue`: ganti tahun hardcode `2026` dengan `dashboardData.meta.fiscal_year` / tahun dinamis.
3. `Utils/currency.js`: cegah `-0` di `formatRupiah(-0.1)` dan amankan `parseRupiah()` terhadap string desimal API.
4. `Utils/date.js`: konstruksi tanggal murni `YYYY-MM-DD` via `new Date(Date.UTC(y, m - 1, day, 12, 0, 0))` dan format dengan `timeZone: 'Asia/Jakarta'` di `todayLocalIso()` & `formatTanggalIndo()`.
5. `Utils/receiptChecklist.js`: normalisasi kode kategori (`B1_ATK` -> `B.1`) dan samakan fallback `applyCukupKuitansiMode()` dengan `VerificationService::resolveEffectiveRequiredItemIds()`.

**Acceptance criteria:**
- [ ] `formatRupiah(-0.1)` menghasilkan `"Rp 0"`, bukan `"Rp -0"`.
- [ ] `formatTanggalIndo('2026-06-15')` menampilkan `15 Juni 2026` di semua zona waktu browser (WIB/WITA/WIT).
- [ ] Aturan checklist mode Cukup Kuitansi di frontend 100% sinkron dengan backend.

**Verification:**
- [ ] `cd fordigis-app && npm run build`

**Dependencies:** Task 9  
**Files likely touched:**
- `fordigis-app/resources/js/Pages/{Sppd/Index,Dashboard,Receipts/Create,Public/VerifyReceipt}.vue`
- `fordigis-app/resources/js/Utils/{currency,date,receiptChecklist}.js`

---

## Checkpoint 4: Verifikasi Phase 4
- [ ] `cd fordigis-app && npm run build` berhasil tanpa error/warning baru

---

## Phase 5: Lean Cleanup, Konsolidasi Duplikasi & Verifikasi Akhir

### Task 11: Lean Cleanup & Konsolidasi Backend
**Temuan:** `#17` (Backend + Keputusan Terkunci `#17`)  
**Description:**
1. Konsolidasikan helper yang berulang: `ensureVerifierSkpd` (1 trait/method), streaming file privat + security headers (1 helper/concern), `sanitizeSpreadsheetCell()` + `formatFilterSummary()` (1 trait/helper ekspor), dan `ilike`/`like` query helper.
2. Hapus lookup inline duplikat di `ReceiptWorkflowApiController::submit()`, gunakan `paginateFromRequest()` secara konsisten (atau rapikan jika diganti), bersihkan sisa `MENUNGGU_LURAH`/`TERVERIFIKASI` di query/komponen yang tidak lagi dipakai, hapus command `inspire` di `routes/console.php`, `app/Services/.gitkeep`, serta `laravel/breeze` dari `composer.json` (`require-dev`).
3. Sesuai keputusan `#17`: pertahankan `BudgetReservationServiceInterface` & `TaxCalculationServiceInterface`; hapus 2 DTO (`BudgetContextData`, `TaxCalculationResult`) dan 4 interface lain (`ControlSheetGeneratorServiceInterface`, `RakImporterServiceInterface`, `SettlementServiceInterface`, `VerificationServiceInterface`), lalu migrasikan seluruh 13 pemanggilnya (`AppServiceProvider`, `ImportRakCommand`, `SettlementApiController`, `VerificationApiController`, `ControlSheetPdfController`, `QrVerificationPublicController`, dan 7 file test terkait) ke kelas service konkret.

**Acceptance criteria:**
- [ ] Tidak ada lagi duplikasi `ensureVerifierSkpd`, private file streaming, `sanitizeSpreadsheetCell`, atau `ilike` switch.
- [ ] `BudgetReservationServiceInterface` & `TaxCalculationServiceInterface` tetap utuh sesuai `CONSTRAINTS.md`; 4 interface lain & 2 DTO terhapus bersih tanpa broken DI.

**Verification:**
- [ ] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan test --compact`

**Dependencies:** Checkpoint 3  
**Files likely touched:**
- `fordigis-app/app/Contracts/*`, `fordigis-app/app/DTOs/*`, `fordigis-app/app/Providers/AppServiceProvider.php`
- `fordigis-app/app/Http/Controllers/**`, `fordigis-app/app/Services/**`, `fordigis-app/app/Console/Commands/ImportRakCommand.php`
- `fordigis-app/composer.json`, `fordigis-app/routes/console.php`
- `fordigis-app/tests/Feature/{Api/VerificationActionTest,Audit/AuditTrailTest,Dashboard/DashboardApiTest,Pdf/ControlSheetPdfTest,Public/QrVerificationPublicTest,RakImportTest,Settlement/SettlementBundlingTest}.php`

---

### Task 12: Lean Cleanup Frontend, Penambahan Test Regresi & Verifikasi Akhir
**Temuan:** `#17` (Frontend) + verifikasi menyeluruh  
**Description:**
1. Ekstrak logika pajak + SPPD `FormData` yang kembar antara `Receipts/Create.vue` & `Receipts/Edit.vue` ke composable `useReceiptForm.js`; ekstrak `formatApiError` ke `Utils/apiError.js` dan filter rekening B.4 ke `Utils/rekening.js`.
2. Gunakan `GovModal.vue` dan `GovPagination.vue` menggantikan modal/paginasi manual; hapus dead code (`parseDecimalAmount`, `linkKuitansi`, `ReceiptDetailDrawer`, `Verification/Workspace`, `Verification/Index`, `RevisionDrawer`, `GovAppLayout`, `Auth/Login`, `Profile/Edit`).
3. Tambahkan test regresi PHPUnit untuk temuan utama & minor baru (rotasi `remember_token`, BP blocked on Pegawai Kelurahan, `convertToKuitansi` foreign unit, oracle `exclude_*`, `REVISI_MINOR` SPPD conflict 422, empty query param `?month=`, `whereNumber` >18 digit, duplicate `SLA_BREACHED`, `RakImporterService` `inlineStr`, dan `daftar-nominatif` Bendahara).
4. Jalankan seluruh verifikasi akhir (`pint --test`, `php artisan test`, `npm run build`).

**Acceptance criteria:**
- [ ] Seluruh duplikasi dan dead code frontend dari spec terhapus bersih.
- [ ] Seluruh test regresi baru tertulis dan lulus.
- [ ] Pint, seluruh PHPUnit suite, dan Vite production build lulus 100%.

**Verification:**
- [ ] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan test --compact`
- [ ] `cd fordigis-app && npm run build`

**Dependencies:** Task 10, Task 11  
**Files likely touched:**
- `fordigis-app/resources/js/**`
- `fordigis-app/tests/Feature/**` & `fordigis-app/tests/Unit/**`

---

## Checkpoint 5: Verifikasi Akhir
- [ ] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test` lulus (0 error)
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan test --compact` lulus (`0 failed`)
- [ ] `cd fordigis-app && npm run build` lulus tanpa error
