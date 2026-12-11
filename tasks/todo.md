# Checklist Eksekusi: Remediasi 15 Temuan Code Review Tasks 1–20

**Plan Referensi:** [plan.md](file:///Users/muhammadabyankamal/proyek/fordigis/tasks/plan.md)  
**Spec Referensi:** [review-remediation-spec.md](file:///Users/muhammadabyankamal/proyek/fordigis/docs/specs/review-remediation-spec.md)

---

## Phase 1: Perbaikan Bug Runtime & Pembersihan Kode Backend/Frontend

### Task 1: Hapus Referensi Mati `participantPreviewUrls` di `SppdParticipantsSection.vue`
**Temuan:** `#1` (*Must fix*)  
**Description:** Menghapus pembersihan `participantPreviewUrls.value` yang tidak pernah didefinisikan pada `removeParticipant()` dan `onBeforeUnmount()` di `SppdParticipantsSection.vue`.

**Acceptance criteria:**
- [x] Tidak ada referensi `participantPreviewUrls` di `SppdParticipantsSection.vue`.
- [x] `npm run build` sukses tanpa error.

**Verification:**
- [x] `cd fordigis-app && npm run build` lulus

**Dependencies:** Tidak ada

**Files likely touched:**
- `fordigis-app/resources/js/Components/SppdParticipantsSection.vue`

---

### Task 2: Perbaiki Bug Runtime Tax/Queue/Multipart Boolean & Kode Mati Backend
**Temuan:** `#2`, `#3`, `#4` (*Must fix*), `#13`, `#14` (*Nice to have*)  
**Description:**
1. Tambahkan `use InvalidArgumentException;` pada `TaxCalculationService.php`.
2. Ubah `return collect();` menjadi `return [];` pada `VerificationService::getQueue()`.
3. Ganti `(bool) $data[...]` menjadi `filter_var($data[...], FILTER_VALIDATE_BOOLEAN)` pada `is_sewa_kendaraan`, `is_pkp`, dan `is_cukup_kuitansi` di `ReceiptService::updateReceipt()` dan `createDraft()`.
4. Hapus dead check `$validated['sppd_peserta']` di `ReceiptApiController::validateDraft()` dan parameter tak terpakai `?int $ignoreKuitansiId = null` di `ReceiptService::prepareAttachments()`.

**Acceptance criteria:**
- [x] `TaxCalculationService::calculateTax()` melempar `\InvalidArgumentException` saat `pph21_custom_rate < 0` atau `> 1`.
- [x] `VerificationService::getQueue()` mengembalikan `[]` saat user tidak ditemukan.
- [x] String `"false"` pada multipart request untuk `is_pkp`, `is_sewa_kendaraan`, dan `is_cukup_kuitansi` dievaluasi sebagai `false`.
- [x] Dead code di `validateDraft()` dan `prepareAttachments()` dihapus.

**Verification:**
- [x] `cd fordigis-app && docker compose exec -T sitaliti.app ./vendor/bin/pint --test` lulus
- [x] `cd fordigis-app && docker compose exec -T sitaliti.app php artisan test tests/Unit/Services/TaxCalculationTest.php tests/Feature/Receipt/ReceiptTaxOptionsPersistenceTest.php tests/Feature/Workflow/ReceiptRevisionWorkflowTest.php tests/Feature/Api/ReceiptApiTest.php` lulus

**Dependencies:** Tidak ada

**Files likely touched:**
- `fordigis-app/app/Services/TaxCalculationService.php`
- `fordigis-app/app/Services/VerificationService.php`
- `fordigis-app/app/Services/ReceiptService.php`
- `fordigis-app/app/Http/Controllers/Api/ReceiptApiController.php`

---

## Phase 2: Konkurensi Lock Order, Privasi Lintas Unit & Validasi SPPD

### Task 3: Samakan Lock Order, Teruskan `$viewer` Redaction & Izinkan Peserta Nonaktif Eksisting pada Update SPPD
**Temuan:** `#5`, `#6` (*Must fix*), `#7` (*Should fix*)  
**Description:**
1. Di `SppdAssignmentService::linkExistingKuitansi()`, kunci `Kuitansi` terlebih dahulu sebelum mengunci `SppdAssignment`, dan tambahkan parameter `?User $viewer = null`.
2. Teruskan `$viewer` ke `assertNoConflictsWithLock()` dan `syncParticipantsAndPhotos()` di `SppdAssignmentService::create()`, `update()`, serta `linkExistingKuitansi()`, dan ke `SppdScheduleService::validateReadyForSubmission()`.
3. Di `UpdateSppdAssignmentRequest::rules()`, izinkan `peserta.*.pegawai_id` yang sudah terikat pada `SppdAssignment` target meskipun `is_active = false`, sambil tetap mewajibkan `is_active = true` untuk peserta baru.

**Acceptance criteria:**
- [x] Urutan lock di `linkExistingKuitansi()` adalah `kuitansi` → `sppd_assignments`.
- [x] Error konflik SPPD saat create/update/link/submit oleh user Kelurahan menyembunyikan `nomor_kuitansi`, `sub_kegiatan`, dan `nomor_surat_tugas` milik unit lain.
- [x] `UpdateSppdAssignmentRequest` menerima peserta eksisting yang `is_active = false` namun menolak peserta baru yang `is_active = false`.

**Verification:**
- [x] `cd fordigis-app && docker compose exec -T sitaliti.app php artisan test tests/Feature/Sppd/SppdScheduleConflictTest.php` lulus

**Dependencies:** Task 2

**Files likely touched:**
- `fordigis-app/app/Services/SppdAssignmentService.php`
- `fordigis-app/app/Services/SppdScheduleService.php`
- `fordigis-app/app/Services/ReceiptService.php`
- `fordigis-app/app/Http/Controllers/Api/SppdAssignmentApiController.php`
- `fordigis-app/app/Http/Requests/UpdateSppdAssignmentRequest.php`

---

### Task 4: Satukan Query Lock Admin pada `UserManagementApiController`
**Temuan:** `#8` (*Should fix*)  
**Description:** Mengganti dua query `lockForUpdate()` terpisah di `UserManagementApiController::update()` dan `destroy()` menjadi satu query `orderBy('id')->lockForUpdate()->get()` yang mengunci target user sekaligus seluruh `VERIFIKATOR`/`SEKMAT`.

**Acceptance criteria:**
- [x] Tidak ada lagi lock target user terpisah sebelum mengunci daftar admin `VERIFIKATOR`/`SEKMAT`.
- [x] Guard *last admin* dan *self-demotion* tetap bekerja identik.

**Verification:**
- [x] `cd fordigis-app && docker compose exec -T sitaliti.app php artisan test tests/Feature/Security/UserManagementTest.php` lulus

**Dependencies:** Task 3

**Files likely touched:**
- `fordigis-app/app/Http/Controllers/Api/UserManagementApiController.php`

---

## Checkpoint 1: Verifikasi Backend Core & SPPD
- [x] `cd fordigis-app && docker compose exec -T sitaliti.app ./vendor/bin/pint --test` lulus
- [x] Test unit & feature terkait (`TaxCalculationTest`, `ReceiptTaxOptionsPersistenceTest`, `ReceiptRevisionWorkflowTest`, `ReceiptApiTest`, `SppdScheduleConflictTest`, `UserManagementTest`) lulus seluruhnya

---

## Phase 3: Keamanan HTTP, Migrasi & SQL KPI

### Task 5: Global `SecurityHeaders` & Perbaikan Migrasi `nomor_sp2d_sipd`
**Temuan:** `#9`, `#10` (*Should fix*)  
**Description:**
1. Daftarkan `SecurityHeaders::class` secara global melalui `$middleware->append(SecurityHeaders::class)` di `bootstrap/app.php`.
2. Pada migrasi `2026_12_10_000001_harden_indexes_constraints_and_fk_restrict.php`:
   - Di `up()`, cek duplikat *case-insensitive* `LOWER(TRIM(nomor_sp2d_sipd))` dan lempar `RuntimeException` informatif jika ada duplikat (keputusan terkunci).
   - Di `down()`, pulihkan unique index/constraint `pengajuan_spj_nomor_sp2d_sipd_unique` setelah menghapus `uq_pengajuan_spj_nomor_sp2d_sipd_lower`.

**Acceptance criteria:**
- [x] Respons `/api/v1/*` menyertakan header `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, dan `Referrer-Policy`.
- [x] `up()` mendeteksi duplikat case-insensitive `nomor_sp2d_sipd` secara fail-fast; `down()` memulihkan unique index `pengajuan_spj_nomor_sp2d_sipd_unique`.

**Verification:**
- [x] `cd fordigis-app && docker compose exec -T sitaliti.app php artisan test tests/Feature/BundleNtpnGateTest.php` lulus

**Dependencies:** Checkpoint 1

**Files likely touched:**
- `fordigis-app/bootstrap/app.php`
- `fordigis-app/database/migrations/2026_12_10_000001_harden_indexes_constraints_and_fk_restrict.php`

---

### Task 6: Optimasi SQL Agregat pada `SppdReportService::getSummaryKpi()`
**Temuan:** `#12` (*Should fix*)  
**Description:** Mengganti fetch seluruh baris + loop `Carbon::parse()` di `SppdReportService::getSummaryKpi()` dengan satu query agregasi SQL (`COUNT(*)`, `COUNT(DISTINCT pegawai_id)`, total hari orang driver-aware `pgsql`/`sqlite`, dan `SUM(CASE ...)` untuk `belum_ada_foto`).

**Acceptance criteria:**
- [x] `getSummaryKpi()` hanya mengeksekusi satu query agregasi SQL tanpa memuat baris mentah ke memori PHP.
- [x] Hasil KPI identik dengan implementasi sebelumnya untuk data multi-hari dan status foto.

**Verification:**
- [x] `cd fordigis-app && docker compose exec -T sitaliti.app php artisan test --filter=SppdReport` lulus

**Dependencies:** Checkpoint 1 (dapat paralel dengan Task 5)

**Files likely touched:**
- `fordigis-app/app/Services/SppdReportService.php`

---

## Phase 4: Race Guard Frontend, Test Regresi & Verifikasi Akhir

### Task 7: Race Guard Request & Konsolidasi `normalizeCategoryCode` Frontend
**Temuan:** `#11` (*Should fix*), `#15` (*Nice to have*)  
**Description:**
1. Tambahkan `if (reqSeq !== conflictCheckSeq) return;` pada `catch` dan `finally` di `SppdParticipantsSection.vue`.
2. Tambahkan `if (reqSeq === querySeq)` pada `onFinish` mode Inertia di `useTableQuery.js`.
3. Tambahkan `conflictSeq` guard pada `runConflictCheck()` di `SppdAssignments/Form.vue`.
4. Import dan gunakan `normalizeCategoryCode` dari `@/Constants/budgetCategories` di `Receipts/Create.vue` dan `Receipts/Edit.vue`.

**Acceptance criteria:**
- [x] Request usang yang gagal/terlambat tidak menghapus warning konflik SPPD atau mematikan spinner loading lebih awal.
- [x] `Create.vue` dan `Edit.vue` menggunakan `normalizeCategoryCode` bersama.
- [x] `npm run build` sukses tanpa error.

**Verification:**
- [x] `cd fordigis-app && npm run build` lulus

**Dependencies:** Task 1

**Files likely touched:**
- `fordigis-app/resources/js/Components/SppdParticipantsSection.vue`
- `fordigis-app/resources/js/Composables/useTableQuery.js`
- `fordigis-app/resources/js/Pages/SppdAssignments/Form.vue`
- `fordigis-app/resources/js/Pages/Receipts/Create.vue`
- `fordigis-app/resources/js/Pages/Receipts/Edit.vue`

---

### Task 8: Penambahan Test Regresi & Verifikasi Akhir
**Temuan:** `#2`, `#3`, `#4`, `#6`, `#7`, `#9`, `#10`, `#12`  
**Description:** Menambahkan test regresi PHPUnit untuk:
- `TaxCalculationService::calculateTax()` batas `pph21_custom_rate` melempar `\InvalidArgumentException`
- `VerificationService::getQueue()` dengan user ID tidak ditemukan mengembalikan `[]`
- Multipart string `"false"` pada `ReceiptService::createDraft()` & `updateReceipt()` (`REVISI_MINOR`)
- Redaksi konflik lintas unit pada `SppdAssignmentService::create()`/`update()`/`linkExistingKuitansi()`
- `UpdateSppdAssignmentRequest` dengan peserta eksisting nonaktif vs peserta baru nonaktif
- Header `SecurityHeaders` pada endpoint `/api/v1/*`
- Agregasi `SppdReportService::getSummaryKpi()`

**Acceptance criteria:**
- [x] Seluruh test regresi baru ditulis dan lulus.
- [x] `./vendor/bin/pint --test` lulus tanpa error, `npm run build` sukses, dan `php artisan test` bebas kegagalan baru di luar 7 baseline pre-existing (`VerificationActionTest` [6] & `DashboardApiTest` [1]).

**Verification:**
- [x] `cd fordigis-app && docker compose exec -T sitaliti.app ./vendor/bin/pint --test` lulus (236 files)
- [x] `cd fordigis-app && docker compose exec -T sitaliti.app php artisan test` selesai tanpa regresi baru (379 passed / 2500 assertions; 7 pre-existing failures di `VerificationActionTest` [6] & `DashboardApiTest` [1])
- [x] `cd fordigis-app && npm run build` lulus (`✓ built in 1.68s`)

**Dependencies:** Tasks 4, 5, 6, 7

**Files likely touched:**
- `fordigis-app/tests/Unit/Services/TaxCalculationTest.php`
- `fordigis-app/tests/Feature/Receipt/ReceiptTaxOptionsPersistenceTest.php`
- `fordigis-app/tests/Feature/Sppd/SppdScheduleConflictTest.php`
- `fordigis-app/tests/Feature/Api/ReceiptApiTest.php`
- `fordigis-app/tests/Feature/Sppd/SppdReportAndExportTest.php`

---

## Checkpoint 2: Verifikasi Akhir
- [x] `cd fordigis-app && docker compose exec -T sitaliti.app ./vendor/bin/pint --test` lulus tanpa error (236 files)
- [x] `cd fordigis-app && docker compose exec -T sitaliti.app php artisan test` lulus tanpa regresi baru (379 passed / 2500 assertions; 7 pre-existing failures di `VerificationActionTest` [6] & `DashboardApiTest` [1])
- [x] `cd fordigis-app && npm run build` berhasil tanpa error (`✓ built in 1.68s`)
