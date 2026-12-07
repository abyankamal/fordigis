import axios from 'axios';

export const controlSheetService = {
    /**
     * Ambil data Lembar Kendali Verifikasi berdasarkan ID kuitansi.
     */
    async getControlSheet(id) {
        const response = await axios.get(`/api/v1/control-sheet/${id}`);
        return response.data?.data || null;
    },
};
