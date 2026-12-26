<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import WorkReportDisplaySettings from '@/components/invoices/WorkReportDisplaySettings.vue'
import type { Supplier } from '@/api/settings'

type PdfSettings = Pick<Supplier, 'invoice_pdf_monochrome' | 'invoice_pdf_show_issued_by' | 'invoice_pdf_show_line_discount' | 'invoice_pdf_compact_items' | 'invoice_pdf_compact_header' | 'invoice_pdf_bank_in_footer' | 'invoice_pdf_bank_always' | 'invoice_pdf_payment_breakdown' | 'invoice_pdf_show_item_code' | 'invoice_pdf_show_ean' | 'invoice_pdf_show_unit_price_with_vat' | 'invoice_pdf_hide_item_with_vat' | 'invoice_pdf_show_base_qty' | 'work_report_display_options'>
/** `main` = běžné volby a výkaz, `nonstandard` = jen nestandardní volby, výchozí obojí. */
const props = withDefaults(defineProps<{ modelValue: PdfSettings; part?: 'all' | 'main' | 'nonstandard' }>(), { part: 'all' })
const emit = defineEmits<{ change: [patch: Partial<PdfSettings>] }>()
const { t } = useI18n()
const options = [
  { key: 'invoice_pdf_payment_breakdown', label: 'settings.invoice_pdf_payment_breakdown', hint: 'settings.invoice_pdf_payment_breakdown_hint', test: 'invoice-pdf-payment-breakdown', fallback: false },
  { key: 'invoice_pdf_show_line_discount', label: 'settings.invoice_pdf_line_discount', hint: 'settings.invoice_pdf_line_discount_hint', test: 'invoice-pdf-line-discount', fallback: false },
  { key: 'invoice_pdf_show_base_qty', label: 'stock.settings.pdf_base_qty_label', hint: 'stock.settings.pdf_base_qty_hint', test: 'invoice-pdf-base-qty', fallback: true },
] as const
// Nestandardní vzhled patří až za běžné volby.
const trailingOptions = [
  { key: 'invoice_pdf_show_issued_by', label: 'settings.invoice_pdf_show_issued_by', hint: 'settings.invoice_pdf_show_issued_by_hint', test: 'invoice-pdf-show-issued-by', fallback: false },
  { key: 'invoice_pdf_monochrome', label: 'settings.branding_pdf_monochrome', hint: 'settings.branding_pdf_monochrome_hint', test: 'branding-invoice-pdf-monochrome', fallback: false },
  { key: 'invoice_pdf_compact_items', label: 'settings.invoice_pdf_compact_items', hint: 'settings.invoice_pdf_compact_items_hint', test: 'invoice-pdf-compact-items', fallback: false },
  { key: 'invoice_pdf_compact_header', label: 'settings.invoice_pdf_compact_header', hint: 'settings.invoice_pdf_compact_header_hint', test: 'invoice-pdf-compact-header', fallback: false },
  { key: 'invoice_pdf_bank_always', label: 'settings.invoice_pdf_bank_always', hint: 'settings.invoice_pdf_bank_always_hint', test: 'invoice-pdf-bank-always', fallback: false },
  { key: 'invoice_pdf_bank_in_footer', label: 'settings.invoice_pdf_bank_in_footer', hint: 'settings.invoice_pdf_bank_in_footer_hint', test: 'invoice-pdf-bank-in-footer', fallback: false },
  { key: 'invoice_pdf_show_item_code', label: 'settings.invoice_pdf_show_item_code', hint: 'settings.invoice_pdf_show_item_code_hint', test: 'invoice-pdf-show-item-code', fallback: false },
  { key: 'invoice_pdf_show_ean', label: 'settings.invoice_pdf_show_ean', hint: 'settings.invoice_pdf_show_ean_hint', test: 'invoice-pdf-show-ean', fallback: false },
  { key: 'invoice_pdf_show_unit_price_with_vat', label: 'settings.invoice_pdf_show_unit_price_with_vat', hint: 'settings.invoice_pdf_show_unit_price_with_vat_hint', test: 'invoice-pdf-show-unit-price-with-vat', fallback: false },
  { key: 'invoice_pdf_hide_item_with_vat', label: 'settings.invoice_pdf_hide_item_with_vat', hint: 'settings.invoice_pdf_hide_item_with_vat_hint', test: 'invoice-pdf-hide-item-with-vat', fallback: false },
] as const
</script>

<template>
  <div class="space-y-4">
    <h3 v-if="part !== 'nonstandard'" class="text-sm font-semibold text-neutral-700">{{ t('settings.pdf_appearance_title') }}</h3>
    <div v-for="option in (part === 'nonstandard' ? [] : options)" :key="option.key">
      <label class="flex items-center gap-2 text-sm">
        <input type="checkbox" :checked="props.modelValue[option.key] ?? option.fallback"
          :data-test="option.test" :data-testid="option.test" class="rounded border-neutral-300 text-primary-600"
          @change="emit('change', { [option.key]: ($event.target as HTMLInputElement).checked })" />
        <span class="font-medium">{{ t(option.label) }}</span>
      </label>
      <p class="text-xs text-neutral-500 mt-1 ml-6">{{ t(option.hint) }}</p>
    </div>
    <WorkReportDisplaySettings v-if="part !== 'nonstandard'" :model-value="modelValue.work_report_display_options"
      @update:model-value="emit('change', { work_report_display_options: $event })" />
    <h3 v-if="part !== 'main'" class="text-sm font-semibold text-neutral-700">{{ t('settings.pdf_specific_title') }}</h3>
    <div v-for="option in (part === 'main' ? [] : trailingOptions)" :key="option.key">
      <label class="flex items-center gap-2 text-sm">
        <input type="checkbox" :checked="props.modelValue[option.key] ?? option.fallback"
          :data-test="option.test" :data-testid="option.test" class="rounded border-neutral-300 text-primary-600"
          @change="emit('change', { [option.key]: ($event.target as HTMLInputElement).checked })" />
        <span class="font-medium">{{ t(option.label) }}</span>
      </label>
      <p class="text-xs text-neutral-500 mt-1 ml-6">{{ t(option.hint) }}</p>
    </div>
  </div>
</template>
