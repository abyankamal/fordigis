# Rencana Eksekusi: Remediasi Menyeluruh Hasil Audit Codebase (`fordigis-app`)

**Spec Referensi:** [full-audit-remediation-spec.md](file:///Users/muhammadabyankamal/proyek/fordigis/docs/specs/full-audit-remediation-spec.md)  
**Checklist Task:** [todo.md](file:///Users/muhammadabyankamal/proyek/fordigis/tasks/todo.md)  
**Keputusan Terkunci:**
- **`#3` (Self-Approval — Opsi A):** Pertahankan larangan *self-verification* di `VerificationService::processAction()`; perbaiki 7 test yang gagal agar memakai user pembuat terpisah; pertahankan `canAutoFinalizeReceipt()`.
- **`#17` (Interface & DTO — Opsi A):** Pertahankan `BudgetReservationServiceInterface` dan `TaxCalculationServiceInterface` (sesuai `CONSTRAINTS.md`); hapus 4 interface lain + migrasi 13 pemanggilnya, dan hapus 2 DTO sekali pakai.
**Environment:** Backend & PHPUnit via container `fordigis-app-sitaliti.app-1` (`pgsql` / SQLite in-memory testing), build frontend via `npm run build` di host macOS.

---

## 1. Peta Fase & Ketergantungan (Phase 1 – Phase 5)

Eksekusi dibagi menjadi **5 Fase** dan **12 Task** berurutan dari **Task 1**, disusun agar meminimalkan *merge conflict* antar file dan memiliki checkpoint terukur:

```text
Phase 1: Integritas Tanggal, Keamanan Sesi, Baseline Test & Otorisasi Backend (Tasks 1–4)
   │  [Task 1, Task 2, Task 3 dapat paralel; Task 4 setelah Task 1 & 3]
   ├── [Checkpoint 1: Pint + Targeted Auth/Security/Api/SPPD Tests]
   │
   ├───────────────────────────────────────────────────────────┐
   ▼                                                           ▼
Phase 2: DB Migrations, Indexes & Docker Prod (Tasks 5–6)   Phase 4: Stabilitas Frontend & UX (Tasks 9–10)
   │  [Task 5 & Task 6 paralel]                                │  [Setelah Task 1 & Task 4 (`subActivities` id)]
   ├── [Checkpoint 2: migrate:fresh + rollback + Pdf Tests]    ├── [Checkpoint 4: npm run build]
   │                                                           │
   ▼                                                           │
Phase 3: PDF, Laporan, Ekspor, SLA & RAK Importer (Tasks 7–8)  │
   │  [Task 7 & Task 8 setelah Task 5]                         │
   ├── [Checkpoint 3: Export/Console/RakImport/SppdPdf Tests]  │
   │                                                           │
   └─────────────────────────────┬─────────────────────────────┘
                                 ▼
Phase 5: Lean Cleanup, Konsolidasi Duplikasi & Verifikasi Akhir (Tasks 11–12)
   │  [Task 11 Backend Cleanup; Task 12 Frontend Cleanup + Regresi]
   └── [Checkpoint 5 (Final): Pint + Full PHPUnit (0 failed) + npm run build]
```

---

## 2. Detail Desain & Risiko per Fase

### Phase 1: Integritas Tanggal, Keamanan Sesi, Baseline Test & Otorisasi Backend (Tasks 1–4)
- **Fokus:** Menutup bug korupsi data (`-1 day` tanggal), celah sesi *remember-me*, otorisasi lintas unit/oracle SPPD, *race condition* controller, serta menghijaukan kembali 7 test merah di `main`.
- **Urutan:**
  - **Task 1 (`#3`, `#1`):** Pisahkan user pembuat vs `$verifier` di `VerificationActionTest` (6) & `DashboardApiTest` (1) + tambah test self-verification; ubah cast `'date'` → `'date:Y-m-d'` di 5 model dan rapikan pemformatan tanggal di 5 file Vue.
  - **Task 2 (`#2`, `#15` login, `M9`):** Perbaiki rotasi `remember_token` via `forceFill()` di `PasswordController` & `UserManagementApiController`; tambah `throttle:20,1` pada `POST /login`; whitelist atribut user di `HandleInertiaRequests` (buang relasi Spatie & `rak_phase` mati).
  - **Task 3 (`#6`, `#7`, `#8`, `M7`):** Batasi `PegawaiApiController` write dengan `canInputCrossUnit()`, cek `hasForeignUnitPegawai()` pada `convertToKuitansi()` & `linkKuitansi()`, sanitasi `exclude_*` lintas unit di `checkConflicts()`/`checkConflict()`, pindahkan guard `canMutate()` ke `UpdateSppdAssignmentRequest::authorize()` (return `true` bila record `null` agar 404), jaga `PptkSubkegiatanAssignment` di `UserManagementApiController::update()`, serta selaraskan middleware `routes/web.php` & `routes/api.php` (pertahankan `isSkpdWide()` di `/budget-management`).
  - **Task 4 (`#4`, `#5`, `#9`, `#19` envelope, `M1`–`M6`):** Perbaiki penanganan `ValidationException`/`InvalidArgumentException` dan status HTTP (`VerificationApiController`, `SppdAssignmentApiController`, `SettlementApiController`, `ReceiptWorkflowApiController`, `ReceiptApiController`), id komposit `BudgetApiController::subActivities()`, `filled()` untuk query param kosong, `storeBundleDocument()` & `PegawaiApiController::destroy()` transaksional + lock, `updateReceipt()` cleanup file, `->where(..., '[0-9]{1,18}')` & rute `bundles/{id}`, serta `ApiResponseTrait`.
- **Risiko & Mitigasi:** Mengubah cast `'date'` → `'date:Y-m-d'` memengaruhi format string JSON; jalankan test penuh API & SPPD di Checkpoint 1 untuk memastikan tidak ada assertion test yang mengharapkan format ISO UTC.

### Phase 2: Database Migrations, Indexes & Docker Produksi (Tasks 5–6)
- **Fokus:** Memperkuat performa query dengan index komposit, menyelesaikan constraint `NOT VALID` secara aman, memperbaiki rollback SQLite, dan mengamankan setup container produksi.
- **Urutan:**
  - **Task 5 (`#13` indexes, `M15`):** Buat migrasi baru `2026_12_12_000001_add_performance_indexes_and_validate_constraints.php` dengan guard `DB::getDriverName() === 'pgsql'` dan query pra-cek sebelum `VALIDATE CONSTRAINT`. Perbaiki **hanya `down()`** migrasi yang rusak di SQLite dan truncate username backfill 60 karakter di `2026_11_17_000001`.
  - **Task 6 (`#10`, `#15` PDF headers, `#16`):** Tambah `Cache-Control: private, no-store, max-age=0` pada `ControlSheetPdfController` & `SppdAssignmentController::pdf()`; set `withoutOverlapping(10)` di `routes/console.php`; dokumentasikan `TRUSTED_PROXIES` di `.env.production.example`; ubah `Dockerfile` ke multi-stage dan pasang named volume `fordigis-storage:/var/www/html/storage/app` di `docker-compose.prod.yml`.
- **Risiko & Mitigasi:** Jangan pernah mengubah blok `up()` migrasi yang sudah berjalan di produksi; pastikan `VALIDATE CONSTRAINT` dilewati + di-log bila ada data legacy kotor.

### Phase 3: PDF, Laporan, Ekspor, SLA & RAK Importer Backend (Tasks 7–8)
- **Fokus:** Memperbaiki ketidakkonsistenan dokumen PDF SPPD/Lembar Kendali, batas memori ekspor Excel, keakuratan SLA & aktor audit, kompatibilitas SQLite, serta keandalan `RakImporterService`.
- **Urutan:**
  - **Task 7 (`#11`, `#18` kop PDF, `M14` PDF & Rekap):** Perbaiki `$payingUnit` di `daftar-nominatif.blade.php`, kop surat & timezone di `lembar-kendali.blade.php` & `rekap-kuitansi.blade.php`, `diffInDays(..., true)` di 3 service SPPD, serta validasi integer ketat & format angka di Rekap Belanja Operasi.
  - **Task 8 (`#13` ekspor/SLA/query, `#14`, `#19` SQLite date, `M8`, `M10`):** Tambah batas aman baris Excel streaming + `whereDate` non-`pgsql`, hilangkan N+1 & duplikasi `SLA_BREACHED` di `CheckSlaBreachCommand`, tambah `AuditTrailService::logSystem()`, migrasikan `RakImporterService::parseXlsxFile()` ke `PhpSpreadsheet`, serta optimalkan `canDeleteReceipt()` & `SppdReportService::buildFilteredQuery()`.
- **Risiko & Mitigasi:** Penggantian parser `RakImporterService` harus mempertahankan struktur output array yang sama persis agar seluruh `RakImportTest` tetap lulus.

### Phase 4: Stabilitas Frontend, Race Guard, UX & Utilitas (Tasks 9–10)
- **Fokus:** Menghilangkan *race condition* async UI, bug pemilihan peserta SPPD/RAK, celah *double-submit*, serta kesalahan utilitas tanggal/rupiah/checklist.
- **Urutan:**
  - **Task 9 (`#12`, `M11`):** Tambah `reqSeq` guard di 9 loader async + `popstate` di `useTableQuery.js`; samakan `validItems` di `Create.vue`; jaga opsi terpilih & cleanup preview di `SppdParticipantsSection.vue`; adaptasi `RAKSelectorModal.vue` ke `id` komposit `unit_id|code`; tambah guard tombol & dialog di `Bundles`, `SppdAssignments`, `Compliance`, `Pegawai`, `ReceiptDetailDrawer`, `RevisionDrawer`, dan `Edit.vue`.
  - **Task 10 (`#18` UI, `M12`, `M13`):** Tambah `SELESAI_SP2D` di `Sppd/Index.vue`, tahun dinamis di `Dashboard`/`Create`/`VerifyReceipt`, perbaiki `Utils/currency.js` (`-0`, `parseRupiah`), `Utils/date.js` (`Date.UTC(..., 12, 0, 0)` + `Asia/Jakarta`), dan `Utils/receiptChecklist.js`.
- **Risiko & Mitigasi:** Sinkronkan perubahan `id` komposit `RAKSelectorModal.vue` dengan `BudgetApiController::subActivities()` (Task 4) agar fitur pilih rekening SPPD Kecamatan langsung berfungsi end-to-end.

### Phase 5: Lean Cleanup, Konsolidasi Duplikasi & Verifikasi Akhir (Tasks 11–12)
- **Fokus:** Memangkas ~900 baris duplikasi & kode mati tanpa mengubah perilaku bisnis, lalu menutup dengan test regresi penuh.
- **Urutan:**
  - **Task 11 (`#17` Lean Backend):** Konsolidasi helper backend (`ensureVerifierSkpd`, file streaming, `sanitizeSpreadsheetCell` + `formatFilterSummary`, `ilike`), bersihkan dead code/status lama/`laravel/breeze`, hapus 2 DTO & 4 interface non-`CONSTRAINTS.md` beserta migrasi 13 file pemanggilnya.
  - **Task 12 (`#17` Lean Frontend + Test Regresi & Verifikasi Akhir):** Ekstrak `useReceiptForm.js`, `Utils/apiError.js`, `Utils/rekening.js`; pakai `GovModal`/`GovPagination`; hapus dead code Vue/JS; tambahkan test regresi untuk temuan Phase 1–4; jalankan Checkpoint Final (`pint --test`, `php artisan test`, `npm run build`).
