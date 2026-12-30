<script setup>
import { ref, computed, onMounted, watch } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import { Plus, Info, Trash2, CheckCircle2, FolderKanban } from 'lucide-vue-next';
import axios from 'axios';
import GovAppLayout from '@/Layouts/GovAppLayout.vue';
import GovBadge from '@/Components/UI/GovBadge.vue';
import GovButton from '@/Components/UI/GovButton.vue';
import GovModal from '@/Components/UI/GovModal.vue';
import GovSkeleton from '@/Components/UI/GovSkeleton.vue';
import { settlementService } from '@/Services/settlementService';
import { receiptService } from '@/Services/receiptService';
import { formatRupiah } from '@/Utils/currency';
import { formatApiError } from '@/Utils/apiError';
import { todayLocalIso } from '@/Utils/date';
import { useToast } from '@/Composables/useToast';
import { useConfirm } from '@/Composables/useConfirm';

const toast = useToast();
const { confirm } = useConfirm();

const page = usePage();
const currentUser = computed(() => page.props.auth?.user || {});
const userRole = computed(() => currentUser.value?.role || '');
const isKelurahanScoped = computed(() => !!currentUser.value?.is_kelurahan_scoped);
const isKelurahanBpp = computed(() => !!currentUser.value?.is_kelurahan_bpp || (userRole.value === 'BPP' && isKelurahanScoped.value));
const isLurah = computed(() => userRole.value === 'LURAH');
const isKpa = computed(() => userRole.value === 'KPA');
const isReadOnly = computed(() => Boolean(currentUser.value?.is_read_only) || isLurah.value || isKpa.value);
const isVerifikator = computed(() => ['VERIFIKATOR', 'SEKMAT'].includes(userRole.value));
const isBp = computed(() => userRole.value === 'BP');
const isBpp = computed(() => userRole.value === 'BPP' && isKelurahanScoped.value);

const canCreateBundle = computed(() => {
    if (isReadOnly.value) return false;
    return isBp.value || isBpp.value;
});

const canApprovePpk = computed(() => isVerifikator.value);

const canRecordSp2d = computed(() => {
    if (isKelurahanScoped.value || isReadOnly.value) return false;
    return isBp.value;
});

const canUnbundle = computed(() => {
    if (isReadOnly.value) return false;
    return isBp.value || isBpp.value;
});

const bundles = ref([]);
const loading = ref(true);
const showCreateModal = ref(false);
const verifiedReceipts = ref([]);
const loadingReceipts = ref(false);
const isSubmitting = ref(false);

// State Modal Pencatatan SP2D
const showSp2dModal = ref(false);
const selectedBundleForSp2d = ref(null);
const sp2dForm = ref({
    nomor_sp2d: '',
    nomor_spp: '',
    tanggal_sp2d: todayLocalIso(),
});
const isSubmittingSp2d = ref(false);

// State Modal Input Kode Billing & NTPN
const showTaxModal = ref(false);
const selectedReceiptForTax = ref(null);
const taxFormRows = ref([]);
const isSavingTax = ref(false);

function hasTaxableRows(kw) {
    return (kw?.pajak || []).some((p) => Number(p.nominal) > 0 && p.kode_pajak !== 'BEA_METERAI');
}

function getTaxSettlementBadge(kw) {
    const taxable = (kw?.pajak || []).filter((p) => Number(p.nominal) > 0 && p.kode_pajak !== 'BEA_METERAI');
    if (taxable.length === 0) {
        return { label: 'Non-Pajak / Meterai', class: 'bg-raised text-ink-secondary' };
    }
    const allSettled = taxable.every((p) => Boolean(p.ntpn && String(p.ntpn).trim() !== ''));
    return allSettled
        ? { label: 'NTPN Terverifikasi', class: 'bg-semantic-success-soft text-semantic-success' }
        : { label: 'Belum Setor NTPN', class: 'bg-semantic-warning-soft text-semantic-warning-strong' };
}

function openTaxModal(kw) {
    selectedReceiptForTax.value = kw;
    taxFormRows.value = (kw?.pajak || [])
        .filter((p) => Number(p.nominal) > 0 && p.kode_pajak !== 'BEA_METERAI')
        .map((p) => ({
            kuitansi_pajak_id: p.id,
            kode_pajak: p.kode_pajak,
            nama_pajak: p.nama_pajak,
            nominal: p.nominal,
            kode_billing: p.kode_billing || '',
            ntpn: p.ntpn || '',
            tanggal_setor: p.tanggal_setor || todayLocalIso(),
            bukti_setor_path: p.bukti_setor_path || null,
            file: null,
        }));
    showTaxModal.value = true;
}

async function submitTaxSettlement() {
    if (!selectedReceiptForTax.value) return;
    const validRows = taxFormRows.value.filter((r) => r.ntpn.trim() !== '');
    if (validRows.length === 0) {
        toast.error('NTPN Wajib Diisi', 'Isi minimal satu nomor NTPN sebelum menyimpan.');
        return;
    }

    isSavingTax.value = true;
    try {
        const fd = new FormData();
        validRows.forEach((row, idx) => {
            fd.append(`settlements[${idx}][kuitansi_pajak_id]`, row.kuitansi_pajak_id);
            fd.append(`settlements[${idx}][kode_billing]`, row.kode_billing.trim());
            fd.append(`settlements[${idx}][ntpn]`, row.ntpn.trim());
            if (row.tanggal_setor) {
                fd.append(`settlements[${idx}][tanggal_setor]`, row.tanggal_setor);
            }
            if (row.file) {
                fd.append(`settlements[${idx}][bukti_setor]`, row.file);
            }
        });

        await receiptService.saveTaxSettlement(selectedReceiptForTax.value.kuitansi_id || selectedReceiptForTax.value.id, fd);
        toast.success('NTPN Tersimpan', 'Data Kode Billing & NTPN berhasil diperbarui.');
        showTaxModal.value = false;
        await loadBundles();
    } catch (err) {
        toast.error('Gagal Menyimpan NTPN', err.response?.data?.error?.message || err.response?.data?.message || 'Terjadi kesalahan saat menyimpan data setoran pajak.');
    } finally {
        isSavingTax.value = false;
    }
}

const newBundleForm = ref({
    jenis_bundel: 'SPP_GU',
    tahun_anggaran: new Date().getFullYear(),
    bulan_periode: new Date().getMonth() + 1,
    nomor_spp_sipd: '',
    selected_kuitansi_ids: [],
});

onMounted(async () => {
    await loadBundles();
});

async function loadBundles() {
    loading.value = true;
    try {
        bundles.value = await settlementService.getBundles();
    } catch (err) {
        toast.error('Gagal Memuat Bundel', formatApiError(err, 'Tidak dapat memuat daftar bundel dari server.'));
    } finally {
        loading.value = false;
    }
}

async function loadVerifiedReceipts() {
    loadingReceipts.value = true;
    try {
        const res = await axios.get('/api/v1/receipts', {
            params: {
                status: 'LOLOS_VERIFIKASI',
                tahun_anggaran: newBundleForm.value.tahun_anggaran,
                per_page: 100,
            },
        });
        const payload = res.data?.data;
        const rows = Array.isArray(payload?.data) ? payload.data : (Array.isArray(payload) ? payload : []);
        verifiedReceipts.value = rows.filter((item) => item.status === 'LOLOS_VERIFIKASI');
    } catch (err) {
        verifiedReceipts.value = [];
        toast.error('Gagal Memuat Kuitansi', formatApiError(err, 'Tidak dapat memuat kuitansi lolos verifikasi.'));
    } finally {
        loadingReceipts.value = false;
    }
}

watch(
    () => newBundleForm.value.tahun_anggaran,
    async () => {
        if (!showCreateModal.value) return;
        newBundleForm.value.selected_kuitansi_ids = [];
        await loadVerifiedReceipts();
    }
);

async function openCreateModal() {
    newBundleForm.value.selected_kuitansi_ids = [];
    newBundleForm.value.nomor_spp_sipd = '';
    if (isKelurahanBpp.value) {
        newBundleForm.value.jenis_bundel = 'LPJ_BPP';
    } else {
        newBundleForm.value.jenis_bundel = 'SPP_GU';
    }
    showCreateModal.value = true;
    await loadVerifiedReceipts();
}

async function handleCreateBundle() {
    if (newBundleForm.value.selected_kuitansi_ids.length === 0) {
        toast.error('Kuitansi Belum Dipilih', 'Pilih minimal satu kuitansi lolos verifikasi untuk dibundel.');
        return;
    }

    isSubmitting.value = true;
    try {
        const res = await settlementService.createBundle({
            jenis_bundel: newBundleForm.value.jenis_bundel,
            tahun_anggaran: newBundleForm.value.tahun_anggaran,
            bulan_periode: newBundleForm.value.bulan_periode,
            nomor_spp_sipd: newBundleForm.value.nomor_spp_sipd,
            kuitansi_ids: newBundleForm.value.selected_kuitansi_ids,
        });
        showCreateModal.value = false;
        newBundleForm.value.selected_kuitansi_ids = [];
        newBundleForm.value.nomor_spp_sipd = '';
        await loadBundles();
        toast.success('Bundel Dibuat', res.message || 'Bundel berhasil dibuat.');
    } catch (err) {
        toast.error('Gagal Membuat Bundel', formatApiError(err, 'Gagal membuat bundel SPP.'));
    } finally {
        isSubmitting.value = false;
    }
}

function openSp2dModal(bundle) {
    selectedBundleForSp2d.value = bundle;
    sp2dForm.value = {
        nomor_sp2d: '',
        nomor_spp: bundle.nomor_spp || bundle.nomor_spp_sipd || '',
        tanggal_sp2d: todayLocalIso(),
    };
    showSp2dModal.value = true;
}

function closeSp2dModal() {
    showSp2dModal.value = false;
    selectedBundleForSp2d.value = null;
}

async function handleRecordSp2d() {
    const trimmedNomorSp2d = sp2dForm.value.nomor_sp2d?.trim() || '';
    if (!trimmedNomorSp2d) {
        toast.error('Nomor SP2D Wajib', 'Nomor SP2D SIPD-RI wajib diisi.');
        return;
    }

    const bundleId = selectedBundleForSp2d.value?.id;
    if (!bundleId) return;

    await confirm({
        title: 'Konfirmasi Pembukuan SP2D',
        message: `Catat SP2D ${trimmedNomorSp2d}? Tindakan ini akan memindahkan anggaran terkunci menjadi realisasi belanja definitif di sistem.`,
        variant: 'primary',
        confirmText: 'Ya, Catat SP2D',
        onConfirm: async () => {
            isSubmittingSp2d.value = true;
            try {
                const payload = {
                    ...sp2dForm.value,
                    nomor_sp2d: trimmedNomorSp2d,
                    nomor_spp: sp2dForm.value.nomor_spp?.trim() || '',
                };
                const res = await settlementService.recordSp2d(bundleId, payload);
                closeSp2dModal();
                toast.success('SP2D Dicatat', res.message || 'Nomor SP2D SIPD-RI berhasil dicatat.');
                await loadBundles();
            } finally {
                isSubmittingSp2d.value = false;
            }
        },
    });
}

const showSoftWarningModal = ref(false);
const softWarningBundle = ref(null);
const softWarningMissingDocs = ref([]);
const isSubmittingSoftWarning = ref(false);
const loadingSubmitPpkId = ref(null);

function safeExternalUrl(url) {
    const s = String(url || '').trim();
    return /^https:\/\//i.test(s) ? s : '#';
}

async function openSubmitPpkModal(bundle) {
    if (loadingSubmitPpkId.value === bundle.id) return;
    loadingSubmitPpkId.value = bundle.id;
    let targetBundle = bundle;
    try {
        const fresh = await settlementService.getBundleDetail(bundle.id);
        if (fresh) targetBundle = fresh;
    } catch {
        // Fallback ke state lokal jika fetch detail gagal
    } finally {
        loadingSubmitPpkId.value = null;
    }

    const checklist = targetBundle.checklist_bagian_a || [];
    const missing = checklist.filter((doc) => doc.required && !doc.uploaded_file);

    if (missing.length > 0) {
        softWarningBundle.value = targetBundle;
        softWarningMissingDocs.value = missing;
        showSoftWarningModal.value = true;
        return;
    }

    await confirm({
        title: 'Ajukan Bundel ke PPK',
        message: `Ajukan bundel ${targetBundle.nomor_spp || targetBundle.nomor_bundel} ke PPK untuk pengesahan sebelum pencatatan SP2D?`,
        variant: 'primary',
        confirmText: 'Ajukan ke PPK',
        onConfirm: async () => {
            const res = await settlementService.submitPpk(targetBundle.id);
            toast.success('Diajukan ke PPK', res.message || 'Bundel berhasil diajukan ke PPK.');
            await loadBundles();
        },
    });
}

async function confirmSoftWarningSubmit() {
    if (!softWarningBundle.value) return;
    isSubmittingSoftWarning.value = true;
    try {
        const res = await settlementService.submitPpk(softWarningBundle.value.id);
        showSoftWarningModal.value = false;
        softWarningBundle.value = null;
        softWarningMissingDocs.value = [];
        toast.success('Diajukan ke PPK', res.message || 'Bundel berhasil diajukan ke PPK.');
        await loadBundles();
    } catch (err) {
        toast.error('Gagal Mengajukan', formatApiError(err, 'Gagal mengajukan bundel ke PPK.'));
    } finally {
        isSubmittingSoftWarning.value = false;
    }
}

const showApprovePpkModal = ref(false);
const selectedBundleForPpk = ref(null);
const ppkChecklistItems = ref([]);
const isSubmittingApprovePpk = ref(false);

function openApprovePpkModal(bundle) {
    selectedBundleForPpk.value = bundle;
    ppkChecklistItems.value = (bundle.checklist_bagian_a || []).map((doc) => ({
        id: doc.id,
        name: doc.name,
        required: Boolean(doc.required),
        has_upload: Boolean(doc.uploaded_file),
        checked: Boolean(doc.checked || doc.uploaded_file),
    }));
    showApprovePpkModal.value = true;
}

function closeApprovePpkModal() {
    showApprovePpkModal.value = false;
    selectedBundleForPpk.value = null;
    ppkChecklistItems.value = [];
}

async function handleApprovePpk() {
    if (!selectedBundleForPpk.value) return;
    isSubmittingApprovePpk.value = true;
    try {
        const res = await settlementService.approvePpk(
            selectedBundleForPpk.value.id,
            ppkChecklistItems.value.map((d) => ({ id: d.id, checked: Boolean(d.checked) })),
        );
        toast.success('Disahkan PPK', res.message || 'Bundel berhasil disahkan PPK.');
        closeApprovePpkModal();
        await loadBundles();
    } catch (err) {
        toast.error('Gagal Mengesahkan', formatApiError(err, 'Gagal mengesahkan bundel sebagai PPK.'));
    } finally {
        isSubmittingApprovePpk.value = false;
    }
}

async function openRejectPpkModal(bundle) {
    await confirm({
        title: 'Kembalikan Bundel ke Draft',
        message: `Kembalikan bundel ${bundle.nomor_spp || bundle.nomor_bundel} ke status Draft untuk direvisi oleh Operator?`,
        variant: 'danger',
        confirmText: 'Kembalikan ke Draft',
        onConfirm: async () => {
            const res = await settlementService.rejectPpk(bundle.id, 'Dikembalikan oleh PPK untuk perbaikan.');
            toast.success('Dikembalikan ke Draft', res.message || 'Bundel berhasil dikembalikan ke Draft.');
            await loadBundles();
        },
    });
}

async function handleUnbundle(bundle, kw) {
    const nomor = kw.nomor_kuitansi || kw.id || kw.kuitansi_id;
    const kuitansiId = kw.kuitansi_id || kw.id;

    await confirm({
        title: `Keluarkan Kuitansi ${nomor}`,
        message: `Masukkan alasan mengeluarkan kuitansi ${nomor} dari bundel ini. Status kuitansi akan kembali menjadi Lolos Verifikasi.`,
        variant: 'danger',
        confirmText: 'Keluarkan Kuitansi',
        requireReason: true,
        reasonLabel: 'Alasan Pengeluaran Kuitansi',
        reasonPlaceholder: 'Tuliskan alasan pengeluaran kuitansi dari bundel...',
        minReasonLength: 3,
        onConfirm: async (reason) => {
            const res = await settlementService.unbundleReceipt(bundle.id, kuitansiId, reason);
            toast.success('Kuitansi Dikeluarkan', res.message || 'Kuitansi berhasil dikeluarkan dari bundel.');
            await loadBundles();
        },
    });
}

const BUNDLE_STATUS_VARIANTS = {
    'DRAFT': 'neutral',
    'MENUNGGU_PPK': 'warning',
    'DISETUJUI_PPK': 'success',
    'SYNCED_SIPD': 'primary',
};

const BUNDLE_STATUS_LABELS = {
    'DRAFT': 'Konsep Bundel',
    'MENUNGGU_PPK': 'Menunggu Pengesahan PPK',
    'DISETUJUI_PPK': 'Disetujui PPK',
    'SYNCED_SIPD': 'Terverifikasi SIPD-RI',
};

const uploadingDocKey = ref(null);

async function handleUploadBundleDoc(bundle, doc, event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;

    const key = `${bundle.id}:${doc.id}`;
    uploadingDocKey.value = key;
    try {
        await settlementService.uploadDocument(bundle.id, doc.id, file);
        toast.success('Berkas Diunggah', `${doc.name} berhasil diunggah.`);
        await loadBundles();
    } catch (err) {
        toast.error('Gagal Unggah', formatApiError(err, 'Gagal mengunggah dokumen bundel.'));
    } finally {
        uploadingDocKey.value = null;
    }
}

const showDocLinkModal = ref(false);
const docLinkTarget = ref(null);
const docLinkUrl = ref('');
const isSavingDocLink = ref(false);

function openDocLinkModal(bundle, doc) {
    docLinkTarget.value = { bundle, doc };
    docLinkUrl.value = '';
    showDocLinkModal.value = true;
}

function closeDocLinkModal() {
    showDocLinkModal.value = false;
    docLinkTarget.value = null;
    docLinkUrl.value = '';
}

async function submitDocLink() {
    const target = docLinkTarget.value;
    const trimmedUrl = docLinkUrl.value.trim();
    if (!target) return;

    if (!/^https:\/\/.+/i.test(trimmedUrl)) {
        toast.error('URL Tidak Valid', 'Tautan eksternal wajib diawali dengan https:// (mis. Google Drive).');
        return;
    }

    isSavingDocLink.value = true;
    try {
        await settlementService.uploadDocumentLink(target.bundle.id, target.doc.id, trimmedUrl);
        toast.success('Link Disimpan', `Tautan ${target.doc.name} berhasil disimpan.`);
        closeDocLinkModal();
        await loadBundles();
    } catch (err) {
        toast.error('Gagal Menyimpan Link', formatApiError(err, 'Gagal menyimpan tautan dokumen bundel.'));
    } finally {
        isSavingDocLink.value = false;
    }
}

async function handleDeleteBundleDoc(bundle, doc) {
    await confirm({
        title: 'Hapus Berkas Dokumen',
        message: `Hapus berkas "${doc.uploaded_file?.file_name || doc.name}" dari bundel ini?`,
        variant: 'danger',
        confirmText: 'Ya, Hapus',
        onConfirm: async () => {
            await settlementService.deleteDocument(bundle.id, doc.id);
            toast.success('Berkas Dihapus', 'Berkas dokumen berhasil dihapus.');
            await loadBundles();
        },
    });
}
</script>

<template>
    <Head :title="isKelurahanScoped ? 'Bundel LPJ BPP Kelurahan' : 'Bundel SPJ & Pengesahan SPP'" />

    <GovAppLayout>
        <template #header>
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h1 class="text-lg font-bold text-ink flex items-center gap-2">
                        <span>{{ isKelurahanScoped ? 'Pengelompokan Bundel LPJ BPP' : 'Pengelompokan Bundel SPJ (Two-Tier Settlement)' }}</span>
                        <span class="text-xs px-2.5 py-0.5 rounded-md font-semibold bg-accent-soft text-ink border border-accent-border">
                            {{ isKelurahanScoped ? 'Tier 2 Pertanggungjawaban BPP' : 'Tier 2 Pengesahan' }}
                        </span>
                    </h1>
                    <p class="text-xs text-ink-muted mt-1">
                        {{ isKelurahanScoped
                            ? 'Penyatuan kuitansi-kuitansi yang telah Lolos Verifikasi menjadi berkas bundel Laporan Pertanggungjawaban (LPJ-BPP) Kelurahan'
                            : 'Penyatuan kuitansi-kuitansi yang telah Lolos Verifikasi menjadi berkas bundel pengesahan SPP-GU / TU / LS' }}
                    </p>
                </div>
                <GovButton v-if="canCreateBundle" variant="primary" size="sm" @click="openCreateModal">
                    <Plus class="w-4 h-4 mr-1.5" :stroke-width="1.5" />
                    {{ isKelurahanBpp ? 'Buat Bundel LPJ-BPP Baru' : 'Buat Bundel SPP Baru' }}
                </GovButton>
            </div>
        </template>

        <div class="space-y-6">
            <!-- Informasi Two-Tier Model / LPJ-BPP -->
            <div class="p-4 bg-semantic-info-soft border border-semantic-info-border rounded-xl text-ink text-xs flex items-start gap-3">
                <Info class="w-5 h-5 text-semantic-info shrink-0 mt-0.5" :stroke-width="1.5" />
                <div v-if="isKelurahanScoped">
                    <strong>Prinsip Pertanggungjawaban LPJ-BPP:</strong> Kuitansi transaksi atomik (Tier 1) yang telah terbit Lembar Kendali Verifikasinya dihimpun menjadi berkas LPJ-BPP Kelurahan untuk disampaikan dan disahkan oleh Bendahara Pengeluaran SKPD Kecamatan Tarogong Kidul.
                </div>
                <div v-else>
                    <strong>Prinsip Two-Tier Settlement Model:</strong> Kuitansi transaksi atomik (Tier 1) yang telah terbit Lembar Kendali Verifikasinya dihimpun bersama 9 Dokumen Wajib Bagian A (Tier 2: NPD, Pengantar SPJ, BAP Kas, Register Penutupan Kas, Lap. Pengeluaran, SPJ Fungsional, BKU, BP Pajak, Rekening Koran) sebelum diajukan sinkronisasi ke SIPD-RI.
                </div>
            </div>

            <!-- Loading State -->
            <div v-if="loading" aria-busy="true" class="space-y-4">
                <GovSkeleton class="h-44 w-full rounded-xl" />
                <GovSkeleton class="h-44 w-full rounded-xl" />
            </div>

            <!-- Empty State -->
            <div v-else-if="bundles.length === 0" class="bg-surface rounded-xl border border-hairline p-10 text-center shadow-subtle">
                <div class="w-11 h-11 rounded-xl bg-raised border border-hairline flex items-center justify-center mx-auto text-ink-muted">
                    <FolderKanban class="w-5 h-5" :stroke-width="1.5" />
                </div>
                <h2 class="mt-3 text-sm font-semibold text-ink">Belum ada bundel {{ isKelurahanScoped ? 'LPJ-BPP' : 'SPP' }}</h2>
                <p class="mt-1 text-xs text-ink-muted max-w-md mx-auto">
                    Kuitansi yang telah Lolos Verifikasi dapat dihimpun menjadi bundel pengesahan di sini.
                </p>
            </div>

            <!-- List Bundel Cards -->
            <template v-else>
            <div v-for="bundle in bundles" :key="bundle.id" class="bg-surface rounded-xl border border-hairline shadow-subtle overflow-hidden">
                <div class="bg-raised p-5 border-b border-hairline flex flex-col md:flex-row md:items-center md:justify-between gap-4">
                    <div>
                        <div class="flex items-center gap-2">
                            <span class="px-2 py-0.5 rounded text-xs font-bold bg-accent text-white font-mono">
                                {{ bundle.jenis || bundle.jenis_bundel }}
                            </span>
                            <h2 class="text-sm font-bold text-ink">{{ bundle.nomor_spp || bundle.nomor_bundel }}</h2>
                            <GovBadge :variant="BUNDLE_STATUS_VARIANTS[bundle.status || bundle.status_bundel] || 'neutral'">
                                {{ BUNDLE_STATUS_LABELS[bundle.status || bundle.status_bundel] || (bundle.status || bundle.status_bundel || '-') }}
                            </GovBadge>
                        </div>
                        <p class="text-xs text-ink-muted mt-1">
                            Unit: {{ bundle.unit || 'Kecamatan Tarogong Kidul' }} • Periode: {{ bundle.periode || '-' }}
                        </p>
                    </div>

                    <div class="text-right">
                        <div class="text-xs text-ink-muted">Total Nominal Bundel</div>
                        <div class="text-lg font-semibold text-ink tabular-nums">
                            {{ formatRupiah(bundle.total_nominal || bundle.total_bruto) }}
                        </div>
                    </div>
                </div>

                <div class="p-5 grid grid-cols-1 md:grid-cols-2 gap-6">
                    <!-- Sisi Kiri: Daftar Dokumen Kelengkapan Bundel (Bagian A) -->
                    <div>
                        <h3 class="text-xs font-bold text-ink mb-2.5">
                            Kelengkapan Dokumen Bundel SPJ (Bagian A)
                        </h3>
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 text-xs">
                            <div
                                v-for="(doc, idx) in (bundle.checklist_bagian_a || [])"
                                :key="doc.id || doc.name || idx"
                                class="p-2.5 rounded-lg border border-hairline bg-raised space-y-1.5"
                            >
                                <div class="flex items-start justify-between gap-2">
                                    <span class="text-ink font-medium leading-snug">{{ doc.name }}</span>
                                    <span
                                        class="px-1.5 py-0.5 rounded text-xs font-semibold shrink-0"
                                        :class="doc.required ? 'bg-semantic-danger-soft text-semantic-danger' : 'bg-surface text-ink-secondary border border-hairline'"
                                    >
                                        {{ doc.required ? 'Wajib' : 'Opsional' }}
                                    </span>
                                </div>

                                <div class="flex items-center justify-between gap-2 pt-0.5">
                                    <template v-if="doc.uploaded_file">
                                        <div class="flex items-center gap-1.5 min-w-0">
                                            <span
                                                v-if="doc.uploaded_file.source_type === 'LINK'"
                                                class="px-1.5 py-0.5 rounded text-xs font-semibold bg-semantic-info-soft text-semantic-info shrink-0"
                                            >
                                                LINK EKSTERNAL
                                            </span>
                                            <a
                                                :href="doc.uploaded_file.source_type === 'LINK' ? safeExternalUrl(doc.uploaded_file.external_url) : doc.uploaded_file.preview_url"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                class="text-xs font-semibold text-accent hover:underline truncate max-w-[150px]"
                                                :title="doc.uploaded_file.source_type === 'LINK' ? doc.uploaded_file.external_url : doc.uploaded_file.file_name"
                                            >
                                                {{ doc.uploaded_file.source_type === 'LINK' ? `Buka Dokumen (${doc.uploaded_file.file_name})` : `Lihat Berkas (${doc.uploaded_file.file_name})` }}
                                            </a>
                                        </div>
                                        <button
                                            v-if="canCreateBundle && (bundle.status || bundle.status_bundel) === 'DRAFT'"
                                            type="button"
                                            @click="handleDeleteBundleDoc(bundle, doc)"
                                            class="text-xs font-semibold text-semantic-danger hover:underline shrink-0 px-1 py-0.5"
                                        >
                                            Hapus
                                        </button>
                                    </template>
                                    <template v-else>
                                        <span class="text-xs text-ink-muted italic">Belum diunggah</span>
                                        <div
                                            v-if="canCreateBundle && (bundle.status || bundle.status_bundel) === 'DRAFT'"
                                            class="flex items-center gap-2 shrink-0"
                                        >
                                            <label class="text-xs font-semibold text-accent hover:underline cursor-pointer focus-within:ring-2 focus-within:ring-accent rounded">
                                                <span>{{ uploadingDocKey === `${bundle.id}:${doc.id}` ? 'Mengunggah...' : 'Unggah' }}</span>
                                                <input
                                                    type="file"
                                                    accept=".pdf,.jpg,.jpeg,.png"
                                                    class="sr-only"
                                                    :disabled="uploadingDocKey === `${bundle.id}:${doc.id}`"
                                                    @change="(e) => handleUploadBundleDoc(bundle, doc, e)"
                                                />
                                            </label>
                                            <span class="text-hairline">|</span>
                                            <button
                                                type="button"
                                                @click="openDocLinkModal(bundle, doc)"
                                                class="text-xs font-semibold text-semantic-info hover:underline"
                                            >
                                                Sisipkan Link
                                            </button>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Sisi Kanan: Kuitansi-Kuitansi yang Tergabung -->
                    <div>
                        <h3 class="text-xs font-bold text-ink mb-2.5 flex items-center justify-between">
                            <span>Daftar Kuitansi Tergabung (Tier 1)</span>
                            <span class="text-ink-muted text-xs">{{ (bundle.kuitansi_list || bundle.items || []).length }} Bukti Kuitansi</span>
                        </h3>
                        <div class="space-y-2">
                            <div
                                v-for="kw in (bundle.kuitansi_list || bundle.items || [])"
                                :key="kw.id"
                                class="p-2.5 rounded-lg border border-hairline flex items-center justify-between text-xs hover:border-hairline transition-colors"
                            >
                                <div class="flex-1 min-w-0 pr-2">
                                    <div class="font-bold text-ink flex items-center gap-1.5 flex-wrap">
                                        <span>{{ kw.id || kw.nomor_kuitansi }}</span>
                                        <span class="text-xs bg-raised text-ink-secondary px-1.5 py-0.5 rounded font-mono">
                                            {{ kw.kategori || 'B.1' }}
                                        </span>
                                        <span
                                            :class="['text-xs px-1.5 py-0.5 rounded font-semibold', getTaxSettlementBadge(kw).class]"
                                        >
                                            {{ getTaxSettlementBadge(kw).label }}
                                        </span>
                                    </div>
                                    <p class="text-xs text-ink-muted truncate max-w-xs">{{ kw.uraian || kw.uraian_belanja }}</p>
                                </div>
                                <div class="flex items-center gap-2 shrink-0">
                                    <button
                                        v-if="hasTaxableRows(kw) && !['DISETUJUI_PPK', 'SYNCED_SIPD'].includes(bundle.status || bundle.status_bundel) && !isReadOnly"
                                        type="button"
                                        @click="openTaxModal(kw)"
                                        class="px-2 py-1 rounded text-xs font-semibold border border-accent-border bg-accent-soft text-accent hover:bg-accent-soft transition-colors"
                                    >
                                        Input NTPN
                                    </button>
                                    <div class="text-right">
                                        <div class="font-bold text-ink tabular-nums">{{ formatRupiah(kw.nominal || kw.nominal_bruto) }}</div>
                                        <span class="text-xs text-semantic-success font-medium">Lolos Verifikasi</span>
                                    </div>
                                    <button
                                        v-if="canUnbundle && (bundle.status || bundle.status_bundel) === 'DRAFT'"
                                        type="button"
                                        @click="handleUnbundle(bundle, kw)"
                                        title="Keluarkan dari bundel ini"
                                        aria-label="Keluarkan dari bundel ini"
                                        class="min-w-[44px] min-h-[44px] sm:min-w-0 sm:min-h-0 sm:p-1.5 inline-flex items-center justify-center rounded text-semantic-danger hover:bg-semantic-danger-soft transition-colors"
                                    >
                                        <Trash2 class="w-4 h-4" :stroke-width="1.5" />
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="px-5 py-3 bg-raised border-t border-hairline flex items-center justify-between text-xs flex-wrap gap-2">
                    <div class="flex items-center gap-2">
                        <span class="text-ink-muted text-xs">
                            Status:
                            <strong v-if="bundle.status === 'SYNCED_SIPD'" class="text-semantic-success">
                                Anggaran Telah Cair Definitif (SP2D: {{ bundle.nomor_sipd || bundle.nomor_sp2d_sipd }})
                            </strong>
                            <strong v-else class="text-ink-secondary">
                                {{ isKelurahanScoped ? 'Siap Pengesahan oleh Bendahara Pengeluaran Kecamatan' : 'Siap Pengesahan & Pencatatan SP2D SIPD-RI' }}
                            </strong>
                        </span>
                    </div>
                    <div class="flex items-center gap-2">
                        <template v-if="(bundle.status || bundle.status_bundel) === 'DRAFT'">
                            <GovButton
                                v-if="canCreateBundle"
                                variant="primary"
                                size="sm"
                                :loading="loadingSubmitPpkId === bundle.id"
                                :disabled="loadingSubmitPpkId === bundle.id"
                                @click="openSubmitPpkModal(bundle)"
                            >
                                Ajukan ke PPK
                            </GovButton>
                        </template>
                        <template v-else-if="(bundle.status || bundle.status_bundel) === 'MENUNGGU_PPK'">
                            <div v-if="canApprovePpk" class="flex flex-wrap items-center gap-2">
                                <GovButton
                                    variant="secondary"
                                    size="sm"
                                    @click="openRejectPpkModal(bundle)"
                                >
                                    Kembalikan ke Draft (Revisi)
                                </GovButton>
                                <GovButton
                                    variant="primary"
                                    size="sm"
                                    @click="openApprovePpkModal(bundle)"
                                >
                                    Sahkan Bundel (PPK)
                                </GovButton>
                            </div>
                            <span v-else class="text-xs text-semantic-warning-strong font-medium italic">
                                Menunggu pengesahan PPK (Verifikator)
                            </span>
                        </template>
                        <template v-else-if="(bundle.status || bundle.status_bundel) === 'DISETUJUI_PPK'">
                            <GovButton
                                v-if="canRecordSp2d"
                                variant="success"
                                size="sm"
                                @click="openSp2dModal(bundle)"
                            >
                                <CheckCircle2 class="w-3.5 h-3.5 mr-1" :stroke-width="1.5" />
                                Catat SP2D SIPD-RI
                            </GovButton>
                            <span v-else-if="isKelurahanScoped" class="text-xs text-ink-muted italic">
                                Pencatatan SP2D dilakukan oleh BP Kecamatan
                            </span>
                            <span v-else-if="isReadOnly" class="text-xs text-ink-muted italic">
                                Mode Monitoring (Read-Only)
                            </span>
                        </template>
                        <span
                            v-else-if="(bundle.status || bundle.status_bundel) === 'SYNCED_SIPD'"
                            class="inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-xs font-semibold bg-semantic-success-soft text-semantic-success border border-semantic-success-border"
                        >
                            Realisasi Definitif Selesai
                        </span>
                    </div>
                </div>
            </div>
            </template>
        </div>

        <!-- Modal Buat Bundel SPP / LPJ-BPP Baru -->
        <GovModal
            :show="showCreateModal"
            :title="isKelurahanBpp ? 'Penyatuan Bundel LPJ-BPP Baru (Kelurahan)' : 'Penyatuan Bundel SPP Baru (Two-Tier Model)'"
            max-width="2xl"
            @close="showCreateModal = false"
        >
            <div class="space-y-4 text-xs">
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div>
                        <label for="bundle-jenis" class="block font-bold text-ink mb-1">
                            {{ isKelurahanBpp ? 'Jenis Pertanggungjawaban *' : 'Jenis Pengajuan SPP *' }}
                        </label>
                        <select id="bundle-jenis" v-model="newBundleForm.jenis_bundel" class="w-full text-xs rounded-lg border-hairline py-2 px-3" :disabled="isKelurahanBpp">
                            <option v-if="isKelurahanBpp" value="LPJ_BPP">LPJ-BPP (Laporan Pertanggungjawaban BPP Kelurahan)</option>
                            <template v-else>
                                <option value="SPP_GU">SPP-GU (Ganti Uang Persediaan)</option>
                                <option value="SPP_TU">SPP-TU (Tambah Uang)</option>
                                <option value="SPP_LS">SPP-LS (Langsung)</option>
                            </template>
                        </select>
                    </div>
                    <div>
                        <label for="bundle-tahun-anggaran" class="block font-bold text-ink mb-1">
                            Tahun Anggaran *
                        </label>
                        <input
                            id="bundle-tahun-anggaran"
                            v-model.number="newBundleForm.tahun_anggaran"
                            type="number"
                            min="2020"
                            max="2100"
                            class="w-full text-xs rounded-lg border-hairline py-2 px-3 tabular-nums"
                        />
                    </div>
                    <div>
                        <label for="bundle-nomor-spp" class="block font-bold text-ink mb-1">
                            {{ isKelurahanBpp ? 'Nomor Referensi LPJ-BPP' : 'Nomor Referensi SPP SIPD-RI' }}
                        </label>
                        <input
                            id="bundle-nomor-spp"
                            v-model="newBundleForm.nomor_spp_sipd"
                            type="text"
                            :placeholder="isKelurahanBpp ? 'Contoh: 001/LPJ-BPP/PATARUMAN/2026' : 'Contoh: 0012/SPP-GU/TARKID/2026'"
                            class="w-full text-xs rounded-lg border-hairline py-2 px-3"
                        />
                    </div>
                </div>

                <div>
                    <div class="font-bold text-ink mb-1.5 flex items-center justify-between">
                        <span>Pilih Kuitansi Lolos Verifikasi (Tier 1) *</span>
                        <span class="text-ink-muted font-normal">Hanya kuitansi yang sah bertanda Lolos</span>
                    </div>

                    <div v-if="loadingReceipts" class="p-6 text-center text-ink-muted">
                        Memuat kuitansi lolos verifikasi...
                    </div>
                    <div v-else-if="verifiedReceipts.length === 0" class="p-6 text-center text-ink-muted bg-raised rounded-lg border border-hairline">
                        Belum ada kuitansi baru berstatus LOLOS_VERIFIKASI untuk dibundel.
                    </div>
                    <div v-else class="max-h-60 overflow-y-auto scrollbar-thin space-y-2 border border-hairline rounded-lg p-2">
                        <label
                            v-for="rec in verifiedReceipts"
                            :key="rec.kuitansi_id || rec.id"
                            class="flex items-center justify-between p-2.5 rounded bg-raised hover:bg-raised cursor-pointer border border-hairline"
                        >
                            <div class="flex items-center gap-3">
                                <input
                                    type="checkbox"
                                    :value="rec.kuitansi_id || rec.id"
                                    v-model="newBundleForm.selected_kuitansi_ids"
                                    class="rounded text-ink focus:ring-accent"
                                />
                                <div>
                                    <div class="font-bold text-ink">{{ rec.nomor_kuitansi || rec.id }}</div>
                                    <div class="text-xs text-ink-muted">{{ rec.uraian_belanja || rec.uraian }}</div>
                                </div>
                            </div>
                            <div class="font-bold text-ink tabular-nums">
                                {{ formatRupiah(rec.nominal_bruto || rec.nominal) }}
                            </div>
                        </label>
                    </div>
                </div>
            </div>

            <template #footer>
                <GovButton variant="secondary" size="sm" @click="showCreateModal = false">Batal</GovButton>
                <GovButton variant="primary" size="sm" :loading="isSubmitting" @click="handleCreateBundle">
                    Sahkan & Simpan Bundel
                </GovButton>
            </template>
        </GovModal>

        <!-- Modal Pencatatan Nomor SP2D SIPD-RI (Camat / KPA) -->
        <GovModal
            :show="showSp2dModal"
            max-width="lg"
            @close="closeSp2dModal"
        >
            <template #header>
                <div>
                    <h2 class="text-base font-bold text-ink">Pencatatan Realisasi SP2D SIPD-RI</h2>
                    <p class="text-xs text-ink-muted mt-0.5 font-mono">
                        Bundel: {{ selectedBundleForSp2d?.nomor_bundel || selectedBundleForSp2d?.nomor_spp }}
                    </p>
                </div>
            </template>

            <div class="space-y-4 text-xs">
                <div class="p-3 bg-semantic-warning-soft border border-semantic-warning-border rounded-lg text-ink leading-relaxed text-xs">
                    <strong>Perhatian (Statutory Rule):</strong> Pencatatan SP2D ini bersifat definitif. Sistem akan mengeksekusi <em>settleBudget()</em> dan memindahkan seluruh saldo kuncian pagu kuitansi pada bundel ini menjadi realisasi riil pembukuan kas daerah.
                </div>

                <div>
                    <label for="sp2d-nomor" class="block font-bold text-ink mb-1">
                        Nomor SP2D Resmi SIPD-RI <span class="text-semantic-danger">*</span>
                    </label>
                    <input
                        id="sp2d-nomor"
                        v-model="sp2dForm.nomor_sp2d"
                        type="text"
                        required
                        placeholder="Contoh: 0042/SP2D-GU/TARKID/2026"
                        class="w-full text-xs rounded-lg border-hairline py-2 px-3 font-mono focus:border-accent focus:ring-accent"
                    />
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <label for="sp2d-nomor-spp" class="block font-bold text-ink mb-1">Nomor Pengantar SPP</label>
                        <input
                            id="sp2d-nomor-spp"
                            v-model="sp2dForm.nomor_spp"
                            type="text"
                            placeholder="Nomor SPP"
                            class="w-full text-xs rounded-lg border-hairline py-2 px-3 font-mono"
                        />
                    </div>
                    <div>
                        <label for="sp2d-tanggal" class="block font-bold text-ink mb-1">Tanggal Terbit SP2D</label>
                        <input
                            id="sp2d-tanggal"
                            v-model="sp2dForm.tanggal_sp2d"
                            type="date"
                            class="w-full text-xs rounded-lg border-hairline py-2 px-3"
                        />
                    </div>
                </div>

                <div class="p-3 bg-raised border border-hairline rounded-lg space-y-1 text-xs">
                    <div class="flex justify-between text-ink-muted">
                        <span>Jumlah Kuitansi:</span>
                        <span class="font-bold text-ink">{{ (selectedBundleForSp2d?.kuitansi_list || selectedBundleForSp2d?.items || []).length }} berkas</span>
                    </div>
                    <div class="flex justify-between text-ink-muted">
                        <span>Total Belanja Definitif:</span>
                        <span class="font-bold text-semantic-success text-xs tabular-nums">
                            {{ formatRupiah(selectedBundleForSp2d?.total_nominal || selectedBundleForSp2d?.total_bruto) }}
                        </span>
                    </div>
                </div>
            </div>

            <template #footer>
                <GovButton variant="secondary" size="sm" @click="closeSp2dModal">Batal</GovButton>
                <GovButton
                    variant="success"
                    size="sm"
                    :loading="isSubmittingSp2d"
                    @click="handleRecordSp2d"
                >
                    Konfirmasi Pembukuan SP2D
                </GovButton>
            </template>
        </GovModal>

        <!-- Modal Pengesahan Bundel PPK (Checklist Bagian A) -->
        <GovModal
            :show="showApprovePpkModal"
            :title="`Pengesahan PPK — ${selectedBundleForPpk?.nomor_spp || selectedBundleForPpk?.nomor_bundel || ''}`"
            max-width="xl"
            @close="closeApprovePpkModal"
        >
            <div class="space-y-3 text-xs">
                <p class="text-ink-secondary">
                    Verifikasi kelengkapan dokumen Bagian A sebelum mengesahkan bundel ini untuk pencatatan SP2D SIPD-RI.
                </p>
                <div class="max-h-72 overflow-y-auto divide-y divide-hairline border border-hairline rounded-lg bg-raised">
                    <label
                        v-for="doc in ppkChecklistItems"
                        :key="doc.id"
                        class="flex items-start gap-2.5 p-2.5 cursor-pointer hover:bg-surface"
                    >
                        <input
                            v-model="doc.checked"
                            type="checkbox"
                            class="mt-0.5 rounded border-hairline text-accent focus:ring-accent"
                        />
                        <div class="flex-1 min-w-0">
                            <div class="font-semibold text-ink">
                                {{ doc.name }}
                                <span v-if="doc.required" class="text-semantic-danger">*</span>
                            </div>
                            <div class="text-ink-muted">
                                {{ doc.has_upload ? 'Berkas/tautan tersedia' : 'Belum diunggah' }}
                            </div>
                        </div>
                    </label>
                </div>
            </div>

            <template #footer>
                <GovButton variant="secondary" size="sm" @click="closeApprovePpkModal">Batal</GovButton>
                <GovButton
                    variant="primary"
                    size="sm"
                    :loading="isSubmittingApprovePpk"
                    @click="handleApprovePpk"
                >
                    Sahkan Bundel
                </GovButton>
            </template>
        </GovModal>

        <!-- Modal Input Kode Billing & NTPN per Baris Pajak -->
        <GovModal
            :show="showTaxModal"
            :title="`Setoran Pajak (Kode Billing & NTPN) — ${selectedReceiptForTax?.id || ''}`"
            max-width="2xl"
            @close="showTaxModal = false"
        >
            <div class="space-y-4">
                <div
                    v-for="row in taxFormRows"
                    :key="row.kuitansi_pajak_id"
                    class="p-3 rounded-lg border border-hairline bg-raised space-y-2.5 text-xs"
                >
                    <div class="flex items-center justify-between font-bold text-ink">
                        <span>{{ row.nama_pajak }} ({{ row.kode_pajak }})</span>
                        <span class="tabular-nums">{{ formatRupiah(row.nominal) }}</span>
                    </div>
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-2.5">
                        <div>
                            <label :for="`tax-billing-${row.kuitansi_pajak_id}`" class="block text-ink-secondary mb-1">Kode Billing</label>
                            <input
                                :id="`tax-billing-${row.kuitansi_pajak_id}`"
                                v-model="row.kode_billing"
                                type="text"
                                placeholder="15 digit Kode Billing"
                                class="w-full rounded border-hairline text-xs py-1.5 px-2"
                            />
                        </div>
                        <div>
                            <label :for="`tax-ntpn-${row.kuitansi_pajak_id}`" class="block text-ink-secondary mb-1">NTPN *</label>
                            <input
                                :id="`tax-ntpn-${row.kuitansi_pajak_id}`"
                                v-model="row.ntpn"
                                type="text"
                                placeholder="Nomor NTPN"
                                class="w-full rounded border-hairline text-xs py-1.5 px-2 font-mono"
                            />
                        </div>
                        <div>
                            <label :for="`tax-date-${row.kuitansi_pajak_id}`" class="block text-ink-secondary mb-1">Tanggal Setor</label>
                            <input
                                :id="`tax-date-${row.kuitansi_pajak_id}`"
                                v-model="row.tanggal_setor"
                                type="date"
                                class="w-full rounded border-hairline text-xs py-1.5 px-2"
                            />
                        </div>
                    </div>
                    <div class="flex items-center justify-between gap-2 pt-1">
                        <input
                            :aria-label="`Unggah bukti setor ${row.nama_pajak}`"
                            type="file"
                            accept=".pdf,.jpg,.jpeg,.png"
                            @change="(e) => { row.file = e.target.files?.[0] || null; }"
                            class="text-xs text-ink-secondary"
                        />
                        <a
                            v-if="row.bukti_setor_path"
                            :href="`/api/v1/receipts/${selectedReceiptForTax?.kuitansi_id}/tax-settlement/${row.kuitansi_pajak_id}/preview`"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="text-xs font-semibold text-accent underline shrink-0"
                        >
                            Lihat Bukti Tersimpan
                        </a>
                    </div>
                </div>
            </div>

            <template #footer>
                <GovButton variant="secondary" size="sm" @click="showTaxModal = false">Batal</GovButton>
                <GovButton variant="primary" size="sm" :loading="isSavingTax" @click="submitTaxSettlement">
                    Simpan NTPN
                </GovButton>
            </template>
        </GovModal>

        <!-- Modal Soft Warning Dokumen Wajib Belum Diunggah -->
        <GovModal
            :show="showSoftWarningModal"
            max-width="lg"
            @close="showSoftWarningModal = false"
        >
            <template #header>
                <div>
                    <h2 class="text-sm font-bold text-semantic-warning-strong">Peringatan Kelengkapan Dokumen Wajib</h2>
                    <p class="text-xs text-ink-muted mt-0.5 font-mono">
                        Bundel: {{ softWarningBundle?.nomor_spp || softWarningBundle?.nomor_bundel }}
                    </p>
                </div>
            </template>

            <div class="space-y-3 text-xs text-ink">
                <p class="text-ink-secondary leading-relaxed">
                    Dokumen berstatus <strong>Wajib</strong> berikut belum diunggah berkasnya. Anda tetap dapat mengajukan bundel ini ke PPK, atau batalkan untuk melengkapi berkas terlebih dahulu:
                </p>
                <ul class="list-disc pl-5 space-y-1 text-semantic-danger font-medium max-h-48 overflow-y-auto">
                    <li v-for="doc in softWarningMissingDocs" :key="doc.id || doc.name">
                        {{ doc.name }}
                    </li>
                </ul>
            </div>

            <template #footer>
                <GovButton variant="secondary" size="sm" @click="showSoftWarningModal = false">
                    Batal
                </GovButton>
                <GovButton
                    variant="primary"
                    size="sm"
                    :loading="isSubmittingSoftWarning"
                    @click="confirmSoftWarningSubmit"
                >
                    Tetap Ajukan
                </GovButton>
            </template>
        </GovModal>

        <!-- Modal Sisipkan Link Eksternal Dokumen Bundel -->
        <GovModal
            :show="showDocLinkModal"
            max-width="md"
            @close="closeDocLinkModal"
        >
            <template #header>
                <div>
                    <h2 class="text-sm font-bold text-ink">Sisipkan Link Dokumen SPJ</h2>
                    <p class="text-xs text-ink-muted mt-0.5">{{ docLinkTarget?.doc?.name }}</p>
                </div>
            </template>

            <div class="space-y-3 text-xs">
                <div>
                    <label for="bundle-doc-link-url" class="block font-semibold text-ink mb-1">URL Dokumen (HTTPS) *</label>
                    <input
                        id="bundle-doc-link-url"
                        v-model="docLinkUrl"
                        type="url"
                        placeholder="https://drive.google.com/file/d/..."
                        class="w-full text-xs rounded-lg border-hairline py-2 px-3"
                    />
                    <p class="text-xs text-ink-muted mt-1">
                        Gunakan tautan Google Drive, OneDrive, atau cloud instansi berawalan <code class="font-mono">https://</code> yang dapat diakses Verifikator.
                    </p>
                </div>
            </div>

            <template #footer>
                <GovButton variant="secondary" size="sm" @click="closeDocLinkModal">Batal</GovButton>
                <GovButton variant="primary" size="sm" :loading="isSavingDocLink" @click="submitDocLink">
                    Simpan Link
                </GovButton>
            </template>
        </GovModal>
    </GovAppLayout>
</template>
