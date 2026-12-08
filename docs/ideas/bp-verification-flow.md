# Alur Verifikasi BP (Bendahara Pengeluaran)

## Problem Statement
Bagaimana kita merancang alur verifikasi untuk transaksi/dokumen yang dibuat oleh **BP (Bendahara Pengeluaran)** agar tetap **100% patuh terhadap regulasi keuangan daerah**, tanpa menciptakan bottleneck revisi berulang atau beban berlebih pada **PPK / Verifikator Keuangan Kecamatan**?

## Recommended Direction
**Strict Gate + Auto-Check Pra-Verifikasi**

1. **Tidak ada auto-verified untuk BP:** Setiap dokumen/transaksi yang dibuat oleh BP wajib berstatus `Menunggu Verifikasi` dan melewati *hard-gate* persetujuan **PPK / Verifikator Keuangan Kecamatan** sebelum dapat diproses ke tahap pencairan/SPJ berikutnya (menjaga *segregation of duties* sesuai PP 12/2019 & Permendagri 77/2020).
2. **Auto-Check Pra-Verifikasi di sisi sistem:** Sebelum BP dapat mengirim (*submit*) dokumen ke antrean PPK, sistem melakukan validasi otomatis (kelengkapan lampiran wajib, kesesuaian perhitungan pajak, dan kecukupan pagu anggaran).
3. **Audit Trail Penuh:** Setiap perubahan status (draft → menunggu verifikasi → disetujui/revisi) mencatat aktor, waktu, dan catatan verifikasi.

## Key Assumptions
- **Aturan validasi terdefinisi jelas:** Tarif pajak, batas pagu, dan syarat lampiran per jenis belanja sudah baku dan dapat dikodekan di sistem.
- **Ketersediaan Verifikator:** PPK / Verifikator Keuangan Kecamatan aktif memeriksa antrean secara berkala sehingga *Strict Gate* tidak menumpuk menjadi bottleneck operasional.
- **Risiko jika asumsi meleset:** Jika PPK berhalangan dalam waktu lama tanpa mekanisme notifikasi atau delegasi, proses pencairan akan tertahan.

## MVP Scope
- Status transaksi BP default ke `Draft` / `Menunggu Verifikasi` (tidak pernah langsung `Terverifikasi`).
- Validasi otomatis pra-submit untuk: kelengkapan field/lampiran wajib, kalkulasi pajak, dan cek pagu anggaran.
- Antrean verifikasi khusus PPK / Verifikator dengan aksi **Setujui** dan **Kembalikan/Revisi** (wajib disertai alasan).
- Pencatatan *audit log* untuk setiap transisi status.

## Not Doing (Out of Scope untuk Tahap Ini)
- *Auto-approve* atau *fast-track* berbasis nominal transaksi (berisiko terhadap kepatuhan audit 100%).
- Verifikasi pasca-bayar (*post-audit* / terverifikasi bersyarat).
- Mekanisme delegasi wewenang otomatis jika PPK cuti/berhalangan (dapat dipertimbangkan di iterasi berikutnya jika dibutuhkan).
