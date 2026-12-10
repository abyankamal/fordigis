# Spec: Remediasi 15 Temuan Code Review Tasks 1–20 — V1

> **Status:** Approved (Keputusan `#10` terkunci: *fail-fast* dengan pesan diagnostik).
> Sumber: Hasil `/ponytail-review` pada rentang commit `4709011..98e4dc5` (92 file) di repositori `fordigis-app`.
> Total cakupan: **15 temuan** (`#1`–`#15`: 6 *Must fix*, 6 *Should fix*, 3 *Nice to have*), dikelompokkan ke dalam **4 Workstream**.

---

## Objective
Menutup seluruh bug runtime, risiko deadlock PostgreSQL, celah kebocoran metadata lintas unit, kekurangan validasi/skalabilitas, dan kode mati yang ditemukan pada hasil implementasi Task 1–20 tanpa mengubah perilaku bisnis yang sudah terverifikasi.

**Target Pengguna:** Operator/BPP Kelurahan, PPTK, Verifikator/PPK Kecamatan, dan Administrator SKPD pada aplikasi SI-TALITI.

---

## Asumsi
1. **Lingkungan Eksekusi:** Backend PHP/Laravel berjalan di dalam container Docker `sitaliti.app` dengan database testing PostgreSQL (`pgsql`, `sitaliti_testing`), sedangkan build frontend (`npm run build`) dijalankan di host macOS.
2. **Cakupan Remediasi:** Seluruh 15 temuan (`#1`–`#15`) masuk dalam siklus V1 ini karena 6 di antaranya berstatus *Must fix*, 6 *Should fix* mencegah regresi/deadlock/bottleneck, dan 3 *Nice to have* berukuran kecil (~25 baris).
3. **Baseline Test:** 7 kegagalan pre-existing di `VerificationActionTest` (6) dan `DashboardApiTest` (1) terkait guard *self-approval* `VerificationService.php:253` tidak diubah oleh spec ini kecuali bila diminta terpisah.

---

## Tech Stack & Commands

- **Backend:** PHP 8.x, Laravel 12, PostgreSQL 16 (driver utama; dukungan kompatibilitas SQLite pada migrasi/query helper)
- **Frontend:** Vue 3, Inertia.js, Vite 6
- **Quality & Build Commands:**
  - Lint PHP: `cd fordigis-app && docker compose exec -T sitaliti.app ./vendor/bin/pint --test`
  - Test Suite Penuh: `cd fordigis-app && docker compose exec -T sitaliti.app php artisan test`
  - Test Targeted: `cd fordigis-app && docker compose exec -T sitaliti.app php artisan test <path/to/TestFile.php>`
  - Build Frontend: `cd fordigis-app && npm run build`

---

## Project Structure & Cakupan File

```text
fordigis-app/
├── app/
│   ├── Http/
│   │   ├── Controllers/Api/
│   │   │   ├── ReceiptApiController.php        # #13 (dead check validateDraft)
│   │   │   └── UserManagementApiController.php # #8 (atomic admin lock order)
│   │   └── Requests/
│   │       └── UpdateSppdAssignmentRequest.php # #7 (exempt existing inactive pegawai)
│   └── Services/
│       ├── ReceiptService.php                  # #4 (multipart bool), #14 (unused param)
│       ├── SppdAssignmentService.php           # #5 (lock order), #6 (viewer redaction)
│       ├── SppdReportService.php               # #12 (SQL aggregate KPI)
│       ├── SppdScheduleService.php             # #6 (viewer redaction)
│       ├── TaxCalculationService.php           # #2 (InvalidArgumentException import)
│       └── VerificationService.php             # #3 (return [] vs collect())
├── bootstrap/
│   └── app.php                                 # #9 (global SecurityHeaders)
├── database/migrations/
│   └── 2026_12_10_000001_harden_indexes_constraints_and_fk_restrict.php # #10 (rollback)
├── resources/js/
│   ├── Components/SppdParticipantsSection.vue  # #1 (ReferenceError), #11 (race guard)
│   ├── Composables/useTableQuery.js            # #11 (Inertia onFinish seq guard)
│   └── Pages/
│       ├── Receipts/Create.vue                 # #15 (reuse normalizeCategoryCode)
│       ├── Receipts/Edit.vue                   # #15 (reuse normalizeCategoryCode)
│       └── SppdAssignments/Form.vue            # #11 (conflictSeq race guard)
└── tests/Feature/ & tests/Unit/                # Test regresi untuk seluruh perbaikan
```

---

## Detail Spesifikasi Per Workstream

### WS-A: Perbaikan Bug Runtime & Tipe Data (Must Fix `#1`, `#2`, `#3`, `#4`, `#13`, `#14`)
1. **`#1` Crash `participantPreviewUrls` di `SppdParticipantsSection.vue`:**
   - Hapus referensi mati `participantPreviewUrls.value` pada `removeParticipant()` (baris 122–127) dan `onBeforeUnmount()` (baris 241).
2. **`#2` Fatal `Error` pada `TaxCalculationService::calculateTax()`:**
   - Tambahkan `use InvalidArgumentException;` pada `TaxCalculationService.php` (atau gunakan `\InvalidArgumentException` pada baris 117) agar tarif custom PPh 21 `< 0` atau `> 1` melempar `InvalidArgumentException` yang tertangani, bukan fatal `Class not found`.
3. **`#3` `TypeError` pada `VerificationService::getQueue()`:**
   - Ubah `return collect();` (baris 95) menjadi `return [];` agar konsisten dengan signature `: array`.
4. **`#4` Parsing Boolean Multipart `"false"` di `ReceiptService.php`:**
   - Ganti seluruh `(bool) $data[...]` pada `is_sewa_kendaraan`, `is_pkp`, dan `is_cukup_kuitansi` di `updateReceipt()` dan `createDraft()` (baris 295, 302, 953, 956, 969) dengan `filter_var($data[...], FILTER_VALIDATE_BOOLEAN)`.
5. **`#13` & `#14` Pembersihan Kode Mati Backend:**
   - Hapus pengecekan mati `$validated['sppd_peserta']` di `ReceiptApiController::validateDraft()` (baris 132–135).
   - Hapus parameter tak terpakai `?int $ignoreKuitansiId = null` dan cabang `->when(...)` di `ReceiptService::prepareAttachments()` (baris 799).

### WS-B: Konkurensi Lock Order, Privasi Lintas Unit & Validasi SPPD (`#5`, `#6`, `#7`, `#8`)
1. **`#5` Urutan Lock Deterministik di `SppdAssignmentService::linkExistingKuitansi()`:**
   - Kunci `Kuitansi::whereKey($kuitansiId)->lockForUpdate()->firstOrFail()` **sebelum** mengunci `SppdAssignment::whereKey($assignment->id)->lockForUpdate()->firstOrFail()`, menyamakan urutan lock dengan `SppdAssignmentService::update()` dan `ReceiptService::deleteReceipt()`.
2. **`#6` Redaksi Konflik SPPD Lintas Unit pada Jalur Tulis & Submit:**
   - Teruskan `$viewer` (`$user`/`$actor`) ke `assertNoConflictsWithLock()` dan `syncParticipantsAndPhotos()` di `SppdAssignmentService::create()`, `update()`, serta `linkExistingKuitansi()`.
   - Tambahkan parameter opsional `?User $viewer = null` pada `SppdAssignmentService::linkExistingKuitansi()` dan `SppdScheduleService::validateReadyForSubmission()`, serta teruskan user pemanggil dari controller terkait (`SppdAssignmentApiController`, `ReceiptService`).
3. **`#7` Edit `SppdAssignment` dengan Peserta Historis Nonaktif:**
   - Pada `UpdateSppdAssignmentRequest::rules()`, izinkan `peserta.*.pegawai_id` yang sudah terikat pada `SppdAssignment` target meskipun `is_active = false`, sambil tetap mewajibkan `is_active = true` untuk peserta baru yang ditambahkan (konsisten dengan `ReceiptApiController::validateActiveNewPegawai()`).
4. **`#8` Urutan Lock Deterministik pada `UserManagementApiController::update()` & `destroy()`:**
   - Kunci target user dan seluruh user `VERIFIKATOR`/`SEKMAT` dalam satu query `orderBy('id')->lockForUpdate()->get()` (menggantikan lock terpisah target `$user->id` lalu query kedua) untuk mencegah AB-BA deadlock saat dua admin mengubah/menghapus satu sama lain secara bersamaan.

### WS-C: Keamanan HTTP, Skalabilitas Query & Rollback Migrasi (`#9`, `#10`, `#12`)
1. **`#9` `SecurityHeaders` Global untuk Web & API:**
   - Daftarkan `SecurityHeaders::class` secara global via `$middleware->append(SecurityHeaders::class)` di `bootstrap/app.php` agar endpoint `/api/v1/*` (termasuk JSON dan export PDF/CSV) ikut menerima `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, dan `Referrer-Policy`.
2. **`#10` Rollback Lengkap & Fail-Fast Unique Index `nomor_sp2d_sipd` (Keputusan Terkunci):**
   - Pada `down()` di `2026_12_10_000001_harden_indexes_constraints_and_fk_restrict.php`, setelah menghapus `uq_pengajuan_spj_nomor_sp2d_sipd_lower`, buat kembali constraint/unique index `pengajuan_spj_nomor_sp2d_sipd_unique` pada `pengajuan_spj (nomor_sp2d_sipd)`.
   - Pada `up()`, lakukan pengecekan duplikat case-insensitive `LOWER(TRIM(nomor_sp2d_sipd))` sebelum membuat unique index. Jika ditemukan duplikat, **gagal cepat (`RuntimeException`)** dengan pesan diagnostik berisi daftar `id` baris dan nilai `nomor_sp2d_sipd` yang bentrok agar dibersihkan secara manual tanpa memodifikasi nomor dokumen resmi SP2D.
3. **`#12` Agregasi SQL untuk `SppdReportService::getSummaryKpi()`:**
   - Ganti pengambilan seluruh baris ke memori PHP + loop `Carbon::parse()` dengan satu query agregasi SQL (`COUNT(*)`, `COUNT(DISTINCT pegawai_id)`, total hari orang berbasis driver `pgsql`/`sqlite`, dan `SUM(CASE WHEN ... THEN 1 ELSE 0 END)` untuk `belum_ada_foto`).

### WS-D: Race Guard & Konsolidasi Frontend (`#11`, `#15`)
1. **`#11` Penjaga Urutan Request (*Sequence Guard*):**
   - `SppdParticipantsSection.vue`: tambahkan `if (reqSeq !== conflictCheckSeq) return;` pada blok `catch` dan `finally` di `runConflictCheck()`.
   - `useTableQuery.js`: tambahkan `if (reqSeq === querySeq)` pada callback `onFinish` mode Inertia.
   - `SppdAssignments/Form.vue`: tambahkan counter `conflictSeq` pada `runConflictCheck()` dan abaikan respons/error usang (`if (reqSeq !== conflictSeq) return;`).
2. **`#15` Penggunaan Bersama `normalizeCategoryCode`:**
   - Import dan gunakan `normalizeCategoryCode` dari `@/Constants/budgetCategories` pada `Receipts/Create.vue` dan `Receipts/Edit.vue` menggantikan pengecekan awalan `B1`..`B6` inline.

---

## Code Style & Conventions

Contoh pola yang diharapkan (konsisten dengan `ReceiptService.php` & `CONSTRAINTS.md`):
```php
// Parsing boolean aman untuk payload multipart/form-data maupun JSON
$isPkp = filter_var($data['is_pkp'], FILTER_VALIDATE_BOOLEAN);

// Urutan lock deterministik untuk mencegah AB-BA deadlock
$users = User::query()
    ->where(fn ($q) => $q->whereKey($targetUser->id)->orWhereIn('role', ['VERIFIKATOR', 'SEKMAT']))
    ->orderBy('id')
    ->lockForUpdate()
    ->get();
```

---

## Testing Strategy

- **Unit Tests (`tests/Unit/`):**
  - Verifikasi `TaxCalculationService::calculateTax()` melempar `\InvalidArgumentException` (bukan `Error`) saat `pph21_custom_rate < 0` atau `> 1`.
  - Verifikasi `VerificationService::getQueue()` mengembalikan `[]` (array kosong) saat `$userId` tidak ditemukan.
- **Feature Tests (`tests/Feature/`):**
  - Verifikasi multipart string `"false"` untuk `is_pkp`, `is_sewa_kendaraan`, dan `is_cukup_kuitansi` pada `createDraft` & `updateReceipt` (`REVISI_MINOR`).
  - Verifikasi `UpdateSppdAssignmentRequest` mengizinkan peserta eksisting yang sudah nonaktif (`is_active = false`), namun tetap menolak peserta *baru* yang nonaktif.
  - Verifikasi redaksi metadata konflik SPPD lintas unit saat `SppdAssignmentService::create()`/`update()`/`linkExistingKuitansi()` dipanggil oleh user Kelurahan.
  - Verifikasi header `X-Content-Type-Options: nosniff` dan `X-Frame-Options: SAMEORIGIN` hadir pada respons `/api/v1/*`.
  - Verifikasi `SppdReportService::getSummaryKpi()` menghasilkan angka KPI yang akurat untuk data multi-hari dan status foto.
- **Frontend Build:**
  - `npm run build` harus selesai tanpa error/broken import.

---

## Boundaries

- **Always:**
  - Jalankan `./vendor/bin/pint --test`, `php artisan test`, dan `npm run build` setelah perubahan.
  - Pertahankan aturan `CONSTRAINTS.md` (tanpa suppression comments, tanpa melemahkan test).
  - Gunakan percabangan driver (`pgsql` vs `sqlite`) hanya jika sintaks SQL berbeda antar driver.
- **Ask First:**
  - Perubahan struktur kolom/tabel baru di luar perbaikan `down()` pada migrasi `2026_12_10_000001`.
  - Penambahan dependensi npm atau composer baru.
- **Never:**
  - Mengubah urutan lock yang bertentangan dengan standar `kuitansi` → `sppd_assignments`.
  - Melemahkan atau menghapus test yang ada agar suite tampak hijau.

---

## Success Criteria

1. Keenam temuan *Must fix* (`#1`–`#6`) dan keenam temuan *Should fix* (`#7`–`#12`) serta tiga temuan *Nice to have* (`#13`–`#15`) selesai diperbaiki.
2. Seluruh test regresi baru yang ditambahkan untuk temuan di atas lulus 100%.
3. `./vendor/bin/pint --test` lulus tanpa error, `npm run build` sukses, dan `php artisan test` tidak memiliki kegagalan baru di luar 7 baseline pre-existing (`VerificationActionTest` & `DashboardApiTest`).

---

## Out of Scope (Deferred)

- Perbaikan 7 kegagalan pre-existing pada `VerificationActionTest` (6) dan `DashboardApiTest` (1) yang dipicu oleh guard *self-approval* di `VerificationService.php:253` (ditangani sebagai tiket terpisah bila diperlukan).
- Pengujian E2E browser otomatis (Playwright/Cypress) untuk `SppdParticipantsSection.vue` (belum tersedia di repo saat ini; verifikasi frontend menggunakan `npm run build` + inspeksi kode).

---

## Keputusan Terkunci

1. **`#10` Duplikat Case-Insensitive `nomor_sp2d_sipd` pada Migrasi `2026_12_10_000001`:** Diputuskan menggunakan pendekatan **fail-fast dengan pesan diagnostik (`RuntimeException`)** yang mencantumkan nilai dan ID baris yang bentrok sebelum `CREATE UNIQUE INDEX`, tanpa mengubah/men-*suffix* nomor dokumen SP2D secara otomatis.
