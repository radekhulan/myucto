<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type { J6DecisionFactField, J6DecisionSchema, J6DecisionTopField, J6DecisionTopKey, J6Draft, J6DraftEnvelope, J6TaxDecision } from '@/api/nonprofitTaxJ6Types'
import Drawer from '@/components/ui/Drawer.vue'
import FieldNote from '@/components/ui/FieldNote.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formInput, formLabel } from '@/components/ui/formStyles'
import { parseCents } from '@/utils/nonprofitTaxDraft'
import J6DecisionFields from './J6DecisionFields.vue'
import J6GroupRowPicker from './J6GroupRowPicker.vue'
import { activeFacts, allowedValues, factsPayload, fieldsFor, missingRequired, ownControl, titlesFor, topField, type J6FormValues } from './j6DecisionForm'
import { ACTIVITY_KIND_FIELD, decisionFieldLabel, expenseTitleHint, journalLineLabel, money, titleLabel } from './j6Labels'
import { groupDecisionKind, INTEREST_CHOICES, netInterestTitle, PER_ROW_FACTS, type J6InterestChoice, type J6MergedGroup } from './j6SourceGroups'
import { useJ6GroupWrite } from './useJ6GroupWrite'

/**
 * Rozhodnutí skupiny řádků podkladu jednou šablonou (#402 bod 6). Formulář nabízí jen pole, která mají všechny řádky
 * skupiny stejná: uznatelná část je volba celá částka / nula, pole patřící jednomu řádku (hrubý úrok, sražená daň,
 * odkaz na přijetí) šablona nenese. Jsou-li úrok a daň na samostatných řádcích, uživatel zvolí, co vybrané řádky jsou,
 * a částky doplní server podle řádku; řádky s opačným znaménkem před zápisem po jednom vyřadí a zbylé potvrdí.
 * Před zápisem server šablonu ověří pravidly výpočtu nad každým řádkem; zapíše se přesně to, co ověření vrátilo, a jen
 * když žádný řádek neodmítlo. Vazby mezi řádky ověří až náhled.
 */
const props = defineProps<{
  supplierId: number
  periodId: number
  draft: J6Draft
  schema: J6DecisionSchema | null
  group: J6MergedGroup
  /** Doložené kohorty druhu činnosti skupiny (záložka Činnosti). */
  declaredCohorts: string[]
  /** Popis skupiny (účet, druh činnosti) do hlavičky panelu. */
  label: string
  editable: boolean
  busy: boolean
  /** Založí na začátku zápisu hlášku pro případ, že uživatel mezitím odejde (událost by odpojený panel nepředal). */
  leaveReport?: () => (message: string) => void
}>()
const emit = defineEmits<{
  close: []
  /**
   * Zapsané dávky: obálka konceptu po poslední z nich; `complete` = zapsáno vše ověřené; `left` = nerozhodnuté řádky
   * skupiny po zápisu (výjimky, nevybrané a vyřazené); vyřazené řádky druhé volby jde zapsat další šablonou.
   */
  written: [envelope: J6DraftEnvelope, complete: boolean, left: number]
  /** Obálka konceptu načtená znovu po souběžné změně. */
  changed: [envelope: J6DraftEnvelope]
  failed: [error: unknown]
  running: [value: boolean]
  /** Druh činnosti řádků nemá doložení: plocha otevře záložku Činnosti. */
  'declare-activity': []
}>()
const { t, te, locale } = useI18n()

const REGIMES = ['subject', 'exempt', 'out_of_scope']
const METHODS = ['return', 'none', 'final_withholding', 'unbooked_addition', 'deferred']
const INCOME_TREATMENTS = ['nonbusiness_activity', 'separate_taxable_income']
const CONFLICTS = new Set(['nonprofit_tax_draft_changed', 'nonprofit_tax_cursor_stale'])

const writer = useJ6GroupWrite({ supplierId: () => props.supplierId, periodId: () => props.periodId, draftId: () => props.draft.id })
const title = ref('')
const values = ref<J6FormValues>({ evidence: '', legal_basis: '', cohort: '', final_regime: '', final_method: '' })
/** Celá částka, nebo nula: volí vždy uživatel, bez volby se šablona neověří. */
const deductibleChoice = ref<'full' | 'none' | null>(null)
const interestChoice = ref<J6InterestChoice | null>(null)
/** Řádky s opačným znaménkem uživatel zkontroloval (platí jen pro poslední ověření). */
const oppositeConfirmed = ref(false)
/** Řádky s opačným znaménkem označené k vyřazení: storno do volby patří, řádek druhé volby ne, proto se vybírá po jednom. */
const oppositeMarked = ref<string[]>([])
/** Vybrané řádky; null = všechny nerozhodnuté bez výjimky. */
const selected = ref<Set<string> | null>(null)
const picking = ref(false)
/**
 * Řádky vyřazené z ověření (odmítnuté nebo s opačným znaménkem). Výběr nemění a platí jen pro šablonu a výběr, se
 * kterými je uživatel vyřadil: každá změna šablony nebo výběru vyřazení zruší (jiná šablona je může přijmout).
 */
const excluded = ref<Set<string> | null>(null)
const problems = ref<Record<string, string>>({})
const message = ref('')
/** Poslední chyba byla souběžná změna konceptu: pokračování nejdřív načte aktuální koncept. */
const conflict = ref(false)
/** Otisk snímku podkladů, nad kterým proběhlo poslední úspěšné ověření (porovná ho hláška konfliktu). */
let checkedSnapshot: string | undefined
/** Otisk šablony posledního úspěšného ověření (zapsat jde jen ji). */
const checkedKey = ref<string | null>(null)
const resultBox = ref<HTMLElement | null>(null)
const oppositeBox = ref<HTMLElement | null>(null)
const form = ref<HTMLElement | null>(null)

const kind = computed(() => groupDecisionKind(props.group))
const expense = computed(() => kind.value === 'expense')
const titles = computed(() => titlesFor(props.schema, kind.value))
/**
 * Návrh podle účtu skupiny předvyplní titul jen při otevření panelu; změna titulu uživatelem označení zruší. Skupina, ve které
 * už je řádek rozhodnutý jiným titulem, návrh nedostane: účetní na tomto účtu návrhu nedal za pravdu.
 */
const titleSuggested = ref(!!props.group.title_suggested && titles.value.includes(props.group.title_suggested)
  && Object.keys(props.group.titles).every(code => code === props.group.title_suggested))
if (titleSuggested.value) title.value = props.group.title_suggested!
const fields = computed(() => fieldsFor(props.schema, kind.value, title.value))
const facts = computed(() => activeFacts(fields.value, values.value, null))
/** Titul, u kterého jde čistý úrok rozhodnout jen po řádcích, to řekne už ve výběru, ne až po vyplnění šablony. */
function titleOption(code: string): string {
  const label = titleLabel(t, te, code)
  return netInterestTitle(fieldsFor(props.schema, kind.value, code)) ? t('nonprofitTaxJ6.groups.titleNetPerRow', { title: label }) : label
}
/** Titul chce hrubý úrok a sraženou daň řádku: místo polí se volí, co vybrané řádky jsou. */
const perRow = computed(() => facts.value.some(field => PER_ROW_FACTS.has(field.key)))
const interest = computed(() => perRow.value ? interestChoice.value : null)
const plainFacts = computed(() => facts.value.filter(field => !ownControl(field) && !PER_ROW_FACTS.has(field.key)))
const top = (key: J6DecisionTopKey) => topField(fields.value, key, values.value, null)
const legalBasis = computed(() => top('legal_basis'))
const deductible = computed(() => top('deductible_cents'))
const finalRegime = computed(() => top('final_regime'))
const finalMethod = computed(() => top('final_method'))
const cohortField = computed(() => top('cohort'))
/** Nulová uznatelná část: skupina povinně neuznatelných nákladů, titul s jedinou hodnotou 0 nebo zvolený konečný režim. */
const fixedZero = computed(() => {
  if (props.group.branch === 'expense:zero') return true
  const field = deductible.value
  if (!field) return false
  if (field.values?.length === 1 && Number(field.values[0]) === 0) return true
  return Object.entries(field.zero_when ?? {}).some(([key, list]) => {
    const value = values.value[key] ?? ''
    return value !== '' && list.map(String).includes(value)
  })
})
const deductibleValue = computed<'full' | 'none' | null>(() => !expense.value ? null : fixedZero.value ? 'none' : deductibleChoice.value)
// Volba platí pro titul, u kterého ji uživatel udělal; po jiném titulu nebo pevné nule se volí znovu.
watch([title, fixedZero], () => { deductibleChoice.value = null })
const titleHint = computed(() => expenseTitleHint(t, te, expense.value, props.draft.header))
const cohortRequired = computed(() => cohortField.value?.required_when_declared === true && props.declaredCohorts.length > 0)
const phase = writer.phase
const running = computed(() => phase.value === 'checking' || phase.value === 'writing')
const target = computed(() => selected.value ? selected.value.size : props.group.writable)
const canCheck = computed(() => props.editable && !props.busy && !running.value && !!props.schema && !!kind.value && target.value > 0)
/** Platné ověření, které jde zapsat: patří k právě zadané šabloně a výběru a pravidla neodmítla žádný řádek. */
const checked = computed(() => phase.value === 'checked' && checkedKey.value === templateKey.value
  && !!writer.result.value && writer.result.value.refused === 0 && writer.result.value.writable > 0 ? writer.result.value : null)
const canWrite = computed(() => props.editable && !props.busy && checked.value !== null
  && (opposite.value.length === 0 || (oppositeConfirmed.value && oppositeMarked.value.length === 0)))
/** Řádky posledního ověření se znaménkem opačným k volbě: storno, nebo řádek, který patří do druhé volby. */
const opposite = computed(() => writer.result.value?.opposite ?? [])
const oppositeRows = computed(() => opposite.value.map(({ id, amount }) => ({ id,
  label: journalLineLabel(t, locale.value, id, writer.result.value?.lines[id]), amount: money(locale.value, amount) })))
/** Dopad zápisu: součet zapisovaných řádků a u nákladu jeho uznatelná a neuznatelná část. */
const impact = computed(() => {
  const totals = checked.value?.totals
  if (!totals) return null
  const cents = (value: number) => money(locale.value, value)
  return { amount: cents(totals.amount), parts: totals.deductible === null ? null : { deductible: cents(totals.deductible), rest: cents(totals.amount - totals.deductible) } }
})
const subtitle = computed(() => t('nonprofitTaxJ6.groups.panelSubtitle', { rows: props.group.rows, decided: props.group.decided, amount: money(locale.value, props.group.amount_cents) }))

function options(field: J6DecisionFactField | J6DecisionTopField, key: string): string[] {
  const all = key === 'income_treatment' ? INCOME_TREATMENTS : key === 'final_regime' ? REGIMES : key === 'final_method' ? METHODS : []
  return allowedValues(field, all, values.value)
}
function problem(key: string): string {
  return problems.value[key] ?? ''
}
function presetTitle() {
  if (titles.value.length === 1 && title.value !== titles.value[0]) title.value = titles.value[0]!
}
/** Jediná přípustná hodnota konečného režimu nebo způsobu se doplní sama, nepřípustná se vyprázdní (jako editor řádku). */
function presetFixedTop() {
  for (const [key, field] of [['final_regime', finalRegime.value], ['final_method', finalMethod.value]] as const) {
    if (!field) continue
    const list = options(field, key)
    if (list.length === 1) values.value[key] = list[0]!
    else if (values.value[key] && !list.includes(values.value[key]!)) values.value[key] = ''
  }
}
watch(titles, presetTitle, { immediate: true })
watch(() => [finalRegime.value, finalMethod.value].map((field, index) => field ? options(field, index ? 'final_method' : 'final_regime').join() : null).join('|'), presetFixedTop)
watch(facts, list => {
  for (const field of list) if (values.value[field.key] === undefined) values.value[field.key] = ''
}, { immediate: true })
/**
 * Otisk šablony a výběru: jen pole, která šablona podle aktuálního schématu odesílá (jako template()), a odeslaná uznatelná
 * část. Prázdná pole se nepočítají: schéma převzaté po konfliktu doplní nové pole prázdné a šablona se tím nemění. Doplní-li
 * schéma hodnotu (jediná přípustná volba) nebo zamkne uznatelnou část, je to jiná šablona a ověří se znovu.
 */
const templateKey = computed(() => {
  const sent = ['evidence', ...plainFacts.value.map(field => field.key)]
  if (finalRegime.value) sent.push('final_regime')
  if (finalMethod.value) sent.push('final_method')
  if (legalBasis.value) sent.push('legal_basis')
  if (cohortField.value && props.declaredCohorts.length > 0) sent.push('cohort')
  return JSON.stringify([title.value, sent.sort().map(key => [key, values.value[key] ?? '']).filter(([, value]) => value !== ''),
    deductibleValue.value, interest.value, selected.value ? [...selected.value].sort() : null,
    // Povinné pole bez hodnoty (např. nový fakt převzatého schématu) je jiná šablona než ověřená.
    missingRequired(fields.value, values.value, null).filter(key => key !== 'deductible_cents').sort()])
})
// Změna šablony nebo výběru zneplatní předchozí ověření: hláška i nabídka pokračování patřily předchozímu ověření nebo
// zápisu, nová šablona začíná ověřením. Zapsat jde jen šablonu s otiskem ověření (canWrite), i když se změnila během běhu.
watch(templateKey, () => {
  problems.value = {}
  excluded.value = null
  oppositeMarked.value = []
  if (running.value) return
  checkedSnapshot = undefined
  message.value = ''
  conflict.value = false
  if (phase.value !== 'idle') writer.reset()
})
watch(running, value => emit('running', value))
// Zavřený panel smyčku ukončí (useJ6GroupWrite); plocha nesmí zůstat ve stavu „probíhá zápis“.
let gone = false
onBeforeUnmount(() => {
  gone = true
  if (running.value) emit('running', false)
})

function messageOf(value: unknown): string {
  const code = apiErrorCode(value)
  if (!code && value instanceof Error && value.message.startsWith('nonprofitTaxJ6.') && te(value.message)) return t(value.message)
  if (code && te('nonprofitTaxJ6.errors.' + code)) return t('nonprofitTaxJ6.errors.' + code)
  return apiErrorMessage(value)
}
/**
 * Chyba ověření nebo zápisu: zastaralé podklady ukáže plocha. Souběžnou změnu konceptu plocha hned načte (koncept i souhrn
 * skupin), aby zůstala aktuální i po zavření panelu; ověření od nové revize spustí Pokračovat.
 */
function failedWith(value: unknown) {
  const code = apiErrorCode(value)
  conflict.value = CONFLICTS.has(code) || (value instanceof Error && value.message === 'nonprofitTaxJ6.groupRevisionChanged')
  message.value = conflict.value ? t('nonprofitTaxJ6.groups.conflict') : messageOf(value)
  // Zastaralé podklady, změněná pravidla a koncept smazaný v jiné záložce řeší plocha (pruh obnovy, chyba konceptu).
  if (code === 'nonprofit_tax_draft_source_stale' || code === 'nonprofit_tax_draft_rules_changed' || code === 'nonprofit_tax_draft_not_found') return emit('failed', value)
  // Odmítnutí podmínkou režimu (uzamčené období, návrhy obnovy, profil, právo): plocha koncept načte znovu, aby souhrn
  // skupin zablokoval a Pokračovat nevracelo dokola tutéž chybu.
  const status = (value as { response?: { status?: number } } | null)?.response?.status
  if (!conflict.value && status !== 403 && status !== 409) return
  // Snímek podkladů z posledního úspěšného ověření (plocha mohla mezitím převzít obnovený koncept): jiný snímek po načtení
  // panel řekne zvlášť, protože pokračování pak ověří šablonu nad jinými řádky, než jaké uživatel viděl. Selže-li
  // i ověření při pokračování, platí dál snímek, který uživatel naposledy ověřil.
  const snapshot = checkedSnapshot ?? props.draft.source_input_hash
  void nonprofitTaxJ6Api.getDraft(props.supplierId, props.periodId, props.draft.id).then(envelope => {
    if (envelope.draft && envelope.draft.source_input_hash !== snapshot && conflict.value) message.value = t('nonprofitTaxJ6.groups.conflictSnapshot')
    emit('changed', envelope)
  }).catch(() => undefined)
}
/** Během ověření a zápisu panel nejde zavřít (Esc, křížek, podklad): výsledek dávek by se ztratil. Přerušit ho zastaví. */
function close() {
  if (!running.value) emit('close')
}

/** Šablona z formuláře; null = chyba u pole (v `problems`). */
function template(): J6TaxDecision | null {
  const found: Record<string, string> = {}
  if (!title.value) found.title = t('nonprofitTaxJ6.decisionNeedsTitle')
  for (const key of missingRequired(fields.value, values.value, null)) {
    if (key === 'deductible_cents' || PER_ROW_FACTS.has(key)) continue
    found[key] = t('nonprofitTaxJ6.fieldRequired')
  }
  if (perRow.value && !interest.value) found.interest = t('nonprofitTaxJ6.fieldRequired')
  if (expense.value && !deductibleValue.value) found.deductible = t('nonprofitTaxJ6.fieldRequired')
  if (cohortRequired.value && !props.declaredCohorts.includes(values.value.cohort ?? '')) found.cohort = t('nonprofitTaxJ6.fieldRequired')
  const payload: J6TaxDecision = { title: title.value, evidence: (values.value.evidence ?? '').trim() }
  if (finalRegime.value && values.value.final_regime) payload.final_regime = values.value.final_regime as J6TaxDecision['final_regime']
  if (finalMethod.value && values.value.final_method) payload.final_method = values.value.final_method as J6TaxDecision['final_method']
  if (legalBasis.value && values.value.legal_basis?.trim()) payload.legal_basis = values.value.legal_basis.trim()
  if (cohortField.value && values.value.cohort && props.declaredCohorts.length > 0) payload.cohort = values.value.cohort
  try {
    payload.facts = factsPayload(plainFacts.value, values.value, parseCents)
  } catch {
    for (const field of plainFacts.value) {
      if (field.type === 'cents' && values.value[field.key]?.trim()) {
        try { parseCents(values.value[field.key]!) } catch { found[field.key] = t('nonprofitTaxJ6.deductibleInvalid') }
      }
    }
  }
  problems.value = found
  return Object.keys(found).length ? null : payload
}

/** První chybějící nebo chybné pole šablony: může být mimo viditelnou část panelu, tlačítko by jinak nic neudělalo. */
async function focusFirstProblem() {
  await nextTick()
  const field = form.value?.querySelector<HTMLElement>('[aria-invalid="true"]')
  field?.scrollIntoView?.({ block: 'center' })
  field?.focus({ preventScroll: true })
}
async function check(revision = props.draft.revision_no, snapshot = props.draft.source_input_hash) {
  if (!canCheck.value) return
  const payload = template()
  if (!payload) return focusFirstProblem()
  message.value = ''
  oppositeConfirmed.value = false
  conflict.value = false
  // Otisk šablony, kterou ověření skutečně sestavilo: změna formuláře během běhu (převzaté schéma) zápis nepustí.
  const key = templateKey.value
  const result = await writer.check({ group: props.group.key, template: payload, deductible: deductibleValue.value, interest: interest.value, selected: selected.value, excluded: excluded.value }, revision)
  // Šablona se během ověření změnila (převzaté schéma): výsledek patří jiné šabloně, panel nabídne nové ověření
  // a snímek ani otisk zahozeného ověření si nepamatuje.
  if (result && key !== templateKey.value) return writer.reset()
  if (result) {
    checkedSnapshot = snapshot
    checkedKey.value = key
    // Označení řádků, které ve výsledku zůstaly, přežije nové ověření i pokračování po chybě; potvrzení se žádá znovu.
    const kept = new Set(result.opposite.map(row => row.id))
    oppositeMarked.value = oppositeMarked.value.filter(id => kept.has(id))
  }
  if (!result && writer.failure.value) failedWith(writer.failure.value)
  // Řádky s opačným znaménkem brání zápisu a jsou pod výsledkem, posun proto míří na ně. Výsledek je pod formulářem: bez posunu by odmítnuté řádky zůstaly mimo viditelnou část panelu.
  if (result) void nextTick(() => (oppositeBox.value ?? resultBox.value)?.scrollIntoView?.({ block: 'nearest' }))
}
/**
 * Cesta ven z odmítnutých řádků (zápis jde jen bez nich) a z řádků s opačným znaménkem, které do volby nepatří: vyřadí se
 * z ověření této šablony a ověří se znovu. Výběr zůstane beze změny, vyřazené řádky zůstanou nerozhodnuté.
 */
async function exclude(ids: string[]) {
  const result = writer.result.value
  if (!result || !ids.length || running.value) return
  excluded.value = new Set([...(excluded.value ?? []), ...ids])
  writer.reset()
  await check(result.revision, checkedSnapshot)
}
async function write() {
  if (!canWrite.value) return
  message.value = ''
  conflict.value = false
  const { supplierId, periodId, label } = props
  const report = props.leaveReport?.()
  const envelope = await writer.write()
  // Uživatel mezitím odešel ze stránky nebo plocha ukazuje jiné období: panel se zavře a jeho koncept ani chyba tam nepatří, nedokončený zápis ohlásí.
  if (gone || supplierId !== props.supplierId || periodId !== props.periodId) {
    if (phase.value === 'done') return
    const message = t('nonprofitTaxJ6.groups.leftUnfinished', { group: label, written: writer.written.value, total: writer.result.value?.writable ?? 0 })
    report?.(writer.failure.value ? message + ' ' + messageOf(writer.failure.value) : message)
    return
  }
  if (writer.failure.value) failedWith(writer.failure.value)
  const done = writer.result.value
  if (envelope) emit('written', envelope, phase.value === 'done', done ? done.exceptions + done.unselected + done.excluded : 0)
}
/**
 * Pokračování po zastavení: načte aktuální koncept (souběžná změna nebo zapsané dávky posunuly revizi) a znovu ověří
 * jen nerozhodnuté řádky; zapsané se tak nezapíší podruhé.
 */
async function resume() {
  if (running.value || props.busy) return
  try {
    const envelope = await nonprofitTaxJ6Api.getDraft(props.supplierId, props.periodId, props.draft.id)
    emit('changed', envelope)
    writer.reset()
    await check(envelope.draft.revision_no, envelope.draft.source_input_hash)
  } catch (value) { failedWith(value) }
}
function pickDone(ids: Set<string> | null) {
  selected.value = ids
  picking.value = false
}
// Řádky bez druhu činnosti nemají co doložit: doplňuje se jim členění v dokladu.
const undeclaredActivity = computed(() => props.group.activity_kind_id !== null && (writer.result.value?.errors ?? []).some(error => error.field === ACTIVITY_KIND_FIELD))
const errorRows = computed(() => (writer.result.value?.errors ?? []).map(error => ({
  ...error,
  line: journalLineLabel(t, locale.value, error.source_id, writer.result.value?.lines[error.source_id]),
  field: decisionFieldLabel(t, te, error.field),
})))
</script>

<template>
  <Drawer :title="t('nonprofitTaxJ6.groups.panelTitle', { group: label })" :subtitle="subtitle" width-class="max-w-2xl" @close="close">
    <J6GroupRowPicker v-if="picking" :supplier-id="supplierId" :period-id="periodId" :draft-id="draft.id" :group="group" :selected="selected"
      @done="pickDone" @cancel="picking = false" @failed="value => emit('failed', value)" />
    <div v-else ref="form" class="space-y-4" data-test="group-panel">
      <p v-if="!schema" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">{{ t('nonprofitTaxJ6.decisionNeedsProfile') }}</p>
      <template v-else>
        <p class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.groups.panelHint') }}</p>
        <label :class="formLabel"><span>{{ t('nonprofitTaxJ6.titleField') }}<RequiredMark /></span>
          <select v-model="title" data-test="group-title" :class="formInput" class="mt-1" :disabled="!editable || running || titles.length === 1" :aria-invalid="problem('title') ? 'true' : undefined" @change="titleSuggested = false">
            <option value="">{{ t('nonprofitTaxJ6.choose') }}</option>
            <option v-for="code in titles" :key="code" :value="code">{{ titleOption(code) }}</option>
          </select>
          <span v-if="titleSuggested" data-test="group-title-suggested" class="mt-1 block text-xs text-neutral-500">{{ t('nonprofitTaxJ6.titleSuggested') }}</span>
          <span v-if="titleHint" data-test="group-title-hint" class="mt-1 block text-xs text-neutral-500">{{ titleHint }}</span>
          <FieldNote :error="problem('title')" />
        </label>
        <J6DecisionFields v-if="fields" v-model:values="values" :facts="plainFacts" :legal-basis="legalBasis" :final-regime="finalRegime" :final-method="finalMethod"
          :editable="editable && !running" :problem="problem" :options="options">
          <fieldset v-if="perRow" class="space-y-1" data-test="group-per-row">
            <legend class="mb-1 text-sm">{{ t('nonprofitTaxJ6.groups.interestLegend') }}<RequiredMark /></legend>
            <div class="flex flex-col gap-2 text-sm">
              <label v-for="choice in INTEREST_CHOICES" :key="choice" class="inline-flex items-center gap-2"><input v-model="interestChoice" type="radio" :value="choice" :data-test="'group-interest-' + choice"
                :disabled="!editable || running" :aria-invalid="problem('interest') ? 'true' : undefined" />{{ t('nonprofitTaxJ6.groups.interestChoices.' + choice) }}</label>
            </div>
            <FieldNote :error="problem('interest')" />
            <p class="text-xs text-neutral-500">{{ t('nonprofitTaxJ6.groups.interestHint') }}</p>
          </fieldset>
          <fieldset v-if="expense" class="space-y-1">
            <legend class="mb-1 text-sm">{{ t('nonprofitTaxJ6.deductibleBeforeFunding') }}<RequiredMark /></legend>
            <div class="flex flex-wrap gap-4 text-sm">
              <label class="inline-flex items-center gap-2"><input :checked="deductibleValue === 'full'" type="radio" value="full" data-test="group-deductible-full" :disabled="!editable || running || fixedZero" :aria-invalid="problem('deductible') ? 'true' : undefined" @change="deductibleChoice = 'full'" />{{ t('nonprofitTaxJ6.groups.deductibleFull') }}</label>
              <label class="inline-flex items-center gap-2"><input :checked="deductibleValue === 'none'" type="radio" value="none" data-test="group-deductible-none" :disabled="!editable || running || fixedZero" :aria-invalid="problem('deductible') ? 'true' : undefined" @change="deductibleChoice = 'none'" />{{ t('nonprofitTaxJ6.groups.deductibleNone') }}</label>
            </div>
            <FieldNote :error="problem('deductible')" />
            <p v-if="fixedZero" data-test="group-deductible-locked" class="text-xs text-neutral-500">{{ t('nonprofitTaxJ6.groups.deductibleLocked') }}</p>
          </fieldset>
          <template #cohort>
            <label v-if="cohortField && declaredCohorts.length" :class="formLabel"><span>{{ t('nonprofitTaxJ6.cohort') }}<RequiredMark v-if="cohortRequired" /></span>
              <select v-model="values.cohort" data-test="group-cohort" :class="formInput" class="mt-1" :disabled="!editable || running" :aria-invalid="problem('cohort') ? 'true' : undefined">
                <option value="">{{ t(cohortRequired ? 'nonprofitTaxJ6.choose' : 'nonprofitTaxJ6.cohortNone') }}</option>
                <option v-for="key in declaredCohorts" :key="key" :value="key">{{ key }}</option>
              </select>
              <FieldNote :error="problem('cohort')" />
            </label>
            <p v-if="cohortRequired" class="text-xs text-neutral-500">{{ t('nonprofitTaxJ6.groups.cohortSplit') }}</p>
            <p v-if="expense && cohortField && declaredCohorts.length > 1" data-test="group-cohort-shared" class="text-xs text-neutral-500">{{ t('nonprofitTaxJ6.cohortSharedCost') }}</p>
          </template>
        </J6DecisionFields>

        <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-neutral-200 bg-neutral-50 p-3 text-sm" data-test="group-selection">
          <span>{{ selected ? t('nonprofitTaxJ6.groups.selectedRows', { count: selected.size }) : t('nonprofitTaxJ6.groups.allRows', { count: group.writable }) }}</span>
          <div class="flex flex-wrap gap-2">
            <button v-if="selected" type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="group-select-all" :disabled="running" @click="selected = null">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxJ6.groups.useAll') }}
            </button>
            <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="group-pick" :disabled="running || !editable" @click="picking = true">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.list" /></svg>{{ t('nonprofitTaxJ6.groups.pickRows') }}
            </button>
          </div>
        </div>

        <p v-if="phase === 'checking'" role="status" data-test="group-checking" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.groups.checking', { count: writer.done.value }) }}</p>
        <div v-if="writer.result.value && phase !== 'checking'" ref="resultBox" data-test="group-check-result" class="space-y-2 rounded-lg border p-3 text-sm"
          :class="writer.result.value.refused ? 'border-danger-300 bg-danger-50 text-danger-800' : !writer.result.value.writable ? 'border-neutral-200 bg-surface text-neutral-700' : 'border-success-300 bg-success-50 text-success-800'">
          <p data-test="group-check-counts">{{ t('nonprofitTaxJ6.groups.checkCounts', { writable: writer.result.value.writable, refused: writer.result.value.refused }) }}</p>
          <div v-if="impact" data-test="group-check-impact">
            <p class="font-medium">{{ t('nonprofitTaxJ6.groups.impactAmount', { amount: impact.amount }) }}</p>
            <p v-if="impact.parts">{{ t('nonprofitTaxJ6.groups.impactDeductible', impact.parts) }}</p>
            <p class="text-xs">{{ t('nonprofitTaxJ6.groups.impactNote') }}</p>
          </div>
          <p v-if="writer.result.value.exceptions" class="text-neutral-700">{{ t('nonprofitTaxJ6.groups.checkExceptions', { count: writer.result.value.exceptions }) }}</p>
          <p v-if="writer.result.value.unselected" class="text-neutral-700">{{ t('nonprofitTaxJ6.groups.checkUnselected', { count: writer.result.value.unselected }) }}</p>
          <p v-if="writer.result.value.excluded" class="text-neutral-700" data-test="group-check-excluded">{{ t('nonprofitTaxJ6.groups.checkExcluded', { count: writer.result.value.excluded }) }}</p>
          <p v-if="!writer.result.value.writable && !writer.result.value.refused" data-test="group-nothing-left">{{ t(interest ? 'nonprofitTaxJ6.groups.nothingLeftInterest' : 'nonprofitTaxJ6.groups.nothingLeft') }}</p>
          <p v-else-if="interest === 'gross'" data-test="group-gross-reminder">{{ t('nonprofitTaxJ6.groups.grossReminder') }}</p>
          <template v-if="writer.result.value.refused">
            <p>{{ t('nonprofitTaxJ6.groups.refusedHint') }}</p>
            <button v-if="writer.result.value.writable" type="button" data-test="group-exclude-refused" class="whitespace-nowrap" :class="btnOutline('warning')"
              :disabled="running || busy || !editable" @click="exclude(writer.result.value.refusedIds)">
              <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.minus" /></svg>{{ t('nonprofitTaxJ6.groups.excludeRefused', { count: writer.result.value.refused }) }}
            </button>
            <ul class="space-y-1" data-test="group-check-errors">
              <li v-for="error in errorRows" :key="error.source_id" data-test="group-check-error">
                <strong>{{ error.line }}</strong><template v-if="error.field"> · {{ error.field }}</template>: {{ error.message }}
              </li>
            </ul>
            <button v-if="undeclaredActivity" type="button" data-test="group-declare-activity" class="text-sm font-medium text-primary-600 hover:underline" :disabled="running" @click="emit('declare-activity')">
              {{ t('nonprofitTaxJ6.declareActivity') }} →
            </button>
            <p v-if="writer.result.value.refused > errorRows.length" class="text-xs">{{ t('nonprofitTaxJ6.groups.moreErrors', { count: writer.result.value.refused - errorRows.length }) }}</p>
          </template>
        </div>
        <div v-if="writer.result.value && opposite.length && phase !== 'checking'" ref="oppositeBox" data-test="group-opposite" class="space-y-2 rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">
          <p>{{ t(interest === 'withheld' ? 'nonprofitTaxJ6.groups.oppositeWithheld' : 'nonprofitTaxJ6.groups.oppositeGross', { count: opposite.length }) }}</p>
          <button v-if="opposite.length > 1 && phase === 'checked'" type="button" data-test="group-opposite-mark-all" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="busy || !editable"
            @click="oppositeMarked = oppositeMarked.length === opposite.length ? [] : opposite.map(row => row.id)">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="oppositeMarked.length === opposite.length ? ICONS.x : ICONS.check" /></svg>{{ t(oppositeMarked.length === opposite.length ? 'nonprofitTaxJ6.groups.oppositeUnmarkAll' : 'nonprofitTaxJ6.groups.oppositeMarkAll') }}
          </button>
          <ul class="max-h-80 space-y-1 overflow-y-auto">
            <li v-for="row in oppositeRows" :key="row.id"><label class="flex items-start gap-2"><input v-model="oppositeMarked" type="checkbox" class="mt-0.5" :value="row.id" data-test="group-opposite-row"
              :disabled="phase !== 'checked' || busy || !editable" /><span><strong class="whitespace-nowrap">{{ row.amount }}</strong> · {{ row.label }}</span></label></li>
          </ul>
          <button v-if="phase === 'checked'" type="button" data-test="group-opposite-exclude" class="whitespace-nowrap" :class="btnOutline('warning')"
            :disabled="busy || !editable || !oppositeMarked.length" @click="exclude(oppositeMarked)">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.minus" /></svg>{{ t('nonprofitTaxJ6.groups.oppositeExclude', { count: oppositeMarked.length }) }}
          </button>
          <label class="flex items-start gap-2"><input v-model="oppositeConfirmed" type="checkbox" class="mt-0.5" data-test="group-opposite-confirm" :disabled="phase !== 'checked' || busy || !editable" />{{ t('nonprofitTaxJ6.groups.oppositeConfirm') }}</label>
          <p v-if="phase === 'checked' && (oppositeMarked.length || !oppositeConfirmed)" data-test="group-opposite-blocked" class="font-medium">{{ t(oppositeMarked.length ? 'nonprofitTaxJ6.groups.oppositeBlockedMarked' : 'nonprofitTaxJ6.groups.oppositeBlocked') }}</p>
        </div>
        <p v-if="phase === 'writing' || (phase === 'stopped' && writer.written.value > 0)" role="status" data-test="group-progress" class="text-sm text-neutral-700">
          {{ t('nonprofitTaxJ6.groups.written', { done: writer.written.value, total: writer.result.value?.writable ?? 0 }) }}
        </p>
        <p v-if="message" role="alert" data-test="group-error" class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700">{{ message }}</p>
      </template>
    </div>
    <template v-if="!picking" #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button v-if="running" type="button" class="whitespace-nowrap" :class="btnOutline('warning')" data-test="group-cancel" @click="writer.cancel()">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.pause" /></svg>{{ t('nonprofitTaxJ6.groups.stop') }}
        </button>
        <button v-else type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="group-close" @click="emit('close')">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxJ6.close') }}
        </button>
        <button v-if="phase === 'stopped'" type="button" class="whitespace-nowrap" :class="btnOutline('warning')" data-test="group-resume" :disabled="busy || !editable" @click="resume">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.groups.resume') }}
        </button>
        <button v-if="phase === 'checked'" type="button" class="whitespace-nowrap" :class="btnFilled('success')" data-test="group-write" :disabled="!canWrite" @click="write">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.groups.write', { count: writer.result.value?.writable ?? 0 }) }}
        </button>
        <button v-else-if="phase !== 'stopped' && !running" type="button" class="whitespace-nowrap" :class="btnFilled('primary')" data-test="group-check" :disabled="!canCheck" @click="check()">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.clipboardCheck" /></svg>{{ t('nonprofitTaxJ6.groups.check') }}
        </button>
      </div>
    </template>
  </Drawer>
</template>
