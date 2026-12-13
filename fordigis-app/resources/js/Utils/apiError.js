/**
 * Format pesan error dari respons Axios / Laravel API menjadi string yang mudah dibaca.
 *
 * @param {unknown} error
 * @param {string} fallback
 * @returns {string}
 */
export function formatApiError(error, fallback = 'Terjadi kesalahan pada permintaan.') {
    const data = error?.response?.data;
    const details = data?.error?.details || data?.errors;
    if (details && typeof details === 'object') {
        const flattened = Object.values(details).flat().filter(Boolean);
        if (flattened.length > 0) {
            return flattened.join(' ');
        }
    }

    return data?.error?.message || data?.message || error?.message || fallback;
}
