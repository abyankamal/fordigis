import axios from 'axios';

const API_BASE = '/api/v1/bundles';

export const settlementService = {
    /**
     * Dapatkan daftar seluruh bundel SPJ
     */
    async getBundles(filters = {}) {
        const response = await axios.get(API_BASE, { params: filters });
        const data = response.data?.data;
        return Array.isArray(data) ? data : [];
    },

    /**
     * Dapatkan detail satu bundel SPJ
     */
    async getBundleDetail(bundleId) {
        const response = await axios.get(`${API_BASE}/${bundleId}`);
        return response.data?.data;
    },

    /**
     * Buat bundel SPJ baru dari kumpulan kuitansi lolos verifikasi
     */
    async createBundle(payload) {
        const response = await axios.post(API_BASE, payload);
        return response.data;
    },

    /**
     * Keluarkan kuitansi dari bundel (Unbundle)
     */
    async unbundleReceipt(bundleId, kuitansiId, reason = '') {
        const response = await axios.post(`${API_BASE}/${bundleId}/unbundle/${kuitansiId}`, { reason });
        return response.data;
    },

    /**
     * Ajukan bundel DRAFT ke PPK untuk pengesahan
     */
    async submitPpk(bundleId) {
        const response = await axios.post(`${API_BASE}/${bundleId}/submit-ppk`);
        return response.data;
    },

    /**
     * Pengesahan bundel oleh PPK (Verifikator) sebelum pencatatan SP2D
     */
    async approvePpk(bundleId, checklistBagianA = []) {
        const response = await axios.post(`${API_BASE}/${bundleId}/approve-ppk`, {
            checklist_bagian_a: checklistBagianA,
        });
        return response.data;
    },

    /**
     * Kembalikan bundel MENUNGGU_PPK ke DRAFT untuk revisi
     */
    async rejectPpk(bundleId, alasan = 'Dikembalikan oleh PPK untuk perbaikan.') {
        const response = await axios.post(`${API_BASE}/${bundleId}/reject-ppk`, { alasan });
        return response.data;
    },

    /**
     * Catat SP2D definitif dari SIPD-RI (Settle Budget)
     */
    async recordSp2d(bundleId, sp2dPayload) {
        const response = await axios.post(`${API_BASE}/${bundleId}/sp2d`, sp2dPayload);
        return response.data;
    },

    /**
     * Unggah berkas dokumen kelengkapan bundel (status DRAFT)
     */
    async uploadDocument(bundleId, kodeDokumen, file) {
        const formData = new FormData();
        formData.append('kode_dokumen', kodeDokumen);
        formData.append('file', file);
        const response = await axios.post(`${API_BASE}/${bundleId}/documents`, formData);
        return response.data;
    },

    /**
     * Sisipkan tautan URL eksternal (Google Drive, dll.) untuk dokumen kelengkapan bundel (status DRAFT)
     */
    async uploadDocumentLink(bundleId, kodeDokumen, externalUrl) {
        const response = await axios.post(`${API_BASE}/${bundleId}/documents`, {
            kode_dokumen: kodeDokumen,
            external_url: externalUrl,
        });
        return response.data;
    },

    /**
     * Hapus berkas dokumen kelengkapan bundel (status DRAFT)
     */
    async deleteDocument(bundleId, kodeDokumen) {
        const response = await axios.delete(`${API_BASE}/${bundleId}/documents/${kodeDokumen}`);
        return response.data;
    },
};
