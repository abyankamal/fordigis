# Spec: Alur Verifikasi BP (Strict Gate + Self-Approval Guard + Auto-Check) — V2

> Sumber ide: [bp-verification-flow.md](file:///Users/muhammadabyankamal/proyek/fordigis/docs/ideas/bp-verification-flow.md)

## Objective
Mengubah alur pengajuan kuitansi oleh **BP (Bendahara Pengeluaran)** agar **tidak lagi otomatis berstatus `LOLOS_VERIFIKASI`**, melainkan wajib masuk ke antrean **`MENUNGGU_VERIFIKASI`** (*Strict Gate*), disertai **self-approval guard** universal di `VerificationService::processAction()` untuk mencegah pembuat kuitansi (termasuk `BP`, `VERIFIKATOR`, dan `SEKMAT`) memverifikasi kuitansinya sendiri. Hak `BP` untuk memverifikasi kuitansi `BPP` Kelurahan tetap dipertahankan agar tidak terjadi *bottleneck* di tingkat kecamatan/kelurahan.

## Keputusan Desain yang Sudah Ditetapkan
1. **Rute Submit BP:** Saat `BP` melakukan submit (`DRAFT` / `REVISI_MAYOR`), status langsung menuju **`MENUNGGU_VERIFIKASI`** (sama seperti `PPTK_KEC`), bukan `MENUNGGU_PPTK`.
2. **Hak Verifikasi BP:** `BP` **tetap memiliki** `canVerifyReceipt()` (`true`) dan permission `verification.*` untuk memverifikasi kuitansi `BPP` Kelurahan, namun **tidak lagi memiliki** `canAutoFinalizeReceipt()` (`false`).
3. **Self-Approval Guard Universal:** Di `VerificationService::processAction()`, setiap aktor (termasuk `BP`, `VERIFIKATOR`, `SEKMAT`) **dilarang** memproses verifikasi kuitansi yang `user_id`-nya sama dengan `$verifierUserId`.
4. **Pemisahan Gate Per-Kuitansi vs Gate Bundel PPK:**
   - **Gate Per-Kuitansi (`VerificationService`):** Memeriksa kelengkapan bukti, pajak, dan kesesuaian transaksi per kuitansi sebelum masuk bundel.
   - **Gate Bundel PPK (`SettlementService::approveByPpk`):** Memeriksa kelengkapan dan kepatuhan gabungan SPJ di tingkat bundel sebelum pencairan.

## Current State & Perubahan yang Diperlukan

### 1. `fordigis-app/app/Models/User.php`
- `canAutoFinalizeReceipt()`: Ubah dari `$this->role === 'BP' || $this->isVerifierSkpdRole()` menjadi `$this->isVerifierSkpdRole()`.
- `canVerifyReceipt()`: Tetap `$this->role === 'BP' || $this->isVerifierSkpdRole()`.
- `defaultRolePermissions()`: Tidak perlu mencabut `verification.*` dari `BP` (sehingga tidak memerlukan migrasi permission untuk akun `BP` yang sudah ada di produksi).

### 2. `fordigis-app/app/Services/ReceiptWorkflowService.php`
- Di `submitToPptk()`:
  - Ubah kondisi `$isDirectToVerification = in_array($actor?->role, ['PPTK_KEC', 'BP'], true);` agar `BP` masuk ke `MENUNGGU_VERIFIKASI` (`SUBMITTED_TO_VERIFICATION`), bukan `MENUNGGU_PPTK`.
  - **Auto-Check Pra-Submit:**
    - *Sudah ada:* `lampiran()->count() > 0`, `sppdService->validateReadyForSubmission($kuitansi)`, dan `budgetService->reserveBudget(...)` (pagu dikunci saat submit).
    - *Tambahan baru:* Validasi konsistensi nominal & pajak sebelum `reserveBudget()`: `nominal_bruto > 0`, `total_pajak >= 0`, dan `total_pajak <= nominal_bruto` (atau `nominal_neto >= 0`). Jika tidak valid, lempar `InvalidArgumentException`.

### 3. `fordigis-app/app/Services/VerificationService.php`
- Di `processAction()`:
  - Tambahkan **Self-Approval Guard** sebelum switch action:
    ```php
    if ((string) $kuitansi->user_id === (string) $verifierUserId) {
        throw new InvalidArgumentException('Pembuat kuitansi tidak diperbolehkan memverifikasi kuitansinya sendiri.');
    }
    ```
- Di `getQueue()`:
  - Kuitansi `BP` berstatus `MENUNGGU_VERIFIKASI` otomatis muncul di antrean `VERIFIKATOR` / `SEKMAT` (karena filter default sudah mencakup `MENUNGGU_VERIFIKASI` dan `isSkpdWide()`).

### 4. Frontend (`Create.vue`, `Edit.vue`, `ReceiptDetailDrawer.vue`)
- Sudah reaktif terhadap `auth.user.can_auto_finalize_receipt`. Karena `canAutoFinalizeReceipt()` untuk `BP` menjadi `false`, tombol otomatis berubah menjadi `Simpan & Ajukan Verifikasi` / `Ajukan Verifikasi`.

## Dampak Data Lama & Daftar Tes
- **Data Lama:** Kuitansi `BP` yang sudah berstatus `LOLOS_VERIFIKASI` sebelum perubahan ini tetap dipertahankan (tidak di-rollback otomatis).
- **Tes yang Perlu Ditambah / Diperbarui:**
  - `tests/Feature/Security/KelurahanDomainFoundationTest.php` — Pastikan assertion untuk `BP` mencerminkan `canAutoFinalizeReceipt() === false` dan `canVerifyReceipt() === true`.
  - `tests/Feature/Security/RbacNoOperatorWorkflowTest.php` — Perbarui ekspektasi jika ada skenario submit `BP` yang sebelumnya mengharapkan `LOLOS_VERIFIKASI`.
  - `tests/Feature/Settlement/SettlementBundlingTest.php` — Pastikan kuitansi `BP` diverifikasi oleh `VERIFIKATOR`/`SEKMAT` sebelum dibundel (atau sesuaikan setup test).
  - **Test Baru:**
    - Submit `BP` → status `MENUNGGU_VERIFIKASI`, `qr_token === null`, audit log `SUBMITTED_TO_VERIFICATION`.
    - Self-approval guard: `BP`, `VERIFIKATOR`, dan `SEKMAT` gagal memverifikasi kuitansi miliknya sendiri.
    - Auto-check pra-submit: gagal jika `total_pajak < 0` atau `total_pajak > nominal_bruto`.

## Commands
Jalankan dari direktori `fordigis-app/`:
- Build frontend: `npm run build`
- Test penuh: `php artisan test`
- Test spesifik: `php artisan test tests/Feature/Security/KelurahanDomainFoundationTest.php`

## Acceptance Criteria
1. `$bpUser->canAutoFinalizeReceipt()` bernilai `false`, sedangkan `$bpUser->canVerifyReceipt()` bernilai `true`.
2. Saat `BP` submit kuitansi (`DRAFT` atau `REVISI_MAYOR`), status berubah menjadi `MENUNGGU_VERIFIKASI`, `qr_token` tetap `null`, pagu terkunci, dan audit trail mencatat `SUBMITTED_TO_VERIFICATION`.
3. `VerificationService::processAction()` menolak verifikasi jika `$kuitansi->user_id === $verifierUserId` untuk **semua** role (`BP`, `VERIFIKATOR`, `SEKMAT`).
4. Auto-check pra-submit menolak kuitansi jika `nominal_bruto <= 0`, `total_pajak < 0`, atau `total_pajak > nominal_bruto` (selain cek lampiran, SPPD, dan pagu yang sudah ada).
5. `php artisan test` dan `npm run build` lulus tanpa error.
