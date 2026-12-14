<script setup lang="ts">
import { computed, nextTick, onMounted, ref, shallowRef, useId, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import type {
  J6ActivityRow, J6DecisionFactField, J6DecisionSchema, J6DecisionTopField, J6DecisionTopKey, J6Draft, J6DraftEnvelope, J6ReceiptCandidateFacts, J6ReceiptListing, J6ReceiptSourceCheck, J6SourceRow, J6TaxDecision,
} from '@/api/nonprofitTaxJ6Types'
import Drawer from '@/components/ui/Drawer.vue'
import FieldNote from '@/components/ui/FieldNote.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formInput, formLabel, formTextarea } from '@/components/ui/formStyles'
import { centsText, parseCents } from '@/utils/nonprofitTaxDraft'
import J6ReceiptPicker from './J6ReceiptPicker.vue'
import {
  activeFacts, allowedValues, decisionKindOf, factValues, factsPayload, fieldsFor, missingRequired, ownControl, titlesFor, topField, type J6FormValues,
} from './j6DecisionForm'
import { dateLabel, journalLineLabel, methodLabel, money, regimeLabel, titleLabel } from './j6Labels'
import { sourceViews, type J6SourceView } from './j6SourceView'

/**
 * Editor daňového rozhodnutí jednoho řádku podkladu v bočním panelu nad seznamem (vzor JournalSourceDrawer):
 * „Posoudit“ nevyvede uživatele z místa v podkladech. Tituly a pole nabízí schéma serveru (NonprofitTaxDecisionSchema),
 * stejná data čte validace náhledu a potvrzení, takže editor nenabídne nic, co by server odmítl.
 */
const props = defineProps<{
  supplierId: number
  periodId: number
  draft: J6Draft
  schema: J6DecisionSchema | null
  editable: boolean
  busy: boolean
  /** Řádek k posouzení: uložené rozhodnutí (úprava) a řádek podkladu, pokud je už načtený. */
  target: { source_id: string; payload: J6TaxDecision | null; view: J6SourceView | null }
  /** Chyba poslední akce plochy: panel zakrývá chybový pruh stránky, proto ji ukáže i u tlačítka Uložit. */
  error: string
  /** Plocha může otevřít obnovu konceptu (tlačítko u zastaralé nabídky přijetí). */
  canRestore?: boolean
  /** Kód chyby v `error` (kód serveru), je-li znám. */
  errorCode?: string | null
  /** Pole, ke kterému server chybu přiřadil (`error.field`), a řádek podkladu (`error.source_id`), je-li uveden. */
  errorField?: { field: string; source_id: string | null } | null
}>()
const emit = defineEmits<{
  saved: [envelope: J6DraftEnvelope]; failed: [error: unknown]; busy: [value: boolean]; close: []; restore: []
}>()
const { t, te, locale } = useI18n()

const REGIMES = ['subject', 'exempt', 'out_of_scope']
const METHODS = ['return', 'none', 'final_withholding', 'unbooked_addition', 'deferred']
const INCOME_TREATMENTS = ['nonbusiness_activity', 'separate_taxable_income']

const view = ref<J6SourceView | null>(props.target.view)
const row = computed<J6SourceRow | null>(() => view.value?.row ?? null)
const sourceLoading = ref(false)
const sourceMissing = ref(false)
const title = ref(props.target.payload?.title ?? '')
const values = ref<J6FormValues>({})
const receiptLine = ref('')
const receiptEvidence = ref('')
/** Vybraný řádek přijetí nemá potvrzené zacházení (nabídka přijetí): doložení je pak u zúčtování daru povinné. */
const receiptNeedsEvidence = ref(false)
/**
 * Vybraný řádek přijetí v nabídce: dokud se nabídka načítá (`pending`), není známé, zda dar potřebuje doložení, a uložení
 * počká; řádek, který nabídka po dočtení neuvádí (`unlisted`), potvrzení odmítne.
 */
const receiptListing = ref<J6ReceiptListing>('listed')
/**
 * Ověření podkladů nabídky přijetí pro otevřený řádek a revizi konceptu (J6ReceiptPicker `sourceCheck`): přežije skrytí
 * výběru přijetí při jiném titulu i souběžná načtení, takže otevření rozhodnutí řádku stojí nejvýš jeden otisk podkladů
 * v lhůtě serveru.
 */
const receiptSourceCheck = shallowRef<J6ReceiptSourceCheck>({ token: null, tokenAt: 0, pending: null, refused: null })
// Nový cíl (otevření řádku), jiný koncept nebo revize; nový objekt konceptu se stejnou revizí ověření nezahodí.
watch([() => props.target, () => props.draft.id, () => props.draft.revision_no], () => { receiptSourceCheck.value = { token: null, tokenAt: 0, pending: null, refused: null } })
/**
 * Výsledek ročního testu činnosti (`facts.receipt.regime`, úzký VPP): u neosvobozeného daru mimo majetek v roce přijetí,
 * u storna zúčtování daru na majetek v roce stornovaného zúčtování. Prázdné = neuvedeno: přijetí ve stejném posouzení
 * převezme výsledek testu, přijetí z dřívějšího roku se posoudí jako přičtené.
 */
const receiptRegime = ref<'' | 'subject' | 'out_of_scope'>('')
const problems = ref<Record<string, string>>({})
const activities = ref<J6ActivityRow[]>([])
const fieldId = useId()

const kind = computed(() => decisionKindOf(view.value))
const titles = computed(() => titlesFor(props.schema, kind.value, view.value))
const fields = computed(() => fieldsFor(props.schema, kind.value, title.value))
const facts = computed(() => activeFacts(fields.value, values.value, row.value))
const plainFacts = computed(() => facts.value.filter(field => !ownControl(field)))
/** Výsledek ročního testu nabízí jen schéma (alternativy `when`); skryté pole se neposílá ani nezužuje nabídku přijetí. */
const regimeField = computed(() => facts.value.find(field => field.key === 'receipt.regime') ?? null)
const regimeOptions = computed(() => regimeField.value ? allowedValues(regimeField.value) : [])
const receiptField = computed(() => facts.value.find(field => field.control === 'receipt') ?? null)
const top = (key: J6DecisionTopKey) => topField(fields.value, key, values.value, row.value)
const legalBasis = computed(() => top('legal_basis'))
const deductible = computed(() => top('deductible_cents'))
const finalRegime = computed(() => top('final_regime'))
const finalMethod = computed(() => top('final_method'))
const cohortField = computed(() => top('cohort'))
/**
 * Nevratná nula: zákonem vyloučený náklad, nula daná řádkem (`deductible_fixed_zero` z `decision_kinds`, např. náklad SVJ
 * s nativním podkladem), titul, u kterého schéma připouští jen 0, nebo zvolený konečný režim ruční metody (`zero_when`).
 */
const deductibleFixedZero = computed(() => {
  const field = deductible.value
  if (!field) return false
  if (row.value?.mandatory_non_deductible === true || view.value?.decisionKind?.deductible_fixed_zero === true) return true
  if (field.values?.length === 1 && Number(field.values[0]) === 0) return true
  return Object.entries(field.zero_when ?? {}).some(([key, list]) => {
    const value = values.value[key] ?? ''
    return value !== '' && list.map(String).includes(value)
  })
})
/** Cenové skupiny, které má druh činnosti řádku doložené (záložka Činnosti). */
const declaredCohorts = computed(() => {
  const id = row.value?.activity_kind_id
  const activity = activities.value.find(candidate => String(candidate.activity_kind_id) === String(id))
  return Object.keys(activity?.payload.cohorts ?? {})
})
/** Nabídka skupin: doložené a případně uložená skupina, kterou činnost už nemá; bez skupin se skupina nevybírá. */
const cohorts = computed(() => {
  const keys = declaredCohorts.value
  const stored = values.value.cohort
  return stored && !keys.includes(stored) ? [...keys, stored] : keys
})
/** Výpočet čte skupinu u činnosti s doloženými skupinami: pak je povinná a musí to být jedna z nich. */
const cohortRequired = computed(() => cohortField.value?.required_when_declared === true && declaredCohorts.value.length > 0)
const giftRelease = computed(() => kind.value === 'fund_release' && title.value === 'gift')
/** Řádek přijetí určil modul fondů (zúčtování kapitálového fondu): výběr je zamčený. */
const receiptLocked = computed(() => row.value?.fund_release?.mode === 'capital' && !row.value.fund_release.receipt_carried && receiptLine.value !== '')
/**
 * Povinný výsledek testu má jen storno zúčtování daru na majetek z dřívějšího roku: uvádí se za rok stornovaného
 * zúčtování (u daru mimo majetek dál za rok přijetí) a volba „zdaněno“ se posílá výslovně.
 */
const reversal = computed(() => regimeField.value?.required === true)
/**
 * Fakta, podle kterých nabídka řádků přijetí posoudí shodu s přijetím (jako potvrzení). Jen aktivní pole schématu:
 * skrytá odpověď (např. účel majetku po volbě osvobození, fakt jiného titulu) by nabídku zúžila podle něčeho, co se neuloží.
 */
const receiptFacts = computed(() => {
  const result: J6ReceiptCandidateFacts = {}
  const active = new Set(plainFacts.value.map(field => field.key))
  for (const key of ['claim_exemption', 'asset_purpose'] as const) {
    if (active.has(key) && (values.value[key] === 'true' || values.value[key] === 'false')) result[key] = values.value[key] === 'true'
  }
  // Přijetí s výsledkem testu mimo předmět daně nabídka bez uvedeného výsledku nevrátí (posoudí ho jako přičtené).
  if (regimeField.value && receiptRegime.value) result.receipt_regime = receiptRegime.value
  return result
})
/** Platba vlastníka jednotky bez titulu přípustného pro postavení konceptu: řádek nejde posoudit, uložení by server odmítl. */
const svjUnassessable = computed(() => kind.value === 'svj_owner' && !!props.schema && titles.value.length === 0)
/** Činnosti se ještě načítají: bez nich nejde poznat povinnost cenové skupiny, uložení počká (server ji kontroluje až v náhledu). */
const activitiesLoading = ref(true)
/**
 * Činnosti se nepodařilo načíst: bez nich nejde poznat, zda je skupina povinná, a uložení by uloženou skupinu tiše vypustilo
 * (činnost bez doložených skupin ji neposílá). Uložení proto počká na úspěšné načtení (tlačítko Zkusit znovu).
 */
const activitiesFailed = ref(false)
const receiptPending = computed(() => !!receiptField.value && receiptLine.value !== '' && receiptListing.value === 'pending')
/** Nabídku přijetí server odmítl nad zastaralými podklady: odkaz na přijetí nejde ověřit ani uložit, dokud se koncept neobnoví. */
const receiptStale = computed(() => !!receiptField.value && receiptLine.value !== '' && receiptListing.value === 'stale')
const canSave = computed(() => props.editable && !props.busy && !sourceLoading.value && !activitiesLoading.value && !activitiesFailed.value && !receiptPending.value && !receiptStale.value
  && !!row.value && !!props.schema && !svjUnassessable.value)
const heading = computed(() => {
  const current = view.value
  if (!current) return t('nonprofitTaxJ6.decisionEditor')
  return [current.entry?.document_no, current.entry?.description ?? current.row.account_code].filter(Boolean).join(' · ') || t('nonprofitTaxJ6.decisionEditor')
})
const subtitle = computed(() => {
  const current = row.value
  if (!current) return null
  return [dateLabel(locale.value, current.date), current.account_code, money(locale.value, current.amount_cents)].filter(Boolean).join(' · ')
})

function fieldLabel(key: string): string {
  return te('nonprofitTax.facts.' + key) ? t('nonprofitTax.facts.' + key) : te('nonprofitTaxJ6.factFields.' + key) ? t('nonprofitTaxJ6.factFields.' + key) : key
}
function valueLabel(field: J6DecisionFactField | { type: string }, key: string, value: string): string {
  if (field.type === 'boolean') return t(value === 'true' ? 'nonprofitTaxJ6.yes' : 'nonprofitTaxJ6.no')
  if (key === 'income_treatment') return te('nonprofitTaxJ6.incomeTreatments.' + value) ? t('nonprofitTaxJ6.incomeTreatments.' + value) : value
  if (key === 'final_regime') return regimeLabel(t, te, value)
  if (key === 'final_method') return methodLabel(t, te, value)
  return value
}
function options(field: J6DecisionFactField | J6DecisionTopField, key: string): string[] {
  const all = key === 'income_treatment' ? INCOME_TREATMENTS : key === 'final_regime' ? REGIMES : key === 'final_method' ? METHODS : []
  return allowedValues(field, all, values.value)
}

/** Formulář podle uloženého rozhodnutí (úprava) nebo prázdný (nové posouzení). */
function fill(payload: J6TaxDecision | null) {
  const { receipt, ...rest } = payload?.facts ?? {}
  const reference = receipt !== null && typeof receipt === 'object' ? receipt : null
  title.value = payload?.title ?? ''
  values.value = {
    ...factValues(rest, centsText),
    evidence: payload?.evidence ?? '',
    legal_basis: payload?.legal_basis ?? '',
    cohort: payload?.cohort ?? '',
    deductible_cents: Number.isSafeInteger(payload?.deductible_cents) ? centsText(payload!.deductible_cents!) : '',
    final_regime: payload?.final_regime ?? '',
    final_method: payload?.final_method ?? '',
  }
  receiptLine.value = reference?.line_id !== undefined ? String(reference.line_id) : ''
  receiptEvidence.value = reference?.treatment_evidence ?? ''
  receiptRegime.value = reference?.regime ?? ''
}
/** Zúčtování fondu z modulu fondů nese řádek přijetí samo; editor ho předvyplní a zamkne. */
function presetReceipt() {
  const release = row.value?.fund_release
  if (receiptLine.value === '' && release?.mode === 'capital') receiptLine.value = String(release.receipt_line_id)
}

let ticket = 0
/** Řádek podkladu mimo načtenou stránku: dočte ho filtr `source_id` (průchod snímku po dávkách). */
async function loadSource(id: string) {
  const current = ++ticket
  sourceLoading.value = true
  sourceMissing.value = false
  try {
    let after: string | null = null
    do {
      const page = await nonprofitTaxJ6Api.draftSource(props.supplierId, props.periodId, props.draft.id, after, 1, { source_id: id })
      if (current !== ticket) return
      const found = sourceViews(page).find(candidate => candidate.row.id === id)
      if (found) {
        view.value = found
        presetReceipt()
        return
      }
      // Stejný kurzor znovu by znamenal zacyklení; řádek pak považovat za nenalezený.
      after = page.after !== after ? page.after : null
    } while (after)
    sourceMissing.value = true
  } catch (value) { if (current === ticket) emit('failed', value) }
  finally { if (current === ticket) sourceLoading.value = false }
}
/** Uložené druhy činnosti s cenovými skupinami (stránky po 100, druhů má firma jednotky). */
async function loadActivities() {
  activitiesLoading.value = true
  activitiesFailed.value = false
  try {
    const rows: J6ActivityRow[] = []
    let after: string | null = null
    do {
      const page = await nonprofitTaxJ6Api.activities(props.supplierId, props.periodId, props.draft.id, after, 100)
      rows.push(...page.rows)
      after = page.after !== after ? page.after : null
    } while (after)
    activities.value = rows
  } catch (value) {
    activitiesFailed.value = true
    emit('failed', value)
  }
  finally { activitiesLoading.value = false }
}

function start() {
  ++ticket
  view.value = props.target.view
  sourceLoading.value = false
  sourceMissing.value = false
  problems.value = {}
  fill(props.target.payload)
  presetReceipt()
  presetTitle()
  presetFixedTop()
  if (!view.value) void loadSource(props.target.source_id)
}
watch(() => props.target, start)
onMounted(() => {
  start()
  void loadActivities()
})
// Jediný přípustný titul (SVJ podle podkladu řádku) se vyplní sám; i po naplnění formuláře uloženým rozhodnutím.
function presetTitle() {
  const list = titles.value
  if (list.length === 1 && title.value !== list[0]) title.value = list[0]!
}
watch(titles, presetTitle)
/**
 * Jediná přípustná hodnota konečného režimu nebo způsobu se doplní sama, i u otevřeného rozhodnutí s uloženou prázdnou
 * hodnotou. Hodnota, kterou po změně pole, na kterém závisí (`values_by`: režim podle volby osvobození daru, způsob podle
 * režimu), schéma nepřipouští, se vyprázdní, ať se neodešle skrytě.
 */
function presetFixedTop() {
  for (const [key, field] of [['final_regime', finalRegime.value], ['final_method', finalMethod.value]] as const) {
    if (!field) continue
    const list = options(field, key)
    if (list.length === 1) values.value[key] = list[0]!
    else if (values.value[key] && !list.includes(values.value[key]!)) values.value[key] = ''
  }
}
// Hlídá přípustné hodnoty, ne jednotlivá pole: `values_by` může záviset na kterémkoli faktu formuláře.
watch(() => [finalRegime.value, finalMethod.value].map((field, index) => field ? options(field, index ? 'final_method' : 'final_regime').join() : null).join('|'),
  presetFixedTop)
// Nově zobrazené pole začíná prázdnou volbou „Vyberte“, ne prázdným výběrem bez textu.
watch(facts, list => {
  for (const field of list) if (values.value[field.key] === undefined) values.value[field.key] = ''
}, { immediate: true })
// Výsledek, který schéma po změně odpovědí nenabízí, se vyprázdní, ať se neodešle skrytě.
watch(regimeOptions, list => { if (receiptRegime.value && !list.includes(receiptRegime.value)) receiptRegime.value = '' })
watch([title, values, receiptLine, receiptEvidence, receiptRegime], () => { problems.value = {} }, { deep: true })

/**
 * Klíč pole editoru, u kterého se ukáže chyba serveru (`error.field` je cesta v rozhodnutí řádku, např. `facts.receipt.regime`).
 * Jen pro tento řádek a pole, které editor právě zobrazuje; jinak null a chyba zůstane v obecném boxu.
 */
const serverFieldKey = computed<string | null>(() => {
  const target = props.errorField
  if (!target || !props.error || !fields.value) return null
  // Chyba bez řádku podkladu patří k celému posouzení (obecný box), ne k poli kteréhokoli otevřeného řádku.
  if (!target.source_id || target.source_id !== props.target.source_id) return null
  const path = target.field
  const shown: Record<string, boolean> = {
    title: true,
    evidence: true,
    receipt: !!receiptField.value,
    receipt_regime: giftRelease.value && !!regimeField.value,
    receipt_evidence: giftRelease.value && !!receiptField.value,
    deductible_cents: !!deductible.value,
    legal_basis: !!legalBasis.value,
    final_regime: !!finalRegime.value,
    final_method: !!finalMethod.value,
    cohort: !!cohortField.value && cohorts.value.length > 0,
  }
  for (const field of plainFacts.value) shown[field.key] = true
  const key = path === 'facts.receipt.regime' ? 'receipt_regime'
    : path === 'facts.receipt.treatment_evidence' ? 'receipt_evidence'
      : path === 'facts.receipt' || path === 'facts.receipt.line_id' ? 'receipt'
        : path.startsWith('facts.') ? path.slice('facts.'.length) : path
  return shown[key] ? key : null
})
/** Zastaralé podklady či pravidla nabídky přijetí vysvětluje výstraha u výběru přijetí (s obnovou konceptu); obecný box je neopakuje. */
const errorShownAtReceipt = computed(() => ['nonprofit_tax_draft_source_stale', 'nonprofit_tax_draft_rules_changed'].includes(props.errorCode ?? '') && !!receiptField.value
  && receiptListing.value === 'stale')
/** Hodnota pole editoru podle klíče (pro porovnání s hodnotou, ke které server chybu vrátil). */
function fieldValue(key: string): string {
  if (key === 'title') return title.value
  if (key === 'receipt') return receiptLine.value
  if (key === 'receipt_regime') return receiptRegime.value
  if (key === 'receipt_evidence') return receiptEvidence.value
  return String(values.value[key] ?? '')
}
/**
 * Hodnota pole, ke které patří chyba serveru: zachytí se po naplnění formuláře (uložené rozhodnutí i předvyplnění),
 * ne při změně programem. Chyba u pole zmizí, až uživatel hodnotu tohoto pole změní; otevření editoru ji neskryje.
 */
const serverFieldValue = ref<string | null>(null)
/**
 * Uživatel pole s chybou serveru změnil, nebo pole změnou jiné odpovědi zmizelo: chyba zůstane skrytá i po návratu
 * hodnoty nebo pole, až do nové chyby nebo řádku (ani obecný box ji neopakuje).
 */
const serverFieldDismissed = ref(false)
async function captureServerField() {
  await nextTick()
  serverFieldDismissed.value = false
  serverFieldValue.value = serverFieldKey.value ? fieldValue(serverFieldKey.value) : null
}
watch([() => props.error, () => props.errorField, () => props.target], () => { void captureServerField() }, { immediate: true })
// Dokončené uložení z editoru: chyba serveru patří k nové hodnotě pole, i když je stejná jako minule (týž objekt chyby).
let savedHere = false
watch(() => props.busy, (busy, was) => {
  if (!was || busy || !savedHere) return
  savedHere = false
  void captureServerField()
})
// Pole s chybou existuje až s druhem řádku (dočtený řádek): jeho hodnotu zachytí první objevení pole po předvyplnění.
watch(serverFieldKey, async key => {
  if (!key || serverFieldValue.value !== null || serverFieldDismissed.value) return
  await nextTick()
  if (serverFieldKey.value && serverFieldValue.value === null && !serverFieldDismissed.value) serverFieldValue.value = fieldValue(serverFieldKey.value)
})
watch(() => serverFieldKey.value ? fieldValue(serverFieldKey.value) : null, value => {
  if (serverFieldValue.value !== null && value !== serverFieldValue.value) serverFieldDismissed.value = true
})
/** Chyba serveru zobrazená u pole (jinak v obecném boxu, nebo už opravená úpravou pole). */
const serverFieldShown = computed(() => !!serverFieldKey.value && serverFieldValue.value !== null && !serverFieldDismissed.value)
/** Hláška u pole: vlastní kontrola editoru, jinak chyba serveru přiřazená k poli, dokud uživatel pole nezmění. */
function problem(key: string): string {
  return problems.value[key] || (serverFieldShown.value && serverFieldKey.value === key ? props.error : '')
}

function save() {
  if (!canSave.value) return
  const found: Record<string, string> = {}
  if (!title.value) found.title = t('nonprofitTaxJ6.decisionNeedsTitle')
  // Prázdná uznatelná část má vlastní hlášku: nulovou je třeba zadat výslovně jako 0.
  for (const key of missingRequired(fields.value, values.value, row.value)) {
    // Zákonem vyloučený náklad má uznatelnou část pevně nulovou, i když ji titul jinak vyžaduje vyplnit.
    if (key === 'deductible_cents' && deductibleFixedZero.value) continue
    found[key] =t(key === 'deductible_cents' ? 'nonprofitTaxJ6.deductibleRequired' : 'nonprofitTaxJ6.fieldRequired')
  }
  const receipt = receiptField.value
  if (receipt?.required && !receiptLine.value) found.receipt = t('nonprofitTaxJ6.fieldRequired')
  // Řádek přijetí, který nabídka neuvádí, potvrzení odmítne a nejde u něj poznat, zda dar potřebuje doložení: uložit jiný.
  // Zamčený řádek z modulu fondů uživatel změnit nemůže, ten posoudí server.
  else if (receipt && receiptLine.value && receiptListing.value === 'unlisted' && !receiptLocked.value) found.receipt = t('nonprofitTaxJ6.receiptUnlisted')
  if (regimeField.value?.required && !receiptRegime.value) found.receipt_regime = t('nonprofitTaxJ6.fieldRequired')
  if (giftRelease.value && receiptLine.value && receiptNeedsEvidence.value && !receiptEvidence.value.trim()) found.receipt_evidence = t('nonprofitTaxJ6.fieldRequired')
  if (cohortRequired.value && !declaredCohorts.value.includes(values.value.cohort ?? '')) found.cohort = t('nonprofitTaxJ6.fieldRequired')
  const payload: J6TaxDecision = { title: title.value, evidence: (values.value.evidence ?? '').trim() }
  // Konečný režim a způsob jen u pole, které schéma nabízí, a jen vyplněný: prázdný řetězec by server četl jako uvedenou hodnotu.
  if (finalRegime.value && values.value.final_regime) payload.final_regime = values.value.final_regime as J6TaxDecision['final_regime']
  if (finalMethod.value && values.value.final_method) payload.final_method = values.value.final_method as J6TaxDecision['final_method']
  if (legalBasis.value && values.value.legal_basis?.trim()) payload.legal_basis = values.value.legal_basis.trim()
  // Činnost bez doložených skupin skupinu neuvádí (pravidla by ji odmítla), i když ji starší rozhodnutí neslo.
  if (cohortField.value && values.value.cohort && (!cohortField.value.required_when_declared || declaredCohorts.value.length > 0)) payload.cohort = values.value.cohort
  if (deductible.value) {
    if (deductibleFixedZero.value) payload.deductible_cents = 0
    else if (values.value.deductible_cents?.trim()) {
      try {
        const cents = parseCents(values.value.deductible_cents)
        const amount = row.value?.amount_cents
        if (amount !== undefined && (Math.abs(cents) > Math.abs(amount) || cents * Math.sign(amount) < 0)) found.deductible_cents = t('nonprofitTaxJ6.deductibleRange')
        else payload.deductible_cents = cents
      } catch { found.deductible_cents = t('nonprofitTaxJ6.deductibleInvalid') }
    }
  }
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
  if (Object.keys(found).length) return
  // Odkaz na řádek fondu nese každé zúčtování fondu a úbytek fondu; doložení roku přijetí a výsledek testu jen dar.
  if (receipt && (receiptLine.value || (giftRelease.value && receiptEvidence.value.trim()))) {
    payload.facts!.receipt = {
      ...(receiptLine.value ? { line_id: Number(receiptLine.value) } : {}),
      ...(giftRelease.value && receiptEvidence.value.trim() ? { treatment_evidence: receiptEvidence.value.trim() } : {}),
      ...(regimeField.value && receiptRegime.value ? { regime: receiptRegime.value } : {}),
    }
  }
  const body = { expected_revision: props.draft.revision_no, upserts: [{ source_id: props.target.source_id, payload }], deletes: [] }
  savedHere = true
  emit('busy', true)
  nonprofitTaxJ6Api.patchDecisions(props.supplierId, props.periodId, props.draft.id, body)
    // Zaneprázdnění uvolnit dřív než `saved`: plocha po uložení editor zavře a emit odpojené komponenty se ztratí,
    // plocha by pak zůstala zaneprázdněná (zakázaný náhled i další akce).
    .then(envelope => { emit('busy', false); emit('saved', envelope) }, value => { emit('busy', false); emit('failed', value) })
}
</script>

<template>
  <Drawer :title="heading" :subtitle="subtitle" width-class="max-w-2xl" @close="emit('close')">
    <div class="space-y-4" data-test="decision-editor">
      <p v-if="sourceLoading" data-test="decision-source-loading" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.loading') }}</p>
      <p v-else-if="sourceMissing" data-test="decision-source-missing" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">{{ t('nonprofitTaxJ6.decisionSourceMissing') }}</p>
      <p v-else-if="!schema" data-test="decision-schema-missing" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">{{ t('nonprofitTaxJ6.decisionNeedsProfile') }}</p>
      <p v-else-if="row && svjUnassessable" data-test="decision-svj-unassessable" class="rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">{{ t('nonprofitTaxJ6.decisionSvjUnassessable') }}</p>
      <div v-if="activitiesFailed" data-test="decision-activities-failed" class="flex flex-wrap items-center gap-2 rounded-lg border border-warning-300 bg-warning-50 p-3 text-sm text-warning-800">
        <span class="min-w-0 flex-1">{{ t('nonprofitTaxJ6.decisionActivitiesFailed') }}</span>
        <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="decision-activities-retry" :disabled="activitiesLoading" @click="loadActivities">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.cycle" /></svg>{{ t('nonprofitTaxJ6.tryAgain') }}
        </button>
      </div>
      <template v-if="row && schema && !svjUnassessable">
        <label :class="formLabel"><span>{{ t('nonprofitTaxJ6.titleField') }}<RequiredMark /></span>
          <select v-model="title" data-test="decision-title" :class="formInput" class="mt-1" :disabled="!editable || titles.length === 1"
            :aria-invalid="problem('title') ? 'true' : undefined">
            <option value="">{{ t('nonprofitTaxJ6.choose') }}</option>
            <option v-for="code in titles" :key="code" :value="code">{{ titleLabel(t, te, code) }}</option>
          </select>
          <FieldNote :error="problem('title')" />
        </label>
        <p v-if="kind === 'fund_decrease'" data-test="fund-decrease-hint" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.fundDecreaseHint') }}</p>
        <p v-else-if="kind === 'receipt'" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.fundReceiptHint') }}</p>
        <p v-else-if="kind === 'fund_release'" data-test="receipt-hint" class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.receiptHint') }}</p>

        <template v-if="fields">
          <div v-for="field in plainFacts" :key="field.key">
            <label :class="formLabel"><span>{{ fieldLabel(field.key) }}<RequiredMark v-if="field.required" /></span>
              <select v-if="field.type === 'boolean' || field.type === 'enum'" v-model="values[field.key]" :data-test="'fact-' + field.key" :class="formInput" class="mt-1"
                :disabled="!editable" :aria-invalid="problem(field.key) ? 'true' : undefined">
                <option value="">{{ t('nonprofitTaxJ6.choose') }}</option>
                <option v-for="value in options(field, field.key)" :key="value" :value="value">{{ valueLabel(field, field.key, value) }}</option>
              </select>
              <textarea v-else-if="field.type === 'text'" v-model="values[field.key]" :data-test="'fact-' + field.key" rows="2" maxlength="2000" :class="formTextarea" class="mt-1"
                :disabled="!editable" :aria-invalid="problem(field.key) ? 'true' : undefined" />
              <input v-else v-model="values[field.key]" :data-test="'fact-' + field.key" inputmode="decimal" :class="formInput" class="mt-1"
                :disabled="!editable" :aria-invalid="problem(field.key) ? 'true' : undefined" />
              <FieldNote :error="problem(field.key)" />
            </label>
          </div>

          <div v-if="receiptField" class="space-y-3">
            <J6ReceiptPicker v-model="receiptLine" :supplier-id="supplierId" :period-id="periodId" :draft-id="draft.id" :source-id="target.source_id"
              :draft-revision="draft.revision_no" :title="title" :facts="receiptFacts" @update:needs-evidence="value => { receiptNeedsEvidence = value }"
              @update:listing="value => { receiptListing = value }" :source-check="receiptSourceCheck"
              :label="t(title === 'gift' || kind === 'fund_decrease' ? 'nonprofitTaxJ6.receiptLine' : 'nonprofitTaxJ6.fundLine')"
              :locked="receiptLocked"
              :can-restore="canRestore" :disabled="!editable" @failed="value => emit('failed', value)" @restore="emit('restore')" />
            <FieldNote :error="problem('receipt')" />
            <template v-if="giftRelease">
              <label v-if="regimeField" :class="formLabel"><span>{{ t(reversal ? 'nonprofitTaxJ6.reversedReleaseRegime' : 'nonprofitTaxJ6.receiptRegime') }}<RequiredMark v-if="reversal" /></span>
                <select v-model="receiptRegime" data-test="receipt-regime" :class="formInput" class="mt-1" :disabled="!editable"
                  :aria-invalid="problem('receipt_regime') ? 'true' : undefined">
                  <option value="" :disabled="reversal">{{ t(reversal ? 'nonprofitTaxJ6.choose' : 'nonprofitTaxJ6.receiptRegimeUnstated') }}</option>
                  <option v-for="value in regimeOptions" :key="value" :value="value">{{ t(value === 'out_of_scope' ? 'nonprofitTaxJ6.receiptRegimeOutOfScope'
                    : reversal ? 'nonprofitTaxJ6.reversedReleaseRegimeSubject' : 'nonprofitTaxJ6.receiptRegimeSubject') }}</option>
                </select>
                <FieldNote :error="problem('receipt_regime')" />
              </label>
              <label :class="formLabel"><span>{{ t('nonprofitTaxJ6.receiptTreatmentEvidence') }}<RequiredMark v-if="receiptLine && receiptNeedsEvidence" /></span>
                <textarea v-model="receiptEvidence" rows="2" maxlength="2000" data-test="receipt-evidence" :class="formTextarea" class="mt-1" :disabled="!editable"
                  :aria-invalid="problem('receipt_evidence') ? 'true' : undefined" />
                <FieldNote :error="problem('receipt_evidence')" />
              </label>
            </template>
          </div>

          <label v-if="deductible" :class="formLabel"><span>{{ t('nonprofitTaxJ6.deductibleBeforeFunding') }}<RequiredMark v-if="!deductibleFixedZero" /></span>
            <input :value="deductibleFixedZero ? '0.00' : values.deductible_cents" data-test="decision-deductible" inputmode="decimal" :class="formInput" class="mt-1"
              :readonly="deductibleFixedZero || !editable" :aria-invalid="problem('deductible_cents') ? 'true' : undefined"
              @input="values.deductible_cents = ($event.target as HTMLInputElement).value" />
            <FieldNote :error="problem('deductible_cents')" />
          </label>
          <label v-if="legalBasis" :class="formLabel"><span>{{ t('nonprofitTaxJ6.legalBasis') }}<RequiredMark v-if="legalBasis.required" /></span>
            <input v-model="values.legal_basis" data-test="decision-legal-basis" maxlength="2000" :class="formInput" class="mt-1" :disabled="!editable"
              :placeholder="t('nonprofitTaxJ6.legalBasisPlaceholder')" :aria-invalid="problem('legal_basis') ? 'true' : undefined" />
            <FieldNote :error="problem('legal_basis')" />
          </label>
          <div v-if="finalRegime || finalMethod" class="grid gap-3 md:grid-cols-2">
            <label v-for="[key, field] in ([['final_regime', finalRegime], ['final_method', finalMethod]] as const).filter(([, item]) => item)" :key="key" :class="formLabel">
              <span>{{ t(key === 'final_regime' ? 'nonprofitTaxJ6.regime' : 'nonprofitTaxJ6.finalMethod') }}<RequiredMark v-if="field!.required" /></span>
              <select v-model="values[key]" :data-test="'decision-' + key" :class="formInput" class="mt-1" :disabled="!editable || options(field!, key).length === 1"
                :aria-invalid="problem(key) ? 'true' : undefined">
                <option value="">{{ t('nonprofitTaxJ6.choose') }}</option>
                <option v-for="value in options(field!, key)" :key="value" :value="value">{{ valueLabel(field!, key, value) }}</option>
              </select>
              <FieldNote :error="problem(key)" />
            </label>
          </div>
          <label v-if="cohortField && cohorts.length" :class="formLabel"><span>{{ t('nonprofitTaxJ6.cohort') }}<RequiredMark v-if="cohortRequired" /></span>
            <select v-model="values.cohort" data-test="decision-cohort" :class="formInput" class="mt-1" :disabled="!editable"
              :aria-invalid="problem('cohort') ? 'true' : undefined">
              <option value="">{{ t(cohortRequired ? 'nonprofitTaxJ6.choose' : 'nonprofitTaxJ6.cohortNone') }}</option>
              <option v-for="key in cohorts" :key="key" :value="key">{{ key }}</option>
            </select>
            <FieldNote :error="problem('cohort')" />
          </label>
          <label :class="formLabel"><span>{{ t('nonprofitTaxJ6.evidence') }}<RequiredMark /></span>
            <textarea v-model="values.evidence" data-test="decision-evidence" rows="3" maxlength="2000" :class="formTextarea" class="mt-1" :disabled="!editable"
              :placeholder="t('nonprofitTaxJ6.evidencePlaceholder')" :aria-invalid="problem('evidence') ? 'true' : undefined" :aria-describedby="fieldId" />
            <FieldNote :error="problem('evidence')" />
          </label>
          <p :id="fieldId" class="text-xs text-neutral-500">{{ t('nonprofitTaxJ6.evidenceHint') }}</p>
        </template>
      </template>
      <p v-if="target.payload && sourceMissing && receiptLine" data-test="receipt-line-stored" class="text-sm text-neutral-800">
        {{ t('nonprofitTaxJ6.receiptLine') }}: {{ journalLineLabel(t, locale, 'line:' + receiptLine, null) }}
      </p>
      <p v-if="error && !serverFieldKey && !serverFieldDismissed && !errorShownAtReceipt" role="alert" data-test="decision-error" class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
    </div>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" @click="emit('close')">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxJ6.close') }}
        </button>
        <button type="button" class="whitespace-nowrap" :class="btnFilled('success')" :disabled="!canSave" data-test="decision-save" @click="save">
          <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.save') }}
        </button>
      </div>
    </template>
  </Drawer>
</template>
