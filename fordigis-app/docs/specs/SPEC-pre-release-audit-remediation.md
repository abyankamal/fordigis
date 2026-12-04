# Spec: Remediasi Menyeluruh Pra-Rilis Klien (Pre-Release Audit Remediation)

Dokumen ini adalah spesifikasi teknis dan *task graph* pengerjaan untuk menutup seluruh cacat logika, ketidaksesuaian SOP, celah keamanan/otorisasi, kompatibilitas PostgreSQL 16, serta bug antarmuka dari hasil audit pra-rilis sistem **FORDIGIS (SI-TALITI v2.0)**.

---

## 1. Objective & Scope

Menjamin sistem siap rilis ke klien (Kecamatan Tarogong Kidul & 5 Kelurahan) dengan:
1. Menutup seluruh temuan **Must Fix (#1–#13)**: celah upload XSS, bypass approval PPK & deadlock bundel `MENUNGGU_PPK`, drift dua arah & bypass bentrok SPPD, pemisahan tugas `BP` pada kepatuhan & bundel, kerusakan seeder produksi, bug `ConfirmablePasswordController` pada akun tanpa email, celah otorisasi *fail-open* lintas unit/PPTK, kebocoran checklist/metadata saat `REVISI_MAYOR`, cacat mesin pajak & kategori Belanja Modal `5.2.*`, hardening produksi & PostgreSQL 16, serta crash QR publik & cacat PDF SPPD resmi.
2. Menyelesaikan seluruh temuan **Should Fix (#14–#19)** serta item minor terkait: hilangnya pilihan RAK dari Dashboard, bug upload file pengganti di `Create.vue`, hilangnya `checklist_results` saat revisi di `Workspace.vue`, ketidaksinkronan UI RAK carry-over vs per-bulan murni, isolasi data Rekap Belanja Operasi pada rekening SPPD bersama & periode lintas tahun, penguncian & audit NTPN pasca-PPK, perbaikan modal/tombol/pagination UI, validasi tipe/batas angka PG16, locking race condition SPPD, dan guard `releaseBudget`.
3. Membersihkan **Nice to Have (#20 & hygiene)**: sisa status/UI `MENUNGGU_LURAH`, 5 controller Breeze tak terpakai, label & nama aktor `AuditTimeline.vue`, FK guard hapus user yang tersisa, serta optimasi lock `BudgetReservationService`.

---

## 2. Keputusan Desain & Aturan SOP yang Dikunci

1. **Upload Lampiran Kuitansi:**
   - Wajib berbentuk array (`files` / `lampiran` divalidasi `array`), hanya MIME `application/pdf`, `image/jpeg`, `image/png`, maks 10MB.
   - `ReceiptAttachmentController::preview()` hanya menyajikan `Content-Disposition: inline` untuk 3 MIME aman tersebut; selainnya dipaksa `attachment`.
2. **Alur Persetujuan & Penolakan Bundel PPK:**
   - `approveByPpk()` wajib menerima centang eksplisit `checked: true` untuk semua item wajib dan memverifikasi keberadaan dokumen terunggah (`FILE` atau `LINK`) pada `pengajuan_spj_dokumen` untuk setiap item wajib `MasterDokumenBundel`.
   - Bundel berstatus `MENUNGGU_PPK` dapat dikembalikan ke `DRAFT` oleh `VERIFIKATOR` / `SEKMAT` melalui endpoint `POST /api/v1/bundles/{id}/reject-ppk` dengan catatan alasan wajib.
   - `BP` Kecamatan hanya berwenang membuat `SPP_GU`, `SPP_TU`, `SPP_LS` (dilarang membuat `LPJ_BPP`).
3. **Pemisahan Tugas Pengaturan Kepatuhan:**
   - Mutasi pengaturan kepatuhan (`settings`, `tax-rates`, `sbm-items`) dan `master/rekap-belanja-operasi` hanya boleh dilakukan oleh `VERIFIKATOR` / `SEKMAT` (bukan `BP`).
4. **Sinkronisasi Penugasan SPPD & Kuitansi:**
   - Selama penugasan SPPD sudah tertaut (`kuitansi_id !== null`), mutasi penugasan SPPD diizinkan hanya saat Kuitansi berstatus `DRAFT` atau `REVISI_MAYOR` **dan** wajib menyinkronkan ulang `kuitansi` (`nominal_bruto`, `total_pajak`, `nominal_neto`, `items`, `pajak`, `kuitansi_sppd_peserta`) dalam satu transaksi `lockForUpdate()`.
   - Kuitansi yang tertaut ke `SppdAssignment` dilarang berpindah ke rekening non-SPPD via `PUT /api/v1/receipts/{id}` (harus hapus draft/putus tautan lebih dulu), dan perubahan peserta/nominal pada Kuitansi ikut menyinkronkan atau memblokir ketidaksesuaian dengan penugasan SPPD.
   - Status manual `SELESAI` pada `SppdAssignment` hanya boleh diset oleh sistem saat tertaut ke Kuitansi, bukan input bebas saat `kuitansi_id = null`.
5. **Aturan Pajak & RAK:**
   - Baris `master_tarif_pajak` dengan `is_active = false` berarti tarif **dinonaktifkan (0%)**, bukan kembali ke default hardcoded.
   - `has_npwp` diturunkan langsung dari keberadaan `npwp_penerima` (atau ditolak 422 jika `has_npwp = true` tetapi `npwp_penerima` kosong).
   - Pada `RakImporterService::determineCategory()`, awalan kode rekening `5.2` (Belanja Modal -> `B.6`) dievaluasi **sebelum** pencocokan kata kunci uraian (`makan`/`minum`/`pemeliharaan`).
   - UI `Budget/Manage.vue`, `Dashboard.vue`, dan `Create.vue` diselaraskan 100% dengan aturan **per-bulan murni (tanpa carry-over)**.

---

## 3. Task Graph (Daftar Ticket Pengerjaan)

Ticket disusun agar dapat dikerjakan paralel berdasarkan independensi file dan dependensi logis.

### Ticket 1: Keamanan Upload, Konfirmasi Sandi, & Hardening Produksi/PG16
- **Blocked by:** None.
- **Temuan terkait:** #1, #8, #12 (sebagian), #19 (rute & batas angka).
- **Files:**
  - `app/Http/Controllers/Api/ReceiptApiController.php`
  - `app/Http/Controllers/ReceiptAttachmentController.php`
  - `app/Services/ReceiptService.php`
  - `app/Http/Controllers/Auth/ConfirmablePasswordController.php`
  - `routes/auth.php`
  - `routes/api.php`
  - `routes/web.php`
  - `config/app.php`
  - `bootstrap/app.php`
  - `docker/prod/Dockerfile`
  - `docker-compose.prod.yml`
  - `.env.production.example`
  - `app/Http/Controllers/Auth/PasswordResetLinkController.php` *(hapus jika dead)*
  - `app/Http/Controllers/Auth/NewPasswordController.php` *(hapus jika dead)*
  - `app/Http/Controllers/Auth/EmailVerificationNotificationController.php` *(hapus jika dead)*
  - `app/Http/Controllers/Auth/EmailVerificationPromptController.php` *(hapus jika dead)*
  - `app/Http/Controllers/Auth/VerifyEmailController.php` *(hapus jika dead)*
  - `tests/Feature/Receipt/ReceiptAttachmentTest.php`
  - `tests/Feature/Auth/PasswordConfirmationTest.php`
- **Acceptance Criteria:**
  - `ReceiptApiController::store()` & `update()` memvalidasi `'files' => ['nullable', 'array']` dan `'lampiran' => ['nullable', 'array']`, serta memberi batas `max` pada `volume` dan `harga_satuan`.
  - `ReceiptAttachmentController::preview()` hanya mengirim `Content-Disposition: inline` untuk `application/pdf`, `image/jpeg`, `image/png`; selain itu `attachment`.
  - `ConfirmablePasswordController::store()` memverifikasi `Hash::check($password, $request->user()->password)` dengan validasi `password: required|string` dan middleware `throttle:6,1` pada `POST /confirm-password`.
  - `TRUSTED_PROXIES` dibaca lewat `config('app.trusted_proxies')` (default `127.0.0.1`, tanpa `REMOTE_ADDR`), `Dockerfile` memakai `Options -Indexes +FollowSymLinks`, dan `docker-compose.prod.yml` sinkron dengan `QUEUE_CONNECTION` (menjalankan `queue:work` atau menormalisasi konfigurasi tanpa race permission).
  - Rute berparameter `{attachmentId}`, `{pajakId}`, `{pesertaId}`, `{id}` di `routes/api.php` & `routes/web.php` dilindungi `->whereNumber(...)` jika controller menerima `int`.
  - 5 controller auth Breeze yang tidak terpasang di `routes/auth.php` dihapus (pastikan test auth tetap 100% lulus).

### Ticket 2: Pemisahan Tugas Kepatuhan (`BP` vs PPK), Fail-Closed RBAC, & Seeder Produksi
- **Blocked by:** None.
- **Temuan terkait:** #6 (bagian compliance), #7, #9, + FK guard hapus user & inactive pegawai.
- **Files:**
  - `app/Models/User.php`
  - `app/Models/AnggaranRekening.php`
  - `app/Http/Controllers/Api/MasterComplianceApiController.php`
  - `app/Http/Controllers/Api/MasterRekapBelanjaOperasiApiController.php`
  - `app/Http/Controllers/Api/UserManagementApiController.php`
  - `app/Services/SppdReportService.php`
  - `app/Services/SettlementService.php` *(hanya cek `unit_kerja_id === null` / fail-closed, koordinasi dgn Ticket 3)*
  - `app/Services/VerificationService.php`
  - `app/Http/Controllers/Api/SppdAssignmentApiController.php`
  - `database/seeders/KelurahanAnggaranSeeder.php`
  - `database/seeders/BppAndKasubbagUserSeeder.php`
  - `database/seeders/DatabaseSeeder.php`
  - `tests/Feature/Security/RbacAuthorizationTest.php`
  - `tests/Feature/Security/UserManagementTest.php`
- **Acceptance Criteria:**
  - `User::canAccessReceipt()` dan `User::canAccessRekening()` menolak PPTK tanpa `assignedSubkegiatanCodes()` bahkan untuk rekening SPPD `B.4` Kecamatan.
  - `AnggaranRekening::scopeVisibleToPptk()` dan `SppdReportService::applyRoleScoping()` menerapkan `whereRaw('1 = 0')` saat `$assignedCodes` kosong.
  - `VerificationService::getQueue()` menerapkan `whereRaw('1 = 0')` bila non-SKPD-wide memiliki `unit_kerja_id === null`.
  - `SppdAssignmentApiController::canMutate()` membatasi `PPTK_KEC` pada penugasan tanpa rekening hanya untuk pembuatnya (`created_by === user->id`) atau bila ia punya minimal 1 penugasan subkegiatan.
  - `MasterComplianceApiController` (`updateSetting`, `upsertTaxRate`, `upsertSbmItem`) dan `MasterRekapBelanjaOperasiApiController` (`store`, `update`, `destroy`) menolak `BP` dengan HTTP 403 (hanya `VERIFIKATOR` / `SEKMAT`).
  - `UserManagementApiController::destroy()` juga memblokir hapus user jika tercatat di `pengaturan_kepatuhan.updated_by` atau `master_dokumen_bundel.updated_by`, serta membungkus cek + delete dalam transaksi `lockForUpdate()`.
  - `KelurahanAnggaranSeeder` memakai `'PPTK_KEL'` dan menyimpan `'role'` di `updateOrCreate()`; `BppAndKasubbagUserSeeder` menerapkan guard `SEED_INITIAL_PASSWORD` dan tidak menimpa password akun existing; `DatabaseSeeder` memberi penugasan subkegiatan awal untuk akun `pptk`.

### Ticket 3: Integritas Alur Bundel SPJ, Gerbang PPK/NTPN, & Migrasi PG16 SP2D
- **Blocked by:** Ticket 2 (menghindari konflik paralel pada `SettlementService.php`).
- **Temuan terkait:** #2, #3, #6 (bagian `LPJ_BPP`), #12 (bagian `nomor_sp2d_sipd` PG16), #17.
- **Files:**
  - `database/migrations/2026_12_04_000002_add_case_insensitive_unique_sp2d_on_pengajuan_spj.php`
  - `app/Contracts/SettlementServiceInterface.php`
  - `app/Services/SettlementService.php`
  - `app/Http/Controllers/Api/SettlementApiController.php`
  - `app/Http/Controllers/Api/ReceiptApiController.php` *(method `taxSettlement`)*
  - `app/Services/ReceiptService.php` *(guard `deleteReceipt` jika sudah ada `ntpn`/`bukti_setor_path`)*
  - `routes/api.php`
  - `resources/js/Services/settlementService.js`
  - `resources/js/Pages/Bundles/Index.vue`
  - `tests/Feature/Settlement/SettlementBundlingTest.php`
  - `tests/Feature/BundleNtpnGateTest.php`
- **Acceptance Criteria:**
  - `createBundle()` menolak `jenis_bundel === 'LPJ_BPP'` untuk `BP` Kecamatan, dan menerapkan *fail-closed* bila `! $user->isSkpdWide() && $user->unit_kerja_id === null`.
  - `approveByPpk()` mewajibkan setiap item wajib Bagian A berstatus `checked === true` secara eksplisit (default `false`) **dan** memiliki dokumen terunggah (`FILE` atau `LINK`) pada `pengajuan_spj_dokumen`.
  - Tersedia endpoint `POST /api/v1/bundles/{id}/reject-ppk` (`VERIFIKATOR`/`SEKMAT`) untuk mengembalikan bundel `MENUNGGU_PPK` ke `DRAFT` beserta catatan penolakan, lengkap dengan tombol di `Bundles/Index.vue`.
  - `ReceiptApiController::taxSettlement()` memblokir `DRAFT`, memblokir perubahan jika bundel aktifnya sudah `DISETUJUI_PPK` atau `SYNCED_SIPD`, dan mencatat `TAX_SETTLEMENT_UPDATED` via `AuditTrailService`.
  - Migrasi baru menambahkan unique index `LOWER(nomor_sp2d_sipd)` untuk PostgreSQL.

### Ticket 4: Konsistensi Workflow `REVISI_MAYOR`, Mesin Pajak, Impor RAK, & Pagu
- **Blocked by:** Ticket 1 (menghindari konflik paralel pada `ReceiptService.php`).
- **Temuan terkait:** #10, #11, #16, #19 (`BudgetReservationService`, `MasterComplianceApiController` limits), + rounding/dead status cleanup.
- **Files:**
  - `app/Services/ReceiptWorkflowService.php`
  - `app/Services/VerificationService.php`
  - `app/Services/ReceiptQueryService.php`
  - `app/Services/ControlSheetGeneratorService.php`
  - `app/Models/MasterTarifPajak.php`
  - `app/Models/PengaturanKepatuhan.php`
  - `app/Services/TaxCalculationService.php`
  - `app/Services/RakImporterService.php`
  - `app/Services/BudgetReservationService.php`
  - `app/Services/RekapBelanjaOperasiReportService.php`
  - `app/Http/Controllers/Api/BudgetApiController.php`
  - `app/Http/Controllers/Api/MasterComplianceApiController.php`
  - `tests/Unit/Services/TaxCalculationTest.php`
  - `tests/Unit/Services/BudgetReservationTest.php`
  - `tests/Feature/RakImportTest.php`
  - `tests/Feature/Workflow/ReceiptRevisionWorkflowTest.php`
- **Acceptance Criteria:**
  - `ReceiptWorkflowService::submitToPptk()` saat `$statusLama === 'REVISI_MAYOR'` menghapus checklist lama dan mereset `pptk_user_id`, `tanggal_pptk_approve`, `catatan_pptk`, `catatan_verifikasi`, `verifikator_id`, `tanggal_verifikasi`.
  - `VerificationService::processAction()` memvalidasi `checklist_results.*.item_id` ada & cocok kategori, mengosongkan `tenggat_sla` saat `VERIFIED`, dan menolak `REVISION_MINOR` berulang yang me-reset SLA tanpa batas (atau menanganinya sesuai SOP).
  - `MasterTarifPajak::getRatesMapForYear()` memuat seluruh baris tahun berjalan dan memperlakukan `is_active = false` sebagai tarif `0`; `PengaturanKepatuhan::isEnabled()` tidak menelan exception DB saat berada di dalam transaksi aktif (`DB::transactionLevel() > 0`).
  - `TaxCalculationService` membulatkan semua komponen/neto dengan `round(..., 2)`, menormalisasi kode kategori (`B1`..`B6`), dan tidak menyimpan baris pajak nominal `0`.
  - `ReceiptService` menurunkan `has_npwp` dari keberadaan `npwp_penerima` yang valid (atau menolak `has_npwp: true` tanpa NPWP).
  - `RakImporterService::determineCategory()` mengecek `str_starts_with($kodeRekening, '5.2')` -> `'B.6'` sebelum kata kunci uraian.
  - `BudgetReservationService::releaseBudget()` menolak `$nominalBruto <= 0` dan `$bulan < 1 || $bulan > 12` (begitu pula `reserveBudget()`), serta hanya mengunci baris bulan target (`where('bulan', $bulan)`).
  - `RekapBelanjaOperasiReportService` memfilter `kuitansi.unit_kerja_id` saat scope unit aktif, mengabaikan pos rekap nonaktif, dan memblokir/menangani periode tanggal lintas tahun dengan benar.

### Ticket 5: Sinkronisasi Dua Arah SPPD-Kuitansi, Anti-Bentrok, & PDF SPPD F4
- **Blocked by:** Ticket 4 (menghindari konflik paralel pada `ReceiptService.php`).
- **Temuan terkait:** #4, #5, #13 (bagian PDF SPPD), #19 (race condition SPPD), + inactive pegawai & minor PDF/Terbilang.
- **Files:**
  - `app/Http/Requests/StoreSppdAssignmentRequest.php`
  - `app/Http/Requests/UpdateSppdAssignmentRequest.php`
  - `app/Services/SppdScheduleService.php`
  - `app/Services/SppdAssignmentService.php`
  - `app/Services/ReceiptService.php`
  - `app/Services/TerbilangService.php`
  - `resources/views/pdf/sppd/spd-depan.blade.php`
  - `resources/views/pdf/sppd/spd-belakang.blade.php`
  - `resources/views/pdf/sppd/kwitansi.blade.php`
  - `resources/views/pdf/sppd/daftar-nominatif.blade.php`
  - `resources/views/pdf/sppd/rincian-biaya.blade.php`
  - `tests/Feature/SppdAssignmentTest.php`
  - `tests/Feature/SppdKuitansiIntegrationTest.php`
  - `tests/Feature/SppdPdfGenerationTest.php`
- **Acceptance Criteria:**
  - `SppdScheduleService::findConflicts()` menormalisasi semua tanggal via `Carbon::parse(...)->toDateString()` dan menolak pegawai `is_active = false` pada `SppdAssignmentService`.
  - `StoreSppdAssignmentRequest` / `UpdateSppdAssignmentRequest` melarang status manual `'SELESAI'` bila `kuitansi_id` masih `null`.
  - `SppdAssignmentService::update()`, `delete()`, dan `linkExistingKuitansi()` mengunci `sppd_assignments` dan `kuitansi` (`lockForUpdate()`) di dalam `DB::transaction()`.
  - Perubahan pada `SppdAssignment` tertaut (selama `DRAFT`/`REVISI_MAYOR`) menyinkronkan `kuitansi` (`nominal_bruto`, `items`, `pajak`, `kuitansi_sppd_peserta`), dan `ReceiptService::updateReceipt()` menolak perubahan rekening ke non-SPPD selama Kuitansi masih tertaut ke `SppdAssignment`.
  - `spd-depan.blade.php` mencetak durasi `$terbilang->toWords($lamaHari)` (`2 (dua) hari`) dan fallback kode rekening `'-'` (bukan `'5.1.02.04.01.0003'`); halaman 3–7 memprioritaskan `$assignment->pemberi_perintah_*` sebelum fallback `master_unit_kerja`.
  - `TerbilangService` mendukung skala `triliun`.

### Ticket 6: Perbaikan Frontend (QR Publik, Gatekeeper, Revisi, Bundel, RAK, & SPPD UI)
- **Blocked by:** Ticket 1, Ticket 3, Ticket 4 (kontrak API & status final sudah stabil).
- **Temuan terkait:** #13 (bagian `VerifyReceipt.vue`), #14, #15, #18, #20.
- **Files:**
  - `resources/js/Pages/Public/VerifyReceipt.vue`
  - `resources/js/Pages/Dashboard.vue`
  - `resources/js/Pages/Receipts/Create.vue`
  - `resources/js/Pages/Receipts/Edit.vue`
  - `resources/js/Pages/Receipts/Index.vue`
  - `resources/js/Modules/Checklist/DynamicChecklistTable.vue`
  - `resources/js/Modules/Gatekeeper/RAKSelectorModal.vue`
  - `resources/js/Pages/Verification/Workspace.vue`
  - `resources/js/Pages/Verification/Index.vue`
  - `resources/js/Pages/Budget/Manage.vue`
  - `resources/js/Pages/Bundles/Index.vue`
  - `resources/js/Pages/Receipts/Partials/ReceiptDetailDrawer.vue`
  - `resources/js/Pages/SppdAssignments/Index.vue`
  - `resources/js/Pages/SppdAssignments/Form.vue`
  - `resources/js/Components/UI/AuditTimeline.vue`
  - `app/Http/Controllers/Api/ReceiptApiController.php` *(perbaikan `can_delete` hanya untuk virgin draft)*
- **Acceptance Criteria:**
  - `VerifyReceipt.vue` aman (`v-if="verification.verifikator"`) saat status QR tidak valid.
  - `Dashboard.vue` menyertakan `user_id` di `sitaliti_budget_context` dan menghitung `isVerifier` dari `can_verify_receipt`.
  - `DynamicChecklistTable.vue` mereset `persisted: false` saat file diganti dan mereset `event.target.value = ''`.
  - `Verification/Workspace.vue` mengirim `checklist_results` saat `REVISION_MINOR` dan `REVISION_MAJOR`.
  - `Budget/Manage.vue` (serta label di `Dashboard.vue` & `Create.vue`) memvalidasi dan menampilkan aturan **per-bulan murni** (tanpa carry-over).
  - `Bundles/Index.vue` memperbaiki kontras judul modal (`text-ink` pada `bg-surface`), serta mendukung alur kembalikan bundel PPK.
  - `ReceiptDetailDrawer.vue` hanya menampilkan `Hapus Draft` untuk kuitansi `DRAFT` murni dan `Tarik ke Draft` untuk pembuat asli (`receipt.user_id === currentUser.id`); `AuditTimeline.vue` menampilkan `actor_name || user?.name` dan seluruh label aksi workflow.
  - `SppdAssignments/Index.vue` memiliki kontrol pagination; `SppdAssignments/Form.vue` memuat opsi pegawai sesuai `unit_kerja_id` penugasan saat edit; tab mati `MENUNGGU_LURAH` dibersihkan.

---

## 4. Verification Plan

Setelah seluruh ticket selesai dan digabung ke branch PR:
1. `./vendor/bin/pint --test` (0 error/warning).
2. `php artisan migrate:fresh --seed` dan `php artisan test` (100% lulus, mencakup seluruh test regresi baru untuk setiap temuan).
3. `npm run build` (lulus tanpa error).
4. Verifikasi manual di lingkungan PostgreSQL 16 (Docker): uji upload file tunggal non-array, uji approve/reject bundel PPK, uji konfirmasi password akun tanpa email, uji edit SPPD tertaut, dan uji render PDF F4 + QR publik status tidak sah.
