<script setup>
import { ref, watch, computed, onMounted, onUnmounted } from 'vue';
import { usePage, Link, router } from '@inertiajs/vue3';
import { X, Loader2, AlertCircle, AlertTriangle, CheckCircle2, FileText } from 'lucide-vue-next';
import GovBadge from '@/Components/UI/GovBadge.vue';
import GovButton from '@/Components/UI/GovButton.vue';
import AuditTimeline from '@/Components/UI/AuditTimeline.vue';
import { useToast } from '@/Composables/useToast';
import { useConfirm } from '@/Composables/useConfirm';
import { useLatestRequest } from '@/Composables/useLatestRequest';
import { receiptService } from '@/Services/receiptService';
import { formatRupiah } from '@/Utils/currency';
import { formatTanggalIndo } from '@/Utils/date';
import { getStatusMeta } from '@/Constants/workflowStatus';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
    receiptId: {
        type: [Number, String],
        default: null,
    },
});

const emit = defineEmits(['close', 'refresh']);

const page = usePage();
const currentUser = computed(() => page.props.auth?.user || {});
const userRole = computed(() => currentUser.value?.role || '');

const canMutateReceipt = computed(() => {
    if (!receipt.value) return false;
    if (typeof receipt.value.can_mutate === 'boolean') {
        return receipt.value.can_mutate;
    }
    if (currentUser.value?.is_read_only || ['LURAH', 'KPA', 'PPTK_KEL'].includes(userRole.value)) return false;
    if (['VERIFIKATOR', 'SEKMAT'].includes(userRole.value)) return true;
    if (['BPP', 'BP', 'PPTK_KEC'].includes(userRole.value)) {
        return Number(receipt.value.unit_kerja_id) === Number(currentUser.value?.unit_kerja_id);
    }
    return false;
});

const canDeleteReceipt = computed(() => Boolean(receipt.value?.can_delete));

const canVerifyReceipt = computed(() => {
    if (['VERIFIKATOR', 'SEKMAT'].includes(userRole.value)) return true;
    if (userRole.value === 'BP') {
        return receipt.value?.unit_kerja?.tipe === 'KELURAHAN';
    }
    return false;
});

const receipt = ref(null);
const isLoading = ref(false);
const isActionLoading = ref(false);
const errorMessage = ref('');

// Computed untuk memisahkan potongan pajak rekanan dan Bea Meterai dokumen
const taxDeductions = computed(() => (receipt.value?.pajak || []).filter(p => p.kode_pajak !== 'BEA_METERAI'));
const meteraiTax = computed(() => (receipt.value?.pajak || []).find(p => p.kode_pajak === 'BEA_METERAI'));

const toast = useToast();
const { confirm } = useConfirm();

// Load detail kuitansi saat receiptId berubah atau drawer dibuka
watch(
    () => [props.show, props.receiptId],
    async ([newShow, newId]) => {
        if (newShow && newId) {
            await fetchReceiptDetail(newId);
        } else if (!newShow) {
            receipt.value = null;
            errorMessage.value = '';
        }
    }
);

const detailRequest = useLatestRequest();

async function fetchReceiptDetail(id) {
    const reqSeq = detailRequest.start();
    isLoading.value = true;
    errorMessage.value = '';
    try {
        const res = await receiptService.getReceipt(id);
        if (!detailRequest.isCurrent(reqSeq) || !props.show) return;
        if (res?.success) {
            receipt.value = res.data;
        } else {
            errorMessage.value = res?.message || 'Gagal mengambil detail kuitansi.';
        }
    } catch (err) {
        if (!detailRequest.isCurrent(reqSeq) || !props.show) return;
        errorMessage.value = err.response?.data?.error?.message || err.response?.data?.message || 'Terjadi kesalahan jaringan.';
    } finally {
        if (detailRequest.isCurrent(reqSeq)) {
            isLoading.value = false;
        }
    }
}

function closeDrawer() {
    emit('close');
}

// Penanganan tombol ESC untuk menutup drawer (abaikan jika ada dialog konfirmasi terbuka di atasnya)
function handleKeyDown(e) {
    if (e.key === 'Escape' && props.show && !document.querySelector('dialog[open]')) {
        closeDrawer();
    }
}

onMounted(() => {
    window.addEventListener('keydown', handleKeyDown);
});

onUnmounted(() => {
    window.removeEventListener('keydown', handleKeyDown);
});

async function openActionModal(mode) {
    if (!receipt.value) return;

    const configs = {
        SUBMIT_PPTK: {
            title: 'Ajukan Kuitansi ke Verifikasi?',
            message: 'Kuitansi akan dikunci dan pagu anggaran kas akan direservasi.',
            confirmText: 'Ya, Ajukan Verifikasi',
            successMsg: 'Kuitansi berhasil diajukan ke Verifikasi. Pagu anggaran kas telah dikunci.',
        },
        RECALL_DRAFT: {
            title: 'Tarik Kembali ke DRAFT?',
            message: 'Kuitansi akan dikembalikan ke status DRAFT dan pagu anggaran kas dipulihkan.',
            confirmText: 'Ya, Tarik ke DRAFT',
            payload: { alasan: 'Ditarik kembali ke DRAFT oleh Pembuat untuk perbaikan data' },
            successMsg: 'Kuitansi berhasil ditarik kembali ke DRAFT dan pagu anggaran telah dipulihkan.',
        },
        DELETE_DRAFT: {
            title: 'Hapus Draft Kuitansi?',
            message: 'Draft kuitansi beserta lampirannya akan dihapus permanen (virgin draft). Tindakan ini tidak dapat dibatalkan.',
            confirmText: 'Ya, Hapus Draft',
            variant: 'danger',
            isDelete: true,
            successMsg: 'Draft kuitansi berhasil dihapus.',
        },
        PPTK_APPROVE: {
            title: 'Setujui Kuitansi (PPTK)?',
            message: 'Kuitansi akan disetujui oleh PPTK dan diteruskan ke tahap berikutnya.',
            confirmText: 'Ya, Setujui',
            payload: { catatan: 'Disetujui oleh PPTK' },
            successMsg: 'Kuitansi disetujui PPTK dan berhasil diteruskan ke tahap berikutnya.',
        },
    };

    const cfg = configs[mode];
    if (!cfg) return;

    await confirm({
        title: cfg.title,
        message: cfg.message,
        details: (receipt.value.nomor_kuitansi || receipt.value.id) ? `No. Kuitansi: ${receipt.value.nomor_kuitansi || receipt.value.id}` : '',
        variant: cfg.variant || 'primary',
        confirmText: cfg.confirmText,
        onConfirm: async () => {
            if (cfg.isDelete) {
                const response = await receiptService.deleteReceipt(receipt.value.id);
                if (response?.success) {
                    toast.success(cfg.successMsg);
                    emit('refresh');
                    emit('close');
                }
                return;
            }

            let response;
            if (mode === 'SUBMIT_PPTK') {
                response = await receiptService.submitReceipt(receipt.value.id);
            } else if (mode === 'RECALL_DRAFT') {
                response = await receiptService.recallReceipt(receipt.value.id, cfg.payload.alasan);
            } else if (mode === 'PPTK_APPROVE') {
                response = await receiptService.approveByPptk(receipt.value.id, cfg.payload.catatan);
            }
            if (response?.success) {
                toast.success(cfg.successMsg);
                emit('refresh');
                await fetchReceiptDetail(receipt.value.id);
            }
        },
    });
}

// Aksi Pembatalan Verifikasi (khusus VERIFIKATOR / SEKMAT)
async function openRevokeModal() {
    if (!receipt.value) return;

    await confirm({
        title: 'Batalkan Hasil Verifikasi?',
        message: 'Status kuitansi akan dikembalikan ke REVISI_MAYOR, QR token dicabut, dan pagu anggaran yang terkunci akan dipulihkan.',
        variant: 'danger',
        confirmText: 'Ya, Batalkan Verifikasi',
        requireReason: true,
        reasonLabel: 'Alasan Pembatalan Verifikasi',
        reasonPlaceholder: 'Tuliskan alasan pembatalan minimal 5 karakter...',
        minReasonLength: 5,
        onConfirm: async (reason) => {
            const res = await window.axios.post(`/api/v1/verification/${receipt.value.id}/revoke`, {
                alasan: reason,
            });
            if (res?.data?.success) {
                toast.success('Hasil verifikasi berhasil dibatalkan.');
                emit('refresh');
                await fetchReceiptDetail(receipt.value.id);
            }
        },
    });
}

// Aksi Penolakan (PPTK)
async function openRejectModal() {
    if (!receipt.value) return;

    await confirm({
        title: 'Tolak Kuitansi (PPTK)?',
        message: 'Kuitansi akan dikembalikan ke DRAFT Operator & pagu anggaran kas akan dipulihkan.',
        variant: 'danger',
        confirmText: 'Tolak & Kembalikan',
        requireReason: true,
        reasonLabel: 'Alasan Penolakan',
        reasonPlaceholder: 'Tuliskan alasan penolakan minimal 5 karakter...',
        minReasonLength: 5,
        onConfirm: async (reason) => {
            const response = await receiptService.rejectByPptk(receipt.value.id, reason);
            if (response?.success) {
                toast.success('Kuitansi berhasil dikembalikan ke DRAFT Operator & pagu anggaran kas telah dipulihkan.');
                emit('refresh');
                await fetchReceiptDetail(receipt.value.id);
            }
        },
    });
}
</script>

<template>
    <div>
        <!-- Backdrop -->
        <transition
            enter-active-class="transition-opacity ease-linear duration-300"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition-opacity ease-linear duration-300"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-if="show"
                @click="closeDrawer"
                class="fixed inset-0 bg-ink/40 z-50"
            ></div>
        </transition>

        <!-- Slide-Over Drawer Panel -->
        <transition
            enter-active-class="transform transition ease-in-out duration-300 sm:duration-400"
            enter-from-class="translate-x-full"
            enter-to-class="translate-x-0"
            leave-active-class="transform transition ease-in-out duration-300 sm:duration-400"
            leave-from-class="translate-x-0"
            leave-to-class="translate-x-full"
        >
            <aside
                v-if="show"
                role="dialog"
                aria-modal="true"
                aria-labelledby="drawer-receipt-title"
                class="fixed inset-y-0 right-0 z-50 w-full max-w-2xl bg-surface shadow-floating flex flex-col border-l border-hairline"
            >
                <!-- Drawer Header -->
                <div class="px-6 py-4 bg-surface text-ink flex items-center justify-between border-b border-hairline">
                    <div>
                        <div class="flex items-center gap-2.5">
                            <h2 id="drawer-receipt-title" class="font-mono font-semibold text-base tracking-tight text-ink">
                                {{ receipt?.nomor_kuitansi || 'Memuat Data...' }}
                            </h2>
                            <GovBadge v-if="receipt" :variant="getStatusMeta(receipt.status).variant" size="sm">
                                {{ getStatusMeta(receipt.status).label }}
                            </GovBadge>
                        </div>
                        <p class="text-xs text-ink-muted mt-0.5">
                            Lembar Rincian Pre-Audit Akuntabilitas Belanja
                        </p>
                    </div>

                    <button
                        type="button"
                        @click="closeDrawer"
                        class="min-w-[44px] min-h-[44px] sm:min-w-0 sm:min-h-0 sm:w-8 sm:h-8 inline-flex items-center justify-center rounded-lg text-ink-muted hover:text-ink hover:bg-raised focus:outline-none focus-visible:ring-2 focus-visible:ring-accent transition-colors duration-150 ease-unslop"
                        title="Tutup Panel (ESC)"
                        aria-label="Tutup Panel"
                    >
                        <X class="w-4 h-4" :stroke-width="1.5" />
                    </button>
                </div>

                <!-- Drawer Body (Scrollable) -->
                <div class="flex-1 overflow-y-auto scrollbar-thin p-6 space-y-6">
                    <!-- Loading State -->
                    <div v-if="isLoading" aria-busy="true" role="status" class="py-16 flex flex-col items-center justify-center space-y-3 text-ink-muted">
                        <Loader2 class="w-6 h-6 motion-safe:animate-spin text-accent" :stroke-width="1.5" />
                        <p class="text-sm font-medium">Memuat detail kuitansi...</p>
                    </div>

                    <!-- Error State -->
                    <div v-else-if="errorMessage" role="alert" class="p-4 rounded-xl bg-semantic-danger-soft border border-semantic-danger-border text-semantic-danger text-sm">
                        <div class="font-medium flex items-center gap-2">
                            <AlertCircle class="w-4 h-4 shrink-0" :stroke-width="1.5" />
                            Gagal Memuat Kuitansi
                        </div>
                        <p class="mt-1 text-xs">{{ errorMessage }}</p>
                    </div>

                    <!-- Content State -->
                    <div v-else-if="receipt" class="space-y-6">
                        <!-- Alert SLA jika REVISI_MINOR -->
                        <div v-if="receipt.status === 'REVISI_MINOR'" class="p-4 rounded-xl bg-semantic-warning-soft border border-semantic-warning-border text-ink">
                            <div class="flex items-start gap-3">
                                <AlertTriangle class="w-5 h-5 text-semantic-warning-strong shrink-0 mt-0.5" :stroke-width="1.5" />
                                <div class="text-xs space-y-1">
                                    <div class="font-bold text-sm text-semantic-warning-strong">
                                        Perlu Tindak Lanjut Revisi Minor (SLA 2 Hari Kerja)
                                    </div>
                                    <p>Batas Waktu SLA: <span class="font-semibold">{{ formatTanggalIndo(receipt.tenggat_sla, true) }}</span></p>
                                    <p v-if="receipt.catatan_verifikasi" class="text-ink-secondary italic bg-surface/80 p-2 rounded border border-semantic-warning-border">
                                        "{{ receipt.catatan_verifikasi }}"
                                    </p>
                                </div>
                            </div>
                        </div>

                        <!-- 1. Ringkasan Pos Anggaran & Identitas Belanja -->
                        <div class="bg-raised p-4 rounded-xl border border-hairline space-y-3">
                            <h3 class="text-xs font-bold text-ink-muted ">
                                Pos Anggaran & Dokumen Belanja
                            </h3>
                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 text-xs">
                                <div>
                                    <span class="text-ink-muted block">Unit Kerja:</span>
                                    <span class="font-semibold text-ink">{{ receipt.unit_kerja?.nama_unit || receipt.rekening?.unit_kerja?.nama_unit || '-' }}</span>
                                </div>
                                <div>
                                    <span class="text-ink-muted block">Bulan Kas RAK:</span>
                                    <span class="font-semibold text-ink">Bulan {{ receipt.bulan_anggaran }} ({{ receipt.tahun_anggaran || new Date().getFullYear() }})</span>
                                </div>
                                <div class="col-span-2">
                                    <span class="text-ink-muted block">Kode & Nama Rekening:</span>
                                    <span class="font-mono font-semibold text-ink">{{ receipt.rekening?.kode_rekening }}</span>
                                    <span class="text-ink-secondary block mt-0.5">{{ receipt.rekening?.nama_rekening }}</span>
                                </div>
                                <div class="col-span-2">
                                    <span class="text-ink-muted block">Uraian Transaksi:</span>
                                    <span class="font-medium text-ink">{{ receipt.uraian }}</span>
                                </div>
                                <div>
                                    <span class="text-ink-muted block">Rekanan / Penerima:</span>
                                    <span class="font-semibold text-ink">{{ receipt.nama_penerima || '-' }}</span>
                                </div>
                                <div>
                                    <span class="text-ink-muted block">NPWP Rekanan:</span>
                                    <span class="font-mono text-ink">{{ receipt.npwp_penerima || 'Tanpa NPWP (Penalti 100%)' }}</span>
                                </div>
                            </div>
                        </div>

                        <!-- 2. Rincian Item Belanja -->
                        <div class="space-y-2">
                            <h3 class="text-xs font-bold text-ink-muted ">
                                Rincian Barang / Jasa
                            </h3>
                            <div class="border border-hairline rounded-xl overflow-x-auto">
                                <table class="min-w-full divide-y divide-hairline text-xs text-left">
                                    <thead class="bg-raised font-semibold text-ink-secondary">
                                        <tr>
                                            <th class="py-2.5 px-3">Nama Barang / Jasa</th>
                                            <th class="py-2.5 px-3 text-center">Volume</th>
                                            <th class="py-2.5 px-3 text-right">Harga Satuan (Rp)</th>
                                            <th class="py-2.5 px-3 text-right">Subtotal (Rp)</th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-hairline bg-surface">
                                        <tr v-for="(item, idx) in receipt.items" :key="idx" class="hover:bg-raised/60">
                                            <td class="py-2 px-3 font-medium text-ink">{{ item.nama_barang }}</td>
                                            <td class="py-2 px-3 text-center text-ink-secondary">{{ item.volume }} {{ item.satuan || 'Pcs' }}</td>
                                            <td class="py-2 px-3 text-right tabular-nums text-ink-secondary">{{ formatRupiah(item.harga_satuan) }}</td>
                                            <td class="py-2 px-3 text-right tabular-nums font-semibold text-ink">
                                                {{ formatRupiah(Number(item.volume) * Number(item.harga_satuan)) }}
                                            </td>
                                        </tr>
                                        <tr v-if="!receipt.items || receipt.items.length === 0">
                                            <td colspan="4" class="py-4 text-center text-ink-muted">Tidak ada item rincian.</td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <!-- 3. Rekonsiliasi Keuangan & Perhitungan Pajak -->
                        <div class="bg-raised p-4 rounded-xl border border-hairline space-y-3">
                            <h3 class="text-xs font-bold text-ink ">
                                Rekonsiliasi Keuangan & Pemotongan Pajak
                            </h3>
                            <div class="space-y-2 text-xs">
                                <div class="flex justify-between py-1 border-b border-hairline">
                                    <span class="text-ink-secondary">Nominal Bruto Belanja:</span>
                                    <span class="font-bold text-ink tabular-nums">{{ formatRupiah(receipt.nominal_bruto) }}</span>
                                </div>

                                <!-- Rincian Komponen Pajak Rekanan -->
                                <div v-for="pjk in taxDeductions" :key="pjk.id" class="flex justify-between text-ink-secondary pl-3">
                                    <span>• {{ pjk.nama_pajak }} (DPP: {{ formatRupiah(pjk.dpp) }}):</span>
                                    <span class="font-medium text-semantic-danger tabular-nums">- {{ formatRupiah(pjk.nominal) }}</span>
                                </div>

                                <div v-if="taxDeductions.length === 0" class="text-ink-muted italic text-xs pl-3">
                                    Bebas pemotongan pajak rekanan (PMK 59/2022).
                                </div>

                                <div class="flex justify-between py-1 border-b border-hairline">
                                    <span class="text-ink-secondary font-medium">Total Potongan Pajak Rekanan:</span>
                                    <span class="font-bold text-semantic-danger tabular-nums">- {{ formatRupiah(receipt.total_pajak) }}</span>
                                </div>

                                <!-- Badge Informasi Bea Meterai (Dokumen Fiskal) -->
                                <div v-if="meteraiTax || (Number(receipt.nominal_bruto) > 5000000)" class="mt-2 p-2.5 rounded-lg bg-semantic-info-soft border border-semantic-info-border text-ink flex flex-wrap items-center justify-between gap-2 text-xs">
                                    <div class="flex items-center gap-1.5 font-medium">
                                        <CheckCircle2 class="w-4 h-4 text-semantic-info shrink-0" :stroke-width="1.5" />
                                        <span>Bea Meterai Lunas (Dokumen Fisik)</span>
                                    </div>
                                    <span class="font-bold text-semantic-info bg-surface px-2 py-0.5 rounded border border-semantic-info-border text-xs">
                                        Rp 10.000 (Tidak Memotong Hak Rekanan)
                                    </span>
                                </div>

                                <div class="flex justify-between py-2 text-sm bg-accent text-white px-3 rounded-lg font-bold">
                                    <span>Nominal Pembayaran Neto:</span>
                                    <span class="tabular-nums text-accent-soft">{{ formatRupiah(receipt.nominal_neto) }}</span>
                                </div>
                            </div>
                        </div>

                        <!-- 4. Berkas Bukti & Lampiran SHA-256 -->
                        <div class="space-y-2">
                            <h3 class="text-xs font-bold text-ink-muted ">
                                Berkas Bukti & Hash SHA-256 (Anti-Duplikasi)
                            </h3>
                            <div class="space-y-1.5">
                                <div
                                    v-for="lampiran in receipt.lampiran"
                                    :key="lampiran.id"
                                    class="p-3 bg-surface rounded-lg border border-hairline text-xs flex items-center justify-between"
                                >
                                    <div class="flex items-center gap-2 max-w-sm truncate">
                                        <FileText class="w-4 h-4 text-accent shrink-0" :stroke-width="1.5" />
                                        <div class="truncate">
                                            <div class="font-medium text-ink truncate">{{ lampiran.nama_dokumen || lampiran.file_name }}</div>
                                            <div class="text-xs text-ink-muted font-mono truncate">SHA: {{ lampiran.file_hash }}</div>
                                        </div>
                                    </div>

                                    <span class="text-xs font-semibold text-semantic-success bg-semantic-success-soft px-2 py-0.5 rounded border border-semantic-success-border">
                                        Tervalidasi
                                    </span>
                                </div>

                                <div v-if="!receipt.lampiran || receipt.lampiran.length === 0" class="p-3 bg-raised rounded-lg text-center text-ink-muted text-xs">
                                    Belum ada lampiran berkas yang diunggah.
                                </div>
                            </div>
                        </div>

                        <!-- 4b. Pelaksana & Foto Keberangkatan SPPD -->
                        <div v-if="(receipt.sppd_peserta && receipt.sppd_peserta.length > 0) || receipt.sppd_foto_url" class="space-y-2">
                            <h3 class="text-xs font-bold text-ink-muted">
                                Pelaksana Perjalanan Dinas (SPPD) &amp; Foto Keberangkatan
                            </h3>
                            <div class="bg-surface rounded-lg border border-hairline divide-y divide-hairline text-xs">
                                <div
                                    v-for="peserta in receipt.sppd_peserta || []"
                                    :key="peserta.id"
                                    class="p-3 flex items-center justify-between gap-3"
                                >
                                    <div class="min-w-0">
                                        <div class="font-semibold text-ink truncate">
                                            {{ peserta.pegawai?.nama || `Pegawai #${peserta.pegawai_id}` }}
                                        </div>
                                        <div class="text-xs text-ink-muted font-mono tabular-nums">
                                            NIP {{ peserta.pegawai?.nip || '-' }} •
                                            {{ (peserta.tanggal_berangkat || '').slice(0, 10) }} s/d {{ (peserta.tanggal_pulang || '').slice(0, 10) }}
                                        </div>
                                        <div v-if="peserta.tujuan" class="text-xs text-ink-secondary mt-0.5 truncate">
                                            Tujuan: {{ peserta.tujuan }}
                                        </div>
                                    </div>
                                    <a
                                        v-if="peserta.foto_url || receipt.sppd_foto_url"
                                        :href="peserta.foto_url || receipt.sppd_foto_url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        class="shrink-0 group"
                                        title="Buka Foto Keberangkatan"
                                    >
                                        <img
                                            :src="peserta.foto_url || receipt.sppd_foto_url"
                                            :alt="`Foto Keberangkatan ${peserta.pegawai?.nama || ''}`"
                                            class="w-11 h-11 rounded-md object-cover border border-hairline group-hover:ring-2 group-hover:ring-accent"
                                        />
                                    </a>
                                </div>
                                <div v-if="receipt.sppd_foto_url && (!receipt.sppd_peserta || receipt.sppd_peserta.length === 0)" class="p-3 flex items-center justify-between">
                                    <span class="text-ink-secondary">Foto Keberangkatan Rombongan</span>
                                    <a :href="receipt.sppd_foto_url" target="_blank" rel="noopener noreferrer" class="text-accent font-medium underline">Lihat Foto</a>
                                </div>
                            </div>
                        </div>

                        <!-- 5. Jejak Audit BPK (Timeline) -->
                        <div class="space-y-3 pt-2">
                            <h3 class="text-xs font-bold text-ink-muted ">
                                Jejak Audit BPK & Riwayat Transisi Status
                            </h3>
                            <div class="bg-surface p-4 rounded-xl border border-hairline">
                                <AuditTimeline :events="receipt.riwayat || []" />
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Drawer Footer: Aksi Kontekstual Berdasarkan Role -->
                <div v-if="receipt" class="p-4 bg-raised border-t border-hairline space-y-2">
                    <div class="flex items-center justify-between gap-3">
                        <GovButton @click="closeDrawer" variant="secondary" size="sm">
                            Tutup
                        </GovButton>

                        <div class="flex flex-wrap items-center justify-end gap-2">
                            <!-- Aksi Penginput (BPP / BP / Kasubag): Edit / Revisi untuk DRAFT, REVISI_MINOR, REVISI_MAYOR -->
                            <Link
                                v-if="canMutateReceipt && ['DRAFT', 'REVISI_MINOR', 'REVISI_MAYOR'].includes(receipt.status)"
                                :href="`/receipts/${receipt.id}/edit`"
                            >
                                <GovButton variant="secondary" size="sm">
                                    Perbaiki / Revisi Kuitansi
                                </GovButton>
                            </Link>

                            <!-- Aksi Hapus Virgin Draft (ADR-007): Pembuat asli atau Verifikator -->
                            <GovButton
                                v-if="canDeleteReceipt"
                                @click="openActionModal('DELETE_DRAFT')"
                                variant="danger"
                                size="sm"
                                :disabled="isActionLoading"
                            >
                                {{ isActionLoading ? 'Memproses...' : 'Hapus Draft' }}
                            </GovButton>

                            <!-- Aksi Penginput (BPP / BP / PPTK / Kasubag): Submit jika DRAFT -->
                            <GovButton
                                v-if="canMutateReceipt && receipt.status === 'DRAFT'"
                                @click="openActionModal('SUBMIT_PPTK')"
                                variant="primary"
                                size="sm"
                                :disabled="isActionLoading"
                                class="shadow-subtle"
                            >
                                {{ isActionLoading ? 'Memproses...' : (currentUser?.can_auto_finalize_receipt ? 'Ajukan & Finalisasi' : 'Ajukan Verifikasi') }}
                            </GovButton>

                            <!-- Aksi BPP / PPTK: Self-Recall ke DRAFT jika belum masuk siklus SLA Revisi Minor -->
                            <GovButton
                                v-if="
                                    ['BPP', 'PPTK_KEC', 'VERIFIKATOR', 'SEKMAT'].includes(userRole)
                                    && canMutateReceipt
                                    && Number(receipt.user_id) === Number(currentUser?.id)
                                    && (receipt.status === 'MENUNGGU_PPTK' || (receipt.status === 'MENUNGGU_VERIFIKASI' && !receipt.tenggat_sla))
                                "
                                @click="openActionModal('RECALL_DRAFT')"
                                variant="danger"
                                size="sm"
                                :disabled="isActionLoading"
                            >
                                {{ isActionLoading ? 'Memproses...' : 'Tarik ke Draft' }}
                            </GovButton>

                            <!-- Aksi PPTK: Quick Approve & Reject jika MENUNGGU_PPTK -->
                            <template v-if="['PPTK_KEC', 'PPTK_KEL'].includes(userRole) && receipt.status === 'MENUNGGU_PPTK'">
                                <GovButton
                                    @click="openRejectModal('PPTK')"
                                    variant="danger"
                                    size="sm"
                                    :disabled="isActionLoading"
                                >
                                    Tolak / Revisi
                                </GovButton>

                                <GovButton
                                    @click="openActionModal('PPTK_APPROVE')"
                                    variant="success"
                                    size="sm"
                                    :disabled="isActionLoading"
                                >
                                    {{ isActionLoading ? 'Memproses...' : 'Setujui PPTK' }}
                                </GovButton>
                            </template>

                        <!-- Aksi Verifikator (BP Kecamatan / Kasubag Keuangan): Tautan ke Workspace Verifikasi -->
                        <Link
                            v-if="canVerifyReceipt && ['MENUNGGU_VERIFIKASI', 'REVISI_MINOR'].includes(receipt.status)"
                            :href="route('verification.workspace', receipt.id)"
                        >
                            <GovButton variant="primary" size="sm">
                                Buka Workspace Verifikasi
                            </GovButton>
                        </Link>

                        <!-- Pembatalan Verifikasi (khusus VERIFIKATOR / SEKMAT) untuk kuitansi LOLOS_VERIFIKASI -->
                        <GovButton
                            v-if="['VERIFIKATOR', 'SEKMAT'].includes(userRole) && receipt.status === 'LOLOS_VERIFIKASI'"
                            @click="openRevokeModal"
                            variant="danger"
                            size="sm"
                            :disabled="isActionLoading"
                        >
                            Batalkan Verifikasi
                        </GovButton>

                        <!-- Unduh PDF Lembar Kendali jika Lolos Verifikasi, Dibundel, atau Selesai SP2D -->
                        <GovButton
                            v-if="['LOLOS_VERIFIKASI', 'TERVERIFIKASI', 'DIBUNDEL', 'SELESAI_SP2D', 'SYNCED_SIPD'].includes(receipt.status)"
                            as="a"
                            :href="route('control-sheet.download-pdf', receipt.id)"
                            target="_blank"
                            rel="noopener noreferrer"
                            variant="secondary"
                            size="sm"
                        >
                            Unduh Lembar Kendali (PDF)
                        </GovButton>
                        </div>
                    </div>
                </div>
            </aside>
        </transition>
    </div>
</template>

