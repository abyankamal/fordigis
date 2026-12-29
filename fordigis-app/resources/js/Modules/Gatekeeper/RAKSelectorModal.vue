<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount, nextTick } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { X, Check, Search, ChevronDown, Lock } from 'lucide-vue-next';
import GovButton from '@/Components/UI/GovButton.vue';
import { budgetService } from '@/Services/budgetService';
import { useLatestRequest } from '@/Composables/useLatestRequest';
import { formatRupiah } from '@/Utils/currency';
import { NAMA_BULAN } from '@/Utils/date';
import { BUDGET_CATEGORIES, normalizeCategoryCode } from '@/Constants/budgetCategories';

const props = defineProps({
    show: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['close', 'select']);

const dialogRef = ref(null);
const pointerStartedOnBackdrop = ref(false);

watch(
    () => props.show,
    async (open) => {
        await nextTick();
        const el = dialogRef.value;
        if (!el) return;
        if (open) {
            if (!el.open) el.showModal();
        } else if (el.open) {
            el.close();
        }
    },
    { immediate: true }
);

function handleNativeCancel(event) {
    event.preventDefault();
    emit('close');
}

function handlePointerDown(event) {
    pointerStartedOnBackdrop.value = event.target === dialogRef.value;
}

function handleBackdropClick(event) {
    if (pointerStartedOnBackdrop.value && event.target === dialogRef.value) {
        emit('close');
    }
    pointerStartedOnBackdrop.value = false;
}

const page = usePage();
const currentUser = computed(() => page.props.auth?.user);
const isUnitScoped = computed(() => !currentUser.value?.can_input_cross_unit);

const units = ref([]);
const subActivities = ref([]);
const accounts = ref([]);

const currentMonthFallback = new Date().getMonth() + 1;

const selectedUnitId = ref('');
const selectedSubActivityId = ref('');
const selectedAccountId = ref('');
const selectedMonth = ref(currentMonthFallback);

const rakContext = ref(null);
const loadingContext = ref(false);
const activeMonth = computed(() => Number(rakContext.value?.active_system_month || currentMonthFallback));

onMounted(async () => {
    try {
        units.value = await budgetService.getUnits();
        if (isUnitScoped.value && currentUser.value?.unit_kerja_id) {
            selectedUnitId.value = currentUser.value.unit_kerja_id;
        } else if (units.value.length === 1) {
            selectedUnitId.value = units.value[0].id;
        }
    } catch {
        units.value = [];
    }
});

// Watch pergantian Unit
const unitRequest = useLatestRequest();
watch(selectedUnitId, async (newVal) => {
    const reqId = unitRequest.start();
    selectedSubActivityId.value = '';
    selectedAccountId.value = '';
    accounts.value = [];
    rakContext.value = null;

    if (newVal) {
        try {
            const subs = await budgetService.getSubActivitiesByUnit(newVal, {
                for_input: 1,
                include_kecamatan_sppd: 1,
            });
            if (!unitRequest.isCurrent(reqId)) return;
            subActivities.value = subs;
            if (subActivities.value.length === 1) {
                selectedSubActivityId.value = subActivities.value[0].id;
            }
        } catch {
            if (!unitRequest.isCurrent(reqId)) return;
            subActivities.value = [];
        }
    } else {
        subActivities.value = [];
    }
});

// Watch pergantian Subkegiatan
watch(selectedSubActivityId, (newVal) => {
    selectedAccountId.value = '';
    rakContext.value = null;

    if (newVal) {
        const found = subActivities.value.find(s => String(s.id) === String(newVal));
        accounts.value = found ? (found.rekening || []) : [];
    } else {
        accounts.value = [];
    }
});

// Searchable dropdown state untuk Subkegiatan
const subActivityDropdownOpen = ref(false);
const subActivitySearch = ref('');
const subActivityDropdownRef = ref(null);
const subActivitySearchInputRef = ref(null);

const selectedSubActivity = computed(() => {
    return subActivities.value.find(s => String(s.id) === String(selectedSubActivityId.value)) || null;
});

const filteredSubActivities = computed(() => {
    const q = subActivitySearch.value.trim().toLowerCase();
    if (!q) return subActivities.value;
    return subActivities.value.filter(s => `${s.code} ${s.name}`.toLowerCase().includes(q));
});

async function toggleSubActivityDropdown() {
    if (!selectedUnitId.value) return;
    subActivityDropdownOpen.value = !subActivityDropdownOpen.value;
    if (subActivityDropdownOpen.value) {
        subActivitySearch.value = '';
        await nextTick();
        subActivitySearchInputRef.value?.focus();
    }
}

function selectSubActivity(sub) {
    selectedSubActivityId.value = sub.id;
    subActivityDropdownOpen.value = false;
    subActivitySearch.value = '';
}

function handleClickOutsideSubActivity(event) {
    if (
        subActivityDropdownOpen.value &&
        subActivityDropdownRef.value &&
        !subActivityDropdownRef.value.contains(event.target)
    ) {
        subActivityDropdownOpen.value = false;
    }
}

onMounted(() => {
    document.addEventListener('mousedown', handleClickOutsideSubActivity);
});

onBeforeUnmount(() => {
    document.removeEventListener('mousedown', handleClickOutsideSubActivity);
});

watch(selectedUnitId, () => {
    subActivityDropdownOpen.value = false;
    subActivitySearch.value = '';
});

// Watch pergantian Rekening atau Bulan RAK
const contextRequest = useLatestRequest();
watch([selectedAccountId, selectedMonth], async ([accId, month]) => {
    const reqId = contextRequest.start();
    rakContext.value = null;
    if (accId && month) {
        loadingContext.value = true;
        try {
            const ctx = await budgetService.getRakContext(accId, month);
            if (contextRequest.isCurrent(reqId)) {
                rakContext.value = ctx;
            }
        } catch {
            if (contextRequest.isCurrent(reqId)) {
                rakContext.value = null;
            }
        } finally {
            if (contextRequest.isCurrent(reqId)) {
                loadingContext.value = false;
            }
        }
    } else {
        loadingContext.value = false;
    }
});

const selectedAccountData = computed(() => {
    return accounts.value.find(a => a.id === Number(selectedAccountId.value));
});

const categoryInfo = computed(() => {
    if (!selectedAccountData.value) return null;
    const catCode = normalizeCategoryCode(selectedAccountData.value.kategori);
    const key = catCode.replace('.', '');
    return BUDGET_CATEGORIES[key] || { code: catCode, name: 'Belanja Barang/Jasa', description: '' };
});

const canProceed = computed(() => {
    return (
        selectedUnitId.value &&
        selectedSubActivityId.value &&
        selectedAccountId.value &&
        selectedMonth.value &&
        !loadingContext.value &&
        rakContext.value &&
        rakContext.value.sisa_dapat_digunakan > 0
    );
});

function handleConfirm() {
    if (!canProceed.value) return;

    const selectedUnit = units.value.find(u => Number(u.id) === Number(selectedUnitId.value));
    const selectedSub = subActivities.value.find(s => String(s.id) === String(selectedSubActivityId.value) || s.code === selectedSubActivityId.value);

    emit('select', {
        unit: selectedUnit,
        subActivity: selectedSub,
        account: selectedAccountData.value,
        category: categoryInfo.value,
        month: selectedMonth.value,
        monthName: NAMA_BULAN[selectedMonth.value - 1],
        rakContext: rakContext.value,
    });
}
</script>

<template>
    <dialog
        ref="dialogRef"
        aria-labelledby="rak-selector-title"
        class="w-[calc(100vw-2rem)] max-w-4xl max-h-[90dvh] overflow-y-auto rounded-xl bg-surface text-ink border border-hairline p-0 shadow-floating backdrop:bg-ink/40"
        @cancel="handleNativeCancel"
        @pointerdown="handlePointerDown"
        @click="handleBackdropClick"
    >
        <div>
            <!-- Modal Header -->
            <div class="bg-surface px-6 py-4 flex items-center justify-between border-b border-hairline">
                <div class="flex items-center gap-3">
                    <div class="w-9 h-9 rounded-lg bg-accent-soft border border-accent-border flex items-center justify-center text-accent shrink-0">
                        <Lock class="w-4 h-4" :stroke-width="1.5" />
                    </div>
                    <div>
                        <h3 id="rak-selector-title" class="text-base font-semibold text-ink">
                            Pre-Entry Gatekeeper & RAK Selector
                        </h3>
                        <p class="text-xs text-ink-muted mt-0.5">
                            Kunci unit organisasi, subkegiatan, rekening belanja, dan bulan alokasi RAK sebelum memulai kuitansi
                        </p>
                    </div>
                </div>
                <button
                    type="button"
                    @click="$emit('close')"
                    class="min-w-[44px] min-h-[44px] sm:min-w-0 sm:min-h-0 sm:w-8 sm:h-8 inline-flex items-center justify-center text-ink-muted hover:text-ink hover:bg-raised rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-accent transition-colors duration-150 ease-unslop"
                    title="Tutup"
                    aria-label="Tutup"
                >
                    <X class="w-4 h-4" :stroke-width="1.5" />
                </button>
            </div>

                <!-- Modal Body: 2 Columns Layout -->
                <div class="p-6 grid grid-cols-1 md:grid-cols-12 gap-6 bg-canvas">
                    <!-- Sisi Kiri (Kolom 1 - 7): Hierarki Anggaran & Bulan RAK -->
                    <div class="md:col-span-7 space-y-4">
                        <!-- Select 1: Unit Organisasi -->
                        <div>
                            <label for="rak-unit-select" class="block text-xs font-medium text-ink-secondary mb-1.5">
                                1. Unit Organisasi / SKPD <span class="text-semantic-danger">*</span>
                            </label>
                            <select
                                id="rak-unit-select"
                                v-model="selectedUnitId"
                                :disabled="isUnitScoped"
                                class="w-full h-10 text-xs rounded-lg border-hairline bg-surface px-3 focus:border-accent focus:ring-1 focus:ring-accent text-ink font-medium disabled:bg-raised disabled:text-ink-muted"
                            >
                                <option value="" disabled>-- Pilih Unit Organisasi --</option>
                                <option v-for="u in units" :key="u.id" :value="u.id">
                                    {{ u.code }} - {{ u.name }}
                                </option>
                            </select>
                        </div>

                        <!-- Select 2: Subkegiatan (Searchable) -->
                        <div ref="subActivityDropdownRef" class="relative">
                            <label for="rak-subactivity-trigger" class="block text-xs font-medium text-ink-secondary mb-1.5">
                                2. Program & Subkegiatan <span class="text-semantic-danger">*</span>
                            </label>
                            <button
                                id="rak-subactivity-trigger"
                                type="button"
                                :disabled="!selectedUnitId"
                                :aria-expanded="subActivityDropdownOpen"
                                aria-haspopup="listbox"
                                aria-controls="rak-subactivity-listbox"
                                @click="toggleSubActivityDropdown"
                                class="w-full h-10 text-xs rounded-lg border border-hairline bg-surface px-3 flex items-center justify-between gap-2 text-left focus:outline-none focus:border-accent focus:ring-1 focus:ring-accent font-medium disabled:bg-raised disabled:text-ink-muted disabled:cursor-not-allowed"
                                :class="selectedSubActivity ? 'text-ink' : 'text-ink-muted'"
                            >
                                <span class="truncate">
                                    {{ selectedSubActivity ? `${selectedSubActivity.code} - ${selectedSubActivity.name}` : '-- Pilih Subkegiatan --' }}
                                </span>
                                <ChevronDown
                                    class="w-4 h-4 shrink-0 text-ink-muted transition-transform duration-150"
                                    :class="{ 'rotate-180': subActivityDropdownOpen }"
                                />
                            </button>

                            <div
                                v-if="subActivityDropdownOpen"
                                class="absolute z-30 mt-1 w-full rounded-lg border border-hairline bg-surface shadow-lg overflow-hidden"
                            >
                                <div class="p-2 border-b border-hairline bg-raised/50">
                                    <div class="relative">
                                        <Search class="w-3.5 h-3.5 text-ink-muted absolute left-2.5 top-1/2 -translate-y-1/2 pointer-events-none" />
                                        <input
                                            ref="subActivitySearchInputRef"
                                            v-model="subActivitySearch"
                                            type="text"
                                            aria-label="Cari kode atau nama subkegiatan"
                                            placeholder="Cari kode atau nama subkegiatan..."
                                            @keydown.esc.stop="subActivityDropdownOpen = false"
                                            class="w-full h-8 pl-8 pr-8 text-xs rounded-md border border-hairline bg-surface text-ink placeholder:text-ink-muted focus:outline-none focus:border-accent focus:ring-1 focus:ring-accent"
                                        />
                                        <button
                                            v-if="subActivitySearch"
                                            type="button"
                                            @click="subActivitySearch = ''"
                                            class="absolute right-1 top-1/2 -translate-y-1/2 min-w-[24px] min-h-[24px] inline-flex items-center justify-center rounded text-ink-muted hover:text-ink"
                                            aria-label="Hapus pencarian"
                                        >
                                            <X class="w-3.5 h-3.5" />
                                        </button>
                                    </div>
                                </div>

                                <ul id="rak-subactivity-listbox" role="listbox" class="max-h-56 overflow-y-auto py-1">
                                    <li v-if="filteredSubActivities.length === 0" class="px-3 py-2.5 text-xs text-ink-muted text-center">
                                        Subkegiatan tidak ditemukan
                                    </li>
                                    <li v-for="s in filteredSubActivities" :key="s.id" role="none">
                                        <button
                                            type="button"
                                            role="option"
                                            :aria-selected="String(s.id) === String(selectedSubActivityId)"
                                            @click="selectSubActivity(s)"
                                            class="w-full px-3 py-2 text-left text-xs flex items-start justify-between gap-2 hover:bg-raised transition-colors"
                                            :class="String(s.id) === String(selectedSubActivityId) ? 'bg-accent/10 text-accent font-semibold' : 'text-ink'"
                                        >
                                            <span class="leading-snug">{{ s.code }} - {{ s.name }}</span>
                                            <Check
                                                v-if="String(s.id) === String(selectedSubActivityId)"
                                                class="w-3.5 h-3.5 shrink-0 mt-0.5 text-accent"
                                            />
                                        </button>
                                    </li>
                                </ul>
                            </div>
                        </div>

                        <!-- Select 3: Rekening Belanja -->
                        <div>
                            <label for="rak-account-select" class="block text-xs font-medium text-ink-secondary mb-1.5">
                                3. Kode Rekening Belanja <span class="text-semantic-danger">*</span>
                            </label>
                            <select
                                id="rak-account-select"
                                v-model="selectedAccountId"
                                :disabled="!selectedSubActivityId"
                                class="w-full h-10 text-xs rounded-lg border-hairline bg-surface px-3 focus:border-accent focus:ring-1 focus:ring-accent text-ink font-medium disabled:bg-raised disabled:text-ink-muted"
                            >
                                <option value="" disabled>-- Pilih Rekening Belanja --</option>
                                <option v-for="a in accounts" :key="a.id" :value="a.id">
                                    {{ a.tahun_anggaran ? `[TA ${a.tahun_anggaran}] ` : '' }}[{{ a.kategori }}] {{ a.code }} - {{ a.name }}
                                </option>
                            </select>
                        </div>

                        <!-- Selector 4: Bulan RAK 12 Bulan Grid -->
                        <div class="pt-2">
                            <div class="flex items-center justify-between mb-2">
                                <span id="rak-month-label" class="block text-xs font-medium text-ink-secondary">
                                    4. Pilih Alokasi Bulan RAK <span class="text-semantic-danger">*</span>
                                </span>
                                <span class="text-xs text-ink-muted">
                                    Bulan berjalan: <span class="font-medium text-ink">{{ NAMA_BULAN[activeMonth - 1] || `Bulan ${activeMonth}` }} ({{ activeMonth }})</span>
                                </span>
                            </div>

                            <!-- 12 Bulan Buttons Grid -->
                            <div role="group" aria-labelledby="rak-month-label" class="grid grid-cols-4 sm:grid-cols-6 gap-2">
                                <button
                                    v-for="(bulan, index) in NAMA_BULAN"
                                    :key="index"
                                    type="button"
                                    :aria-pressed="selectedMonth === (index + 1)"
                                    @click="selectedMonth = index + 1"
                                    :class="[
                                        selectedMonth === (index + 1)
                                            ? 'bg-accent text-white font-medium border-accent shadow-subtle'
                                            : 'bg-surface text-ink-secondary border-hairline hover:border-accent hover:text-ink'
                                    ]"
                                    class="py-2 px-1.5 text-center rounded-lg border text-xs transition-colors duration-150 ease-unslop relative"
                                >
                                    <div class="text-xs font-mono opacity-75">Bln {{ index + 1 }}</div>
                                    <div class="font-medium truncate">{{ bulan.slice(0, 3) }}</div>
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Sisi Kanan (Kolom 8 - 12): Kartu Status Real-Time Pagu & Kategori Belanja -->
                    <div class="md:col-span-5 flex flex-col justify-between">
                        <div class="bg-surface rounded-xl border border-hairline p-4 shadow-subtle space-y-4">
                            <!-- Kategori Belanja Info -->
                            <div v-if="categoryInfo" class="p-3 bg-canvas rounded-lg border border-hairline">
                                <div class="flex items-center justify-between">
                                    <span class="text-xs font-medium text-ink-secondary">Kategori Belanja</span>
                                    <span class="px-2 py-0.5 rounded-md text-xs font-medium bg-accent-soft text-accent border border-accent-border font-mono">
                                        {{ categoryInfo.code }}
                                    </span>
                                </div>
                                <h4 class="text-xs font-semibold text-ink mt-1.5">{{ categoryInfo.name }}</h4>
                                <p class="text-xs text-ink-muted mt-1 leading-relaxed">{{ categoryInfo.description }}</p>
                            </div>

                            <!-- Pagu Real-Time Breakdown -->
                            <div>
                                <h4 class="text-xs font-medium text-ink-secondary mb-3 flex items-center justify-between">
                                    <span>Simulasi Pagu RAK</span>
                                    <span v-if="loadingContext" class="text-xs text-accent">Menghitung...</span>
                                </h4>

                                <div v-if="rakContext" class="space-y-2 text-xs">
                                    <div class="flex justify-between py-1 border-b border-dashed border-hairline">
                                        <span class="text-ink-secondary">Alokasi Murni Bln {{ selectedMonth }}</span>
                                        <span class="font-mono font-medium text-ink tabular-nums">
                                            {{ formatRupiah(rakContext.pagu_murni_bulan) }}
                                        </span>
                                    </div>

                                    <div class="flex justify-between py-1 border-b border-hairline font-medium text-ink">
                                        <span>Total Plafon Tersedia</span>
                                        <span class="font-mono tabular-nums">
                                            {{ formatRupiah(rakContext.total_tersedia) }}
                                        </span>
                                    </div>

                                    <div class="flex justify-between py-1 border-b border-dashed border-hairline text-semantic-warning-strong">
                                        <span>(-) Terkunci / Komitmen</span>
                                        <span class="font-mono font-medium tabular-nums">
                                            {{ formatRupiah(rakContext.terkunci_komitmen) }}
                                        </span>
                                    </div>

                                    <!-- Sisa Bebas Input -->
                                    <div class="p-3 rounded-lg mt-3 border" :class="[rakContext.sisa_dapat_digunakan <= 0 ? 'bg-semantic-danger-soft border-semantic-danger-border' : 'bg-semantic-success-soft border-semantic-success-border']">
                                        <div class="text-xs font-medium" :class="rakContext.sisa_dapat_digunakan <= 0 ? 'text-semantic-danger' : 'text-semantic-success'">
                                            {{ rakContext.sisa_dapat_digunakan <= 0 ? 'Sisa Pagu Rekening Habis' : 'Sisa Pagu Rekening Tersedia' }}
                                        </div>
                                        <div class="text-lg font-medium font-mono tabular-nums mt-0.5" :class="rakContext.sisa_dapat_digunakan <= 0 ? 'text-semantic-danger' : 'text-semantic-success'">
                                            {{ formatRupiah(rakContext.sisa_dapat_digunakan) }}
                                        </div>
                                        <p v-if="rakContext.sisa_dapat_digunakan <= 0" class="text-xs text-semantic-danger mt-1 leading-relaxed">
                                            Sisa pagu tahunan rekening ini sudah habis.
                                        </p>
                                        <p v-else class="text-xs text-semantic-success mt-1 leading-relaxed">
                                            Pagu rekening mencukupi; realisasi dapat diinput pada bulan terpilih.
                                        </p>
                                    </div>
                                </div>

                                <div v-else class="text-center py-8 text-ink-muted text-xs">
                                    Pilih rekening belanja dan bulan alokasi untuk melihat ketersediaan pagu RAK
                                </div>
                            </div>
                        </div>

                        <!-- Tombol Konfirmasi -->
                        <div class="mt-4 pt-4 border-t border-hairline flex items-center justify-end gap-3">
                            <GovButton variant="secondary" size="md" @click="$emit('close')">
                                Batal
                            </GovButton>
                            <GovButton
                                variant="primary"
                                size="md"
                                :disabled="!canProceed"
                                @click="handleConfirm"
                            >
                                <Check class="w-4 h-4" :stroke-width="1.5" />
                                Lanjutkan ke Input Kuitansi
                            </GovButton>
                        </div>
                    </div>
                </div>
        </div>
    </dialog>
</template>

