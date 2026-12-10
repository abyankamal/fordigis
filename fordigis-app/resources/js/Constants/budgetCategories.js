export const BUDGET_CATEGORIES = {
    B1: {
        code: 'B.1',
        name: 'Belanja Alat Tulis Kantor & Bahan Cetak',
        prefix: '5.1.02.01.01',
        description: 'Pengadaan kertas, tinta, map, dan alat tulis dinas'
    },
    B2: {
        code: 'B.2',
        name: 'Belanja Makanan dan Minuman (Konsumsi)',
        prefix: '5.1.02.01.02',
        description: 'Snack, jamuan rapat koordinasi, makan minum dinas'
    },
    B3: {
        code: 'B.3',
        name: 'Belanja Honorarium Narasumber / Tenaga Ahli',
        prefix: '5.1.02.02.01',
        description: 'Honor tim pelaksana, narasumber sosialisasi/bimtek'
    },
    B4: {
        code: 'B.4',
        name: 'Belanja Perjalanan Dinas (SPPD)',
        prefix: '5.1.02.04.01',
        description: 'Transport, uang harian, dan penginapan dalam/luar daerah'
    },
    B5: {
        code: 'B.5',
        name: 'Belanja Jasa Pemeliharaan & Operasional',
        prefix: '5.1.02.03.01',
        description: 'Servis kendaraan dinas, mesin genset, AC, operasional kantor'
    },
    B6: {
        code: 'B.6',
        name: 'Belanja Modal Peralatan dan Mesin',
        prefix: '5.2.02.01.01',
        description: 'Laptop, PC, printer, scanner dengan kapitalisasi aset'
    }
};

export function normalizeCategoryCode(raw) {
    const upper = String(raw || '').trim().toUpperCase();
    if (upper.startsWith('B.1') || upper.startsWith('B1')) return 'B.1';
    if (upper.startsWith('B.2') || upper.startsWith('B2')) return 'B.2';
    if (upper.startsWith('B.3') || upper.startsWith('B3')) return 'B.3';
    if (upper.startsWith('B.4') || upper.startsWith('B4')) return 'B.4';
    if (upper.startsWith('B.5') || upper.startsWith('B5')) return 'B.5';
    if (upper.startsWith('B.6') || upper.startsWith('B6')) return 'B.6';
    return upper || 'B.1';
}

