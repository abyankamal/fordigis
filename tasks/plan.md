# Rencana Eksekusi: Perbaikan 12 Temuan Audit SI-TALITI (`fordigis-app`)

**Plan Artifact:** [implementation_plan.md](file:///Users/muhammadabyankamal/.gemini/antigravity/brain/6d7bcad6-1eca-42dd-b585-36ef4dd14724/implementation_plan.md)  
**Checklist Task:** [todo.md](file:///Users/muhammadabyankamal/proyek/fordigis/tasks/todo.md)  
**Environment:** Backend & PHPUnit via container `fordigis-app-sitaliti.app-1` (`pgsql`), frontend build & Vitest (`npm run test:js`, `npm run build`) di host macOS.

---

## 1. Ringkasan & Keputusan Arsitektur

Rencana ini menindaklanjuti seluruh **12 temuan audit menyeluruh** pada `fordigis-app` (4 *Must Fix*, 6 *Should Fix*, 2 *Nice to Have*) dan telah diperkuat dengan **11 temuan adversarial review** sebelum kode ditulis.

- **Temuan #7 (`MENUNGGU_LURAH`):** Dihapus menyeluruh dari UI, backend, dan penyesuaian test lama, disertai migrasi data pengaman untuk memindahkan baris historis `MENUNGGU_LURAH` ke `MENUNGGU_VERIFIKASI`. Kolom historis `lurah_user_id` pada guard hapus user/virgin draft **tetap dipertahankan**.
- **Temuan #5 (Test runner frontend):** Menggunakan **Vitest + `happy-dom` + `@vue/test-utils`** sebagai `devDependencies` dengan konfigurasi `vitest.config.js` terpisah dan alias `@` eksplisit ke `resources/js`.
- **Temuan #10 (Refactor service inti):** Memecah `TaxSettlementService` dari `ReceiptService` dan `BundleDocumentService` dari `SettlementService` tanpa mengubah kontrak API atau skema database, menggunakan injeksi konstruktor nullable agar kompatibel dengan instansiasi langsung.
- **Temuan #9 (Normalisasi kategori):** Memanfaatkan `AnggaranRekening::normalizeKategoriBelanja()` dengan menjaga perilaku kategori kosong/null di tiap pemanggil agar tidak diam-diam berubah menjadi `B.1`/`B1_ATK`.

---

## 2. Peta Fase & Ketergantungan (Phase 1 – Phase 4)

Eksekusi dibagi menjadi **4 Fase** dan **11 Task** berurutan mulai dari **Phase 1 / Task 1**:

```text
Phase 1: Must Fix Keamanan, Data & Crash Navigasi (Tasks 1–4)
   ├── Task 1: Fix useTableQuery.js Back/Forward crash + duplicate unmount (#1, #11)
   ├── Task 2: Batas max, decimal:0,2 & agregat SPPD Assignment (#2)
   ├── Task 3: Guard lintas unit SPPD saat create & update kuitansi (#3)
   └── Task 4: Guard null-safe isKelurahanScoped di SettlementService (#4)
   └── [Checkpoint 1: Pint + Targeted Backend Tests + npm run build]
          │
          ├──────────────────────────────────────────────────────────┐
          ▼                                                          ▼
Phase 2: Tooling Test Frontend & Hygiene Backend (Tasks 5–8)    Phase 4: Konsistensi Frontend (Task 11)
   ├── Task 5: Setup Vitest + happy-dom & test composables (#5)     └── Task 11: Gunakan receiptService.js
   ├── Task 6: Hapus override ensureVerifierSkpd lokal (#6)              secara konsisten (#12)
   ├── Task 7: Hapus menyeluruh MENUNGGU_LURAH + migrasi (#7)
   └── Task 8: Hapus macro mati paginateFromRequest (#8)
   └── [Checkpoint 2: Pint + Full Relevant Tests + npm run test:js]
          │
          ▼
Phase 3: Sentralisasi & Refactor Service Inti (Tasks 9–10B)
   ├── Task 9: Sentralisasi normalisasi kategori B.1–B.6 (#9)
   ├── Task 10A: Ekstrak TaxSettlementService dari ReceiptService (#10)
   └── Task 10B: Ekstrak BundleDocumentService dari SettlementService (#10)
   └── [Checkpoint 3 (Final): Pint + Full PHPUnit + npm run test:js + npm run build]
```

**Catatan paralelisme:**
- Tasks 1, 2, 3, dan 4 saling independen dan dapat dikerjakan paralel atau berurutan.
- Task 5 harus selesai sesudah Task 1 agar test `useTableQuery` langsung memverifikasi perbaikan `popstate`.
- Task 9 harus selesai sebelum Task 10 agar `ReceiptService` sudah bersih sebelum diekstrak.
- **Task 10A & 10B** masing-masing dieksekusi dalam slice/commit terpisah; **Task 10B** dikerjakan setelah Task 4 agar guard `isKelurahanScoped()` langsung dipindahkan ke satu helper bersama di `BundleDocumentService`.
- Task 11 bergantung pada Task 7 agar perubahan di `ReceiptDetailDrawer.vue` dan `Receipts/Index.vue` tidak bentrok.

---

## 3. Daftar Task Ringkas

### Phase 1: Must Fix Keamanan, Data & Crash Navigasi
- [ ] **Task 1:** Perbaiki crash `popstate`, timer basi, dan duplikasi `onBeforeUnmount` di `useTableQuery.js` *(Temuan #1, #11)*
- [ ] **Task 2:** Tambahkan batas `max`, presisi `decimal:0,2`, dan cek agregat nominal pada SPPD Assignment *(Temuan #2)*
- [ ] **Task 3:** Perketat guard rekening lintas unit SPPD pada `updateReceipt()` dan `createDraft()` *(Temuan #3)*
- [ ] **Task 4:** Blokir BPP Kelurahan mengubah bundel non-`LPJ_BPP` dengan guard null-safe *(Temuan #4)*

### Checkpoint 1: Phase 1
- [ ] Pint, test regresi Tasks 2–4, dan `npm run build` lulus

### Phase 2: Tooling Test Frontend & Pembersihan Kode Mati
- [ ] **Task 5:** Pasang Vitest + `happy-dom` dan buat unit test `useTableQuery`, `useLatestRequest`, `apiError` *(Temuan #5)*
- [ ] **Task 6:** Hapus method duplikat `ensureVerifierSkpd()` di `MasterComplianceApiController` *(Temuan #6)*
- [ ] **Task 7:** Hapus menyeluruh `MENUNGGU_LURAH` (migrasi, backend, frontend, dan test) *(Temuan #7)*
- [ ] **Task 8:** Hapus macro mati `paginateFromRequest` dan `PaginationMacroTest.php` *(Temuan #8)*

### Checkpoint 2: Phase 2
- [ ] Pint, test regresi Tasks 6–8, dan `npm run test:js` lulus

### Phase 3: Sentralisasi & Refactor Service Inti
- [ ] **Task 9:** Sentralisasi normalisasi kategori belanja `B.1`–`B.6` dengan guard input kosong *(Temuan #9)*
- [ ] **Task 10A:** Ekstrak `TaxSettlementService` dari `ReceiptService` *(Temuan #10)*
- [ ] **Task 10B:** Ekstrak `BundleDocumentService` dari `SettlementService` *(Temuan #10)*

### Phase 4: Konsistensi Frontend & Verifikasi Akhir
- [ ] **Task 11:** Konsistenkan penggunaan `receiptService.js` di `ReceiptDetailDrawer.vue`, `Receipts/Edit.vue`, dan `Receipts/Index.vue` *(Temuan #12)*

### Checkpoint 3: Final
- [ ] `./vendor/bin/pint --test` lulus (0 error)
- [ ] `php artisan test` lulus (`0 failed`)
- [ ] `npm run test:js` lulus
- [ ] `npm run build` lulus

---

## 4. Risiko & Mitigasi

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Kategori belanja kosong/null berubah menjadi `B.1`/`B1_ATK` saat sentralisasi (#9) | Tinggi (kesalahan pajak/checklist) | Tambahkan guard eksplisit untuk input kosong/null di tiap pemanggil dan tulis unit test yang memastikan 0% pajak & error `InvalidArgumentException` tetap terjadi |
| Pemindahan rekening non-SPPD Kelurahan ke SPPD Kecamatan lolos saat edit (#3) | Tinggi (merusak integritas unit & test eksisting) | Wajibkan cek `$sppdService->isSppdRekening($kuitansi->rekening)` sekaligus tipe unit asal `KELURAHAN` dan tujuan `KECAMATAN` SPPD; petakan error ke `INVALID_REKENING_CROSS_UNIT` |
| Baris historis `MENUNGGU_LURAH` tersangkut tanpa status handler (#7) | Sedang | Sertakan migrasi data idempoten ke `MENUNGGU_VERIFIKASI` mengikuti pola `2026_12_10_000002_migrate_legacy_terverifikasi_status.php` |
| Mengubah pesan error 403 di 5 endpoint `MasterComplianceApiController` (#6) | Rendah–Sedang | Teruskan pesan error eksisting sebagai argumen kedua trait `AuthorizesVerifierSkpd` pada kelima endpoint tersebut |
| Duplikasi guard unit antara `SettlementService` dan `BundleDocumentService` (#10) | Sedang | Tempatkan guard tunggal (`assertCanAccessUnitBundle`, `assertCanMutateUnitBundle`) di `BundleDocumentService` dan injeksikan secara nullable ke `SettlementService` |
| `vitest.config.js` gagal resolve alias `@` (#5) | Rendah | Definisikan `resolve.alias['@']` eksplisit ke `resources/js` dan `@vitejs/plugin-vue` |

---

## 5. Open Questions

Tidak ada open question yang memblokir — seluruh keputusan desain sudah disetujui sebelum penulisan rencana ini.
