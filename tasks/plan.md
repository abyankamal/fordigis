# Rencana Eksekusi: Remediasi 15 Temuan Code Review Tasks 1–20

**Spec Referensi:** [review-remediation-spec.md](file:///Users/muhammadabyankamal/proyek/fordigis/docs/specs/review-remediation-spec.md)  
**Checklist Task:** [todo.md](file:///Users/muhammadabyankamal/proyek/fordigis/tasks/todo.md)  
**Keputusan Terkunci (`#10`):** *Fail-fast* (`RuntimeException` dengan daftar ID & nilai duplikat) jika ditemukan duplikat *case-insensitive* `nomor_sp2d_sipd` saat migrasi `up()`, dan pulihkan `pengajuan_spj_nomor_sp2d_sipd_unique` saat `down()`.  
**Environment:** Docker (`fordigis-app/docker-compose.yml`, service `sitaliti.app`, testing PostgreSQL `pgsql` `sitaliti_testing`), build frontend `npm run build` di host macOS.

---

## 1. Peta Fase & Ketergantungan (Phase 1 – Phase 4)

Eksekusi dibagi menjadi **4 Fase** dan **8 Task** berurutan dari 1 agar bebas *merge conflict* (khususnya pada `ReceiptService.php`, `SppdAssignmentService.php`, dan `SppdParticipantsSection.vue`):

```text
Phase 1: Perbaikan Bug Runtime & Pembersihan Kode Backend/Frontend (Tasks 1–2)
   │
   ▼
Phase 2: Konkurensi Lock Order, Privasi Lintas Unit & Validasi SPPD (Tasks 3–4)
   │
   ├── [Checkpoint 1: Pint + Targeted PHPUnit (Backend Core & SPPD)]
   │
   ├─────────────────────────────────────────┐
   ▼                                         ▼
Phase 3: Keamanan HTTP, Migrasi & SQL KPI   Phase 4: Race Guard & Konsolidasi Frontend
(Tasks 5–6)                                 (Task 7)
   │                                         │
   └────────────────────┬────────────────────┘
                        ▼
               Task 8: Test Regresi & Verifikasi Akhir
                        │
                        └── [Checkpoint 2: Pint + Full PHPUnit + Vite Build]
```

---

## 2. Detail Desain per Fase

### Phase 1: Perbaikan Bug Runtime & Pembersihan Kode Backend/Frontend (Tasks 1–2)
- **Target:** Menutup seluruh crash langsung (`ReferenceError`, fatal `Class not found`, `TypeError`) dan bug parsing boolean multipart `"false"` sebelum menyentuh logika konkurensi.
- **Urutan:**
  - **Task 1 (`#1`, `#11` parsial di `SppdParticipantsSection.vue` tidak dicampur — dipisah di Phase 4 agar fokus per file, atau `#1` saja dulu):** Hapus referensi mati `participantPreviewUrls.value` di `SppdParticipantsSection.vue`.
  - **Task 2 (`#2`, `#3`, `#4`, `#13`, `#14`):** Perbaiki import `InvalidArgumentException` di `TaxCalculationService.php`, return `[]` di `VerificationService::getQueue()`, ganti `(bool)` → `filter_var(..., FILTER_VALIDATE_BOOLEAN)` di `ReceiptService.php`, hapus dead code `validateDraft()` dan parameter `$ignoreKuitansiId` di `prepareAttachments()`.
- **Risiko & Mitigasi:** Perubahan `(bool)` di `ReceiptService.php` harus mempertahankan `null` guard (`$data[...] !== null`) agar partial update tanpa field boolean tidak ikut berubah.

### Phase 2: Konkurensi Lock Order, Privasi Lintas Unit & Validasi SPPD (Tasks 3–4)
- **Target:** Menghilangkan potensi AB-BA deadlock PostgreSQL dan kebocoran metadata SPPD lintas unit.
- **Urutan:**
  - **Task 3 (`#5`, `#6`, `#7`):**
    1. Balik urutan lock di `SppdAssignmentService::linkExistingKuitansi()` menjadi `Kuitansi` → `SppdAssignment`.
    2. Teruskan `?User $viewer` ke `assertNoConflictsWithLock()`, `syncParticipantsAndPhotos()`, `linkExistingKuitansi()`, dan `SppdScheduleService::validateReadyForSubmission()`.
    3. Izinkan peserta eksisting yang nonaktif pada `UpdateSppdAssignmentRequest::rules()` sambil tetap menolak peserta baru yang nonaktif.
  - **Task 4 (`#8`):** Satukan lock target user dan `VERIFIKATOR`/`SEKMAT` dalam satu query `orderBy('id')->lockForUpdate()->get()` pada `UserManagementApiController::update()` dan `destroy()`.
- **Risiko & Mitigasi:** Pastikan semua caller `linkExistingKuitansi()` dan `validateReadyForSubmission()` tetap kompatibel dengan parameter opsional `?User $viewer = null`.

### Phase 3: Keamanan HTTP, Migrasi & SQL KPI (Tasks 5–6)
- **Target:** Memperkuat keamanan header API, keamanan rollback migrasi, dan performa laporan SPPD.
- **Urutan:**
  - **Task 5 (`#9`, `#10`):** Daftarkan `SecurityHeaders::class` secara global di `bootstrap/app.php`; tambahkan deteksi duplikat *fail-fast* pada `up()` dan pemulihan `pengajuan_spj_nomor_sp2d_sipd_unique` pada `down()` di migrasi `2026_12_10_000001`.
  - **Task 6 (`#12`):** Ubah `SppdReportService::getSummaryKpi()` menjadi satu query agregasi SQL yang kompatibel dengan driver `pgsql` dan `sqlite`.
- **Risiko & Mitigasi:** Perbedaan sintaks selisih hari SQL antara PostgreSQL (`(tanggal_pulang::date - tanggal_berangkat::date) + 1`) dan SQLite (`CAST(julianday(tanggal_pulang) - julianday(tanggal_berangkat) AS INTEGER) + 1`) ditangani dengan percabangan `DB::getDriverName() === 'pgsql'`.

### Phase 4: Race Guard Frontend, Test Regresi & Verifikasi Akhir (Tasks 7–8)
- **Target:** Menjaga konsistensi state UI di jaringan lambat, menyatukan normalisasi kategori, dan mengunci seluruh 15 perbaikan dengan test regresi.
- **Urutan:**
  - **Task 7 (`#11`, `#15`):** Tambahkan `reqSeq` guard di `SppdParticipantsSection.vue` (`catch`/`finally`), `useTableQuery.js` (`onFinish`), dan `SppdAssignments/Form.vue` (`conflictSeq`), serta gunakan `normalizeCategoryCode` di `Receipts/Create.vue` dan `Receipts/Edit.vue`.
  - **Task 8 (Test Regresi & Verifikasi Akhir):** Tambah test unit & feature untuk temuan `#2`, `#3`, `#4`, `#6`, `#7`, `#9`, `#10`, `#12`, lalu jalankan `./vendor/bin/pint --test`, `php artisan test`, dan `npm run build`.
