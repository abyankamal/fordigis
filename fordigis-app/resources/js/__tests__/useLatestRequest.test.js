import { describe, it, expect } from 'vitest';
import { useLatestRequest } from '@/Composables/useLatestRequest';

describe('useLatestRequest', () => {
    it('marks only the latest started request as current', () => {
        const req = useLatestRequest();
        const first = req.start();
        expect(req.isCurrent(first)).toBe(true);

        const second = req.start();
        expect(req.isCurrent(first)).toBe(false);
        expect(req.isCurrent(second)).toBe(true);
    });

    it('invalidates the active request when invalidate() is called', () => {
        const req = useLatestRequest();
        const id = req.start();
        expect(req.isCurrent(id)).toBe(true);

        req.invalidate();
        expect(req.isCurrent(id)).toBe(false);
    });
});
