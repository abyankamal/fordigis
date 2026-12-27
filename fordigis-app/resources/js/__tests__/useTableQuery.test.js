import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest';
import { defineComponent, nextTick } from 'vue';
import { mount } from '@vue/test-utils';

vi.mock('@inertiajs/vue3', () => ({
    router: { get: vi.fn() },
}));

import { useTableQuery } from '@/Composables/useTableQuery';

function mountTableQuery(options) {
    let api;
    const Host = defineComponent({
        setup() {
            api = useTableQuery(options);
            return () => null;
        },
    });
    const wrapper = mount(Host);
    return { wrapper, api };
}

describe('useTableQuery', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        window.history.replaceState({}, '', '/sppd-assignments?status=DRAFT&page=2&per_page=25&unknown=keep');
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('restores state from URL on popstate without ReferenceError or stripping unknown params', async () => {
        const onFetch = vi.fn().mockResolvedValue();
        const replaceSpy = vi.spyOn(window.history, 'replaceState');

        const { wrapper, api } = mountTableQuery({
            initialFilters: { status: '' },
            defaultPerPage: 15,
            debounceMs: 400,
            onFetch,
        });

        expect(api.state.filters.status).toBe('DRAFT');
        expect(api.state.page).toBe(2);
        expect(api.state.per_page).toBe(25);

        // Simulate typing search right before hitting Back/Forward within debounce window
        api.state.search = 'rapat';
        await nextTick();

        // Change URL as browser history navigation would
        window.history.replaceState({}, '', '/sppd-assignments?status=TERBIT&page=1&per_page=999&unknown=keep');
        replaceSpy.mockClear();

        window.dispatchEvent(new PopStateEvent('popstate'));
        await nextTick();

        // Fast-forward past debounce; stale timer must have been cleared
        vi.advanceTimersByTime(500);
        await nextTick();

        expect(api.state.filters.status).toBe('TERBIT');
        expect(api.state.search).toBe('');
        expect(api.state.page).toBe(1);
        expect(api.state.per_page).toBe(100);
        expect(window.location.search).toContain('unknown=keep');
        expect(replaceSpy).not.toHaveBeenCalled();

        // Watchers must be active again after nextTick
        onFetch.mockClear();
        api.state.filters.status = 'SELESAI';
        await nextTick();

        expect(onFetch).toHaveBeenCalledTimes(1);
        expect(onFetch).toHaveBeenCalledWith(expect.objectContaining({ status: 'SELESAI', page: 1 }));

        wrapper.unmount();
    });
});
