import { reactive, ref, watch, nextTick, onMounted, onBeforeUnmount } from 'vue';
import { router } from '@inertiajs/vue3';
import { useLatestRequest } from '@/Composables/useLatestRequest';

/**
 * Composable untuk mengelola query tabel (search, filters, page, per_page)
 * dengan sinkronisasi URL untuk mode Inertia (router.get) maupun Axios (onFetch).
 */
export function useTableQuery(options = {}) {
    const {
        url = null,
        only = [],
        initialFilters = {},
        defaultPerPage = 15,
        debounceMs = 400,
        onFetch = null,
    } = options;

    const searchParams =
        typeof window !== 'undefined' ? new URLSearchParams(window.location.search) : new URLSearchParams();

    const hydratedFilters = { ...initialFilters };
    delete hydratedFilters.search;
    delete hydratedFilters.page;
    delete hydratedFilters.per_page;
    Object.keys(hydratedFilters).forEach((key) => {
        if (searchParams.has(key)) {
            hydratedFilters[key] = searchParams.get(key) ?? '';
        }
    });

    const state = reactive({
        search: initialFilters.search ?? searchParams.get('search') ?? '',
        page: Number(initialFilters.page ?? searchParams.get('page') ?? 1) || 1,
        per_page: Number(initialFilters.per_page ?? searchParams.get('per_page') ?? defaultPerPage) || defaultPerPage,
        filters: hydratedFilters,
    });

    const isLoading = ref(false);
    let searchTimer = null;
    let suppressWatch = false;
    const queryRequest = useLatestRequest();

    function buildQueryParams() {
        const raw = {
            ...state.filters,
            search: state.search,
            page: state.page,
            per_page: state.per_page,
        };

        return Object.fromEntries(
            Object.entries(raw).filter(([, value]) => value !== '' && value !== null && value !== undefined),
        );
    }

    function syncBrowserUrl(params, replace) {
        if (typeof window === 'undefined') {
            return;
        }

        const qs = new URLSearchParams(params).toString();
        const nextUrl = qs ? `${window.location.pathname}?${qs}` : window.location.pathname;

        if (replace) {
            window.history.replaceState(window.history.state, '', nextUrl);
        } else {
            window.history.pushState(window.history.state, '', nextUrl);
        }
    }

    async function executeQuery({ replace = false, syncUrl = true } = {}) {
        const params = buildQueryParams();
        const reqSeq = queryRequest.start();

        if (typeof onFetch === 'function') {
            if (syncUrl) {
                syncBrowserUrl(params, replace);
            }
            isLoading.value = true;
            try {
                await onFetch(params);
            } finally {
                if (queryRequest.isCurrent(reqSeq)) {
                    isLoading.value = false;
                }
            }
            return;
        }

        const targetUrl = url ?? (typeof window !== 'undefined' ? window.location.pathname : '/');

        router.get(targetUrl, params, {
            preserveState: true,
            preserveScroll: true,
            replace,
            ...(only.length > 0 ? { only } : {}),
            onStart: () => {
                isLoading.value = true;
            },
            onFinish: () => {
                if (queryRequest.isCurrent(reqSeq)) {
                    isLoading.value = false;
                }
            },
        });
    }

    watch(
        () => state.search,
        () => {
            if (suppressWatch) return;
            if (searchTimer) {
                clearTimeout(searchTimer);
            }
            searchTimer = setTimeout(() => {
                state.page = 1;
                executeQuery({ replace: true });
            }, debounceMs);
        },
    );

    watch(
        () => state.filters,
        () => {
            if (suppressWatch) return;
            state.page = 1;
            executeQuery({ replace: true });
        },
        { deep: true },
    );

    function setPage(page) {
        const nextPage = Number(page);
        if (Number.isNaN(nextPage) || nextPage < 1 || nextPage === state.page) {
            return;
        }
        state.page = nextPage;
        executeQuery({ replace: false });
    }

    function setPerPage(perPage) {
        const nextPerPage = Number(perPage);
        if (Number.isNaN(nextPerPage) || nextPerPage < 1 || nextPerPage === state.per_page) {
            return;
        }
        state.per_page = nextPerPage;
        state.page = 1;
        executeQuery({ replace: true });
    }

    function resetFilters() {
        if (searchTimer) {
            clearTimeout(searchTimer);
            searchTimer = null;
        }
        suppressWatch = true;
        state.search = '';
        Object.keys(state.filters).forEach((key) => {
            state.filters[key] = '';
        });
        state.page = 1;
        Promise.resolve().then(() => {
            suppressWatch = false;
        });
        executeQuery({ replace: true });
    }

    function syncStateFromUrl() {
        if (typeof window === 'undefined') return;
        if (searchTimer) {
            clearTimeout(searchTimer);
            searchTimer = null;
        }
        const urlParams = new URLSearchParams(window.location.search);
        suppressWatch = true;
        try {
            state.search = urlParams.get('search') ?? initialFilters.search ?? '';
            state.page = Math.max(1, Math.floor(Number(urlParams.get('page') ?? 1) || 1));
            const rawPerPage = Number(urlParams.get('per_page') ?? defaultPerPage) || defaultPerPage;
            state.per_page = Math.min(100, Math.max(1, Math.floor(rawPerPage)));
            Object.keys(state.filters).forEach((key) => {
                state.filters[key] = urlParams.get(key) ?? initialFilters[key] ?? '';
            });
        } finally {
            nextTick(() => {
                suppressWatch = false;
            });
        }
    }

    function handlePopState() {
        if (typeof onFetch === 'function') {
            syncStateFromUrl();
            executeQuery({ replace: true, syncUrl: false });
        }
    }

    onMounted(() => {
        if (typeof window !== 'undefined' && typeof onFetch === 'function') {
            window.addEventListener('popstate', handlePopState);
        }
    });

    onBeforeUnmount(() => {
        if (typeof window !== 'undefined' && typeof onFetch === 'function') {
            window.removeEventListener('popstate', handlePopState);
        }
        if (searchTimer) {
            clearTimeout(searchTimer);
            searchTimer = null;
        }
    });

    return {
        state,
        isLoading,
        buildQueryParams,
        executeQuery,
        setPage,
        setPerPage,
        resetFilters,
    };
}
