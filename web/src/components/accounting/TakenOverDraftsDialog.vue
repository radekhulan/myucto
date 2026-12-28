<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { assetsApi, type TakenOverDraftCard, type TakenOverDraftPreview, type TakenOverDraftState } from '@/api/assets'
import { formatDate, formatMoney } from '@/composables/useFormat'
import { useToast } from '@/composables/useToast'
import { fiscalPeriodLabel } from '@/utils/accountingPeriod'

/**
 * Hromadné zařazení převzatých karet majetku v konceptu: náhled po kartách (pokrytí
 * počátečním stavem, odpisy 551 v převzatém deníku, daňový odpis roku, vyřazení v deníku),
 * výběr a potvrzení. Karty „ke kontrole" (poznámka převodu) se zařadí jen po zaškrtnutí,
 * karty, které nejde dokončit automaticky, mají důvod a odkaz na kartu.
 */
const props = defineProps<{ fiscalYear?: number | null }>()
const emit = defineEmits<{ (e: 'close'): void; (e: 'done'): void }>()

const { t } = useI18n()
const toast = useToast()

const loading = ref(true)
const running = ref(false)
const preview = ref<TakenOverDraftPreview | null>(null)
const selected = ref<Set<number>>(new Set())
const failed = ref<{ id: number; inventory_number: string; message: string }[]>([])

const GROUPS: TakenOverDraftState[] = ['ready', 'review', 'blocked']
const groups = computed(() => GROUPS
  .map(state => ({ state, cards: (preview.value?.cards ?? []).filter(c => c.state === state) }))
  .filter(g => g.cards.length > 0))

async function load() {
  loading.value = true
  try {
    preview.value = await assetsApi.takenOverDrafts(props.fiscalYear ?? null)
    selected.value = new Set(preview.value.cards.filter(c => c.state === 'ready').map(c => c.id))
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
    emit('close')
  } finally {
    loading.value = false
  }
}
onMounted(load)

function toggle(c: TakenOverDraftCard) {
  const next = new Set(selected.value)
  if (next.has(c.id)) next.delete(c.id)
  else next.add(c.id)
  selected.value = next
}

function toggleGroup(cards: TakenOverDraftCard[], on: boolean) {
  const next = new Set(selected.value)
  for (const c of cards) {
    if (on) next.add(c.id)
    else next.delete(c.id)
  }
  selected.value = next
}

async function run() {
  if (!selected.value.size) return
  running.value = true
  try {
    const r = await assetsApi.activateTakenOverDrafts(preview.value?.fiscal_year ?? null, [...selected.value])
    failed.value = r.failed
    if (r.activated.length) {
      toast.success(t('accounting.assets.taken_over.result', { count: r.activated.length, disposed: r.disposed.length }))
      emit('done')
    }
    if (r.failed.length) {
      toast.warning(t('accounting.assets.taken_over.result_failed', { count: r.failed.length }))
      await load()
    } else {
      emit('close')
    }
  } catch (e: any) {
    toast.error(e?.response?.data?.error?.message || t('common.error'))
  } finally {
    running.value = false
  }
}

const GROUP_BADGE: Record<TakenOverDraftState, string> = {
  ready: 'bg-success-50 text-success-600',
  review: 'bg-warning-50 text-warning-600',
  blocked: 'bg-danger-50 text-danger-600',
}
</script>

<template>
  <Modal :title="t('accounting.assets.taken_over.title')" widthClass="max-w-6xl" @close="emit('close')">
    <p class="text-sm text-neutral-500 mb-3">{{ t('accounting.assets.taken_over.hint') }}</p>
    <div v-if="loading" class="text-center text-neutral-500 py-8 text-sm">{{ t('common.loading') }}</div>
    <EmptyState v-else-if="!preview || preview.cards.length === 0" dense accent="neutral" icon="box" :title="t('accounting.assets.taken_over.empty')" />
    <template v-else>
      <div class="flex flex-wrap gap-x-4 gap-y-1 text-sm mb-3">
        <span>{{ t('accounting.assets.taken_over.period', { year: fiscalPeriodLabel(preview.fiscal_year) }) }}</span>
        <span>{{ t('accounting.assets.taken_over.booked_551') }}: <span class="font-mono">{{ formatMoney(preview.summary.taken_over_551) }}</span></span>
        <span class="text-success-600">{{ t('accounting.assets.taken_over.group.ready') }}: {{ preview.summary.ready }}</span>
        <span class="text-warning-600">{{ t('accounting.assets.taken_over.group.review') }}: {{ preview.summary.review }}</span>
        <span class="text-danger-600">{{ t('accounting.assets.taken_over.group.blocked') }}: {{ preview.summary.blocked }}</span>
      </div>

      <div v-if="failed.length" class="mb-3 rounded-md border border-danger-200 bg-danger-50 p-2 text-xs text-danger-700">
        <div class="font-medium mb-1">{{ t('accounting.assets.taken_over.failed_title') }}</div>
        <div v-for="f in failed" :key="f.id">{{ f.inventory_number }}: {{ f.message }}</div>
      </div>

      <section v-for="g in groups" :key="g.state" class="mb-4">
        <div class="flex flex-wrap items-center justify-between gap-2 mb-1">
          <h3 class="text-sm font-semibold flex items-center gap-2">
            <span class="text-xs px-2 py-0.5 rounded font-medium" :class="GROUP_BADGE[g.state]">{{ t(`accounting.assets.taken_over.group.${g.state}`) }}</span>
            <span class="text-neutral-500 font-normal">{{ t(`accounting.assets.taken_over.group_hint.${g.state}`) }}</span>
          </h3>
          <div v-if="g.state !== 'blocked'" class="flex gap-2 text-xs">
            <button type="button" class="cursor-pointer text-primary-600 hover:underline" @click="toggleGroup(g.cards, true)">{{ t('accounting.assets.taken_over.select_all') }}</button>
            <button type="button" class="cursor-pointer text-neutral-500 hover:underline" @click="toggleGroup(g.cards, false)">{{ t('accounting.assets.taken_over.select_none') }}</button>
          </div>
        </div>
        <div class="overflow-x-auto border border-neutral-200 rounded-md">
          <table class="w-full text-sm">
            <thead class="bg-neutral-50 text-xs text-neutral-500 uppercase tracking-wide">
              <tr>
                <th class="px-2 py-1 w-8"></th>
                <th class="px-2 py-1 text-left font-medium">{{ t('accounting.assets.col_inventory_number') }}</th>
                <th class="px-2 py-1 text-left font-medium">{{ t('accounting.assets.col_put_into_use') }}</th>
                <th class="px-2 py-1 text-right font-medium">{{ t('accounting.assets.taken_over.col_opening_acc') }}</th>
                <th class="px-2 py-1 text-right font-medium">{{ t('accounting.assets.taken_over.col_opening_tax') }}</th>
                <th class="px-2 py-1 text-right font-medium">{{ t('accounting.assets.taken_over.col_551') }}</th>
                <th class="px-2 py-1 text-right font-medium">{{ t('accounting.assets.taken_over.col_tax_year') }}</th>
                <th class="px-2 py-1 text-left font-medium">{{ t('accounting.assets.taken_over.col_notes') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-neutral-100">
              <tr v-for="c in g.cards" :key="c.id" class="align-top">
                <td class="px-2 py-1.5">
                  <input v-if="c.state !== 'blocked'" type="checkbox" class="cursor-pointer" :checked="selected.has(c.id)"
                    :aria-label="c.inventory_number" @change="toggle(c)" />
                </td>
                <td class="px-2 py-1.5">
                  <RouterLink :to="{ name: 'accounting-asset-detail', params: { id: c.id } }" target="_blank"
                    class="font-mono text-xs text-primary-600 hover:underline">{{ c.inventory_number }}</RouterLink>
                  <div class="text-xs text-neutral-500">{{ c.name }}</div>
                </td>
                <td class="px-2 py-1.5 whitespace-nowrap">{{ c.put_into_use_date ? formatDate(c.put_into_use_date) : '—' }}</td>
                <td class="px-2 py-1.5 text-right whitespace-nowrap">
                  <div class="font-mono">{{ formatMoney(c.opening_acc_amount) }}</div>
                  <div class="text-xs text-neutral-500">{{ t('accounting.assets.taken_over.months', { months: c.opening_acc_months, to: c.covered_to ?? '—' }) }}</div>
                </td>
                <td class="px-2 py-1.5 text-right whitespace-nowrap">
                  <div class="font-mono">{{ formatMoney(c.opening_tax_amount) }}</div>
                  <div class="text-xs text-neutral-500">{{ t('accounting.assets.taken_over.years', { years: c.opening_tax_years }) }}</div>
                </td>
                <td class="px-2 py-1.5 text-right whitespace-nowrap">
                  <div class="font-mono">{{ formatMoney(c.taken_over_551) }}</div>
                  <div v-if="c.last_booked_month" class="text-xs text-neutral-500">{{ t('accounting.assets.taken_over.last_month', { month: c.last_booked_month }) }}</div>
                </td>
                <td class="px-2 py-1.5 text-right whitespace-nowrap font-mono">
                  {{ c.tax_in_year !== null ? formatMoney(c.tax_in_year) : '—' }}
                  <div v-if="c.accounting_in_year" class="text-xs text-neutral-500 font-sans">{{ t('accounting.assets.taken_over.module_acc', { amount: formatMoney(c.accounting_in_year) }) }}</div>
                </td>
                <td class="px-2 py-1.5 text-xs space-y-0.5">
                  <div v-if="c.disposal" class="text-neutral-700">{{ t('accounting.assets.taken_over.disposal', { date: formatDate(c.disposal.date) }) }}</div>
                  <div v-for="(n, i) in c.review_notes" :key="`n${i}`" class="text-warning-700">{{ n }}</div>
                  <div v-for="issue in c.issues" :key="issue.code" :class="issue.severity === 'blocked' ? 'text-danger-700' : 'text-warning-700'">{{ issue.message }}</div>
                  <RouterLink v-if="c.state === 'blocked'" :to="{ name: 'accounting-asset-edit', params: { id: c.id } }" target="_blank"
                    class="inline-flex items-center gap-1 text-primary-600 hover:underline">
                    <svg class="w-3.5 h-3.5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
                    {{ t('accounting.assets.taken_over.open_card') }}
                  </RouterLink>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
      <p class="text-xs text-neutral-500">{{ t('accounting.assets.taken_over.no_posting') }}</p>
    </template>
    <div class="flex flex-wrap justify-end gap-2 mt-4">
      <button type="button" :class="btnOutline('neutral')" class="whitespace-nowrap" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" :disabled="running || loading || selected.size === 0" :class="btnFilled('success')" class="whitespace-nowrap" @click="run">
        <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check" /></svg>
        {{ running ? t('common.loading') : t('accounting.assets.taken_over.run', { count: selected.size }) }}
      </button>
    </div>
  </Modal>
</template>
