# Spec: Remediasi Menyeluruh Hasil Audit Codebase (`fordigis-app`) — V1

> **Status:** Approved (Keputusan `#3` & `#17` terkunci: Opsi A)  
> **Sumber:** Hasil `/ponytail-audit` pada branch `main` (`264e3af`) di repositori `fordigis-app`.  
> **Total Cakupan:** **19 temuan utama** (`#1`–`#19`) + **15 kelompok temuan minor** (`M1`–`M15`), dikelompokkan ke dalam **6 Workstream (WS-1 s.d. WS-6)** agar dapat dieksekusi bertahap dan paralel per domain.

---

## Objective

Menutup seluruh bug fungsional, celah otorisasi lintas unit, *race condition*, risiko skalabilitas/OOM ekspor, ketidakkonsistenan konfigurasi Docker produksi, serta duplikasi/kode mati di backend & frontend **tanpa mengubah invarian finansial pada `CONSTRAINTS.md`**.

---

## Keputusan Terkunci

1. **Kebijakan Self-Approval (`#3` — Opsi A):** Pertahankan larangan *self-verification* di `VerificationService::processAction()`, perbaiki 7 test yang gagal (`VerificationActionTest` & `DashboardApiTest`) agar memakai user pembuat terpisah, serta pertahankan `canAutoFinalizeReceipt()` sesuai desain existing.
2. **Kontrak Interface & DTO (`#17` — Opsi A):** Pertahankan `BudgetReservationServiceInterface` dan `TaxCalculationServiceInterface` sesuai [CONSTRAINTS.md](file:///Users/muhammadabyankamal/proyek/fordigis/fordigis-app/CONSTRAINTS.md#L52-L53); hapus 4 interface lain di `app/Contracts/` dan 2 DTO sekali pakai (`BudgetContextData`, `TaxCalculationResult`).

---

## Tech Stack & Verification Commands

- **Backend:** PHP 8.3, Laravel 12, PostgreSQL 16 (prod/test) & SQLite (dev/CI fallback)
- **Frontend:** Vue 3, Inertia.js, Vite 6, Tailwind CSS
- **Perintah Verifikasi:**
  - Lint PHP: `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`
  - Test Suite: `docker exec fordigis-app-sitaliti.app-1 php artisan test --compact`
  - Build Frontend: `cd fordigis-app && npm run build`

---

## Workstream 1: Integritas Data, Keamanan Sesi & Otorisasi Lintas Unit (Must Fix)

### 1.1 Perbaikan Serialisasi Tanggal `-1 Day` (`#1`)
- **Target:** `app/Models/{Kuitansi,KuitansiSppdPeserta,SppdAssignment,PengajuanSpj,KuitansiPajak}.php`, `resources/js/Pages/{Receipts/Edit,SppdAssignments/Form,SppdAssignments/Index,SppdAssignments/Show}.vue`, `resources/js/Pages/Receipts/Partials/ReceiptDetailDrawer.vue`
- **Perubahan:** Ubah seluruh cast `'date'` menjadi `'date:Y-m-d'` agar JSON API tidak mengirim timestamp UTC (`T17:00:00.000000Z`) di zona waktu `Asia/Jakarta`. Pastikan tampilan tanggal di `SppdAssignments/{Index,Show}.vue` dan `ReceiptDetailDrawer.vue` diformat melalui `Utils/date.js`.
- **Kriteria Terima:** Edit & simpan ulang Kuitansi/SPPD tidak menggeser tanggal transaksi, berangkat, kembali, atau penetapan.

### 1.2 Rotasi `remember_token` & Keamanan Auth (`#2`, `#15`)
- **Target:** `app/Http/Controllers/Auth/PasswordController.php`, `app/Http/Controllers/Api/UserManagementApiController.php`, `routes/auth.php`
- **Perubahan:**
  - Ganti `$user->update(['remember_token' => ...])` menjadi `$user->forceFill(['remember_token' => Str::random(60)])->save()` (atau `setRememberToken()`) agar token tidak dibuang oleh `$fillable`.
  - Tambahkan `throttle:20,1` per-IP pada `POST /login` di `routes/auth.php` untuk mencegah *password spraying*.

### 1.3 Baseline Test Suite Hijau (`#3`)
- **Target:** `tests/Feature/Api/VerificationActionTest.php`, `tests/Feature/Dashboard/DashboardApiTest.php`
- **Perubahan:** Gunakan user pembuat (`BPP`/`PPTK_KEC`) yang berbeda dari `$verifier` pada 7 test yang gagal, serta tambahkan 1 test eksplisit yang memverifikasi bahwa self-verification tetap ditolak HTTP 422.

### 1.4 Penutupan Celah Tenant & Oracle SPPD/Pegawai (`#6`, `#7`, `#8`, `M7`)
- **Target:**
  - `app/Http/Controllers/Api/PegawaiApiController.php`: Gunakan `$user->canInputCrossUnit()` (bukan `isSkpdWide()`) untuk aksi tulis (`store`, `update`, `destroy`) sehingga `BP` tidak dapat mengubah/menghapus pegawai Kelurahan.
  - `app/Http/Controllers/Api/SppdAssignmentApiController.php`: Tambahkan pengecekan `hasForeignUnitPegawai()` di `convertToKuitansi()` dan `linkKuitansi()`. Pada `checkConflicts()`, nol-kan `exclude_sppd_assignment_id` / `exclude_kuitansi_id` jika gagal `canAccess()`.
  - `app/Http/Controllers/Api/SppdReportApiController.php`: Pada `checkConflict()`, nol-kan `exclude_kuitansi_id` jika gagal `canAccessReceipt()`.
  - `app/Http/Requests/UpdateSppdAssignmentRequest.php`: Jalankan pengecekan `canMutate()` di `authorize()` sebelum `rules()` berjalan agar tidak membocorkan status `pegawai_id` lintas unit (kembalikan `true` bila record `null` agar controller tetap mengembalikan **404**, bukan **403**).
  - `app/Http/Controllers/Api/UserManagementApiController.php`: Sinkronkan `PptkSubkegiatanAssignment` hanya jika `$request->has('sub_kegiatan_codes')` atau `unit_kerja_id` berubah.
  - `routes/web.php` & `routes/api.php`: Selaraskan middleware permission `edit`/`delete` (`kuitansi.edit` untuk update, `kuitansi.delete` untuk destroy); pertahankan `isSkpdWide()` pada `/budget-management` agar akun `BP` (yang punya `budget.manage`) tidak terblokir saat `unit_kerja_id === null`.

### 1.5 Perbaikan HTTP Status, Race Condition & Validasi Backend (`#4`, `#5`, `#9`, `M1`–`M6`)
- **Target & Perubahan:**
  - `VerificationApiController::processAction()`: Tangkap `ValidationException` -> HTTP 422 (`SPPD_SCHEDULE_CONFLICT`).
  - `BudgetApiController::subActivities()`: Kembalikan `'id' => "{$first->unit_kerja_id}|{$first->kode_sub_kegiatan}"` agar tidak kolisi dengan SPPD Kecamatan.
  - `PegawaiApiController`: Bungkus `destroy()` dalam `DB::transaction()` + `lockForUpdate()`; perbaiki `is_active` agar `null` tidak dianggap `false` (`$request->input('is_active') !== null`).
  - `MasterComplianceApiController::storeBundleDocument()`: Normalisasi `strtoupper(trim(...))` sebelum validasi; bungkus dengan `DB::transaction()` + lock/retry `UniqueConstraintViolationException`.
  - **M1:** Gunakan `filled()` (bukan default arg `input($key, $default)`) untuk `?tahun_anggaran=` dan `?month=` di `MasterComplianceApiController` & `BudgetApiController`.
  - **M2:** Ganti `->whereNumber(...)` dengan `->where('...', '[0-9]{1,18}')` di `routes/api.php` & `routes/web.php` agar angka >64-bit mengembalikan 404, bukan HTTP 500; untuk `bundles/{id}`, gunakan ID numerik atau batasi pola `nomor_bundel` agar tidak menelan rute `bundles/{id}/documents/...`.
  - **M3:** Tangkap `InvalidArgumentException` di `SppdAssignmentApiController::store()` (HTTP 422) dan pisahkan kode error `VALIDATION_ERROR` vs `SPPD_SCHEDULE_CONFLICT`.
  - **M4:** Perluas `try/catch` cleanup `$newlyStoredPaths` di `ReceiptService::updateReceipt()` hingga akhir transaksi (termasuk `auditTrailService->log()`).
  - **M5:** Ganti deteksi 403 berbasis `str_contains($e->getMessage(), 'tidak berwenang')` di `SettlementApiController` & `ReceiptWorkflowApiController::recall()` dengan exception khusus atau pengecekan eksplisit agar tidak salah mengembalikan 422/403.
  - **M6:** Tambahkan `DUPLICATE_RECEIPT_ATTACHMENT` pada `ReceiptApiController::update()`, `max:9999999999.99`/`max:9999999999999.99` di `validateDraft()`, dan `max:2000` pada `notes` di `VerificationApiController`.

---

## Workstream 2: Stabilitas Frontend, Sinkronisasi Kontrak & UX (`#12`, `#18`, `M11`–`M13`)

### 2.1 Race Guard & Perbaikan Form (`#12`)
- **Sequence Guard (`reqSeq`):** Tambahkan pada loader asinkron di `ReceiptDetailDrawer.vue`, `useTableQuery.js` (termasuk `popstate` listener), `RekapBelanjaOperasi/Index.vue`, `Users/Index.vue`, `Budget/Manage.vue`, `Pegawai/Index.vue`, `MasterRekapBelanjaOperasi/Index.vue`, `Sppd/Index.vue`, dan `Compliance/Index.vue`.
- **Form Kuitansi & SPPD:**
  - `Receipts/Create.vue`: Gunakan `validItems` yang sama pada `storeReceipt()` agar tidak mengirim baris kosong sebagai `"Barang Belanja"` Rp 0.
  - `SppdParticipantsSection.vue`: Pastikan pegawai yang sudah terpilih di suatu baris tetap muncul di `<select>` baris tersebut meski `pegawaiSearch` aktif; bersihkan `groupPhotoPreviewUrl` saat `props.groupPhoto` menjadi `null`.
  - `RAKSelectorModal.vue`: Sesuaikan pemilihan sub-kegiatan menggunakan `s.id` komposit (`unit_id|code`), tambahkan `try/catch`, dan sinkronkan `onMounted`.

### 2.2 Guard Double-Submit, Dialog & Utilitas (`M11`–`M13`, `#18`)
- **Double-submit & Dialog (`M11`):**
  - Tambahkan loading/disabled guard pada tombol `Ajukan ke PPK` (`Bundles/Index.vue`), `openConvertModal` (`SppdAssignments/Show.vue`), `handleToggleBundleDocField`/`saveEditDocName` (`Compliance/Index.vue`), dan `toggleActiveStatus` (`Pegawai/Index.vue`).
  - `Bundles/Index.vue`: Reset `selected_kuitansi_ids` saat buka modal buat baru, reset `nomor_spp_sipd` setelah submit, validasi `https://` pada `external_url` sebelum render `href`, tambah fallback status badge, dan perbaiki paginasi/peringatan jika >100 kuitansi.
  - `SppdAssignments/Form.vue`: Debounce `runConflictCheck` (300ms) dan tambah `:min="form.tanggal_berangkat"` pada `tanggal_kembali`.
  - `ReceiptDetailDrawer.vue`: Abaikan tombol `Escape` bila ada `<dialog open>` di atasnya; hapus `console.error` mentah (`ReceiptDetailDrawer.vue`, `Verification/Workspace.vue`).
  - `RevisionDrawer.vue`: Blokir tutup drawer saat `loading === true`.
  - `Receipts/Edit.vue`: Perbaiki `doc.fileName` -> `doc.file_name = null`.
- **Utilitas (`M12`, `M13`):**
  - `Utils/currency.js`: Cegah `-0` pada `formatRupiah(-0.1)` dan amankan `parseRupiah()` terhadap string desimal (`"1000.00"`).
  - `Utils/date.js`: Paksa `timeZone: 'Asia/Jakarta'` pada `todayLocalIso()` & `formatTanggalIndo()`, dan konstruksi tanggal murni `YYYY-MM-DD` sebagai `new Date(Date.UTC(y, m - 1, day, 12, 0, 0))` agar browser di WITA/WIT tidak mengalami pergeseran `-1 hari`.
  - `Utils/receiptChecklist.js`: Normalisasi kode kategori (`B1_ATK` -> `B.1`) dan samakan fallback `applyCukupKuitansiMode()` dengan `VerificationService::resolveEffectiveRequiredItemIds()`.
- **Filter & Label Hardcode (`#18`):** Tambahkan `SELESAI_SP2D` di `Pages/Sppd/Index.vue`; pakai `dashboardData.meta.fiscal_year` di `Dashboard.vue`, tahun dinamis di `Create.vue` & `VerifyReceipt.vue`.

---

## Workstream 3: PDF, Laporan, Ekspor, SLA & Skalabilitas (`#11`, `#13`, `#14`, `#19`, `M8`, `M10`, `M14`)

### 3.1 Perbaikan PDF & Kop Surat (`#11`, `#18`, `M14`)
- `resources/views/pdf/sppd/daftar-nominatif.blade.php`: Ambil `$payingUnit = $assignment->rekening?->unitKerja ?? $unit` untuk blok tanda tangan Bendahara.
- `resources/views/pdf/lembar-kendali.blade.php` & `rekap-kuitansi.blade.php`: Gunakan data unit kerja dinamis (alamat/email resmi & unit kelurahan) serta format waktu `Carbon` sesuai `APP_TIMEZONE`.
- `SppdPdfService.php`, `SppdReportService.php`, `SppdReportExportService.php`: Gunakan `diffInDays(..., true)` (absolut) agar tanggal terbalik di SQLite tidak memicu `InvalidArgumentException` pada `TerbilangService`.

### 3.2 Perbaikan Query, Ekspor & SLA (`#13`, `#14`, `#19`, `M8`, `M10`, `M14`)
- **Ekspor:** Batasi baris maksimal pada `streamExcelExport()` (mis. 5.000 baris dengan pesan HTTP 422 untuk mengarahkan ke CSV) agar tidak OOM pada `memory_limit = 256M`; seragamkan `sanitizeSpreadsheetCell()` ke satu helper bersama; seragamkan format desimal Rekap Belanja Operasi (2 desimal saat ada sen) dan validasi integer ketat pada `master_rekap_id`/`pos_key`.
- **SQLite & Filter Tanggal (`#19`):** Gunakan `whereDate` pada driver non-`pgsql` di `ReceiptQueryService` & `RekapBelanjaOperasiReportService`; seragamkan respons error JSON via `ApiResponseTrait` di `UserManagementApiController` & `RekapBelanjaOperasiReportApiController`.
- **SLA & Audit (`#13`, `M10`, `M14`):**
  - `CheckSlaBreachCommand`: Eager-load & batch-check tanpa N+1, pakai `->locale('id')` saat format tanggal, dan cek duplikasi `SLA_BREACHED` berdasarkan `metadata->tenggat_sla` (bukan `tanggal_verifikasi`).
  - `AuditTrailService::log()`: Tambah opsi/parameter eksplisit atau gunakan `null` langsung saat dipanggil sebagai aktor sistem (`logSystem()`) agar tidak menarik `Auth::user()`.
- **RAK Importer (`#14`):** Ganti `parseXlsxFile()` manual dengan `PhpOffice\PhpSpreadsheet\IOFactory::load()` dan gunakan parameter `$tahunAnggaran`.
- **Query Performance (`M8`, `#13`):** Hindari 4 query `EXISTS` pada `ReceiptApiController::show()` dengan memanfaatkan relasi yang sudah di-eager-load di `canDeleteReceipt()`; konsolidasikan query `SppdReportService::buildFilteredQuery()`.

---

## Workstream 4: Database Migrations & Indexes (`#13`, `M15`)

- Buat migrasi baru (jangan ubah `up()` migrasi historis yang sudah jalan di prod) untuk:
  1. Menambah index yang hilang: `kuitansi(status, tenggat_sla)`, `kuitansi_riwayat(kuitansi_id, action, created_at)`, `kuitansi_sppd_peserta(tanggal_berangkat, tanggal_pulang)`, `kuitansi(anggaran_rekening_id, status, tanggal_transaksi)`, dan `anggaran_rekening.kode_rekening` dengan `varchar_pattern_ops` (khusus `DB::getDriverName() === 'pgsql'`).
  2. Menjalankan `VALIDATE CONSTRAINT` khusus `pgsql` pada 4 constraint `NOT VALID` dari `2026_12_10_000001` **hanya** setelah query pra-cek memastikan 0 baris melanggar (jika ada baris kotor, log/laporkan dan lewati validasi constraint tersebut agar deploy prod tidak abort).
  3. Mengubah FK `anggaran_audit_logs.anggaran_rekening_id` dari `CASCADE` ke `RESTRICT` di PostgreSQL agar jejak audit tidak ikut terhapus.
- Perbaiki **hanya blok `down()`** pada migrasi yang rusak saat rollback di SQLite (`2026_11_25_000002`, `2026_11_28_000001`, `2026_01_01_000021`, `2026_12_10_000001`) serta truncate 60 karakter pada `2026_11_17_000001` (untuk fresh/test).

---

## Workstream 5: Keamanan HTTP, Infrastruktur & Docker Produksi (`#10`, `#15`, `#16`, `M9`)

- **Cache Headers (`#15`):** Tambahkan `Cache-Control: private, no-store, max-age=0` pada `ControlSheetPdfController::download()` dan `SppdAssignmentController::pdf()`.
- **Inertia Props (`M9`):** Whitelist atribut user di `HandleInertiaRequests.php` agar relasi Spatie (`roles`, `permissions`) tidak ikut terserialisasi di setiap respons halaman.
- **Docker & Config (`#10`, `#16`):**
  - Tambahkan contoh `TRUSTED_PROXIES` subnet Docker di `.env.production.example`.
  - Ubah `Schedule::command('sitaliti:check-sla')->hourly()->withoutOverlapping(10);` di `routes/console.php`.
  - Pastikan `storage/fonts` ada sebelum `config:cache` (tambahkan di image atau entrypoint sebelum cache) pada `docker/prod/Dockerfile` & `docker-compose.prod.yml`; gunakan multi-stage build agar image produksi tidak berisi `git`/`composer`/`nodejs`, tidak me-mount `.git`/`.env` secara *read-write*, dan pasang **shared named volume** `fordigis-storage:/var/www/html/storage/app` di `fordigis.app`, `fordigis.scheduler`, serta `fordigis.queue` agar file upload tidak hilang antar container/rebuild.

---

## Workstream 6: Lean Cleanup & Konsolidasi Duplikasi (`#17`)

- **Backend:**
  - Ekstrak trait/helper untuk: `ensureVerifierSkpd` (1 tempat), streaming file privat + security headers (1 helper/controller concern), `sanitizeSpreadsheetCell()` & `formatFilterSummary()`, dan driver `ilike`/`like` helper.
  - Hapus lookup duplikat di `ReceiptWorkflowApiController::submit()`, gunakan `paginateFromRequest()` atau hapus macro tak terpakai di `AppServiceProvider`, bersihkan sisa status `MENUNGGU_LURAH`/`TERVERIFIKASI` (bila sudah tidak dipakai di test), hapus `inspire` di `routes/console.php`, `app/Services/.gitkeep`, dan `laravel/breeze` dari `composer.json` (`require-dev`).
  - *(Sesuai keputusan `#17`)* Hapus 2 DTO sekali pakai (`BudgetContextData`, `TaxCalculationResult`) dan 4 interface selain `BudgetReservationServiceInterface` & `TaxCalculationServiceInterface`, sekaligus migrasi seluruh 13 pemanggilnya (`AppServiceProvider`, `ImportRakCommand`, `SettlementApiController`, `VerificationApiController`, `ControlSheetPdfController`, `QrVerificationPublicController`, dan 7 file test terkait) ke kelas service konkret.
- **Frontend:**
  - Ekstrak logika pajak + SPPD `FormData` yang kembar antara `Receipts/Create.vue` dan `Receipts/Edit.vue` ke composable `useReceiptForm.js`.
  - Ekstrak `formatApiError` ke `Utils/apiError.js` dan helper filter rekening B.4 ke `Utils/rekening.js`.
  - Gunakan `GovModal.vue` dan `GovPagination.vue` secara konsisten; hapus dead code di `ReceiptDetailDrawer.vue`, `Verification/Workspace.vue`, `Verification/Index.vue`, `RevisionDrawer.vue`, `GovAppLayout.vue`, `Auth/Login.vue`, `Profile/Edit.vue`, `currency.js::parseDecimalAmount`, dan `sppdAssignmentService.js::linkKuitansi`.
