/**
 * Filter daftar sub-kegiatan untuk mengambil rekening Perjalanan Dinas (B.4 / 5.1.02.04)
 * dalam format opsi dropdown `{ id, label }`.
 *
 * @param {Array} subActivities
 * @returns {Array<{ id: number|string, label: string }>}
 */
export function filterSppdRekeningOptions(subActivities = []) {
    const options = [];

    for (const sub of subActivities || []) {
        const subName = sub.name || sub.nama_sub_kegiatan || '';
        const rekenings = sub.rekening || sub.anggaran_rekening || [];

        for (const rek of rekenings) {
            const kode = String(rek.code || rek.kode_rekening || '');
            const kat = String(rek.kategori || rek.kategori_belanja || '').toUpperCase();
            if (kode.startsWith('5.1.02.04') || ['B.4', 'B4', 'B4_PERJADIN'].includes(kat)) {
                const nama = rek.name || rek.nama_rekening || '';
                options.push({
                    id: rek.id,
                    label: `${kode} - ${nama} (${subName})`,
                });
            }
        }
    }

    return options;
}
