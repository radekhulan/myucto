<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { downloadOpeningXlsxReport, openingXlsxApi, type OpeningItemsXlsxReport } from '@/api/openingXlsx'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import { useSupplierStore } from '@/stores/supplier'
import { apiErrorInfo } from '@/utils/entryForm'

const props = defineProps<{ scope: 'issued' | 'purchase' }>()
const { t, te, locale } = useI18n()
const supplier = useSupplierStore()
const file = ref<File | null>(null)
const fileInput = ref<HTMLInputElement | null>(null)
const report = ref<OpeningItemsXlsxReport | null>(null)
const busy = ref(false)
const error = ref('')
const page = ref(1)
const perPage = 25
const displayRows = computed(() => report.value?.rows.slice((page.value - 1) * perPage, page.value * perPage) ?? [])
const money = (value: number) => new Intl.NumberFormat(locale.value, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(value)

watch(() => supplier.currentSupplierId, () => {
  file.value = null
  report.value = null
  error.value = ''
  if (fileInput.value) fileInput.value.value = ''
})

function setFile(event: Event) {
  file.value = (event.target as HTMLInputElement).files?.item(0) ?? null
  report.value = null
  error.value = ''
}

async function task(run: () => Promise<unknown>) {
  busy.value = true
  error.value = ''
  try {
    await run()
  } catch (e) {
    const info = apiErrorInfo(e)
    const key = 'openingXlsx.error.' + info.code
    error.value = te(key) ? t(key) : info.message || t('common.error')
  } finally {
    busy.value = false
  }
}

async function run(apply = false) {
  const selected = file.value
  const hash = report.value?.preview_hash
  if (!selected || (apply && !hash)) return
  const supplierId = supplier.currentSupplierId
  await task(async () => {
    const result = apply && hash
      ? await openingXlsxApi.apply(props.scope, selected, hash)
      : await openingXlsxApi.itemsPreview(props.scope, selected)
    if (supplierId !== supplier.currentSupplierId) return
    report.value = result
    page.value = 1
  })
}

function documentUrl(id: number) {
  return `/${props.scope === 'issued' ? 'invoices' : 'purchase-invoices'}/${id}`
}

function downloadTemplate() {
  return task(() => openingXlsxApi.downloadTemplate(props.scope))
}

</script>

<template>
  <section class="space-y-4 rounded-lg border border-neutral-200 bg-white p-4">
    <h2 class="font-medium">{{ t('openingXlsx.items_import') }}</h2>
    <p class="text-sm text-neutral-600">{{ t('openingXlsx.items_hint') }}</p>
    <div class="flex flex-wrap items-center gap-2">
      <button type="button" :class="btnOutline('neutral')" :disabled="busy" @click="downloadTemplate">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.download" /></svg>
        {{ t('openingXlsx.template') }}
      </button>
      <input ref="fileInput" type="file" accept=".xlsx" class="max-w-full text-sm" :aria-label="t('openingXlsx.file')" :disabled="busy" @change="setFile" />
      <button type="button" :class="btnFilled('primary')" :disabled="!file || busy" @click="run()">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
        {{ t('openingXlsx.preview') }}
      </button>
    </div>
    <p v-if="busy" role="status" class="text-sm text-neutral-600">{{ t('openingXlsx.working') }}</p>
    <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>

    <div v-if="report" class="space-y-4">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="font-semibold">{{ t('openingXlsx.report', { date: report.opening_date }) }}</h2>
        <button type="button" :class="btnOutline('neutral')" @click="downloadOpeningXlsxReport(report)">
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.download" /></svg>
          {{ t('openingXlsx.download_report') }}
        </button>
      </div>
      <ul v-if="report.errors.length" class="max-h-64 list-disc overflow-auto space-y-1 px-6 text-sm text-danger-700">
        <li v-for="(issue, index) in report.errors" :key="index">{{ t('openingXlsx.row_issue', { row: issue.row, message: t('openingXlsx.issue.' + issue.code) }) }}</li>
      </ul>
      <div v-if="report.coverage.length" class="overflow-x-auto rounded-md border border-neutral-200">
        <table class="w-full whitespace-nowrap text-left text-sm">
          <thead class="bg-neutral-50">
            <tr>
              <th class="p-2">{{ t('openingXlsx.account') }}</th>
              <th class="p-2 text-right">{{ t('openingXlsx.balance_czk') }}</th>
              <th class="p-2 text-right">{{ t('openingXlsx.documents_czk') }}</th>
              <th class="p-2 text-right">{{ t('openingXlsx.difference_czk') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="item in report.coverage" :key="item.account" :class="item.difference ? 'bg-warning-50 text-warning-800' : ''">
              <td class="p-2">{{ item.account }}</td>
              <td class="p-2 text-right">{{ money(item.opening) }}</td>
              <td class="p-2 text-right">{{ money(item.documents) }}</td>
              <td class="p-2 text-right">{{ money(item.difference) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-if="report.coverage.some(c => c.difference)" class="text-sm text-warning-800">{{ t('openingXlsx.coverage_warning') }}</p>
      <div v-if="report.rows.length" class="overflow-x-auto rounded-md border border-neutral-200">
        <table class="w-full whitespace-nowrap text-left text-sm">
          <thead class="bg-neutral-50">
            <tr>
              <th class="p-2">{{ t('openingXlsx.number') }}</th>
              <th class="p-2">{{ t('openingXlsx.partner') }}</th>
              <th class="p-2">{{ t('openingXlsx.account') }}</th>
              <th class="p-2 text-right">{{ t('openingXlsx.total') }}</th>
              <th class="p-2 text-right">{{ t('openingXlsx.paid') }}</th>
              <th class="p-2 text-right">{{ t('openingXlsx.remaining') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="row in displayRows" :key="row.row">
              <td class="p-2">
                <RouterLink v-if="report.documents" class="text-primary-700 underline" :to="documentUrl(report.documents.find(d => d.row === row.row)!.id)">{{ row.number }}</RouterLink>
                <span v-else>{{ row.number }}</span>
              </td>
              <td class="p-2 whitespace-normal">
                <template v-if="report.partners[row.partner_key]?.source">
                  <div>{{ report.partners[row.partner_key]?.company_name }} <span v-if="report.partners[row.partner_key]?.ic">({{ report.partners[row.partner_key]?.ic }})</span></div>
                  <div class="text-xs text-neutral-600">
                    {{ t('openingXlsx.partner_source.' + report.partners[row.partner_key]?.source) }}
                    <span v-if="report.partners[row.partner_key]?.add_role"> · {{ t('openingXlsx.partner_role') }}</span>
                    <span v-if="report.partners[row.partner_key]?.street || report.partners[row.partner_key]?.city"> · {{ [report.partners[row.partner_key]?.street, report.partners[row.partner_key]?.zip, report.partners[row.partner_key]?.city].filter(Boolean).join(' ') }}</span>
                  </div>
                </template>
                <span v-else>{{ row.partner_name }}</span>
              </td>
              <td class="p-2">{{ row.account }}</td>
              <td class="p-2 text-right">{{ money(row.total) }} {{ row.currency }}</td>
              <td class="p-2 text-right">{{ money(row.paid) }} {{ row.currency }}</td>
              <td class="p-2 text-right">{{ money(row.remaining) }} {{ row.currency }}</td>
            </tr>
          </tbody>
        </table>
        <PaginationBar embedded :page="page" :per-page="perPage" :total="report.rows.length" @update:page="page = $event" />
      </div>
      <button v-if="!report.documents && report.errors.length === 0" type="button" :class="btnFilled('success')" :disabled="busy" @click="run(true)">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.upload" /></svg>
        {{ t('openingXlsx.apply', { count: report.rows.length }) }}
      </button>
      <p v-if="report.documents" role="status" class="text-sm font-semibold text-success-700">{{ t('openingXlsx.done', { count: report.documents.length }) }}</p>
    </div>
  </section>
</template>
