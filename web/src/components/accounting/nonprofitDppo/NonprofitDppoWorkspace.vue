<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import DateInput from '@/components/ui/DateInput.vue'
import { formDateInput as dateInput, formInput as input, formLabel, formTextarea as textarea } from '@/components/ui/formStyles'
import { apiErrorCode } from '@/api/errors'
import InvalidReturnInputs from '@/components/tax/InvalidReturnInputs.vue'
import NonprofitDppoReductionEditor from './NonprofitDppoReductionEditor.vue'
import { nonprofitDppoApi as api } from '@/api/nonprofitDppo'
import { PENDING_RESULT_CODE, resultDecisionLink } from '@/utils/resultDecisionLink'
import { useReturnRefresh } from '@/composables/useReturnRefresh'
import type { AccountingPeriod } from '@/api/accounting'
import type { RouteLocationRaw } from 'vue-router'
import type { AcceptanceState, LegalConfirm, LegalKind, LegalOverview, NonprofitDppoState, NonprofitOperationKey, ReadinessStepKey, SavingConfirm, SavingEvent, SavingOverview, SavingPlan, SavingReverseConfirm, SavingSource, SavingUseInput } from '@/api/nonprofitDppoTypes'
const props = defineProps<{ supplier: number; canManage: boolean; canEditReturn?: boolean; initialPeriod?: number; initialYear?: number }>()
const emit = defineEmits<{ period: [id: number] }>()
const { t, locale } = useI18n()
const periods = ref<AccountingPeriod[]>([]), period = ref(0), legal = ref<LegalOverview | null>(null), savings = ref<SavingOverview | null>(null), native = ref<NonprofitDppoState | null>(null)
const acceptance = ref<AcceptanceState | null>(null)
const busy = ref(false), error = ref(''), notice = ref(''), uncertain = ref(false), acknowledged = ref(false), mode = ref<'profile' | 'use' | 'reverse'>('profile')
const kind = ref<LegalKind | ''>(''), entity = ref(''), nonbusiness = ref(false), legalBasis = ref(''), evidence = ref(''), reason = ref('')
const sourceId = ref(0), costId = ref(0), purpose = ref(''), amount = ref(''), eventId = ref(0), useEvidence = ref(''), reverseReason = ref(''), plan = ref<SavingPlan | null>(null)
const activityConfirmed = ref(false), activityReason = ref('')
const acceptanceConfirmed = ref(false), acceptanceReference = ref(''), acceptanceReason = ref('')
type Pending = { kind: 'profile'; supplier: number; period: number; body: LegalConfirm } | { kind: 'use'; supplier: number; source: number; body: SavingConfirm } | { kind: 'reverse'; supplier: number; source: number; event: number; body: SavingReverseConfirm }
const pending = ref<Pending | null>(null)

let alive = true, generation = 0, revision = 0
const selectedPeriod = computed(() => periods.value.find(p => p.id === period.value))
// Opakovaný proklik z daňového posouzení jiného období u už otevřené obrazovky přepne období. Proklik během rozpracované
// nebo nejisté operace (výběr je pak vypnutý) počká a přepne až po ní; vybrané období se zrcadlí do adresy (emit period),
// takže proklik na období, ze kterého uživatel ručně odešel, změnu adresy vyvolá.
let pendingLink = 0
/** Rok z odkazu, ke kterému období není: plocha ukazuje jiné období a musí to říct. Tlačítko obnovení na období roku přepne, jakmile přibude. */
const unresolvedYear = ref(0)
/** Vlastní výběr, který se teprve vrátí v adrese; bez něj by nešel odlišit od odkazu na stejné období. */
let echo = 0
function report(value: number) {
  if (value !== props.initialPeriod || props.initialYear) echo = value
  emit('period', value)
}
const missingYear = computed(() => period.value && !periods.value.some(p => p.fiscal_year === unresolvedYear.value) ? unresolvedYear.value : 0)
function followLink(next: number | undefined) {
  if (!next || !periods.value.some(p => p.id === next)) return
  if (locked.value) { pendingLink = next; return }
  pendingLink = 0
  if (next !== period.value) { unresolvedYear.value = 0; period.value = next }
  else if (next !== props.initialPeriod) report(next)
}
/** Období z adresy: přednost má období, jinak období účetního roku. */
function linkedPeriod(list: AccountingPeriod[]): number | undefined {
  return (list.find(p => p.id === props.initialPeriod) ?? list.find(p => p.fiscal_year === props.initialYear))?.id
}
watch(() => [props.initialPeriod, props.initialYear], () => {
  const next = linkedPeriod(periods.value)
  // Poslední odkaz platí: rok bez období upozornění zapne, odkaz na existující období ho zruší. Ozvěna vlastního výběru ho nemění.
  const own = !props.initialYear && props.initialPeriod === echo
  echo = 0
  if (props.initialYear) { unresolvedYear.value = next ? 0 : props.initialYear; if (!next) pendingLink = 0 }
  else if (next && !own) unresolvedYear.value = 0
  followLink(next)
})
const source = computed(() => savings.value?.sources.find(s => s.source.id === sourceId.value))
const cost = computed(() => source.value?.eligible_costs.find(c => c.cost_line_id === costId.value))
// Úspora se použije nebo dodaní v období, které začíná dnem po konci období snížení (i zkráceném).
const nextPeriodMissing = computed(() => {
  if (!selectedPeriod.value) return false
  const start = new Date(`${selectedPeriod.value.ends_on}T00:00:00Z`)
  start.setUTCDate(start.getUTCDate() + 1)
  return !periods.value.some(p => p.starts_on === start.toISOString().slice(0, 10))
})
const reversible = computed(() => source.value?.events.filter(e => e.operation === 'use' && !source.value?.events.some(r => r.operation === 'reverse_use' && r.original_id === e.id)) || [])
const profileWritable = computed(() => props.canManage && legal.value?.capabilities.can_confirm === true)
const savingsWritable = computed(() => props.canManage && savings.value?.capabilities.can_confirm === true)
const locked = computed(() => busy.value || uncertain.value)
watch(locked, value => { if (!value && pendingLink) followLink(pendingLink) })
type Capabilities = LegalOverview['capabilities']
const operationKeys: NonprofitOperationKey[] = ['compute', 'finalize', 'export_xml', 'submit']
function canLoadNative(c: Capabilities) { return c.native_dppo === true && (c.calculation_ready ?? c.filing_ready) === true && c.operations?.compute?.allowed !== false }
function canFinalize(c: Capabilities) { return c.operations?.finalize ? c.operations.finalize.allowed === true : true }
function money(cents: string | number) { return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(Number(cents) / 100) }
function kc(value: number) { return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'CZK' }).format(value) }
function dateLabel(iso: string) { return new Intl.DateTimeFormat(locale.value, { timeZone: 'UTC' }).format(new Date(`${iso}T00:00:00Z`)) }
function cents(value: string): string | null { const m = /^(\d+)(?:[,.](\d{1,2}))?$/.exec(value.trim()); if (!m) return null; const n = BigInt(m[1]!) * 100n + BigInt((m[2] || '').padEnd(2, '0')); return n > 0n ? String(n) : null }
function message(e: unknown) { const r = (e as { response?: { status?: number; data?: { error?: { message?: string } } } }).response; return r?.data?.error?.message || (r?.status === 409 ? t('nonprofitDppo.stale') : t('nonprofitDppo.error')) }
function resetReview() { revision++; if (uncertain.value) return; pending.value = null; plan.value = null; acknowledged.value = false }
watch([kind, entity, nonbusiness, legalBasis, evidence, reason, sourceId, costId, purpose, amount, eventId, useEvidence, activityConfirmed, activityReason, reverseReason, mode], resetReview, { flush: 'sync' })
watch(sourceId, () => { costId.value = 0; eventId.value = 0; purpose.value = ''; amount.value = '' })
watch(costId, () => { purpose.value = ''; activityConfirmed.value = false; activityReason.value = '' })
onBeforeUnmount(() => { alive = false; generation++ })
function current(ticket: number, supplier: number) { return alive && ticket === generation && supplier === props.supplier }
async function loadNativeIfReady(ticket: number, supplier: number) {
 if (!legal.value || !canLoadNative(legal.value.capabilities)) return
 const result = await api.native(supplier, legal.value.period.fiscal_year)
 if (current(ticket, supplier)) native.value = result
}
async function loadProfile() {
 const supplier = props.supplier, selected = period.value, ticket = ++generation; legal.value = null; native.value = null; resetReview()
 acceptance.value = null; acceptanceConfirmed.value = false; acceptanceReference.value = ''; acceptanceReason.value = ''
 if (!selected) return
 busy.value = true; error.value = ''
 try { const data = await api.profile(supplier, selected); if (!current(ticket, supplier)) return; legal.value = data; kind.value = data.latest?.profile.kind || ''; entity.value = data.latest?.profile.entity_type || ''; nonbusiness.value = data.latest?.profile.main_activity_nonbusiness || false; legalBasis.value = data.latest?.profile.legal_basis || ''; evidence.value = data.latest?.profile.evidence || ''; reason.value = ''
  const accepted = await api.acceptance(supplier, data.capabilities.form_manifest?.form_code)
  if (!current(ticket, supplier)) return
  acceptance.value = accepted ?? null
  await loadNativeIfReady(ticket, supplier)
 } catch (e) { if (current(ticket, supplier)) error.value = message(e) } finally { if (current(ticket, supplier)) busy.value = false }
}
// Odstranění neplatného uloženého vstupu přiznání po potvrzení uživatelem.
async function removeInvalidInput(removal: Record<string, unknown>) {
 if (!native.value || locked.value) return
 const supplier = props.supplier, ticket = ++generation, current504 = native.value; busy.value = true; error.value = ''
 try { const saved = await api.saveInputs(supplier, current504.return.year, current504.return.row_version, removal); if (current(ticket, supplier)) native.value = saved }
 catch (e) {
  if (!current(ticket, supplier)) return
  error.value = message(e)
  // Přiznání mezitím změněné jinde: bez nového načtení by opakování skončilo na staré revizi znovu.
  if (apiErrorCode(e) === 'version_conflict') {
   try { const fresh = await api.native(supplier, current504.return.year); if (current(ticket, supplier)) native.value = fresh } catch { /* platí původní chyba */ }
  }
 } finally { if (current(ticket, supplier)) busy.value = false }
}
async function checkReadiness() {
 if (!legal.value || locked.value) return
 const supplier = props.supplier, ticket = ++generation; busy.value = true; error.value = ''; native.value = null
 // Předchozí výsledek kontroly zahodit hned: neúspěšná nová kontrola nesmí nechat staré „v pořádku“.
 legal.value = { ...legal.value, capabilities: { ...legal.value.capabilities, readiness_checked: false, calculation_ready: false, filing_ready: false, readiness_steps: [], preparation_findings: [] } }
 try {
  const data = await api.readiness(supplier, legal.value.period.id)
  if (!current(ticket, supplier) || !legal.value) return
  legal.value = { ...legal.value, capabilities: data.capabilities }
  const accepted = await api.acceptance(supplier, data.capabilities.form_manifest?.form_code)
  if (!current(ticket, supplier)) return
  acceptance.value = accepted ?? null
  await loadNativeIfReady(ticket, supplier)
 } catch (e) { if (current(ticket, supplier)) error.value = message(e) } finally { if (current(ticket, supplier)) busy.value = false }
}
async function reload(followYear = false) {
 if (uncertain.value) return
 const supplier = props.supplier, ticket = ++generation; busy.value = true; error.value = ''; legal.value = null; native.value = null; savings.value = null; resetReview()
 try { const [available, overview] = await Promise.all([api.periods(supplier), api.savings(supplier)]); if (!current(ticket, supplier)) return; periods.value = available; if (!period.value) unresolvedYear.value = linkedPeriod(available) ? 0 : props.initialYear ?? 0; savings.value = overview; const next = (followYear && available.find(p => p.fiscal_year === unresolvedYear.value)?.id) || (available.some(p => p.id === period.value) ? period.value : 0) || linkedPeriod(available) || available[0]?.id || 0; if (period.value === next) await loadProfile(); else period.value = next }
 catch (e) { if (current(ticket, supplier)) error.value = message(e) } finally { if (current(ticket, supplier)) busy.value = false }
}
/** Podklady blokované úspory se opravují na jiné stránce: po návratu se znovu načtou jen úspory, rozepsané formuláře zůstanou. */
async function refreshBlockedSavings() {
 if (locked.value || pending.value || !savings.value?.sources.some(s => !s.void && !s.eligibility.ready)) return
 const supplier = props.supplier, ticket = generation
 try { const overview = await api.savings(supplier); if (current(ticket, supplier) && !pending.value) savings.value = overview } catch { /* zůstává poslední načtený stav */ }
}
useReturnRefresh(() => { void refreshBlockedSavings() })
watch(period, value => { if (value) report(value); void loadProfile() })
watch(() => props.supplier, () => { generation++; uncertain.value = false; pending.value = null; period.value = 0; periods.value = []; sourceId.value = 0; legal.value = null; savings.value = null; native.value = null; acceptance.value = null; void reload() }, { immediate: true })
function profileReview() {
 if (!profileWritable.value || locked.value || !kind.value || !legal.value?.kinds.includes(kind.value) || !legal.value.entity_types.includes(entity.value) || !legalBasis.value.trim() || !evidence.value.trim() || !reason.value.trim()) return
 mode.value = 'profile'; pending.value = { kind: 'profile', supplier: props.supplier, period: period.value, body: { expected_revision: legal.value.latest?.revision_no || 0, profile: { kind: kind.value, entity_type: entity.value, main_activity_nonbusiness: nonbusiness.value, legal_basis: legalBasis.value.trim(), evidence: evidence.value.trim() }, reason: reason.value.trim(), idempotency_key: crypto.randomUUID() } }; acknowledged.value = false
}
async function reviewSaving(reverse = false) {
 const selected = source.value, amountCents = cents(amount.value)
 if (!selected || !savingsWritable.value || locked.value || (!reverse && (selected.void || !selected.eligibility.ready || !cost.value || !cost.value.allowed_purposes.includes(purpose.value) || !amountCents || !useEvidence.value.trim() || (cost.value.requires_nonbusiness_confirmation && (!activityConfirmed.value || !activityReason.value.trim())))) || (reverse && (!reversible.value.some(e => e.id === eventId.value) || !reverseReason.value.trim()))) return
 mode.value = reverse ? 'reverse' : 'use'; const supplier = props.supplier, ticket = ++generation, edit = revision; busy.value = true; error.value = ''; pending.value = null; acknowledged.value = false
 const use: SavingUseInput = { cost_line_id: costId.value, amount_cents: amountCents || '0', purpose: purpose.value, evidence: useEvidence.value.trim(), ...(cost.value?.requires_nonbusiness_confirmation ? { nonbusiness_confirmed: true as const, nonbusiness_reason: activityReason.value.trim() } : {}) }, why = reverseReason.value.trim(), selectedEvent = eventId.value
 try { const preview = reverse ? await api.previewReverse(supplier, selected.source.id, selectedEvent, why) : await api.previewUse(supplier, selected.source.id, use); if (!current(ticket, supplier) || edit !== revision) return; if (preview.source_id !== selected.source.id || preview.head_hash !== selected.head_hash || preview.operation !== (reverse ? 'reverse_use' : 'use') || (!reverse && (preview.cost_line_id !== use.cost_line_id || preview.amount_cents !== use.amount_cents || preview.period_id !== cost.value?.period_id))) throw new Error('preview_changed'); plan.value = preview
  pending.value = reverse ? { kind: 'reverse', supplier, source: selected.source.id, event: selectedEvent, body: { reason: why, preview_hash: preview.preview_hash, expected_head_hash: preview.head_hash, idempotency_key: crypto.randomUUID() } } : { kind: 'use', supplier, source: selected.source.id, body: { input: use, preview_hash: preview.preview_hash, expected_head_hash: preview.head_hash, idempotency_key: crypto.randomUUID() } }
 } catch (e) { if (current(ticket, supplier)) error.value = message(e) } finally { if (current(ticket, supplier)) busy.value = false }
}
async function confirm() {
 const request = pending.value; if (!request || busy.value || !props.canManage || (!uncertain.value && !acknowledged.value) || request.supplier !== props.supplier || (request.kind === 'profile' ? !profileWritable.value : !savingsWritable.value)) return
 const supplier = props.supplier, ticket = ++generation; busy.value = true; error.value = ''
 try { if (request.kind === 'profile') await api.confirmProfile(request.supplier, request.period, request.body); else if (request.kind === 'use') await api.confirmUse(request.supplier, request.source, request.body); else await api.confirmReverse(request.supplier, request.source, request.event, request.body); if (!current(ticket, supplier)) return; uncertain.value = false; pending.value = null; notice.value = t('nonprofitDppo.saved'); busy.value = false; await reload() }
 catch (e) { if (!current(ticket, supplier)) return; const status = (e as { response?: { status?: number } }).response?.status; uncertain.value = !status || status >= 500; error.value = uncertain.value ? t('nonprofitDppo.uncertain') : message(e); if (!uncertain.value) { pending.value = null; plan.value = null; acknowledged.value = false } }
 finally { if (current(ticket, supplier)) busy.value = false }
}
async function changeAcceptance(operation: 'accept' | 'revoke') {
 const state = acceptance.value
 if (!state?.can_change || locked.value || !acceptanceConfirmed.value || !acceptanceReason.value.trim() || (operation === 'accept' && !acceptanceReference.value.trim())) return
 const supplier = props.supplier, ticket = ++generation; busy.value = true; error.value = ''
 try {
  const next = await api.changeAcceptance(supplier, operation, { form_code: state.binding?.form_code, confirmed: acceptanceConfirmed.value, verification_reference: acceptanceReference.value.trim(),
   reason: acceptanceReason.value.trim(), idempotency_key: crypto.randomUUID(), expected_head_id: state.head?.id ?? null })
  if (!current(ticket, supplier)) return
  acceptance.value = next; acceptanceConfirmed.value = false; acceptanceReference.value = ''; acceptanceReason.value = ''; notice.value = t('nonprofitDppo.saved')
  busy.value = false; await loadProfile()
 } catch (e) { if (current(ticket, supplier)) error.value = message(e) } finally { if (current(ticket, supplier)) busy.value = false }
}
const actions = computed<ActionItem[]>(() => [{ key: 'refresh', label: t('nonprofitDppo.refresh'), icon: 'cycle', variant: 'neutral', tier: 'secondary', disabled: locked.value, run: () => reload(true) }])
const confirmActions = computed<ActionItem[]>(() => [{ key: 'confirm', label: t(uncertain.value ? 'nonprofitDppo.retry' : 'nonprofitDppo.confirm'), icon: 'check', variant: 'success', tier: 'primary', show: Boolean(pending.value), disabled: busy.value || (!uncertain.value && !acknowledged.value) || !props.canManage, run: confirm }])
const profileActions = computed<ActionItem[]>(() => [
 { key: 'review-profile', label: t('nonprofitDppo.reviewProfile'), icon: 'eye', variant: 'primary', tier: 'primary', disabled: locked.value || !profileWritable.value, run: profileReview },
 { key: 'check-readiness', label: t('nonprofitDppo.checkReadiness'), icon: 'search', variant: 'neutral', tier: 'secondary', disabled: locked.value || !legal.value, run: checkReadiness },
])
const savingActions = computed<ActionItem[]>(() => [{ key: 'preview-use', label: t('nonprofitDppo.previewUse'), icon: 'eye', variant: 'primary', tier: 'primary', disabled: locked.value || !savingsWritable.value || !source.value?.eligibility.ready || source.value?.void, run: () => reviewSaving() }, { key: 'preview-reverse', label: t('nonprofitDppo.previewReverse'), icon: 'uturn', variant: 'danger', tier: 'secondary', disabled: locked.value || !savingsWritable.value || !eventId.value, run: () => reviewSaving(true) }])
const nativeProofMatches = computed(() => legal.value?.capabilities.native_dppo === true && Boolean(native.value?.nonprofit_filing_proof_hash && native.value.computed.nonprofit) && native.value?.return.type === 'po' && native.value.return.year === legal.value.period.fiscal_year && native.value.podklady.accounting_decree === '504' && (native.value.podklady.period as { id?: number } | undefined)?.id === legal.value.period.id)
const preliminary = computed(() => nativeProofMatches.value && native.value?.preliminary === true)
const filingReady = computed(() => Boolean(legal.value && nativeProofMatches.value && !preliminary.value && legal.value.capabilities.filing_ready === true && canFinalize(legal.value.capabilities)))
const operations = computed(() => operationKeys.flatMap(key => { const op = legal.value?.capabilities.operations?.[key]; return op ? [{ key, ...op, ...(preliminary.value && key !== 'compute' && op.allowed ? { allowed: false, message: t('nonprofitDppo.preliminaryBlocked') } : {}) }] : [] }))
const formManifest = computed(() => legal.value?.capabilities.form_manifest || null)
/** Zveřejněná struktura nepřijímá začátek období: chybu nejde opravit v datech, jen vysvětlit a odkázat na zdroj. */
const formPeriodUnsupported = computed(() => operations.value.some(op => op.code === 'nonprofit_dppo_form_period_not_supported'))
const readinessPending = computed(() => legal.value?.capabilities.readiness_checked === false && legal.value.capabilities.native_dppo === true)
// Kroky ukazujeme jen po kontrole připravenosti; zjištění bez vlastního kroku (akceptace, rámec) zůstávají v seznamu pod nimi.
// Údaje pro přiznání mají odkaz jen u nevypořádaného výsledku (931), který se zapisuje v uzávěrce období; výsledovka
// nebere období z adresy a úpravy se opravují na této stránce.
const readinessSteps = computed(() => {
 const steps = legal.value?.capabilities.readiness_checked ? legal.value.capabilities.readiness_steps ?? [] : []
 // Obecná chyba (období, rámec) nevyhodnotí žádný krok; důvod pak stojí sám v seznamu pod nimi.
 return steps.some(step => step.status !== 'not_evaluated') ? steps : []
})
const otherFindings = computed(() => {
 const shown = new Set(readinessSteps.value.filter(step => step.status === 'failed').map(step => step.code))
 return (legal.value?.capabilities.preparation_findings ?? []).filter(finding => !shown.has(finding.code))
})
function stepLink(step: ReadinessStepKey, code: string | null = null): RouteLocationRaw | null {
 if (!legal.value) return null
 if (step === 'return_data' && code === PENDING_RESULT_CODE) return props.canManage ? resultDecisionLink(legal.value.period.id) : null
 if (step === 'sources') return { name: 'accounting-nonprofit-tax', params: { id: String(legal.value.period.id) }, query: { findings: '1' } }
 if (step === 'profile_match') return { name: 'accounting-nonprofit-tax', params: { id: String(legal.value.period.id) } }
 return null
}
const filingActions = computed<ActionItem[]>(() => [{ key: 'open-filing', label: t('nonprofitDppo.openFiling'), icon: 'doc', variant: 'primary', tier: 'primary', show: filingReady.value, to: { name: 'reports-income-tax', query: { type: 'po', year: String(legal.value?.period.fiscal_year), tab: 'nahled' } } },
 { key: 'open-preliminary', label: t('nonprofitDppo.openPreliminary'), icon: 'doc', variant: 'neutral', tier: 'secondary', show: preliminary.value, to: { name: 'reports-income-tax', query: { type: 'po', year: String(legal.value?.period.fiscal_year), tab: 'upravy' } } }])
const sourceYear = computed(() => periods.value.find(p => p.id === source.value?.source.period_id)?.fiscal_year)
function sourceLabel(s: SavingSource) { return `${s.source.basis.period.starts_on} - ${s.source.basis.period.ends_on} · ${money(s.remaining_cents)}` }
function eventLabel(e: SavingEvent) {
 const used = source.value?.eligible_costs.find(c => c.cost_line_id === e.cost_line_id)
 const parts = used ? [used.date, used.account_code, used.description, used.document_ref] : [source.value?.next_period ? `${source.value.next_period.starts_on} - ${source.value.next_period.ends_on}` : t('nonprofitDppo.usedCost')]
 return [...parts.filter(Boolean), money(e.amount_cents)].join(' · ')
}
</script>
<template>
 <section class="space-y-6" :aria-busy="busy">
  <header><h1 class="text-2xl font-bold">{{ t('nonprofitDppo.title') }}</h1><p class="text-sm text-neutral-500">{{ t('nonprofitDppo.intro') }}</p></header>
  <p v-if="error" role="alert" class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-danger-700">{{ error }}</p><p v-if="notice" role="status" class="rounded-lg border border-success-300 bg-success-50 p-3 text-success-700">{{ notice }}</p>
  <ActionBar :actions="actions" />
  <label :class="[formLabel, 'max-w-lg']">{{ t('nonprofitDppo.period') }}<select v-model.number="period" data-field="period" :class="input" :disabled="locked" @change="unresolvedYear = 0"><option :value="0">{{ t('nonprofitDppo.choose') }}</option><option v-for="p in periods" :key="p.id" :value="p.id">{{ p.starts_on }} - {{ p.ends_on }}</option></select></label>
  <p v-if="missingYear" role="status" class="rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" data-test="missing-year">{{ t('nonprofitDppo.missingYear', { year: missingYear }) }}</p>
  <div v-if="selectedPeriod" class="grid gap-3 sm:grid-cols-2"><label :class="formLabel">{{ t('nonprofitDppo.from') }}<DateInput :class="dateInput" :model-value="selectedPeriod.starts_on" readonly /></label><label :class="formLabel">{{ t('nonprofitDppo.to') }}<DateInput :class="dateInput" :model-value="selectedPeriod.ends_on" readonly /></label></div>
  <article v-if="legal" class="space-y-4 rounded-xl border border-neutral-200 bg-surface p-5">
   <h2 class="text-lg font-semibold">{{ t('nonprofitDppo.profile') }}</h2><p class="text-sm text-neutral-500">{{ t('nonprofitDppo.profileHelp') }}</p><p v-if="legal.latest" data-test="revision">{{ t('nonprofitDppo.revision', { n: legal.latest.revision_no }) }} · {{ t(`nonprofitDppo.kinds.${legal.latest.profile.kind}`) }}</p>
   <fieldset :disabled="locked || !profileWritable" class="grid gap-4 md:grid-cols-2">
    <label :class="formLabel">{{ t('nonprofitDppo.entity') }}<select v-model="entity" data-field="entity" :class="input"><option value="">{{ t('nonprofitDppo.choose') }}</option><option v-for="value in legal.entity_types" :key="value" :value="value">{{ t(`nonprofitDppo.entities.${value}`) }}</option></select></label>
    <label :class="formLabel">{{ t('nonprofitDppo.kind') }}<select v-model="kind" data-field="kind" :class="input"><option value="">{{ t('nonprofitDppo.choose') }}</option><option v-for="value in legal.kinds" :key="value" :value="value">{{ t(`nonprofitDppo.kinds.${value}`) }}</option></select></label>
    <label class="flex items-start gap-2 md:col-span-2"><input v-model="nonbusiness" data-field="main-activity" type="checkbox" class="mt-1" />{{ t('nonprofitDppo.nonbusiness') }}</label>
    <label :class="formLabel">{{ t('nonprofitDppo.legalBasis') }}<textarea v-model="legalBasis" data-field="legal-basis" :class="textarea" /></label><label :class="formLabel">{{ t('nonprofitDppo.evidence') }}<textarea v-model="evidence" data-field="profile-evidence" :class="textarea" /></label><label :class="[formLabel, 'md:col-span-2']">{{ t('nonprofitDppo.reason') }}<textarea v-model="reason" data-field="profile-reason" :class="textarea" /></label>
   </fieldset><ActionBar :actions="profileActions" />
   <p v-if="readinessPending" class="text-sm text-neutral-500" data-test="readiness-pending">{{ t('nonprofitDppo.readinessPending') }}</p>
   <section v-if="readinessSteps.length" class="space-y-2" data-test="readiness-steps">
    <h3 class="font-semibold">{{ t('nonprofitDppo.readiness.title') }}</h3>
    <ul class="space-y-1 text-sm">
     <li v-for="step in readinessSteps" :key="step.step" :data-step="step.step" :data-status="step.status"><span class="font-medium">{{ t(`nonprofitDppo.readiness.steps.${step.step}`) }}</span> · <span :class="step.status === 'ok' ? 'text-success-700' : step.status === 'failed' ? 'text-warning-700' : 'text-neutral-500'">{{ t(`nonprofitDppo.readiness.status.${step.status}`) }}</span><span v-if="step.message"> - {{ step.message }}</span><span v-if="step.step === 'profile_match' && step.pinned_profile_revision != null && step.current_profile_revision != null && step.pinned_profile_revision !== step.current_profile_revision" data-test="readiness-profile-revisions" class="text-neutral-600"> · {{ t('nonprofitDppo.readiness.profileRevisions', { pinned: step.pinned_profile_revision, current: step.current_profile_revision }) }}</span><RouterLink v-if="step.status === 'failed' && stepLink(step.step, step.code)" :to="stepLink(step.step, step.code)!" data-test="readiness-link" class="ml-2 text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">{{ t(`nonprofitDppo.readiness.links.${step.step}`) }} →</RouterLink></li>
    </ul>
   </section>
   <ul v-if="otherFindings.length" class="list-disc space-y-1 pl-5"><li v-for="finding in otherFindings" :key="finding.code">{{ finding.message }}</li></ul>
   <section v-if="operations.length || formManifest" class="space-y-2" data-test="operations">
    <h3 class="font-semibold">{{ t('nonprofitDppo.operations.title') }}</h3>
    <p v-if="formManifest" class="text-sm text-neutral-500" data-test="form-manifest">{{ t('nonprofitDppo.operations.form', { code: formManifest.form_code, version: formManifest.form_version, date: formManifest.form_date }) }}</p>
    <ul v-if="operations.length" class="space-y-1 text-sm">
     <li v-for="op in operations" :key="op.key" :data-operation="op.key" :data-allowed="String(op.allowed)"><span class="font-medium">{{ t(`nonprofitDppo.operations.labels.${op.key}`) }}</span> · <span :class="op.allowed ? 'text-success-700' : 'text-warning-700'">{{ t(op.allowed ? 'nonprofitDppo.operations.supported' : 'nonprofitDppo.operations.blocked') }}</span><span v-if="!op.allowed && op.message" data-test="operation-message"> - {{ op.message }}</span></li>
    </ul>
    <div v-if="formPeriodUnsupported && formManifest" class="rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800 space-y-1" data-test="form-period-unsupported">
     <p class="font-medium">{{ t('nonprofitDppo.operations.form_period_title') }}</p>
     <p>{{ t('nonprofitDppo.operations.form_period_hint', { code: formManifest.form_code.toUpperCase(), version: formManifest.form_version, date: formManifest.form_date }) }}</p>
     <a :href="formManifest.official_source" target="_blank" rel="noopener noreferrer" data-test="form-period-source" class="text-xs font-medium text-primary-600 hover:underline whitespace-nowrap">{{ t('nonprofitDppo.operations.form_period_link', { code: formManifest.form_code.toUpperCase() }) }} →</a>
    </div>
   </section>
   <ActionBar :actions="filingActions" /><p v-if="!filingReady" class="text-sm text-neutral-500" data-test="not-ready">{{ t(preliminary ? 'nonprofitDppo.notReadyPreliminary' : 'nonprofitDppo.notReady') }}</p>
   <dl v-if="native?.computed.nonprofit" class="grid gap-3 sm:grid-cols-2"><div><dt>{{ t('nonprofitDppo.filingObligation') }}</dt><dd>{{ t(native.computed.nonprofit.filing_obligation.required ? 'nonprofitDppo.required' : 'nonprofitDppo.notRequired') }} · {{ native.computed.nonprofit.filing_obligation.legal_basis }}</dd></div><div><dt>{{ t(preliminary ? 'nonprofitDppo.taxSavingPreliminary' : 'nonprofitDppo.taxSaving') }}</dt><dd>{{ kc(native.computed.nonprofit.saving.saving_kc) }}</dd></div></dl>
   <InvalidReturnInputs v-if="native" :items="native.invalid_inputs ?? []" :can-edit="Boolean(canEditReturn && native.return.status === 'draft')" :busy="locked" @remove="removeInvalidInput" />
   <NonprofitDppoReductionEditor v-if="native?.computed.nonprofit" :supplier="supplier" :state="native" :next-period-missing="nextPeriodMissing" :can-edit="Boolean(nativeProofMatches && canEditReturn && legal.capabilities.can_edit_reduction)" @updated="native = $event" />
  </article>
  <article v-if="acceptance" class="space-y-4 rounded-xl border border-neutral-200 bg-surface p-5" data-test="acceptance">
   <h2 class="text-lg font-semibold">{{ t('nonprofitDppo.acceptance.title') }}</h2>
   <p class="text-sm text-neutral-500">{{ t('nonprofitDppo.acceptance.help') }}</p>
   <p data-test="acceptance-state"><span :class="acceptance.accepted ? 'rounded-full bg-success-50 px-2 py-0.5 text-sm text-success-700' : 'rounded-full bg-warning-50 px-2 py-0.5 text-sm text-warning-800'">{{ t(acceptance.accepted ? 'nonprofitDppo.acceptance.accepted' : acceptance.stale ? 'nonprofitDppo.acceptance.stale' : 'nonprofitDppo.acceptance.notAccepted') }}</span> <span class="text-sm text-neutral-500">{{ t('nonprofitDppo.acceptance.binding', { ruleset: acceptance.binding.ruleset, version: acceptance.binding.form_version }) }}</span></p>
   <p v-if="acceptance.head" class="text-sm">{{ t('nonprofitDppo.acceptance.last', { date: acceptance.head.created_at }) }} · {{ acceptance.head.verification_reference || acceptance.head.reason }}</p>
   <div v-if="acceptance.can_change" class="space-y-3">
    <label v-if="!acceptance.accepted" :class="formLabel">{{ t('nonprofitDppo.acceptance.reference') }}<textarea v-model="acceptanceReference" data-field="acceptance-reference" maxlength="500" :class="textarea" /></label>
    <label :class="formLabel">{{ t('nonprofitDppo.reason') }}<textarea v-model="acceptanceReason" data-field="acceptance-reason" maxlength="2000" :class="textarea" /></label>
    <div class="flex flex-wrap items-center gap-3">
     <label class="flex items-start gap-2 text-sm"><input v-model="acceptanceConfirmed" data-field="acceptance-confirmed" type="checkbox" class="mt-1" :disabled="locked" />{{ t(acceptance.accepted ? 'nonprofitDppo.acceptance.revokeConfirm' : 'nonprofitDppo.acceptance.confirm') }}</label>
     <button v-if="!acceptance.accepted" type="button" data-action="accept-calculation" :class="btnFilled('success')" :disabled="locked || !acceptanceConfirmed || !acceptanceReference.trim() || !acceptanceReason.trim()" @click="changeAcceptance('accept')"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitDppo.acceptance.accept') }}</button>
     <button v-else type="button" data-action="revoke-calculation" :class="btnOutline('warning')" :disabled="locked || !acceptanceConfirmed || !acceptanceReason.trim()" @click="changeAcceptance('revoke')"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.uturn" /></svg>{{ t('nonprofitDppo.acceptance.revoke') }}</button>
    </div>
   </div>
   <p v-else class="text-sm text-neutral-500">{{ t('nonprofitDppo.acceptance.adminOnly') }}</p>
  </article>
  <article v-if="savings" class="space-y-4 rounded-xl border border-neutral-200 bg-surface p-5">
   <h2 class="text-lg font-semibold">{{ t('nonprofitDppo.savings') }}</h2><p class="text-sm text-neutral-500">{{ t('nonprofitDppo.savingsHelp') }}</p><p v-if="!savings.sources.length">{{ t('nonprofitDppo.noSavings') }}</p>
   <fieldset :disabled="locked" class="space-y-4">
    <label :class="formLabel">{{ t('nonprofitDppo.savingSource') }}<select v-model.number="sourceId" data-field="source" :class="input"><option :value="0">{{ t('nonprofitDppo.choose') }}</option><option v-for="s in savings.sources" :key="s.source.id" :value="s.source.id">{{ sourceLabel(s) }}</option></select></label>
    <template v-if="source"><p v-if="source.void" class="text-warning-700">{{ t('nonprofitDppo.void') }}</p><p v-if="source.eligibility.message" class="text-sm">{{ source.eligibility.message }}</p>
     <div v-if="source.eligibility.sources_period" class="flex flex-wrap items-center gap-2 text-sm" data-test="saving-sources-period">
      <span>{{ t('nonprofitDppo.savingSourcesPeriod', { from: dateLabel(source.eligibility.sources_period.starts_on), to: dateLabel(source.eligibility.sources_period.ends_on) }) }}</span>
      <RouterLink :to="{ name: 'accounting-nonprofit-tax', params: { id: String(source.eligibility.sources_period.id) }, query: { findings: '1' } }" :class="btnOutline('primary')" class="whitespace-nowrap" data-test="saving-sources-findings"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.search" /></svg>{{ t('accounting.closing.income_tax.nonprofit_sources_fix') }}</RouterLink>
     </div>
     <div v-if="source.next_period_missing_from && !source.void" class="space-y-2 rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" data-test="next-period-missing">
      <p class="font-medium">{{ t('nonprofitDppo.nextPeriodMissing.title', { date: dateLabel(source.next_period_missing_from) }) }}</p>
      <ul class="list-disc space-y-1 pl-5"><li>{{ t('nonprofitDppo.nextPeriodMissing.continues') }}</li><li>{{ t('nonprofitDppo.nextPeriodMissing.ended') }}</li></ul>
      <div class="flex flex-wrap gap-2">
       <RouterLink :to="{ name: 'accounting-periods' }" :class="btnOutline('primary')" class="whitespace-nowrap" data-test="next-period-open"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.calendar" /></svg>{{ t('nonprofitDppo.nextPeriodMissing.openPeriods') }}</RouterLink>
       <RouterLink v-if="sourceYear" :to="{ name: 'reports-income-tax', query: { type: 'po', year: String(sourceYear), tab: 'nahled' } }" :class="btnOutline('neutral')" class="whitespace-nowrap" data-test="source-return-open"><svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.doc" /></svg>{{ t('nonprofitDppo.nextPeriodMissing.openReturn') }}</RouterLink>
      </div>
     </div>
     <p v-if="source.next_period">{{ t('nonprofitDppo.nextPeriod') }}: {{ source.next_period.starts_on }} - {{ source.next_period.ends_on }}</p>
     <div class="grid gap-4 md:grid-cols-2"><label :class="[formLabel, 'md:col-span-2']">{{ t('nonprofitDppo.cost') }}<select v-model.number="costId" data-field="cost" :class="input"><option :value="0">{{ t('nonprofitDppo.choose') }}</option><option v-for="c in source.eligible_costs" :key="c.cost_line_id" :value="c.cost_line_id">{{ c.date }} · {{ c.account_code }} · {{ c.description }} · {{ c.document_ref }} · {{ money(c.available_cents) }}{{ c.requires_nonbusiness_confirmation ? ` · ${t('nonprofitDppo.economicActivity')}` : '' }}</option></select></label><label :class="formLabel">{{ t('nonprofitDppo.amount') }}<input v-model="amount" data-field="amount" inputmode="decimal" :class="input" /></label><label :class="formLabel">{{ t('nonprofitDppo.purpose') }}<select v-model="purpose" data-field="purpose" :class="input"><option value="">{{ t('nonprofitDppo.choose') }}</option><option v-for="value in cost?.allowed_purposes || []" :key="value" :value="value">{{ t(`nonprofitDppo.purposes.${value}`) }}</option></select></label><label :class="[formLabel, 'md:col-span-2']">{{ t('nonprofitDppo.evidence') }}<textarea v-model="useEvidence" data-field="use-evidence" :class="textarea" /></label>
      <div v-if="cost?.requires_nonbusiness_confirmation" class="space-y-3 rounded-md bg-warning-50 px-3 py-2 md:col-span-2" data-test="activity-confirmation">
       <p class="text-sm text-warning-800">{{ t('nonprofitDppo.activityConfirmation.help') }}</p>
       <label class="flex items-start gap-2 text-sm"><input v-model="activityConfirmed" data-field="activity-confirmed" type="checkbox" class="mt-1" />{{ t('nonprofitDppo.activityConfirmation.confirm') }}</label>
       <label :class="formLabel">{{ t('nonprofitDppo.activityConfirmation.reason') }}<textarea v-model="activityReason" data-field="activity-reason" maxlength="2000" :class="textarea" /></label>
      </div></div>
     <div class="grid gap-4 md:grid-cols-2"><label :class="formLabel">{{ t('nonprofitDppo.reverseEvent') }}<select v-model.number="eventId" data-field="event" :class="input"><option :value="0">{{ t('nonprofitDppo.choose') }}</option><option v-for="e in reversible" :key="e.id" :value="e.id">{{ eventLabel(e) }}</option></select></label><label :class="formLabel">{{ t('nonprofitDppo.reverseReason') }}<textarea v-model="reverseReason" data-field="reverse-reason" :class="textarea" /></label></div>
    </template>
   </fieldset><ActionBar :actions="savingActions" /><ul v-if="source?.cost_findings?.length" class="list-disc space-y-1 pl-5"><li v-for="finding in source.cost_findings" :key="`${finding.cost_line_id}:${finding.code}`">{{ finding.message }}</li></ul>
  </article>
  <article v-if="pending" class="space-y-3 rounded-xl border border-primary-300 bg-surface p-5" data-test="confirmation"><h2 class="font-semibold">{{ t('nonprofitDppo.review') }}</h2><template v-if="pending.kind === 'profile'"><p>{{ t(`nonprofitDppo.entities.${pending.body.profile.entity_type}`) }} · {{ t(`nonprofitDppo.kinds.${pending.body.profile.kind}`) }}</p><p>{{ pending.body.profile.legal_basis }}</p><p>{{ pending.body.profile.evidence }}</p><p>{{ pending.body.reason }}</p></template><p v-else-if="plan">{{ t(plan.operation === 'use' ? 'nonprofitDppo.previewUse' : 'nonprofitDppo.previewReverse') }} · {{ money(plan.amount_cents) }}</p>
   <div class="flex flex-wrap items-center gap-3"><label class="flex items-center gap-2"><input v-model="acknowledged" data-field="acknowledged" type="checkbox" :disabled="locked" />{{ t('nonprofitDppo.acknowledge') }}</label><ActionBar :actions="confirmActions" /></div>
  </article>
 </section>
</template>
