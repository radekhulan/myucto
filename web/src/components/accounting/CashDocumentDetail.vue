<script setup lang="ts">
import DocumentCloneMenu from '@/components/documents/DocumentCloneMenu.vue'
import DensityToggle from '@/components/ui/DensityToggle.vue'
import { useDocumentDensity } from '@/composables/useDocumentDensity'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { useAuthStore } from '@/stores/auth'
import { useSupplierStore } from '@/stores/supplier'
import { useSidePreview } from '@/composables/useSidePreview'
import { documentsApi, type DocItem } from '@/api/documents'
import LinkedDocumentsPanel from '@/components/documents/LinkedDocumentsPanel.vue'
import DocumentPreviewSplit from '@/components/documents/DocumentPreviewSplit.vue'
import DocumentDimensionsPanel from '@/components/dimensions/DocumentDimensionsPanel.vue'
import AttachmentCheckBadge from '@/components/documents/AttachmentCheckBadge.vue'
import EetCashDocumentBox from '@/components/eet/EetCashDocumentBox.vue'
import type { CashDocument } from '@/api/cash'

/**
 * Rozbalený detail pokladního dokladu.
 *
 * Vytažené ze stránky proto, že týž obsah potřebuje desktopový rozbalovací
 * řádek i mobilní karta — a duplikovat třicet řádků markupu znamená, že se
 * jedna z kopií dřív nebo později rozejde.
 */
defineProps<{ doc: CashDocument; purposeLabel: (purpose: string) => string }>()

const { t } = useI18n()
const auth = useAuthStore()
const supplierStore = useSupplierStore()

// Originálem je první příloha, kterou prohlížeč umí zobrazit (sken účtenky nebo PDF).
const preview = useSidePreview('cash_documents')
const linkedDocs = ref<DocItem[]>([])
const original = computed(() => linkedDocs.value.find(d => d.doc_type === 'pdf' || d.doc_type === 'image') ?? null)
const { control: densityControl, density: documentDensity } = useDocumentDensity('cash-detail')
</script>

<template>
  <!-- Řádek seznamu není dost vysoký na přilepení, panel má jen pevnou výšku. -->
  <DocumentPreviewSplit :ctrl="preview" :show="!!original && preview.open.value"
    :src="original ? documentsApi.previewUrl(original.id) : null" :file-name="original?.title" :doc-type="original?.doc_type"
    side-class="h-[70vh] min-h-[24rem]" :form-density="documentDensity" isolate-clicks>
    <div class="mb-2 flex justify-end" @click.stop>
      <DocumentCloneMenu kind="cash" :id="doc.id" />
      <DensityToggle :ctrl="densityControl" document-appearance data-test="document-density-toggle" />
    </div>
    <div data-density-grid class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-sm">
      <div class="space-y-1">
        <div><span class="text-neutral-500">{{ t('cash.col.link') }}:</span> {{ purposeLabel(doc.purpose) }}</div>
        <div v-if="doc.partner_ic"><span class="text-neutral-500">{{ t('common.ic') }}:</span> {{ doc.partner_ic }}</div>
        <div v-if="doc.partner_dic"><span class="text-neutral-500">{{ t('cash.form.partner_dic') }}:</span> {{ doc.partner_dic }}</div>
        <div v-if="doc.tax_date"><span class="text-neutral-500">{{ t('cash.col.tax_date') }}:</span> {{ formatDate(doc.tax_date) }}</div>
        <div v-if="doc.register"><span class="text-neutral-500">{{ t('cash.register') }}:</span> {{ doc.register.name }} ({{ doc.register.account_code }})</div>
      </div>
      <div v-if="doc.vat_mode === 'vat' && doc.vat_lines.length" class="space-y-1">
        <div class="text-neutral-500 text-xs uppercase tracking-wide">{{ t('cash.form.vat_mode_vat') }}</div>
        <table class="table-plain w-full text-xs">
          <thead class="text-neutral-500">
            <tr>
              <th class="text-left font-medium py-0.5">{{ t('cash.form.vat_rate') }}</th>
              <th class="text-right font-medium py-0.5">{{ t('cash.form.vat_base') }}</th>
              <th class="text-right font-medium py-0.5">{{ t('cash.form.vat_amount') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(l, i) in doc.vat_lines" :key="i">
              <td class="py-0.5">{{ l.vat_rate }} %</td>
              <td class="py-0.5 text-right font-mono">{{ formatMoney(l.base_amount) }}</td>
              <td class="py-0.5 text-right font-mono">{{ formatMoney(l.vat_amount) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
    <!-- Proklik do deníku na zápis tohoto pokladního dokladu (§4). -->
    <div v-if="doc.journal_entry_id && auth.canRead('accounting')" class="mt-3 pt-3 border-t border-neutral-200">
      <RouterLink :to="{ name: 'accounting-journal', query: { entry_id: String(doc.journal_entry_id) } }"
        class="inline-flex items-center gap-1.5 text-sm text-primary-600 hover:text-primary-700 hover:underline">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chart" /></svg>
        {{ t('common.view_in_journal') }}
      </RouterLink>
    </div>
    <div v-if="doc.purpose === 'payroll' && doc.status !== 'draft' && supplierStore.currentSupplier?.payroll_enabled && !auth.payrollModuleDisabled && auth.canRead('payroll.payments')"
      class="mt-3 pt-3 border-t border-neutral-200">
      <RouterLink :to="{ name: 'payroll-payments' }"
        class="inline-flex items-center gap-1.5 text-sm text-primary-600 hover:text-primary-700 hover:underline">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.link" /></svg>
        {{ t('cash.form.open_payroll_payments') }}
      </RouterLink>
    </div>
    <EetCashDocumentBox v-if="doc.doc_type === 'in' && doc.status !== 'draft'" :cash-document-id="doc.id" :status="doc.status" />
    <!-- Sken účtenky / pokladního dokladu. @click.stop: na mobilu leží detail
         v kartě, jejíž klik rozbalení zavírá. -->
    <div v-if="auth.canRead('documents')" class="mt-3" data-testid="cash-attachments" @click.stop>
      <!-- Porovnání s vytěženou přílohou — zobrazí se jen u dokladu s vytěženým skenem. -->
      <div class="mb-2 flex flex-wrap items-center gap-2">
        <AttachmentCheckBadge entity-type="cash_document" :entity-id="doc.id"
          :can-acknowledge="auth.canWrite('cash.document.write')" />
        <button v-if="original" type="button" :class="btnOutline('neutral')" data-test="cash-preview-toggle"
          :aria-pressed="preview.open.value" @click="preview.toggle()">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="preview.open.value ? ICONS.eyeOff : ICONS.eye" /></svg>
          {{ preview.open.value ? t('common.preview_side_hide') : t('common.preview_side_show') }}
        </button>
      </div>
      <LinkedDocumentsPanel entity-type="cash_document" :entity-id="doc.id" uploadable
        :title="t('linked_documents.title')" @docs="linkedDocs = $event" />
    </div>
    <!-- Dimenze dokladu (Firma → Dimenze) — promítnou se i do jeho zaúčtování. -->
    <DocumentDimensionsPanel class="mt-3" doc-type="cash-documents" :doc-id="doc.id" @click.stop />
  </DocumentPreviewSplit>
</template>
