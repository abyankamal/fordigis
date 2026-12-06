# Panduan Pengguna FORDIGIS

**FORDIGIS** (Transformasi Digital Verifikasi SPJ) adalah sistem pertanggungjawaban belanja Kecamatan Tarogong Kidul dan 5 kelurahan. Sistem mengunci pagu RAK secara real-time, menghitung pajak otomatis, memverifikasi kuitansi, lalu mengelompokkannya ke dalam bundel SPJ sampai SP2D tercatat.

> Screenshot diambil dari lingkungan lokal TA 2026 dengan data awal (belum ada kuitansi). Tampilan antrean/daftar akan terisi setelah data ada. Akun contoh: lihat [Panduan_Testing_Sistem_FORDIGIS.md](../Panduan_Testing_Sistem_FORDIGIS.md) bagian 1.2.

## Daftar Isi

1. [Alur Kerja Singkat](#1-alur-kerja-singkat)
2. [Peran & Hak Akses](#2-peran--hak-akses)
3. [Masuk & Mengenal Layar](#3-masuk--mengenal-layar)
4. [Dashboard Anggaran](#4-dashboard-anggaran)
5. [Input Kuitansi](#5-input-kuitansi)
6. [Daftar Kuitansi](#6-daftar-kuitansi)
7. [Workspace Verifikasi](#7-workspace-verifikasi)
8. [Bundel SPP / LPJ-BPP](#8-bundel-spp--lpj-bpp)
9. [Penugasan & Laporan SPPD](#9-penugasan--laporan-sppd)
10. [Rekap Belanja Operasi](#10-rekap-belanja-operasi)
11. [Kelola Anggaran (RAK)](#11-kelola-anggaran-rak)
12. [Master Pegawai](#12-master-pegawai)
13. [Menu Khusus Kecamatan](#13-menu-khusus-kecamatan)
14. [Profil & Keluar](#14-profil--keluar)
15. [Verifikasi Publik QR](#15-verifikasi-publik-qr)
16. [Tanya Jawab](#16-tanya-jawab)

---

## 1. Alur Kerja Singkat

```mermaid
flowchart LR
    A[Penugasan SPPD<br/>opsional] --> B[Input Kuitansi<br/>pagu terkunci]
    B --> C{Pengaju}
    C -->|BPP / PPTK| D[Menunggu Verifikasi]
    C -->|BP / Kasubag| E[Lolos Verifikasi]
    D -->|Lolos| E
    D -->|Revisi| B
    E --> F[Lembar Kendali + QR]
    E --> G[Bundel SPJ]
    G --> H[Setor NTPN]
    H --> I[Ajukan ke PPK]
    I --> J[Setujui PPK]
    J --> K[Catat SP2D<br/>pagu jadi realisasi]
```

| Tahap | Hasil |
|---|---|
| Input kuitansi → **Ajukan** | Pagu RAK terkunci sebesar nilai kuitansi |
| Verifikasi lolos | Lembar Kendali PDF ber-QR terbit |
| Bundel disetujui PPK & SP2D dicatat | Pagu terkunci menjadi **realisasi definitif** |

## 2. Peran & Hak Akses

Menu di sidebar otomatis menyesuaikan peran Anda. Jika menu tidak muncul, peran Anda memang tidak memiliki akses.

| Peran | Akun contoh | Yang dapat dilakukan |
|---|---|---|
| BPP Kelurahan | `bpp.pataruman` | Input & ajukan kuitansi, perbaiki revisi, bundel LPJ-BPP, kelola RAK & pegawai kelurahan |
| PPTK Kelurahan / Kecamatan | `pptk.sarpras.pataruman`, `pptk` | Input kuitansi (subkegiatan miliknya), SPPD, persetujuan PPTK |
| Bendahara Pengeluaran (BP) | `bp` | Verifikasi kuitansi BPP, bundel SPP GU/TU/LS, catat SP2D |
| Kasubag Keuangan (PPK/Verifikator) | `kasubag.keuangan` | Verifikasi, setujui bundel, kelola pengguna, kepatuhan, master rekap |
| Sekmat | `sekmat` | Monitoring luas SKPD dan pengaturan master |
| Camat (KPA), Lurah, Inspektorat | `camat`, `lurah.pataruman` | **Hanya melihat** (tanpa tombol ubah/hapus) |

Lurah hanya melihat data kelurahannya sendiri.

## 3. Masuk & Mengenal Layar

![Halaman masuk](img/01-login.png)

1. Buka alamat FORDIGIS di browser.
2. Isi **Username** dan **Kata sandi** akun dinas.
3. Klik **Masuk** (atau tekan Enter). Anda diarahkan ke Dashboard Anggaran.
4. Lupa kata sandi: hubungi Admin SKPD.

Bagian layar utama (lihat gambar di bagian 4):

- **Bilah atas:** tombol sembunyikan sidebar, tahun anggaran & status RAK (mis. *TA 2026 · RAK Perubahan*), identitas Anda, tombol **Keluar**.
- **Sidebar kiri:** tiga grup menu: *Operasional SPJ*, *Laporan & Rekap*, *Tata Kelola & Master*.

## 4. Dashboard Anggaran

Menu: **Operasional SPJ → Dashboard Anggaran**

![Dashboard Anggaran BPP Kelurahan](img/02-dashboard.png)

| Bagian | Arti |
|---|---|
| Komposisi Serapan Anggaran | Bilah proporsi: **Realisasi** (hijau), **Terkunci** (oranye), **Sisa Bebas** |
| Total Pagu | Jumlah pagu RAK tahun berjalan, jumlah unit/subkegiatan/rekening |
| Realisasi Penyerapan | Persentase realisasi SP2D terhadap pagu |
| Pagu Terkunci / Komitmen | Kuitansi yang sudah diajukan tetapi SP2D belum tercatat |
| Antrean Verifikasi | Jumlah berkas menunggu pemeriksaan |
| Distribusi RAK 12 Bulan | Target dan realisasi per bulan, sisa bulan lalu dapat dibawa (*carry-over*) |
| Pagu Subkegiatan | Progres tiap subkegiatan |

Tombol: **Input Kuitansi Baru**, **Ekspor Laporan**, **Lihat Daftar Kuitansi**.

Akun Kecamatan (Kasubag, Camat) melihat angka seluruh unit:

![Dashboard Kecamatan](img/20-kec-dashboard.png)

Akun monitoring (Camat) hanya melihat:

![Dashboard monitoring Camat](img/30-monitoring-dashboard.png)

## 5. Input Kuitansi

Menu: **Operasional SPJ → Input Kuitansi** · Peran: BPP, BP, PPTK, Kasubag, Sekmat

### Langkah 1: Pilih rekening & bulan RAK (gatekeeper)

![Pemilih rekening RAK](img/03-kuitansi-input.png)

1. Klik **Input Kuitansi**. Jendela *Pre-Entry Gatekeeper & RAK Selector* terbuka otomatis.
2. **Unit Organisasi** terisi sesuai unit Anda (terkunci untuk kelurahan).
3. Klik **Pilih Subkegiatan** dan pilih subkegiatan:

   ![Memilih subkegiatan](img/03a1-gatekeeper-subkegiatan.png)

4. Pilih **Kode Rekening Belanja**.
5. Pilih **Bulan RAK** (bulan berjalan sudah ditandai biru). Panel **Simulasi Pagu RAK** menampilkan pagu bulan ini, sisa bulan lalu, nilai terkunci, dan sisa yang dapat dipakai.

   ![Gatekeeper terisi](img/03a-gatekeeper-terisi.png)

6. Klik **Lanjutkan ke Input Kuitansi**.

### Langkah 2: Isi data umum & rincian

![Form kuitansi](img/03b-form-kuitansi.png)

1. Periksa kartu konteks di atas (unit, subkegiatan, rekening, sisa plafon). Klik **Ganti Rekening** jika salah pilih.
2. Isi **Data Umum**:
   - **Nomor Bukti Kuitansi** (terisi otomatis, boleh diubah; harus unik)
   - **Tanggal Kuitansi**
   - **Penerima / Nama Toko / Penyedia**
   - **NPWP / NIK Penerima** (wajib untuk penerima wajib pajak)
   - **Uraian Belanja** (jelaskan peruntukan secara lengkap)
3. Pada **Rincian Barang & Jasa**, isi nama barang, volume, satuan, harga satuan. Klik **Tambah Baris Barang** untuk baris lain.
4. Panel **Estimasi Pajak** menghitung PPN/PPh/Meterai otomatis sesuai kategori rekening dan tarif tahun anggaran. Jika harga melebihi batas SBM/SSH, muncul peringatan kuning (tidak memblokir).

### Langkah 3: Unggah dokumen wajib

![Checklist dokumen wajib](img/03c-form-kuitansi-bawah.png)

Daftar dokumen mengikuti kategori rekening (B.1–B.6; contoh gambar: B.4 Perjalanan Dinas, 6 dokumen). Klik **Unggah Berkas** pada tiap baris. Penghitung *Kelengkapan Dokumen x / n* harus lengkap sebelum diajukan.

### Langkah 4: Simpan

| Tombol (kanan atas) | Fungsi |
|---|---|
| **Simpan Draft** | Menyimpan tanpa mengunci pagu |
| **Simpan & Ajukan Verifikasi** | Mengunci pagu dan mengirim ke verifikasi |
| **Batal** | Kembali tanpa menyimpan |

- BPP Kelurahan / PPTK: status menjadi *Menunggu Verifikasi*.
- BP Kecamatan / Kasubag: status langsung *Lolos Verifikasi*.

Kuitansi duplikat (berkas sama) otomatis ditolak.

## 6. Daftar Kuitansi

Menu: **Operasional SPJ → Daftar Kuitansi**

![Daftar kuitansi](img/04-kuitansi-daftar.png)

1. Pilih tab status: **Semua**, **Draft**, **Menunggu PPTK**, **Menunggu Verifikasi**, **Perlu Revisi (SLA)**, **Lolos / Siap Bundel**.
2. Persempit dengan pencarian (nomor bukti, uraian, rekanan) dan filter kategori belanja, bulan RAK, subkegiatan, kode rekening, rentang tanggal. **Reset Semua Filter** mengembalikan tampilan.
3. Klik baris untuk membuka rincian kuitansi (panel samping), lalu gunakan aksi sesuai status:
   - **Draft:** Ubah, Ajukan, Hapus
   - **Perlu Revisi:** perbaiki sesuai catatan verifikator sebelum batas SLA (revisi minor 2 hari, pagu tetap terkunci)
   - **Menunggu Verifikasi:** Tarik kembali (*recall*) bila masih diperlukan
   - **Lolos:** unduh **Lembar Kendali (PDF)** ber-QR
4. **Ekspor Excel / PDF** mengunduh data sesuai filter aktif.

Peran monitoring melihat daftar yang sama tanpa tombol ubah:

![Daftar kuitansi Camat](img/31-monitoring-kuitansi.png)

## 7. Workspace Verifikasi

Menu: **Operasional SPJ → Workspace Verifikasi** · Peran: BP, Kasubag (Verifikator), Sekmat, PPTK

![Antrean verifikasi](img/21-kec-verifikasi.png)

Tab antrean: **Semua Berkas**, **Persetujuan PPTK**, **Verifikasi Teknis**, **Revisi / SLA**, **Lolos Verifikasi**.

1. Klik berkas di antrean untuk membuka *workspace* layar terbagi: dokumen PDF di kiri, **checklist B.1–B.6** di kanan.
2. Periksa dokumen dan angka pajak terhadap checklist.
3. Ambil keputusan:
   - **Lolos Verifikasi:** Lembar Kendali & QR terbit.
   - **Revisi Minor:** dikembalikan, batas SLA 2 hari, pagu tetap terkunci.
   - **Revisi Mayor:** dikembalikan, pagu dilepas.
4. Isi catatan yang jelas agar pengaju tahu apa yang diperbaiki.

BPP Kelurahan tidak punya menu ini; pantau status di Daftar Kuitansi.

## 8. Bundel SPP / LPJ-BPP

Menu: **Operasional SPJ → Bundel SPP (GU/TU/LS)**

![Bundel BPP](img/06-bundel.png)

### Membuat bundel

1. Klik **Buat Bundel LPJ-BPP Baru** (kelurahan) atau **Buat Bundel SPP Baru** (kecamatan).

   ![Modal buat bundel](img/06a-bundel-modal-baru.png)

2. **Jenis**: BPP Kelurahan terkunci ke `LPJ_BPP`; BP Kecamatan memilih `SPP_GU`, `SPP_TU` atau `SPP_LS`.
3. Isi **Nomor Referensi** (harus unik).
4. Centang kuitansi berstatus *Lolos Verifikasi*. Kuitansi yang sudah ada di bundel aktif tidak muncul lagi (anti-klaim ganda).
5. Klik **Sahkan & Simpan Bundel**. Status kuitansi menjadi *Dibundel*.

### Menyelesaikan bundel

1. **Input Billing / NTPN** pada kuitansi berpajak: Kode Billing (15 digit), NTPN (16 karakter), tanggal setor, bukti setor PDF/JPG.
2. Unggah dokumen kelengkapan bundel.
3. Klik **Ajukan ke PPK**.
4. **Kasubag (PPK)** memeriksa checklist dokumen Bagian A lalu **Setujui**. Bila gerbang NTPN aktif (bagian 13.4), bundel `SPP_GU` ditolak selama pajak belum punya NTPN.
5. **BP** klik **Catat Nomor SP2D** (nomor SPP SIPD, nomor SP2D, tanggal). Pagu terkunci menjadi realisasi definitif.

Kasubag melihat bundel seluruh unit:

![Bundel Kecamatan](img/22-kec-bundel.png)

## 9. Penugasan & Laporan SPPD

### Penugasan SPPD

Menu: **Laporan & Rekap → Penugasan SPPD**

![Daftar penugasan SPPD](img/07-sppd-penugasan.png)

Digunakan untuk perjalanan dinas sebelum kuitansi dibuat.

1. Klik tombol tambah penugasan.

   ![Form penugasan SPPD](img/08-sppd-penugasan-baru.png)

2. Isi data surat tugas, tujuan, dan tanggal perjalanan.
3. Klik **Tambah Pelaksana** dan pilih pegawai (filter dengan nama/NIP). Sistem mengecek bentrok jadwal.
4. Unggah **Foto Keberangkatan Bersama** (JPG/PNG, maks 10 MB) bila ada.

   ![Pelaksana & dokumen SPPD](img/08a-sppd-form-bawah.png)

5. Simpan. Cetak PDF **Surat Tugas & SPD**, lalu konversi menjadi draft kuitansi (nilai bruto mengikuti biaya seluruh peserta).
6. Setelah kuitansi diajukan, penugasan **terkunci** dan tidak dapat diubah.

### Laporan SPPD

Menu: **Laporan & Rekap → Laporan SPPD**

![Laporan SPPD](img/09-sppd-laporan.png)

Menampilkan KPI perjalanan, daftar peserta, pratinjau foto, dan ekspor Excel/PDF.

## 10. Rekap Belanja Operasi

Menu: **Laporan & Rekap → Rekap Belanja Operasi**

![Rekap belanja operasi](img/10-rekap-belanja-operasi.png)

1. Pilih periode lewat **Setahun**, **TW I–IV**, atau isi tanggal *Dari/Sampai*.
2. Pilih **Pos Rekap**, atau cari pos/kode rekening, lalu klik **Terapkan**.
3. Baca kartu ringkasan: Pagu Tahunan, Target RAK Periode, Realisasi SP2D Cair, Sisa Anggaran.
4. Klik **Detail** pada baris untuk melihat rekening dan kuitansi pembentuknya.
5. **Export Excel (.xlsx)** atau **Export PDF** untuk mengunduh.

> Baris `UNMAPPED / Belum Dipetakan` berarti rekening belum dipetakan ke pos. Minta Kasubag memetakannya di bagian 13.2.

## 11. Kelola Anggaran (RAK)

Menu: **Tata Kelola & Master → Kelola Anggaran (RAK)** · Peran: BPP, BP, Kasubag, Sekmat

![Kelola RAK](img/11-rak.png)

Tabel menampilkan unit, subkegiatan, rekening, kategori (B.1–B.6), total pagu 12 bulan, terkunci, realisasi.

**Menambah rekening**
1. Klik **Tambah Kode Rekening**.
2. Pilih unit kerja, subkegiatan (atau mode subkegiatan baru), isi kode & nama rekening, pilih kategori belanja.
3. Isi alokasi kas Januari–Desember; total tahunan dihitung otomatis.
4. **Simpan**. Rekening langsung tersedia di Input Kuitansi.

**Mengubah pagu:** klik **Edit Pagu** pada baris, ubah alokasi bulanan, simpan.

![Daftar RAK, bagian bawah](img/11a-rak-bawah.png)

BPP hanya dapat mengelola rekening kelurahannya sendiri. Gunakan kotak pencarian untuk menemukan rekening cepat.

## 12. Master Pegawai

Menu: **Tata Kelola & Master → Master Pegawai** · Peran: BPP, BP, Kasubag, Sekmat

![Master pegawai](img/12-pegawai.png)

Data ini dipakai sebagai pelaksana SPPD dan penerima honorarium.

1. Cari pegawai lewat kotak pencarian.
2. Klik tombol tambah untuk membuka formulir:

   ![Tambah pegawai](img/12a-pegawai-tambah.png)

3. Isi nama, NIP, jabatan, golongan, lalu **Simpan**. Gunakan aksi pada baris untuk mengubah atau menonaktifkan.

## 13. Menu Khusus Kecamatan

Hanya untuk Kasubag Keuangan (Verifikator) dan Sekmat.

### 13.1 Kelola Pengguna & PPTK

Menu: **Tata Kelola & Master → Kelola Pengguna & PPTK**

![Kelola pengguna](img/23-kec-pengguna.png)

1. Cari pengguna dengan kata kunci; filter **Unit Kerja** dan **Peran**.
2. **+ Tambah Pengguna:** isi nama, username, unit kerja, peran. Untuk PPTK, tentukan **subkegiatan** yang menjadi tanggung jawabnya.
3. **Ubah** untuk memperbarui data/peran, **Hapus** untuk menghapus (akun Anda sendiri dan akun penting tidak dapat dihapus).
4. **Pejabat & Kop Unit** mengatur pejabat penandatangan dan kop dokumen.

### 13.2 Master Rekap Belanja Operasi

Menu: **Tata Kelola & Master → Master Rekap Belanja Operasi**

![Master rekap](img/24-kec-master-rekap.png)

Tambah atau ubah **pos rekap**, lalu petakan kode rekening ke pos tersebut agar muncul benar di laporan Rekap Belanja Operasi.

### 13.3 Kelola RAK Lintas Unit

Sama seperti bagian 11, tetapi mencakup seluruh unit:

![RAK Kecamatan](img/26-kec-rak.png)

### 13.4 Pengaturan Kepatuhan

Menu: **Tata Kelola & Master → Pengaturan Kepatuhan**

![Pengaturan kepatuhan](img/25-kec-kepatuhan.png)

Pilih **Tahun Anggaran** di kanan atas, lalu atur empat tab:

| Tab | Fungsi |
|---|---|
| **Kebijakan Gerbang** | Saklar `ntpn_gate_lpj_bpp`, `ntpn_gate_spp_gu` (wajib NTPN sebelum PPK menyetujui) dan `sbm_soft_warning_enabled` (peringatan harga di atas SBM). Klik **Aktif/Nonaktif** untuk mengubah |
| **Tarif Pajak per Tahun** | Tarif PPN, PPh, meterai per tahun anggaran |
| **Master SBM / SSH** | Batas harga satuan standar |
| **Dokumen Bundel SPJ** | Daftar dokumen kelengkapan bundel |

> Perubahan tarif/kebijakan memengaruhi perhitungan kuitansi baru. Lakukan hanya bila ada dasar regulasi.

## 14. Profil & Keluar

Menu: nama Anda di bilah atas, atau alamat `/profile`.

![Halaman profil](img/13-profil.png)

Ubah data profil dan kata sandi, lalu simpan. Klik **Keluar** di kanan atas untuk mengakhiri sesi (selalu keluar bila memakai komputer bersama).

## 15. Verifikasi Publik QR

Setiap Lembar Kendali ber-QR. Siapa pun (auditor, rekanan) dapat memindai tanpa login. Halaman publik menampilkan status keabsahan kuitansi; data sensitif seperti NPWP disensor sebagian.

## 16. Tanya Jawab

| Masalah | Penyebab & solusi |
|---|---|
| Menu tidak muncul | Peran tidak berhak. Hubungi Admin SKPD bila seharusnya berhak |
| Muncul pesan 403 saat membuka halaman | Akun belum terhubung unit kerja atau tidak berwenang |
| Tidak bisa mengajukan kuitansi | Dokumen wajib belum lengkap, atau melebihi sisa pagu bulan itu |
| Rekening tidak muncul di gatekeeper | Belum ada alokasi RAK. Tambahkan di Kelola Anggaran (RAK) |
| Kuitansi ditolak sebagai duplikat | Berkas yang sama sudah pernah diunggah |
| Kuitansi tidak bisa dipilih di bundel | Statusnya belum *Lolos Verifikasi* atau sudah ada di bundel lain |
| Bundel SPP_GU tidak bisa disetujui | Ada pajak yang belum memiliki NTPN |
| Penugasan SPPD tidak bisa diubah | Kuitansi terkait sudah diajukan, penugasan terkunci |

Panduan terkait: [Panduan Testing Sistem](../Panduan_Testing_Sistem_FORDIGIS.md) · [Keputusan Arsitektur (ADR)](../decisions/)
