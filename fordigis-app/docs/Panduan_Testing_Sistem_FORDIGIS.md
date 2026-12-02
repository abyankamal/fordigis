# Panduan Pengujian Lengkap (End-to-End QA & UAT Guide)
## Sistem FORDIGIS (SI-TALITI v2.0) — Kecamatan Tarogong Kidul & 5 Kelurahan

**Versi Dokumen:** 2.0 (Edisi Pengujian Menyeluruh)  
**Target Pembaca:** Rekan Penguji (QA Tester), Tim Teknis, & Pendamping UAT  
**Lokus Sistem:** Kecamatan Tarogong Kidul & 5 Kelurahan (Pataruman, Sukagalih, Jayawaras, Sukakarya, Sukajaya)

---

## Mengapa Sistem Ini Dibangun Begini? (Konteks & Keputusan Arsitektur)

Sebelum mulai menguji klik demi klik, penting memahami **mengapa** sistem ini memiliki aturan yang ketat (mengacu pada *Architecture Decision Records / ADR* di `docs/decisions/`):

1. **Zero-Drift Tax Engine (`ADR-001`):** Perhitungan DPP, PPN 11%, PBJT Makan-Minum 10%, PPh 21/22/23, dan Bea Meterai Rp10.000 dihitung terpusat oleh mesin pajak agar tidak ada selisih Rp1 pun antara form input dan cetakan SPJ. PPN 11% dan PBJT 10% **dilarang aktif bersamaan** pada satu transaksi.
2. **Kunci Pagu Kas Akumulatif & Anti-Tarik Masa Depan (`ADR-002`):** Sisa anggaran bulan berjalan otomatis ditambah sisa *carry-over* bulan-bulan sebelumnya, namun **tidak boleh menarik jatah anggaran bulan depan** yang belum jatuh tempo. Saat kuitansi disubmit, pagu langsung dikunci (*reserved*).
3. **Deteksi Nota Kembar Instan SHA-256 (`ADR-003`):** Setiap file bukti/lampiran yang diunggah langsung dihitung sidik jari digitalnya (*SHA-256 hash*). Jika file yang persis sama diunggah ke kuitansi lain yang masih aktif, sistem langsung menolak saat itu juga.
4. **Anti-Klaim Ganda pada Bundel SPJ (`ADR-004`):** Satu kuitansi yang sudah lolos verifikasi hanya bisa masuk ke **1 bundel SPJ aktif** (SPP-GU/TU/LS atau LPJ-BPP). Jika dikeluarkan (*unbundle*), barulah kuitansi bisa dimasukkan ke bundel lain.
5. **Verifikasi Publik QR Code & Sensor Privasi (`ADR-005`):** Lembar Kendali yang dicetak memiliki QR Code yang bisa dipindai siapa saja (auditor/publik) tanpa login, tetapi data sensitif rekanan seperti NPWP lengkap otomatis disensor (*masked*).
6. **Jejak Audit Permanen & SLA 2 Hari Kerja (`ADR-007` & `ADR-008`):** Seluruh riwayat pengajuan, penarikan (*recall*), revisi minor/mayor, dan persetujuan tercatat permanen di *Timeline Audit*. Revisi Minor memicu tenggat perbaikan SLA 2 hari kerja tanpa melepas kunci pagu, sedangkan Revisi Mayor melepas kunci pagu kembali ke kas.

---

## Bagian 1: Persiapan Lingkungan & Daftar Akun Uji Coba

### 1.1 Cara Mengakses Aplikasi
1. Buka browser modern (disarankan **Google Chrome** atau **Microsoft Edge**).
2. Akses alamat lokal/server pengujian:
   - Default Docker / Lokal: `http://127.0.0.1:8088` atau `http://localhost:8088` (sesuaikan dengan URL server yang diberikan rekan developer).
3. Apabila menguji dari lingkungan lokal yang baru di-reset, jalankan perintah seeder berikut melalui terminal Docker/PHP agar seluruh akun dan pagu RAK tersedia:
   ```bash
   php artisan migrate:fresh --seed
   php artisan db:seed --class=BppAndKasubbagUserSeeder
   php artisan db:seed --class=KelurahanAnggaranSeeder
   ```

> **Tips Pengujian Multi-Role Cepat:** Buka **2 atau 3 jendela browser berbeda** (misalnya: Jendela Normal untuk **BPP Kelurahan**, Jendela *Incognito/Private* untuk **Kasubag Keuangan / Verifikator**, dan Profil Chrome lain untuk **BP Kecamatan**) supaya Anda tidak perlu bolak-balik Keluar-Masuk saat menguji alur berantai.

### 1.2 Daftar Akun Uji Coba Resmi (Password Default Lokal: `password`)

Pada halaman masuk, sistem menggunakan **Username** (bukan email) dan **Kata Sandi**.

| Tingkat / Unit | Peran (Role) | Username | Kata Sandi | Hak Akses Utama yang Diuji |
|---|---|---|---|---|
| **Kecamatan** | **Kasubag Keuangan (PPK / Verifikator)** | `kasubag.keuangan` *(atau `ppk`)* | `password` | **Akses Penuh Lintas Unit:** Verifikasi kuitansi, Setujui PPK Bundel, Input lintas unit (auto-lolos), Kelola User & PPTK, Master Rekap, Pengaturan Kepatuhan, RAK & Pegawai. |
| **Kecamatan** | **Bendahara Pengeluaran (BP)** | `bp` | `password` | Input kuitansi Kecamatan (auto-lolos), Verifikasi kuitansi BPP, Buat Bundel `SPP_GU`/`TU`/`LS`, Catat Nomor SP2D SIPD-RI, Setor NTPN Pajak, Kelola RAK & Pegawai. |
| **Kecamatan** | **PPTK Kecamatan** | `pptk` | `password` | Input kuitansi subkegiatan Kecamatan, lihat antrean verifikasi & laporan. |
| **Kecamatan** | **Camat (KPA)** | `camat` | `password` | **Monitoring Read-Only SKPD:** Pantau seluruh dashboard, kuitansi, bundel, laporan SPPD & Rekap Operasi tanpa tombol ubah/hapus. |
| **Kecamatan** | **Sekretaris Camat (Sekmat)** | `sekmat` | `password` | **Monitoring Read-Only SKPD:** Sama seperti Camat (tidak bisa tambah/ubah data). |
| **Kel. Pataruman** | **BPP Kelurahan** | `bpp.pataruman` | `password` | Operasional utama Kelurahan: Input kuitansi, Submit ke Verifikasi, Recall, Perbaikan Revisi, Setor NTPN, Buat Bundel `LPJ_BPP`, Kelola RAK & Pegawai Kelurahan. |
| **Kel. Pataruman** | **PPTK Sarpras Kelurahan** | `pptk.sarpras.pataruman` | `password` | Khusus subkegiatan Sarpras (`7.01.03.2.02.0002`) di Kel. Pataruman + SPPD. |
| **Kel. Pataruman** | **PPTK Pemberdayaan** | `pptk.pemberdayaan.pataruman` | `password` | Khusus subkegiatan Pemberdayaan (`7.01.03.2.02.0003`) di Kel. Pataruman + SPPD. |
| **Kel. Pataruman** | **Lurah** | `lurah.pataruman` | `password` | **Monitoring Read-Only Kelurahan:** Hanya bisa melihat data Kelurahan Pataruman, tidak bisa melihat kelurahan lain atau mengubah data. |
| **4 Kelurahan Lain** | **BPP / PPTK / Lurah** | `bpp.sukagalih`, `bpp.jayawaras`, `bpp.sukakarya`, `bpp.sukajaya` *(juga `lurah.<nama>`)* | `password` | Pengujian isolasi data antar-kelurahan (data Kelurahan A tidak boleh bocor ke Kelurahan B). |

---

## Bagian 2: Peta Alur Kerja Utama (End-to-End Big Picture)

Secara garis besar, siklus hidup dokumen di FORDIGIS berjalan melalui **5 tahap berurutan**:

1. **Tahap Pra-SPJ (Khusus Perjalanan Dinas / SPPD):** Buat Penugasan SPPD -> Cek Bentrok Jadwal -> Cetak PDF Surat Tugas & SPD (F4) -> Konversi jadi Draft Kuitansi.
2. **Tahap Tier 1 — Input & Penguncian Pagu Kuitansi:** Pilih Rekening & Bulan RAK -> Isi Rincian Barang -> Mesin Pajak menghitung otomatis -> Unggah Bukti PDF/Foto -> Klik **Ajukan** (Pagu terkunci).
   - *Jalur BPP Kelurahan / PPTK:* Status menjadi `MENUNGGU_VERIFIKASI` (masuk antrean Verifikator/BP).
   - *Jalur Cepat BP Kecamatan / Kasubag Keuangan:* Status langsung `LOLOS_VERIFIKASI` dan QR Token langsung terbit.
3. **Tahap Pemeriksaan (Workspace Verifikasi Split-Screen):** Verifikator (`kasubag.keuangan` atau `bp`) memeriksa PDF di layar kiri vs Checklist B.1–B.6 di layar kanan -> Putuskan **Lolos Verifikasi**, **Revisi Minor** (SLA 2 hari, pagu tetap terkunci), atau **Revisi Mayor** (pagu dilepas).
4. **Tahap Output Tier 1 — Lembar Kendali & QR Publik:** Kuitansi `LOLOS_VERIFIKASI` menerbitkan **Lembar Kendali PDF** ber-QR Code -> Scan QR membuka halaman validasi publik tanpa login.
5. **Tahap Tier 2 — Settlement Bundel SPJ & SP2D:** Kuitansi yang sudah lolos dikumpulkan ke **Bundel SPJ** (`LPJ_BPP` untuk Kelurahan, `SPP_GU/TU/LS` untuk Kecamatan) -> Input **Kode Billing & NTPN Pajak** -> Unggah Dokumen Bundel -> **Ajukan ke PPK** -> **PPK (`kasubag.keuangan`) Setujui Bagian A** -> **BP (`bp`) Catat Nomor SP2D SIPD-RI** (Pagu terkunci resmi berubah menjadi **Realisasi Definitif**).

---

## Bagian 3: Skenario Pengujian Mendetail Per Modul

Gunakan kotak centang `[ ]` pada setiap skenario di bawah ini sebagai lembar kerja pemeriksaan (*Test Checklist*).

---

### MODUL 1: Autentikasi, Profil & Pembatasan Hak Akses (RBAC)

#### TC-1.1: Login Valid, Pesan Error Login, & Logout
- **Akun Uji:** `bpp.pataruman`
- **Langkah Pengujian:**
  1. Buka halaman `/login`. Masukkan username `bpp.pataruman` dan password salah `salah123`, klik **Masuk**.
  2. Masukkan username `bpp.pataruman` dan password benar `password`, klik **Masuk**.
  3. Klik nama pengguna di pojok kanan atas untuk membuka **Pengaturan Profil** (`/profile`), ubah nama tampilan atau kata sandi (kembalikan ke semula setelah tes).
  4. Klik tombol **Keluar** di pojok kanan atas.
- **Hasil yang Diharapkan:**
  - [ ] Password salah ditolak dengan pesan peringatan merah yang jelas.
  - [ ] Login benar mengarahkan ke **Dashboard Anggaran** dengan identitas header menunjukkan `Kelurahan Pataruman • Kec. Tarogong Kidul`.
  - [ ] Perubahan profil tersimpan dengan notifikasi sukses, dan tombol **Keluar** mengakhiri sesi (akses kembali ke `/dashboard` otomatis mental ke `/login`).

#### TC-1.2: Isolasi Menu & Data Antar-Role (Kecamatan vs Kelurahan vs Monitoring)
- **Langkah Pengujian:**
  1. Login sebagai `lurah.pataruman` (Role Monitoring Kelurahan). Perhatikan menu di sidebar kiri. Coba ketik manual URL `/receipts/create` dan `/users` di address bar browser.
  2. Login sebagai `bpp.pataruman`, catat kuitansi/data yang tampil, lalu keluar dan login sebagai `bpp.sukagalih`.
  3. Login sebagai `camat` (Role Monitoring SKPD). Buka menu **Daftar Kuitansi** dan **Bundel SPP**.
- **Hasil yang Diharapkan:**
  - [ ] Akun `lurah.pataruman` **tidak** melihat menu *Input Kuitansi*, *Workspace Verifikasi*, maupun *Tata Kelola & Master*. Akses paksa URL `/receipts/create` atau `/users` ditolak (`403 Forbidden`).
  - [ ] `bpp.sukagalih` sama sekali tidak bisa melihat kuitansi atau bundel milik Kelurahan Pataruman.
  - [ ] Akun `camat` dan `sekmat` dapat memantau seluruh 6 unit kerja (Kecamatan + 5 Kelurahan), tetapi **tidak memiliki tombol Tambah, Edit, Hapus, maupun Setujui**.

---

### MODUL 2: Dashboard Anggaran & Tata Kelola RAK

#### TC-2.1: Pemeriksaan Dashboard Anggaran & Filter Unit Kerja
- **Akun Uji:** `kasubag.keuangan` (SKPD-Wide) dan `bpp.pataruman` (Unit Kelurahan)
- **Langkah Pengujian:**
  1. Login sebagai `kasubag.keuangan`, buka menu **Dashboard Anggaran**.
  2. Amati kartu ringkasan Pagu Tahunan, Pagu Terkunci, Realisasi Definitif, dan Sisa Anggaran.
  3. Gunakan filter Unit Kerja untuk memilih `Kecamatan Tarogong Kidul` lalu ganti ke `Kelurahan Pataruman`.
- **Hasil yang Diharapkan:**
  - [ ] Angka ringkasan dan grafik/daftar serapan berubah dinamis sesuai unit yang dipilih tanpa *error*.
  - [ ] Saat login sebagai `bpp.pataruman`, dashboard otomatis terkunci hanya menampilkan angka anggaran Kelurahan Pataruman.

#### TC-2.2: Kelola Anggaran / Kode Rekening & Alokasi 12 Bulan (RAK)
- **Akun Uji:** `kasubag.keuangan` atau `bpp.pataruman`
- **Langkah Pengujian:**
  1. Buka menu **Tata Kelola & Master -> Kelola Anggaran (RAK)** (`/budget-management`).
  2. Cari salah satu kode rekening menggunakan kotak pencarian (misal ketik `Alat Tulis` atau `5.1.02.01`).
  3. Klik tombol **Tambah Rekening** (atau **Edit Alokasi** pada salah satu rekening):
     - Pilih Unit Kerja, pilih Subkegiatan yang ada (atau mode *Subkegiatan Baru*), isi Kode Rekening, Nama Rekening, Kategori Belanja (misal `B.1`), dan isi alokasi kas pada bulan Januari s.d. Desember (misal masing-masing Rp 1.000.000).
     - Klik **Simpan**.
- **Hasil yang Diharapkan:**
  - [ ] Total Alokasi Tahunan dihitung otomatis dari penjumlahan 12 bulan.
  - [ ] Rekening baru / perubahan alokasi bulanan berhasil tersimpan dan langsung muncul saat memilih rekening di menu *Input Kuitansi*.
  - [ ] BPP Kelurahan hanya dapat menambah/mengubah rekening untuk kelurahannya sendiri.

---

### MODUL 3: Input Kuitansi, Kalkulator Pajak Otomatis & Kunci Pagu (Tier 1)

Modul ini menguji inti *Gatekeeper* finansial sistem pada menu **Operasional SPJ -> Input Kuitansi** (`/receipts/create`).

#### TC-3.1: Pemilih Rekening RAK & Kontrol Saldo Bulan Berjalan + Carry-Over
- **Akun Uji:** `bpp.pataruman`
- **Langkah Pengujian:**
  1. Klik menu **Input Kuitansi**. Modal **Pemilih Rekening & Bulan RAK** akan terbuka otomatis.
  2. Pilih Subkegiatan, pilih Rekening Belanja, dan pilih **Bulan Anggaran** (misal Bulan `6 - Juni`).
  3. Perhatikan informasi **Pagu Bulan Ini**, **Carry-Over Bulan Lalu**, **Terkunci**, dan **Sisa Dapat Digunakan**. Klik **Pilih Rekening**.
- **Hasil yang Diharapkan:**
  - [ ] Konteks anggaran tampil di bagian atas form kuitansi, nomor bukti terisi otomatis (dapat diedit), dan daftar **Checklist Dokumen Wajib** di bagian bawah menyesuaikan kategori rekening (`B.1` s/d `B.6`).

#### TC-3.2: Uji Presisi Mesin Pajak Otomatis & Peringatan SBM (6 Skenario Regulasi)
- **Akun Uji:** `bpp.pataruman` atau `bp`
- **Langkah Pengujian (cukup ubah item/kategori di form tanpa harus submit semua, amati panel *Estimasi Pajak*):**
  1. **Skenario B.1 (ATK/Barang) <= Rp 2.000.000:** Pilih rekening kategori `B.1`, masukkan 10 Rim Kertas @ Rp 60.000 (Total Rp 600.000).
  2. **Skenario Peringatan Batas Harga SBM (Soft-Warning):** Masih di `B.1`, ubah nama barang menjadi `Kertas HVS F4/A4 70gr` dengan harga satuan Rp 85.000 (melebihi standar SBM Rp 65.000/Rim).
  3. **Skenario B.1 > Rp 2.000.000 & > Rp 5.000.000:** Ubah volume menjadi 100 Rim @ Rp 60.000 (Total **Rp 6.000.000**).
     - Kosongkan kolom NPWP, catat nilai PPN & PPh 22.
     - Isi kolom NPWP (misal `01.234.567.8-443.000`), catat perubahan nilai PPh 22.
  4. **Skenario B.2 (Makan & Minum Rapat):** Ganti rekening ke kategori `B.2` (Makanan & Minuman Rapat), isi 50 Kotak @ Rp 45.000 (Total **Rp 2.250.000**).
  5. **Skenario B.3 (Honorarium Narasumber):** Ganti rekening ke kategori `B.3`, isi 2 OJ @ Rp 500.000. Ubah dropdown **Golongan ASN** bergantian antara `Golongan III`, `Golongan IV`, dan `Non-ASN`.
  6. **Skenario B.5 (Pemeliharaan/Jasa):** Ganti rekening ke kategori `B.5`, uji centang/hapus centang status **PKP** dan **NPWP**.
- **Hasil yang Diharapkan:**
  - [ ] **B.1 Rp 600.000:** Bebas PPN & PPh 22 (di bawah ambang Rp 2 juta), Netto = Bruto.
  - [ ] **SBM Warning:** Muncul peringatan kuning (*soft-warning*) bahwa harga melebihi batas standar SBM, namun form **tidak terblokir** (masih boleh disimpan jika memang diskresi riil).
  - [ ] **B.1 Rp 6.000.000:** Otomatis menghitung DPP (`100/111 x Bruto`), **PPN 11%**, **PPh 22** dari DPP (`1,5%` jika ber-NPWP, naik jadi `3%` jika tanpa NPWP), serta memunculkan **Bea Meterai Rp 10.000** karena transaksi > Rp 5 juta.
  - [ ] **B.2 Mamin:** Otomatis mengenakan **PBJT Mamin 10%** dan **PPN 11% otomatis Rp 0** (tidak pernah dipungut ganda).
  - [ ] **B.3 Honorarium:** PPh Pasal 21 berubah akurat (`5%` Golongan III, `15%` Golongan IV, `2,5%` Non-ASN).
  - [ ] Persamaan selalu seimbang: `Total Netto Diterima Rekanan = Total Bruto - Total Potongan Pajak` (Bea Meterai tercatat sebagai kewajiban dokumen tanpa merusak keseimbangan pajak potongan).

#### TC-3.3: Uji Blokir Overlimit Pagu & Blokir Penarikan Pagu Bulan Depan
- **Akun Uji:** `bpp.pataruman`
- **Langkah Pengujian:**
  1. Pada form Input Kuitansi, lihat angka **Sisa Pagu Tersedia** pada bulan yang dipilih (misal tersedia Rp 2.000.000).
  2. Masukkan harga barang sebesar **Rp 999.000.000** (jauh melampaui sisa pagu bulan berjalan, walaupun total setahun mungkin besar di bulan Desember).
  3. Unggah 1 file PDF dummy pada baris checklist, simpan dan klik **Ajukan**.
- **Hasil yang Diharapkan:**
  - [ ] Sistem menolak pengajuan dengan pesan error **`Pagu tidak mencukupi`** (*HTTP 422 PAGU_OVERLIMIT*). Anggaran bulan depan (misal Juli–Desember) terbukti tidak bisa dipakai mendahului jadwal kas bulan Juni.

#### TC-3.4: Uji Anti-Duplikasi Nota Seketika (SHA-256 Collision Detection)
- **Akun Uji:** `bpp.pataruman`
- **Langkah Pengujian:**
  1. Siapkan satu file PDF atau gambar JPG di komputer Anda (misal `nota_toko_asli.pdf`).
  2. Buat **Kuitansi Pertama** dengan nominal wajar (misal Rp 300.000), unggah `nota_toko_asli.pdf` pada bagian lampiran checklist, lalu klik **Simpan Draft** (atau **Ajukan**).
  3. Buka lagi menu **Input Kuitansi** untuk membuat **Kuitansi Kedua**. Unggah file `nota_toko_asli.pdf` **yang persis sama** (meskipun Anda mengganti nama filenya menjadi `nota_copy_baru.pdf`).
- **Hasil yang Diharapkan:**
  - [ ] Sistem **langsung menolak unggahan/penyimpanan** dengan peringatan duplikasi berkas (menyebutkan bahwa file dengan sidik jari digital yang sama sudah terpakai pada kuitansi lain).

#### TC-3.5: Simpan Draft, Hapus Draft, Pengajuan, & Self-Recall (Tarik Kembali)
- **Akun Uji:** `bpp.pataruman` (dan bandingkan dengan `bp`)
- **Langkah Pengujian:**
  1. Sebagai `bpp.pataruman`, buat kuitansi valid dengan file PDF baru, klik **Simpan sebagai Draft**. Buka **Daftar Kuitansi**, pastikan berstatus `DRAFT`.
  2. Buat 1 draft lain untuk percobaan hapus, lalu klik **Hapus** dari detail kuitansi -> pastikan hanya draft murni milik sendiri yang bisa dihapus.
  3. Kembali ke kuitansi pertama, pastikan minimal 1 lampiran sudah terunggah, lalu klik **Ajukan Verifikasi**.
  4. Periksa Dashboard / RAK rekening tersebut -> pastikan kolom **Pagu Terkunci** bertambah sebesar nominal bruto kuitansi, dan status kuitansi menjadi `MENUNGGU_VERIFIKASI`.
  5. Buka detail kuitansi tersebut di **Daftar Kuitansi**, klik tombol **Tarik Kembali (Recall)**, isi alasan `"Salah ketik volume barang"`, konfirmasi.
  6. Ajukan kembali kuitansi tersebut agar siap diuji di Modul 4.
  7. *(Uji Perbandingan)* Login sebagai `bp` (Bendahara Kecamatan) atau `kasubag.keuangan`, buat 1 kuitansi lengkap dengan lampiran lalu klik **Ajukan**.
- **Hasil yang Diharapkan:**
  - [ ] Saat `bpp.pataruman` mengajukan kuitansi, status berubah menjadi `MENUNGGU_VERIFIKASI` dan pagu terkunci.
  - [ ] Saat di-*Recall*, status kembali ke `DRAFT` dan **pagu yang terkunci otomatis pulih kembali ke kas tersedia**.
  - [ ] Saat `bp` atau `kasubag.keuangan` yang mengajukan kuitansi, sistem otomatis mem-finalisasi status menjadi **`LOLOS_VERIFIKASI`** (*Auto-Finalized*) lengkap dengan QR Token.

---

### MODUL 4: Alur PPTK & Workspace Verifikasi Split-Screen

#### TC-4.1: Pemeriksaan Split-Screen oleh Verifikator (Revisi Minor vs Revisi Mayor vs Lolos)
- **Akun Uji:** `kasubag.keuangan` (atau `bp`) sebagai Pemeriksa, dan `bpp.pataruman` sebagai Pengaju
- **Langkah Pengujian:**
  1. Pastikan ada minimal **2 kuitansi** dari `bpp.pataruman` yang berstatus `MENUNGGU_VERIFIKASI` (sebut saja **Kuitansi A** dan **Kuitansi B**).
  2. Login sebagai `kasubag.keuangan`, buka menu **Operasional SPJ -> Workspace Verifikasi** (`/verification`).
  3. Klik **Periksa** pada **Kuitansi A**:
     - Pastikan layar terbagi dua (*Split-Screen*): panel kiri menampilkan pratinjau PDF/Gambar lampiran, panel kanan menampilkan **Checklist Pemeriksaan** dan tab **Timeline Audit**.
     - Tandai salah satu item checklist sebagai **Perlu Revisi**, klik tombol **Minta Revisi Minor**, isi catatan `"Mohon lampirkan foto dokumentasi barang yang lebih jelas"`, lalu kirim.
  4. Login kembali sebagai `bpp.pataruman`:
     - Buka **Kuitansi A** (status `REVISI_MINOR` dengan indikator tenggat **SLA 2 Hari Kerja**). Periksa bahwa **pagu masih tetap terkunci**.
     - Unggah lampiran perbaikan / edit data seperlunya, lalu klik **Kirim Ulang ke Verifikator** (`resubmit`).
  5. Login sebagai `kasubag.keuangan`, buka **Kuitansi B** di Workspace Verifikasi:
     - Klik tombol **Tolak / Revisi Mayor**, isi alasan `"Salah pilih kode rekening belanja"`, konfirmasi.
     - Periksa status **Kuitansi B** (`REVISI_MAYOR`) dan pastikan **pagu yang tadinya terkunci telah dilepas kembali ke kas**.
  6. Masih sebagai `kasubag.keuangan`, buka kembali **Kuitansi A** yang sudah dikirim ulang oleh BPP:
     - Klik **Sesuai / Valid** pada **seluruh** item checklist wajib (`Wajib`).
     - Klik tombol **Lolos Verifikasi**, konfirmasi pada dialog.
- **Hasil yang Diharapkan:**
  - [ ] Tombol **Lolos Verifikasi** terkunci/menolak jika masih ada butir checklist wajib yang belum berstatus Valid atau belum ada lampiran.
  - [ ] **Revisi Minor** memasang tenggat SLA 2 hari kerja, menjaga pagu tetap terkunci, dan tidak mengizinkan BPP melakukan *Recall* sepihak.
  - [ ] **Revisi Mayor** melepaskan kunci pagu anggaran sehingga saldo rekening kembali utuh.
  - [ ] Saat disahkan **Lolos Verifikasi**, kuitansi berstatus `LOLOS_VERIFIKASI`, menerbitkan `qr_token`, dan seluruh riwayat tercatat rapi pada tab **Timeline Audit**.

---

### MODUL 5: Lembar Kendali PDF & Validasi QR Code Publik (Tanpa Login)

#### TC-5.1: Cetak Lembar Kendali & Uji Scan QR Publik + Redaksi Privasi
- **Akun Uji:** `bpp.pataruman` (untuk unduh) & Browser Incognito Tanpa Login (untuk verifikasi publik)
- **Langkah Pengujian:**
  1. Login sebagai `bpp.pataruman` atau `kasubag.keuangan`, buka **Daftar Kuitansi**, pilih kuitansi yang sudah berstatus **`LOLOS_VERIFIKASI`**.
  2. Klik tombol **Lembar Kendali** (`/control-sheet/{id}`), amati tampilan lembar kendali di layar beserta gambar QR Code-nya.
  3. Klik tombol **Unduh PDF** (`/control-sheet/{id}/download-pdf`). Buka file PDF yang terunduh.
  4. Salin tautan verifikasi QR (`/verify/{qr_token}`) atau pindai QR Code pada PDF, lalu buka di **Jendela Incognito (tanpa login sama sekali)**.
  5. Ubah 1 huruf terakhir pada `{qr_token}` di URL untuk menguji token palsu/tidak sah.
- **Hasil yang Diharapkan:**
  - [ ] PDF Lembar Kendali berhasil diunduh dengan tata letak resmi, menampilkan rincian checklist yang terverifikasi, pejabat pemeriksa, dan gambar QR Code tajam.
  - [ ] Halaman publik `/verify/{qr_token}` terbuka **tanpa meminta login**, menampilkan lencana keaslian dokumen, nominal, status sah, dan waktu verifikasi.
  - [ ] **Uji Privasi (PII Redaction):** Data sensitif seperti nomor NPWP lengkap rekanan **tersensor sebagian (masked dengan bintang `*`)** dan lampiran nota internal tidak bisa diunduh publik.
  - [ ] URL dengan token palsu menampilkan halaman **404 Token QR Tidak Valid**.

---

### MODUL 6: Siklus Perjalanan Dinas (SPPD Generator F4, Anti-Bentrok & Laporan)

Modul ini menguji fitur unggulan perjalanan dinas mulai dari sebelum berangkat hingga menjadi kuitansi SPJ dan rekap laporan.

#### TC-6.1: Tambah Pegawai ASN, PPPK, dan Non-ASN (Tanpa NIP)
- **Akun Uji:** `kasubag.keuangan` atau `bpp.pataruman`
- **Langkah Pengujian:**
  1. Buka menu **Tata Kelola & Master -> Master Pegawai** (`/pegawai`).
  2. Klik **Tambah Pegawai**, pilih status `ASN`, kosongkan NIP, klik Simpan -> amati validasi. Lalu isi NIP 18 digit valid, Nama, Jabatan, Golongan, dan Simpan.
  3. Klik **Tambah Pegawai** lagi, pilih status **`NON_ASN`**, kosongkan NIP (atau isi `-`), isi NIK opsional, Nama, Jabatan, lalu Simpan. Buat 1 lagi pegawai `NON_ASN` tanpa NIP untuk memastikan tidak bentrok *unique index*.
- **Hasil yang Diharapkan:**
  - [ ] Pegawai `ASN`/`PPPK` wajib mengisi NIP, sedangkan `NON_ASN` boleh tanpa NIP dan tampil dengan badge `Non-ASN` / strip `-`.
  - [ ] Beberapa pegawai `NON_ASN` tanpa NIP berhasil disimpan tanpa error database.

#### TC-6.2: Buat Penugasan SPPD Pra-Berangkat & Deteksi Bentrok Jadwal
- **Akun Uji:** `bp` atau `bpp.pataruman`
- **Langkah Pengujian:**
  1. Buka menu **Laporan & Rekap -> Penugasan SPPD** (`/sppd-assignments`), klik **Buat Penugasan Baru**.
  2. Isi Maksud Perjalanan Dinas, Tempat Tujuan (misal `Bappeda Kab. Garut`), Tanggal Berangkat `10` s.d. Tanggal Kembali `12` bulan berjalan, pilih Pejabat Pemberi Perintah, dan tambahkan **2 Peserta** (1 ASN + 1 Non-ASN) beserta rincian biaya harian/transpor masing-masing. Klik **Simpan**.
  3. Buat **Penugasan SPPD Kedua** pada tanggal beririsan (misal tanggal `11` s.d. `13` bulan yang sama) dan pilih **pegawai yang sama** dari penugasan pertama.
- **Hasil yang Diharapkan:**
  - [ ] Penugasan pertama berhasil disimpan.
  - [ ] Pada penugasan kedua, sistem **mendeteksi bentrok jadwal perjalanan dinas** secara instan dan menolak duplikasi tanggal untuk pegawai yang sama!
  - [ ] *(Khusus BPP Kelurahan)* Saat memilih rekening anggaran SPPD, BPP Kelurahan dapat memilih rekening perjalanan dinas milik Kecamatan (`5.1.02.04.*`) sesuai aturan berbagi pagu SPPD SKPD.

#### TC-6.3: Cetak 5 Dokumen PDF SPPD Ukuran F4 (Pra-Berangkat & Rampung) + Konversi ke Kuitansi SPJ
- **Akun Uji:** `bp` atau `bpp.pataruman`
- **Langkah Pengujian:**
  1. Buka detail Penugasan SPPD pertama (`/sppd-assignments/{id}`).
  2. Klik tombol cetak/unduh **PDF Pra-Berangkat** (`scope=pre`), lalu periksa isinya.
  3. Klik tombol **Konversi jadi Kuitansi SPJ**, pilih rekening SPPD (`5.1.02.04.*`) dan bulan anggaran, lalu konfirmasi.
  4. Klik tombol cetak/unduh **PDF Pasca-Berangkat / Bundel Lengkap** (`scope=all`).
  5. Buka kuitansi hasil konversi, unggah minimal 1 lampiran/foto dokumentasi SPPD, lalu **Ajukan**. Setelah kuitansi diajukan, coba kembali ke halaman Penugasan SPPD dan coba **Edit** tanggal/biayanya.
  6. Buka menu **Laporan & Rekap -> Laporan SPPD** (`/sppd-report`), uji filter tanggal/pegawai, klik ikon kamera untuk pratinjau foto dokumentasi, dan klik **Ekspor Excel** serta **Ekspor PDF**.
- **Hasil yang Diharapkan:**
  - [ ] PDF ukuran kertas **F4 (215mm x 330mm)** tercetak rapi tanpa tabel/tanda tangan terpotong: memuat **1 Surat Tugas Kolektif**, **SPD Depan & Belakang per peserta**, **Kwitansi Utama + Daftar Nominatif** (karena rombongan >1 orang), **Rincian Biaya Rampung per peserta**, dan **Laporan Hasil**.
  - [ ] Peserta `NON_ASN` tercetak rapi dengan tanda `-` pada baris NIP dan Pangkat/Golongan.
  - [ ] Nominal Bruto pada Kuitansi otomatis sama persis dengan jumlah biaya seluruh peserta.
  - [ ] Setelah kuitansi diajukan (keluar dari status `DRAFT`), penugasan SPPD **otomatis terkunci** (tidak bisa diubah lagi demi menjaga integritas pagu).
  - [ ] Menu **Laporan SPPD** menampilkan KPI perjalanan, preview foto berjalan normal, dan file ekspor Excel/PDF berhasil diunduh.

---

### MODUL 7: Bundel Pengajuan SPJ (Tier 2), Setoran NTPN Pajak & Pencatatan SP2D

Modul ini menguji penyelesaian akhir pencairan di menu **Operasional SPJ -> Bundel SPP (GU/TU/LS)** (`/bundles`).

#### TC-7.1: Pembuatan Bundel SPJ & Aturan Anti-Klaim Ganda
- **Akun Uji:** `bpp.pataruman` (untuk `LPJ_BPP`) dan `bp` (untuk `SPP_GU`)
- **Langkah Pengujian:**
  1. Login sebagai `bpp.pataruman`, buka menu **Bundel SPP (GU/TU/LS)**, klik **Buat Bundel Baru**.
  2. Perhatikan jenis bundel otomatis terkunci ke **`LPJ_BPP`** untuk Kelurahan. Centang kuitansi Kelurahan Pataruman yang sudah berstatus `LOLOS_VERIFIKASI`, lalu klik **Buat Bundel**.
  3. Klik **Buat Bundel Baru** sekali lagi -> perhatikan apakah kuitansi yang baru saja dibundel masih bisa dipilih lagi.
  4. *(Uji Unbundle)* Buka detail bundel, klik **Keluarkan (Unbundle)** pada salah satu kuitansi (jika bundel terdiri dari >1 kuitansi), pastikan kuitansi kembali ke status `LOLOS_VERIFIKASI` dan bisa dibundel ulang.
  5. Login sebagai `bp` (Bendahara Kecamatan), buat bundel berjenis **`SPP_GU`** menggunakan kuitansi Kecamatan yang sudah `LOLOS_VERIFIKASI` dan memiliki potongan pajak (misal B.1 > Rp 2 juta atau B.2 Mamin).
- **Hasil yang Diharapkan:**
  - [ ] BPP Kelurahan hanya diizinkan membuat `LPJ_BPP` dari kuitansi kelurahannya sendiri; BP Kecamatan dapat membuat `SPP_GU`, `SPP_TU`, atau `SPP_LS`.
  - [ ] Kuitansi yang sudah masuk ke bundel aktif **tidak dapat diklaim ganda** ke bundel lain, dan status kuitansi berubah menjadi `DIBUNDEL`.

#### TC-7.2: Gerbang Kepatuhan NTPN Pajak, Dokumen Bundel, Persetujuan PPK & Pencatatan SP2D
- **Akun Uji:** `bp` (Bendahara Kecamatan) & `kasubag.keuangan` (PPK / Verifikator)
- **Langkah Pengujian:**
  1. Sebagai `bp`, pada bundel `SPP_GU` yang memuat kuitansi berpajak (dan **belum** diisi NTPN), unggah berkas PDF dokumen kelengkapan bundel lalu klik **Ajukan ke PPK**.
  2. Login sebagai `kasubag.keuangan` (PPK), buka bundel tersebut dan coba klik **Setujui Bundel (PPK)** sebelum NTPN pajak disetor (pastikan kebijakan `ntpn_gate_spp_gu` aktif di Pengaturan Kepatuhan).
  3. Kembali ke akun `bp` (atau tetap di `kasubag.keuangan`), klik tombol **Input Billing / NTPN** pada baris kuitansi berpajak di dalam bundel:
     - Isi **Kode Billing** (15 digit), **Nomor NTPN** (16 karakter alfanumerik, misal `8A12B34C56D78E90`), Tanggal Setor, dan unggah bukti setor PDF/JPG. Klik **Simpan**.
  4. Sebagai `kasubag.keuangan`, periksa **9 Checklist Dokumen Bagian A** (NPD, BAP Kas, BKU, Buku Pajak, Rekening Koran, dll.), lalu klik **Setujui PPK**.
  5. Kembali ke akun `bp` (Bendahara Kecamatan), klik tombol **Catat Nomor SP2D** pada bundel yang sudah disetujui PPK:
     - Isi Nomor SPP SIPD, **Nomor SP2D** (misal `04.01/04.0/000125/GU/12/2026`), dan Tanggal SP2D, lalu klik **Simpan SP2D**.
  6. Buka kembali **Dashboard Anggaran**.
- **Hasil yang Diharapkan:**
  - [ ] Ketika gerbang `ntpn_gate_spp_gu` aktif, PPK **ditolak menyetujui bundel `SPP_GU`** apabila masih ada potongan pajak (selain Bea Meterai) yang belum memiliki NTPN.
  - [ ] Setelah Kode Billing & NTPN disimpan, badge kuitansi berubah menjadi hijau **`NTPN Terverifikasi`** dan bukti setor dapat dipratinjau.
  - [ ] Hanya `kasubag.keuangan` (`VERIFIKATOR`) yang dapat melakukan **Setujui PPK**, dan hanya `bp` Kecamatan yang dapat melakukan **Catat SP2D**.
  - [ ] Begitu SP2D dicatat, status bundel & kuitansi tuntas (`SELESAI_SP2D`), dan pada Dashboard Anggaran nilai **Pagu Terkunci berpindah menjadi Realisasi SP2D Definitif**!

---

### MODUL 8: Rekap Belanja Operasi, Ekspor Data & Master Tata Kelola

#### TC-8.1: Master Rekap Belanja Operasi & Laporan Drilldown + Ekspor
- **Akun Uji:** `kasubag.keuangan` (atau `bp`)
- **Langkah Pengujian:**
  1. Buka **Tata Kelola & Master -> Master Rekap Belanja Operasi** (`/master-rekap-belanja-operasi`).
  2. Klik **Tambah Pos Rekap** (atau **Edit** pos yang sudah ada), petakan beberapa kode rekening belanja ke dalam pos tersebut, lalu **Simpan**.
  3. Buka **Laporan & Rekap -> Rekap Belanja Operasi** (`/rekap-belanja-operasi`).
  4. Uji tombol preset periode (Triwulan / Semester / Tahunan), filter Unit Kerja, lalu klik ikon **Detail / Mata (Drilldown)** pada salah satu baris Pos Belanja untuk melihat rincian rekening dan daftar kuitansi pembentuknya.
  5. Klik tombol **Ekspor Excel** pada halaman *Rekap Belanja Operasi* dan juga pada halaman **Daftar Kuitansi** (uji format `.xlsx`, `.pdf`, dan `.csv`).
- **Hasil yang Diharapkan:**
  - [ ] Satu kode rekening tidak bisa dipetakan ganda ke dua pos rekap berbeda secara bertabrakan.
  - [ ] Angka Pagu, Target RAK Periode, Realisasi SP2D, dan Persentase pada laporan dihitung akurat, modal *Drilldown* menampilkan tab Rekening & Kuitansi dengan benar, dan seluruh file ekspor berhasil terunduh.

#### TC-8.2: Manajemen Pengguna & Penugasan Subkegiatan PPTK
- **Akun Uji:** `kasubag.keuangan` (Eksklusif Admin SKPD)
- **Langkah Pengujian:**
  1. Buka **Tata Kelola & Master -> Kelola Pengguna & PPTK** (`/users`).
  2. Klik **Tambah Pengguna**, pilih Role `PPTK`, pilih Unit Kerja `Kelurahan Pataruman`, centang **hanya 1 Subkegiatan** tertentu pada daftar penugasan subkegiatan, isi username (misal `pptk.uji`), password, lalu **Simpan**.
  3. Uji juga fitur **Profil Kop Surat & Pejabat Unit Kerja** (jika tersedia pada halaman/tab kelola unit) untuk memastikan nama Lurah/Camat & Bendahara pada cetakan PDF SPPD dapat diperbarui.
  4. Login menggunakan akun `pptk.uji` yang baru dibuat, lalu buka **Input Kuitansi**.
- **Hasil yang Diharapkan:**
  - [ ] Akun `pptk.uji` berhasil login dan pada pemilih rekening RAK **hanya dapat melihat & menginput subkegiatan yang ditugaskan kepadanya** (ditambah akses rekening SPPD sesuai aturan).

#### TC-8.3: Pengaturan Kepatuhan, Tarif Pajak & Master SBM
- **Akun Uji:** `kasubag.keuangan`
- **Langkah Pengujian:**
  1. Buka **Tata Kelola & Master -> Pengaturan Kepatuhan** (`/compliance-settings`).
  2. Uji keempat tab yang tersedia:
     - **Kebijakan Kepatuhan:** Uji tombol *toggle* Aktif/Nonaktif pada `ntpn_gate_spp_gu`, `ntpn_gate_lpj_bpp`, dan `sbm_soft_warning_enabled`.
     - **Master Tarif Pajak:** Klik salah satu baris pajak untuk memuat ke form, pastikan tarif tampil akurat (`PPN_11`, `PBJT_MAMIN_10`, dll.).
     - **Master Standar Biaya (SBM):** Tambah 1 item SBM baru (misal `Nasi Box VIP`, batas harga `Rp 55.000`), simpan.
     - **Dokumen Wajib Bundel:** Pilih tab `SPP_GU` dan `LPJ_BPP`, lihat/tambah daftar dokumen syarat bundel.
- **Hasil yang Diharapkan:**
  - [ ] Seluruh perubahan konfigurasi tersimpan secara real-time dan langsung memengaruhi validasi pada modul Input Kuitansi maupun Bundel SPP tanpa perlu mengubah kode program.

---

## Bagian 4: Lembar Rekapitulasi Hasil Pengujian (Sign-Off Sheet)

Rekan penguji dapat mencatat hasil temuan atau kesimpulan akhir pada tabel berikut:

| No | Modul yang Diuji | Status (`LULUS` / `CATATAN`) | Catatan Temuan / Nomor Bukti Uji |
|---|---|---|---|
| 1 | Autentikasi, Profil & Isolasi RBAC (6 Unit Kerja) | | |
| 2 | Dashboard Anggaran & Kelola RAK 12 Bulan | | |
| 3 | Input Kuitansi, Mesin Pajak, SBM, Kunci Pagu & Anti-Duplikat SHA-256 | | |
| 4 | Workspace Verifikasi Split-Screen, Revisi Minor (SLA) & Mayor | | |
| 5 | Lembar Kendali PDF & Scan QR Code Publik (Redaksi PII) | | |
| 6 | Master Pegawai (ASN/PPPK/Non-ASN), Generator PDF SPPD F4 & Anti-Bentrok | | |
| 7 | Bundel SPJ (`LPJ_BPP` & `SPP_GU`), NTPN Pajak, Approval PPK & SP2D | | |
| 8 | Rekap Belanja Operasi, Ekspor Laporan, User/PPTK & Pengaturan Kepatuhan | | |

**Tanggal Pengujian:** `____ / ____ / 2026`  
**Nama Penguji (Tester):** `___________________________`  
**Tanda Tangan:** `___________________________`
