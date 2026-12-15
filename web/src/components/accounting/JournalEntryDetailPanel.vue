<script setup lang="ts">
import { ref, computed, inject, onBeforeUnmount } from 'vue'
import { documentWorkEditorKey } from '@/composables/useDocumentWorkEditor'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { formatDate } from '@/composables/useFormat'
import type { JournalEntryDetail, JournalLine } from '@/api/accounting'
import type { DimensionSplits } from '@/api/dimensions'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import JournalLinesTable from './JournalLinesTable.vue'
import JournalRelatedPanel from './JournalRelatedPanel.vue'
import JournalEntryExtras from './JournalEntryExtras.vue'
import WhyPanel from '@/components/automation/WhyPanel.vue'
import LinkedDocumentsPanel from '@/components/documents/LinkedDocumentsPanel.vue'
import CollapsibleSection from '@/components/ui/CollapsibleSection.vue'
import JournalLineDimensionsEditor from '@/components/dimensions/JournalLineDimensionsEditor.vue'
import OtherItemSourceContext from './OtherItemSourceContext.vue'
import InternalDocumentJournalContext from './InternalDocumentJournalContext.vue'
import RepostModal from './RepostModal.vue'
import WorkspaceTeleport from '@/components/workspace/WorkspaceTeleport.vue'
import type { JournalPostingSource } from '@/api/accounting'
import type { EntityType } from '@/api/documents'

/**
 * Obsah rozbaleného zápisu deníku (rozpad na účty, Souvisí, přílohy, akce).
 *
 * Vytažené ze stránky deníku, protože týž detail ukazuje desktopový akordeon
 * v buňce tabulky i mobilní karta. Dvě kopie šedesáti řádků markupu by se
 * rozešly hned při první změně.
 */
const props = defineProps<{
  detail: JournalEntryDetail
  compact?: boolean
  /** Verze vazeb — bump překreslí panel „Souvisí" po přidání/zrušení vazby. */
  relatedKey: number
  canWrite: boolean
  canDelete: boolean
  /** Lze smazat celou storno dvojici (zápis i jeho protizápis) — otevřené období. */
  canDeletePair: boolean
  dateFrom: string
  dateTo: string
}>()

const emit = defineEmits<{
  preview: [entryId: number]
  'focus-entry': [entryId: number]
  'description-updated': [entryId: number, description: string, rowVersion: number]
  'links-changed': [entryId: number]
  reverse: [entry: JournalEntryDetail]
  remove: [entry: JournalEntryDetail]
  'remove-pair': [entry: JournalEntryDetail]
  'open-reversal': [entryId: number]
  reposted: [entryId: number]
}>()

defineSlots<{ 'line-actions'?: (props: { line: JournalLine }) => void }>()

const { t } = useI18n()

// Zápis po dvojicích ukazuje stránka deníku v tabulce dvojic nad panelem; tabulka řádků pod ní
// by tytéž částky opakovala. Složený zápis (bez `pairs`) zůstává s tabulkou řádků.
const hasPairs = computed(() => (props.detail.pairs?.length ?? 0) > 0)

// Přeúčtovat jde i z deníku, ne jen z detailu dokladu: účetní opravu kontace hledá
// u zápisu, a bez tohohle tlačítka jí deník nabízel jen smazání. Jen živý zápis
// dokladu nebo bankovního pohybu, plán i provedení rozhoduje server.
const REPOST_SOURCES: Record<string, JournalPostingSource> = {
  invoice: 'invoices',
  purchase_invoice: 'purchase-invoices',
  bank: 'bank-transactions',
}
const repostSource = computed(() => REPOST_SOURCES[props.detail.source_type] ?? null)
const canRepost = computed(() => props.canWrite && repostSource.value !== null && !!props.detail.source_id
  && !props.detail.reversed_by && !props.detail.reverses_entry_id)
const repostOpen = ref(false)
const extras = ref<InstanceType<typeof JournalEntryExtras>>()
const dimensionEditor = ref<InstanceType<typeof JournalLineDimensionsEditor>>()
const workEditor = inject(documentWorkEditorKey, null)
const detachWorkEditor = workEditor?.attach({
  dirty: () => !!(extras.value?.hasPending || dimensionEditor.value?.hasPending || repostOpen.value),
  busy: () => !!(extras.value?.isSaving || dimensionEditor.value?.isSaving),
  ready: () => false,
  beginEdit: () => {},
  save: null,
})
onBeforeUnmount(() => detachWorkEditor?.())

// Zúčtování DPH se nestornuje, přepočítává se a maže na místě (VatClearingService).
// Zápis interního dokladu se stornuje v detailu dokladu. Zápisy uzávěrky a otevření účtů
// založené průvodcem (otevření se source_id) vrací jen průvodce uzávěrkou (server ruční
// storno odmítne); převzaté otevření z migrace (bez source_id) stornovat jde.
const wizardOnly = computed(() => props.detail.source_type === 'closing'
  || (props.detail.source_type === 'opening' && props.detail.source_id != null))
const canReverse = computed(() => props.canWrite && !props.detail.reversed_by && !wizardOnly.value
  && props.detail.source_type !== 'vat_clearing' && !props.detail.internal_document)

// Přílohy, poznámky, vazby, dokumenty: u drtivé většiny zápisů je pod hlavní
// věcí prázdno, takže celá ta část stojí sbalená pod jedním řádkem. Počty
// hlásí potomci, jakmile si data dotáhnou — sekce se pak otevře sama.
const extrasCount = ref(0)
const documentCount = ref(0)
const sourceDocumentCount = ref(0)
const extrasTotal = computed(() => extrasCount.value + documentCount.value + sourceDocumentCount.value)

// Dokument připojený k dokladu nebo pohybu (účtenka k platbě kartou) patří i k jeho
// zápisu. Deník ho ukáže jen ke čtení, připojuje a odpojuje se u zdroje.
const SOURCE_ENTITY_TYPES: Record<string, EntityType> = {
  invoice: 'invoice',
  purchase_invoice: 'purchase_invoice',
  bank: 'bank_transaction',
  cash: 'cash_document',
  other_item: 'other_item',
}
const sourceEntityType = computed(() => props.detail.source_id ? SOURCE_ENTITY_TYPES[props.detail.source_type] ?? null : null)

// Uložené dimenze řádků se propíšou do načteného detailu, ať štítky v rozpadu sedí.
function onLineDimensionsSaved(byLine: Record<number, Record<number, number>>, splits: Record<number, DimensionSplits> = {}) {
  for (const line of props.detail.lines) {
    line.dimensions = { ...(byLine[line.id] ?? {}) }
    line.dimension_splits = { ...(splits[line.id] ?? {}) }
  }
}
</script>

<template>
  <div>
    <!-- Rozpad na účty — sdílená karta, tutéž ukazuje panel Souvisí
         u protějšku, aby je účetní poznal jako stejnou věc. -->
    <JournalLinesTable v-if="!hasPairs" :class="compact ? 'mb-2' : 'mb-3'" :dense="compact" data-density-table
      :lines="detail.lines" :date-from="dateFrom" :date-to="dateTo">
      <template v-if="$slots['line-actions']" #line-actions="{ line }">
        <slot name="line-actions" :line="line" />
      </template>
    </JournalLinesTable>
    <JournalLineDimensionsEditor v-if="canWrite" ref="dimensionEditor" :class="compact ? 'mb-2' : 'mb-3'" :entry-id="detail.id" :lines="detail.lines" @saved="onLineDimensionsSaved" />
    <!-- Souvisí hned za kontacemi: protějšek zápisu (doklad ↔ úhrada)
         je to první, co účetní po rozpadu na účty hledá. -->
    <JournalRelatedPanel class="block" :class="compact ? 'mt-2' : 'mt-3'"
      :key="`related-${detail.id}-${relatedKey}`"
      :entry-id="detail.id" show-preview
      @preview="id => emit('preview', id)" @focus-entry="id => emit('focus-entry', id)" />
    <OtherItemSourceContext v-if="detail.source_type === 'other_item' && detail.source_id"
      :key="detail.id" :entry-id="detail.id" />
    <InternalDocumentJournalContext :key="`internal-document-${detail.id}`" :detail="detail" />
    <WhyPanel v-if="detail.automation" class="mt-3" :provenance="detail.automation" />
    <!-- Epic F7: inline editace description (§35) + přílohy §33a -->
    <CollapsibleSection :class="compact ? 'mt-2' : 'mt-4'" :title="t('accounting.journal.extras_title')"
      :icon="ICONS.doc" :count="extrasTotal">
      <JournalEntryExtras ref="extras" :entry="detail"
        @description-updated="(desc, rv) => emit('description-updated', detail.id, desc, rv)"
        @links-changed="emit('links-changed', detail.id)"
        @count="n => extrasCount = n" />
      <LinkedDocumentsPanel entity-type="journal_entry" :entity-id="detail.id" collapsible
        @count="n => documentCount = n" />
      <LinkedDocumentsPanel v-if="sourceEntityType" :key="`source-docs-${detail.id}`"
        :entity-type="sourceEntityType" :entity-id="Number(detail.source_id)" collapsible readonly
        :title="t('accounting.journal.source_documents')" @count="n => sourceDocumentCount = n" />
    </CollapsibleSection>
    <div class="flex flex-wrap items-center justify-between border-t border-neutral-200" :class="compact ? 'gap-2 mt-2 pt-2' : 'gap-3 mt-4 pt-3'">
      <div class="text-xs text-neutral-500">
        <span v-if="detail.created_at">{{ t('accounting.journal.created_at') }}: {{ formatDate(detail.created_at) }}</span>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <RouterLink v-if="canWrite" :to="{ path: '/accounting/journal/new', query: { copy_from: String(detail.id) } }" :class="btnOutline('neutral')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.doc" /></svg>
          <span class="whitespace-nowrap">{{ t('accounting.journal.copy_as_new') }}</span>
        </RouterLink>
        <button v-if="canRepost" type="button" @click="repostOpen = true" :class="btnOutline('warning')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
          <span class="whitespace-nowrap">{{ t('accounting.repost.action') }}</span>
        </button>
        <button v-if="canReverse" @click="emit('reverse', detail)" :class="btnOutline('danger')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
          {{ t('accounting.journal.reverse') }}
        </button>
        <button v-if="canWrite && canDelete" @click="emit('remove', detail)" :class="btnOutline('danger')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
          {{ t('accounting.journal.delete') }}
        </button>
        <button v-if="canWrite && canDeletePair && detail.reversed_by" @click="emit('remove-pair', detail)" :class="btnOutline('danger')">
          <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
          <span class="whitespace-nowrap">{{ t('accounting.journal.delete_pair') }}</span>
        </button>
        <button v-if="detail.reversed_by" type="button" @click="emit('open-reversal', detail.reversed_by)"
          class="cursor-pointer text-xs text-primary-600 hover:text-primary-700 hover:underline">
          {{ t('accounting.journal.reversal_entry') }} #{{ detail.reversed_by }}
        </button>
        <button v-if="detail.reverses_entry_id" type="button" @click="emit('open-reversal', detail.reverses_entry_id)"
          class="cursor-pointer text-xs text-primary-600 hover:text-primary-700 hover:underline">
          {{ t('accounting.journal.reversed_entry') }} #{{ detail.reverses_entry_id }}
        </button>
      </div>
    </div>
    <WorkspaceTeleport>
      <RepostModal v-if="repostOpen && repostSource" :open="repostOpen" :source="repostSource"
        :doc-id="Number(detail.source_id)" :doc-label="detail.document_no || null"
        @close="repostOpen = false"
        @reposted="repostOpen = false; emit('reposted', detail.id)"
        @dimensions-saved="emit('reposted', detail.id)" />
    </WorkspaceTeleport>
  </div>
</template>
