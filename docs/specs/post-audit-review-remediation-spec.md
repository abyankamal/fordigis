# Spec: Remediasi 9 Temuan Code Review Tasks 1–12 — V1

> **Status:** Draft (Menunggu Review / Approval)
> Sumber: Hasil `/ponytail-review` pada rentang commit `c7ae074..a4d7389` (71 file backend + frontend + infra) di repositori `fordigis-app`.
> Total cakupan: **9 temuan** (`#1`–`#9`: 2 *Must fix*, 3 *Should fix*, 4 *Nice to have*), dikelompokkan ke dalam **3 Workstream**.

---

## Objective
Menutup 2 risiko deployment produksi (kehilangan akses upload lama akibat perubahan mount volume dan kebocoran `.env`/artifact host ke layer image Docker), memperkuat asersi test regresi dan konsolidasi keamanan SPPD, serta merapikan duplikasi guard race-condition dan UX paginasi/modal frontend.

**Target Pengguna:** Tim DevOps/Deploy SI-TALITI, Verifikator/PPK Kecamatan, dan Operator/BPP Kelurahan.

---

## Asumsi
1. **Lingkungan Produksi:** Server produksi eksisting menyimpan lampiran kuitansi dan foto SPPD pada direktori host `./storage/app` (sebelumnya di-mount sebagai `.:/var/www/html`).
2. **Database Target:** Aplikasi dan suite test (`phpunit.xml`) menggunakan PostgreSQL 16 (`pgsql`), dengan kolom tanggal bertipe `DATE` / cast `date:Y-m-d`.
3. **Lingkungan Verifikasi:** PHP Pint dan PHPUnit dijalankan di dalam container Docker `fordigis-app-sitaliti.app-1`; build frontend (`npm run build`) dijalankan di host macOS.

---

## Tech Stack & Commands

- **Infra / Container:** Docker Compose (`docker-compose.prod.yml`), multi-stage `docker/prod/Dockerfile`
- **Backend:** PHP 8.x, Laravel 12, PostgreSQL 16
- **Frontend:** Vue 3, Inertia.js, Vite 6
- **Quality & Build Commands:**
  - Lint PHP: `docker exec fordigis-app-sitaliti.app-1 ./vendor/bin/pint --test`
  - Test Suite Penuh: `docker exec fordigis-app-sitaliti.app-1 php artisan test --compact`
  - Validasi Compose: `cd fordigis-app && docker compose -f docker-compose.prod.yml config -q`
  - Build Frontend: `cd fordigis-app && npm run build`

---

## Project Structure & Cakupan File

```text
fordigis-app/
├── .dockerignore                                              # #2 (baru: exclude .env, vendor, node_modules, storage/app, .git)
├── docker-compose.prod.yml                                    # #1 (bind mount ./storage/app agar upload lama tetap terbaca)
├── app/
│   ├── Console/Commands/CheckSlaBreachCommand.php             # #8 (query JSON metadata->tenggat_sla langsung di DB)
│   ├── Http/Controllers/Api/
│   │   ├── SppdAssignmentApiController.php                    # #4 (dedup foreign-unit check & exclude_kuitansi_id)
│   │   └── SppdReportApiController.php                        # #4 (pakai SppdScheduleService::sanitizeExcludeKuitansiId)
│   └── Services/
│       ├── ReceiptQueryService.php                            # #7 (hapus cabang non-pgsql whereDate)
│       ├── RekapBelanjaOperasiReportService.php               # #7 (hapus cabang non-pgsql whereDate)
│       └── SppdScheduleService.php                            # #4 (tambah sanitizeExcludeKuitansiId)
├── resources/js/
│   ├── Components/UI/GovPagination.vue                        # #6 (sembunyikan dropdown Baris jika opsi <= 1)
│   ├── Composables/useLatestRequest.js                        # #5 (baru: composable shared latest-request guard)
│   ├── Pages/{Pegawai,Sppd,Users,Compliance,RekapBelanjaOperasi,MasterRekapBelanjaOperasi,SppdAssignments,Budget}/*.vue # #5, #6, #9
│   ├── Components/SppdParticipantsSection.vue                 # #5
│   ├── Modules/Gatekeeper/RAKSelectorModal.vue                # #5
│   └── Pages/Receipts/Partials/ReceiptDetailDrawer.vue        # #5
└── tests/Feature/Audit/RemediationRegressionTest.php          # #3 (perketat asersi error.code/message & perbaiki nama test)
```

---

## Detail Spesifikasi Per Workstream

### WS-A: Infra & Keamanan Deployment Produksi (Must Fix `#1`, `#2`)

1. **`#1` Persistensi File Upload Lama di `docker-compose.prod.yml`:**
   - Ubah volume `fordigis-storage:/var/www/html/storage/app` pada service `fordigis.app`, `fordigis.scheduler`, dan `fordigis.queue` menjadi bind mount `./storage/app:/var/www/html/storage/app` (konsisten dengan `./.env:/var/www/html/.env:ro`), serta hapus deklarasi named volume `fordigis-storage` yang tidak terpakai.
   - Pada command startup `fordigis.app`, jalankan `chown -R www-data:www-data storage/app` hanya apabila UID pemilik `storage/app/private` belum `33` (`www-data`) agar ribuan file upload lama tidak memperlama boot melewati `healthcheck.start_period: 20s`.

2. **`#2` Tambahkan `fordigis-app/.dockerignore`:**
   - Buat file `fordigis-app/.dockerignore` agar `COPY . .` di `docker/prod/Dockerfile` tidak menyalin rahasia atau artefak host ke dalam image layer:
     - `.env`, `.env.*` (kecuali `!.env.production.example`)
     - `vendor/`, `node_modules/`, `public/build/`, `bootstrap/cache/*.php`
     - `storage/app/*`, `storage/logs/*`, `storage/framework/cache/*`, `storage/framework/sessions/*`, `storage/framework/views/*`
     - `.git/`, `.phpunit.result.cache`

---

### WS-B: Keandalan Test, Konsolidasi Security Guard & Query Backend (Should Fix `#3`, `#4`; Nice to Have `#7`, `#8`)

3. **`#3` Perketat Asersi & Penamaan di `RemediationRegressionTest.php`:**
   - Rename `test_bp_blocked_from_creating_pegawai_in_kelurahan` → `test_bp_blocked_from_updating_pegawai_in_kelurahan` (sesuai endpoint `PUT /api/v1/pegawai/{id}` yang diuji) dan tambahkan `assertJsonPath('error.code', 'FORBIDDEN')`.
   - Pada `test_convert_to_kuitansi_rejects_foreign_unit_pegawai`: tambahkan `assertJsonPath('error.code', 'FORBIDDEN')` dan `assertJsonPath('error.message', 'Anda tidak berwenang menugaskan pegawai dari unit kerja lain pada kuitansi SPPD.')` agar terbukti guard baru yang memicu penolakan.
   - Pada `test_revisi_minor_sppd_update_rejects_overlapping_schedule_with_422`: tambahkan `assertJsonPath('error.code', 'SPPD_SCHEDULE_CONFLICT')`.

4. **`#4` Konsolidasi Duplikasi Security Guard SPPD:**
   - Di `SppdScheduleService.php`, tambahkan method `sanitizeExcludeKuitansiId(User $user, ?int $excludeKuitansiId): ?int` yang mengembalikan `null` jika kuitansi tidak ditemukan atau `! $user->canAccessReceipt($kuitansi)`.
   - Panggil `sanitizeExcludeKuitansiId()` dari `SppdAssignmentApiController::checkConflicts()` dan `SppdReportApiController::checkConflict()` untuk menghapus duplikasi blok akses-redaksi.
   - Di `SppdAssignmentApiController.php`, ekstrak helper privat `assertNoForeignUnitPegawai(Request $request, SppdAssignment $assignment): ?JsonResponse` dan gunakan di `convertToKuitansi()` maupun `linkKuitansi()`.

5. **`#7` Hapus Cabang Query Non-PostgreSQL yang Tidak Terpakai:**
   - Di `ReceiptQueryService.php`, `RekapBelanjaOperasiReportService.php`, `SppdReportService.php`, dan `SppdScheduleService.php`, ganti ternary `$isPgsql ? ... : whereDate(...)` menjadi query `where(...)` / `whereBetween(...)` langsung agar index kolom `DATE` selalu dipakai tanpa duplikasi cabang.

6. **`#8` Query Langsung JSON Metadata pada `CheckSlaBreachCommand.php`:**
   - Ganti `->get(['id', 'metadata'])->contains(...)` dengan `->where('metadata->tenggat_sla', $deadlineIso)->exists()` agar pengecekan duplikasi `SLA_BREACHED` dieksekusi di PostgreSQL tanpa memuat seluruh baris riwayat ke PHP.

---

### WS-C: Konsolidasi Race Guard & UX Paginasi/Modal Frontend (Should Fix `#5`; Nice to Have `#6`, `#9`)

7. **`#5` Composable Bersama `useLatestRequest.js`:**
   - Buat `fordigis-app/resources/js/Composables/useLatestRequest.js` yang mengekspor `useLatestRequest()` dengan API `{ start, isCurrent }` (dan opsional `invalidate()`).
   - Migrasikan 14 file yang masih menulis counter `++reqSeq` / `++requestId` manual ke `useLatestRequest()` (`Pegawai/Index.vue`, `Sppd/Index.vue`, `Budget/Manage.vue`, `Users/Index.vue`, `Compliance/Index.vue`, `RekapBelanjaOperasi/Index.vue`, `MasterRekapBelanjaOperasi/Index.vue`, `SppdAssignments/Index.vue`, `SppdAssignments/Form.vue`, `RAKSelectorModal.vue`, `ReceiptDetailDrawer.vue`, `SppdParticipantsSection.vue`, `Composables/useTableQuery.js`, `Composables/useReceiptForm.js`).

8. **`#6` Rapikan `GovPagination.vue` & Hilangkan Duplikasi Math `from`/`to`:**
   - Di `GovPagination.vue`: sembunyikan `<label>` pemilih `Baris:` apabila `perPageOptions.length <= 1`, dan tambahkan prop `hideOnSinglePage` (`default: false`) untuk menyembunyikan seluruh bar paginasi ketika `lastPage <= 1`; aktifkan `:hide-on-single-page="true"` pada `Pegawai/Index.vue`, `Sppd/Index.vue`, dan `Budget/Manage.vue`.
   - Teruskan objek paginator API secara langsung tanpa duplikasi rumus `from`/`to`.

9. **`#9` Cegah Penutupan Tidak Sengaja Form Pegawai pada Backdrop Click:**
   - Di `Pegawai/Index.vue`, simpan snapshot awal form saat `openAddModal()` / `openEditModal(item)` untuk menghitung `isFormDirty`, set `:closeable="!isFormDirty && !saving"` pada `<GovModal>`, dan tambahkan `:disabled="saving"` pada tombol `Batal`.

---

## Kriteria Penerimaan (Acceptance Criteria)
1. `docker-compose.prod.yml` memakai bind mount `./storage/app:/var/www/html/storage/app` dan `docker compose -f docker-compose.prod.yml config -q` lulus.
2. `fordigis-app/.dockerignore` terpasang dan mengecualikan `.env`, `vendor/`, `node_modules/`, serta `storage/app/*`.
3. Seluruh test di `RemediationRegressionTest.php` memverifikasi `error.code`/pesan spesifik dan lulus.
4. Tidak ada duplikasi blok guard `exclude_kuitansi_id` atau `hasForeignUnitPegawai` di controller SPPD, dan 12 komponen frontend memakai `useLatestRequest()`.
5. `./vendor/bin/pint --test`, `php artisan test --compact`, dan `npm run build` lulus 100%.
