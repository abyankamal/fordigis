# Rencana Eksekusi: Remediasi 41 Temuan Audit Codebase SI-TALITI v2.0

**Spec Referensi:** [audit-remediation-spec.md](file:///Users/muhammadabyankamal/proyek/fordigis/docs/specs/audit-remediation-spec.md)  
**Checklist Task:** [todo.md](file:///Users/muhammadabyankamal/proyek/fordigis/tasks/todo.md)  
**Keputusan Desain Pagu:** **Opsi A** — *Annual Pool* (amandemen `CONSTRAINTS.md` `EXC-001` terlebih dahulu, lalu selaraskan `BudgetManagementService`, `RakImporterService`, dan `BudgetApiController::summary()`).  
**Environment:** Docker (`fordigis-app/docker-compose.yml`, service `sitaliti.app`, app port `8088`), Produksi PostgreSQL 16, PHPUnit SQLite.

---

## 1. Peta Fase & Ketergantungan (Phase 1 – Phase 7)

Eksekusi dibagi menjadi **7 Fase** dan **20 Task** berurutan dari 1 agar bebas *merge conflict* pada file inti (`ReceiptApiController.php`, `ReceiptService.php`, `SppdScheduleService.php`):

```text
Phase 1: Database, Migrasi & Kompatibilitas PostgreSQL 16 (Tasks 1–2)
   │
   ▼
Phase 2: Invarian Keuangan, Pajak, Pembulatan, RAK & SBM — Opsi A (Tasks 3–5)
   │
   ▼
Phase 3: Keamanan, Validasi Input, File Handling, SLA & Infrastruktur (Tasks 6–9)
   │
   ├── [Checkpoint 1: Pint + PHPUnit setelah Fondasi & Keamanan]
   │
   ├─────────────────────────────────────────┐
   ▼                                         ▼
Phase 4: Integritas SPPD & PDF            Phase 5: Kuitansi, Verifikasi, Bundel & Rekap
(Tasks 10–12)                             (Tasks 13–15)
   │                                         │
   └────────────────────┬────────────────────┘
                        ▼
Phase 6: Kontrak & State Frontend Vue 3 / Inertia (Tasks 16–18)
   │
   ▼
Phase 7: Konsolidasi Kode, Kode Mati, Test Regresi & Verifikasi Akhir (Tasks 19–20)
   │
   └── [Checkpoint 2: Pint + Full PHPUnit + Vite Build]
```

---

## 2. Detail Desain per Fase

### Phase 1: Database, Migrasi & Kompatibilitas PostgreSQL 16 (Tasks 1–2)
- **Target:** Menjamin migrasi aman di database produksi PostgreSQL 16 yang sudah berisi data sekaligus tetap hijau di test suite SQLite (`phpunit.xml`).
- **Poin Kritis:**
  - Semua operasi spesifik PostgreSQL (`ON DELETE RESTRICT` via drop/re-add constraint, `pg_constraint`, `CHECK ... NOT VALID` + `VALIDATE CONSTRAINT`, perbandingan `where()` langsung pada kolom `DATE`) wajib bercabang eksplisit berdasarkan `DB::getDriverName() === 'pgsql'`.
  - Gunakan `LOWER(TRIM(nomor_sp2d_sipd))` (bukan `BTRIM` yang PG-only) agar kompatibel di SQLite dan PostgreSQL.
  - Lakukan normalisasi/deduplikasi data sebelum memasang unique index pada `pegawai.nik` dan `nomor_sp2d_sipd`.
  - Pertahankan `whereDate()` pada driver `sqlite` karena kolom `DATE` di SQLite bisa menyimpan suffix `00:00:00`.

### Phase 2: Invarian Keuangan, Pajak, Pembulatan, RAK & SBM — Opsi A (Tasks 3–5)
- **Target:** Menegakkan satu kebenaran aturan keuangan dan pajak dari pratinjau hingga penyimpanan.
- **Poin Kritis:**
  - **Opsi A:** Perbarui `CONSTRAINTS.md` (`EXC-001` & §2) untuk mendokumentasikan model *annual pool* secara resmi, lalu ubah validasi `BudgetManagementService::updateAllocations()` dan `RakImporterService::importFromFile()` agar memvalidasi `totalAlokasiBaru >= totalTerpakaiTahunan`, serta sinkronkan `sisa` di `BudgetApiController::summary()`.
  - Satukan `resolveTaxOptions()` dan validasi NPWP antara `validateDraft()` dan `calculateItemsAndTaxes()`. Pisahkan error code `ValidationException` di `ReceiptApiController::store()` agar error NPWP tidak dilabeli `DUPLICATE_RECEIPT_ATTACHMENT`.
  - Pada `REVISI_MINOR`, blokir mutasi opsi pajak & tahun transaksi, dan lewati penggantian `kuitansi_pajak` agar NTPN & `bukti_setor_path` aman.
  - Batasi `pph21_custom_rate` (`0..1`), pastikan setiap komponen pajak `>= 0`, bulatkan `volume` & `harga_satuan` sebelum perkalian, jumlahkan dalam sen, dan cegah overflow `DECIMAL(15,2)`.

### Phase 3: Keamanan, Validasi Input, File Handling, SLA & Infrastruktur (Tasks 6–9)
- **Target:** Menutup celah `SQLSTATE[22P02]`, CSV injection, kebocoran preview file, manajemen sesi, dan hardening produksi.
- **Poin Kritis:**
  - Tambahkan `'bail', 'integer'` sebelum rule `exists` serta sanitasi filter `unit_kerja_id` / `unit_id` di 8 endpoint.
  - Tolak nomor kustom murni angka (`not_regex:/^[0-9]+$/`), **tanpa** memblokir karakter `/` agar format resmi (`BND-.../...`, `KWT/...`) tetap berjalan.
  - Gunakan `fputcsv($handle, $csvRow, ',', '"', '')` (RFC 4180).
  - Terapkan whitelist MIME + `Cache-Control: private, no-store, max-age=0` + `Content-Security-Policy` di keempat endpoint preview; pakai `guessExtension()` di `storePhotoFile()`.
  - Hapus sesi aktif (`sessions`) dan rotasi `remember_token` saat password/role/unit berubah; tambahkan guard admin terakhir di `destroy()`; ubah `getQueue()` menjadi *fail-closed*; tutup hardening `filesystems.php`, `dompdf.php`, `session.php`, security headers, dan healthcheck `docker-compose.prod.yml`.

### Phase 4: Integritas Modul SPPD & Cetakan PDF (Tasks 10–12)
- **Target:** Menutup IDOR pegawai lintas unit, bypass peserta SPPD, bug edit SPPD tertaut, dan ketidakakuratan cetakan PDF.
- **Poin Kritis:**
  - Terapkan `hasForeignUnitPegawai()` pada `store`/`update` SPPD & Kuitansi, serta teruskan `$viewer` ke `assertNoConflictsWithLock()` → `findConflicts()`.
  - Aktifkan guard SPPD terhubung di `ReceiptService::updateReceipt()` untuk `array_key_exists('sppd_peserta', $data)` atau `sppd_peserta_synced` (termasuk `[]`).
  - Perbaiki edit `SELESAI` saat tertaut, pertahankan `pengikut`/`dibayar_semula`/`keterangan_lain` di `syncPeserta()`, buka akses `PPTK_KEL` ke SPPD rekening Kecamatan, wajibkan `$totalBiaya > 0` di `linkExistingKuitansi()`, tangkap exception menjadi 422, teruskan `$actor`, dan samakan urutan lock (`kuitansi` sebelum `sppd_assignments`).
  - Perbaiki tanda tangan Bendahara/PA lintas unit, `abs($sisa) >= 0.01`, rentang tanggal multi-hari, label `NIP/NIK:`, dan bulan Indonesia di PDF.

### Phase 5: Siklus Kuitansi, Verifikasi, Bundel SPJ & Rekap Belanja Operasi (Tasks 13–15)
- **Target:** Memastikan alur verifikasi, bundling, SP2D, NTPN, dan laporan Rekap Belanja Operasi aman dari IDOR dan race condition.
- **Poin Kritis:**
  - Normalisasi kategori di `VerificationService::getDetailForWorkspace()` untuk `B1_ATK`–`B6_MODAL`.
  - Perbaiki `User::isKelurahanScoped()` (kembalikan `false` jika `isSkpdWide()`), tutup IDOR `createBundle()` bagi `BPP` Kecamatan, dan pisahkan guard baca vs mutasi bundel agar `BP` tidak bisa memodifikasi `LPJ_BPP` Kelurahan.
  - Pindahkan logika transaksi `taxSettlement()` ke `ReceiptService` (kunci `PengajuanSpj` dengan `lockForUpdate()` sebelum `kuitansi`), kunci baris `kuitansi` di `recordSipdSp2d()`, dan pertahankan `kode_billing`/`tanggal_setor` pada update parsial.
  - Perbaiki `generateNextNomor*()` melewati `9999` dan selaraskan realisasi SPPD Kelurahan pada `RekapBelanjaOperasiReportService`.

### Phase 6: Perbaikan Kontrak & State Frontend Vue 3 / Inertia (Tasks 16–18)
- **Target:** Menyelaraskan seluruh payload/response UI dengan backend, menghilangkan race condition async, dan menutup kebocoran timer/blob.
- **Poin Kritis:**
  - Tambahkan checklist Bagian A di modal PPK `Bundles/Index.vue` dan kirim ke `settlementService.approvePpk()`.
  - Bersihkan `file` terunggah di `Edit.vue` tepat setelah `updateReceipt()` sukses sebelum memanggil submit/resubmit; perbaiki `revisionNote` (`catatan_verifikasi || catatan_pptk`).
  - Tambahkan request sequence guard & watcher tanggal di `Create.vue`, `Edit.vue`, `RAKSelectorModal.vue`, dan `useTableQuery.js`; perbaiki `resetFilters()` dan `onBeforeUnmount` cleanup di semua komponen ber-timer; buat `todayLocalIso()` (WIB) dan perbaikan `formatTanggalIndo` Safari; hapus `participantPreviewUrls`.

### Phase 7: Konsolidasi Kode, Pembersihan Kode Mati & Test Regresi (Tasks 19–20)
- **Target:** Menghapus duplikasi penyebab drift, membersihkan kode mati terverifikasi, dan mengunci seluruh temuan kritis dengan PHPUnit.
- **Poin Kritis:**
  - Satukan normalisasi kategori `B.1`–`B.6` di backend & frontend.
  - Buat migrasi data `TERVERIFIKASI` → `LOLOS_VERIFIKASI` sebelum membersihkan referensi legacy `TERVERIFIKASI`/`MENUNGGU_LURAH`.
  - Tambahkan test regresi wajib untuk seluruh skenario finansial, IDOR, concurrency, dan PG filter.

---

## 3. Perintah Verifikasi Standar

Semua perintah dijalankan dari direktori `fordigis-app/`:

```bash
docker compose exec sitaliti.app ./vendor/bin/pint --test
docker compose exec sitaliti.app php artisan test
docker compose exec sitaliti.app npm run build
```
