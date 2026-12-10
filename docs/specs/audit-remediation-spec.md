# Spec: Remediasi Menyeluruh 41 Temuan Audit Codebase SI-TALITI v2.0

> Sumber: Audit menyeluruh (`/ponytail-audit`) pada repositori `fordigis-app` (Backend Laravel 12, Frontend Vue 3/Inertia, PDF Blade, dan PostgreSQL 16).
> Total cakupan: **41 temuan** (#1–#41), dibagi menjadi **7 Workstream (Tiket Pengerjaan)** yang terurut berdasarkan dependensi dan tingkat kekritisan.

---

## Objective
Menutup seluruh celah logika bisnis, invarian keuangan, kebocoran/IDOR lintas unit, race condition konkurensi, ketidakcocokan kontrak API frontend-backend, dan risiko kompatibilitas produksi PostgreSQL 16 yang ditemukan pada audit menyeluruh tanpa merusak perilaku fitur yang sudah lolos uji.

---

## Peta Ketergantungan (Task Graph) & Urutan Eksekusi

```text
[WS-1: Database & Migrasi PG 16]
               │
               ▼
[WS-2: Invarian Keuangan & Pajak] ──▶ [WS-3: Keamanan, RBAC, File & Infra]
                                                │
                                  ┌─────────────┴─────────────┐
                                  ▼                           ▼
                [WS-4: Integritas SPPD & PDF]   [WS-5: Verifikasi, Bundel & Rekap]
                                  │                           │
                                  └─────────────┬─────────────┘
                                                ▼
                          [WS-6: Kontrak & State Frontend (Vue/Inertia)]
                                                │
                                                ▼
                          [WS-7: Pembersihan Kode Mati, Duplikasi & Regresi Test]
```

> **Catatan Konkurensi (anti merge-conflict):** `WS-1` → `WS-2` → `WS-3` dijalankan berurutan karena sama-sama menyentuh `ReceiptApiController.php`, `ReceiptService.php`, dan `SppdScheduleService.php`. `WS-4` dan `WS-5` dapat berjalan paralel setelah `WS-3` selesai (pastikan perubahan `ReceiptService.php` & `ReceiptApiController.php` dipisah jelas per method/file). `WS-6` berjalan setelah `WS-4` & `WS-5`, diikuti `WS-7`.

---

## Ringkasan Pemetaan 41 Temuan ke Workstream

| Workstream | Cakupan Nomor Temuan | Fokus Utama |
|---|---|---|
| **WS-1** | #13 (migrasi), #18, #32 (NIK), #36 | Migrasi PG 16, indeks FK, `ON DELETE RESTRICT`, non-ASN `nik`, `whereDate` |
| **WS-2** | #4, #5, #9, #21, #22, #23, #30 | Invarian pagu, pajak (`validateDraft` vs `createDraft`, `REVISI_MINOR`, `pph21_custom_rate`), pembulatan, RAK importer, SBM |
| **WS-3** | #12, #13 (integer filter), #14, #25, #26, #34, #35, #37 | RBAC/IDOR endpoint, CSV escape, MIME preview, sesi/last-admin, fail-open queue, SLA/audit IP, hardening config & Docker |
| **WS-4** | #2, #3, #10, #15 (PPTK_KEL), #17, #31, #32 (`resolveGolonganAsn`), #40 | IDOR `pegawai_id`, guard SPPD terhubung, edit SPPD `SELESAI`, PDF SPPD & Lembar Kendali |
| **WS-5** | #1 (backend), #6, #7, #8, #15 (Rekap), #24, #27, #28, #33 | Verifikasi `B1_ATK`, bundel PPK/SP2D race & IDOR, auto-numbering `>9999`, `approveByPptk`, `taxSettlement`, Rekap Belanja Operasi |
| **WS-6** | #1 (frontend), #10 (frontend), #11, #16, #20, #29, #38, #39, #41 | Kontrak UI `approvePpk`, loop SHA-256 `Edit.vue`, `RAKSelectorModal`, `useTableQuery`, tanggal WIB/Safari, debounce/blob cleanup, tombol/error UI |
| **WS-7** | #19 | Konsolidasi normalisasi kategori, hapus kode mati terverifikasi, tambah test regresi untuk skenario berisiko tinggi |

---

## Detail Spesifikasi Per Workstream

### WS-1: Fondasi Database, Migrasi & Kompatibilitas PostgreSQL 16
**Temuan:** `#13` (sebagian), `#18`, `#32` (sebagian), `#36`

1. **Perbaikan Migrasi Historis `PPTK` (`#13`):**
   - File: `fordigis-app/database/migrations/2026_11_21_000001_sync_roles_remove_operator_and_add_bp.php`
   - Sebelum `$user->syncRoles([$user->role])`, jalankan `Role::firstOrCreate(['name' => $user->role, 'guard_name' => 'web'])` agar *fresh/upgrade migration* dari database lama dengan user `PPTK` tidak crash `RoleDoesNotExist`. *(Catatan: perubahan ini hanya berdampak pada DB yang belum menjalankan `2026_11_21`; DB produksi yang sudah ter-migrate tidak terpengaruh.)*
2. **Migrasi Baru (Driver-Aware PG 16 vs SQLite + Backfill Data Produksi) (`#18`, `#32`, `#36`):**
   - Buat migrasi baru dengan percabangan eksplisit `DB::getDriverName() === 'pgsql'` agar aman di produksi PostgreSQL 16 **dan** tidak mematahkan test suite SQLite (`phpunit.xml`):
     - **Indeks FK & Query Panas (lintas driver):** tambahkan indeks pada `kuitansi` (`unit_kerja_id`, `anggaran_rekening_id`, `user_id`, `status`, `bulan_anggaran`, `tanggal_transaksi`, `(unit_kerja_id, status)`, `(anggaran_rekening_id, status)`), `kuitansi_item.kuitansi_id`, `kuitansi_pajak.kuitansi_id`, `kuitansi_lampiran.kuitansi_id`, `kuitansi_riwayat.kuitansi_id`, `pengajuan_spj.unit_kerja_id`, `pengajuan_spj.status_bundel`, `pengajuan_spj_item(pengajuan_spj_id, status_item)`, `pengajuan_spj_item.kuitansi_id`, `sppd_assignments(status, tanggal_berangkat, tanggal_kembali)`, `sppd_assignments.anggaran_rekening_id`, `sppd_assignments.user_id`, `sppd_peserta_biaya.sppd_peserta_id`, `pegawai.unit_kerja_id`, `users.unit_kerja_id`, `users.role`.
     - **Ubah `ON DELETE CASCADE` → `ON DELETE RESTRICT` (khusus `pgsql`):** ubah 7 FK tabel keuangan inti (`anggaran_rekening.unit_kerja_id`, `kuitansi.unit_kerja_id`, `kuitansi.anggaran_rekening_id`, `kuitansi_lampiran.anggaran_rekening_id`, `kuitansi_verifikasi_checklist.master_checklist_item_id`, `pengajuan_spj.unit_kerja_id`, `pengajuan_spj_item.kuitansi_id`) tanpa memicu rebuild tabel SQLite yang bentrok dengan generated column.
     - **Backfill & Unique Index `pegawai.nik`:** sebelum membuat unique index nullable, jalankan normalisasi (`''` → `NULL`, hapus spasi/strip) dan tangani duplikat eksisting (mis. log/quarantine atau nonaktifkan/null-kan `nik` duplikat pada baris non-aktif) agar `CREATE UNIQUE INDEX` tidak gagal di produksi.
     - **Unique Index `nomor_sp2d_sipd` (lintas driver):** gunakan `LOWER(TRIM(nomor_sp2d_sipd))` (bukan `BTRIM` yang PG-only), trim data eksisting lebih dulu, dan hapus constraint case-sensitive duplikat hanya jika ada.
     - **PG `CHECK` Constraints & Idempotensi (khusus `pgsql`):** tambahkan `CHECK` (`bulan BETWEEN 1 AND 12`, nominal non-negatif) dengan `NOT VALID` terlebih dahulu lalu `VALIDATE CONSTRAINT` (atau verifikasi data historis dulu) agar tidak langsung menggagalkan deploy; cek `pg_constraint` hanya di `pgsql`.
3. **Optimasi `whereDate()` pada kolom `DATE` yang Aman untuk SQLite (`#36`):**
   - File: `app/Services/SppdScheduleService.php`, `app/Services/SppdReportService.php`, `app/Services/RekapBelanjaOperasiReportService.php`.
   - Pada driver `pgsql`, gunakan `where(col, '<=' / '>=', $ymd)` langsung agar indeks B-Tree terpakai; pada `sqlite`, pertahankan `whereDate()` (karena SQLite dapat menyimpan `'YYYY-MM-DD 00:00:00'` sehingga perbandingan string `'2026-01-15 00:00:00' <= '2026-01-15'` bernilai `false`).

**Acceptance Criteria WS-1:**
- `php artisan migrate:fresh` dan simulasi migrasi dari user `PPTK` lama berhasil tanpa error.
- Tidak ada `whereDate()` pada kolom `DATE` di service laporan/jadwal SPPD.

---

### WS-2: Invarian Keuangan, Pajak, Pembulatan, RAK & SBM
**Temuan:** `#4`, `#5`, `#9`, `#21`, `#22`, `#23`, `#30`

1. **Penyelarasan Invarian Pagu Tahunan vs RAK Bulanan (`#5` — Keputusan Final: Opsi A):**
   - File: `app/Services/BudgetReservationService.php`, `app/Services/BudgetManagementService.php`, `app/Services/RakImporterService.php`, `app/Http/Controllers/Api/BudgetApiController.php`, `CONSTRAINTS.md`.
   - **Keputusan Desain (Opsi A — Disetujui):** Amandemen resmi `CONSTRAINTS.md` (`EXC-001`) terlebih dahulu agar model *annual pool* tercatat sebagai kebijakan resmi, lalu selaraskan `BudgetManagementService::updateAllocations()`, `RakImporterService::importFromFile()`, dan `BudgetApiController::summary()` ke validasi total tahunan (`totalAlokasiBaru >= totalTerpakaiTahunan`).
2. **Paritas `validateDraft` vs `createDraft` & `REVISI_MINOR` (`#4`, `#9`):**
   - File: `app/Services/ReceiptService.php`, `app/Http/Controllers/Api/ReceiptApiController.php`.
   - Ekstrak dan pakai bersama `resolveTaxOptions()` + helper validasi NPWP di `validateDraft()` dan `calculateItemsAndTaxes()` agar `B3_HONOR` tanpa `golongan_asn`, `has_npwp`, dan spasi kosong pada `npwp_penerima` selalu konsisten.
   - Di `ReceiptApiController::store()`, pisahkan error kode `ValidationException`: hanya gunakan `DUPLICATE_RECEIPT_ATTACHMENT` jika key `lampiran`/`attachments` bermasalah; gunakan `VALIDATION_ERROR` (atau `INVALID_NPWP`) untuk `npwp_penerima` / field lain.
   - Pada `$isMinorRevision` (`REVISI_MINOR`), tolak perubahan `npwp_penerima`, `golongan_asn`, `is_sewa_kendaraan`, `is_pkp`, serta tahun `tanggal_transaksi`, dan lewati hitung-ulang/hapus `kuitansi_pajak` agar NTPN dan `bukti_setor_path` yang sudah tercatat tetap utuh.
3. **Batas Tarif Pajak & Pembulatan Desimal/Overflow (`#21`, `#22`):**
   - File: `app/Services/TaxCalculationService.php`, `app/Services/ReceiptService.php`, `app/Http/Controllers/Api/ReceiptApiController.php`, `app/Models/PengajuanSpj.php`.
   - Di `TaxCalculationService`, tolak `pph21_custom_rate < 0 || > 1`; di `validateTaxCompliance()`, wajibkan setiap komponen pajak `>= 0` dan penjumlahannya sama dengan `total_pajak`.
   - Bulatkan `volume` & `harga_satuan` ke 2 desimal sebelum perkalian, akumulasi bruto dalam integer sen (`round(..., 2)`), validasi `total_harga <= 9999999999999.99` dan `totalBruto <= 9999999999999.99`, serta perbaiki akumulasi float di `PengajuanSpj::recalculateTotals()`.
4. **Hardening `RakImporterService` (`#23`):**
   - File: `app/Services/RakImporterService.php`, `app/Console/Commands/ImportRakCommand.php`.
   - Tolak nilai bulanan/tahunan `< 0`; tolak baris rekening duplikat dalam satu file Excel; validasi seluruh sheet sebelum membuka `DB::transaction()`, lalu kunci baris `anggaran_rekening` secara deterministik (`ORDER BY id ASC`). Catat peringatan/tangani `--tahun` secara eksplisit.
5. **Perbaikan `SbmValidationService` (`#30`):**
   - File: `app/Services/SbmValidationService.php`, `app/Http/Controllers/Api/ReceiptApiController.php`.
   - Normalisasi kategori secara case-insensitive termasuk `B1`–`B6`, tambahkan `'items.*.sbm_item_id' => ['nullable', 'integer']` di `validateDraft`, dan syaratkan minimal 4 karakter untuk pencocokan substring nama item.

**Acceptance Criteria WS-2:**
- `validateDraft` dan `createDraft` menghasilkan `total_pajak` dan `nominal_neto` identik untuk input identik.
- `REVISI_MINOR` tidak dapat mengubah opsi pajak maupun menghapus baris `kuitansi_pajak` ber-NTPN.

---

### WS-3: Keamanan, Validasi Input, File Handling, SLA & Infrastruktur
**Temuan:** `#12`, `#13` (validasi integer), `#14`, `#25`, `#26`, `#34`, `#35`, `#37`

1. **Validasi Integer Strict di Semua Endpoint Filter & FK (`#13`):**
   - File: `ReceiptApiController.php`, `VerificationApiController.php`, `SettlementApiController.php`, `UserManagementApiController.php`, `RekeningManagementApiController.php`, `ReceiptQueryService.php`, `SettlementService.php`, `VerificationService.php`.
   - Tambahkan `'bail', 'integer'` sebelum `exists` dan validasi/cast parameter query `unit_kerja_id` / `unit_id` agar input non-angka mengembalikan 422 (atau diabaikan aman), bukan HTTP 500 `SQLSTATE[22P02]` di PostgreSQL.
2. **Keamanan Ekspor CSV & Private File Preview (`#12`):**
   - File: `ReceiptExportService.php`, `SppdReportExportService.php`, `SettlementApiController.php`, `SettlementService.php`, `ReceiptAttachmentController.php`, `SppdPhotoController.php`, `SppdScheduleService.php`.
   - Gunakan `fputcsv($handle, $csvRow, ',', '"', '')` (RFC 4180).
   - Pada `SettlementApiController::previewDocument()`, periksa whitelist MIME (`application/pdf`, `image/jpeg`, `image/png`) sebelum `inline` dan validasi MIME saat upload di `SettlementService::uploadBundleDocument()`. Batasi `SppdPhotoController::preview()` hanya untuk `image/jpeg` dan `image/png`.
   - Tambahkan header `Cache-Control: private, no-store, max-age=0` dan `Content-Security-Policy` yang sesuai di keempat controller preview.
   - Di `SppdScheduleService::storePhotoFile()`, gunakan `$file->guessExtension() ?: 'jpg'` dan pastikan `newlyStoredPaths` ikut dibersihkan jika transaksi luar di `ReceiptService` gagal.
3. **Manajemen Sesi, Last-Admin & `ResolvesByIdOrNumber` (`#14`, `#25`):**
   - File: `UserManagementApiController.php`, `PasswordController.php`, `ResolvesByIdOrNumber.php`, `ReceiptApiController.php`, `SettlementApiController.php`.
   - Hapus baris `sessions` user dan rotasi `remember_token` saat password, role, atau `unit_kerja_id` diubah di `UserManagementApiController::update()`, serta hapus sesi lain saat user ganti password di `PasswordController::update()`.
   - Tambahkan guard `lockForUpdate()` admin terakhir (`VERIFIKATOR`/`SEKMAT`) di `UserManagementApiController::destroy()`.
   - Tolak `nomor_kuitansi` dan `nomor_bundel` kustom yang hanya berisi angka murni (`not_regex:/^[0-9]+$/`). **Jangan** memblokir karakter `/` karena format resmi aplikasi (`BND-SPP_GU/2026/04/0001`, `KWT/PTR/VERIF/0001`) memang menggunakan `/`.
4. **Fail-Closed Auth, RBAC Route & SLA/Audit (`#26`, `#34`, `#35`):**
   - File: `VerificationService.php`, `VerificationApiController.php`, `ReceiptService.php`, `routes/web.php`, `routes/api.php`, `MasterComplianceApiController.php`, `MasterRekapBelanjaOperasiApiController.php`, `CheckSlaBreachCommand.php`, `AuditTrailService.php`.
   - Kembalikan `[]` di `VerificationService::getQueue()` jika `! $user`; abort `401` di controller jika user null (hapus fallback ID `1`).
   - Tambahkan `permission:kuitansi.view` pada rute `/rekap-belanja-operasi*` dan panggil `ensureVerifierSkpd()` pada endpoint `GET` Compliance & MasterRekap.
   - Perbarui `tenggat_sla` saat siklus `REVISI_MINOR` baru, log `count($tableRows)` di `CheckSlaBreachCommand`, dan simpan `ip_address = null` di `AuditTrailService` saat `app()->runningInConsole()`.
5. **Hardening Config & Docker (`#37`):**
   - File: `config/filesystems.php` (`'serve' => false` pada disk `local`), `config/dompdf.php` (`enable_javascript => false`, `chroot` ke `public_path()` & `storage_path('fonts')`, hapus protokol `http`/`https`), `config/session.php` (default `secure` dari `APP_URL`), tambah middleware security headers (`X-Frame-Options`, `X-Content-Type-Options`, `Referrer-Policy`), dan tambah healthcheck `fordigis.app` di `docker-compose.prod.yml`.

**Acceptance Criteria WS-3:**
- Input `?unit_kerja_id=abc` tidak melempar 500.
- Ubah password/role langsung mencabut sesi aktif user target.
- Preview non-PDF/gambar otomatis turun sebagai `attachment` dengan header `no-store`.

---

### WS-4: Integritas Modul SPPD & Cetakan PDF
**Temuan:** `#2`, `#3`, `#10` (backend), `#15` (`PPTK_KEL`), `#17`, `#31`, `#32` (`resolveGolonganAsn`), `#40`

1. **Tutup IDOR `pegawai_id` & Kebocoran Jadwal Lintas Unit (`#2`):**
   - File: `SppdAssignmentApiController.php`, `ReceiptApiController.php`, `SppdScheduleService.php`.
   - Panggil `hasForeignUnitPegawai($user, $pegawaiIds)` (403) pada `store()` dan `update()` di kedua controller.
   - Tambahkan parameter `?User $viewer = null` pada `assertNoConflictsWithLock()` dan `syncParticipantsAndPhotos()`, lalu teruskan ke `findConflicts()` agar redaksi lintas unit selalu aktif.
2. **Perbaiki Guard SPPD Terhubung di `ReceiptService::updateReceipt()` (`#3`):**
   - File: `app/Services/ReceiptService.php` (baris 282).
   - Aktifkan guard penolakan perubahan peserta SPPD tertaut setiap kali `array_key_exists('sppd_peserta', $data)` atau `sppd_peserta_synced` bernilai true (termasuk array kosong `[]`), dan bandingkan daftar peserta yang dinormalisasi beserta `tujuan`.
3. **Perbaiki `SppdAssignmentService` & `SppdAssignmentApiController` (`#10`, `#15`, `#17`, `#31`, `#32`):**
   - File: `UpdateSppdAssignmentRequest.php`, `SppdAssignmentService.php`, `SppdAssignmentApiController.php`, `PegawaiApiController.php`.
   - Izinkan `status = 'SELESAI'` di `UpdateSppdAssignmentRequest` hanya saat assignment sudah tertaut `kuitansi_id` (tolak di service jika belum tertaut).
   - Di `syncPeserta()`, pertahankan `pengikut`, `dibayar_semula`, dan `keterangan_lain` yang sudah ada jika key tersebut tidak dikirim.
   - Di `listForUser()` dan `canAccess()`, gunakan `visibleToPptk()` / `canAccessRekening()` agar `PPTK_KEL` dapat mengakses SPPD Kelurahannya yang memakai rekening SPPD Kecamatan.
   - Di `linkExistingKuitansi()`, wajibkan `$totalBiaya > 0` dan selisih `< 0.01` terhadap `nominal_bruto`.
   - Di `checkConflicts()`, resolve `kuitansi_id` otomatis dari `exclude_sppd_assignment_id`; tangkap `InvalidArgumentException` & `PaguOverlimitException` sebagai 422 di controller; teruskan `$request->user()` sebagai `$actor` saat sinkron ke `ReceiptService::updateReceipt()`; kunci `kuitansi` sebelum `sppd_assignments` untuk mencegah deadlock.
   - Normalisasi `pegawai.nik` di `PegawaiApiController` dan perbaiki `resolveGolonganAsn()` agar membaca peserta ASN pertama (atau golongan tertinggi).
4. **Perbaikan Template PDF SPPD & Lembar Kendali (`#17`, `#40`):**
   - File: `resources/views/pdf/sppd/kwitansi.blade.php`, `daftar-nominatif.blade.php`, `rincian-biaya.blade.php`, `spd-belakang.blade.php`, `surat-tugas.blade.php`, `rekap-sppd.blade.php`, `lembar-kendali.blade.php`, `rekap-kuitansi.blade.php`.
   - Gunakan `$rekening->unitKerja` sebagai nama/NIP Bendahara pembayar saat SPPD lintas unit Kelurahan; tampilkan `$assignment->pemberi_perintah_jabatan`; ganti `$sisa !== 0.0` menjadi `abs($sisa) >= 0.01`; tampilkan rentang tanggal `s/d` untuk perjalanan multi-hari; ganti `NIP:` menjadi `NIP/NIK:` di Rekap SPPD; pakai `Carbon::locale('id')->translatedFormat('d F Y')` dan cek `file_exists()` untuk logo di Lembar Kendali.

**Acceptance Criteria WS-4:**
- Kelurahan A mendapat 403 saat menyisipkan `pegawai_id` unit lain pada create/update SPPD & kuitansi.
- `PPTK_KEL` dapat melihat dan mengunduh PDF SPPD Kelurahannya yang memakai rekening Kecamatan.
- Mengirim `sppd_peserta: []` pada kuitansi tertaut SPPD ditolak 422 (data peserta dan foto tetap utuh).

---

### WS-5: Siklus Kuitansi, Verifikasi, Bundel SPJ & Rekap Belanja Operasi
**Temuan:** `#1` (backend check), `#6`, `#7`, `#8`, `#15` (Rekap), `#24`, `#27`, `#28`, `#33`

1. **Normalisasi Checklist di Workspace Verifikasi (`#6`):**
   - File: `app/Services/VerificationService.php` (baris 152).
   - Panggil `$this->normalizeChecklistCategory($kuitansi->rekening?->kategori_belanja ?? 'B.1')` di `getDetailForWorkspace()`.
2. **Tutup Celah IDOR & Concurrency Bundel (`#7`, `#8`):**
   - File: `app/Models/User.php`, `app/Services/SettlementService.php`, `app/Http/Controllers/Api/ReceiptApiController.php`.
   - Di `User::isKelurahanScoped()`, kembalikan `false` lebih awal jika `$this->isSkpdWide()`.
   - Di `SettlementService::createBundle()`, gunakan `$user->isSkpdWide()` untuk otorisasi lintas unit (cegah `BPP` Kecamatan membundel kuitansi Kelurahan); pisahkan guard baca vs mutasi bundel sehingga `BP` tidak bisa memodifikasi `LPJ_BPP` milik Kelurahan.
   - Pindahkan logika transaksi `taxSettlement()` dari `ReceiptApiController` ke `ReceiptService` (sesuai `CONSTRAINTS.md` §4: *Controller Tipis, Service Tebal*), lalu kunci baris `PengajuanSpj` aktif dengan `lockForUpdate()` sebelum mengunci `kuitansi` dan mengecek `status_bundel`. Di `SettlementService::recordSipdSp2d()`, kunci seluruh baris `kuitansi` dalam bundel (`orderBy('id')`) dan pastikan berstatus `DIBUNDEL`.
3. **Auto-Numbering Aman, Self-Approval PPTK & Partial `taxSettlement` (`#24`, `#27`, `#28`):**
   - File: `ReceiptService.php`, `SettlementService.php`, `ReceiptWorkflowService.php`, `ReceiptApiController.php`.
   - Perbaiki `generateNextNomorKuitansi()` & `generateNextNomorBundel()` dengan kunci per prefix (`pg_advisory_xact_lock` di PostgreSQL) dan sorting numerik agar aman melewati `9999` atau akhiran kustom.
   - Tambahkan guard self-approval `(int) $kuitansi->user_id === (int) $actor->id` di `ReceiptWorkflowService::approveByPptk()` dan guard `$actor->isReadOnlyRole()` di `SettlementService::submitForPpk()`.
   - Di `ReceiptApiController::taxSettlement()`, pertahankan `kode_billing` dan `tanggal_setor` lama jika tidak dikirim dalam payload.
4. **Akurasi Laporan Rekap Belanja Operasi (`#15`, `#33`):**
   - File: `app/Services/RekapBelanjaOperasiReportService.php`.
   - Sertakan realisasi SPPD Kelurahan yang memakai rekening SPPD Kecamatan saat memfilter unit Kelurahan (dengan pagu 0 agar tidak terhitung ganda); set `master_rekap_id = null` untuk baris `unmapped` dari pos nonaktif; tambahkan metadata `kuitansi_total` / `kuitansi_truncated` pada drilldown; dan batasi filter 1-sisi tanggal ke tahun kalender yang sama.

**Acceptance Criteria WS-5:**
- Kuitansi dengan rekening `B1_ATK`–`B6_MODAL` menampilkan checklist lengkap di workspace dan dapat disetujui.
- `BPP` Kecamatan mendapat 403/422 saat mencoba membundel kuitansi Kelurahan, dan `BP` tidak dapat mengubah `LPJ_BPP` Kelurahan.
- Total Rekap Belanja Operasi seluruh unit selalu sama dengan total SKPD.

---

### WS-6: Perbaikan Kontrak & State Frontend (Vue 3 / Inertia)
**Temuan:** `#1` (frontend), `#10` (frontend), `#11`, `#16`, `#20`, `#29`, `#38`, `#39`, `#41`

1. **Alur Bundel PPK & Permission Tombol (`#1`, `#41`):**
   - File: `resources/js/Services/settlementService.js`, `resources/js/Pages/Bundles/Index.vue`.
   - Ubah modal **"Sahkan Bundel (PPK)"** agar menampilkan checklist Bagian A dan mengirim `checklist_bagian_a` ke `approvePpk(bundleId, checklistBagianA)`.
   - Sembunyikan tombol **"Input NTPN"** saat `bundle.status === 'DISETUJUI_PPK'`.
2. **Halaman Kuitansi (`Create.vue`, `Edit.vue`, `Index.vue`, `ReceiptDetailDrawer.vue`, `RAKSelectorModal.vue`) (`#11`, `#16`, `#20`, `#29`, `#39`, `#41`):**
   - Di `Edit.vue`: bersihkan `file` terunggah pada `checklistItems` dan reload `existingAttachments` segera setelah `updateReceipt()` sukses sebelum memanggil `submitReceipt()`/`resubmitRevision()`; baca `catatan_verifikasi || catatan_pptk` untuk banner `revisionNote`.
   - Di `Create.vue` & `Edit.vue`: tambahkan counter request & watcher `tanggal_transaksi` pada `refreshTaxPreview()`, filter baris item kosong konsisten di `validateDraft`, blokir submit jika `sppdHasConflict === true`, dan hanya tampilkan pesan duplikasi SHA-256 jika error berasal dari `lampiran`/`attachments`.
   - Di `RAKSelectorModal.vue`: kosongkan `rakContext` sebelum fetch, tambahkan `!loadingContext` ke `canProceed`, dan gunakan token urutan request.
   - Di `Receipts/Index.vue`: jangan saring `subKegiatanList`/`rekeningList` Kecamatan SPPD pada user unit-scoped, dan pertahankan halaman aktif saat refresh dari `ReceiptDetailDrawer`.
3. **Verifikasi, Penugasan SPPD, Master Data & Utilitas Bersama (`#10`, `#16`, `#20`, `#38`, `#41`):**
   - Di `Verification/Workspace.vue`: isi notes default `"Sesuai..."` hanya saat `ui_status === 'VALID'`, perbaiki pembacaan `nomor_kuitansi` & `revision_history`, dan cegah double-click di `RevisionDrawer.vue`.
   - Di `SppdAssignments/Form.vue`, `Index.vue`, `Show.vue`: pertahankan `pengikut`, `dibayar_semula`, `keterangan_lain`; nonaktifkan/kelola `status` `SELESAI` saat tertaut kuitansi; sembunyikan aksi mutasi SPPD Kelurahan bagi `BP`; dan tampilkan pesan error 422 Laravel (`err.response?.data?.message`).
   - Di `Compliance/Index.vue`: kirim `kode_dokumen` uppercase. Di `Users/Index.vue`: bersihkan/prune `sub_kegiatan_codes` saat ganti Unit Kerja. Di `Pegawai/Index.vue`: mundur ke `last_page` saat halaman saat ini kosong setelah hapus.
   - Di `useTableQuery.js` & `Utils/date.js` & `SppdParticipantsSection.vue`: perbaiki `resetFilters()` (flag `suppressWatch` + `clearTimeout`), pertahankan `window.history.state`, tambahkan `onBeforeUnmount` di seluruh timer debounce, buat helper `todayLocalIso()` (WIB) dan perbaikan `formatTanggalIndo` untuk Safari, serta hapus `participantPreviewUrls` yang bocor dan tak terpakai.
   - Di `Public/VerifyReceipt.vue`: sembunyikan blok nominal/detail saat `!verification.is_valid`.

**Acceptance Criteria WS-6:**
- `npm run build` sukses tanpa error/warning.
- PPK berhasil mengesahkan bundel melalui UI; user `Edit.vue` tidak terjebak loop SHA-256 saat submit gagal; tanggal default form selalu sesuai tanggal lokal WIB.

---

### WS-7: Konsolidasi Kode, Pembersihan Kode Mati & Test Regresi
**Temuan:** `#19` (dan seluruh celah test dari audit)

1. **Konsolidasi Normalisasi Kategori & Hapus Kode Mati:**
   - Satukan helper normalisasi kategori `B.1`–`B.6` di satu tempat backend (mis. method/enum di `AnggaranRekening` atau helper bersama) dan satu utilitas frontend (`Utils/`).
   - Hapus kode mati yang telah terverifikasi 0 pemanggil: `ConfirmablePasswordController.php` + rute `password.confirm` + `Pages/Auth/ConfirmPassword.vue`, 4 komponen Breeze Vue tak terpakai (`TextInput.vue`, `InputLabel.vue`, `InputError.vue`, `PrimaryButton.vue`), `User::canManageUnitBudget()`, `User::pptkAssignments()`, `ReceiptExportService::streamExport()`.
   - **Status Legacy `TERVERIFIKASI` & `MENUNGGU_LURAH`:** Jangan langsung menghapus referensi `TERVERIFIKASI` sebelum membuat migrasi data produksi yang mengonversi `TERVERIFIKASI` → `LOLOS_VERIFIKASI` (migrasi `2026_11_21` hanya memigrasikan `MENUNGGU_LURAH`). Untuk `MENUNGGU_LURAH`, perbarui test terkait (`KelurahanLurahWorkflowTest`, `KelurahanVerificationScopeTest`) sebelum menghapus cabang legacy.
   - Sinkronkan `User::canDeleteReceipt()` dengan `ReceiptService::deleteReceipt()` (sertakan cek NTPN/bukti setor).
2. **Penambahan Test Regresi Wajib:**
   - Paritas `validateDraft` vs `createDraft` pada `B3_HONOR` tanpa `golongan_asn` dan `has_npwp: false`.
   - Imutabilitas opsi pajak & NTPN saat `REVISI_MINOR`.
   - Konsistensi pagu tahunan `reserveBudget` vs `updateAllocations` / `RakImporterService`.
   - Gerbang NTPN pada `LPJ_BPP` (`ntpn_gate_lpj_bpp`) dan race condition `approveByPpk` vs `taxSettlement`.
   - Workspace verifikasi untuk rekening berkode `B1_ATK`–`B6_MODAL`.
   - IDOR `pegawai_id` lintas unit & proteksi `sppd_peserta: []` pada kuitansi tertaut SPPD.
   - Input filter non-numeric (`unit_kerja_id=abc`) pada endpoint daftar.

---

## Commands Verifikasi Akhir
Jalankan seluruh perintah berikut dari direktori `fordigis-app/` setelah semua workstream selesai:
- Code style: `./vendor/bin/pint --test`
- Test suite penuh: `php artisan test`
- Build frontend produksi: `npm run build`
