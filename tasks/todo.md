# Checklist Eksekusi: Remediasi Temuan Code Review Tasks 1–12

**Plan Referensi:** [plan.md](file:///Users/muhammadabyankamal/proyek/fordigis/tasks/plan.md)  
**Spec Referensi:** [post-audit-review-remediation-spec.md](file:///Users/muhammadabyankamal/proyek/fordigis/docs/specs/post-audit-review-remediation-spec.md)

---

## Phase 1: Infra & Keamanan Deployment Produksi

### Task 1: Perbaiki Mount Storage Produksi & Tambahkan `.dockerignore`
**Temuan:** `#1`, `#2` (*Must fix*)  
**Description:**
1. Di `fordigis-app/docker-compose.prod.yml`, ubah volume `fordigis-storage:/var/www/html/storage/app` pada service `fordigis.app`, `fordigis.scheduler`, dan `fordigis.queue` menjadi bind mount `./storage/app:/var/www/html/storage/app`, hapus blok named volume `fordigis-storage`, dan jaga agar `chown -R www-data:www-data storage/app` hanya berjalan jika UID `storage/app/private` bukan `33`.
2. Buat file `fordigis-app/.dockerignore` untuk mengecualikan `.env`, `.env.*` (kecuali `!.env.production.example`), `vendor/`, `node_modules/`, `public/build/`, `bootstrap/cache/*.php`, `storage/app/*`, `storage/logs/*`, `storage/framework/cache/*`, `storage/framework/sessions/*`, `storage/framework/views/*`, `.git/`, dan `.phpunit.result.cache`.

**Acceptance criteria:**
- [x] Seluruh service (`fordigis.app`, `fordigis.scheduler`, `fordigis.queue`) memakai bind mount `./storage/app:/var/www/html/storage/app`.
- [x] `fordigis-app/.dockerignore` mengecualikan `.env`, `vendor/`, `node_modules/`, `bootstrap/cache/*.php`, dan `storage/app/*` tanpa mengecualikan `.env.production.example`.

**Verification:**
- [x] `cd fordigis-app && docker compose -f docker-compose.prod.yml config -q`

**Dependencies:** Tidak ada  
**Files likely touched:**
- `fordigis-app/docker-compose.prod.yml`
- `fordigis-app/.dockerignore` (baru)

---

## Checkpoint 1: Verifikasi Phase 1
- [x] `cd fordigis-app && docker compose -f docker-compose.prod.yml config -q` lulus (exit code 0)

---

## Phase 2: Keandalan Test, Security Guard SPPD & Query Backend

### Task 2: Perketat Asersi Test Regresi & Konsolidasi Security Guard SPPD
**Temuan:** `#3`, `#4` (*Should fix*)  
**Description:**
1. Di `fordigis-app/tests/Feature/Audit/RemediationRegressionTest.php`:
   - Rename `test_bp_blocked_from_creating_pegawai_in_kelurahan` menjadi `test_bp_blocked_from_updating_pegawai_in_kelurahan` dan tambahkan asersi `assertJsonPath('error.code', 'FORBIDDEN')`.
   - Pada `test_convert_to_kuitansi_rejects_foreign_unit_pegawai`, tambahkan asersi `assertJsonPath('error.code', 'FORBIDDEN')` dan `assertJsonPath('error.message', 'Anda tidak berwenang menugaskan pegawai dari unit kerja lain pada kuitansi SPPD.')`.
   - Pada `test_revisi_minor_sppd_update_rejects_overlapping_schedule_with_422`, tambahkan asersi `assertJsonPath('error.code', 'SPPD_SCHEDULE_CONFLICT')`.
2. Di `fordigis-app/app/Services/SppdScheduleService.php`, tambahkan method `sanitizeExcludeKuitansiId(User $user, ?int $excludeKuitansiId): ?int` yang mengembalikan `null` bila kuitansi tidak ditemukan atau `! $user->canAccessReceipt($kuitansi)`.
3. Gunakan `sanitizeExcludeKuitansiId()` di `SppdAssignmentApiController::checkConflicts()` dan `SppdReportApiController::checkConflict()`.
4. Di `fordigis-app/app/Http/Controllers/Api/SppdAssignmentApiController.php`, ekstrak helper privat `assertNoForeignUnitPegawai(Request $request, SppdAssignment $assignment): ?JsonResponse` untuk dipakai bersama oleh `convertToKuitansi()` dan `linkKuitansi()`.

**Acceptance criteria:**
- [x] Ketiga test regresi di `RemediationRegressionTest.php` memverifikasi `error.code`/pesan error spesifik.
- [x] Tidak ada duplikasi blok `exclude_kuitansi_id` maupun `hasForeignUnitPegawai` di `SppdAssignmentApiController` dan `SppdReportApiController`.

**Verification:**
- [x] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`
- [x] `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Audit/RemediationRegressionTest.php tests/Feature/Sppd/SppdScheduleConflictTest.php tests/Feature/SppdAssignmentTest.php --compact`

**Dependencies:** Tidak ada  
**Files likely touched:**
- `fordigis-app/tests/Feature/Audit/RemediationRegressionTest.php`
- `fordigis-app/app/Services/SppdScheduleService.php`
- `fordigis-app/app/Http/Controllers/Api/SppdAssignmentApiController.php`
- `fordigis-app/app/Http/Controllers/Api/SppdReportApiController.php`

---

### Task 3: Rapikan Cabang Query Tanggal & Optimasi Deduplikasi SLA
**Temuan:** `#7`, `#8` (*Nice to have*)  
**Description:**
1. Di `fordigis-app/app/Services/ReceiptQueryService.php`, `RekapBelanjaOperasiReportService.php`, `SppdReportService.php`, dan `SppdScheduleService.php`, hapus cabang non-`pgsql` `whereDate(...)` dan ternary `$isPgsql` pada filter tanggal, gunakan perbandingan `where(...)` / `whereBetween(...)` langsung.
2. Di `fordigis-app/app/Console/Commands/CheckSlaBreachCommand.php`, ganti `->get(['id', 'metadata'])->contains(...)` dengan `->where('metadata->tenggat_sla', $deadlineIso)->exists()`.

**Acceptance criteria:**
- [x] Tidak ada lagi cabang `$isPgsql ? ... : whereDate(...)` di keempat service tersebut.
- [x] `CheckSlaBreachCommand` melakukan pengecekan `metadata->tenggat_sla` langsung di query SQL tanpa memuat baris ke memori PHP.

**Verification:**
- [x] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`
- [x] `docker exec fordigis-app-sitaliti.app-1 php artisan test tests/Feature/Api/ReceiptApiTest.php tests/Feature/Audit/RemediationRegressionTest.php --compact`

**Dependencies:** Task 2  
**Files likely touched:**
- `fordigis-app/app/Services/ReceiptQueryService.php`
- `fordigis-app/app/Services/RekapBelanjaOperasiReportService.php`
- `fordigis-app/app/Console/Commands/CheckSlaBreachCommand.php`

---

## Checkpoint 2: Verifikasi Phase 2
- [x] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test` lulus (0 error)
- [x] Seluruh test SPPD, Receipt, SLA, dan Audit Regression lulus

---

## Phase 3: Konsolidasi Race Guard, UX Frontend & Verifikasi Akhir

### Task 4: Ekstrak `useLatestRequest.js` & Migrasikan 14 File JS/Vue Loader
**Temuan:** `#5` (*Should fix*)  
**Description:**
1. Buat `fordigis-app/resources/js/Composables/useLatestRequest.js` yang mengekspor `useLatestRequest()` dengan helper `{ start, isCurrent, invalidate }`.
2. Migrasikan seluruh 14 file JS/Vue yang masih memakai counter `++reqSeq` / `++requestId` manual ke instance `useLatestRequest()` terpisah per operasi asinkron:
   - `Pages/Pegawai/Index.vue`, `Pages/Sppd/Index.vue`, `Pages/Budget/Manage.vue`, `Pages/Users/Index.vue`
   - `Pages/Compliance/Index.vue`, `Pages/RekapBelanjaOperasi/Index.vue`, `Pages/MasterRekapBelanjaOperasi/Index.vue`
   - `Pages/SppdAssignments/Index.vue`, `Pages/SppdAssignments/Form.vue`
   - `Modules/Gatekeeper/RAKSelectorModal.vue`, `Pages/Receipts/Partials/ReceiptDetailDrawer.vue`, `Components/SppdParticipantsSection.vue`
   - `Composables/useTableQuery.js`, `Composables/useReceiptForm.js`

**Acceptance criteria:**
- [x] Tidak ada lagi variabel counter manual `++*Seq` / `++*RequestId` di 14 file target.
- [x] Komponen dengan lebih dari satu loader independen memakai instance `useLatestRequest()` terpisah agar tidak saling membatalkan.

**Verification:**
- [x] `cd fordigis-app && npm run build`

**Dependencies:** Tidak ada  
**Files likely touched:**
- `fordigis-app/resources/js/Composables/useLatestRequest.js` (baru)
- 12 file `.vue` target di `fordigis-app/resources/js/`

---

### Task 5: Rapikan UX `GovPagination`, Dirty-Form Guard Modal Pegawai & Verifikasi Akhir
**Temuan:** `#6`, `#9` (*Nice to have*) + Verifikasi Akhir  
**Description:**
1. Di `fordigis-app/resources/js/Components/UI/GovPagination.vue`, sembunyikan pemilih dropdown `Baris:` apabila `perPageOptions.length <= 1`, dan tambahkan prop opsional `hideOnSinglePage` (`default: false`) yang menyembunyikan seluruh bar saat `lastPage <= 1`.
2. Di `Pages/Pegawai/Index.vue`, `Pages/Sppd/Index.vue`, dan `Pages/Budget/Manage.vue`, aktifkan `:hide-on-single-page="true"` dan teruskan payload paginator API secara bersih tanpa mengulang kalkulasi manual `from`/`to`.
3. Di `Pages/Pegawai/Index.vue`, simpan snapshot awal form saat `openAddModal()` / `openEditModal(item)` untuk menghitung `isFormDirty`, set `:closeable="!isFormDirty && !saving"` pada `<GovModal>`, dan tambahkan `:disabled="saving"` pada tombol `Batal`.
4. Jalankan verifikasi akhir lengkap (`pint --test`, `php artisan test --compact`, `npm run build`, dan `docker compose -f docker-compose.prod.yml config -q`).

**Acceptance criteria:**
- [ ] `GovPagination` tidak lagi menampilkan dropdown 1-opsi `Baris: 15` maupun bar kosong pada halaman tunggal di `Pegawai`, `Sppd`, dan `Budget/Manage`.
- [ ] Modal form `Pegawai/Index.vue` tidak tertutup oleh backdrop click ketika form sedang *dirty* atau menyimpan.
- [ ] Pint, full PHPUnit suite, Vite production build, dan validasi Docker Compose lulus 100%.

**Verification:**
- [ ] `cd fordigis-app && docker compose -f docker-compose.prod.yml config -q`
- [ ] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan test --compact`
- [ ] `cd fordigis-app && npm run build`

**Dependencies:** Task 1, Task 3, Task 4  
**Files likely touched:**
- `fordigis-app/resources/js/Components/UI/GovPagination.vue`
- `fordigis-app/resources/js/Pages/{Pegawai/Index,Sppd/Index,Budget/Manage}.vue`

---

## Checkpoint 3: Verifikasi Akhir
- [ ] `cd fordigis-app && docker compose -f docker-compose.prod.yml config -q` lulus
- [ ] `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test` lulus (0 error)
- [ ] `docker exec fordigis-app-sitaliti.app-1 php artisan test --compact` lulus (`0 failed`)
- [ ] `cd fordigis-app && npm run build` lulus tanpa error
