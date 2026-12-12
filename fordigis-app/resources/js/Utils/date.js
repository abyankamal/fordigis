/**
 * Mengembalikan tanggal lokal hari ini dalam format YYYY-MM-DD (mengikuti jam lokal WIB, bukan UTC).
 * @returns {string}
 */
export function todayLocalIso() {
    return new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Asia/Jakarta',
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    }).format(new Date());
}

/**
 * Format tanggal standar Indonesia
 * @param {string|Date} date
 * @param {boolean} withTime
 * @returns {string} Contoh: "5 November 2026"
 */
export function formatTanggalIndo(date, withTime = false) {
    if (!date) return '-';

    let d;
    if (typeof date === 'string') {
        const trimmed = date.trim();
        if (/^\d{4}-\d{2}-\d{2}$/.test(trimmed)) {
            const [y, m, day] = trimmed.split('-').map(Number);
            d = new Date(Date.UTC(y, m - 1, day, 12, 0, 0));
        } else {
            // Normalisasi "YYYY-MM-DD HH:mm:ss" untuk kompatibilitas Safari/WebKit
            const normalized = /^\d{4}-\d{2}-\d{2} \d{2}:\d{2}/.test(trimmed)
                ? trimmed.replace(' ', 'T')
                : trimmed;
            d = new Date(normalized);
        }
    } else {
        d = new Date(date);
    }

    if (isNaN(d.getTime())) return '-';

    const options = {
        timeZone: 'Asia/Jakarta',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
        ...(withTime && {
            hour: '2-digit',
            minute: '2-digit',
            hour12: false
        })
    };

    return new Intl.DateTimeFormat('id-ID', options).format(d);
}

export const NAMA_BULAN = [
    'Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni',
    'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'
];

