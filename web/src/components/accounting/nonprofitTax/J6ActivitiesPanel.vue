<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DimensionValue } from '@/api/dimensions'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6ActivityRow, J6Draft, J6DraftEnvelope } from '@/api/nonprofitTaxJ6Types'
import { ICONS, btnOutline } from '@/components/ui/buttonStyles'
import { formInput, formLabel, formTextarea } from '@/components/ui/formStyles'
import { activityKindLabel, loadActivityKinds } from './j6Labels'

/**
 * Doložení druhů činnosti konceptu (roční test činnosti) a jejich skupin (kohort). Druh činnosti se
 * vybírá z hodnot dimenze „druh činnosti“ firmy; v konceptu se ukládá id hodnoty jako text.
 */
const props = defineProps<{ supplierId: number; periodId: number; draft: J6Draft; editable: boolean; busy: boolean }>()
const emit = defineEmits<{ changed: [envelope: J6DraftEnvelope]; failed: [error: unknown]; busy: [value: boolean] }>()
const { t } = useI18n()
const PAGE_LIMIT = 100

const rows = ref<J6ActivityRow[]>([])
const after = ref<string | null>(null)
const cursor = ref<string | null>(null)
const back = ref<(string | null)[]>([])
const kinds = ref<DimensionValue[]>([])
const kindsLoaded = ref(false)
const form = ref({ activity_kind_id: '', evidence: '', cohort: '', cohortEvidence: '' })

const kindById = computed(() => new Map(kinds.value.map(kind => [String(kind.id), kind])))
/** Uložený druh, který v číselníku už není aktivní, zůstane ve výběru, aby šel upravit. */
const choices = computed(() => {
  const list = kinds.value.map(kind => ({ value: String(kind.id), label: activityKindLabel(t, kind, kind.id) }))
  const id = form.value.activity_kind_id
  return id && !kindById.value.has(id) ? [...list, { value: id, label: activityKindLabel(t, null, id) }] : list
})
function kindLabel(id: string): string {
  return activityKindLabel(t, kindById.value.get(id), id)
}

async function load(position: string | null) {
  try {
    const page = await nonprofitTaxJ6Api.activities(props.supplierId, props.periodId, props.draft.id, position, PAGE_LIMIT)
    rows.value = page.rows
    after.value = page.after
    cursor.value = position
  } catch (value) { emit('failed', value) }
}
async function next() {
  if (!after.value) return
  back.value.push(cursor.value)
  await load(after.value)
}
async function previous() {
  const position = back.value.pop()
  if (position === undefined) return
  await load(position)
}
async function mutate(run: () => Promise<J6DraftEnvelope>) {
  if (props.busy) return
  emit('busy', true)
  try {
    emit('changed', await run())
  } catch (value) { emit('failed', value) }
  finally { emit('busy', false) }
}
function save() {
  if (!props.editable || !form.value.activity_kind_id || !form.value.evidence.trim()) return
  const cohort = form.value.cohort.trim()
  const payload = { evidence: form.value.evidence.trim(), ...(cohort ? { cohorts: { [cohort]: form.value.cohortEvidence.trim() } } : {}) }
  const body = { expected_revision: props.draft.revision_no, upserts: [{ activity_kind_id: form.value.activity_kind_id, payload }], deletes: [] }
  void mutate(() => nonprofitTaxJ6Api.patchActivities(props.supplierId, props.periodId, props.draft.id, body))
}
function edit(row: J6ActivityRow) {
  const first = Object.entries(row.payload.cohorts ?? {})[0]
  form.value = { activity_kind_id: row.activity_kind_id, evidence: row.payload.evidence, cohort: first?.[0] ?? '', cohortEvidence: first?.[1] ?? '' }
}
function remove(id: string) {
  const body = { expected_revision: props.draft.revision_no, upserts: [], deletes: [{ activity_kind_id: id }] }
  void mutate(() => nonprofitTaxJ6Api.patchActivities(props.supplierId, props.periodId, props.draft.id, body))
}

watch(() => props.draft.revision_no, () => {
  back.value = []
  void load(null)
})
onMounted(() => {
  void load(null)
  void loadActivityKinds().then(value => { kinds.value = value }).catch(() => undefined).finally(() => { kindsLoaded.value = true })
})
</script>

<template>
  <section class="space-y-3" data-test="j6-activities">
    <div class="grid gap-3 rounded-lg border border-neutral-200 bg-surface p-4 md:grid-cols-2">
      <label :class="formLabel">{{ t('nonprofitTaxJ6.activityKind') }}
        <select v-model="form.activity_kind_id" data-test="activity-kind" :class="formInput" class="mt-1">
          <option value="">{{ t('nonprofitTaxJ6.choose') }}</option>
          <option v-for="choice in choices" :key="choice.value" :value="choice.value">{{ choice.label }}</option>
        </select>
      </label>
      <p v-if="kindsLoaded && !kinds.length" data-test="activity-kinds-missing" class="text-sm text-warning-700 md:self-end">{{ t('nonprofitTaxJ6.activities.noKinds') }}</p>
      <label :class="formLabel" class="md:col-span-2">{{ t('nonprofitTaxJ6.evidence') }}<textarea v-model="form.evidence" data-test="activity-evidence" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label>
      <label :class="formLabel">{{ t('nonprofitTaxJ6.cohort') }}<input v-model="form.cohort" data-test="activity-cohort" maxlength="64" :class="formInput" class="mt-1" /></label>
      <label :class="formLabel">{{ t('nonprofitTaxJ6.cohortEvidence') }}<textarea v-model="form.cohortEvidence" rows="2" maxlength="2000" :class="formTextarea" class="mt-1" /></label>
      <div class="md:col-span-2">
        <button type="button" data-test="activity-save" class="whitespace-nowrap" :class="btnOutline('success')" :disabled="!editable || busy || !form.activity_kind_id || !form.evidence.trim()" @click="save">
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
    <p v-if="!rows.length" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.activities.none') }}</p>
    <div class="flex flex-wrap gap-2">
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!back.length" @click="previous"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="!after" @click="next"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button>
    </div>
  </section>
</template>
