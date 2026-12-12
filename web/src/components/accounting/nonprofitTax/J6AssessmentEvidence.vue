<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DimensionValue } from '@/api/dimensions'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6AssessmentSummary, J6AssessmentRef, J6FrozenKind, J6LineContext } from '@/api/nonprofitTaxJ6Types'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import J6PreviewTables from './J6PreviewTables.vue'
import J6SourceTable from './J6SourceTable.vue'
import { loadActivityKinds } from './j6Labels'
import { contextMap } from './j6SourceView'
import { useTabList } from '@/composables/useTabList'

/**
 * Důkaz potvrzeného posouzení: souhrn a jeho neměnné stránky (podklad s kontextem dokladů přes
 * interní routu plochy, rozhodnutí, výsledek, pokrytí, použití prostředků) po stránkách kurzoru.
 */
const props = defineProps<{ supplierId: number; periodId: number; assessmentId: number; asOf?: string | null }>()
const emit = defineEmits<{ failed: [error: unknown] }>()
const { t } = useI18n()
const PAGE_LIMIT = 100
type Section = 'source' | J6FrozenKind

const summary = ref<J6AssessmentSummary | null>(null)
const section = ref<Section>('source')
const SECTIONS = ['source', 'decision', 'result', 'coverage', 'usage'] as const satisfies readonly Section[]
const rows = ref<Record<string, unknown>[]>([])
/** Kontext řádků deníku zmrazené stránky (jen pro přihlášenou relaci; veřejné API ho neposílá). */
const lines = ref<Record<string, J6LineContext>>({})
const assessments = ref<Record<string, J6AssessmentRef>>({})
const after = ref<string | null>(null)
const cursor = ref<string | null>(null)
const back = ref<(string | null)[]>([])
const activityKinds = ref<DimensionValue[]>([])
// Pozdě došlá stránka předchozí sekce nesmí přepsat řádky nově zvolené sekce.
let ticket = 0

async function loadPage(position: string | null) {
  const current = ++ticket
  if (section.value === 'source') return
  try {
    const page = await nonprofitTaxJ6Api.frozenPage(props.supplierId, props.assessmentId, section.value, position, PAGE_LIMIT)
    if (current !== ticket) return
    rows.value = page.rows
    lines.value = contextMap(page.lines)
    assessments.value = contextMap(page.assessments)
    after.value = page.after
    cursor.value = position
  } catch (value) { if (current === ticket) emit('failed', value) }
}
const tabs = useTabList('j6-evidence', () => SECTIONS, () => section.value, next => { void select(next) })
async function select(next: Section) {
  section.value = next
  back.value = []
  rows.value = []
  after.value = null
  await loadPage(null)
}
async function nextPage() {
  if (!after.value) return
  back.value.push(cursor.value)
  await loadPage(after.value)
}
async function previousPage() {
  const position = back.value.pop()
  if (position === undefined) return
  await loadPage(position)
}
async function open() {
  summary.value = null
  try {
    summary.value = await nonprofitTaxJ6Api.assessment(props.supplierId, props.assessmentId)
    await select('source')
  } catch (value) { emit('failed', value) }
}
watch(() => props.assessmentId, () => { void open() })
onMounted(() => {
  void open()
  void loadActivityKinds().then(value => { activityKinds.value = value }).catch(() => undefined)
})
</script>

<template>
  <section v-if="summary" data-test="j6-evidence" class="space-y-3 rounded-lg border border-neutral-200 bg-surface p-4">
    <div>
      <h3 class="font-semibold" data-test="j6-evidence-title">{{ t('nonprofitTaxJ6.frozenAssessment', { revision: summary.revision_no }) }}</h3>
      <p class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.status.' + summary.status) }} · {{ summary.reason }}</p>
    </div>
    <J6PreviewTables v-if="summary.summary" kind="result" :rows="[]" :summary="summary.summary" summary-only />
    <div role="tablist" class="flex gap-1 overflow-x-auto border-b border-neutral-200" :aria-label="t('nonprofitTaxJ6.sections')">
      <button v-for="kind in SECTIONS" :key="kind" type="button" v-bind="tabs.tab(kind)" :data-test="'evidence-tab-' + kind"
        class="inline-flex cursor-pointer items-center gap-1.5 whitespace-nowrap border-b-2 px-4 py-2 text-sm transition"
        :class="section === kind ? 'border-primary-600 font-medium text-primary-700' : 'border-transparent text-neutral-600 hover:text-neutral-900'" @click="select(kind)" @keydown="tabs.onKeydown">{{ t('nonprofitTaxJ6.previewKinds.' + kind) }}</button>
    </div>
    <div v-bind="tabs.panel(section)" class="space-y-3">
    <J6SourceTable v-if="section === 'source'" :supplier-id="supplierId" :period-id="periodId" :assessment-id="assessmentId" :as-of="asOf" @failed="(value: unknown) => emit('failed', value)" />
    <template v-else>
      <J6PreviewTables :kind="section" :rows="rows" :activity-kinds="activityKinds" :lines="lines" :assessments="assessments" />
      <div class="flex flex-wrap gap-2">
        <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!back.length" @click="previousPage"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button>
        <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!after" @click="nextPage"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button>
      </div>
    </template>
    </div>
  </section>
</template>
