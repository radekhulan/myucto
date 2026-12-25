<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import ActionBar, { type ActionItem } from '@/components/ui/ActionBar.vue'
import FieldNote from '@/components/ui/FieldNote.vue'
import RequiredMark from '@/components/ui/RequiredMark.vue'
import { formInput as input, formLabel, formTextarea as textarea } from '@/components/ui/formStyles'
import { nonprofitDppoApi as api } from '@/api/nonprofitDppo'
import type { NonprofitDppoState } from '@/api/nonprofitDppoTypes'
import { focusFirstInvalid } from './nonprofitDppoForms'
const props = defineProps<{ supplier: number; state: NonprofitDppoState; canEdit: boolean; nextPeriodMissing?: boolean }>()
/** `state`: plocha podle něj zamkne ostatní zápisy a hlídá rozepsané snížení. */
/** `updated`: `saved` = zadané snížení je uložené; false = přišel jen novější stav, který mezitím uložil někdo jiný. */
const emit = defineEmits<{ updated: [state: NonprofitDppoState, saved: boolean]; state: [value: { locked: boolean; uncertain: boolean; dirty: boolean; failed: boolean }] }>()
const { t } = useI18n()
const reduction = ref(''), evidence = ref(''), busy = ref(false), uncertain = ref(false), error = ref(''), incomplete = ref(false)
let pending: { supplier: number; year: number; rowVersion: number; nonprofit: Record<string, unknown> } | null = null, alive = true, generation = 0
const boundSupplier = ref(props.supplier)
const editable = computed(() => boundSupplier.value === props.supplier && props.canEdit && props.state.return.status === 'draft' && props.state.return.type === 'po' && props.state.podklady.accounting_decree === '504' && Boolean(props.state.nonprofit_filing_proof_hash))
function nonprofit(state: NonprofitDppoState): Record<string, unknown> { const data = state.return.inputs.nonprofit; return data && typeof data === 'object' && !Array.isArray(data) ? data as Record<string, unknown> : {} }
function stable(value: unknown): string { return JSON.stringify(value, (_key, item: unknown) => item && typeof item === 'object' && !Array.isArray(item) ? Object.fromEntries(Object.entries(item).sort(([a], [b]) => a.localeCompare(b))) : item) }
watch(() => props.supplier, () => { generation++; pending = null; uncertain.value = false; error.value = ''; busy.value = false; boundSupplier.value = 0; reduction.value = ''; evidence.value = '' })
watch(() => props.state, (state, previous) => {
 if (uncertain.value) return
 const current = nonprofit(state), before = previous && nonprofit(previous)
 // Uložení jiného údaje téhož přiznání nesmí zahodit rozepsané snížení.
 if (before && boundSupplier.value === props.supplier && previous.return.year === state.return.year && before.reduction_kc === current.reduction_kc && before.reduction_evidence === current.reduction_evidence) { pending = null; return }
 boundSupplier.value = props.supplier; reduction.value = String(current.reduction_kc ?? 0); evidence.value = String(current.reduction_evidence ?? ''); pending = null }, { immediate: true })
const dirty = computed(() => { const saved = nonprofit(props.state); return boundSupplier.value === props.supplier && (reduction.value.replace(/\s/g, '') !== String(saved.reduction_kc ?? 0) || evidence.value !== String(saved.reduction_evidence ?? '')) })
watch([busy, uncertain, dirty], () => emit('state', { locked: busy.value || uncertain.value, uncertain: uncertain.value, dirty: dirty.value || uncertain.value, failed: Boolean(error.value) }), { flush: 'sync' })
watch([reduction, evidence, () => props.supplier, () => props.state], () => { incomplete.value = false }, { flush: 'sync' })
onBeforeUnmount(() => { alive = false; generation++ })
/** Částky aplikace píše s mezerami, zadat je tak jde taky. */
const typed = computed(() => reduction.value.replace(/\s/g, ''))
const amountValid = computed(() => /^(?:0|[1-9][0-9]*)$/.test(typed.value) && Number.isSafeInteger(Number(typed.value)))
const root = ref<HTMLElement | null>(null), alert = ref<HTMLElement | null>(null)
/** Stejně jako u ostatních kroků; píše-li uživatel mezitím v jiném panelu, klávesnici mu nebere. */
async function focusError() {
 await nextTick()
 if (!alive || !alert.value) return
 alert.value.scrollIntoView?.({ block: 'center', behavior: 'smooth' })
 if (document.hasFocus()) alert.value.focus({ preventScroll: true })
}
async function save() {
 if (!editable.value || busy.value) return
 if (!uncertain.value) { const amount = Number(typed.value); if (!amountValid.value || !evidence.value.trim()) { incomplete.value = true; void focusFirstInvalid(root.value); return } pending = { supplier: props.supplier, year: props.state.return.year, rowVersion: props.state.return.row_version, nonprofit: { ...JSON.parse(JSON.stringify(nonprofit(props.state))), reduction_kc: amount, reduction_evidence: evidence.value.trim() } } }
 const request = pending; if (!request || request.supplier !== props.supplier) return
 const ticket = ++generation; busy.value = true; error.value = ''
 const accept = (result: NonprofitDppoState) => { if (!alive || ticket !== generation || request.supplier !== props.supplier) return; uncertain.value = false; pending = null; emit('updated', result, true) }
 try { if (uncertain.value) { const current = await api.native(request.supplier, request.year); if (!alive || ticket !== generation) return; if (stable(nonprofit(current)) === stable(request.nonprofit)) { accept(current); return } if (current.return.row_version !== request.rowVersion || current.return.status !== 'draft') { uncertain.value = false; pending = null; error.value = t('nonprofitDppo.stale'); emit('updated', current, false); void focusError(); return } }
  const result = await api.saveReduction(request.supplier, request.year, request.rowVersion, request.nonprofit); accept(result)
 } catch (e) { if (!alive || ticket !== generation) return; const r = (e as { response?: { status?: number; data?: { error?: { message?: string } } } }).response; uncertain.value = !r?.status || r.status >= 500; if (!uncertain.value) pending = null; error.value = uncertain.value ? t('nonprofitDppo.reductionUncertain') : r?.data?.error?.message || (r?.status === 409 ? t('nonprofitDppo.stale') : t('nonprofitDppo.error')); void focusError() }
 finally { if (alive && ticket === generation) busy.value = false }
}
const actions = computed<ActionItem[]>(() => [{ key: 'save-reduction', label: t(uncertain.value ? 'nonprofitDppo.retryReduction' : 'nonprofitDppo.saveReduction'), icon: 'check', variant: 'success', tier: uncertain.value ? 'primary' : 'secondary', disabled: busy.value || !editable.value, run: save }])
</script>
<template>
 <section ref="root" class="space-y-3">
  <p v-if="error" ref="alert" role="alert" tabindex="-1" class="rounded-lg border border-danger-300 bg-danger-50 p-3 text-danger-700 focus:outline-none">{{ error }}</p>
  <fieldset :disabled="!editable || busy || uncertain" class="grid gap-3 sm:grid-cols-2"><label :class="formLabel"><span>{{ t('nonprofitDppo.reductionAmount') }}<RequiredMark /></span><input v-model="reduction" data-field="reduction" inputmode="numeric" :aria-invalid="incomplete && !amountValid || undefined" :class="input" /></label><label :class="formLabel"><span>{{ t('nonprofitDppo.reductionEvidence') }}<RequiredMark /></span><textarea v-model="evidence" data-field="reduction-evidence" :aria-invalid="incomplete && !evidence.trim() || undefined" :class="textarea" /><FieldNote :error="incomplete && !evidence.trim() ? t('nonprofitTaxJ6.fieldRequired') : null" /></label></fieldset>
  <p v-if="nextPeriodMissing && Number(typed) > 0" class="rounded-md bg-warning-50 px-3 py-2 text-sm text-warning-800" data-test="reduction-next-period">{{ t('nonprofitDppo.reductionNextPeriod') }}</p>
  <p v-if="incomplete" role="status" class="text-sm text-warning-700" data-test="reduction-incomplete">{{ t('nonprofitDppo.reductionIncomplete') }}</p>
  <ActionBar align-start :actions="actions" />
 </section>
</template>
