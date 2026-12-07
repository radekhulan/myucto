<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { closingApi, type ClosingStep, type ClosingStepKey, type PartnerShareInput, type PartnerSharePreview } from '@/api/closing'
import { apiErrorMessage } from '@/api/errors'
import { formatMoney, formatDate } from '@/composables/useFormat'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'

/**
 * Převod podílu na výsledku hospodaření společníkům (v.o.s., k.s.; ČÚS 002, § 112 a § 126
 * ZOK). Panel načte náhled, nechá upravit seznam společníků a jejich podíly a ukáže
 * předpis. Zaúčtování a vrácení provádí stránka průvodce (`book`, `revert`); blokující
 * krok průvodce otevře přes `select`.
 */
const props = defineProps<{
  periodId: number
  rowVersion: number
  step: ClosingStep | undefined
  isClosing: boolean
  canWrite: boolean
  busy: boolean
}>()
const emit = defineEmits<{
  book: [partners: PartnerShareInput[]]
  revert: []
  select: [step: ClosingStepKey]
}>()
const { t } = useI18n()

interface PartnerDraft { name: string; share_pct: number | null }

const preview = ref<PartnerSharePreview | null>(null)
const partners = ref<PartnerDraft[]>([])
const loading = ref(false)
const error = ref('')
const dirty = ref(false)
let scope = 0

const status = computed(() => props.step?.status ?? 'pending')
const blockers = computed(() => preview.value?.blockers ?? [])
const warnings = computed(() => preview.value?.warnings ?? [])
const toBook = computed(() => preview.value?.to_book ?? 0)
const isLoss = computed(() => toBook.value < 0)
const sharePct = computed(() => Math.round((preview.value?.share ?? 0) * 1000000) / 10000)
const canBook = computed(() => props.isClosing && props.canWrite && !props.busy && !!preview.value?.applicable
  && blockers.value.length === 0 && !dirty.value)

/** Předpis: řádek účtu převodu 596 a protistrany po společnících (bez nich syntetika). */
const lines = computed(() => {
  const p = preview.value
  if (!p?.applicable || !p.to_book || Math.abs(p.to_book) < 0.005) return []
  const amount = Math.abs(p.to_book)
  const resultSide = p.to_book > 0 ? 'debit' : 'credit'
  const partnerSide = p.to_book > 0 ? 'credit' : 'debit'
  const resultAccount = p.to_book > 0 ? p.debit_account : p.credit_account
  const out = [{ account: resultAccount ?? '', side: resultSide, amount, label: t('accounting.closing.partner_share.line_result') }]
  if (p.partners?.length) {
    for (const row of p.partners) out.push({ account: row.account_code, side: partnerSide, amount: Math.abs(row.amount), label: row.name })
  } else {
    out.push({ account: p.partner_account ?? '', side: partnerSide, amount, label: t('accounting.closing.partner_share.line_partners') })
  }
  return out
})

function input(): PartnerShareInput[] {
  return partners.value
    .map(p => ({ name: p.name.trim(), share_pct: p.share_pct === null || Number.isNaN(p.share_pct) ? null : p.share_pct }))
    .filter(p => p.name !== '' || p.share_pct !== null)
}

async function load(withPartners = false) {
  const current = ++scope
  loading.value = true
  error.value = ''
  try {
    const result = await closingApi.partnerSharePreview(props.periodId, withPartners ? input() : undefined)
    if (current !== scope) return
    preview.value = result
    if (!withPartners) {
      partners.value = (result.partners_input ?? []).map(p => ({ name: p.name, share_pct: p.share_pct ?? null }))
    }
    dirty.value = false
  } catch (e) {
    if (current === scope) error.value = apiErrorMessage(e, t('common.error'))
  } finally {
    if (current === scope) loading.value = false
  }
}

function addPartner() {
  partners.value.push({ name: '', share_pct: null })
  dirty.value = true
}

function removePartner(i: number) {
  partners.value.splice(i, 1)
  dirty.value = true
}

function book() {
  emit('book', input())
}

watch(() => [props.periodId, props.rowVersion], () => { void load() }, { immediate: true })
</script>

<template>
  <div class="space-y-3 text-sm" data-test="partner-share">
    <p class="rounded-md border border-neutral-200 bg-neutral-50 px-3 py-2 text-neutral-600">
      {{ t('accounting.closing.partner_share.hint') }}
    </p>

    <div v-if="loading && !preview" class="text-neutral-500">{{ t('common.loading') }}</div>
    <p v-if="error" class="rounded-md bg-danger-50 px-3 py-2 text-danger-700" data-test="partner-share-error">{{ error }}</p>

    <template v-if="preview">
      <div v-if="!preview.applicable" class="rounded-md bg-neutral-50 px-3 py-2 text-neutral-600" data-test="partner-share-not-applicable">
        {{ t('accounting.closing.partner_share.not_applicable') }}
      </div>
      <template v-else>
        <div v-if="preview.stale" data-test="partner-share-stale"
          class="rounded-md border border-warning-500/30 bg-warning-50 px-3 py-2 text-warning-800">
          {{ t('accounting.closing.partner_share.stale', { booked: formatMoney(preview.booked_own ?? 0), expected: formatMoney(toBook) }) }}
        </div>

        <ul v-if="blockers.length" class="space-y-2" data-test="partner-share-blockers">
          <li v-for="b in blockers" :key="b.code" class="rounded-md bg-warning-50 px-3 py-2 text-warning-800 space-y-2">
            <p>{{ b.message }}</p>
            <div v-if="b.steps?.length" class="flex flex-wrap gap-2">
              <button v-for="s in b.steps" :key="s" type="button" @click="emit('select', s)"
                :class="btnOutline('neutral')" class="whitespace-nowrap" :data-test="`partner-share-goto-${s}`">
                <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.chevronRight" /></svg>
                {{ t(`accounting.closing.steps.${s}.title`) }}
              </button>
            </div>
            <RouterLink v-if="b.code === 'missing_account'" :to="{ name: 'accounting-accounts' }"
              class="inline-block text-primary-600 hover:underline" data-test="partner-share-chart-link">
              {{ t('accounting.closing.partner_share.open_chart') }}
            </RouterLink>
          </li>
        </ul>

        <dl class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 max-w-xl">
          <dt class="text-neutral-500">{{ t('accounting.closing.partner_share.form') }}</dt>
          <dd>{{ t(`accounting.closing.partner_share.form_${preview.form}`) }}</dd>
          <dt class="text-neutral-500">{{ t('accounting.closing.partner_share.profit_before_tax') }}</dt>
          <dd class="font-mono text-right">{{ formatMoney(preview.profit_before_tax ?? 0) }}</dd>
          <dt class="text-neutral-500">{{ t('accounting.closing.partner_share.profit_after_tax') }}</dt>
          <dd class="font-mono text-right">{{ formatMoney(preview.profit_after_tax ?? 0) }}</dd>
          <template v-if="preview.form === 'ks'">
            <dt class="text-neutral-500">{{ t('accounting.closing.partner_share.share') }}</dt>
            <dd class="font-mono text-right" data-test="partner-share-pct">{{ sharePct }} %</dd>
          </template>
          <template v-if="Math.abs(preview.booked_outside ?? 0) >= 0.005">
            <dt class="text-neutral-500">{{ t('accounting.closing.partner_share.booked_outside') }}</dt>
            <dd class="font-mono text-right">{{ formatMoney(preview.booked_outside ?? 0) }}</dd>
          </template>
          <dt class="font-medium">{{ t(isLoss ? 'accounting.closing.partner_share.to_book_loss' : 'accounting.closing.partner_share.to_book_profit') }}</dt>
          <dd class="font-mono text-right font-semibold" data-test="partner-share-amount">{{ formatMoney(Math.abs(toBook)) }}</dd>
        </dl>

        <ul v-if="warnings.length" class="space-y-1.5" data-test="partner-share-warnings">
          <li v-for="w in warnings" :key="w" class="rounded-md bg-warning-50 px-3 py-2 text-warning-800" :data-test="`partner-share-warning-${w}`">
            <p>{{ t(`accounting.closing.partner_share.warning.${w}`) }}</p>
            <RouterLink v-if="w === 'statutory_share'"
              :to="{ name: 'reports-income-tax', query: { year: String(preview.period.fiscal_year), type: 'po', tab: 'upravy' } }"
              class="inline-block mt-1 text-primary-600 hover:underline" data-test="partner-share-tax-return-link">
              {{ t('accounting.closing.partner_share.open_tax_return') }}
            </RouterLink>
            <ul v-if="w === 'booked_outside' && preview.booked_outside_entries?.length" class="mt-1 text-xs space-y-0.5">
              <li v-for="e in preview.booked_outside_entries" :key="e.entry_id">
                <RouterLink :to="{ name: 'accounting-journal', query: { entry_id: String(e.entry_id) } }" class="font-mono text-primary-600 hover:underline">
                  {{ e.document_no ?? `#${e.entry_id}` }}</RouterLink>
                · {{ formatDate(e.entry_date) }} · <span class="font-mono">{{ formatMoney(e.amount) }}</span><span v-if="e.description"> · {{ e.description }}</span>
              </li>
            </ul>
          </li>
        </ul>

        <div class="space-y-2">
          <h3 class="font-medium">{{ t('accounting.closing.partner_share.partners') }}</h3>
          <p class="text-xs text-neutral-500">{{ t('accounting.closing.partner_share.partners_hint') }}</p>
          <div v-for="(p, i) in partners" :key="i" class="flex flex-wrap items-center gap-2" data-test="partner-share-partner">
            <input v-model="p.name" type="text" maxlength="120" :disabled="!isClosing" @input="dirty = true"
              :aria-label="t('accounting.closing.partner_share.partner_name')" :placeholder="t('accounting.closing.partner_share.partner_name')"
              class="h-10 px-3 border border-neutral-300 rounded-md text-sm flex-1 min-w-[12rem]" />
            <input v-model.number="p.share_pct" type="number" min="0" max="100" step="0.0001" :disabled="!isClosing" @input="dirty = true"
              :aria-label="t('accounting.closing.partner_share.partner_pct')" :placeholder="t('accounting.closing.partner_share.partner_pct')"
              class="h-10 px-3 border border-neutral-300 rounded-md text-sm text-right font-mono w-32" />
            <button v-if="isClosing" type="button" @click="removePartner(i)" :class="btnOutline('danger')" class="whitespace-nowrap"
              :aria-label="t('accounting.closing.partner_share.remove_partner')">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
            </button>
          </div>
          <div v-if="isClosing" class="flex flex-wrap gap-2">
            <button type="button" @click="addPartner" :class="btnOutline('neutral')" class="whitespace-nowrap" data-test="partner-share-add">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.plus" /></svg>
              {{ t('accounting.closing.partner_share.add_partner') }}
            </button>
            <button type="button" @click="load(true)" :disabled="loading" :class="btnOutline('primary')" class="whitespace-nowrap" data-test="partner-share-recalc">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.cycle" /></svg>
              {{ t('accounting.closing.partner_share.recalc') }}
            </button>
          </div>
          <p v-if="dirty" class="text-xs text-warning-700" data-test="partner-share-dirty">{{ t('accounting.closing.partner_share.dirty') }}</p>
        </div>

        <table v-if="preview.partners?.length" class="w-full text-sm" data-test="partner-share-split">
          <thead class="bg-neutral-50 text-xs text-neutral-500">
            <tr>
              <th class="px-3 py-2 text-left font-medium">{{ t('accounting.closing.partner_share.partner_name') }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('accounting.closing.partner_share.partner_pct') }}</th>
              <th class="px-3 py-2 text-left font-medium">{{ t('accounting.closing.partner_share.account') }}</th>
              <th class="px-3 py-2 text-right font-medium">{{ t('accounting.closing.partner_share.amount') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="row in preview.partners" :key="row.name">
              <td class="px-3 py-1.5">{{ row.name }}</td>
              <td class="px-3 py-1.5 text-right font-mono">{{ row.share_pct }} %</td>
              <td class="px-3 py-1.5 font-mono">{{ row.account_code }}
                <span v-if="!row.account_exists" class="ml-1 text-xs px-1.5 py-0.5 rounded bg-primary-50 text-primary-700 font-sans">{{ t('accounting.closing.partner_share.new_account') }}</span>
              </td>
              <td class="px-3 py-1.5 text-right font-mono">{{ formatMoney(row.amount) }}</td>
            </tr>
          </tbody>
        </table>

        <div v-if="lines.length" class="space-y-1" data-test="partner-share-lines">
          <h3 class="font-medium">{{ t('accounting.closing.partner_share.entry') }}</h3>
          <table class="w-full text-sm">
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="(l, i) in lines" :key="i">
                <td class="px-3 py-1 font-mono w-24">{{ l.account }}</td>
                <td class="px-3 py-1">{{ l.label }}</td>
                <td class="px-3 py-1 text-right font-mono">{{ l.side === 'debit' ? formatMoney(l.amount) : '' }}</td>
                <td class="px-3 py-1 text-right font-mono">{{ l.side === 'credit' ? formatMoney(l.amount) : '' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p v-else-if="preview.kind === 'zero'" class="text-neutral-500">{{ t('accounting.closing.partner_share.nothing') }}</p>
      </template>
    </template>

    <div v-if="status === 'done'" class="text-success-600" data-test="partner-share-done">
      {{ t('accounting.closing.partner_share.done', {
        amount: formatMoney(Math.abs(Number(preview?.existing_amount ?? 0))),
        doc: preview?.existing_document_no ?? '—',
        date: formatDate(step?.done_at),
      }) }}
    </div>

    <div class="flex flex-wrap gap-2 border-t border-neutral-200 pt-3">
      <button v-if="isClosing && canWrite && preview?.applicable" @click="book" :disabled="!canBook" :class="btnFilled('primary')" class="whitespace-nowrap" data-test="partner-share-book">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
        {{ t(status === 'done' ? 'accounting.closing.partner_share.rebook' : 'accounting.closing.partner_share.book') }}
      </button>
      <button v-if="isClosing && canWrite && status === 'done'" @click="emit('revert')" :disabled="busy" :class="btnOutline('danger')" class="whitespace-nowrap" data-test="partner-share-revert">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn" /></svg>
        {{ t('accounting.closing.revert.button') }}
      </button>
    </div>
  </div>
</template>
