# Rencana Eksekusi: Remediasi Temuan Code Review Tasks 1–12 (`fordigis-app`)

**Spec Referensi:** [post-audit-review-remediation-spec.md](file:///Users/muhammadabyankamal/proyek/fordigis/docs/specs/post-audit-review-remediation-spec.md)  
**Checklist Task:** [todo.md](file:///Users/muhammadabyankamal/proyek/fordigis/tasks/todo.md)  
**Environment:** Backend & PHPUnit via container `fordigis-app-sitaliti.app-1` (`pgsql`), validasi Compose & build frontend (`npm run build`) di host macOS.

---

## 1. Peta Fase & Ketergantungan (Phase 1 – Phase 3)

Eksekusi dibagi menjadi **3 Fase** dan **5 Task** berurutan mulai dari **Phase 1 / Task 1**, dengan paralelisme aman antara Fase 1, Fase 2, dan Task 4 di Fase 3:

```text
Phase 1: Infra & Keamanan Deployment Produksi (Task 1)
   │  [Must fix #1, #2 — independen]
   ├── [Checkpoint 1: docker compose -f docker-compose.prod.yml config -q]
   │
   ├───────────────────────────────────────────────────────────┐
   ▼                                                           ▼
Phase 2: Test Regresi, Security Guard SPPD & Query (Tasks 2–3) Phase 3: Race Guard & UX Frontend (Tasks 4–5)
   │  [Task 2 (#3, #4) lalu Task 3 (#7, #8)]                   │  [Task 4 (#5) lalu Task 5 (#6, #9 + Final Verify)]
   ├── [Checkpoint 2: Pint + Targeted SPPD/Audit/SLA Tests]    │
   │                                                           │
   └─────────────────────────────┬─────────────────────────────┘
                                 ▼
               Checkpoint 3 (Final): Pint + Full PHPUnit + npm run build
```

---

## 2. Detail Desain & Risiko per Fase

### Phase 1: Infra & Keamanan Deployment Produksi (Task 1)
- **Fokus:** Mencegah hilangnya akses lampiran/foto upload lama saat deploy produksi serta mencegah `.env` dan artefak host ikut masuk ke image Docker.
- **Urutan:**
  - **Task 1 (`#1`, `#2`):** Ubah volume `fordigis-storage:/var/www/html/storage/app` menjadi bind mount `./storage/app:/var/www/html/storage/app` di `fordigis-app/docker-compose.prod.yml` dan buat `fordigis-app/.dockerignore`.
- **Risiko & Mitigasi:** Pastikan path bind mount `./storage/app` konsisten di `fordigis.app`, `fordigis.scheduler`, dan `fordigis.queue`, `chown -R` pada `storage/app` hanya dijalankan bila UID belum `33` agar tidak memicu boot timeout, dan `.dockerignore` mengecualikan `bootstrap/cache/*.php` sambil mempertahankan `.env.production.example`.

### Phase 2: Keandalan Test, Security Guard SPPD & Query Backend (Tasks 2–3)
- **Fokus:** Memastikan test regresi memverifikasi guard yang tepat, menghilangkan duplikasi pemeriksaan akses SPPD, dan menyederhanakan query tanggal & SLA.
- **Urutan:**
  - **Task 2 (`#3`, `#4`):** Perketat asersi `error.code`/pesan di `RemediationRegressionTest.php`, ekstrak `SppdScheduleService::sanitizeExcludeKuitansiId()`, dan ekstrak `assertNoForeignUnitPegawai()` di `SppdAssignmentApiController.php`.
  - **Task 3 (`#7`, `#8`):** Hapus cabang `whereDate` non-`pgsql` di `ReceiptQueryService`, `RekapBelanjaOperasiReportService`, `SppdReportService`, dan `SppdScheduleService`, dan ubah deduplikasi SLA di `CheckSlaBreachCommand` ke query JSON `metadata->tenggat_sla`.
- **Risiko & Mitigasi:** Periksa kembali seluruh test laporan & ekspor (`ReceiptApiTest`, `SppdScheduleConflictTest`, `RemediationRegressionTest`) setelah mengubah cabang query tanggal dan helper SPPD.

### Phase 3: Konsolidasi Race Guard, UX Frontend & Verifikasi Akhir (Tasks 4–5)
- **Fokus:** Menghapus duplikasi counter `++reqSeq`/`++requestId` di frontend lewat satu composable shared, merapikan UX paginasi/modal, dan menjalankan verifikasi penuh.
- **Urutan:**
  - **Task 4 (`#5`):** Buat `useLatestRequest.js` dan migrasikan 14 file JS/Vue (termasuk `useTableQuery.js` dan `useReceiptForm.js`) yang menggunakan guard sequence manual.
  - **Task 5 (`#6`, `#9` + Verifikasi Akhir):** Sembunyikan selector `Baris:` di `GovPagination.vue` bila `perPageOptions.length <= 1` dan dukung `hideOnSinglePage`, rapikan penerusan objek paginator di `Pegawai/Index.vue`, `Sppd/Index.vue`, dan `Budget/Manage.vue`, tambahkan snapshot `isFormDirty` + `:closeable="!isFormDirty && !saving"` + `:disabled="saving"` pada tombol `Batal` di modal `Pegawai/Index.vue`, lalu jalankan verifikasi akhir penuh (`pint --test`, `php artisan test --compact`, `npm run build`).
- **Risiko & Mitigasi:** Pastikan di `RAKSelectorModal.vue`, `Users/Index.vue`, `RekapBelanjaOperasi/Index.vue`, `MasterRekapBelanjaOperasi/Index.vue`, dan `Budget/Manage.vue` yang memiliki >1 loader independen masing-masing membuat instance `useLatestRequest()` terpisah agar tidak saling membatalkan.
