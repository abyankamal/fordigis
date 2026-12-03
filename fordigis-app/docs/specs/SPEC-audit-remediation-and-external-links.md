# Spec: Remediasi Temuan Audit Codebase & Dukungan Link Eksternal Dokumen SPJ

Dokumen ini adalah spesifikasi pengerjaan teknis untuk:
1. Menutup seluruh cacat logika, ketidaksesuaian SOP, celah otorisasi, dan temuan performa/hygiene dari hasil audit codebase SI-TALITI v2.0.
2. Menambahkan opsi **penyisipan link file eksternal** (Google Drive, OneDrive, Nextcloud, dll.) untuk berkas SPJ PDF berukuran besar agar tetap dapat diperiksa oleh PPTK dan Verifikator tanpa membebani storage/upload server.

---

## 1. Objective & Scope

### A. Remediasi Temuan Audit (13 Temuan)
Menyelaraskan implementasi kode dengan SOP tata kelola keuangan daerah (`SPEC.md`, `CONSTRAINTS.md`, `SPEC-role-alignment.md`, dan `ADR-001`–`ADR-008`):
- Memulihkan gerbang persetujuan `MENUNGGU_PPTK` agar peran `PPTK_KEL` dan `PPTK_KEC` berfungsi sesuai SOP.
- Menutup celah HTTP 500 pada penanganan `PaguOverlimitException` dan inkonsistensi validasi pagu bulanan (carry-over vs per-bulan).
- Menutup celah otorisasi *fail-open* pada PPTK tanpa penugasan subkegiatan serta scoping `PPTK_KEC` pada penugasan SPPD.
- Memperbaiki kalkulasi DPP pada belanja barang $\le \text{Rp } 2.000.000$ dan baris `BEA_METERAI`.
- Mengamankan penghapusan file bundel ke `DB::afterCommit()`, mencegah N+1 query saat ekspor, melengkapi proteksi hapus user, memperbaiki test yang sensitif bulan Januari, dan membersihkan sisa kode mati (`OPERATOR` / `MENUNGGU_LURAH`).

### B. Fitur Baru: Opsi Link Eksternal (Google Drive, dll.) untuk Dokumen Bundel SPJ
Mengizinkan operator/bendahara (`BP` / `BPP`) menyisipkan **tautan file eksternal (`https://...`)** sebagai alternatif unggah file fisik (maks. 10MB) pada **Dokumen Kelengkapan Bundel SPJ (`pengajuan_spj_dokumen`)** saat melengkapi dokumen Bagian A di `Bundles/Index.vue`, agar file SPJ PDF berukuran besar tetap dapat diakses oleh PPK / Verifikator (`VERIFIKATOR` / `SEKMAT`).

---

## 2. Keputusan Terkonfirmasi

1. **Aturan Pagu Kas Bulanan (Temuan #3):** **Opsi B — Per-Bulan Murni (Tanpa Carry-Over)**.
   - `BudgetReservationService` tetap mengecek kuota murni per bulan (`carry_over_lalu = 0.0`).
   - `BudgetManagementService::updateAllocations()` dan `RakImporterService::importFromFile()` diubah agar memvalidasi **per bulan**: `alokasi_pagu[m] >= terkunci_bulan[m] + realisasi_bulan[m]` untuk setiap bulan `1..12`.
   - `CONSTRAINTS.md` dan `ADR-002` diperbarui untuk mencatat keputusan resmi per-bulan murni ini.
2. **Status Submit `PPTK_KEC` vs `BPP` (Temuan #1):**
   - Pengajuan dari `BPP` wajib masuk ke status `MENUNGGU_PPTK` agar diperiksa/disetujui `PPTK_KEL` (atau `PPTK_KEC`).
   - Pengajuan yang dibuat & disubmit langsung oleh `PPTK_KEC` langsung masuk ke `MENUNGGU_VERIFIKASI` (karena pembuatnya adalah PPTK sendiri).
   - `BP`, `VERIFIKATOR`, dan `SEKMAT` tetap *auto-finalize* ke `LOLOS_VERIFIKASI`.
3. **Cakupan Link Eksternal SPJ:**
   - **Hanya Dokumen Bundel SPJ (`pengajuan_spj_dokumen` / `Bundles/Index.vue`)**. Lampiran kuitansi (`kuitansi_lampiran`) tetap menggunakan upload file lokal.

---

## 3. Arsitektur Fitur Link Eksternal Dokumen Bundel SPJ

### 3.1. Perubahan Skema Database (Migrasi Baru)
1. Tabel `pengajuan_spj_dokumen`:
   - Ubah `file_path` dan `file_name` menjadi nullable (`file_name` diisi nama domain/label ringkas atau fallback dari `nama_dokumen` untuk baris `LINK`).
   - Kolom `file_size` tetap `0` dan `mime_type` diisi `'text/uri-list'` (atau nullable) untuk baris `LINK` agar aman di SQLite, MySQL, dan PostgreSQL.
   - Tambah kolom:
     - `source_type` (`string(10)`, default `'FILE'`): `'FILE'` | `'LINK'`.
     - `external_url` (`string(2048)`, nullable).

### 3.2. Validasi & Keamanan URL Eksternal
- Wajib skema `https://` (tolak `http://`, `javascript:`, `data:`, `file://` untuk mencegah XSS / mixed-content).
- Normalisasi URL (trim spasi, validasi format via `filter_var($url, FILTER_VALIDATE_URL)`).
- Mutual exclusion pada endpoint upload: `file` dan `external_url` tidak boleh dikirim bersamaan (`prohibits:external_url` / `prohibits:file` + `required_without`).
- Di frontend (`Bundles/Index.vue`), tautan eksternal **selalu** dibuka dengan `target="_blank" rel="noopener noreferrer"`, menampilkan badge `LINK EKSTERNAL` beserta URL dan tombol **"Buka Dokumen"** untuk PPK/Verifikator.

---

## 4. Task Graph (Daftar Ticket Pengerjaan)

Ticket di bawah disusun sebagai **task graph** dengan dependensi eksplisit agar dapat dikerjakan secara paralel oleh subagent.

### Ticket 1: Alur `MENUNGGU_PPTK` & Pembersihan Sisa Kode Mati Workflow
- **Blocked by:** None.
- **Temuan terkait:** #1, #11.
- **Files:**
  - `app/Services/ReceiptWorkflowService.php`
  - `app/Services/ReceiptQueryService.php`
  - `app/Http/Controllers/Api/ReceiptWorkflowApiController.php`
  - `tests/Feature/Workflow/PptkApprovalWorkflowTest.php`
  - `tests/Feature/Workflow/ReceiptLifecycleEndToEndTest.php`
- **Acceptance Criteria:**
  - `submitToPptk()` memindahkan kuitansi dari `BPP` (dan fallback `$actor === null`) ke status `MENUNGGU_PPTK`, sedangkan kuitansi yang disubmit oleh `PPTK_KEC` langsung masuk ke `MENUNGGU_VERIFIKASI`.
  - `ReceiptWorkflowApiController::submit()` mengembalikan pesan sukses yang sesuai untuk status `MENUNGGU_PPTK` (menunggu persetujuan PPTK), `MENUNGGU_VERIFIKASI`, dan `LOLOS_VERIFIKASI`.
  - `PptkApprovalWorkflowTest` tidak lagi memerlukan `$kuitansi->update(['status' => 'MENUNGGU_PPTK'])` manual setelah `POST /submit`.
  - Cabang mati role `OPERATOR` di `ReceiptQueryService.php` dan pesan `MENUNGGU_LURAH` di `ReceiptWorkflowApiController.php` dihapus.

### Ticket 2: Penyelarasan Aturan Pagu Bulanan (Per-Bulan Murni) & Exception Handling API
- **Blocked by:** None.
- **Temuan terkait:** #2, #3, #10.
- **Files:**
  - `app/Http/Controllers/Api/ReceiptApiController.php`
  - `app/Http/Controllers/Api/BudgetApiController.php`
  - `app/Services/BudgetManagementService.php`
  - `app/Services/RakImporterService.php`
  - `CONSTRAINTS.md`
  - `docs/decisions/ADR-002-accumulative-carry-over-and-future-month-budget-reservation.md`
  - `tests/Unit/Services/BudgetReservationTest.php`
  - `tests/Feature/Budget/RekeningManagementTest.php`
  - `tests/Feature/RakImportTest.php`
- **Acceptance Criteria:**
  - `ReceiptApiController` meng-import `App\Exceptions\PaguOverlimitException` dan mengembalikan HTTP 422 `PAGU_OVERLIMIT`.
  - `BudgetApiController::rakContext()` menangkap `PaguOverlimitException` dan `InvalidArgumentException` dengan HTTP 422.
  - `BudgetManagementService::updateAllocations()` dan `RakImporterService::importFromFile()` memvalidasi alokasi secara **per-bulan murni** (`alokasi_pagu[m] >= terkunci_bulan[m] + realisasi_bulan[m]`), selaras dengan `BudgetReservationService`.
  - `BudgetReservationTest::test_settle_budget_menolak_underflow_terkunci_bulan()` mengirim `$activeMonth = 2` secara eksplisit agar lulus di bulan Januari.

### Ticket 3: Pengetatan Otorisasi PPTK (Fail-Closed) & Scoping SPPD `PPTK_KEC`
- **Blocked by:** Ticket 1, Ticket 2 (menghindari konflik paralel pada `ReceiptQueryService.php` dan `BudgetApiController.php`).
- **Temuan terkait:** #4, #6, #9.
- **Files:**
  - `app/Models/User.php`
  - `app/Services/ReceiptQueryService.php`
  - `app/Services/VerificationService.php`
  - `app/Http/Controllers/Api/BudgetApiController.php`
  - `app/Http/Controllers/Web/ReceiptWebController.php`
  - `app/Http/Controllers/Api/SppdAssignmentApiController.php`
  - `app/Http/Controllers/Api/UserManagementApiController.php`
  - `tests/Feature/Security/RbacAuthorizationTest.php`
  - `tests/Feature/Security/UserManagementTest.php`
  - `tests/Feature/Workflow/PptkApprovalWorkflowTest.php`
  - `tests/Feature/Workflow/ReceiptLifecycleEndToEndTest.php`
- **Acceptance Criteria:**
  - `User::canAccessPptkSubkegiatan()` mengembalikan `false` jika `assignedSubkegiatanCodes()` kosong (*fail-closed*).
  - Query di `ReceiptQueryService`, `VerificationService`, `BudgetApiController`, dan `ReceiptWebController` menerapkan `whereRaw('1 = 0')` untuk PPTK tanpa penugasan subkegiatan.
  - `PptkApprovalWorkflowTest` dan `ReceiptLifecycleEndToEndTest` men-seed `PptkSubkegiatanAssignment` untuk `$this->pptk` agar tetap lulus dengan aturan *fail-closed*.
  - `SppdAssignmentApiController::canMutate()` menolak `PPTK_KEL` dan memeriksa subkegiatan rekening untuk `PPTK_KEC` (kecuali penugasan belum memiliki `anggaran_rekening_id`).
  - `UserManagementApiController::destroy()` menolak penghapusan user yang tercatat di `pengajuan_spj_dokumen.uploaded_by` atau `kuitansi_pajak.ntpn_updated_by`.

### Ticket 4: Perbaikan Kalkulasi DPP Pajak & Integritas Penyimpanan/Ekspor
- **Blocked by:** None (siap dikerjakan paralel).
- **Temuan terkait:** #5, #7, #8, #12, #13.
- **Files:**
  - `app/Services/TaxCalculationService.php`
  - `app/Services/ReceiptService.php`
  - `app/Services/SettlementService.php`
  - `app/Services/ReceiptExportService.php`
  - `app/Models/PengajuanSpj.php`
  - `resources/js/Pages/Receipts/Create.vue`
  - `tests/Unit/Services/TaxCalculationTest.php`
- **Acceptance Criteria:**
  - Belanja barang `B1_ATK` / `B6_MODAL` dengan bruto $\le \text{Rp } 2.000.000$ menghasilkan `dpp = $nilaiBruto`.
  - Baris `BEA_METERAI` di `kuitansi_pajak` menyimpan `dpp = 0.00`.
  - `SettlementService` menghapus file dokumen bundel di dalam `DB::afterCommit()`.
  - `ReceiptExportService::buildExportQuery()` memuat relasi `unitKerja` (bebas N+1).
  - `PengajuanSpj::recalculateTotals()` memakai `$this->load(['activeItems.kuitansi'])`.
  - `Create.vue` memakai `new Date().getFullYear()` untuk prefix nomor bukti sementara.

### Ticket 5: Backend Dukungan Link Eksternal Dokumen Bundel SPJ
- **Blocked by:** Ticket 4 (menghindari konflik paralel pada `SettlementService.php`).
- **Files:**
  - `database/migrations/2026_12_04_000001_add_external_link_to_pengajuan_spj_dokumen_table.php`
  - `app/Contracts/SettlementServiceInterface.php`
  - `app/Models/PengajuanSpjDokumen.php`
  - `app/Http/Controllers/Api/SettlementApiController.php`
  - `app/Services/SettlementService.php`
  - `tests/Feature/Settlement/SettlementBundlingTest.php`
- **Acceptance Criteria:**
  - `SettlementServiceInterface::uploadBundleDocument()` dan `SettlementService::uploadBundleDocument()` menerima `?UploadedFile $file = null, ?string $externalUrl = null`.
  - `POST /api/v1/bundles/{id}/documents` menerima `file` **atau** `external_url` dengan *mutual exclusion* (`prohibits:external_url` / `prohibits:file` + `required_without`); jika `external_url` diisi, wajib format URL `https://` yang valid.
  - `SettlementApiController::previewDocument()` mengembalikan 404/422 yang bersih jika dokumen bertipe `LINK` (tidak melempar `TypeError` ke `Storage::exists(null)`).
  - Jika sebelumnya ada file lokal pada `kode_dokumen` yang sama lalu diganti ke `LINK`, file lokal lama dihapus di `DB::afterCommit()`.
  - Response `checklist_bagian_a[].uploaded_file` menyertakan `source_type` (`'FILE'` | `'LINK'`), `external_url`, dan `preview_url: null` untuk `LINK`.

### Ticket 6: Frontend Dukungan Link Eksternal di `Bundles/Index.vue`
- **Blocked by:** Ticket 5.
- **Files:**
  - `resources/js/Services/settlementService.js`
  - `resources/js/Pages/Bundles/Index.vue`
- **Acceptance Criteria:**
  - Pada setiap item dokumen Bagian A di `Bundles/Index.vue`, pengguna (`BP` / `BPP`) dapat memilih mode **Upload File (Maks 10MB)** atau **Sisipkan Link (Google Drive / Cloud)** dan menempelkan URL `https://...`.
  - Validasi frontend menolak URL non-`https://` sebelum dikirim ke API.
  - PPK / Verifikator (`VERIFIKATOR` / `SEKMAT`) dan pengguna lain melihat badge `LINK EKSTERNAL` beserta tombol **"Buka Dokumen"** (`target="_blank" rel="noopener noreferrer"`) pada dokumen bundel bertipe `LINK`.

---

## 5. Verification Plan

Setelah seluruh ticket selesai dan digabungkan:
1. `./vendor/bin/pint --test` (0 error/warning).
2. `php artisan migrate:fresh --seed` dan `php artisan test` (100% lulus).
3. `npm run build` (lulus tanpa error).
4. Verifikasi manual alur end-to-end:
   - BPP input kuitansi $\rightarrow$ Submit (`MENUNGGU_PPTK`) $\rightarrow$ `PPTK_KEL` approve (`MENUNGGU_VERIFIKASI`) $\rightarrow$ `VERIFIKATOR` meloloskan verifikasi (`LOLOS_VERIFIKASI`).
   - `PPTK_KEC` input kuitansi $\rightarrow$ Submit (langsung `MENUNGGU_VERIFIKASI`).
   - BPP membuat bundel `LPJ_BPP` dan melampirkan dokumen Bagian A via link Google Drive $\rightarrow$ `SEKMAT`/`VERIFIKATOR` membuka link di tab baru dan approve PPK.
