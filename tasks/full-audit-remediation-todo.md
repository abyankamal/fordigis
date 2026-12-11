# Task Graph & Checklist Eksekusi: Remediasi Audit Codebase (`fordigis-app`)

**Spec Referensi:** [full-audit-remediation-spec.md](file:///Users/muhammadabyankamal/proyek/fordigis/docs/specs/full-audit-remediation-spec.md)  
**Catatan:** Task disusun berdasarkan dependensi (frontier paralel ditandai `Paralel`). Jangan mulai eksekusi sebelum keputusan terbuka `#3` & `#17` pada Spec dikonfirmasi.

---

## Frontier A (Bisa Dikerjakan Paralel Setelah Konfirmasi Spec)

### Task 1: Perbaiki Serialisasi Tanggal `-1 Day` (Backend Casts + Frontend Formatting)
- **Temuan:** `#1`
- **Files:** `app/Models/{Kuitansi,KuitansiSppdPeserta,SppdAssignment,PengajuanSpj,KuitansiPajak}.php`, `resources/js/Pages/{Receipts/Edit,SppdAssignments/Form,SppdAssignments/Index,SppdAssignments/Show}.vue`, `resources/js/Pages/Receipts/Partials/ReceiptDetailDrawer.vue`
- **Acceptance Criteria:**
  - [ ] Semua 5 model memakai cast `'date:Y-m-d'`.
  - [ ] Edit & simpan ulang kuitansi / SPPD mempertahankan tanggal persis sama.
- **Verify:** `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/SppdAssignmentTest.php tests/Feature/Api/ReceiptApiTest.php` + `npm run build`
- **Dependencies:** Tidak ada

### Task 2: Perbaiki Rotasi `remember_token` & Rate Limit Login
- **Temuan:** `#2`, `#15` (login throttle)
- **Files:** `app/Http/Controllers/Auth/PasswordController.php`, `app/Http/Controllers/Api/UserManagementApiController.php`, `routes/auth.php`
- **Acceptance Criteria:**
  - [ ] `remember_token` tersimpan di DB saat ganti password, reset password, ubah role, atau pindah unit.
  - [ ] `POST /login` memiliki middleware `throttle:20,1`.
- **Verify:** `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Auth/PasswordUpdateTest.php tests/Feature/Auth/AuthenticationTest.php tests/Feature/Security/UserManagementTest.php`
- **Dependencies:** Tidak ada

### Task 3: Perbaiki 7 Test Merah (`VerificationActionTest` & `DashboardApiTest`)
- **Temuan:** `#3`
- **Files:** `tests/Feature/Api/VerificationActionTest.php`, `tests/Feature/Dashboard/DashboardApiTest.php`
- **Acceptance Criteria:**
  - [ ] Seluruh 386+ test lulus (`0 failed`) tanpa menghapus atau melemahkan assertion.
  - [ ] Ada test eksplisit untuk penolakan self-verification (HTTP 422).
- **Verify:** `docker exec fordigis-app-sitaliti.app-1 php artisan test --compact`
- **Dependencies:** Konfirmasi Keputusan `#3`

### Task 4: Tutup Celah Tenant Scoping, Oracle & Assignment PPTK
- **Temuan:** `#6`, `#7`, `#8`, `M7`
- **Files:** `app/Http/Controllers/Api/{PegawaiApiController,SppdAssignmentApiController,SppdReportApiController,UserManagementApiController,RekeningManagementApiController}.php`, `app/Http/Requests/UpdateSppdAssignmentRequest.php`, `routes/{web,api}.php`
- **Acceptance Criteria:**
  - [ ] `BP` ditolak (403) saat mencoba mutate/delete pegawai Kelurahan.
  - [ ] `convertToKuitansi()` & `linkKuitansi()` menolak pegawai lintas unit (403).
  - [ ] `checkConflicts()`/`checkConflict()` mengabaikan `exclude_*` ID milik unit lain.
  - [ ] `UpdateSppdAssignmentRequest` menolak unit lain dengan 403 sebelum validasi peserta.
  - [ ] `PUT /api/v1/users/{id}` tanpa `sub_kegiatan_codes` mempertahankan assignment PPTK.
- **Verify:** `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Security/ tests/Feature/Sppd/PegawaiCrudTest.php tests/Feature/Sppd/SppdScheduleConflictTest.php tests/Feature/SppdAssignmentTest.php`
- **Dependencies:** Tidak ada

### Task 5: Perbaiki Migrasi, Index DB & Rollback SQLite/PostgreSQL
- **Temuan:** `#13` (index), `M15`
- **Files:** `database/migrations/2026_12_11_000001_add_performance_indexes_and_validate_constraints.php` (baru), serta perbaikan `down()` pada `2026_11_25_000002`, `2026_11_28_000001`, `2026_01_01_000021`, `2026_12_10_000001`, dan `2026_11_17_000001`
- **Acceptance Criteria:**
  - [ ] Index `kuitansi(status, tenggat_sla)`, `kuitansi_riwayat(kuitansi_id, action, created_at)`, `kuitansi_sppd_peserta(tanggal_berangkat, tanggal_pulang)` terpasang.
  - [ ] `php artisan migrate:fresh` dan `migrate:rollback` berjalan bersih di SQLite dan PostgreSQL.
- **Verify:** `docker exec fordigis-app-sitaliti.app-1 php artisan migrate:fresh --env=testing` + test suite
- **Dependencies:** Tidak ada

### Task 6: Keamanan HTTP, Proxy Docker & Konfigurasi Produksi
- **Temuan:** `#10`, `#15` (PDF headers), `#16`, `M9`
- **Files:** `app/Http/Controllers/{ControlSheetPdfController,SppdAssignmentController}.php`, `app/Http/Middleware/HandleInertiaRequests.php`, `routes/console.php`, `docker/prod/Dockerfile`, `docker-compose.prod.yml`, `.env.production.example`
- **Acceptance Criteria:**
  - [ ] PDF Lembar Kendali & SPPD menyertakan `Cache-Control: private, no-store, max-age=0`.
  - [ ] `HandleInertiaRequests` tidak mengirim relasi Spatie `roles`/`permissions` ke frontend.
  - [ ] `withoutOverlapping(10)` di `routes/console.php`; `TRUSTED_PROXIES` terdokumentasi; Dockerfile prod multi-stage tanpa `git`/`nodejs`/`composer` di final stage.
- **Verify:** `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Pdf/ tests/Feature/Security/InertiaUserContextTest.php`
- **Dependencies:** Tidak ada

---

## Frontier B (Setelah Task 1 & 4 Selesai atau Paralel Terisolasi)

### Task 7: Perbaiki Bug Validasi, Race Condition & Error Envelope API
- **Temuan:** `#4`, `#5`, `#9`, `#19` (error format), `M1`–`M6`
- **Files:** `app/Http/Controllers/Api/{VerificationApiController,BudgetApiController,PegawaiApiController,MasterComplianceApiController,SppdAssignmentApiController,SettlementApiController,ReceiptWorkflowApiController,ReceiptApiController,UserManagementApiController,RekapBelanjaOperasiReportApiController}.php`, `app/Services/{ReceiptService,SettlementService,ReceiptWorkflowService}.php`, `routes/{api,web}.php`
- **Acceptance Criteria:**
  - [ ] `REVISI_MINOR` SPPD conflict saat verifikasi -> 422 `SPPD_SCHEDULE_CONFLICT` (bukan 500).
  - [ ] `BudgetApiController::subActivities()` mengembalikan `id` komposit `unit_kerja_id|kode_sub_kegiatan`.
  - [ ] `PegawaiApiController::destroy()` & `MasterComplianceApiController::storeBundleDocument()` aman dari race condition.
  - [ ] Query param kosong (`?month=`, `?tahun_anggaran=`), `whereNumber` >18 digit, cleanup file `updateReceipt()`, dan kode status 403/422 konsisten.
- **Verify:** `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Api/ tests/Feature/ComplianceSettingsApiTest.php tests/Feature/Settlement/`
- **Dependencies:** Task 3, Task 4

### Task 8: Perbaiki PDF SPPD/Lembar Kendali, Laporan, Ekspor, SLA & RAK Importer
- **Temuan:** `#11`, `#13`, `#14`, `#18` (kop PDF), `#19` (SQLite date), `M8`, `M10`, `M14`
- **Files:** `resources/views/pdf/sppd/daftar-nominatif.blade.php`, `resources/views/pdf/{lembar-kendali,rekap-kuitansi}.blade.php`, `app/Services/{ReceiptExportService,SppdReportExportService,RekapBelanjaOperasiExportService,RekapBelanjaOperasiReportService,ReceiptQueryService,SppdReportService,SppdPdfService,RakImporterService,AuditTrailService}.php`, `app/Console/Commands/CheckSlaBreachCommand.php`, `app/Models/User.php`
- **Acceptance Criteria:**
  - [ ] Daftar Nominatif SPPD menampilkan Bendahara dari `$rekening->unitKerja`.
  - [ ] `RakImporterService` memakai `PhpSpreadsheet` dan mendukung `inlineStr`, angka terformat, sheet dinamis, serta `$tahunAnggaran`.
  - [ ] `CheckSlaBreachCommand` tidak membuat duplikat `SLA_BREACHED` saat revisi minor ulang, memakai locale `id`, dan `AuditTrailService` tidak mengatribusikan log sistem ke `Auth::user()`.
  - [ ] Ekspor Excel punya batas aman + filter tanggal `whereDate` konsisten di SQLite & PostgreSQL.
- **Verify:** `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Export/ tests/Feature/Console/ tests/Feature/RakImportTest.php tests/Feature/SppdPdfGenerationTest.php tests/Feature/Budget/RekapBelanjaOperasiReportAndExportTest.php`
- **Dependencies:** Task 5

### Task 9: Perbaiki Async Race Guard, Bug Form, Double-Submit & Utilitas Frontend
- **Temuan:** `#12`, `#18` (filter/hardcode), `M11`–`M13`
- **Files:** `resources/js/Components/SppdParticipantsSection.vue`, `resources/js/Composables/useTableQuery.js`, `resources/js/Modules/Gatekeeper/RAKSelectorModal.vue`, `resources/js/Modules/Verification/RevisionDrawer.vue`, `resources/js/Pages/Receipts/{Create,Edit}.vue`, `resources/js/Pages/Receipts/Partials/ReceiptDetailDrawer.vue`, `resources/js/Pages/{Bundles,Compliance,Pegawai,Sppd,Users,Dashboard,MasterRekapBelanjaOperasi,RekapBelanjaOperasi}/Index.vue`, `resources/js/Pages/Budget/Manage.vue`, `resources/js/Pages/SppdAssignments/{Form,Show}.vue`, `resources/js/Pages/Public/VerifyReceipt.vue`, `resources/js/Utils/{currency,date,receiptChecklist}.js`
- **Acceptance Criteria:**
  - [ ] Semua loader asinkron menolak respons usang via `reqSeq`.
  - [ ] `RAKSelectorModal` bekerja saat Kelurahan & Kecamatan punya `kode_sub_kegiatan` sama.
  - [ ] Tidak ada `-0` di `formatRupiah`, tanggal memakai zona `Asia/Jakarta`, checklist `Cukup Kuitansi` sinkron dengan backend, dan seluruh tombol aksi punya guard *in-flight*.
- **Verify:** `cd fordigis-app && npm run build`
- **Dependencies:** Task 1, Task 7 (untuk `id` komposit `subActivities`)

---

## Frontier C (Konsolidasi & Pembersihan Kode — Akhir)

### Task 10: Lean Cleanup & Konsolidasi Duplikasi Backend/Frontend
- **Temuan:** `#17`
- **Files:** `app/Http/Controllers/**`, `app/Services/**`, `app/Contracts/**`, `app/DTOs/**`, `composer.json`, `routes/console.php`, `resources/js/**`
- **Acceptance Criteria:**
  - [ ] Helper kembar (`ensureVerifierSkpd`, private file streaming, `sanitizeSpreadsheetCell`, `ilike` helper, `formatApiError`, `useReceiptForm.js`) sudah terkonsolidasi.
  - [ ] Dead code, `laravel/breeze` (`require-dev`), dan DTO/interface sesuai keputusan `#17` dibersihkan.
  - [ ] `./vendor/bin/pint --test`, `php artisan test --compact`, dan `npm run build` seluruhnya lulus.
- **Verify:**
  - `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`
  - `docker exec fordigis-app-sitaliti.app-1 php artisan test --compact`
  - `cd fordigis-app && npm run build`
- **Dependencies:** Task 1–9
