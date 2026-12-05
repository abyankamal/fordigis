# Spec: Remediasi Pra-Rilis v2 & Pembukaan Kunci Bulan Anggaran Kuitansi

Dokumen spesifikasi resmi untuk menyelesaikan seluruh temuan audit pra-rilis **FORDIGIS (SI-TALITI v2.0)** sekaligus membuka kunci bulan anggaran pada input kuitansi.

---

## 1. Objective (Tujuan & Keputusan Kebijakan)

Menyiapkan sistem agar aman, konsisten dengan SOP, dan siap rilis ke klien (Kecamatan Tarogong Kidul & 5 Kelurahan) dengan dua sasaran utama:
1. **Menutup seluruh 20 temuan audit pra-rilis (#1–#20)** yang didefinisikan lengkap pada Bagian 8 di bawah.
2. **Membuka kunci bulan realisasi kuitansi (`Unlock Future-Month Input`):** Pengguna dapat menginput, menyimpan, dan mengajukan kuitansi pada **bulan anggaran mana pun (1–12)** selama `alokasi_pagu` bulan target tersebut memiliki sisa pagu yang mencukupi, tanpa diblokir oleh bulan kalender sistem berjalan (`$bulan > $systemMonth`).

### Keputusan Kebijakan yang Dikunci
- **Kuota Per-Bulan Murni Tanpa Kunci Kalender:** Aturan kuota tetap **per-bulan murni** (tanpa *carry-over* otomatis dan tanpa meminjam pagu bulan lain). Kuitansi yang memilih `bulan_anggaran = M` hanya memeriksa dan mengunci `alokasi_pagu - terkunci_bulan - realisasi_bulan` milik bulan `M`.
  - `BudgetReservationService::getPopupAllocationData()` tetap mempertahankan field DTO `is_future_month` dan `active_system_month` untuk kompatibilitas kontrak API, tetapi `status_lock` selalu `'OPEN'` (termasuk saat `sisa_dapat_digunakan == 0`, konsisten dengan perilaku bulan aktif saat ini) dan `sisa_dapat_digunakan` mengembalikan sisa aktual bulan `M`.
  - `BudgetReservationService::reserveBudget()` tidak lagi melempar `PaguOverlimitException` karena `$bulan > $systemMonth`.
  - `RAKSelectorModal.vue` menghapus pemblokiran `!rakContext.value.is_future_month` di `canProceed`, membuka tombol grid bulan `1..12` (menghapus `cursor-not-allowed`, `opacity-70`, dan ikon `<Lock>`), serta menampilkan kartu status berdasarkan `sisa_dapat_digunakan > 0`.
  - `Create.vue:479` menghapus teks *"Termasuk Carry-Over bulan lalu"* dan menggantinya dengan *"Kuota murni bulan terpilih"*.
  - `CONSTRAINTS.md` Bagian 6 (*Exceptions Log*) & `ADR-002` diperbarui untuk mencatat pembukaan kunci bulan `n+1..12` atas persetujuan pemilik proyek.
- **Pemisahan Tugas `BP`:**
  - `BP` tetap **tidak** memiliki izin `rekap_belanja_operasi.manage` (menu Kepatuhan & Master Rekap dihapus dari sidebar `BP` di `GovAppLayout.vue`).
  - `BP` **diizinkan** mengelola seluruh data `Master Pegawai` lintas unit kerja (`PegawaiApiController` tetap menggunakan `$user->isSkpdWide()` untuk `BP`, `VERIFIKATOR`, dan `SEKMAT`, sambil menambahkan guard `$user->isReadOnlyRole()`).
- **Validasi Format NTPN Fleksibel:** `ReceiptApiController::taxSettlement()` memvalidasi `ntpn` dengan aturan `['required', 'string', 'min:6', 'max:30', 'regex:/^[A-Za-z0-9\-\/]+$/']` agar menolak input sembarang seperti `"x"` namun tetap menerima NTPN DJP (16 karakter alfanumerik) maupun nomor bukti bayar Pajak Daerah (PBJT).

---

## 2. Tech Stack

- **Backend:** Laravel 12 (PHP 8.2+), Spatie Permission, Barryvdh DomPDF, PhpSpreadsheet, Bacon QR Code.
- **Frontend:** Vue 3.4+, Inertia.js 2.0, Tailwind CSS v3.
- **Database:** PostgreSQL 16 (produksi via `docker-compose.prod.yml`) & SQLite/MySQL (test).
- **Testing & Lint:** PHPUnit 11.5+, Laravel Pint, Vite build.

---

## 3. Commands

```bash
# Lint & syntax check
./vendor/bin/pint --test

# Full test suite (di dalam kontainer / environment dengan PHP 8.2+)
php artisan test

# Build aset frontend produksi
npm run build
```

---

## 4. Project Structure (File Terdampak)

```text
fordigis-app/
├── app/
│   ├── Console/Commands/CheckSlaBreachCommand.php
│   ├── Http/Controllers/
│   │   ├── Api/
│   │   │   ├── MasterComplianceApiController.php
│   │   │   ├── PegawaiApiController.php
│   │   │   ├── ReceiptApiController.php
│   │   │   ├── RekapBelanjaOperasiReportApiController.php
│   │   │   ├── SettlementApiController.php
│   │   │   ├── SppdAssignmentApiController.php
│   │   │   ├── SppdReportApiController.php
│   │   │   └── UserManagementApiController.php
│   │   ├── ControlSheetPdfController.php
│   │   └── SppdAssignmentController.php
│   └── Services/
│       ├── BudgetReservationService.php
│       ├── ControlSheetGeneratorService.php
│       ├── RakImporterService.php
│       ├── ReceiptExportService.php
│       ├── ReceiptService.php
│       ├── RekapBelanjaOperasiReportService.php
│       ├── SettlementService.php
│       ├── SppdAssignmentService.php
│       ├── SppdReportExportService.php
│       ├── SppdReportService.php
│       ├── SppdScheduleService.php
│       ├── TaxCalculationService.php
│       └── VerificationService.php
├── bootstrap/app.php
├── config/app.php
├── docker/prod/Dockerfile
├── docker-compose.prod.yml
├── .env.production.example
├── resources/
│   ├── js/Layouts/GovAppLayout.vue
│   ├── js/Modules/Gatekeeper/RAKSelectorModal.vue
│   ├── js/Pages/Receipts/Create.vue
│   ├── js/Pages/Receipts/Edit.vue
│   └── views/pdf/lembar-kendali.blade.php
├── routes/api.php, routes/web.php, routes/auth.php
├── CONSTRAINTS.md
├── docs/decisions/ADR-002-accumulative-carry-over-and-future-month-budget-reservation.md
└── tests/
```

---

## 5. Code Style

Mengikuti konvensi Laravel Pint + service-layer domain dengan `DB::transaction()` + `lockForUpdate()` dan aritmatika sen integer untuk nominal keuangan:

```php
// Pembukaan bulan di BudgetReservationService::reserveBudget()
if ($bulan < 1 || $bulan > 12) {
    throw new InvalidArgumentException("Bulan anggaran tidak valid: {$bulan}. Harus antara 1 dan 12.");
}

if ($nominalBruto <= 0.0) {
    throw new InvalidArgumentException("Nominal reservasi anggaran harus lebih besar dari 0.");
}

DB::transaction(function () use ($anggaranRekeningId, $bulan, $nominalBruto) {
    $rows = AnggaranKasBulanan::where('anggaran_rekening_id', $anggaranRekeningId)
        ->where('bulan', $bulan)
        ->lockForUpdate()
        ->get()
        ->keyBy('bulan');
    // Validasi sisa_dapat_digunakan_cents bulan $bulan >= $nominalCents, lalu increment terkunci_bulan
});
```

---

## 6. Testing Strategy

1. **Unit Tests (`tests/Unit/Services/`):**
   - `BudgetReservationTest`: Perbarui ekspektasi bulan mendatang menjadi `status_lock = 'OPEN'` dengan `sisa_dapat_digunakan` aktual; uji `reserveBudget()` berhasil pada bulan `> $systemMonth` bila pagu cukup dan tetap gagal bila pagu bulan tersebut kurang.
   - `TaxCalculationTest`: Uji `B1_ATK`/`B6_MODAL` dengan `is_pkp = false` (PPN = 0, PPh 22 dari Bruto) dan ambang batas dinamis `PPH22_NPWP` / `PPH22_NON_NPWP` (termasuk saat berbeda dari ambang `PPN_11`).
2. **Feature Tests (`tests/Feature/`):**
   - `BudgetApiTest`: `rak-context` bulan mendatang mengembalikan `status_lock = 'OPEN'`.
   - `Verification` / SLA: Siklus `REVISI_MINOR -> resubmit -> REVISI_MINOR` mempertahankan `tenggat_sla` awal.
   - `Sppd`, `Settlement`, `Receipt`, & `Security`: IDOR sub-kegiatan PPTK, IDOR cek bentrok lintas unit, sinkronisasi dua arah SPPD–Kuitansi, duplikat SHA-256 / `nomor_bundel` / `username` beda kapitalisasi mengembalikan HTTP 422, dan otorisasi `BP` pada `PegawaiApiController`.
3. **Frontend Build:** `npm run build` sukses tanpa error setelah pembaruan `RAKSelectorModal.vue`, `Create.vue`, `Edit.vue`, dan `GovAppLayout.vue`.

---

## 7. Boundaries

- **Always do:**
  - Bungkus semua mutasi saldo, status, dan sinkronisasi relasi dalam `DB::transaction()` dengan `lockForUpdate()` deterministik.
  - Pertahankan invarian $\text{Bruto} - \sum \text{Pajak} = \text{Neto}$ dan `chk_keseimbangan`.
  - Di PostgreSQL 16, jangan jalankan query lain di dalam transaksi yang sama setelah `QueryException` tertangkap; tangkap `QueryException` di batas transaksi.
- **Ask first:**
  - Mengubah skema migrasi database yang sudah ada di `database/migrations/`.
  - Menambah dependensi baru di `composer.json` atau `package.json`.
- **Never do:**
  - Menghapus atau men-skip unit/feature test tanpa alasan yang disetujui.
  - Membuka akses mutasi bagi role baca-saja (`INSPEKTORAT`).
  - Membiarkan selisih `pagu_perubahan` vs total 12 bulan `alokasi_pagu` saat impor RAK.

---

## 8. Success Criteria (Definisi Selesai #1–#20 & Pembukaan Bulan)

### Pembukaan Kunci Bulan Anggaran
- **#0 (Unlock Future-Month):** `BudgetReservationService::getPopupAllocationData()` mengembalikan `status_lock = 'OPEN'` dan `sisa_dapat_digunakan` aktual untuk bulan `1..12`; `reserveBudget()` mengizinkan reservasi pada bulan `1..12` selama pagu bulan target mencukupi; `RAKSelectorModal.vue` membuka pilihan bulan `1..12`; `Create.vue:479` menampilkan *"Kuota murni bulan terpilih"*; `CONSTRAINTS.md` & `ADR-002` diperbarui.

### Must Fix (#1–#10)
1. **Pajak `B1_ATK`/`B6_MODAL` (`TaxCalculationService`, `Create.vue`, `Edit.vue`):** `calculateGoodsPurchaseTax()` menerima `$isPkp`; PPN hanya dipungut jika `$isPkp && $nilaiBruto > $ppnThreshold && $ppnRate > 0` (jika tidak, `DPP = nilaiBruto`, `PPN = 0`). PPh 22 dipungut secara independen bila `$nilaiBruto > thresholdValue($rates, $hasNpwp ? 'PPH22_NPWP' : 'PPH22_NON_NPWP', 2000000.0)`. `Create.vue` & `Edit.vue` menampilkan checkbox `is_pkp` untuk `B.1`, `B.5`, dan `B.6`.
2. **SLA `REVISI_MINOR` (`VerificationService`):** `tenggat_sla` memakai `$kuitansi->tenggat_sla ?? Carbon::now()->addWeekdays(2)` sehingga siklus `REVISI_MINOR -> resubmit -> REVISI_MINOR` mempertahankan tenggat awal. (`ReceiptDetailDrawer.vue` tetap kompatibel karena `tenggat_sla` hanya non-null saat siklus revisi minor aktif).
3. **IDOR Sub-Kegiatan SPPD (`SppdAssignmentController`, `SppdAssignmentApiController`, `SppdAssignmentService`):** `listForUser()`, `canAccess()`, dan `show/edit/pdf()` memfilter `assignedSubkegiatanCodes()` untuk `PPTK_KEC`/`PPTK_KEL`; `create`/`edit` memblokir `PPTK_KEL`.
4. **Sinkronisasi Dua Arah SPPD–Kuitansi (`SppdAssignmentService`, `ReceiptService`):** Menolak `biaya_items` kosong atau `anggaran_rekening_id = null` pada `SppdAssignment` tertaut; `ReceiptService::updateReceipt()` menolak perubahan struktural langsung pada kuitansi yang tertaut ke `SppdAssignment` (mengarahkan edit melalui penugasan SPPD).
5. **IDOR Cek Bentrok SPPD (`SppdReportApiController`, `SppdAssignmentApiController`, `SppdScheduleService`):** Non-SKPD-wide hanya boleh mengecek `pegawai_id` milik `unit_kerja_id`-nya; bentrok dengan unit lain meredaksi `kuitansi_id`, `nomor_kuitansi`, `sub_kegiatan`, `sppd_assignment_id`, dan `nomor_surat_tugas`.
6. **Rekap Belanja Operasi (`RekapBelanjaOperasiReportService`):** Drilldown `'unmapped'` dan filter `master_rekap_id` memakai `mrbo.id` (bukan `rbor.master_rekap_id`). Agregasi realisasi SP2D per rekening yang sudah difilter `anggaran_rekening.unit_kerja_id` tidak mengecualikan kuitansi SPPD Kelurahan yang memotong rekening SPPD Kecamatan.
7. **Anti-Duplikasi SHA-256 (`ReceiptService`):** `updateReceipt()` tidak meneruskan `$kuitansi->id` ke `prepareAttachments()`; `KuitansiLampiran::where(...)->update(['anggaran_rekening_id' => ...])` dibungkus `try/catch (QueryException)` di batas transaksi yang melempar `ValidationException`; deteksi error unik mengenali `uq_rekening_file_hash` maupun pasangan kolom `anggaran_rekening_id` + `file_hash` (SQLite/PG16).
8. **`TRUSTED_PROXIES` Docker & `config:cache` (`bootstrap/app.php`, `config/app.php`, `.env.production.example`):** `bootstrap/app.php` membaca `config('app.trusted_proxies')` (yang dibaca dari `env('TRUSTED_PROXIES', '127.0.0.1')`); `.env.production.example` mendokumentasikan subnet bridge Docker (`127.0.0.1,172.16.0.0/12`).
9. **Sidebar `BP` (`GovAppLayout.vue`, `routes/api.php`, `routes/web.php`):** Menghapus `'BP'` dari menu *Master Rekap Belanja Operasi* dan *Pengaturan Kepatuhan* serta memperbarui komentar rute.
10. **Rekonsiliasi Impor RAK (`RakImporterService`):** Memvalidasi total 12 bulan `alokasi_pagu` dalam sen integer sama dengan `pagu_perubahan` (Kolom C) sebelum menyimpan; melempar `InvalidArgumentException` bila selisih.

### Should Fix (#11–#18) & Nice to Have (#19–#20)
11. **Lembar Kendali PDF (`ControlSheetGeneratorService`, `lembar-kendali.blade.php`):** Hapus fallback QR `/verify/{id}` saat `qr_token` null; tampilkan `'-'` jika `tanggal_verifikasi` null; beri label `BEA_METERAI` sebagai non-pemotong neto.
12. **Validasi NTPN (`ReceiptApiController`):** `taxSettlement()` hanya untuk status `MENUNGGU_PPTK` s.d. `DIBUNDEL`, menolak `BEA_METERAI`, dan menerapkan `min:6|max:30|regex:/^[A-Za-z0-9\-\/]+$/` pada `ntpn`.
13. **Hardening Docker (`docker/prod/Dockerfile`, `docker-compose.prod.yml`):** Salin `php.ini-production` ke `php.ini`, set `expose_php = Off` dan `display_errors = Off`, dan pastikan urutan/izin `storage` aman saat worker start.
14. **HTTP 422 Duplikat `nomor_bundel` & `username` PG16 (`SettlementApiController`, `SettlementService`, `UserManagementApiController`):** Tambah `Rule::unique` pada `nomor_bundel`, kunci `'status_bundel' => 'DRAFT'` di `createBundle()`, dan `strtolower(trim(...))` pada `username` sebelum validasi.
15. **Kunci Transaksi `CheckSlaBreachCommand`:** Proses tiap ID dalam `DB::transaction()` + `lockForUpdate()` sebelum menulis `SLA_BREACHED`.
16. **Admin Lockout & `sub_kegiatan_codes` (`UserManagementApiController`):** Kunci dan hitung sisa `VERIFIKATOR`/`SEKMAT` sebelum demosi; dedup (`array_unique`) dan validasi `sub_kegiatan_codes` terhadap `anggaran_rekening` unit terkait.
17. **Export Rekap Lintas Tahun & `linkKuitansi` (`RekapBelanjaOperasiReportApiController`, `SppdAssignmentApiController`):** Tangkap `\InvalidArgumentException` di `export()` -> 422; izinkan `['DRAFT', 'REVISI_MAYOR']` di `linkKuitansi()`.
18. **Memori Laporan SPPD & Sanitasi Export (`SppdReportService`, `SppdReportExportService`, `ReceiptExportService`, `RekapBelanjaOperasiExportService`):** Gunakan `->setEagerLoads([])` + agregasi SQL di `getSummaryKpi()`; style format kolom XLSX sekali setelah loop; perketat `sanitizeSpreadsheetCell()` untuk spasi/`\n` di awal sel.
19. **Guard Otorisasi Minor (`ControlSheetPdfController`, `PegawaiApiController`, `routes/auth.php`):** Ubah `ControlSheetPdfController` ke `if (! $user || ...)`; tambah guard `$user->isReadOnlyRole()` di `PegawaiApiController` (dengan `BP` tetap boleh kelola pegawai seluruh unit); tambah `throttle:6,1` pada `PUT /password`.
20. **Cleanup & Export Minor (`BudgetReservationService`, `SppdReportExportService`, `PegawaiApiController`):** Query 1 baris `where('bulan', $bulanDipilih)` di `getPopupAllocationData()`; fallback `nik` Non-ASN di `extractReportRow()`; cek `filled($normalizedNip)` sebelum `orWhere('nip', ...)`.
