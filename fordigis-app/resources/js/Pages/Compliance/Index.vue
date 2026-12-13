<script setup>
import { ref, computed, onMounted } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import GovAppLayout from '@/Layouts/GovAppLayout.vue';
import GovCard from '@/Components/UI/GovCard.vue';
import GovButton from '@/Components/UI/GovButton.vue';
import { complianceService } from '@/Services/complianceService';
import { formatRupiah } from '@/Utils/currency';
import { useToast } from '@/Composables/useToast';
import { useConfirm } from '@/Composables/useConfirm';
import { useLatestRequest } from '@/Composables/useLatestRequest';

const toast = useToast();
const { confirm } = useConfirm();
const page = usePage();
const isPpk = computed(() => ['VERIFIKATOR', 'SEKMAT'].includes(page.props.auth?.user?.role));

const activeTab = ref('settings'); // 'settings' | 'tax' | 'sbm' | 'bundle_docs'
const tahunAnggaran = ref(new Date().getFullYear());
const loading = ref(true);

const settings = ref([]);
const taxRates = ref([]);
const sbmItems = ref([]);
const bundleDocs = ref([]);
const selectedJenisBundel = ref('SPP_GU');
const newBundleDocForm = ref({
    kode_dokumen: '',
    nama_dokumen: '',
    is_required: true,
});
const isSavingBundleDoc = ref(false);
const editingDocId = ref(null);
const editingDocName = ref('');

const BUNDLE_TYPE_TABS = [
    { id: 'SPP_GU', label: 'SPP-GU' },
    { id: 'SPP_TU', label: 'SPP-TU' },
    { id: 'SPP_LS', label: 'SPP-LS' },
    { id: 'LPJ_BPP', label: 'LPJ-BPP (Kelurahan)' },
];

const filteredBundleDocs = computed(() =>
    bundleDocs.value.filter((d) => d.jenis_bundel === selectedJenisBundel.value)
);

const taxForm = ref({
    kode_pajak: 'PPN_11',
    nama_pajak: '',
    tarif: 0.11,
    ambang_batas: '',
    nominal_tetap: '',
    is_active: true,
});
const isSavingTax = ref(false);

const sbmForm = ref({
    kategori_belanja: 'B1_ATK',
    kode_sbm: '',
    uraian_standar: '',
    satuan: 'Unit',
    harga_maksimal: 0,
    is_active: true,
});
const isSavingSbm = ref(false);

const loadDataRequest = useLatestRequest();

async function loadData() {
    const reqSeq = loadDataRequest.start();
    loading.value = true;
    try {
        const [data, docs] = await Promise.all([
            complianceService.getOverview(tahunAnggaran.value),
            complianceService.getBundleDocuments(),
        ]);
        if (!loadDataRequest.isCurrent(reqSeq)) return;
        settings.value = data.settings || [];
        taxRates.value = data.tax_rates || [];
        sbmItems.value = data.sbm_items || [];
        bundleDocs.value = docs || [];
    } catch (err) {
        if (!loadDataRequest.isCurrent(reqSeq)) return;
        toast.error('Gagal Memuat Data', err.response?.data?.message || 'Tidak dapat memuat pengaturan kepatuhan.');
    } finally {
        if (loadDataRequest.isCurrent(reqSeq)) {
            loading.value = false;
        }
    }
}

function isSettingActive(val) {
    return val === true || val === 'true' || val === '1' || val === 1;
}

async function handleToggleSetting(setting) {
    const nextVal = !isSettingActive(setting.value);
    const label = nextVal ? 'Aktifkan' : 'Nonaktifkan';

    await confirm({
        title: `${label} Kebijakan Kepatuhan?`,
        message: `${label} pengaturan "${setting.key}"?`,
        details: setting.description || '',
        variant: nextVal ? 'primary' : 'warning',
        confirmText: `Ya, ${label}`,
        onConfirm: async () => {
            await complianceService.updateSetting(setting.key, nextVal);
            toast.success('Pengaturan Disimpan', `Kebijakan ${setting.key} berhasil diperbarui.`);
            await loadData();
        },
    });
}

function editTaxRow(row) {
    taxForm.value = {
        kode_pajak: row.kode_pajak,
        nama_pajak: row.nama_pajak,
        tarif: Number(row.tarif),
        ambang_batas: row.ambang_batas ?? '',
        nominal_tetap: row.nominal_tetap ?? '',
        is_active: Boolean(row.is_active),
    };
}

async function submitTaxRate() {
    isSavingTax.value = true;
    try {
        await complianceService.upsertTaxRate({
            tahun_anggaran: Number(tahunAnggaran.value),
            kode_pajak: taxForm.value.kode_pajak,
            nama_pajak: taxForm.value.nama_pajak,
            tarif: Number(taxForm.value.tarif),
            ambang_batas: taxForm.value.ambang_batas === '' ? null : Number(taxForm.value.ambang_batas),
            nominal_tetap: taxForm.value.nominal_tetap === '' ? null : Number(taxForm.value.nominal_tetap),
            is_active: taxForm.value.is_active,
        });
        toast.success('Tarif Pajak Disimpan', `Tarif ${taxForm.value.kode_pajak} (${tahunAnggaran.value}) berhasil disimpan.`);
        await loadData();
    } catch (err) {
        toast.error('Gagal Menyimpan Tarif', err.response?.data?.message || 'Periksa kembali input tarif pajak.');
    } finally {
        isSavingTax.value = false;
    }
}

function editSbmRow(row) {
    sbmForm.value = {
        kategori_belanja: row.kategori_belanja,
        kode_sbm: row.kode_sbm,
        uraian_standar: row.uraian_standar,
        satuan: row.satuan,
        harga_maksimal: Number(row.harga_maksimal),
        is_active: Boolean(row.is_active),
    };
}

async function submitSbmItem() {
    isSavingSbm.value = true;
    try {
        await complianceService.upsertSbmItem({
            tahun_anggaran: Number(tahunAnggaran.value),
            kategori_belanja: sbmForm.value.kategori_belanja,
            kode_sbm: sbmForm.value.kode_sbm,
            uraian_standar: sbmForm.value.uraian_standar,
            satuan: sbmForm.value.satuan,
            harga_maksimal: Number(sbmForm.value.harga_maksimal),
            is_active: sbmForm.value.is_active,
        });
        toast.success('Item SBM Disimpan', `Standar ${sbmForm.value.kode_sbm} (${tahunAnggaran.value}) berhasil disimpan.`);
        sbmForm.value = {
            kategori_belanja: 'B1_ATK',
            kode_sbm: '',
            uraian_standar: '',
            satuan: 'Unit',
            harga_maksimal: 0,
            is_active: true,
        };
        await loadData();
    } catch (err) {
        toast.error('Gagal Menyimpan SBM', err.response?.data?.message || 'Periksa kembali input item SBM.');
    } finally {
        isSavingSbm.value = false;
    }
}

async function handleCreateBundleDoc() {
    if (!newBundleDocForm.value.nama_dokumen?.trim()) {
        toast.error('Validasi', 'Nama dokumen wajib diisi.');
        return;
    }
    isSavingBundleDoc.value = true;
    try {
        await complianceService.createBundleDocument({
            jenis_bundel: selectedJenisBundel.value,
            kode_dokumen: newBundleDocForm.value.kode_dokumen?.trim().toUpperCase() || null,
            nama_dokumen: newBundleDocForm.value.nama_dokumen.trim(),
            is_required: Boolean(newBundleDocForm.value.is_required),
        });
        toast.success('Berhasil', 'Dokumen bundel baru ditambahkan.');
        newBundleDocForm.value = { kode_dokumen: '', nama_dokumen: '', is_required: true };
        bundleDocs.value = await complianceService.getBundleDocuments();
    } catch (err) {
        toast.error('Gagal', err?.response?.data?.message || 'Gagal menambah dokumen bundel.');
    } finally {
        isSavingBundleDoc.value = false;
    }
}

const busyBundleDocId = ref(null);

async function handleToggleBundleDocField(doc, field) {
    if (!isPpk.value || busyBundleDocId.value === doc.id) return;
    busyBundleDocId.value = doc.id;
    try {
        const res = await complianceService.updateBundleDocument(doc.id, {
            [field]: !doc[field],
        });
        const updated = res?.data;
        if (updated) {
            const idx = bundleDocs.value.findIndex((d) => d.id === doc.id);
            if (idx !== -1) bundleDocs.value[idx] = updated;
        }
        toast.success('Diperbarui', 'Aturan dokumen bundel berhasil diperbarui.');
    } catch (err) {
        toast.error('Gagal', err?.response?.data?.message || 'Gagal memperbarui aturan dokumen.');
    } finally {
        busyBundleDocId.value = null;
    }
}

function startEditDocName(doc) {
    editingDocId.value = doc.id;
    editingDocName.value = doc.nama_dokumen;
}

async function saveEditDocName(doc) {
    if (busyBundleDocId.value === doc.id) return;
    if (!editingDocName.value?.trim()) {
        toast.error('Validasi', 'Nama dokumen tidak boleh kosong.');
        return;
    }
    busyBundleDocId.value = doc.id;
    try {
        const res = await complianceService.updateBundleDocument(doc.id, {
            nama_dokumen: editingDocName.value.trim(),
        });
        const updated = res?.data;
        if (updated) {
            const idx = bundleDocs.value.findIndex((d) => d.id === doc.id);
            if (idx !== -1) bundleDocs.value[idx] = updated;
        }
        editingDocId.value = null;
        toast.success('Diperbarui', 'Nama dokumen berhasil diperbarui.');
    } catch (err) {
        toast.error('Gagal', err?.response?.data?.message || 'Gagal memperbarui nama dokumen.');
    } finally {
        busyBundleDocId.value = null;
    }
}

onMounted(loadData);
</script>

<template>
    <Head title="Pengaturan Kepatuhan & SBM" />

    <GovAppLayout title="Pengaturan Kepatuhan, Tarif Pajak & SBM">
        <template #header>
            <div>
                <h1 class="text-lg font-semibold text-ink">Pengaturan Kepatuhan, Tarif Pajak &amp; SBM</h1>
                <p class="text-xs text-ink-muted mt-0.5">Konfigurasi gerbang kepatuhan, tarif pajak per tahun anggaran, dan standar biaya masukan (SBM/SSH).</p>
            </div>
        </template>

        <div class="space-y-6">
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div role="tablist" aria-label="Kategori pengaturan kepatuhan" class="flex flex-wrap items-center gap-2">
                    <button
                        v-for="tab in [
                            { id: 'settings', label: 'Kebijakan Gerbang' },
                            { id: 'tax', label: 'Tarif Pajak per Tahun' },
                            { id: 'sbm', label: 'Master SBM / SSH' },
                            { id: 'bundle_docs', label: 'Dokumen Bundel SPJ' },
                        ]"
                        :key="tab.id"
                        type="button"
                        role="tab"
                        :aria-selected="activeTab === tab.id"
                        @click="activeTab = tab.id"
                        :class="[
                            'min-h-[44px] sm:min-h-0 px-4 py-2 rounded-lg text-xs font-semibold transition-colors',
                            activeTab === tab.id
                                ? 'bg-accent text-white shadow-subtle'
                                : 'bg-surface text-ink-secondary border border-hairline hover:bg-raised',
                        ]"
                    >
                        {{ tab.label }}
                    </button>
                </div>

                <div class="flex items-center gap-2 text-xs">
                    <label for="compliance-tahun" class="font-semibold text-ink-secondary">Tahun Anggaran:</label>
                    <input
                        id="compliance-tahun"
                        v-model.number="tahunAnggaran"
                        type="number"
                        min="2020"
                        max="2100"
                        @change="loadData"
                        class="w-24 rounded-lg border-hairline text-xs py-1.5 px-2.5"
                    />
                </div>
            </div>

            <!-- Tab 1: Kebijakan Gerbang -->
            <GovCard v-show="activeTab === 'settings'" title="Kebijakan Gerbang Kepatuhan e-Verifikatur">
                <div v-if="loading" class="text-xs text-ink-muted py-4">Memuat pengaturan...</div>
                <div v-else class="divide-y divide-hairline">
                    <div
                        v-for="setting in settings"
                        :key="setting.key"
                        class="py-3.5 flex items-center justify-between gap-4"
                    >
                        <div>
                            <div class="font-mono text-xs font-bold text-ink">{{ setting.key }}</div>
                            <p class="text-xs text-ink-secondary mt-0.5">{{ setting.description }}</p>
                        </div>
                        <GovButton
                            :variant="isSettingActive(setting.value) ? 'primary' : 'secondary'"
                            size="sm"
                            @click="handleToggleSetting(setting)"
                        >
                            {{ isSettingActive(setting.value) ? 'Aktif' : 'Nonaktif' }}
                        </GovButton>
                    </div>
                </div>
            </GovCard>

            <!-- Tab 2: Tarif Pajak per Tahun -->
            <div v-show="activeTab === 'tax'" class="space-y-4">
                <GovCard title="Tambah / Ubah Tarif Pajak">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                        <div>
                            <label for="tax-kode" class="block font-semibold text-ink-secondary mb-1">Kode Pajak</label>
                            <input id="tax-kode" v-model="taxForm.kode_pajak" type="text" class="w-full rounded border-hairline text-xs py-1.5 px-2.5 font-mono" />
                        </div>
                        <div class="sm:col-span-2">
                            <label for="tax-nama" class="block font-semibold text-ink-secondary mb-1">Nama Pajak</label>
                            <input id="tax-nama" v-model="taxForm.nama_pajak" type="text" class="w-full rounded border-hairline text-xs py-1.5 px-2.5" />
                        </div>
                        <div>
                            <label for="tax-tarif" class="block font-semibold text-ink-secondary mb-1">Tarif Desimal (mis. 0.11)</label>
                            <input id="tax-tarif" v-model.number="taxForm.tarif" type="number" step="0.0001" min="0" max="1" class="w-full rounded border-hairline text-xs py-1.5 px-2.5" />
                        </div>
                        <div>
                            <label for="tax-ambang" class="block font-semibold text-ink-secondary mb-1">Ambang Batas (Rp)</label>
                            <input id="tax-ambang" v-model="taxForm.ambang_batas" type="number" min="0" class="w-full rounded border-hairline text-xs py-1.5 px-2.5" />
                        </div>
                        <div>
                            <label for="tax-tetap" class="block font-semibold text-ink-secondary mb-1">Nominal Tetap (Rp)</label>
                            <input id="tax-tetap" v-model="taxForm.nominal_tetap" type="number" min="0" class="w-full rounded border-hairline text-xs py-1.5 px-2.5" />
                        </div>
                    </div>
                    <div class="mt-3 flex justify-end">
                        <GovButton variant="primary" size="sm" :loading="isSavingTax" @click="submitTaxRate">
                            Simpan Tarif Pajak
                        </GovButton>
                    </div>
                </GovCard>

                <GovCard :title="`Daftar Tarif Pajak Tahun ${tahunAnggaran}`">
                    <div class="overflow-x-auto scrollbar-thin">
                        <table class="min-w-full text-xs divide-y divide-hairline">
                            <thead class="bg-raised text-ink-secondary">
                                <tr>
                                    <th class="px-3 py-2 text-left font-semibold">Kode</th>
                                    <th class="px-3 py-2 text-left font-semibold">Nama Pajak</th>
                                    <th class="px-3 py-2 text-right font-semibold">Tarif</th>
                                    <th class="px-3 py-2 text-right font-semibold">Ambang Batas</th>
                                    <th class="px-3 py-2 text-right font-semibold">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-hairline">
                                <tr v-if="loading">
                                    <td colspan="5" class="px-3 py-6 text-center text-ink-muted">Memuat daftar tarif pajak...</td>
                                </tr>
                                <tr v-else-if="taxRates.length === 0">
                                    <td colspan="5" class="px-3 py-6 text-center text-ink-muted">Belum ada tarif pajak untuk tahun {{ tahunAnggaran }}.</td>
                                </tr>
                                <tr v-for="row in taxRates" v-else :key="row.id">
                                    <td class="px-3 py-2 font-mono font-semibold text-ink">{{ row.kode_pajak }}</td>
                                    <td class="px-3 py-2">{{ row.nama_pajak }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ (Number(row.tarif) * 100).toFixed(2) }}%</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ row.ambang_batas ? formatRupiah(row.ambang_batas) : '-' }}</td>
                                    <td class="px-3 py-2 text-right">
                                        <button type="button" @click="editTaxRow(row)" class="px-2.5 py-1 rounded text-accent font-semibold hover:bg-accent-soft hover:underline">
                                            Edit
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </GovCard>
            </div>

            <!-- Tab 3: Master SBM / SSH -->
            <div v-show="activeTab === 'sbm'" class="space-y-4">
                <GovCard title="Tambah / Ubah Standar Biaya Masukan (SBM/SSH)">
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs">
                        <div>
                            <label for="sbm-kategori" class="block font-semibold text-ink-secondary mb-1">Kategori Belanja</label>
                            <select id="sbm-kategori" v-model="sbmForm.kategori_belanja" class="w-full rounded border-hairline text-xs py-1.5 px-2.5">
                                <option value="B1_ATK">B1_ATK</option>
                                <option value="B2_MAMIN">B2_MAMIN</option>
                                <option value="B3_HONOR">B3_HONOR</option>
                                <option value="B4_PERJADIN">B4_PERJADIN</option>
                                <option value="B5_PEMELIHARAAN">B5_PEMELIHARAAN</option>
                                <option value="B6_MODAL">B6_MODAL</option>
                            </select>
                        </div>
                        <div>
                            <label for="sbm-kode" class="block font-semibold text-ink-secondary mb-1">Kode SBM</label>
                            <input id="sbm-kode" v-model="sbmForm.kode_sbm" type="text" placeholder="SBM-ATK-002" class="w-full rounded border-hairline text-xs py-1.5 px-2.5 font-mono" />
                        </div>
                        <div>
                            <label for="sbm-satuan" class="block font-semibold text-ink-secondary mb-1">Satuan</label>
                            <input id="sbm-satuan" v-model="sbmForm.satuan" type="text" placeholder="Rim / OK / OJ" class="w-full rounded border-hairline text-xs py-1.5 px-2.5" />
                        </div>
                        <div class="sm:col-span-2">
                            <label for="sbm-uraian" class="block font-semibold text-ink-secondary mb-1">Uraian Standar</label>
                            <input id="sbm-uraian" v-model="sbmForm.uraian_standar" type="text" class="w-full rounded border-hairline text-xs py-1.5 px-2.5" />
                        </div>
                        <div>
                            <label for="sbm-harga" class="block font-semibold text-ink-secondary mb-1">Harga Maksimal (Rp)</label>
                            <input id="sbm-harga" v-model.number="sbmForm.harga_maksimal" type="number" min="0" class="w-full rounded border-hairline text-xs py-1.5 px-2.5" />
                        </div>
                    </div>
                    <div class="mt-3 flex justify-end">
                        <GovButton variant="primary" size="sm" :loading="isSavingSbm" @click="submitSbmItem">
                            Simpan Item SBM
                        </GovButton>
                    </div>
                </GovCard>

                <GovCard :title="`Daftar Master SBM/SSH Tahun ${tahunAnggaran}`">
                    <div class="overflow-x-auto scrollbar-thin">
                        <table class="min-w-full text-xs divide-y divide-hairline">
                            <thead class="bg-raised text-ink-secondary">
                                <tr>
                                    <th class="px-3 py-2 text-left font-semibold">Kode</th>
                                    <th class="px-3 py-2 text-left font-semibold">Kategori</th>
                                    <th class="px-3 py-2 text-left font-semibold">Uraian Standar</th>
                                    <th class="px-3 py-2 text-left font-semibold">Satuan</th>
                                    <th class="px-3 py-2 text-right font-semibold">Batas Maksimal</th>
                                    <th class="px-3 py-2 text-right font-semibold">Aksi</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-hairline">
                                <tr v-if="loading">
                                    <td colspan="6" class="px-3 py-6 text-center text-ink-muted">Memuat daftar SBM/SSH...</td>
                                </tr>
                                <tr v-else-if="sbmItems.length === 0">
                                    <td colspan="6" class="px-3 py-6 text-center text-ink-muted">Belum ada item SBM/SSH untuk tahun {{ tahunAnggaran }}.</td>
                                </tr>
                                <tr v-for="row in sbmItems" v-else :key="row.id">
                                    <td class="px-3 py-2 font-mono font-semibold text-ink">{{ row.kode_sbm }}</td>
                                    <td class="px-3 py-2">{{ row.kategori_belanja }}</td>
                                    <td class="px-3 py-2">{{ row.uraian_standar }}</td>
                                    <td class="px-3 py-2">{{ row.satuan }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums font-semibold">{{ formatRupiah(row.harga_maksimal) }}</td>
                                    <td class="px-3 py-2 text-right">
                                        <button type="button" @click="editSbmRow(row)" class="px-2.5 py-1 rounded text-accent font-semibold hover:bg-accent-soft hover:underline">
                                            Edit
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </GovCard>
            </div>

            <!-- Tab 4: Dokumen Bundel SPJ -->
            <div v-show="activeTab === 'bundle_docs'" class="space-y-4">
                <div
                    v-if="!isPpk"
                    class="p-3 rounded-lg border border-semantic-warning-border bg-semantic-warning-soft text-ink text-xs"
                >
                    Mode baca saja: hanya <strong>PPK Kecamatan (Verifikator)</strong> yang berwenang menambah atau mengubah aturan wajib/opsional dokumen bundel.
                </div>

                <GovCard title="Aturan Kelengkapan Dokumen Bundel per Jenis Pengajuan">
                    <div class="space-y-4">
                        <!-- Sub-tab Jenis Bundel -->
                        <div role="tablist" aria-label="Jenis pengajuan bundel" class="flex flex-wrap items-center gap-2 border-b border-hairline pb-3">
                            <button
                                v-for="bt in BUNDLE_TYPE_TABS"
                                :key="bt.id"
                                type="button"
                                role="tab"
                                :aria-selected="selectedJenisBundel === bt.id"
                                @click="selectedJenisBundel = bt.id"
                                :class="[
                                    'px-3 py-1.5 rounded-md text-xs font-semibold transition-colors',
                                    selectedJenisBundel === bt.id
                                        ? 'bg-accent text-white'
                                        : 'bg-raised text-ink-secondary hover:text-ink',
                                ]"
                            >
                                {{ bt.label }}
                            </button>
                        </div>

                        <!-- Form Tambah Dokumen Baru (Khusus PPK) -->
                        <form
                            v-if="isPpk"
                            @submit.prevent="handleCreateBundleDoc"
                            class="grid grid-cols-1 md:grid-cols-12 gap-3 p-3 rounded-lg border border-hairline bg-raised/60 items-end text-xs"
                        >
                            <div class="md:col-span-2">
                                <label for="bundle-doc-kode" class="block font-medium text-ink-secondary mb-1">Kode (Opsional)</label>
                                <input
                                    id="bundle-doc-kode"
                                    v-model="newBundleDocForm.kode_dokumen"
                                    type="text"
                                    placeholder="Auto (DOC_xx)"
                                    class="w-full h-9 rounded-md border-hairline bg-surface px-2.5 text-xs font-mono uppercase"
                                />
                            </div>
                            <div class="md:col-span-6">
                                <label for="bundle-doc-nama" class="block font-medium text-ink-secondary mb-1">Nama Dokumen *</label>
                                <input
                                    id="bundle-doc-nama"
                                    v-model="newBundleDocForm.nama_dokumen"
                                    type="text"
                                    required
                                    placeholder="Contoh: Pakta Integritas / Berita Acara Serah Terima"
                                    class="w-full h-9 rounded-md border-hairline bg-surface px-2.5 text-xs"
                                />
                            </div>
                            <div class="md:col-span-2">
                                <label for="bundle-doc-sifat" class="block font-medium text-ink-secondary mb-1">Sifat</label>
                                <select
                                    id="bundle-doc-sifat"
                                    v-model="newBundleDocForm.is_required"
                                    class="w-full h-9 rounded-md border-hairline bg-surface px-2.5 text-xs"
                                >
                                    <option :value="true">Wajib</option>
                                    <option :value="false">Opsional</option>
                                </select>
                            </div>
                            <div class="md:col-span-2">
                                <GovButton
                                    type="submit"
                                    variant="primary"
                                    size="sm"
                                    class="w-full h-9"
                                    :loading="isSavingBundleDoc"
                                >
                                    + Tambah
                                </GovButton>
                            </div>
                        </form>

                        <!-- Tabel Daftar Dokumen -->
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-hairline text-xs">
                                <thead class="bg-raised">
                                    <tr>
                                        <th class="px-3 py-2 text-left font-semibold text-ink-secondary">Kode</th>
                                        <th class="px-3 py-2 text-left font-semibold text-ink-secondary">Nama Dokumen</th>
                                        <th class="px-3 py-2 text-center font-semibold text-ink-secondary">Sifat</th>
                                        <th class="px-3 py-2 text-center font-semibold text-ink-secondary">Status</th>
                                        <th v-if="isPpk" class="px-3 py-2 text-right font-semibold text-ink-secondary">Aksi</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-hairline">
                                    <tr v-if="filteredBundleDocs.length === 0">
                                        <td :colspan="isPpk ? 5 : 4" class="px-3 py-6 text-center text-ink-muted">
                                            Belum ada konfigurasi dokumen untuk jenis bundel ini.
                                        </td>
                                    </tr>
                                    <tr v-for="doc in filteredBundleDocs" :key="doc.id" :class="{ 'opacity-60': !doc.is_active }">
                                        <td class="px-3 py-2 font-mono font-semibold text-ink">{{ doc.kode_dokumen }}</td>
                                        <td class="px-3 py-2">
                                            <div v-if="editingDocId === doc.id" class="flex items-center gap-2">
                                                <input
                                                    v-model="editingDocName"
                                                    type="text"
                                                    aria-label="Edit nama dokumen"
                                                    class="flex-1 h-8 rounded border-hairline bg-surface px-2 text-xs"
                                                    @keyup.enter="saveEditDocName(doc)"
                                                    @keyup.esc="editingDocId = null"
                                                />
                                                <button type="button" @click="saveEditDocName(doc)" class="px-2 py-1 rounded text-semantic-success font-semibold hover:underline">Simpan</button>
                                                <button type="button" @click="editingDocId = null" class="px-2 py-1 rounded text-ink-muted hover:underline">Batal</button>
                                            </div>
                                            <span v-else class="text-ink">{{ doc.nama_dokumen }}</span>
                                        </td>
                                        <td class="px-3 py-2 text-center">
                                            <button
                                                type="button"
                                                :disabled="!isPpk"
                                                :aria-pressed="Boolean(doc.is_required)"
                                                @click="handleToggleBundleDocField(doc, 'is_required')"
                                                :class="[
                                                    'px-2.5 py-1 rounded font-semibold text-xs transition-colors',
                                                    doc.is_required
                                                        ? 'bg-semantic-danger-soft text-semantic-danger'
                                                        : 'bg-raised text-ink-secondary',
                                                    isPpk ? 'cursor-pointer hover:opacity-80' : 'cursor-default',
                                                ]"
                                            >
                                                {{ doc.is_required ? 'Wajib' : 'Opsional' }}
                                            </button>
                                        </td>
                                        <td class="px-3 py-2 text-center">
                                            <button
                                                type="button"
                                                :disabled="!isPpk"
                                                :aria-pressed="Boolean(doc.is_active)"
                                                @click="handleToggleBundleDocField(doc, 'is_active')"
                                                :class="[
                                                    'px-2.5 py-1 rounded font-semibold text-xs transition-colors',
                                                    doc.is_active
                                                        ? 'bg-semantic-success-soft text-semantic-success'
                                                        : 'bg-semantic-warning-soft text-semantic-warning-strong',
                                                    isPpk ? 'cursor-pointer hover:opacity-80' : 'cursor-default',
                                                ]"
                                            >
                                                {{ doc.is_active ? 'Aktif' : 'Nonaktif' }}
                                            </button>
                                        </td>
                                        <td v-if="isPpk" class="px-3 py-2 text-right">
                                            <button
                                                type="button"
                                                @click="startEditDocName(doc)"
                                                class="px-2.5 py-1 rounded text-accent font-semibold hover:bg-accent-soft hover:underline"
                                            >
                                                Edit Nama
                                            </button>
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </GovCard>
            </div>
        </div>
    </GovAppLayout>
</template>
