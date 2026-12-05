# Akun Auditor Inspektorat (`INSPEKTORAT`)

## Problem Statement
How Might We memberi Auditor Inspektorat akses **SKPD-wide read-only** untuk memeriksa seluruh kuitansi, lampiran bukti, dan lembar kendali di Kecamatan maupun seluruh Kelurahan tanpa membuka celah mutasi data atau menambah beban pemeliharaan RBAC?

## Recommended Direction
Tambahkan role `INSPEKTORAT` yang mewarisi pola `isReadOnlyRole()` dan `isSkpdWide()` pada `App\Models\User` (sejajar dengan `KPA` dari sisi cakupan baca SKPD-wide, namun murni read-only tanpa hak approval atau mutasi apa pun). Pendekatan ini memanfaatkan guard `is_read_only` yang sudah ada di backend (`isReadOnlyRole()`) maupun frontend Vue tanpa perlu membuat tabel permission baru.

## Key Assumptions
- Auditor Inspektorat membutuhkan visibilitas lintas seluruh unit kerja (Kecamatan + seluruh Kelurahan) dalam SKPD.
- Akun `INSPEKTORAT` dipetakan ke unit kerja bertipe `KECAMATAN` (induk SKPD) agar `isKelurahanScoped()` tetap `false` dan Dashboard menampilkan ringkasan SKPD-wide.
- Auditor Inspektorat tidak melakukan input, verifikasi, pengesahan PPK, pencatatan SP2D, ataupun pencatatan temuan di dalam aplikasi.
- Audit trail tetap membedakan `KPA` (Camat) dan `INSPEKTORAT` (Auditor Eksternal) melalui kolom `role`.
- Kolom `users.role` bertipe `string(50)` tanpa `CHECK` constraint, sehingga tidak memerlukan migrasi database baru.

## MVP Scope
- **Backend (`app/Models/User.php`, `app/Http/Controllers/Api/UserManagementApiController.php`):**
  - Daftarkan role `INSPEKTORAT` sebagai role valid pada `UserManagementApiController` dan `validateRoleUnitCompatibility()` (dipasangkan ke unit `KECAMATAN`).
  - `isReadOnlyRole()` → `true` untuk `INSPEKTORAT`.
  - `isSkpdWide()` → `true` untuk `INSPEKTORAT`.
  - Daftarkan `'INSPEKTORAT'` pada `User::defaultRolePermissions()` dengan permission baca (`kuitansi.view`, `budget.view`, dan opsional `bundle.view` bila bundel SPP perlu dilihat).
  - Akses baca ke: Dashboard ringkasan, Daftar & Detail Kuitansi, Preview/Download Lampiran Bukti, dan Cetak/Unduh Lembar Kendali (`control-sheet`).
  - Pastikan seluruh endpoint write/approval (`receipts` mutasi, `verification`, `bundles` mutasi/approve/reject/sp2d, `budget`, `users`, `master`, `sppd-assignments`) menolak `INSPEKTORAT` dengan HTTP `403`.
- **Frontend (`resources/js/Layouts/GovAppLayout.vue`, `resources/js/Pages/Users/Index.vue`):**
  - Tambahkan `'INSPEKTORAT'` pada allowlist `roles` item navigasi yang relevan dan `roleDisplayName` di `GovAppLayout.vue` agar sidebar tidak kosong.
  - Manfaatkan flag `is_read_only` (`auth.user.is_read_only`) agar tombol aksi mutasi otomatis tersembunyi.
  - Tambahkan opsi & label `Auditor Inspektorat` pada halaman manajemen pengguna (`Users/Index.vue`).

## Not Doing
- Fitur pencatatan temuan audit atau status tindak lanjut di dalam aplikasi.
- Akses mutasi atau persetujuan dokumen dalam bentuk apa pun.
