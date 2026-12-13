import { computed, onBeforeUnmount, ref } from 'vue';
import { receiptService } from '@/Services/receiptService';
import { useLatestRequest } from '@/Composables/useLatestRequest';

/**
 * Filter item belanja yang valid (punya nama barang & subtotal > 0).
 */
export function getValidReceiptItems(items = []) {
    return (items || []).filter(
        (item) => String(item.nama_barang || '').trim() !== '' && Number(item.volume || 0) * Number(item.harga_satuan || 0) > 0,
    );
}

/**
 * Hitung ringkasan estimasi pajak dari hasil validasi draft (atau fallback ke nilai tersimpan).
 */
export function buildEstimasiPajak(validationResult, totalNilaiBelanja, fallback = {}) {
    const tc = validationResult?.tax_calculation;
    if (!tc) {
        return {
            ppn: 0,
            pbjt_mamin: 0,
            pph21: 0,
            pph22: 0,
            pph23: 0,
            bea_meterai: 0,
            totalPajak: Number(fallback.totalPajak || 0),
            totalNetto: Number(fallback.totalNetto ?? totalNilaiBelanja),
        };
    }

    return {
        ppn: Number(tc.ppn || 0),
        pbjt_mamin: Number(tc.pbjt_mamin || 0),
        pph21: Number(tc.pph21 || 0),
        pph22: Number(tc.pph22 || 0),
        pph23: Number(tc.pph23 || 0),
        bea_meterai: Number(tc.bea_meterai || 0),
        totalPajak: Number(tc.total_pajak || 0),
        totalNetto: Number(tc.nilai_neto ?? totalNilaiBelanja),
    };
}

/**
 * Append data peserta & foto keberangkatan SPPD ke FormData kuitansi.
 */
export function appendSppdToFormData(formData, {
    sppdPeserta = [],
    sppdGroupPhoto = null,
    sppdRemoveGroupPhoto = false,
    defaultDate = '',
}) {
    formData.append('sppd_peserta_synced', '1');
    formData.append('sppd_foto_remove', sppdRemoveGroupPhoto ? '1' : '0');
    if (sppdGroupPhoto) {
        formData.append('sppd_foto', sppdGroupPhoto);
    }

    sppdPeserta.forEach((peserta, idx) => {
        if (!peserta.pegawai_id) return;
        formData.append(`sppd_peserta[${idx}][pegawai_id]`, peserta.pegawai_id);
        formData.append(`sppd_peserta[${idx}][tanggal_berangkat]`, peserta.tanggal_berangkat || defaultDate);
        formData.append(`sppd_peserta[${idx}][tanggal_pulang]`, peserta.tanggal_pulang || peserta.tanggal_berangkat || defaultDate);
        if (peserta.tujuan) {
            formData.append(`sppd_peserta[${idx}][tujuan]`, peserta.tujuan);
        }
        formData.append(`sppd_peserta[${idx}][remove_foto]`, peserta.remove_foto ? '1' : '0');
        if (peserta.foto) {
            formData.append(`sppd_peserta[${idx}][foto]`, peserta.foto);
        }
    });
}

/**
 * Composable bersama untuk simulasi pajak debounced & race-safe di form Kuitansi Create & Edit.
 */
export function useReceiptTaxPreview({ getPayload, onError, totalNilaiBelanja, getFallback }) {
    const validationResult = ref(null);
    const isValidatingTax = ref(false);
    let taxDebounce = null;
    const taxPreviewRequest = useLatestRequest();

    async function refreshTaxPreview() {
        const payload = getPayload();
        if (!payload || !payload.items || payload.items.length === 0) {
            taxPreviewRequest.invalidate();
            isValidatingTax.value = false;
            validationResult.value = null;
            return;
        }

        const reqId = taxPreviewRequest.start();
        isValidatingTax.value = true;
        try {
            const res = await receiptService.validateDraft(payload);
            if (taxPreviewRequest.isCurrent(reqId)) {
                validationResult.value = res;
            }
        } catch {
            if (taxPreviewRequest.isCurrent(reqId) && typeof onError === 'function') {
                onError();
            }
        } finally {
            if (taxPreviewRequest.isCurrent(reqId)) {
                isValidatingTax.value = false;
            }
        }
    }

    function scheduleTaxPreview() {
        if (taxDebounce) clearTimeout(taxDebounce);
        taxDebounce = setTimeout(refreshTaxPreview, 300);
    }

    onBeforeUnmount(() => {
        if (taxDebounce) clearTimeout(taxDebounce);
    });

    const estimasiPajak = computed(() =>
        buildEstimasiPajak(
            validationResult.value,
            totalNilaiBelanja.value,
            typeof getFallback === 'function' ? getFallback() : {},
        ),
    );

    return {
        validationResult,
        isValidatingTax,
        refreshTaxPreview,
        scheduleTaxPreview,
        estimasiPajak,
    };
}
