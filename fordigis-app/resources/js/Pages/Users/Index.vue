<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import GovAppLayout from '@/Layouts/GovAppLayout.vue';
import GovBadge from '@/Components/UI/GovBadge.vue';
import GovButton from '@/Components/UI/GovButton.vue';
import GovModal from '@/Components/UI/GovModal.vue';
import GovSkeleton from '@/Components/UI/GovSkeleton.vue';
import { useToast } from '@/Composables/useToast';
import { useConfirm } from '@/Composables/useConfirm';
import { useLatestRequest } from '@/Composables/useLatestRequest';

const page = usePage();
const currentUser = computed(() => page.props.auth?.user);
const loadingUnitProfiles = ref(false);

const ROLES = [
    { value: 'BPP', label: 'BPP Kelurahan' },
    { value: 'BP', label: 'Bendahara Pengeluaran (BP Kecamatan)' },
    { value: 'PPTK_KEC', label: 'PPTK Kecamatan' },
    { value: 'PPTK_KEL', label: 'PPTK Kelurahan' },
    { value: 'LURAH', label: 'Lurah (Monitoring)' },
    { value: 'SEKMAT', label: 'Sekretaris Camat / Sekmat (PPK)' },
    { value: 'VERIFIKATOR', label: 'Kasubag Keuangan (Verifikator)' },
    { value: 'KPA', label: 'Camat / KPA (Monitoring)' },
    { value: 'INSPEKTORAT', label: 'Auditor Inspektorat (Monitoring)' },
];

const ROLE_BADGE_MAP = {
    BPP: 'success',
    BP: 'success',
    PPTK_KEC: 'info',
    PPTK_KEL: 'info',
    LURAH: 'warning',
    SEKMAT: 'primary',
    VERIFIKATOR: 'primary',
    KPA: 'primary',
    INSPEKTORAT: 'primary',
};

// State Data
const users = ref([]);
const units = ref([]);
const subActivities = ref([]);
const loading = ref(false);
const loadingSubActivities = ref(false);

// State Filter
const searchQuery = ref('');
const filterUnitId = ref('');
const filterRole = ref('');

const toast = useToast();
const { confirm } = useConfirm();

// State Modal Form Pengguna
const showFormModal = ref(false);
const isEditing = ref(false);
const editingUserId = ref(null);
const saving = ref(false);
const formErrors = ref({});
const formErrorGeneral = ref('');

const form = ref({
    name: '',
    username: '',
    email: '',
    password: '',
    role: 'BPP',
    unit_kerja_id: '',
    nip: '',
    jabatan: '',
    sub_kegiatan_codes: [],
});

async function fetchUnits() {
    try {
        const res = await window.axios.get('/api/v1/budget/units');
        units.value = res.data?.data ?? [];
    } catch {
        units.value = [];
    }
}

const usersRequest = useLatestRequest();
const subActivitiesRequest = useLatestRequest();

async function fetchUsers() {
    const reqSeq = usersRequest.start();
    loading.value = true;
    try {
        const params = {};
        if (searchQuery.value.trim()) params.q = searchQuery.value.trim();
        if (filterUnitId.value) params.unit_kerja_id = filterUnitId.value;
        if (filterRole.value) params.role = filterRole.value;

        const res = await window.axios.get('/api/v1/users', { params });
        if (!usersRequest.isCurrent(reqSeq)) return;
        users.value = res.data?.data ?? [];
    } catch {
        if (!usersRequest.isCurrent(reqSeq)) return;
        toast.error('Gagal memuat daftar pengguna.');
    } finally {
        if (usersRequest.isCurrent(reqSeq)) {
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
        const res = await window.axios.get('/api/v1/users/sub-activities-options', {
            params: { unit_kerja_id: unitId },
        });
        if (!subActivitiesRequest.isCurrent(reqSeq)) return;
        const items = res.data?.data ?? [];
        subActivities.value = items;
        const validCodes = new Set(items.map((item) => item.kode_sub_kegiatan));
        form.value.sub_kegiatan_codes = (form.value.sub_kegiatan_codes || []).filter((code) => validCodes.has(code));
    } catch {
        if (!subActivitiesRequest.isCurrent(reqSeq)) return;
        subActivities.value = [];
    } finally {
        if (subActivitiesRequest.isCurrent(reqSeq)) {
            loadingSubActivities.value = false;
        }
    }
}

const isPptkRole = (role) => ['PPTK_KEC', 'PPTK_KEL'].includes(role);

watch(
    () => [form.value.role, form.value.unit_kerja_id],
    ([role, unitId]) => {
        if (showFormModal.value && isPptkRole(role) && unitId) {
            fetchSubActivities(unitId);
        } else if (!isPptkRole(role)) {
            subActivities.value = [];
        }
    }
);

let searchDebounce = null;
watch(searchQuery, () => {
    if (searchDebounce) clearTimeout(searchDebounce);
    searchDebounce = setTimeout(fetchUsers, 300);
});

onBeforeUnmount(() => {
    if (searchDebounce) clearTimeout(searchDebounce);
});

watch([filterUnitId, filterRole], () => {
    fetchUsers();
});

function resetFilters() {
    searchQuery.value = '';
    filterUnitId.value = '';
    filterRole.value = '';
}

function openCreateModal() {
    isEditing.value = false;
    editingUserId.value = null;
    formErrors.value = {};
    formErrorGeneral.value = '';
    form.value = {
        name: '',
        username: '',
        email: '',
        password: '',
        role: 'BPP',
        unit_kerja_id: units.value[0]?.id ?? '',
        nip: '',
        jabatan: '',
        sub_kegiatan_codes: [],
    };
    showFormModal.value = true;
}

function openEditModal(user) {
    isEditing.value = true;
    editingUserId.value = user.id;
    formErrors.value = {};
    formErrorGeneral.value = '';
    const assignedCodes = (user.pptk_subkegiatan_assignments ?? []).map(
        (item) => item.kode_sub_kegiatan
    );
    form.value = {
        name: user.name ?? '',
        username: user.username ?? '',
        email: user.email ?? '',
        password: '',
        role: user.role ?? 'BPP',
        unit_kerja_id: user.unit_kerja_id ?? '',
        nip: user.nip ?? '',
        jabatan: user.jabatan ?? '',
        sub_kegiatan_codes: assignedCodes,
    };
    showFormModal.value = true;
}

function closeFormModal() {
    showFormModal.value = false;
}

function toggleSubKegiatan(code) {
    const idx = form.value.sub_kegiatan_codes.indexOf(code);
    if (idx === -1) {
        form.value.sub_kegiatan_codes.push(code);
    } else {
        form.value.sub_kegiatan_codes.splice(idx, 1);
    }
}

async function submitForm() {
    saving.value = true;
    formErrors.value = {};
    formErrorGeneral.value = '';

    const payload = {
        name: form.value.name,
        username: form.value.username,
        email: form.value.email || null,
        role: form.value.role,
        unit_kerja_id: form.value.unit_kerja_id,
        nip: form.value.nip || null,
        jabatan: form.value.jabatan || null,
        sub_kegiatan_codes: isPptkRole(form.value.role) ? form.value.sub_kegiatan_codes : [],
    };
    if (form.value.password) {
        payload.password = form.value.password;
    }

    try {
        if (isEditing.value) {
            const res = await window.axios.put(`/api/v1/users/${editingUserId.value}`, payload);
            toast.success(res.data?.message || 'Data pengguna berhasil diperbarui.');
        } else {
            const res = await window.axios.post('/api/v1/users', payload);
            toast.success(res.data?.message || 'Pengguna baru berhasil ditambahkan.');
        }
        showFormModal.value = false;
        await fetchUsers();
    } catch (err) {
        const resData = err.response?.data;
        if (err.response?.status === 422 && resData?.errors) {
            formErrors.value = resData.errors;
            formErrorGeneral.value =
                resData?.error?.message || resData?.message || 'Periksa kembali isian formulir.';
        } else {
            formErrorGeneral.value =
                resData?.error?.message || resData?.message || 'Terjadi kesalahan saat menyimpan pengguna.';
        }
    } finally {
        saving.value = false;
    }
}

async function openDeleteModal(user) {
    await confirm({
        title: 'Konfirmasi Hapus Pengguna',
        message: `Apakah Anda yakin ingin menghapus akun ${user.name}? Demi integritas jejak audit BPK, pengguna yang pernah tercatat dalam riwayat kuitansi tidak dapat dihapus.`,
        details: `@${user.username}`,
        variant: 'danger',
        confirmText: 'Ya, Hapus Pengguna',
        onConfirm: async () => {
            const res = await window.axios.delete(`/api/v1/users/${user.id}`);
            toast.success(res.data?.message || 'Pengguna berhasil dihapus.');
            await fetchUsers();
        },
    });
}

const pegawaiOptions = ref([]);
const selectedPegawaiId = ref('');

const filteredPegawaiOptions = computed(() => {
    if (!form.value.unit_kerja_id) return pegawaiOptions.value;
    return pegawaiOptions.value.filter(
        (p) => Number(p.unit_kerja_id) === Number(form.value.unit_kerja_id)
    );
});

async function fetchPegawaiOptions() {
    try {
        const res = await window.axios.get('/api/v1/pegawai/options', { params: { limit: 500 } });
        pegawaiOptions.value = res.data?.data || [];
    } catch {
        pegawaiOptions.value = [];
    }
}

function applyPegawaiToUserForm(pegawaiId) {
    selectedPegawaiId.value = pegawaiId;
    const p = pegawaiOptions.value.find((item) => String(item.id) === String(pegawaiId));
    if (!p) return;
    form.value.name = p.nama || form.value.name;
    form.value.nip = p.nip || '';
    form.value.jabatan = p.jabatan || '';
    if (!form.value.unit_kerja_id && p.unit_kerja_id) {
        form.value.unit_kerja_id = p.unit_kerja_id;
    }
}

onMounted(async () => {
    await Promise.all([fetchUnits(), fetchUsers(), fetchPegawaiOptions()]);
});

// State Modal Pejabat & Kop Unit Kerja
const showUnitProfilesModal = ref(false);
const unitProfiles = ref([]);
const selectedUnitProfileId = ref('');
const savingUnitProfile = ref(false);
const unitProfileForm = ref({
    pejabat_nama: '',
    pejabat_nip: '',
    pejabat_jabatan: '',
    bendahara_nama: '',
    bendahara_nip: '',
    kop_alamat: '',
    kop_telepon_email: '',
    kop_kode_pos: '',
});

function selectUnitProfile(unit) {
    selectedUnitProfileId.value = unit.id;
    unitProfileForm.value = {
        pejabat_nama: unit.pejabat_nama || '',
        pejabat_nip: unit.pejabat_nip || '',
        pejabat_jabatan: unit.pejabat_jabatan || '',
        bendahara_nama: unit.bendahara_nama || '',
        bendahara_nip: unit.bendahara_nip || '',
        kop_alamat: unit.kop_alamat || '',
        kop_telepon_email: unit.kop_telepon_email || '',
        kop_kode_pos: unit.kop_kode_pos || '',
    };
}

async function openUnitProfilesModal() {
    showUnitProfilesModal.value = true;
    loadingUnitProfiles.value = true;
    try {
        const res = await window.axios.get('/api/v1/users/units-profile');
        unitProfiles.value = res.data?.data || [];
        if (unitProfiles.value.length > 0) {
            selectUnitProfile(unitProfiles.value[0]);
        }
    } catch {
        toast.error('Gagal memuat daftar profil unit kerja.');
    } finally {
        loadingUnitProfiles.value = false;
    }
}

async function submitUnitProfile() {
    if (!selectedUnitProfileId.value) return;
    savingUnitProfile.value = true;
    try {
        const res = await window.axios.put(`/api/v1/users/units-profile/${selectedUnitProfileId.value}`, unitProfileForm.value);
        const updated = res.data?.data;
        if (updated) {
            const idx = unitProfiles.value.findIndex((u) => u.id === updated.id);
            if (idx !== -1) unitProfiles.value[idx] = updated;
        }
        toast.success(res.data?.message || 'Profil pejabat & kop unit berhasil disimpan.');
    } catch (err) {
        toast.error(err?.response?.data?.message || 'Gagal menyimpan profil unit kerja.');
    } finally {
        savingUnitProfile.value = false;
    }
}
</script>

<template>
    <Head title="Kelola Pengguna & Penugasan PPTK" />

    <GovAppLayout>
        <div class="space-y-4">
            <!-- Header Halaman -->
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h1 class="text-lg font-bold tracking-tight text-ink">
                        Kelola Pengguna &amp; Penugasan PPTK
                    </h1>
                    <p class="text-xs text-ink-muted">
                        Pengaturan akun operator, PPTK, verifikator, bendahara, dan penugasan sub-kegiatan unit kerja.
                    </p>
                </div>
                <div class="flex items-center gap-2">
                    <GovButton variant="secondary" size="sm" @click="openUnitProfilesModal">
                        Pejabat &amp; Kop Unit
                    </GovButton>
                    <GovButton variant="primary" size="sm" @click="openCreateModal">
                        + Tambah Pengguna
                    </GovButton>
                </div>
            </div>

            <!-- Filter Bar -->
            <div class="rounded-lg border border-hairline bg-surface p-3 shadow-subtle">
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-4">
                    <div class="sm:col-span-2">
                        <label for="users-search" class="mb-1.5 block text-xs font-medium text-ink-secondary">
                            Cari Nama / Email / NIP / Jabatan
                        </label>
                        <input
                            id="users-search"
                            v-model="searchQuery"
                            type="text"
                            placeholder="Ketik kata kunci pencarian..."
                            class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
                        />
                    </div>
                    <div>
                        <label for="users-filter-unit" class="mb-1.5 block text-xs font-medium text-ink-secondary">
                            Unit Kerja
                        </label>
                        <select
                            id="users-filter-unit"
                            v-model="filterUnitId"
                            class="w-full rounded-md border border-hairline px-2.5 py-1.5 text-xs text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
                        >
                            <option value="">Semua Unit Kerja</option>
                            <option v-for="unit in units" :key="unit.id" :value="unit.id">
                                {{ unit.name || unit.nama_unit }}
                            </option>
                        </select>
                    </div>
                    <div>
                        <label for="users-filter-role" class="mb-1.5 block text-xs font-medium text-ink-secondary">
                            Peran
                        </label>
                        <div class="flex gap-2">
                            <select
                                id="users-filter-role"
                                v-model="filterRole"
                                class="w-full rounded-md border border-hairline px-2.5 py-1.5 text-xs text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
                            >
                                <option value="">Semua Peran</option>
                                <option v-for="r in ROLES" :key="r.value" :value="r.value">
                                    {{ r.label }}
                                </option>
                            </select>
                            <button
                                v-if="searchQuery || filterUnitId || filterRole"
                                type="button"
                                class="shrink-0 rounded-md border border-hairline px-2.5 py-1.5 text-xs font-medium text-ink-muted hover:bg-raised"
                                @click="resetFilters"
                            >
                                Reset
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Tabel Pengguna Kompak -->
            <div class="overflow-hidden rounded-lg border border-hairline bg-surface shadow-subtle">
                <!-- Mobile Card View (< md) -->
                <div class="md:hidden divide-y divide-hairline">
                    <div v-if="loading" aria-busy="true" class="p-4 space-y-3">
                        <GovSkeleton class="h-20 w-full rounded-lg" />
                        <GovSkeleton class="h-20 w-full rounded-lg" />
                    </div>
                    <div v-else-if="users.length === 0" class="p-8 text-center text-xs text-ink-muted">
                        Tidak ada pengguna yang sesuai dengan kriteria pencarian.
                    </div>
                    <div v-for="u in users" v-else :key="`mob-${u.id}`" class="p-4 space-y-2 text-xs">
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <div class="font-semibold text-ink">{{ u.name }}</div>
                                <div class="font-mono text-ink-muted">@{{ u.username }}</div>
                            </div>
                            <GovBadge :variant="ROLE_BADGE_MAP[u.role] || 'neutral'">{{ u.role }}</GovBadge>
                        </div>
                        <div class="text-ink-secondary">{{ u.unit_kerja?.nama_unit || '-' }} • {{ u.jabatan || '-' }}</div>
                        <div class="flex items-center justify-end gap-2 pt-1">
                            <button type="button" class="min-h-[44px] px-3 rounded border border-hairline text-xs font-semibold text-ink" @click="openEditModal(u)">Ubah</button>
                            <button
                                type="button"
                                :disabled="currentUser?.id === u.id"
                                :class="['min-h-[44px] px-3 rounded border text-xs font-semibold', currentUser?.id === u.id ? 'cursor-not-allowed border-hairline text-ink-muted' : 'border-semantic-danger-border text-semantic-danger hover:bg-semantic-danger-soft']"
                                @click="openDeleteModal(u)"
                            >Hapus</button>
                        </div>
                    </div>
                </div>

                <!-- Desktop Table (>= md) -->
                <div class="hidden md:block overflow-x-auto scrollbar-thin">
                    <table class="min-w-full divide-y divide-hairline text-left text-xs">
                        <thead class="bg-raised text-xs font-semibold text-ink-muted">
                            <tr>
                                <th class="px-4 py-2.5">Nama &amp; Email</th>
                                <th class="px-4 py-2.5">NIP &amp; Jabatan</th>
                                <th class="px-4 py-2.5">Unit Kerja</th>
                                <th class="px-4 py-2.5">Peran</th>
                                <th class="px-4 py-2.5">Sub-Kegiatan PPTK</th>
                                <th class="px-4 py-2.5 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-hairline bg-surface">
                            <tr v-if="loading">
                                <td colspan="6" class="px-4 py-8 text-center text-xs text-ink-muted">
                                    Memuat daftar pengguna...
                                </td>
                            </tr>
                            <tr v-else-if="users.length === 0">
                                <td colspan="6" class="px-4 py-8 text-center text-xs text-ink-muted">
                                    Tidak ada pengguna yang sesuai dengan kriteria pencarian.
                                </td>
                            </tr>
                            <tr
                                v-for="u in users"
                                v-else
                                :key="u.id"
                                class="hover:bg-raised/70"
                            >
                                <td class="px-4 py-2.5">
                                    <div class="font-semibold text-ink">{{ u.name }}</div>
                                    <div class="font-mono text-xs text-ink-muted">@{{ u.username }}<span v-if="u.email"> · {{ u.email }}</span></div>
                                </td>
                                <td class="px-4 py-2.5">
                                    <div class="font-mono text-xs tabular-nums text-ink">
                                        {{ u.nip || '-' }}
                                    </div>
                                    <div class="text-xs text-ink-muted">{{ u.jabatan || '-' }}</div>
                                </td>
                                <td class="px-4 py-2.5 text-ink">
                                    {{ u.unit_kerja?.nama_unit || '-' }}
                                </td>
                                <td class="px-4 py-2.5">
                                    <GovBadge :variant="ROLE_BADGE_MAP[u.role] || 'neutral'">
                                        {{ u.role }}
                                    </GovBadge>
                                </td>
                                <td class="px-4 py-2.5">
                                    <div
                                        v-if="isPptkRole(u.role) && u.pptk_subkegiatan_assignments?.length"
                                        class="flex flex-wrap gap-1"
                                    >
                                        <span
                                            v-for="assign in u.pptk_subkegiatan_assignments"
                                            :key="assign.id"
                                            class="inline-flex items-center rounded border border-hairline bg-raised px-1.5 py-0.5 font-mono text-xs tabular-nums text-ink-secondary"
                                        >
                                            {{ assign.kode_sub_kegiatan }}
                                        </span>
                                    </div>
                                    <span v-else class="text-xs text-ink-muted">-</span>
                                </td>
                                <td class="px-4 py-2.5 text-right whitespace-nowrap">
                                    <div class="inline-flex items-center gap-2">
                                        <button
                                            type="button"
                                            class="rounded border border-hairline px-2.5 py-1 text-xs font-semibold text-ink hover:bg-raised"
                                            @click="openEditModal(u)"
                                        >
                                            Ubah
                                        </button>
                                        <button
                                            type="button"
                                            :disabled="currentUser?.id === u.id"
                                            :class="[
                                                'rounded border px-2.5 py-1 text-xs font-semibold',
                                                currentUser?.id === u.id
                                                    ? 'cursor-not-allowed border-hairline text-ink-muted'
                                                    : 'border-semantic-danger-border text-semantic-danger hover:bg-semantic-danger-soft',
                                            ]"
                                            @click="openDeleteModal(u)"
                                        >
                                            Hapus
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- Modal Tambah / Ubah Pengguna -->
        <GovModal
            :show="showFormModal"
            :title="isEditing ? 'Ubah Data Pengguna' : 'Tambah Pengguna Baru'"
            max-width="2xl"
            @close="closeFormModal"
        >
            <form id="user-form" class="space-y-4" @submit.prevent="submitForm">
                <div
                    v-if="formErrorGeneral"
                    role="alert"
                    class="rounded-md border border-semantic-danger-border bg-semantic-danger-soft px-3 py-2 text-xs text-semantic-danger"
                >
                    {{ formErrorGeneral }}
                </div>

                <div class="rounded-md border border-hairline bg-raised p-3">
                    <label for="user-pegawai-sync" class="mb-1 block text-xs font-medium text-ink-secondary">
                        Sinkronkan dari Master Pegawai <span class="font-normal text-ink-muted">(Opsional — klik pilih untuk mengisi Nama, NIP, Jabatan)</span>
                    </label>
                    <select
                        id="user-pegawai-sync"
                        :value="selectedPegawaiId"
                        class="w-full rounded-md border border-hairline bg-surface px-2.5 py-1.5 text-xs text-ink focus:border-accent focus:outline-none"
                        @change="applyPegawaiToUserForm($event.target.value)"
                    >
                        <option value="">-- Pilih Pegawai dari Master Pegawai --</option>
                        <option v-for="p in filteredPegawaiOptions" :key="p.id" :value="p.id">
                            {{ p.nama }}{{ p.nip ? ` (${p.nip})` : ' (Non-ASN)' }}{{ p.jabatan ? ` · ${p.jabatan}` : '' }}
                        </option>
                    </select>
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label for="user-name" class="mb-1 block text-xs font-medium text-ink-muted">
                            Nama Lengkap <span class="text-semantic-danger">*</span>
                        </label>
                        <input
                            id="user-name"
                            v-model="form.name"
                            type="text"
                            required
                            class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs focus:border-accent focus:outline-none"
                        />
                        <p v-if="formErrors.name" role="alert" class="mt-1 text-xs text-semantic-danger">
                            {{ formErrors.name[0] }}
                        </p>
                    </div>

                    <div>
                        <label for="user-username" class="mb-1 block text-xs font-medium text-ink-muted">
                            Username Login <span class="text-semantic-danger">*</span>
                        </label>
                        <input
                            id="user-username"
                            v-model="form.username"
                            type="text"
                            required
                            placeholder="Contoh: operator.pataruman"
                            class="w-full rounded-md border border-hairline px-3 py-1.5 font-mono text-xs focus:border-accent focus:outline-none"
                        />
                        <p v-if="formErrors.username" role="alert" class="mt-1 text-xs text-semantic-danger">
                            {{ formErrors.username[0] }}
                        </p>
                    </div>

                    <div>
                        <label for="user-email" class="mb-1 block text-xs font-medium text-ink-muted">
                            Email Dinas <span class="text-xs text-ink-muted">(Opsional)</span>
                        </label>
                        <input
                            id="user-email"
                            v-model="form.email"
                            type="email"
                            class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs focus:border-accent focus:outline-none"
                        />
                        <p v-if="formErrors.email" role="alert" class="mt-1 text-xs text-semantic-danger">
                            {{ formErrors.email[0] }}
                        </p>
                    </div>

                    <div>
                        <label for="user-password" class="mb-1 block text-xs font-medium text-ink-muted">
                            Kata Sandi
                            <span v-if="!isEditing" class="text-semantic-danger">*</span>
                        </label>
                        <input
                            id="user-password"
                            v-model="form.password"
                            type="password"
                            :required="!isEditing"
                            :placeholder="isEditing ? 'Kosongkan jika tidak diubah' : 'Minimal 8 karakter'"
                            class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs focus:border-accent focus:outline-none"
                        />
                        <p v-if="formErrors.password" role="alert" class="mt-1 text-xs text-semantic-danger">
                            {{ formErrors.password[0] }}
                        </p>
                    </div>

                    <div>
                        <label for="user-role" class="mb-1 block text-xs font-medium text-ink-muted">
                            Peran Sistem <span class="text-semantic-danger">*</span>
                        </label>
                        <select
                            id="user-role"
                            v-model="form.role"
                            required
                            class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs focus:border-accent focus:outline-none"
                        >
                            <option v-for="r in ROLES" :key="r.value" :value="r.value">
                                {{ r.label }}
                            </option>
                        </select>
                        <p v-if="formErrors.role" role="alert" class="mt-1 text-xs text-semantic-danger">
                            {{ formErrors.role[0] }}
                        </p>
                    </div>

                    <div>
                        <label for="user-unit" class="mb-1 block text-xs font-medium text-ink-muted">
                            Unit Kerja <span class="text-semantic-danger">*</span>
                        </label>
                        <select
                            id="user-unit"
                            v-model="form.unit_kerja_id"
                            required
                            class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs focus:border-accent focus:outline-none"
                        >
                            <option value="" disabled>Pilih Unit Kerja</option>
                            <option v-for="unit in units" :key="unit.id" :value="unit.id">
                                {{ unit.name || unit.nama_unit }}
                            </option>
                        </select>
                        <p v-if="formErrors.unit_kerja_id" role="alert" class="mt-1 text-xs text-semantic-danger">
                            {{ formErrors.unit_kerja_id[0] }}
                        </p>
                    </div>

                    <div>
                        <label for="user-nip" class="mb-1 block text-xs font-medium text-ink-muted">
                            NIP
                        </label>
                        <input
                            id="user-nip"
                            v-model="form.nip"
                            type="text"
                            class="w-full rounded-md border border-hairline px-3 py-1.5 font-mono text-xs tabular-nums focus:border-accent focus:outline-none"
                        />
                    </div>

                    <div class="sm:col-span-2">
                        <label for="user-jabatan" class="mb-1 block text-xs font-medium text-ink-muted">
                            Jabatan
                        </label>
                        <input
                            id="user-jabatan"
                            v-model="form.jabatan"
                            type="text"
                            class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs focus:border-accent focus:outline-none"
                        />
                    </div>
                </div>

                <!-- Checklist Penugasan Sub-Kegiatan khusus Peran PPTK -->
                <div
                    v-if="isPptkRole(form.role)"
                    class="rounded-md border border-hairline bg-raised p-3"
                >
                    <div class="mb-2 flex items-center justify-between">
                        <span class="text-xs font-semibold text-ink">
                            Penugasan Sub-Kegiatan PPTK
                        </span>
                        <span class="font-mono text-xs tabular-nums text-ink-muted">
                            {{ form.sub_kegiatan_codes.length }} dipilih
                        </span>
                    </div>

                    <div v-if="loadingSubActivities" class="py-2 text-xs text-ink-muted">
                        Memuat daftar sub-kegiatan unit...
                    </div>
                    <div
                        v-else-if="subActivities.length === 0"
                        class="py-2 text-xs text-ink-muted"
                    >
                        Belum ada sub-kegiatan RAK pada unit kerja ini.
                    </div>
                    <div v-else class="max-h-44 space-y-1.5 overflow-y-auto pr-1">
                        <label
                            v-for="sa in subActivities"
                            :key="sa.kode_sub_kegiatan"
                            class="flex cursor-pointer items-start gap-2 rounded border border-hairline bg-surface px-2.5 py-1.5 text-xs hover:bg-raised"
                        >
                            <input
                                type="checkbox"
                                :checked="form.sub_kegiatan_codes.includes(sa.kode_sub_kegiatan)"
                                class="mt-0.5 rounded border-hairline text-ink focus:ring-accent"
                                @change="toggleSubKegiatan(sa.kode_sub_kegiatan)"
                            />
                            <div>
                                <div class="font-mono text-xs font-semibold tabular-nums text-ink">
                                    {{ sa.kode_sub_kegiatan }}
                                </div>
                                <div class="text-xs text-ink">
                                    {{ sa.nama_sub_kegiatan }}
                                </div>
                            </div>
                        </label>
                    </div>
                </div>
            </form>

            <template #footer>
                <GovButton type="button" variant="secondary" size="sm" @click="closeFormModal">
                    Batal
                </GovButton>
                <GovButton type="submit" form="user-form" variant="primary" size="sm" :disabled="saving">
                    {{ saving ? 'Menyimpan...' : isEditing ? 'Simpan Perubahan' : 'Simpan Pengguna' }}
                </GovButton>
            </template>
        </GovModal>

        <!-- Modal Sinkronisasi Pejabat & Kop Surat Unit Kerja -->
        <GovModal
            :show="showUnitProfilesModal"
            max-width="2xl"
            @close="showUnitProfilesModal = false"
        >
            <template #header>
                <div>
                    <h2 class="text-sm font-bold text-ink">
                        Pejabat Penandatangan &amp; Kop Surat Unit
                    </h2>
                    <p class="text-xs text-ink-muted">
                        Digunakan otomatis pada kop surat dan kolom tanda tangan PDF SPPD.
                    </p>
                </div>
            </template>

            <div v-if="loadingUnitProfiles" aria-busy="true" class="space-y-3">
                <GovSkeleton class="h-10 w-full rounded-md" />
                <GovSkeleton class="h-32 w-full rounded-md" />
            </div>

            <form v-else id="unit-profile-form" class="space-y-3" @submit.prevent="submitUnitProfile">
                <div>
                    <label for="profile-unit-select" class="mb-1 block text-xs font-medium text-ink-secondary">Pilih Unit Kerja</label>
                    <select
                        id="profile-unit-select"
                        :value="selectedUnitProfileId"
                        class="w-full rounded-md border border-hairline px-2.5 py-1.5 text-xs text-ink focus:border-accent focus:outline-none focus:ring-1 focus:ring-accent"
                        @change="selectUnitProfile(unitProfiles.find((u) => String(u.id) === String($event.target.value)))"
                    >
                        <option v-for="u in unitProfiles" :key="u.id" :value="u.id">
                            {{ u.nama_unit }} ({{ u.tipe }})
                        </option>
                    </select>
                </div>

                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                    <div>
                        <label for="profile-pejabat-nama" class="mb-1 block text-xs font-medium text-ink-secondary">Nama Lurah / Camat</label>
                        <input id="profile-pejabat-nama" v-model="unitProfileForm.pejabat_nama" type="text" class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs text-ink" />
                    </div>
                    <div>
                        <label for="profile-pejabat-nip" class="mb-1 block text-xs font-medium text-ink-secondary">NIP Lurah / Camat</label>
                        <input id="profile-pejabat-nip" v-model="unitProfileForm.pejabat_nip" type="text" class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs text-ink" />
                    </div>
                    <div class="sm:col-span-2">
                        <label for="profile-pejabat-jabatan" class="mb-1 block text-xs font-medium text-ink-secondary">Jabatan Penandatangan</label>
                        <input id="profile-pejabat-jabatan" v-model="unitProfileForm.pejabat_jabatan" type="text" class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs text-ink" />
                    </div>
                    <div>
                        <label for="profile-bendahara-nama" class="mb-1 block text-xs font-medium text-ink-secondary">Nama Bendahara (BPP / BP)</label>
                        <input id="profile-bendahara-nama" v-model="unitProfileForm.bendahara_nama" type="text" class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs text-ink" />
                    </div>
                    <div>
                        <label for="profile-bendahara-nip" class="mb-1 block text-xs font-medium text-ink-secondary">NIP Bendahara (BPP / BP)</label>
                        <input id="profile-bendahara-nip" v-model="unitProfileForm.bendahara_nip" type="text" class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs text-ink" />
                    </div>
                    <div class="sm:col-span-2">
                        <label for="profile-kop-alamat" class="mb-1 block text-xs font-medium text-ink-secondary">Alamat Kop Surat</label>
                        <input id="profile-kop-alamat" v-model="unitProfileForm.kop_alamat" type="text" class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs text-ink" />
                    </div>
                    <div>
                        <label for="profile-kop-telp" class="mb-1 block text-xs font-medium text-ink-secondary">Telepon / Email Kop</label>
                        <input id="profile-kop-telp" v-model="unitProfileForm.kop_telepon_email" type="text" class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs text-ink" />
                    </div>
                    <div>
                        <label for="profile-kop-pos" class="mb-1 block text-xs font-medium text-ink-secondary">Kode Pos</label>
                        <input id="profile-kop-pos" v-model="unitProfileForm.kop_kode_pos" type="text" class="w-full rounded-md border border-hairline px-3 py-1.5 text-xs text-ink" />
                    </div>
                </div>
            </form>

            <template #footer>
                <GovButton type="button" variant="secondary" size="sm" @click="showUnitProfilesModal = false">
                    Tutup
                </GovButton>
                <GovButton type="submit" form="unit-profile-form" variant="primary" size="sm" :disabled="savingUnitProfile || loadingUnitProfiles">
                    {{ savingUnitProfile ? 'Menyimpan...' : 'Simpan Profil Unit' }}
                </GovButton>
            </template>
        </GovModal>
    </GovAppLayout>
</template>
