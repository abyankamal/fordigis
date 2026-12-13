<script setup>
import { ref, computed, onMounted } from 'vue';
import { Head, usePage } from '@inertiajs/vue3';
import GovAppLayout from '@/Layouts/GovAppLayout.vue';
import GovButton from '@/Components/UI/GovButton.vue';
import { rekapBelanjaOperasiService } from '@/Services/rekapBelanjaOperasiService';
import { formatRupiah } from '@/Utils/currency';
import { useToast } from '@/Composables/useToast';
import { useLatestRequest } from '@/Composables/useLatestRequest';
import { BarChart3, Download, FileText, Search, X, Eye } from 'lucide-vue-next';

const toast = useToast();

const page = usePage();
const currentUser = computed(() => page.props.auth?.user || {});
const isSkpdWide = computed(() => Boolean(currentUser.value?.is_skpd_wide) || ['VERIFIKATOR', 'KPA', 'SEKMAT', 'BP'].includes(currentUser.value?.role));

const activeYear = new Date().getFullYear();

const toDateStr = (year, month, day) =>
  `${year}-${String(month).padStart(2, '0')}-${String(day).padStart(2, '0')}`;

const loading = ref(false);
const summary = ref({
  total_pagu_tahunan: 0,
  total_target_rak_periode: 0,
  total_realisasi_sp2d: 0,
  total_sisa_anggaran: 0,
  persentase_realisasi: 0,
});
const rows = ref([]);
const posOptions = ref([]);
const unitOptions = ref([]);

const filters = ref({
  unit_kerja_id: '',
  master_rekap_id: '',
  tanggal_dari: `${activeYear}-01-01`,
  tanggal_sampai: `${activeYear}-12-31`,
  search: '',
});

const drilldownDialogRef = ref(null);
const drilldownLoading = ref(false);
const selectedPos = ref(null);
const drilldownTab = ref('rekening');
const drilldownData = ref({ rekenings: [], kuitansi: [] });

function applyPeriodPreset(dariBulan, sampaiBulan) {
  const lastDay = new Date(activeYear, sampaiBulan, 0).getDate();
  filters.value.tanggal_dari = toDateStr(activeYear, dariBulan, 1);
  filters.value.tanggal_sampai = toDateStr(activeYear, sampaiBulan, lastDay);
  fetchReport();
}

function isPresetActive(dariBulan, sampaiBulan) {
  const lastDay = new Date(activeYear, sampaiBulan, 0).getDate();
  return (
    filters.value.tanggal_dari === toDateStr(activeYear, dariBulan, 1) &&
    filters.value.tanggal_sampai === toDateStr(activeYear, sampaiBulan, lastDay)
  );
}

const hasActiveFilters = computed(() => {
  return (
    filters.value.unit_kerja_id !== '' ||
    filters.value.master_rekap_id !== '' ||
    filters.value.tanggal_dari !== `${activeYear}-01-01` ||
    filters.value.tanggal_sampai !== `${activeYear}-12-31` ||
    filters.value.search.trim() !== ''
  );
});

function resetFilters() {
  filters.value = {
    unit_kerja_id: '',
    master_rekap_id: '',
    tanggal_dari: `${activeYear}-01-01`,
    tanggal_sampai: `${activeYear}-12-31`,
    search: '',
  };
  fetchReport();
}

function buildFilterParams() {
  const params = {};
  if (isSkpdWide.value && filters.value.unit_kerja_id) params.unit_kerja_id = filters.value.unit_kerja_id;
  if (filters.value.master_rekap_id !== '') params.master_rekap_id = filters.value.master_rekap_id;
  if (filters.value.tanggal_dari) params.tanggal_dari = filters.value.tanggal_dari;
  if (filters.value.tanggal_sampai) params.tanggal_sampai = filters.value.tanggal_sampai;
  if (filters.value.search.trim()) params.search = filters.value.search.trim();
  return params;
}

const reportRequest = useLatestRequest();
const drilldownRequest = useLatestRequest();

async function fetchReport() {
  const reqSeq = reportRequest.start();
  loading.value = true;
  try {
    const data = await rekapBelanjaOperasiService.getReport(buildFilterParams());
    if (!reportRequest.isCurrent(reqSeq)) return;
    summary.value = data.summary ?? summary.value;
    rows.value = data.rows ?? [];
    posOptions.value = data.filters?.pos_options ?? [];
    unitOptions.value = data.filters?.unit_options ?? [];
  } catch (err) {
    if (!reportRequest.isCurrent(reqSeq)) return;
    toast.error(err?.response?.data?.message || 'Gagal memuat laporan Rekap Belanja Operasi.');
  } finally {
    if (reportRequest.isCurrent(reqSeq)) {
      loading.value = false;
    }
  }
}

async function openDrilldown(row) {
  const reqSeq = drilldownRequest.start();
  selectedPos.value = row;
  drilldownTab.value = 'rekening';
  drilldownLoading.value = true;
  drilldownData.value = { rekenings: [], kuitansi: [] };
  drilldownDialogRef.value?.showModal();

  try {
    const params = {
      ...buildFilterParams(),
      pos_key: row.pos_key,
    };
    const data = await rekapBelanjaOperasiService.getDrilldown(params);
    if (!drilldownRequest.isCurrent(reqSeq)) return;
    drilldownData.value = data;
  } catch (err) {
    if (!drilldownRequest.isCurrent(reqSeq)) return;
    toast.error(err?.response?.data?.message || 'Gagal memuat rincian pos rekap.');
  } finally {
    if (drilldownRequest.isCurrent(reqSeq)) {
      drilldownLoading.value = false;
    }
  }
}

function closeDrilldown() {
  drilldownDialogRef.value?.close();
  selectedPos.value = null;
}

function downloadExport(format) {
  const label = format === 'xlsx' ? 'Excel (.xlsx)' : 'PDF';
  toast.info(`Menyiapkan unduhan Rekap Belanja Operasi (${label})...`);
  window.location.href = rekapBelanjaOperasiService.getExportUrl(buildFilterParams(), format);
}

onMounted(() => {
  fetchReport();
});
</script>

<template>
  <Head title="Rekap Belanja Operasi" />

  <GovAppLayout>
    <div class="space-y-6">
      <!-- Header -->
      <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
        <div>
          <h1 class="text-xl font-bold text-ink tracking-tight flex items-center gap-2">
            <BarChart3 class="w-5 h-5 text-accent" />
            Rekap & Filterisasi Belanja Operasi (5.1)
          </h1>
          <p class="text-sm text-ink-muted mt-1">
            Ringkasan Pagu Tahunan, Target RAK Periode, dan Realisasi SP2D Cair berdasarkan pos Master Rekap Belanja Operasi.
          </p>
        </div>
        <div class="flex items-center gap-2">
          <GovButton variant="secondary" @click="downloadExport('xlsx')">
            <Download class="w-4 h-4" />
            Export Excel (.xlsx)
          </GovButton>
          <GovButton variant="primary" @click="downloadExport('pdf')">
            <FileText class="w-4 h-4" />
            Export PDF
          </GovButton>
        </div>
      </div>

      <!-- 4 KPI Cards -->
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-surface border border-hairline rounded-xl p-4">
          <div class="text-xs font-semibold text-ink-muted ">Pagu Tahunan</div>
          <div class="text-lg font-bold text-ink font-mono tabular-nums mt-1">
            {{ formatRupiah(summary.total_pagu_tahunan) }}
          </div>
        </div>
        <div class="bg-surface border border-hairline rounded-xl p-4">
          <div class="text-xs font-semibold text-ink-muted ">Target RAK Periode</div>
          <div class="text-lg font-bold text-accent font-mono tabular-nums mt-1">
            {{ formatRupiah(summary.total_target_rak_periode) }}
          </div>
        </div>
        <div class="bg-surface border border-hairline rounded-xl p-4">
          <div class="text-xs font-semibold text-ink-muted ">Realisasi SP2D Cair</div>
          <div class="text-lg font-bold text-semantic-success font-mono tabular-nums mt-1">
            {{ formatRupiah(summary.total_realisasi_sp2d) }}
          </div>
          <div class="text-xs text-ink-muted font-mono tabular-nums mt-0.5">
            Serapan: {{ summary.persentase_realisasi ?? 0 }}%
          </div>
        </div>
        <div class="bg-surface border border-hairline rounded-xl p-4">
          <div class="text-xs font-semibold text-ink-muted ">Sisa Anggaran</div>
          <div class="text-lg font-bold text-ink font-mono tabular-nums mt-1">
            {{ formatRupiah(summary.total_sisa_anggaran) }}
          </div>
        </div>
      </div>

      <!-- Filter Bar -->
      <div class="bg-surface border border-hairline rounded-xl p-4 space-y-3">
        <div class="flex flex-wrap items-center gap-2">
          <span class="text-xs font-semibold text-ink-muted mr-1">Preset Periode:</span>
          <button
            v-for="preset in [
              { label: 'Setahun', dari: 1, sampai: 12 },
              { label: 'TW I', dari: 1, sampai: 3 },
              { label: 'TW II', dari: 4, sampai: 6 },
              { label: 'TW III', dari: 7, sampai: 9 },
              { label: 'TW IV', dari: 10, sampai: 12 },
            ]"
            :key="preset.label"
            type="button"
            class="px-2.5 py-1 text-xs rounded-md border transition-colors"
            :class="
              isPresetActive(preset.dari, preset.sampai)
                ? 'bg-accent/10 border-accent text-accent font-semibold'
                : 'border-hairline hover:bg-canvas'
            "
            @click="applyPeriodPreset(preset.dari, preset.sampai)"
          >
            {{ preset.label }}
          </button>
        </div>

        <div class="flex flex-wrap items-center gap-3">
          <select
            v-if="isSkpdWide"
            v-model="filters.unit_kerja_id"
            aria-label="Unit Kerja"
            class="h-10 w-full sm:w-auto sm:min-w-[180px] lg:flex-1 px-3 text-sm border border-hairline rounded-lg bg-surface"
            @change="fetchReport"
          >
            <option value="">Semua Unit Kerja</option>
            <option v-for="u in unitOptions" :key="u.id" :value="u.id">{{ u.nama_unit }}</option>
          </select>

          <select
            v-model="filters.master_rekap_id"
            aria-label="Pos Rekap"
            class="h-10 w-full sm:w-auto sm:min-w-[180px] lg:flex-1 px-3 text-sm border border-hairline rounded-lg bg-surface"
            @change="fetchReport"
          >
            <option value="">Semua Pos Rekap</option>
            <option v-for="pos in posOptions" :key="pos.id" :value="pos.id">
              {{ pos.kode }} · {{ pos.nama }}
            </option>
            <option value="unmapped">Belum Dipetakan</option>
          </select>

          <div class="h-10 w-full sm:w-auto flex items-center gap-2 border border-hairline rounded-lg bg-surface px-3">
            <span class="text-xs font-medium text-ink-muted shrink-0">Dari</span>
            <input
              v-model="filters.tanggal_dari"
              type="date"
              aria-label="Dari Tanggal"
              class="border-0 p-0 text-sm bg-transparent focus:ring-0 focus:outline-none"
              @change="fetchReport"
            />
          </div>

          <div class="h-10 w-full sm:w-auto flex items-center gap-2 border border-hairline rounded-lg bg-surface px-3">
            <span class="text-xs font-medium text-ink-muted shrink-0">Sampai</span>
            <input
              v-model="filters.tanggal_sampai"
              type="date"
              aria-label="Sampai Tanggal"
              class="border-0 p-0 text-sm bg-transparent focus:ring-0 focus:outline-none"
              @change="fetchReport"
            />
          </div>

          <div class="w-full lg:w-auto lg:flex-[1.4] min-w-[240px] flex items-center gap-2">
            <div class="relative flex-1">
              <Search class="w-4 h-4 text-ink-muted absolute left-3 top-1/2 -translate-y-1/2" />
              <input
                v-model="filters.search"
                type="text"
                aria-label="Cari pos atau kode rekening"
                placeholder="Cari pos / kode rekening..."
                class="h-10 w-full pl-9 pr-3 text-sm border border-hairline rounded-lg bg-surface"
                @keyup.enter="fetchReport"
              />
            </div>
            <GovButton variant="secondary" class="h-10 shrink-0" @click="fetchReport">Terapkan</GovButton>
            <GovButton
              v-if="hasActiveFilters"
              variant="ghost"
              class="h-10 shrink-0 text-ink-muted hover:text-ink"
              @click="resetFilters"
            >
              Reset
            </GovButton>
          </div>
        </div>
      </div>

      <!-- Tabel Rekap -->
      <div class="bg-surface border border-hairline rounded-xl overflow-hidden">
        <!-- Mobile Card View -->
        <div class="md:hidden divide-y divide-hairline">
          <div v-if="loading" class="px-4 py-8 text-center text-sm text-ink-muted">
            Memuat rekap belanja operasi...
          </div>
          <div v-else-if="rows.length === 0" class="px-4 py-8 text-center text-sm text-ink-muted">
            Tidak ada data Belanja Operasi (5.1.*) untuk filter ini.
          </div>
          <div
            v-for="row in rows"
            v-else
            :key="`mobile-${row.pos_key}`"
            class="p-4 space-y-3"
          >
            <div class="flex items-start justify-between gap-2">
              <div class="min-w-0">
                <div class="text-xs font-mono font-semibold text-accent">{{ row.kode }}</div>
                <div class="text-sm font-semibold text-ink mt-0.5">{{ row.nama }}</div>
                <div class="text-xs text-ink-muted mt-0.5">{{ row.jumlah_rekening }} kode rekening · Serapan {{ row.persentase_realisasi }}%</div>
              </div>
              <button
                type="button"
                class="inline-flex items-center px-3 py-2 text-xs font-medium text-accent bg-accent-soft/60 hover:bg-accent-soft rounded-lg shrink-0"
                :aria-label="`Lihat rincian ${row.kode} ${row.nama}`"
                @click="openDrilldown(row)"
              >
                <Eye class="w-3.5 h-3.5 mr-1" />
                Detail
              </button>
            </div>
            <div class="grid grid-cols-2 gap-2 text-xs bg-canvas rounded-lg p-2.5 border border-hairline">
              <div>
                <div class="text-ink-muted">Pagu Tahunan</div>
                <div class="font-mono tabular-nums font-medium text-ink">{{ formatRupiah(row.pagu_tahunan) }}</div>
              </div>
              <div>
                <div class="text-ink-muted">Target RAK</div>
                <div class="font-mono tabular-nums font-medium text-accent">{{ formatRupiah(row.target_rak_periode) }}</div>
              </div>
              <div>
                <div class="text-ink-muted">Realisasi SP2D</div>
                <div class="font-mono tabular-nums font-semibold text-semantic-success">{{ formatRupiah(row.realisasi_sp2d) }}</div>
              </div>
              <div>
                <div class="text-ink-muted">Sisa Anggaran</div>
                <div class="font-mono tabular-nums font-medium text-ink">{{ formatRupiah(row.sisa_anggaran) }}</div>
              </div>
            </div>
          </div>
        </div>

        <!-- Desktop Table -->
        <div tabindex="0" role="region" aria-labelledby="rekap-table-caption" class="hidden md:block overflow-x-auto scrollbar-thin">
          <table class="min-w-full divide-y divide-hairline text-sm">
            <caption id="rekap-table-caption" class="sr-only">Rekap dan Filterisasi Belanja Operasi</caption>
            <thead class="bg-canvas text-ink-muted text-xs ">
              <tr>
                <th scope="col" class="px-4 py-3 text-left font-semibold">Kode Pos</th>
                <th scope="col" class="px-4 py-3 text-left font-semibold">Nama Pos Rekap</th>
                <th scope="col" class="px-4 py-3 text-center font-semibold">Rekening</th>
                <th scope="col" class="px-4 py-3 text-right font-semibold">Pagu Tahunan</th>
                <th scope="col" class="px-4 py-3 text-right font-semibold">Target RAK</th>
                <th scope="col" class="px-4 py-3 text-right font-semibold">Realisasi SP2D</th>
                <th scope="col" class="px-4 py-3 text-right font-semibold">Sisa Anggaran</th>
                <th scope="col" class="px-4 py-3 text-right font-semibold">Serapan</th>
                <th scope="col" class="px-4 py-3 text-right font-semibold">Rincian</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-hairline">
              <tr v-if="loading">
                <td colspan="9" class="px-4 py-8 text-center text-ink-muted">Memuat rekap belanja operasi...</td>
              </tr>
              <tr v-else-if="rows.length === 0">
                <td colspan="9" class="px-4 py-8 text-center text-ink-muted">Tidak ada data Belanja Operasi (5.1.*) untuk filter ini.</td>
              </tr>
              <tr
                v-for="row in rows"
                v-else
                :key="row.pos_key"
                class="hover:bg-canvas/60 cursor-pointer"
                @click="openDrilldown(row)"
              >
                <td class="px-4 py-3 font-mono font-semibold text-accent">{{ row.kode }}</td>
                <td class="px-4 py-3 font-medium text-ink">{{ row.nama }}</td>
                <td class="px-4 py-3 text-center font-mono tabular-nums text-ink-muted">{{ row.jumlah_rekening }}</td>
                <td class="px-4 py-3 text-right font-mono tabular-nums">{{ formatRupiah(row.pagu_tahunan) }}</td>
                <td class="px-4 py-3 text-right font-mono tabular-nums text-accent">{{ formatRupiah(row.target_rak_periode) }}</td>
                <td class="px-4 py-3 text-right font-mono tabular-nums text-semantic-success font-semibold">{{ formatRupiah(row.realisasi_sp2d) }}</td>
                <td class="px-4 py-3 text-right font-mono tabular-nums">{{ formatRupiah(row.sisa_anggaran) }}</td>
                <td class="px-4 py-3 text-right font-mono tabular-nums">{{ row.persentase_realisasi }}%</td>
                <td class="px-4 py-3 text-right">
                  <button
                    type="button"
                    class="inline-flex items-center px-2.5 py-1.5 text-xs font-medium text-accent hover:bg-accent-soft rounded-lg"
                    :aria-label="`Lihat rincian ${row.kode} ${row.nama}`"
                    @click.stop="openDrilldown(row)"
                  >
                    <Eye class="w-3.5 h-3.5 mr-1" />
                    Detail
                  </button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <!-- Modal Drill-Down -->
    <dialog
      ref="drilldownDialogRef"
      aria-labelledby="drilldown-dialog-title"
      class="rekap-dialog rounded-xl border border-hairline p-0 w-full max-w-4xl backdrop:bg-ink/40 shadow-floating"
    >
      <div class="flex flex-col max-h-[90vh] bg-surface">
        <div class="px-5 py-4 border-b border-hairline flex items-center justify-between">
          <div>
            <h2 id="drilldown-dialog-title" class="text-base font-bold text-ink">
              Rincian Pos: {{ selectedPos?.kode }} · {{ selectedPos?.nama }}
            </h2>
            <p class="text-xs text-ink-muted mt-0.5 font-mono tabular-nums">
              Pagu: {{ formatRupiah(selectedPos?.pagu_tahunan) }} | Realisasi SP2D: {{ formatRupiah(selectedPos?.realisasi_sp2d) }}
            </p>
          </div>
          <button
            type="button"
            aria-label="Tutup rincian"
            class="w-9 h-9 inline-flex items-center justify-center rounded-lg text-ink-muted hover:text-ink hover:bg-canvas"
            @click="closeDrilldown"
          >
            <X class="w-5 h-5" />
          </button>
        </div>

        <div role="tablist" aria-label="Tab rincian pos" class="px-5 pt-3 border-b border-hairline flex gap-4 text-sm">
          <button
            type="button"
            role="tab"
            :aria-selected="drilldownTab === 'rekening'"
            :class="['pb-2 font-semibold border-b-2', drilldownTab === 'rekening' ? 'border-accent text-accent' : 'border-transparent text-ink-muted']"
            @click="drilldownTab = 'rekening'"
          >
            Rincian Kode Rekening ({{ drilldownData.rekenings.length }})
          </button>
          <button
            type="button"
            role="tab"
            :aria-selected="drilldownTab === 'kuitansi'"
            :class="['pb-2 font-semibold border-b-2', drilldownTab === 'kuitansi' ? 'border-accent text-accent' : 'border-transparent text-ink-muted']"
            @click="drilldownTab = 'kuitansi'"
          >
            Kuitansi SP2D Cair ({{ drilldownData.kuitansi.length }})
          </button>
        </div>

        <div class="p-5 overflow-y-auto flex-1">
          <div v-if="drilldownLoading" class="py-8 text-center text-sm text-ink-muted">Memuat rincian...</div>

          <div v-else-if="drilldownTab === 'rekening'" class="overflow-x-auto scrollbar-thin">
            <table class="min-w-full divide-y divide-hairline text-xs">
              <thead class="bg-canvas text-ink-muted uppercase">
                <tr>
                  <th scope="col" class="px-3 py-2 text-left">Kode Rekening</th>
                  <th scope="col" class="px-3 py-2 text-left">Nama Rekening / Sub Kegiatan</th>
                  <th scope="col" class="px-3 py-2 text-left">Unit</th>
                  <th scope="col" class="px-3 py-2 text-right">Pagu</th>
                  <th scope="col" class="px-3 py-2 text-right">Realisasi SP2D</th>
                  <th scope="col" class="px-3 py-2 text-right">Sisa</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-hairline">
                <tr v-if="drilldownData.rekenings.length === 0">
                  <td colspan="6" class="px-3 py-6 text-center text-ink-muted">Belum ada rincian kode rekening untuk pos ini.</td>
                </tr>
                <tr v-for="r in drilldownData.rekenings" v-else :key="r.id">
                  <td class="px-3 py-2 font-mono font-semibold">{{ r.kode_rekening }}</td>
                  <td class="px-3 py-2">
                    <div class="font-medium text-ink">{{ r.nama_rekening }}</div>
                    <div class="text-xs text-ink-muted">{{ r.kode_sub_kegiatan }} · {{ r.nama_sub_kegiatan }}</div>
                  </td>
                  <td class="px-3 py-2 text-ink-muted">{{ r.unit_kerja }}</td>
                  <td class="px-3 py-2 text-right font-mono tabular-nums">{{ formatRupiah(r.pagu_tahunan) }}</td>
                  <td class="px-3 py-2 text-right font-mono tabular-nums text-semantic-success">{{ formatRupiah(r.realisasi_sp2d) }}</td>
                  <td class="px-3 py-2 text-right font-mono tabular-nums">{{ formatRupiah(r.sisa_anggaran) }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-else class="overflow-x-auto scrollbar-thin">
            <table class="min-w-full divide-y divide-hairline text-xs">
              <thead class="bg-canvas text-ink-muted uppercase">
                <tr>
                  <th scope="col" class="px-3 py-2 text-left">No. Kuitansi</th>
                  <th scope="col" class="px-3 py-2 text-left">Tanggal</th>
                  <th scope="col" class="px-3 py-2 text-left">Rekening</th>
                  <th scope="col" class="px-3 py-2 text-left">Uraian</th>
                  <th scope="col" class="px-3 py-2 text-right">Nominal Bruto</th>
                </tr>
              </thead>
              <tbody class="divide-y divide-hairline">
                <tr v-if="drilldownData.kuitansi.length === 0">
                  <td colspan="5" class="px-3 py-6 text-center text-ink-muted">Belum ada kuitansi SP2D cair pada periode ini.</td>
                </tr>
                <tr v-for="k in drilldownData.kuitansi" v-else :key="k.id">
                  <td class="px-3 py-2 font-mono font-semibold">{{ k.nomor_kuitansi }}</td>
                  <td class="px-3 py-2 font-mono tabular-nums">{{ k.tanggal_transaksi }}</td>
                  <td class="px-3 py-2 font-mono">{{ k.kode_rekening }}</td>
                  <td class="px-3 py-2">{{ k.uraian }}</td>
                  <td class="px-3 py-2 text-right font-mono tabular-nums text-semantic-success font-semibold">{{ formatRupiah(k.nominal_bruto) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
    </dialog>
  </GovAppLayout>
</template>

<style scoped>
.rekap-dialog:modal {
  overscroll-behavior: contain;
}

.rekap-dialog::backdrop {
  overflow: hidden;
  overscroll-behavior: contain;
}
</style>
