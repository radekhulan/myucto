<script setup lang="ts">
import { computed, onMounted, ref, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DimensionValue } from '@/api/dimensions'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6ActivityRow, J6Draft, J6DraftEnvelope } from '@/api/nonprofitTaxJ6Types'
import EmptyState from '@/components/ui/EmptyState.vue'
import FieldNote from '@/components/ui/FieldNote.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formInput, formLabel, formTextarea } from '@/components/ui/formStyles'
import { useToast } from '@/composables/useToast'
import { activeKinds, activityKindLabel, hasAnnualTest, loadActivityKinds } from './j6Labels'

/**
 * Doložení druhů činnosti konceptu (roční test činnosti) a jejich skupin (kohort). Druh činnosti se
 * vybírá z hodnot dimenze „druh činnosti“ firmy; v konceptu se ukládá id hodnoty jako text.
 */
const props = defineProps<{ supplierId: number; periodId: number; draft: J6Draft; editable: boolean; busy: boolean }>()
const emit = defineEmits<{ changed: [envelope: J6DraftEnvelope]; failed: [error: unknown]; busy: [value: boolean] }>()
const { t } = useI18n()
const toast = useToast()
const cohortProblemId = useId()
// Stránka nejvýš 100 (strop API); panel načte všechny stránky, aby výběr druhu znal uložený stav každého druhu.
const PAGE_LIMIT = 100

const rows = ref<J6ActivityRow[]>([])
/** Seznam se aspoň jednou načetl: do té doby se prázdný stav neukazuje. */
const loaded = ref(false)
const kinds = ref<DimensionValue[]>([])
const kindsLoaded = ref(false)
/** Druh činnosti může mít víc cenových skupin (kohort); uložení posílá všechny, server celý záznam nahrazuje. */
interface CohortDraft { key: string; evidence: string }
const form = ref({ activity_kind_id: '', evidence: '', cohorts: [] as CohortDraft[] })
let ticket = 0

const kindById = computed(() => new Map(kinds.value.map(kind => [String(kind.id), kind])))
/** Uložený druh, který v číselníku už není aktivní, zůstane ve výběru, aby šel upravit. */
const choices = computed(() => {
  const id = form.value.activity_kind_id
  const list = activeKinds(kinds.value).map(kind => ({ value: String(kind.id), label: activityKindLabel(t, kind, kind.id) }))
  return id && !list.some(choice => choice.value === id) ? [...list, { value: id, label: kindLabel(id) }] : list
})
/** Skupina s doložením bez klíče nebo dvě skupiny se stejným klíčem by se při uložení tiše ztratily, proto uložení blokují. */
const cohortProblem = computed(() => {
  const keys = form.value.cohorts.filter(cohort => cohort.key.trim() || cohort.evidence.trim()).map(cohort => cohort.key.trim())
  if (keys.some(key => !key)) return 'cohortKeyMissing'
  if (new Set(keys).size !== keys.length) return 'cohortKeyDuplicate'
  // Kohorta bez doložení neprojde náhledem (NonprofitTaxRules::evidence); hlášku ukáže už formulář.
  return form.value.cohorts.some(cohort => cohort.key.trim() && !cohort.evidence.trim()) ? 'cohortEvidenceMissing' : null
})
/** Výběr už doloženého druhu načte jeho uložený stav: uložení nahrazuje celý záznam, takže by jinak smazalo jeho skupiny. */
function chooseKind(id: string) {
  // Zrušený výběr druhu: formulář zůstane, jen bez druhu (uložení pak nejde).
  if (!id) { form.value.activity_kind_id = ''; return }
  const stored = rows.value.find(row => row.activity_kind_id === id)
  if (stored) edit(stored)
  // Doložení a skupiny jiného druhu (uloženého i rozepsaného) se na nový druh nepřenesou; zůstane jen to, co se psalo před výběrem druhu.
  else if (form.value.activity_kind_id) form.value = { activity_kind_id: id, evidence: '', cohorts: [] }
  else form.value.activity_kind_id = id
}
function kindLabel(id: string): string {
  return activityKindLabel(t, kindById.value.get(id), id)
}

/** Všechny uložené druhy: druhů činnosti má firma jednotky, stránky se načtou za sebou. */
async function load() {
  const current = ++ticket
  try {
    const all: J6ActivityRow[] = []
    let position: string | null = null
    do {
      const page = await nonprofitTaxJ6Api.activities(props.supplierId, props.periodId, props.draft.id, position, PAGE_LIMIT)
      if (current !== ticket) return
      all.push(...page.rows)
      // Stejný kurzor znovu by znamenal zacyklení.
      position = page.after !== position ? page.after : null
    } while (position)
    rows.value = all
    loaded.value = true
  } catch (value) { if (current === ticket) emit('failed', value) }
}
async function mutate(run: () => Promise<J6DraftEnvelope>, done?: string) {
  if (props.busy) return
  emit('busy', true)
  try {
    const next = await run()
    if (done) toast.success(done)
    emit('changed', next)
  } catch (value) { emit('failed', value) }
  finally { emit('busy', false) }
}
function save() {
  if (!props.editable || !form.value.activity_kind_id || !form.value.evidence.trim() || cohortProblem.value) return
  const cohorts = Object.fromEntries(form.value.cohorts.filter(cohort => cohort.key.trim()).map(cohort => [cohort.key.trim(), cohort.evidence.trim()]))
  const payload = { evidence: form.value.evidence.trim(), ...(Object.keys(cohorts).length ? { cohorts } : {}) }
  const body = { expected_revision: props.draft.revision_no, upserts: [{ activity_kind_id: form.value.activity_kind_id, payload }], deletes: [] }
  void mutate(() => nonprofitTaxJ6Api.patchActivities(props.supplierId, props.periodId, props.draft.id, body), t('nonprofitTaxJ6.activities.saved'))
}
function edit(row: J6ActivityRow) {
  form.value = { activity_kind_id: row.activity_kind_id, evidence: row.payload.evidence,
    cohorts: Object.entries(row.payload.cohorts ?? {}).map(([key, evidence]) => ({ key, evidence })) }
}
function remove(id: string) {
  const body = { expected_revision: props.draft.revision_no, upserts: [], deletes: [{ activity_kind_id: id }] }
  void mutate(() => nonprofitTaxJ6Api.patchActivities(props.supplierId, props.periodId, props.draft.id, body))
}

watch(() => props.draft.revision_no, () => { void load() })
onMounted(() => {
  void load()
  void loadActivityKinds().then(value => { kinds.value = value }).catch(() => undefined).finally(() => { kindsLoaded.value = true })
})
</script>

<template>
  <section class="space-y-3" data-test="j6-activities">
    <p data-test="activity-kind-hint" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.activities.kindHint') }}{{ hasAnnualTest(draft.header) ? ' ' + t('nonprofitTaxJ6.activities.kindHintTest') : '' }}</p>
    <div class="grid gap-3 rounded-lg border border-neutral-200 bg-surface p-4 md:grid-cols-2">
      <label :class="formLabel">{{ t('nonprofitTaxJ6.activityKind') }}
        <SearchableSelect :model-value="form.activity_kind_id || null" :options="choices" data-test="activity-kind" class="mt-1" :placeholder="t('nonprofitTaxJ6.choose')"
          :aria-label="t('nonprofitTaxJ6.activityKind')" :no-results-label="t('common.no_results')" :clear-label="t('nonprofitTaxJ6.clearChoice')"
          @update:model-value="value => chooseKind(value ?? '')" />
      </label>
      <p v-if="kindsLoaded && !activeKinds(kinds).length" data-test="activity-kinds-missing" class="text-sm text-warning-700 md:self-end">{{ t('nonprofitTaxJ6.activities.noKinds') }}</p>
      <label :class="formLabel" class="md:col-span-2">{{ t('nonprofitTaxJ6.evidence') }}<textarea v-model="form.evidence" data-test="activity-evidence" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label>
      <template v-for="(cohort, index) in form.cohorts" :key="index">
        <label :class="formLabel">{{ t('nonprofitTaxJ6.cohort') }}<input v-model="cohort.key" data-test="activity-cohort" maxlength="64" :class="formInput" class="mt-1"
          :aria-invalid="cohortProblem ? 'true' : undefined" :aria-describedby="cohortProblem ? cohortProblemId : undefined" /></label>
        <div class="flex items-end gap-2">
          <label :class="formLabel" class="flex-1">{{ t('nonprofitTaxJ6.cohortEvidence') }}<textarea v-model="cohort.evidence" data-test="activity-cohort-evidence" rows="2" maxlength="2000" :class="formTextarea" class="mt-1"
            :aria-invalid="cohortProblem ? 'true' : undefined" :aria-describedby="cohortProblem ? cohortProblemId : undefined" /></label>
          <button type="button" class="whitespace-nowrap" :class="btnOutline('danger')" :aria-label="t('nonprofitTaxJ6.activities.removeCohort')" data-test="activity-cohort-remove" @click="form.cohorts.splice(index, 1)">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>
          </button>
        </div>
      </template>
      <div class="md:col-span-2">
        <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="activity-cohort-add" @click="form.cohorts.push({ key: '', evidence: '' })">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.plus" /></svg>{{ t('nonprofitTaxJ6.activities.addCohort') }}
        </button>
      </div>
      <FieldNote :id="cohortProblemId" data-test="activity-cohort-problem" class="md:col-span-2" :error="cohortProblem ? t('nonprofitTaxJ6.activities.' + cohortProblem) : null" />
      <div class="md:col-span-2">
        <button type="button" data-test="activity-save" class="whitespace-nowrap" :class="btnFilled('success')" :disabled="!editable || busy || !form.activity_kind_id || !form.evidence.trim() || !!cohortProblem" @click="save">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.save') }}
        </button>
      </div>
    </div>
    <article v-for="row in rows" :key="row.activity_kind_id" data-test="activity-row" class="rounded-lg border border-neutral-200 bg-surface p-4">
      <div class="flex flex-wrap items-start justify-between gap-2">
        <div>
          <strong>{{ kindLabel(row.activity_kind_id) }}</strong>
          <p class="text-sm text-neutral-600">{{ row.payload.evidence }}</p>
          <p v-for="(evidence, cohort) in row.payload.cohorts ?? {}" :key="cohort" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.cohort') }} {{ cohort }}<template v-if="evidence"> · {{ evidence }}</template></p>
        </div>
        <div class="flex flex-wrap gap-2">
          <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="edit(row)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.edit" /></svg>{{ t('nonprofitTaxJ6.edit') }}</button>
          <button type="button" class="whitespace-nowrap" :class="btnOutline('danger')" :disabled="!editable || busy" @click="remove(row.activity_kind_id)"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxJ6.remove') }}</button>
        </div>
      </div>
    </article>
    <EmptyState v-if="loaded && !rows.length" data-test="activities-empty" icon="tag" :title="t('nonprofitTaxJ6.activities.none')" :message="t('nonprofitTaxJ6.activities.noneHint')" dense boxed />
  </section>
</template>
