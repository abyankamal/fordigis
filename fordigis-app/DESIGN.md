# DESIGN.md — Sistem Desain Antarmuka E-Verifikatur (SI-TALITI)

Dokumen ini mencatat fondasi visual, token desain, dan standar komponen aktual yang diterapkan pada `sitaliti-app`.

---

## 1. Colors (Institutional Blue & Orange Accent)

Seluruh warna didefinisikan di [tailwind.config.js](tailwind.config.js) dan [resources/css/app.css](resources/css/app.css) dengan kontras minimum WCAG AA (`>= 4.5:1`).

| Token | Hex | Penggunaan |
|---|---|---|
| `canvas` | `#F4F7FB` | Latar belakang utama aplikasi (*cool civic slate*) |
| `surface` | `#FFFFFF` | Kartu, tabel, modal, dan form |
| `raised` | `#EBF1F8` | Header tabel, permukaan sekunder, hover halus |
| `hairline` | `#D4E0EE` | Garis batas kartu dan pembatas tabel |
| `ink` | `#0F1E36` | Teks judul dan angka utama |
| `ink-secondary` | `#334155` | Label dan teks sekunder |
| `ink-muted` | `#52637A` | Teks bantu dan metadata |
| `accent` | `#1D4ED8` | Warna utama biru institusional (`hover`: `#1E3A8A`, `soft`: `#EFF6FF`, `border`: `#BFDBFE`) |
| `highlight` | `#EA580C` | Aksen orange (`strong`: `#C2410C` untuk tombol putih, `hover`: `#9A3412`, `soft`: `#FFF7ED`, `border`: `#FED7AA`) |
| `semantic-success` | `#047857` | Realisasi cair / lolos verifikasi |
| `semantic-warning` | `#EA580C` | Pagu terkunci / status menunggu |
| `semantic-danger` | `#B91C1C` | Penolakan / error / hapus |
| `semantic-info` | `#1D4ED8` | Informasi umum |

- **Header & Login:** Top app bar (`GovAppLayout.vue`) dan panel kiri login (`GuestLayout.vue`) menggunakan biru `#163A70` dengan garis aksen orange `#F97316`.
- **Sidebar Aktif:** Item aktif menggunakan `bg-accent-soft text-accent font-semibold` dengan ikon dan dot indikator `highlight` (`#EA580C`).

---

## 2. Typography

- **Sans:** `"Plus Jakarta Sans"` (utama untuk UI, heading, label, dan navigasi).
- **Mono:** `"JetBrains Mono"` + `tabular-nums` (wajib untuk seluruh nominal rupiah, kode rekening, NIP, dan angka keuangan).

---

## 3. Components

Komponen bersama berada di `resources/js/Components/UI/`:
- `GovButton.vue`: Mendukung varian `primary` (biru), `highlight` (orange CTA), `secondary`, `danger`, `success`, dan `ghost`, dengan `active:scale-[0.98]` serta `focus-visible:ring-2`.
- `GovBadge.vue`, `GovCard.vue`, `GovInput.vue`, `GovCurrencyInput.vue`, `GovSkeleton.vue`, `AuditTimeline.vue`.
- **Layouts:** `GovAppLayout.vue` (shell aplikasi terautentikasi) dan `GuestLayout.vue` (halaman login).
- **Aturan Interaksi:** Dilarang menggunakan `window.alert()` / `window.confirm()`; gunakan composable `useToast` dan `useConfirm`.
- **Cetak Dokumen:** Halaman cetak dan PDF SPPD (`resources/views/pdf/sppd/`) menyembunyikan navigasi (`print:hidden`) dan menampilkan kop resmi Pemkab Garut / Kecamatan / Kelurahan.
