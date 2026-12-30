<script setup>
import { ref, computed, watch, onMounted } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import GovAppLayout from '@/Layouts/GovAppLayout.vue';
import GovBadge from '@/Components/UI/GovBadge.vue';
import GovButton from '@/Components/UI/GovButton.vue';
import GovCurrencyInput from '@/Components/UI/GovCurrencyInput.vue';
import GovModal from '@/Components/UI/GovModal.vue';
import GovPagination from '@/Components/UI/GovPagination.vue';
import GovSkeleton from '@/Components/UI/GovSkeleton.vue';
import { formatRupiah } from '@/Utils/currency';
import { NAMA_BULAN } from '@/Utils/date';
import { BUDGET_CATEGORIES } from '@/Constants/budgetCategories';
import { useToast } from '@/Composables/useToast';
import { useLatestRequest } from '@/Composables/useLatestRequest';

const page = usePage();
const currentUser = computed(() => page.props.auth?.user || {});
const isSkpdWide = computed(() => !!currentUser.value?.can_input_cross_unit);
const userUnitId = computed(() => currentUser.value?.unit_kerja_id ?? '');

const categoryOptions = Object.values(BUDGET_CATEGORIES);

const rekenings = ref([]);
const pagination = ref({ current_page: 1, last_page: 1, from: 0, to: 0, total: 0, per_page: 15 });
const units = ref([]);
const subActivities = ref([]);
const loading = ref(false);
const loadingSubActivities = ref(false);
const listError = ref('');

// Filters
const filterUnitId = ref('');
const filterTahunAnggaran = ref(String(new Date().getFullYear()));
const searchQuery = ref('');

const toast = useToast();

// Create Modal
const showCreateModal = ref(false);
const saving = ref(false);
const formErrors = ref({});
const formErrorGeneral = ref('');
const subkegiatanMode = ref('existing'); // 'existing' | 'new'
const selectedExistingSubkeg = ref('');

const createDefaultForm = () => ({
    unit_kerja_id: '',
    tahun_anggaran: Number(filterTahunAnggaran.value) || new Date().getFullYear(),
    kode_sub_kegiatan: '',
    nama_sub_kegiatan: '',
    kode_rekening: '',
    nama_rekening: '',
    kategori_belanja: 'B.1',
    alokasi: Array.from({ length: 12 }, () => 0),
});

const form = ref(createDefaultForm());

const totalAlokasi = computed(() =>
    form.value.alokasi.reduce((sum, val) => sum + Number(val || 0), 0)
);

const selectedCategoryInfo = computed(
    () => categoryOptions.find((c) => c.code === form.value.kategori_belanja) || categoryOptions[0]
);

async function fetchUnits() {
    try {
        const res = await window.axios.get('/api/v1/budget/units');
        units.value = res.data?.data ?? [];
    } catch {
        units.value = [];
    }
}

const rekeningsRequest = useLatestRequest();
const subActivitiesRequest = useLatestRequest();

async function fetchRekenings(page = 1) {
    const reqSeq = rekeningsRequest.start();
    loading.value = true;
    listError.value = '';
    try {
        const params = { page };
        if (filterUnitId.value) params.unit_kerja_id = filterUnitId.value;
        if (filterTahunAnggaran.value) params.tahun_anggaran = filterTahunAnggaran.value;
        if (searchQuery.value.trim()) params.q = searchQuery.value.trim();

        const res = await window.axios.get('/api/v1/budget-management/rekening', { params });
        if (!rekeningsRequest.isCurrent(reqSeq)) return;
        const payload = res.data?.data;
        rekenings.value = payload?.data ?? [];
        pagination.value = payload ?? { current_page: 1, last_page: 1, total: 0 };
    } catch {
        if (!rekeningsRequest.isCurrent(reqSeq)) return;
        listError.value = 'Gagal memuat daftar rekening anggaran.';
        toast.error(listError.value);
    } finally {
        if (rekeningsRequest.isCurrent(reqSeq)) {
            loading.value = false;
        }
    }
}

async function fetchSubActivities(unitId) {
    const reqSeq = subActivitiesRequest.start();
    if (!unitId) {
        subActivities.value = [];
        return;
    }
    loadingSubActivities.value = true;
    try {
        const res = await window.axios.get('/api/v1/budget-management/sub-activities', {
            params: {
                unit_kerja_id: unitId,
                tahun_anggaran: form.value.tahun_anggaran,
            },
        });
        if (!subActivitiesRequest.isCurrent(reqSeq)) return;
        subActivities.value = res.data?.data ?? [];
    } catch {
        if (!subActivitiesRequest.isCurrent(reqSeq)) return;
        subActivities.value = [];
    } finally {
        if (subActivitiesRequest.isCurrent(reqSeq)) {
            loadingSubActivities.value = false;
        }
    }
}

watch(
    () => [form.value.unit_kerja_id, form.value.tahun_anggaran],
    async ([newUnitId]) => {
        selectedExistingSubkeg.value = '';
        form.value.kode_sub_kegiatan = '';
        form.value.nama_sub_kegiatan = '';
        await fetchSubActivities(newUnitId);
        if (subActivities.value.length === 0) {
            subkegiatanMode.value = 'new';
        }
    }
);

watch(selectedExistingSubkeg, (kode) => {
    if (subkegiatanMode.value !== 'existing') return;
    const found = subActivities.value.find((s) => s.kode_sub_kegiatan === kode);
    if (found) {
        form.value.kode_sub_kegiatan = found.kode_sub_kegiatan;
        form.value.nama_sub_kegiatan = found.nama_sub_kegiatan || '';
    } else {
        form.value.kode_sub_kegiatan = '';
        form.value.nama_sub_kegiatan = '';
    }
});

watch(subkegiatanMode, (mode) => {
    selectedExistingSubkeg.value = '';
    form.value.kode_sub_kegiatan = '';
    form.value.nama_sub_kegiatan = '';
    if (mode === 'existing' && subActivities.value.length > 0) {
        selectedExistingSubkeg.value = subActivities.value[0].kode_sub_kegiatan;
    }
});

function openCreateModal() {
    form.value = createDefaultForm();
    if (!isSkpdWide.value && userUnitId.value) {
        form.value.unit_kerja_id = userUnitId.value;
    } else if (units.value.length > 0) {
        form.value.unit_kerja_id = units.value[0].id;
    }
    subkegiatanMode.value = 'existing';
    selectedExistingSubkeg.value = '';
    formErrors.value = {};
    formErrorGeneral.value = '';
    showCreateModal.value = true;
}

async function submitCreate() {
    saving.value = true;
    formErrors.value = {};
    formErrorGeneral.value = '';

    try {
        const payload = {
            ...form.value,
            alokasi: form.value.alokasi.map((v) => Number(v || 0)),
        };

        await window.axios.post('/api/v1/budget-management/rekening', payload);
        showCreateModal.value = false;
        toast.success('Kode rekening & alokasi 12 bulan berhasil ditambahkan.');
        await fetchRekenings(1);
    } catch (err) {
        if (err.response?.status === 422) {
            formErrors.value = err.response.data?.errors || {};
            formErrorGeneral.value = err.response.data?.message || 'Periksa kembali isian formulir.';
        } else {
            formErrorGeneral.value = err.response?.data?.message || 'Terjadi kesalahan saat menyimpan rekening.';
        }
    } finally {
        saving.value = false;
    }
}

onMounted(async () => {
    await Promise.all([fetchUnits(), fetchRekenings()]);
});

// Edit Allocation Modal
const showEditModal = ref(false);
const editingRekening = ref(null);
const editAlokasi = ref(Array.from({ length: 12 }, () => 0));
const editMinRequired = ref(Array.from({ length: 12 }, () => 0));
const savingEdit = ref(false);
const editErrorGeneral = ref('');

const totalEditAlokasi = computed(() =>
    editAlokasi.value.reduce((sum, val) => sum + Number(val || 0), 0)
);

function openEditModal(row) {
    editingRekening.value = row;
    const byMonth = {};
    (row.kas_bulanan || []).forEach((k) => {
        byMonth[Number(k.bulan)] = k;
    });

    editAlokasi.value = Array.from({ length: 12 }, (_, idx) => Number(byMonth[idx + 1]?.alokasi_pagu || 0));
    editMinRequired.value = Array.from(
        { length: 12 },
        (_, idx) => Number(byMonth[idx + 1]?.terkunci_bulan || 0) + Number(byMonth[idx + 1]?.realisasi_bulan || 0)
    );
    editErrorGeneral.value = '';
    showEditModal.value = true;
}

async function submitEdit() {
    if (!editingRekening.value) return;
    savingEdit.value = true;
    editErrorGeneral.value = '';

    try {
        await window.axios.put(`/api/v1/budget-management/rekening/${editingRekening.value.id}`, {
            alokasi: editAlokasi.value.map((v) => Number(v || 0)),
        });
        showEditModal.value = false;
        toast.success('Alokasi pagu bulanan berhasil diperbarui.');
        await fetchRekenings(pagination.value.current_page);
    } catch (err) {
        const errors = err.response?.data?.errors;
        if (errors?.alokasi?.length) {
            editErrorGeneral.value = errors.alokasi[0];
        } else {
            editErrorGeneral.value = err.response?.data?.message || 'Gagal memperbarui alokasi pagu.';
        }
    } finally {
        savingEdit.value = false;
    }
}
</script>

<template>
    <Head title="Kelola Anggaran & Kode Rekening" />

    <GovAppLayout>
        <template #header>
            <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h1 class="text-xl font-bold text-ink">
                        Kelola Anggaran &amp; Kode Rekening (RAK)
                    </h1>
                    <p class="text-xs text-ink-muted mt-1">
                        Tambahkan kode rekening belanja baru beserta jadwal alokasi pagu kas 12 bulan untuk seluruh unit kerja.
                    </p>
                </div>
                <GovButton variant="primary" size="sm" @click="openCreateModal">
                    + Tambah Kode Rekening
                </GovButton>
            </div>
        </template>

        <div class="max-w-7xl mx-auto space-y-5">
            <!-- Filter Bar -->
            <div class="bg-surface rounded-xl border border-hairline p-4 shadow-subtle flex flex-col sm:flex-row gap-3 items-stretch sm:items-center justify-between">
                <div class="flex flex-col sm:flex-row gap-3 flex-1">
                    <select
                        v-if="isSkpdWide"
                        v-model="filterUnitId"
                        aria-label="Filter Unit Kerja"
                        @change="fetchRekenings(1)"
                        class="rounded-lg border-hairline text-sm text-ink-secondary py-2 px-3 sm:w-64"
                    >
                        <option value="">Semua Unit Kerja</option>
                        <option v-for="unit in units" :key="unit.id" :value="unit.id">
                            {{ unit.name || unit.nama_unit }}
                        </option>
                    </select>

                    <input
                        v-model="filterTahunAnggaran"
                        type="number"
                        min="2020"
                        max="2100"
                        aria-label="Filter Tahun Anggaran"
                        placeholder="Tahun"
                        @change="fetchRekenings(1)"
                        class="rounded-lg border-hairline text-sm text-ink-secondary py-2 px-3 sm:w-28 tabular-nums"
                    />

                    <input
                        v-model="searchQuery"
                        type="text"
                        aria-label="Cari kode rekening, uraian, atau subkegiatan"
                        placeholder="Cari kode rekening, uraian, atau subkegiatan..."
                        @keyup.enter="fetchRekenings(1)"
                        class="rounded-lg border-hairline text-sm text-ink-secondary py-2 px-3 flex-1"
                    />
                </div>
                <GovButton variant="secondary" size="sm" @click="fetchRekenings(1)">
                    Cari
                </GovButton>
            </div>

            <!-- Error State -->
            <div v-if="listError" role="alert" class="bg-semantic-danger-soft border border-semantic-danger-border rounded-xl p-4 flex flex-wrap items-center justify-between gap-3">
                <p class="text-xs font-medium text-semantic-danger">{{ listError }}</p>
                <GovButton variant="secondary" size="sm" @click="fetchRekenings(1)">Muat Ulang</GovButton>
            </div>

            <!-- Table -->
            <div v-else class="bg-surface rounded-xl border border-hairline shadow-subtle overflow-hidden">
                <!-- Mobile Card View (< md) -->
                <div class="md:hidden divide-y divide-hairline">
                    <div v-if="loading" aria-busy="true" class="p-4 space-y-3">
                        <GovSkeleton class="h-24 w-full rounded-lg" />
                        <GovSkeleton class="h-24 w-full rounded-lg" />
                    </div>
                    <div v-else-if="rekenings.length === 0" class="p-8 text-center text-xs text-ink-muted">
                        Belum ada rekening yang sesuai filter.
                    </div>
                    <div v-for="row in rekenings" v-else :key="`mob-${row.id}`" class="p-4 space-y-2 text-xs">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="font-mono font-bold text-ink">
                                    {{ row.kode_rekening }}
                                    <span v-if="row.tahun_anggaran" class="ml-1 text-[11px] font-normal text-ink-muted">TA {{ row.tahun_anggaran }}</span>
                                </div>
                                <div class="text-ink-secondary">{{ row.nama_rekening }}</div>
                            </div>
                            <GovBadge variant="info">{{ row.kategori_belanja }}</GovBadge>
                        </div>
                        <div class="text-ink-muted">{{ row.unit_kerja?.nama_unit || '-' }} • {{ row.kode_sub_kegiatan }}</div>
                        <div class="flex flex-wrap items-center justify-between gap-2 pt-1 border-t border-hairline">
                            <div>
                                <span class="text-ink-muted">Pagu: </span>
                                <span class="font-mono font-semibold text-ink tabular-nums">{{ formatRupiah(row.total_alokasi) }}</span>
                            </div>
                            <GovButton variant="secondary" size="sm" @click="openEditModal(row)">
                                Edit Pagu
                            </GovButton>
                        </div>
                    </div>
                </div>

                <!-- Desktop Table (>= md) -->
                <div class="hidden md:block overflow-x-auto scrollbar-thin">
                    <table class="min-w-full divide-y divide-hairline text-sm">
                        <thead class="bg-raised text-xs font-semibold text-ink-secondary">
                            <tr>
                                <th class="sticky left-0 z-10 bg-raised px-4 py-3 text-left border-r border-hairline">Unit Kerja</th>
                                <th class="px-4 py-3 text-left">Subkegiatan</th>
                                <th class="px-4 py-3 text-left">Kode &amp; Uraian Rekening</th>
                                <th class="px-4 py-3 text-center">Kategori</th>
                                <th class="px-4 py-3 text-right">Total Pagu (12 Bln)</th>
                                <th class="px-4 py-3 text-right">Terkunci</th>
                                <th class="px-4 py-3 text-right">Realisasi</th>
                                <th class="px-4 py-3 text-center">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-hairline">
                            <tr v-if="loading">
                                <td colspan="8" class="p-4">
                                    <GovSkeleton variant="table-row" :rows="4" :columns="8" />
                                </td>
                            </tr>
                            <tr v-else-if="rekenings.length === 0">
                                <td colspan="8" class="px-4 py-8 text-center text-ink-muted">Belum ada rekening yang sesuai filter.</td>
                            </tr>
                            <tr v-for="row in rekenings" :key="row.id" class="hover:bg-raised/70">
                                <td class="sticky left-0 z-10 bg-surface px-4 py-3 text-xs font-medium text-ink-secondary border-r border-hairline">
                                    {{ row.unit_kerja?.nama_unit || '-' }}
                                </td>
                                <td class="px-4 py-3">
                                    <div class="font-mono text-xs font-semibold text-ink">{{ row.kode_sub_kegiatan }}</div>
                                    <div class="text-xs text-ink-muted line-clamp-1">{{ row.nama_sub_kegiatan }}</div>
                                </td>
                                <td class="px-4 py-3">
                                    <div class="font-mono text-xs font-bold text-ink">
                                        {{ row.kode_rekening }}
                                        <span v-if="row.tahun_anggaran" class="ml-1 text-[11px] font-normal text-ink-muted">TA {{ row.tahun_anggaran }}</span>
                                    </div>
                                    <div class="text-xs text-ink-secondary">{{ row.nama_rekening }}</div>
                                </td>
                                <td class="px-4 py-3 text-center">
                                    <GovBadge variant="info">{{ row.kategori_belanja }}</GovBadge>
                                </td>
                                <td class="px-4 py-3 text-right font-semibold tabular-nums text-ink">
                                    {{ formatRupiah(row.total_alokasi) }}
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums text-semantic-warning-strong">
                                    {{ formatRupiah(row.total_terkunci) }}
                                </td>
                                <td class="px-4 py-3 text-right tabular-nums text-semantic-success">
                                    {{ formatRupiah(row.total_realisasi) }}
                                </td>
                                <td class="px-4 py-3 text-center">
                                    <GovButton variant="secondary" size="sm" @click="openEditModal(row)">
                                        Edit Pagu
                                    </GovButton>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Pagination -->
                <GovPagination
                    :paginator="pagination"
                    :loading="loading"
                    :per-page-options="[15]"
                    :hide-on-single-page="true"
                    @page-change="fetchRekenings"
                />
            </div>
        </div>

        <!-- Modal Tambah Kode Rekening -->
        <GovModal
            :show="showCreateModal"
            max-width="2xl"
            @close="showCreateModal = false"
        >
            <template #header>
                <div>
                    <h2 class="text-lg font-bold text-ink">Tambah Kode Rekening &amp; Alokasi RAK 12 Bulan</h2>
                    <p class="text-xs text-ink-muted">Pastikan kode rekening dan kategori belanja sesuai ketentuan pajak &amp; SIPD.</p>
                </div>
            </template>

            <div class="space-y-4">
                <div v-if="formErrorGeneral" role="alert" class="p-3 rounded-lg bg-semantic-danger-soft border border-semantic-danger-border text-xs text-semantic-danger font-medium">
                    {{ formErrorGeneral }}
                </div>

                <form id="budget-create-form" @submit.prevent="submitCreate" class="space-y-4">
                    <!-- Unit Kerja, Tahun Anggaran & Kategori -->
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                        <div>
                            <label for="budget-unit" class="block text-xs font-semibold text-ink mb-1">Unit Kerja <span class="text-semantic-danger">*</span></label>
                            <select id="budget-unit" v-model="form.unit_kerja_id" required :disabled="!isSkpdWide" class="w-full rounded-lg border-hairline text-sm py-2 px-3 disabled:bg-raised disabled:text-ink-secondary">
                                <option value="" disabled>Pilih Unit Kerja</option>
                                <option v-for="unit in units" :key="unit.id" :value="unit.id">
                                    {{ unit.name || unit.nama_unit }}
                                </option>
                            </select>
                            <p v-if="formErrors.unit_kerja_id" role="alert" class="mt-1 text-xs text-semantic-danger">{{ formErrors.unit_kerja_id[0] }}</p>
                        </div>

                        <div>
                            <label for="budget-tahun" class="block text-xs font-semibold text-ink mb-1">Tahun Anggaran <span class="text-semantic-danger">*</span></label>
                            <input
                                id="budget-tahun"
                                v-model.number="form.tahun_anggaran"
                                type="number"
                                min="2020"
                                max="2100"
                                required
                                class="w-full rounded-lg border-hairline text-sm py-2 px-3 tabular-nums"
                            />
                            <p v-if="formErrors.tahun_anggaran" role="alert" class="mt-1 text-xs text-semantic-danger">{{ formErrors.tahun_anggaran[0] }}</p>
                        </div>

                        <div>
                            <label for="budget-kategori" class="block text-xs font-semibold text-ink mb-1">Kategori Belanja (Penentu Pajak) <span class="text-semantic-danger">*</span></label>
                            <select id="budget-kategori" v-model="form.kategori_belanja" required class="w-full rounded-lg border-hairline text-sm py-2 px-3">
                                <option v-for="cat in categoryOptions" :key="cat.code" :value="cat.code">
                                    {{ cat.code }} — {{ cat.name }}
                                </option>
                            </select>
                            <p class="mt-1 text-xs text-ink-muted">{{ selectedCategoryInfo?.description }}</p>
                            <p v-if="formErrors.kategori_belanja" role="alert" class="mt-1 text-xs text-semantic-danger">{{ formErrors.kategori_belanja[0] }}</p>
                        </div>
                    </div>

                    <!-- Subkegiatan -->
                    <div class="p-3.5 rounded-xl bg-raised border border-hairline space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="text-xs font-bold text-ink">Subkegiatan</span>
                            <div class="flex gap-3 text-xs">
                                <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                    <input type="radio" v-model="subkegiatanMode" value="existing" :disabled="subActivities.length === 0" />
                                    <span>Pilih Subkegiatan Eksisting</span>
                                </label>
                                <label class="inline-flex items-center gap-1.5 cursor-pointer">
                                    <input type="radio" v-model="subkegiatanMode" value="new" />
                                    <span>Subkegiatan Baru</span>
                                </label>
                            </div>
                        </div>

                        <div v-if="subkegiatanMode === 'existing'">
                            <select v-model="selectedExistingSubkeg" aria-label="Pilih Subkegiatan Eksisting" class="w-full rounded-lg border-hairline text-sm py-2 px-3">
                                <option value="" disabled>{{ loadingSubActivities ? 'Memuat...' : 'Pilih Subkegiatan' }}</option>
                                <option v-for="sub in subActivities" :key="sub.kode_sub_kegiatan" :value="sub.kode_sub_kegiatan">
                                    {{ sub.kode_sub_kegiatan }} — {{ sub.nama_sub_kegiatan }}
                                </option>
                            </select>
                        </div>

                        <div v-else class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            <div>
                                <label for="budget-kode-sub" class="block text-xs font-semibold text-ink-secondary mb-1">Kode Subkegiatan (7.01.x.x.x.xxxx) <span class="text-semantic-danger">*</span></label>
                                <input id="budget-kode-sub" v-model="form.kode_sub_kegiatan" type="text" placeholder="7.01.01.2.01.0001" required class="w-full rounded-lg border-hairline text-sm py-2 px-3 font-mono" />
                                <p v-if="formErrors.kode_sub_kegiatan" role="alert" class="mt-1 text-xs text-semantic-danger">{{ formErrors.kode_sub_kegiatan[0] }}</p>
                            </div>
                            <div>
                                <label for="budget-nama-sub" class="block text-xs font-semibold text-ink-secondary mb-1">Nama Subkegiatan <span class="text-semantic-danger">*</span></label>
                                <input id="budget-nama-sub" v-model="form.nama_sub_kegiatan" type="text" placeholder="Penyusunan Dokumen Perencanaan" required class="w-full rounded-lg border-hairline text-sm py-2 px-3" />
                                <p v-if="formErrors.nama_sub_kegiatan" role="alert" class="mt-1 text-xs text-semantic-danger">{{ formErrors.nama_sub_kegiatan[0] }}</p>
                            </div>
                        </div>
                    </div>

                    <!-- Kode & Nama Rekening -->
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <label for="budget-kode-rek" class="block text-xs font-semibold text-ink mb-1">Kode Rekening (5.x.x.x.x.x) <span class="text-semantic-danger">*</span></label>
                            <input id="budget-kode-rek" v-model="form.kode_rekening" type="text" placeholder="5.1.02.01.01.0099" required class="w-full rounded-lg border-hairline text-sm py-2 px-3 font-mono" />
                            <p v-if="formErrors.kode_rekening" role="alert" class="mt-1 text-xs text-semantic-danger">{{ formErrors.kode_rekening[0] }}</p>
                        </div>
                        <div>
                            <label for="budget-nama-rek" class="block text-xs font-semibold text-ink mb-1">Nama / Uraian Rekening <span class="text-semantic-danger">*</span></label>
                            <input id="budget-nama-rek" v-model="form.nama_rekening" type="text" placeholder="Belanja Alat Tulis Kantor" required class="w-full rounded-lg border-hairline text-sm py-2 px-3" />
                            <p v-if="formErrors.nama_rekening" role="alert" class="mt-1 text-xs text-semantic-danger">{{ formErrors.nama_rekening[0] }}</p>
                        </div>
                    </div>

                    <!-- Alokasi 12 Bulan -->
                    <div class="space-y-2">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="text-xs font-bold text-ink">Alokasi Pagu Kas 12 Bulan <span class="text-semantic-danger">*</span></span>
                            <span class="text-sm font-bold text-ink">
                                Total Tahunan: <span class="text-semantic-success tabular-nums">{{ formatRupiah(totalAlokasi) }}</span>
                            </span>
                        </div>
                        <p v-if="formErrors.alokasi" role="alert" class="text-xs text-semantic-danger">{{ formErrors.alokasi[0] }}</p>

                        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                            <GovCurrencyInput
                                v-for="(bulan, idx) in NAMA_BULAN"
                                :key="idx"
                                v-model="form.alokasi[idx]"
                                :label="`${idx + 1}. ${bulan}`"
                            />
                        </div>
                    </div>
                </form>
            </div>

            <template #footer>
                <GovButton type="button" variant="secondary" :disabled="saving" @click="showCreateModal = false">
                    Batal
                </GovButton>
                <GovButton type="submit" form="budget-create-form" variant="primary" :disabled="saving">
                    {{ saving ? 'Menyimpan...' : 'Simpan Kode Rekening' }}
                </GovButton>
            </template>
        </GovModal>

        <!-- Modal Edit Pagu Bulanan -->
        <GovModal
            :show="Boolean(showEditModal && editingRekening)"
            max-width="2xl"
            @close="showEditModal = false"
        >
            <template #header>
                <div>
                    <h2 class="text-lg font-bold text-ink">Edit Alokasi Pagu Bulanan</h2>
                    <p class="text-xs text-ink-muted font-mono">
                        {{ editingRekening?.kode_rekening }} — {{ editingRekening?.nama_rekening }}
                    </p>
                </div>
            </template>

            <div class="space-y-4">
                <div v-if="editErrorGeneral" role="alert" class="p-3 rounded-lg bg-semantic-danger-soft border border-semantic-danger-border text-xs text-semantic-danger font-medium">
                    {{ editErrorGeneral }}
                </div>

                <form id="budget-edit-form" @submit.prevent="submitEdit" class="space-y-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <span class="text-xs font-bold text-ink">Rincian Alokasi 12 Bulan</span>
                            <p class="text-xs text-ink-muted">
                                Validasi minimum dihitung per bulan (alokasi bulan berjalan minimal sebesar terkunci + realisasi bulan tersebut).
                            </p>
                        </div>
                        <span class="text-sm font-bold text-ink">
                            Total Pagu Baru: <span class="text-semantic-success tabular-nums">{{ formatRupiah(totalEditAlokasi) }}</span>
                        </span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                        <div v-for="(bulan, idx) in NAMA_BULAN" :key="idx" class="space-y-1">
                            <GovCurrencyInput
                                v-model="editAlokasi[idx]"
                                :label="`${idx + 1}. ${bulan}`"
                            />
                            <p
                                class="text-xs tabular-nums"
                                :class="Math.round(Number(editAlokasi[idx] || 0) * 100) < Math.round(editMinRequired[idx] * 100) ? 'text-semantic-danger font-semibold' : 'text-ink-muted'"
                            >
                                Min. bulan ini (terkunci + realisasi): <span class="font-semibold">{{ formatRupiah(editMinRequired[idx]) }}</span>
                            </p>
                        </div>
                    </div>
                </form>
            </div>

            <template #footer>
                <GovButton type="button" variant="secondary" :disabled="savingEdit" @click="showEditModal = false">
                    Batal
                </GovButton>
                <GovButton type="submit" form="budget-edit-form" variant="primary" :disabled="savingEdit">
                    {{ savingEdit ? 'Menyimpan...' : 'Simpan Perubahan Pagu' }}
                </GovButton>
            </template>
        </GovModal>
    </GovAppLayout>
</template>
