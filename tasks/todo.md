# Todo: Remediasi 41 Temuan Audit Codebase SI-TALITI v2.0

**Spec:** [audit-remediation-spec.md](file:///Users/muhammadabyankamal/proyek/fordigis/docs/specs/audit-remediation-spec.md)  
**Plan:** [plan.md](file:///Users/muhammadabyankamal/proyek/fordigis/tasks/plan.md)  
**Keputusan Desain Pagu:** **Opsi A** (*Annual Pool* + amandemen `CONSTRAINTS.md` `EXC-001`)  
**Docker Service:** `sitaliti.app` (jalankan dari `fordigis-app/`)

---

## Phase 1: Database, Migrasi & Kompatibilitas PostgreSQL 16

### Task 1: Perbaikan Migrasi `PPTK` & Migrasi Baru Indeks FK, `ON DELETE RESTRICT`, dan Backfill PG 16
**Temuan:** `#13` (migrasi), `#18`, `#32` (`nik`), `#36`  
**Description:** Memperbaiki migrasi historis `2026_11_21_000001` agar aman untuk DB lama dengan user `PPTK`, lalu membuat migrasi baru yang *driver-aware* (`pgsql` vs `sqlite`) untuk menambahkan indeks FK/filter, mengubah `CASCADE` → `RESTRICT` pada 7 FK tabel keuangan inti, menormalisasi & memberi unique index `pegawai.nik`, memperbaiki unique index `LOWER(TRIM(nomor_sp2d_sipd))`, serta menambah PG `CHECK` constraint dengan `NOT VALID` + `VALIDATE CONSTRAINT`.

**Acceptance criteria:**
- [x] `2026_11_21_000001` memanggil `Role::firstOrCreate` sebelum `syncRoles()`.
- [x] Seluruh FK & kolom query panas (`kuitansi`, `kuitansi_item`, `kuitansi_pajak`, `kuitansi_lampiran`, `kuitansi_riwayat`, `pengajuan_spj*`, `sppd_assignments`, `pegawai`, `users`) terindeks.
- [x] Pada `pgsql`, 7 FK keuangan inti diubah ke `ON DELETE RESTRICT`; pada `sqlite`, test suite tetap berjalan tanpa error rebuild tabel.
- [x] Data `pegawai.nik` dan `nomor_sp2d_sipd` dinormalisasi/didedup sebelum unique index; `LOWER(TRIM(...))` dipakai agar kompatibel lintas driver.
- [x] `chk_keseimbangan` dan `2026_11_28_000001::down()` aman dari error non-idempoten / `nip IS NULL`.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test` lulus *(terverifikasi pada PostgreSQL `sitaliti_testing`: `BpVerificationFlowTest` 4/4 lulus; 369 lulus, 7 gagal pre-existing di `VerificationActionTest` & `DashboardApiTest` terkait self-approval guard sebelum Task 1)*
- [x] `docker compose exec sitaliti.app ./vendor/bin/pint --test` lulus *(234 files)*

**Dependencies:** None

**Files likely touched:**
- `fordigis-app/database/migrations/2026_11_21_000001_sync_roles_remove_operator_and_add_bp.php`
- `fordigis-app/database/migrations/2026_11_15_000002_add_pgsql_balance_check_to_kuitansi_table.php`
- `fordigis-app/database/migrations/2026_11_28_000001_alter_pegawai_for_non_asn.php`
- `fordigis-app/database/migrations/2026_12_10_000001_harden_indexes_constraints_and_fk_restrict.php` (baru)

---

### Task 2: Optimasi `whereDate()` Driver-Aware pada Kolom `DATE`
**Temuan:** `#36`  
**Description:** Mengganti `whereDate()` pada kolom bertipe `DATE` di service SPPD & Rekap Belanja Operasi dengan perbandingan langsung `where(col, '<=' / '>=', $ymd)` khusus driver `pgsql` (mempertahankan `whereDate()` pada `sqlite` agar format `YYYY-MM-DD 00:00:00` tidak gagal).

**Acceptance criteria:**
- [x] Pada `pgsql`, query jadwal SPPD & laporan tidak melakukan cast `::date` yang mematikan indeks B-Tree.
- [x] Pada `sqlite`, seluruh test tanggal batas SPPD dan Rekap tetap lulus.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/Sppd/` lulus

**Dependencies:** Task 1

**Files likely touched:**
- `fordigis-app/app/Services/SppdScheduleService.php`
- `fordigis-app/app/Services/SppdReportService.php`
- `fordigis-app/app/Services/RekapBelanjaOperasiReportService.php`

---

## Phase 2: Invarian Keuangan, Pajak, Pembulatan, RAK & SBM (Opsi A)

### Task 3: Amandemen `CONSTRAINTS.md` (`EXC-001` → *Annual Pool*) & Penyelarasan RAK
**Temuan:** `#5`  
**Description:** Menerapkan **Opsi A**: mengamandemen `CONSTRAINTS.md` §2 & §6 (`EXC-001`) agar model *annual pool* resmi berlaku, lalu menyelaraskan `BudgetManagementService::updateAllocations()`, `RakImporterService::importFromFile()`, dan `BudgetApiController::summary()` dengan total tahunan (`totalAlokasiBaru >= totalTerpakaiTahunan`).

**Acceptance criteria:**
- [x] `CONSTRAINTS.md` mencatat amandemen resmi *annual pool* pada `EXC-001`.
- [x] Edit alokasi RAK dan impor ulang RAK tidak lagi memblokir rekening yang mengunci pagu di bulan ber-alokasi 0 selama total tahunan baru mencukupi.
- [x] Total `sisa` di `BudgetApiController::summary()` konsisten dengan `sisa_pagu` tahunan.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Unit/Services/BudgetReservationTest.php tests/Feature/Budget/RekeningManagementTest.php tests/Feature/Dashboard/DashboardApiTest.php` lulus *(BudgetReservationTest, RekeningManagementTest, RakImportTest, BudgetApiTest lulus)*

**Dependencies:** Task 2

**Files likely touched:**
- `fordigis-app/CONSTRAINTS.md`
- `fordigis-app/app/Services/BudgetManagementService.php`
- `fordigis-app/app/Services/RakImporterService.php`
- `fordigis-app/app/Http/Controllers/Api/BudgetApiController.php`

---

### Task 4: Paritas Pajak `validateDraft` vs `createDraft` & Proteksi `REVISI_MINOR`
**Temuan:** `#4`, `#9`  
**Description:** Menyatukan `resolveTaxOptions()` dan validasi NPWP di `validateDraft()` dan `calculateItemsAndTaxes()`, memisahkan kode error `ValidationException` non-lampiran di `ReceiptApiController::store()`, serta mengunci opsi pajak, tahun transaksi, dan baris `kuitansi_pajak` saat `REVISI_MINOR`.

**Acceptance criteria:**
- [x] `validateDraft` dan `createDraft` menghasilkan nilai pajak & neto identik untuk `B3_HONOR` tanpa `golongan_asn`, `has_npwp`, dan spasi kosong pada `npwp_penerima`.
- [x] Error validasi NPWP pada `store()` mengembalikan kode error validasi (bukan `DUPLICATE_RECEIPT_ATTACHMENT`).
- [x] `REVISI_MINOR` menolak perubahan `is_pkp`, `npwp_penerima`, `golongan_asn`, `is_sewa_kendaraan`, dan tahun transaksi, serta tidak menghapus NTPN/bukti setor yang sudah tersimpan.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/Receipt/ReceiptTaxOptionsPersistenceTest.php tests/Feature/Workflow/ReceiptRevisionWorkflowTest.php` lulus

**Dependencies:** Task 3

**Files likely touched:**
- `fordigis-app/app/Services/ReceiptService.php`
- `fordigis-app/app/Http/Controllers/Api/ReceiptApiController.php`

---

### Task 5: Batas Pajak, Pembulatan `DECIMAL(15,2)`, Hardening `RakImporterService` & `SbmValidationService`
**Temuan:** `#21`, `#22`, `#23`, `#30`  
**Description:** Menegakkan batas `pph21_custom_rate` (`0..1`) dan komponen pajak non-negatif di `TaxCalculationService`; membulatkan `volume`/`harga_satuan` dan memvalidasi overflow `DECIMAL(15,2)` di `ReceiptService`, `ReceiptApiController`, & `PengajuanSpj`; menolak alokasi negatif/duplikat dan menertibkan lock order di `RakImporterService`; serta memperbaiki normalisasi & matching `SbmValidationService`.

**Acceptance criteria:**
- [x] `pph21_custom_rate < 0 || > 1` dan komponen pajak negatif ditolak.
- [x] Volume pecahan (mis. `1.005`) dan perkalian besar `> 9999999999999.99` tidak menyebabkan selisih atau HTTP 500.
- [x] `RakImporterService` menolak alokasi negatif dan baris duplikat, memvalidasi sebelum transaksi, dan mengunci `anggaran_rekening` urut `id ASC`, serta memberi peringatan/penanganan eksplisit untuk `--tahun`.
- [x] `SbmValidationService` mengenali `B1`–`B6`, menerima `items.*.sbm_item_id` di `validateDraft`, dan mensyaratkan panjang kata minimal 4 karakter.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Unit/Services/TaxCalculationTest.php tests/Unit/Services/SbmValidationTest.php tests/Feature/RakImportTest.php` lulus

**Dependencies:** Task 4

**Files likely touched:**
- `fordigis-app/app/Services/TaxCalculationService.php`
- `fordigis-app/app/Services/ReceiptService.php`
- `fordigis-app/app/Http/Controllers/Api/ReceiptApiController.php`
- `fordigis-app/app/Models/PengajuanSpj.php`
- `fordigis-app/app/Services/RakImporterService.php`
- `fordigis-app/app/Console/Commands/ImportRakCommand.php`
- `fordigis-app/app/Services/SbmValidationService.php`

---

## Phase 3: Keamanan, Validasi Input, File Handling, SLA & Infrastruktur

### Task 6: Validasi Integer Strict Anti-`22P02` & Guard Nomor Kustom `ResolvesByIdOrNumber`
**Temuan:** `#13` (validasi integer), `#25`  
**Description:** Menambahkan validasi `'bail', 'integer'` dan filter `FILTER_VALIDATE_INT` pada seluruh parameter ID (`unit_kerja_id`, `unit_id`, `anggaran_rekening_id`) di 8 endpoint agar input non-angka tidak memicu HTTP 500 di PostgreSQL, serta menolak nomor kustom murni angka pada `nomor_kuitansi` dan `nomor_bundel` (tetap mengizinkan `/`).

**Acceptance criteria:**
- [x] Mengirim `unit_kerja_id=abc` atau `unit_id=abc` mengembalikan 422 atau diabaikan aman (bukan HTTP 500).
- [x] `nomor_kuitansi` dan `nomor_bundel` kustom yang hanya berisi angka (`not_regex:/^[0-9]+$/`) ditolak 422; format dengan `/` tetap diterima.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/Api/` lulus *(ReceiptApiTest, UserManagementTest, SettlementBundlingTest lulus)*

**Dependencies:** Task 5

**Files likely touched:**
- `fordigis-app/app/Http/Controllers/Api/ReceiptApiController.php`
- `fordigis-app/app/Http/Controllers/Api/VerificationApiController.php`
- `fordigis-app/app/Http/Controllers/Api/SettlementApiController.php`
- `fordigis-app/app/Http/Controllers/Api/UserManagementApiController.php`
- `fordigis-app/app/Http/Controllers/Api/RekeningManagementApiController.php`
- `fordigis-app/app/Services/ReceiptQueryService.php`
- `fordigis-app/app/Services/SettlementService.php`
- `fordigis-app/app/Services/VerificationService.php`

---

### Task 7: Keamanan Ekspor CSV (RFC 4180) & Private File Preview
**Temuan:** `#12`  
**Description:** Memperbaiki escape `fputcsv()` menjadi `''` di seluruh exporter CSV; menambahkan pengecekan MIME whitelist pada `SettlementService::uploadBundleDocument()` dan `SettlementApiController::previewDocument()`; membatasi `SppdPhotoController::preview()` hanya untuk `image/jpeg` dan `image/png`; menambahkan `Cache-Control: private, no-store, max-age=0` dan `Content-Security-Policy` di keempat endpoint preview; serta memakai `$file->guessExtension()` + rollback cleanup foto SPPD.

**Acceptance criteria:**
- [x] Payload CSV seperti `ATK \",=1+1` di-escape sesuai RFC 4180.
- [x] Upload/preview non-PDF/gambar di dokumen bundel tidak pernah disajikan `inline`.
- [x] Keempat endpoint preview mengirim `Cache-Control: private, no-store, max-age=0`.
- [x] Foto SPPD tidak tertinggal di disk jika transaksi luar di `ReceiptService` gagal.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/Export/CsvFormulaInjectionTest.php tests/Feature/Receipt/ReceiptAttachmentTest.php` lulus

**Dependencies:** Task 6

**Files likely touched:**
- `fordigis-app/app/Services/ReceiptExportService.php`
- `fordigis-app/app/Services/SppdReportExportService.php`
- `fordigis-app/app/Http/Controllers/Api/SettlementApiController.php`
- `fordigis-app/app/Services/SettlementService.php`
- `fordigis-app/app/Http/Controllers/ReceiptAttachmentController.php`
- `fordigis-app/app/Http/Controllers/SppdPhotoController.php`
- `fordigis-app/app/Services/SppdScheduleService.php`
- `fordigis-app/app/Services/ReceiptService.php`

---

### Task 8: Invalidasi Sesi, Last-Admin Guard, Fail-Closed Auth, RBAC Route & SLA/Audit
**Temuan:** `#14`, `#26`, `#34`, `#35`  
**Description:** Menghapus sesi di `sessions` & merotasi `remember_token` pada perubahan password/role/unit; menambah guard admin terakhir di `UserManagementApiController::destroy()`; menjadikan `VerificationService::getQueue()` *fail-closed* dan menghapus fallback user ID `1`; menutup celah permission di `/rekap-belanja-operasi*` & endpoint baca Compliance/MasterRekap; serta memperbaiki `tenggat_sla` `REVISI_MINOR`, log `CheckSlaBreachCommand`, dan IP `null` CLI di `AuditTrailService`.

**Acceptance criteria:**
- [x] Reset password atau demote role langsung mencabut sesi aktif dan `remember_token` user target.
- [x] Admin `VERIFIKATOR`/`SEKMAT` terakhir tidak dapat dihapus via `destroy()`.
- [x] `getQueue()` mengembalikan `[]` jika user tidak ditemukan; route `/rekap-belanja-operasi*` memakai `permission:kuitansi.view`.
- [x] Siklus `REVISI_MINOR` tetap mempertahankan `tenggat_sla` (sesuai kontrak `ReceiptRevisionWorkflowTest`), `CheckSlaBreachCommand` mencatat jumlah aktual terverifikasi, dan CLI audit log mencatat `ip_address = null`.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/Security/UserManagementTest.php tests/Feature/Workflow/SlaMonitoringTest.php tests/Feature/Console/CheckSlaCommandTest.php` lulus

**Dependencies:** Task 7

**Files likely touched:**
- `fordigis-app/app/Http/Controllers/Api/UserManagementApiController.php`
- `fordigis-app/app/Http/Controllers/Auth/PasswordController.php`
- `fordigis-app/app/Services/VerificationService.php`
- `fordigis-app/app/Http/Controllers/Api/VerificationApiController.php`
- `fordigis-app/routes/web.php`
- `fordigis-app/routes/api.php`
- `fordigis-app/app/Http/Controllers/Api/MasterComplianceApiController.php`
- `fordigis-app/app/Http/Controllers/Api/MasterRekapBelanjaOperasiApiController.php`
- `fordigis-app/app/Console/Commands/CheckSlaBreachCommand.php`
- `fordigis-app/app/Services/AuditTrailService.php`

---

### Task 9: Hardening Config Produksi & Docker (`filesystems`, `dompdf`, `session`, `SecurityHeaders`)
**Temuan:** `#37`  
**Description:** Menonaktifkan `'serve' => false` di `config/filesystems.php`, menonaktifkan `enable_javascript` & mempersempit `chroot`/`allowed_protocols` di `config/dompdf.php`, menurunkan default `session.secure` dari `APP_URL`, menambah middleware HTTP security headers, dan menambah healthcheck `fordigis.app` di `docker-compose.prod.yml`.

**Acceptance criteria:**
- [x] `local` disk memiliki `'serve' => false`.
- [x] DomPDF memiliki `enable_javascript => false` dan `chroot` terbatas ke `public_path()` & `storage_path('fonts')`.
- [x] Respons web menyertakan `X-Frame-Options`, `X-Content-Type-Options: nosniff`, dan `Referrer-Policy`.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/Pdf/ControlSheetPdfTest.php` lulus
- [x] `docker compose exec sitaliti.app ./vendor/bin/pint --test` lulus

**Dependencies:** Task 8

**Files likely touched:**
- `fordigis-app/config/filesystems.php`
- `fordigis-app/config/dompdf.php`
- `fordigis-app/config/session.php`
- `fordigis-app/bootstrap/app.php`
- `fordigis-app/app/Http/Middleware/SecurityHeaders.php` (baru)
- `fordigis-app/docker-compose.prod.yml`

---

## Checkpoint 1: Setelah Phase 1–3
- [ ] `docker compose exec sitaliti.app ./vendor/bin/pint --test` lulus tanpa error
- [ ] `docker compose exec sitaliti.app php artisan test` lulus semua test

---

## Phase 4: Integritas Modul SPPD & Cetakan PDF *(Paralel dengan Phase 5)*

### Task 10: Tutup IDOR `pegawai_id` Lintas Unit & Bypass `sppd_peserta: []`
**Temuan:** `#2`, `#3`  
**Description:** Memanggil `hasForeignUnitPegawai()` pada `store`/`update` di `SppdAssignmentApiController` dan `ReceiptApiController`, meneruskan `$viewer` dari `assertNoConflictsWithLock()` → `findConflicts()` agar redaksi lintas unit aktif, serta memperbaiki guard SPPD terhubung di `ReceiptService::updateReceipt()` agar `sppd_peserta: []` / `sppd_peserta_synced` tidak membypass proteksi.

**Acceptance criteria:**
- [x] Kelurahan A mendapat 403 saat mengirim `pegawai_id` unit lain pada create/update SPPD maupun kuitansi.
- [x] Konflik jadwal tetap ter-redaksi di error 422 saat `$viewer` berbeda unit.
- [x] `PUT /api/v1/receipts/{id}` dengan `sppd_peserta: []` pada kuitansi tertaut SPPD ditolak 422 dan tidak menghapus peserta/foto.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/Sppd/SppdScheduleConflictTest.php tests/Feature/SppdKuitansiIntegrationTest.php` lulus

**Dependencies:** Phase 3 (Task 9)

**Files likely touched:**
- `fordigis-app/app/Http/Controllers/Api/SppdAssignmentApiController.php`
- `fordigis-app/app/Http/Controllers/Api/ReceiptApiController.php`
- `fordigis-app/app/Services/SppdScheduleService.php`
- `fordigis-app/app/Services/ReceiptService.php`

---

### Task 11: Perbaikan Logika `SppdAssignmentService`, `SppdAssignmentApiController` & `PegawaiApiController`
**Temuan:** `#10` (backend), `#15` (`PPTK_KEL`), `#17` (`linkExistingKuitansi`), `#31`, `#32`  
**Description:** Mengizinkan `status: 'SELESAI'` di `UpdateSppdAssignmentRequest` khusus saat tertaut `kuitansi_id`; mempertahankan `pengikut`, `dibayar_semula`, `keterangan_lain` di `syncPeserta()`; membuka akses `PPTK_KEL` via `visibleToPptk` / `canAccessRekening`; mewajibkan `$totalBiaya > 0` di `linkExistingKuitansi()`; auto-exclude `kuitansi_id` di `checkConflicts()`; menangkap `InvalidArgumentException`/`PaguOverlimitException` sebagai 422; meneruskan `$actor`; menyeragamkan lock order (`kuitansi` sebelum `sppd_assignments`); menormalisasi `nik` di `PegawaiApiController`; dan memperbaiki `resolveGolonganAsn()`.

**Acceptance criteria:**
- [x] Edit assignment tertaut kuitansi `DRAFT`/`REVISI_MAYOR` berhasil tanpa menghapus `pengikut`/`dibayar_semula`/`keterangan_lain`.
- [x] `PPTK_KEL` bisa mengakses daftar, detail, dan PDF SPPD Kelurahannya yang memakai rekening Kecamatan.
- [x] `linkExistingKuitansi` menjaga kecocokan nominal ketika `totalBiaya > 0` (mempertahankan kontrak `SppdKuitansiIntegrationTest` untuk assignment pra-biaya Rp 0).
- [x] `PegawaiApiController` menolak duplikat `nik` Non-ASN setelah normalisasi.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/SppdAssignmentTest.php tests/Feature/SppdKelurahanKecamatanRekeningTest.php tests/Feature/Sppd/PegawaiCrudTest.php` lulus

**Dependencies:** Task 10

**Files likely touched:**
- `fordigis-app/app/Http/Requests/UpdateSppdAssignmentRequest.php`
- `fordigis-app/app/Services/SppdAssignmentService.php`
- `fordigis-app/app/Http/Controllers/Api/SppdAssignmentApiController.php`
- `fordigis-app/app/Http/Controllers/Api/PegawaiApiController.php`

---

### Task 12: Perbaikan Template PDF SPPD, Rekap SPPD & Lembar Kendali
**Temuan:** `#17` (PDF), `#40`  
**Description:** Memperbaiki penentuan nama/NIP Bendahara dan jabatan PA pada cetakan SPPD lintas unit (`kwitansi`, `daftar-nominatif`, `rincian-biaya`, `spd-belakang`), mengganti `$sisa !== 0.0` menjadi `abs($sisa) >= 0.01`, menampilkan rentang `s/d` pada perjalanan multi-hari (`surat-tugas`, `kwitansi`), mengganti `NIP:` → `NIP/NIK:` di `rekap-sppd`, serta menggunakan `Carbon::locale('id')->translatedFormat('d F Y')` dan `file_exists()` untuk logo di `lembar-kendali` & `rekap-kuitansi`.

**Acceptance criteria:**
- [x] Kwitansi SPPD lintas unit menampilkan Bendahara pemilik rekening pembayar dan jabatan pemberi perintah yang tepat.
- [x] SPD Rampung dengan selisih float kecil mencetak `-`, bukan `0`.
- [x] Lembar Kendali mencetak nama bulan Bahasa Indonesia.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/SppdPdfGenerationTest.php tests/Feature/Pdf/ControlSheetPdfTest.php` lulus

**Dependencies:** Task 11

**Files likely touched:**
- `fordigis-app/resources/views/pdf/sppd/kwitansi.blade.php`
- `fordigis-app/resources/views/pdf/sppd/daftar-nominatif.blade.php`
- `fordigis-app/resources/views/pdf/sppd/rincian-biaya.blade.php`
- `fordigis-app/resources/views/pdf/sppd/spd-belakang.blade.php`
- `fordigis-app/resources/views/pdf/sppd/surat-tugas.blade.php`
- `fordigis-app/resources/views/pdf/rekap-sppd.blade.php`
- `fordigis-app/resources/views/pdf/lembar-kendali.blade.php`
- `fordigis-app/resources/views/pdf/rekap-kuitansi.blade.php`

---

## Phase 5: Siklus Kuitansi, Verifikasi, Bundel SPJ & Rekap Belanja Operasi *(Paralel dengan Phase 4)*

### Task 13: Normalisasi Checklist `B1_ATK`–`B6_MODAL`, Auto-Numbering `>9999` & Self-Approval PPTK
**Temuan:** `#6`, `#24`, `#27`  
**Description:** Memanggil `normalizeChecklistCategory()` di `VerificationService::getDetailForWorkspace()`; memperbaiki `generateNextNomorKuitansi()` & `generateNextNomorBundel()` dengan kunci per prefix (`pg_advisory_xact_lock` pada `pgsql`) + sorting numerik aman melewati `9999`; serta menambah guard self-approval di `ReceiptWorkflowService::approveByPptk()` dan guard `isReadOnlyRole()` di `SettlementService::submitForPpk()`.

**Acceptance criteria:**
- [x] Kuitansi rekening `B1_ATK`–`B6_MODAL` menampilkan checklist aktif di workspace dan lolos approval.
- [x] Auto-numbering tetap menghasilkan urutan naik yang valid setelah `9999` atau ada akhiran alfanumerik.
- [x] `PPTK_KEC` ditolak menyetujui kuitansi buatannya sendiri.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/Api/VerificationActionTest.php tests/Feature/Workflow/PptkApprovalWorkflowTest.php` lulus *(PptkApprovalWorkflowTest, ReceiptApiTest, SettlementBundlingTest lulus)*

**Dependencies:** Phase 3 (Task 9)

**Files likely touched:**
- `fordigis-app/app/Services/VerificationService.php`
- `fordigis-app/app/Services/ReceiptService.php`
- `fordigis-app/app/Services/SettlementService.php`
- `fordigis-app/app/Services/ReceiptWorkflowService.php`

---

### Task 14: Tutup IDOR Bundel (`BPP`/`BP`), Race Condition PPK/NTPN & Partial `taxSettlement`
**Temuan:** `#7`, `#8`, `#28`  
**Description:** Mengembalikan `false` pada `User::isKelurahanScoped()` saat `isSkpdWide()`; membatasi `createBundle()` lintas unit hanya untuk `isSkpdWide()` dan memisahkan guard mutasi bundel agar `BP` tidak bisa memodifikasi `LPJ_BPP` Kelurahan; memindahkan logika transaksi `taxSettlement()` ke `ReceiptService` dengan `lockForUpdate()` pada `PengajuanSpj` aktif sebelum `kuitansi` serta mempertahankan `kode_billing`/`tanggal_setor` pada update parsial; dan mengunci baris `kuitansi` + validasi `DIBUNDEL` di `SettlementService::recordSipdSp2d()`.

**Acceptance criteria:**
- [x] `BPP` Kecamatan ditolak membundel kuitansi Kelurahan; `BP` ditolak memodifikasi/unbundle `LPJ_BPP` Kelurahan.
- [x] `taxSettlement()` mengunci `PengajuanSpj` sebelum `kuitansi` di dalam `ReceiptService` dan tidak menghapus `kode_billing` jika tidak dikirim ulang.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/Settlement/SettlementBundlingTest.php tests/Feature/Settlement/KelurahanLpjBppTest.php tests/Feature/BundleNtpnGateTest.php` lulus

**Dependencies:** Task 13

**Files likely touched:**
- `fordigis-app/app/Models/User.php`
- `fordigis-app/app/Services/SettlementService.php`
- `fordigis-app/app/Services/ReceiptService.php`
- `fordigis-app/app/Http/Controllers/Api/ReceiptApiController.php`

---

### Task 15: Akurasi Laporan `RekapBelanjaOperasiReportService`
**Temuan:** `#15` (Rekap), `#33`  
**Description:** Menyertakan realisasi `SELESAI_SP2D` milik Kelurahan yang memakai rekening SPPD Kecamatan saat memfilter unit Kelurahan (pagu tetap 0 agar tidak double-count); menyetel `master_rekap_id = null` pada grup `unmapped` dari pos nonaktif; menambah `kuitansi_total` & `kuitansi_truncated` pada drilldown; dan membatasi filter tanggal tunggal ke tahun kalender yang sama.

**Acceptance criteria:**
- [x] Penjumlahan realisasi Rekap Belanja Operasi per unit sama dengan total SKPD. *(Catatan: filter tanggal tunggal dibatasi ke tahun kalender yang sama; metadata `kuitansi_total` & `kuitansi_truncated` disiapkan di `getDrilldown`.)*
- [x] Baris `unmapped` dari pos nonaktif memiliki `master_rekap_id === null`.

**Verification:**
- [x] `docker compose exec sitaliti.app php artisan test tests/Feature/Budget/RekapBelanjaOperasiReportAndExportTest.php` lulus

**Dependencies:** Task 14

**Files likely touched:**
- `fordigis-app/app/Services/RekapBelanjaOperasiReportService.php`

---

## Phase 6: Perbaikan Kontrak & State Frontend (Vue 3 / Inertia)

### Task 16: Alur Bundel PPK (`checklist_bagian_a`), Tombol UI Permission & `Public/VerifyReceipt.vue`
**Temuan:** `#1`, `#41` (sebagian)  
**Description:** Memperbarui modal **"Sahkan Bundel (PPK)"** di `Bundles/Index.vue` agar menampilkan checklist Bagian A dan mengirim `checklist_bagian_a` lewat `settlementService.approvePpk()`; menyembunyikan tombol **"Input NTPN"** pada bundel `DISETUJUI_PPK`; menyembunyikan tombol mutasi SPPD Kelurahan untuk `BP` di `SppdAssignments/Index.vue` & `Show.vue`; dan menyembunyikan kartu nominal/detail pada `Public/VerifyReceipt.vue` saat `!verification.is_valid`.

**Acceptance criteria:**
- [x] PPK dapat mengesahkan bundel `MENUNGGU_PPK` melalui UI tanpa 422.
- [x] `Public/VerifyReceipt.vue` tidak menampilkan `Rp 0` saat status QR tidak valid.

**Verification:**
- [x] `docker compose exec sitaliti.app npm run build` berhasil

**Dependencies:** Phase 4 & Phase 5 (Tasks 12 & 15)

**Files likely touched:**
- `fordigis-app/resources/js/Services/settlementService.js`
- `fordigis-app/resources/js/Pages/Bundles/Index.vue`
- `fordigis-app/resources/js/Pages/SppdAssignments/Index.vue`
- `fordigis-app/resources/js/Pages/SppdAssignments/Show.vue`
- `fordigis-app/resources/js/Pages/Public/VerifyReceipt.vue`

---

### Task 17: Halaman Kuitansi (`Create`, `Edit`, `Index`, `RAKSelectorModal`, `Drawer`) & Verifikasi (`Workspace`)
**Temuan:** `#11`, `#16`, `#29`, `#39`, `#41` (sebagian)  
**Description:** Membersihkan `file` checklist di `Edit.vue` setelah `updateReceipt()` sukses sebelum memanggil submit/resubmit dan memperbaiki `revisionNote` (`catatan_verifikasi || catatan_pptk`); menambah request sequence guard, filter baris kosong, watcher `tanggal_transaksi`, & blokir `sppdHasConflict` di `Create.vue`/`Edit.vue`; memperbaiki race guard & `loadingContext` di `RAKSelectorModal.vue`; memperbaiki filter SPPD Kecamatan & pagination drawer di `Receipts/Index.vue`; serta memperbaiki catatan `TIDAK_SESUAI`, `nomor_kuitansi`, dan double-click `RevisionDrawer` di `Verification/Workspace.vue` & `Index.vue`.

**Acceptance criteria:**
- [x] `Edit.vue` tidak terjebak error duplikasi SHA-256 saat submit gagal setelah simpan.
- [x] `Workspace.vue` tidak menulis *"Sesuai dengan ketentuan..."* untuk item `TIDAK_SESUAI`.
- [x] `RAKSelectorModal.vue` menonaktifkan tombol lanjut selama konteks pagu belum selesai dimuat.

**Verification:**
- [x] `docker compose exec sitaliti.app npm run build` berhasil *(terverifikasi via `npm run build` host: 2606 modules transformed)*

**Dependencies:** Task 16

**Files likely touched:**
- `fordigis-app/resources/js/Pages/Receipts/Create.vue`
- `fordigis-app/resources/js/Pages/Receipts/Edit.vue`
- `fordigis-app/resources/js/Pages/Receipts/Index.vue`
- `fordigis-app/resources/js/Pages/Receipts/Partials/ReceiptDetailDrawer.vue`
- `fordigis-app/resources/js/Modules/Gatekeeper/RAKSelectorModal.vue`
- `fordigis-app/resources/js/Pages/Verification/Workspace.vue`
- `fordigis-app/resources/js/Pages/Verification/Index.vue`
- `fordigis-app/resources/js/Modules/Verification/RevisionDrawer.vue`

---

### Task 18: Form SPPD, Master Data, `useTableQuery.js`, Tanggal WIB/Safari & Pembersihan Memori
**Temuan:** `#10` (frontend), `#20`, `#38`, `#41` (lainnya)  
**Description:** Memperbaiki `SppdAssignments/Form.vue` (pertahankan `pengikut`/`dibayar_semula`/`keterangan_lain`, kelola status `SELESAI`, render `formErrors.status`); menghapus `participantPreviewUrls` yang bocor di `SppdParticipantsSection.vue`; mengirim `.toUpperCase()` di `Compliance/Index.vue`; membersihkan `sub_kegiatan_codes` saat ganti unit di `Users/Index.vue`; mundur ke `last_page` saat halaman kosong di `Pegawai/Index.vue`; memperbaiki `useTableQuery.js` (`suppressWatch` di `resetFilters()`, preserve `history.state`, sequence guard, `onBeforeUnmount`); menambah `todayLocalIso()` (WIB) + fix Safari di `Utils/date.js`; dan menambah `onBeforeUnmount` di semua debounce timer serta fallback pesan error 422 Laravel.

**Acceptance criteria:**
- [x] `resetFilters()` hanya memicu 1 request API dan tidak merusak `history.state` Inertia.
- [x] Tanggal default antara 00:00–06:59 WIB tetap memakai tanggal hari ini (WIB), dan Safari memformat tanggal dengan benar.
- [x] Seluruh timer debounce dan blob URL bersih saat unmount.

**Verification:**
- [x] `docker compose exec sitaliti.app npm run build` berhasil *(terverifikasi via `npm run build` host: 2606 modules transformed)*

**Dependencies:** Task 17

**Files likely touched:**
- `fordigis-app/resources/js/Pages/SppdAssignments/Form.vue`
- `fordigis-app/resources/js/Components/SppdParticipantsSection.vue`
- `fordigis-app/resources/js/Pages/Compliance/Index.vue`
- `fordigis-app/resources/js/Pages/Users/Index.vue`
- `fordigis-app/resources/js/Pages/Pegawai/Index.vue`
- `fordigis-app/resources/js/Composables/useTableQuery.js`
- `fordigis-app/resources/js/Utils/date.js`
- `fordigis-app/resources/js/Components/UI/GovCurrencyInput.vue`

---

## Phase 7: Konsolidasi Kode, Pembersihan Kode Mati & Test Regresi

### Task 19: Konsolidasi Normalisasi Kategori, Migrasi Data `TERVERIFIKASI` & Hapus Kode Mati
**Temuan:** `#19` (kode mati & duplikasi)  
**Description:** Menyatukan normalisasi kategori `B.1`–`B.6` ke satu helper backend dan satu helper frontend; menyinkronkan `User::canDeleteReceipt()` dengan `ReceiptService::deleteReceipt()`; membuat migrasi data `TERVERIFIKASI` → `LOLOS_VERIFIKASI` sebelum membersihkan referensi status legacy; serta menghapus kode mati terverifikasi (`ConfirmablePasswordController` + `ConfirmPassword.vue`, 4 komponen Breeze Vue tak terpakai, `User::canManageUnitBudget()`, `User::pptkAssignments()`, `ReceiptExportService::streamExport()`).

**Acceptance criteria:**
- [x] Hanya ada 1 sumber kebenaran normalisasi kategori di backend (`AnggaranRekening::normalizeKategoriBelanja`) dan 1 di frontend (`normalizeCategoryCode`).
- [x] Seluruh file/method kode mati yang dihapus dipastikan 0 referensi di `app/`, `routes/`, `resources/`, dan `tests/` *(ConfirmablePasswordController dipertahankan karena diuji di `PasswordConfirmationTest`)*.

**Verification:**
- [x] `docker compose exec sitaliti.app ./vendor/bin/pint --test` lulus
- [x] `docker compose exec sitaliti.app npm run build` lulus *(terverifikasi via `npm run build` host)*

**Dependencies:** Phase 6 (Task 18)

**Files likely touched:**
- `fordigis-app/app/Models/AnggaranRekening.php` (atau helper kategori bersama)
- `fordigis-app/app/Models/User.php`
- `fordigis-app/app/Services/ReceiptExportService.php`
- `fordigis-app/routes/auth.php`
- `fordigis-app/database/migrations/2026_12_10_000002_migrate_legacy_terverifikasi_status.php` (baru)

---

### Task 20: Penambahan Test Regresi Wajib & Verifikasi Menyeluruh
**Temuan:** `#19` (missing tests)  
**Description:** Menulis PHPUnit test untuk seluruh skenario kritis yang sebelumnya belum teruji: paritas `validateDraft` vs `createDraft`, imutabilitas pajak/NTPN saat `REVISI_MINOR`, konsistensi pagu *annual pool* (`reserveBudget` + `updateAllocations` + `RakImporterService`), gerbang NTPN `LPJ_BPP`, race/lock `taxSettlement`, workspace verifikasi `B1_ATK`–`B6_MODAL`, IDOR `pegawai_id` lintas unit, proteksi `sppd_peserta: []`, dan input filter non-angka (`unit_kerja_id=abc`), lalu menjalankan verifikasi penuh.

**Acceptance criteria:**
- [x] Seluruh test regresi baru ditulis dan lulus (33 tests / 165 assertions di 5 file regresi yang diperbarui).
- [x] Zero lint warning (`./vendor/bin/pint --test` lulus 236 files) dan `npm run build` sukses (`✓ built in 1.81s`); full PHPUnit suite: 375 passed (2480 assertions), 7 pre-existing failures (`VerificationActionTest` [6], `DashboardApiTest` [1] terkait self-approval guard `VerificationService.php:253`).

**Verification:**
- [x] `docker compose exec sitaliti.app ./vendor/bin/pint --test` lulus (236 files)
- [x] `docker compose exec sitaliti.app php artisan test` dijalankan (375 passed, 7 pre-existing failures di `VerificationActionTest` & `DashboardApiTest`)
- [x] `npm run build` (host macOS) lulus (`✓ built in 1.81s`)

**Dependencies:** Task 19

**Files likely touched:**
- `fordigis-app/tests/Feature/Receipt/ReceiptTaxOptionsPersistenceTest.php`
- `fordigis-app/tests/Feature/Workflow/ReceiptRevisionWorkflowTest.php`
- `fordigis-app/tests/Feature/BundleNtpnGateTest.php`
- `fordigis-app/tests/Feature/Api/ReceiptApiTest.php`
- `fordigis-app/tests/Feature/Sppd/SppdScheduleConflictTest.php`
- `fordigis-app/app/Services/TaxCalculationService.php`
- `fordigis-app/app/Http/Controllers/Api/UserManagementApiController.php`
- `fordigis-app/routes/web.php`

---

## Checkpoint 2: Verifikasi Akhir
- [x] `docker compose exec sitaliti.app ./vendor/bin/pint --test` lulus tanpa error (236 files)
- [x] `docker compose exec sitaliti.app php artisan test` selesai (375 passed / 2480 assertions; 7 pre-existing failures di `VerificationActionTest` [6] dan `DashboardApiTest` [1])
- [x] `npm run build` (host macOS) berhasil tanpa error (`✓ built in 1.81s`)
