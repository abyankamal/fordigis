import { normalizeCategoryCode } from '@/Constants/budgetCategories';

const ELIGIBLE_CATEGORIES = ['B.1', 'B.2', 'B.5'];
const KUITANSI_CODES = ['DOC_B1_02', 'DOC_B2_04', 'DOC_B5_02'];
const ROUTINE_REKENING_REGEX = /\b(listrik|air|pelumas|bbm|oli)\b/i;

export function isCukupKuitansiEligible(categoryCode) {
    return ELIGIBLE_CATEGORIES.includes(normalizeCategoryCode(categoryCode));
}

export function shouldSuggestCukupKuitansi(accountName, categoryCode) {
    if (!isCukupKuitansiEligible(categoryCode)) return false;
    return ROUTINE_REKENING_REGEX.test(String(accountName || ''));
}

export function applyCukupKuitansiMode(items, enabled) {
    if (!Array.isArray(items)) return [];

    const hasMatchedKuitansiItem = enabled && items.some(
        (item) => KUITANSI_CODES.includes(item.code) || String(item.name || '').toLowerCase().includes('kuitansi')
    );

    return items.map((item) => {
        const baseRequired = item.baseRequired !== undefined ? Boolean(item.baseRequired) : Boolean(item.required);
        if (!enabled || !hasMatchedKuitansiItem) {
            return {
                ...item,
                baseRequired,
                required: baseRequired,
            };
        }

        const isKuitansiItem =
            KUITANSI_CODES.includes(item.code) ||
            String(item.name || '').toLowerCase().includes('kuitansi');

        return {
            ...item,
            baseRequired,
            required: isKuitansiItem,
        };
    });
}
