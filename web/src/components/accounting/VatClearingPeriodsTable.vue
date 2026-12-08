<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import type { VatClearingAssessmentPeriod } from '@/api/vatClearing'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { btnOutlineSm } from '@/components/ui/buttonStyles'

/**
 * Náhled vyrovnání DPH po obdobích (VatClearingAssessment). Sdílí ho dialog zápisu podání
 * mimo MyÚčto i akce kontroly uzávěrky, aby obě cesty ukazovaly totéž a server rozhodoval
 * podle stejného náhledu. Zaškrtnout jde jen `post`/`recompute`; každý jiný stav má
 * odkaz nebo vysvětlení, co s ním dál.
 */
const props = defineProps<{
  periods: VatClearingAssessmentPeriod[]
  selected: Record<string, boolean>
  canPost: boolean
  /** Sloupec s daní z EPO (jen dialog podání mimo MyÚčto). */
  declared?: Record<string, string>
  showDeclared?: boolean
}>()
const emit = defineEmits<{
  'update:selected': [value: Record<string, boolean>]
  'update:declared': [value: Record<string, string>]
  navigate: []
}>()
const { t } = useI18n()
const router = useRouter()

const POSTABLE = ['post', 'recompute']
const DECLARED_TOLERANCE = 1

function selectable(p: VatClearingAssessmentPeriod): boolean {
  return props.canPost && !p.already_filed && POSTABLE.includes(p.recommendation)
}

function toggle(p: VatClearingAssessmentPeriod, value: boolean) {
  emit('update:selected', { ...props.selected, [p.period_key]: value })
}

function setDeclared(p: VatClearingAssessmentPeriod, value: string) {
  emit('update:declared', { ...(props.declared ?? {}), [p.period_key]: value })
}

/** Rozdíl daně z EPO proti dani podle MyÚčta nad 1 Kč, jinak null. */
function declaredDiff(p: VatClearingAssessmentPeriod): number | null {
  const raw = props.declared?.[p.period_key]
  if (raw === undefined || raw.trim() === '' || p.tax_due === null) return null
  const value = Number(raw.replace(/\s/g, '').replace(',', '.'))
  if (!Number.isFinite(value)) return null
  const diff = Math.round((value - p.tax_due) * 100) / 100
  return Math.abs(diff) > DECLARED_TOLERANCE ? diff : null
}

/** Přiznání za období v agendě DPH: ukazuje i doklady změněné po podání. */
function returnLink(p: VatClearingAssessmentPeriod) {
  return { name: 'reports-dph', query: { year: String(p.year), month: String(p.month), period: p.period_type, remember: '0' } }
}

function hint(p: VatClearingAssessmentPeriod): string | null {
  if (p.already_filed) return t('accounting.vat_clearing_review.hint.already_filed')
  if (p.recommendation === 'blocked_locked' || p.recommendation === 'blocked_closed') {
    return t(`accounting.vat_clearing_review.hint.${p.recommendation}`)
  }
  if (POSTABLE.includes(p.recommendation) && !props.canPost) return t('accounting.vat_clearing_review.hint.no_permission')
  if (p.recommendation === 'post' && p.taken_over) return t('accounting.vat_clearing_review.hint.taken_over')
  if (POSTABLE.includes(p.recommendation) && p.writable_lock_exception) return t('accounting.vat_clearing_review.hint.lock_exception')
  if (['foreign_found', 'mismatch_review', 'zero', 'not_applicable'].includes(p.recommendation)) {
    return t(`accounting.vat_clearing_review.hint.${p.recommendation}`)
  }
  return null
}

/** Ruční zápis předvyplněný zbytkem daně období (MD/D jako zúčtovací doklad). */
function prefillManualEntry(p: VatClearingAssessmentPeriod) {
  const lines: { account_code: string; side: 'debit' | 'credit'; amount: number }[] = []
  for (const d of p.accounts_detail) {
    if (Math.abs(d.amount) < 0.005) continue
    const side = (d.direction === 'output') === (d.amount > 0) ? 'debit' : 'credit'
    const amount = Math.round(Math.abs(d.amount) * 100) / 100
    lines.push({ account_code: d.account_code, side, amount })
    lines.push({ account_code: p.settlement_account, side: side === 'debit' ? 'credit' : 'debit', amount })
  }
  emit('navigate')
  void router.push({
    name: 'accounting-journal-new',
    state: {
      aiDraft: {
        entry_date: p.period_end,
        description: t('accounting.vat_clearing_review.manual_description', { period: p.period_label }),
        document_no: '',
        lines,
        document_ids: [],
      },
    },
  })
}

function taxAccounts(p: VatClearingAssessmentPeriod): { code: string; id: number }[] {
  return Object.entries(p.account_ids).map(([code, id]) => ({ code, id }))
}
</script>

<template>
  <div class="overflow-x-auto border border-neutral-200 rounded-md" data-testid="vat-clearing-periods">
    <table class="min-w-full text-sm">
      <thead class="bg-neutral-50 text-neutral-500">
        <tr>
          <th class="px-3 py-2 text-left font-medium">{{ t('accounting.vat_clearing_review.col.period') }}</th>
          <th class="px-3 py-2 text-right font-medium">{{ t('accounting.vat_clearing_review.col.tax_due') }}</th>
          <th class="px-3 py-2 text-right font-medium">{{ t('accounting.vat_clearing_review.col.unsettled') }}</th>
          <th class="px-3 py-2 text-left font-medium">{{ t('accounting.vat_clearing_review.col.found') }}</th>
          <th class="px-3 py-2 text-left font-medium">{{ t('accounting.vat_clearing_review.col.action') }}</th>
          <th v-if="showDeclared" class="px-3 py-2 text-left font-medium">{{ t('accounting.vat_clearing_review.col.declared') }}</th>
          <th class="px-3 py-2 text-center font-medium">{{ t('accounting.vat_clearing_review.col.clear') }}</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-neutral-100">
        <tr v-for="p in periods" :key="p.period_key" :data-period="p.period_key" class="align-top">
          <td class="px-3 py-2 whitespace-nowrap">
            <div class="font-medium">{{ p.period_label }}</div>
            <span v-if="p.taken_over" class="inline-block rounded bg-neutral-100 px-1.5 text-xs text-neutral-600">
              {{ t('accounting.vat_clearing_review.badge.taken_over') }}
            </span>
          </td>
          <td class="px-3 py-2 text-right font-mono whitespace-nowrap">{{ p.tax_due === null ? '—' : formatMoney(p.tax_due, 'CZK') }}</td>
          <td class="px-3 py-2 text-right font-mono whitespace-nowrap">{{ formatMoney(p.unsettled_balance, 'CZK') }}</td>
          <td class="px-3 py-2 text-xs">
            <div v-for="f in p.foreign" :key="f.entry_id">
              <RouterLink :to="{ name: 'accounting-journal', query: { entry_id: f.entry_id } }"
                class="text-primary-600 hover:underline" @click="emit('navigate')">
                {{ f.document_no || `#${f.entry_id}` }}
              </RouterLink>
              {{ formatDate(f.entry_date) }} · {{ formatMoney(f.amount, 'CZK') }}
              <span v-if="f.origin" class="text-neutral-500">({{ f.origin }})</span>
            </div>
            <div v-if="p.entry_id">
              <RouterLink :to="{ name: 'accounting-journal', query: { entry_id: p.entry_id } }"
                class="text-primary-600 hover:underline" @click="emit('navigate')">
                {{ t('accounting.vat_clearing_review.own_entry', { id: p.entry_id }) }}
              </RouterLink>
            </div>
            <span v-if="!p.foreign.length && !p.entry_id" class="text-neutral-400">—</span>
          </td>
          <td class="px-3 py-2 text-xs">
            <div :class="['post', 'recompute'].includes(p.recommendation) ? 'font-medium text-neutral-800' : 'text-neutral-600'">
              {{ t(`accounting.vat_clearing_review.recommendation.${p.recommendation}`) }}
              <span v-if="['post', 'recompute'].includes(p.content_recommendation)" class="font-mono">
                {{ formatMoney(p.settlement, 'CZK') }} → {{ p.settlement_account }}
              </span>
            </div>
            <p v-if="hint(p)" class="mt-1 text-neutral-500" data-testid="vat-clearing-hint">{{ hint(p) }}</p>
            <div v-if="p.recommendation === 'mismatch_review'" class="mt-1 flex flex-wrap gap-2">
              <RouterLink v-for="a in taxAccounts(p)" :key="a.id" :class="btnOutlineSm('neutral')"
                :to="{ name: 'accounting-account-statement', params: { accountId: a.id } }" @click="emit('navigate')">
                {{ t('accounting.vat_clearing_review.account_card', { code: a.code }) }}
              </RouterLink>
              <button type="button" :class="btnOutlineSm('primary')" data-testid="vat-clearing-prefill" @click="prefillManualEntry(p)">
                {{ t('accounting.vat_clearing_review.prefill_manual') }}
              </button>
            </div>
          </td>
          <td v-if="showDeclared" class="px-3 py-2 text-xs">
            <input :value="declared?.[p.period_key] ?? ''" type="text" inputmode="decimal" :disabled="p.already_filed"
              :aria-label="t('accounting.vat_clearing_review.col.declared')" :data-testid="`declared-${p.period_key}`"
              class="h-8 w-28 rounded border border-neutral-300 px-2 text-right font-mono"
              @input="setDeclared(p, ($event.target as HTMLInputElement).value)" />
            <p v-if="declaredDiff(p) !== null" class="mt-1 text-warning-700" data-testid="declared-warning">
              {{ t('accounting.vat_clearing_review.declared_diff', { diff: formatMoney(declaredDiff(p), 'CZK') }) }}
              <RouterLink :to="returnLink(p)" class="text-primary-600 hover:underline" @click="emit('navigate')">
                {{ t('accounting.vat_clearing_review.open_return') }}
              </RouterLink>
            </p>
          </td>
          <td class="px-3 py-2 text-center">
            <input type="checkbox" :checked="selectable(p) && selected[p.period_key] === true" :disabled="!selectable(p)"
              :data-testid="`clear-${p.period_key}`" :aria-label="t('accounting.vat_clearing_review.col.clear')"
              @change="toggle(p, ($event.target as HTMLInputElement).checked)" />
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
