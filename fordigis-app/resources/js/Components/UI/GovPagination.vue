<script setup>
import { computed } from 'vue';
import { ChevronLeft, ChevronRight } from 'lucide-vue-next';

const props = defineProps({
    paginator: {
        type: Object,
        required: true,
    },
    perPageOptions: {
        type: Array,
        default: () => [10, 15, 25, 50, 100],
    },
    loading: {
        type: Boolean,
        default: false,
    },
    hideOnSinglePage: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['page-change', 'per-page-change']);

const currentPage = computed(() => Number(props.paginator?.current_page ?? 1));
const lastPage = computed(() => Number(props.paginator?.last_page ?? 1));
const total = computed(() => Number(props.paginator?.total ?? 0));
const from = computed(() => props.paginator?.from ?? 0);
const to = computed(() => props.paginator?.to ?? 0);
const currentPerPage = computed(() => Number(props.paginator?.per_page ?? 15));

const pageNumbers = computed(() => {
    const totalPages = lastPage.value;
    const current = currentPage.value;

    if (totalPages <= 1) {
        return [];
    }

    if (totalPages <= 7) {
        return Array.from({ length: totalPages }, (_, i) => i + 1);
    }

    const pages = [1];

    if (current > 3) {
        pages.push('...');
    }

    const start = Math.max(2, current - 1);
    const end = Math.min(totalPages - 1, current + 1);

    for (let i = start; i <= end; i += 1) {
        pages.push(i);
    }

    if (current < totalPages - 2) {
        pages.push('...');
    }

    pages.push(totalPages);

    return pages;
});

function goToPage(page) {
    if (props.loading || page < 1 || page > lastPage.value || page === currentPage.value) {
        return;
    }

    emit('page-change', page);
}

function handlePerPageChange(event) {
    const nextPerPage = Number(event.target.value);
    if (!Number.isNaN(nextPerPage) && nextPerPage > 0) {
        emit('per-page-change', nextPerPage);
    }
}
</script>

<template>
    <div
        v-if="!hideOnSinglePage || lastPage > 1"
        class="flex flex-col gap-3 border-t border-slate-200 bg-white px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
    >
        <!-- Info & Per-Page Selector -->
        <div class="flex flex-wrap items-center gap-3 text-sm text-slate-600">
            <span v-if="total > 0">
                Menampilkan <span class="font-medium text-slate-900">{{ from }}</span>–<span
                    class="font-medium text-slate-900"
                    >{{ to }}</span
                >
                dari <span class="font-medium text-slate-900">{{ total }}</span> data
            </span>
            <span v-else>Tidak ada data</span>

            <label v-if="perPageOptions.length > 1" class="inline-flex items-center gap-1.5 text-sm text-slate-600">
                <span>Baris:</span>
                <select
                    :value="currentPerPage"
                    :disabled="loading"
                    aria-label="Jumlah baris per halaman"
                    class="rounded-md border border-slate-300 bg-white py-1 pl-2.5 pr-7 text-sm text-slate-700 shadow-sm focus:border-slate-500 focus:outline-none focus:ring-1 focus:ring-slate-500 disabled:cursor-not-allowed disabled:opacity-50"
                    @change="handlePerPageChange"
                >
                    <option v-for="option in perPageOptions" :key="option" :value="option">
                        {{ option }}
                    </option>
                </select>
            </label>
        </div>

        <!-- Navigation Controls -->
        <nav
            v-if="lastPage > 1"
            aria-label="Navigasi halaman"
            class="flex items-center justify-between gap-1 sm:justify-end"
        >
            <button
                type="button"
                :disabled="loading || currentPage <= 1"
                class="inline-flex items-center gap-1 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                @click="goToPage(currentPage - 1)"
            >
                <ChevronLeft class="h-4 w-4" />
                <span>Sebelumnya</span>
            </button>

            <div class="hidden items-center gap-1 sm:flex">
                <template v-for="(item, index) in pageNumbers" :key="`${item}-${index}`">
                    <span
                        v-if="item === '...'"
                        class="px-2 py-1 text-sm text-slate-400 select-none"
                    >
                        ...
                    </span>
                    <button
                        v-else
                        type="button"
                        :disabled="loading"
                        :aria-current="item === currentPage ? 'page' : undefined"
                        :class="[
                            'min-w-[2.25rem] rounded-md border px-2.5 py-1.5 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50',
                            item === currentPage
                                ? 'border-slate-900 bg-slate-900 text-white'
                                : 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50',
                        ]"
                        @click="goToPage(item)"
                    >
                        {{ item }}
                    </button>
                </template>
            </div>

            <span class="text-sm text-slate-600 sm:hidden">
                Halaman {{ currentPage }} / {{ lastPage }}
            </span>

            <button
                type="button"
                :disabled="loading || currentPage >= lastPage"
                class="inline-flex items-center gap-1 rounded-md border border-slate-300 bg-white px-2.5 py-1.5 text-sm font-medium text-slate-700 transition hover:bg-slate-50 disabled:cursor-not-allowed disabled:opacity-50"
                @click="goToPage(currentPage + 1)"
            >
                <span>Berikutnya</span>
                <ChevronRight class="h-4 w-4" />
            </button>
        </nav>
    </div>
</template>
