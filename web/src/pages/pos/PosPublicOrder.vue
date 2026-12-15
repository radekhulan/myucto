<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { fetchGuestMenu, submitGuestOrder, GuestOrderError, type GuestMenu, type GuestOrderState } from '@/api/posGuestOrders'
import { formatMoneyMinor } from '@/composables/useFormat'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'

const { t } = useI18n()
const route = useRoute()
const capability = computed(() => route.hash.slice(1))
const menu = ref<GuestMenu>()
const selected = ref<Record<number, number>>({})
const review = ref(false)
const busy = ref(false)
const error = ref('')
const ambiguous = ref(false)
const requestId = ref<string>()
const confirmed = ref<{ status: GuestOrderState, reference: string }>()
let linkVersion = 0
const validLink = computed(() => /^[a-f0-9]{64}$/.test(capability.value))
const items = computed(() => (menu.value?.products ?? [])
  .filter(product => (selected.value[product.id] ?? 0) > 0)
  .map(product => ({ ...product, quantity: selected.value[product.id]! })))
const total = computed(() => items.value.reduce((sum, item) => sum + Math.round(Number(item.unit_price) * 100) * item.quantity, 0))
const withinLimit = computed(() => items.value.length <= 20 && total.value <= 1000000)
const mayReview = computed(() => items.value.length > 0 && withinLimit.value && !busy.value)

function change(id: number, delta: number) {
  if (review.value || busy.value) return
  const next = (selected.value[id] ?? 0) + delta
  if (next < 0 || next > 50 || (delta > 0 && !(selected.value[id] ?? 0) && items.value.length >= 20)) return
  selected.value = { ...selected.value, [id]: next }
}

async function load(preserve = false) {
  if (!validLink.value) return
  const token = capability.value
  const version = linkVersion
  busy.value = true
  error.value = ''
  try {
    const currentMenu = await fetchGuestMenu(token)
    if (version !== linkVersion) return
    menu.value = currentMenu
    selected.value = preserve
      ? Object.fromEntries(menu.value.products.map(row => [row.id, selected.value[row.id] ?? 0]))
      : {}
  } catch (issue) {
    if (version !== linkVersion) return
    menu.value = undefined
    error.value = issue instanceof GuestOrderError && issue.status === 404
      ? t('pos.guest.expired')
      : t('pos.guest.retry_load')
  } finally {
    if (version === linkVersion) busy.value = false
  }
}

function inspect() {
  if (!mayReview.value) return
  requestId.value = crypto.randomUUID()
  review.value = true
  error.value = ''
}

async function submit() {
  if (!menu.value || !review.value || !requestId.value || !mayReview.value) return
  const token = capability.value
  const version = linkVersion
  busy.value = true
  error.value = ''
  try {
    const result = await submitGuestOrder(token, requestId.value, menu.value.catalog_version,
      items.value.map(({ id, quantity }) => ({ id, quantity })))
    if (version !== linkVersion) return
    confirmed.value = result
    ambiguous.value = false
  } catch (issue) {
    if (version !== linkVersion) return
    if (issue instanceof GuestOrderError && issue.code === 'pos_guest_menu_changed') {
      review.value = false
      ambiguous.value = false
      await load(true)
      if (version === linkVersion && menu.value) error.value = t('pos.guest.menu_changed')
    } else if (issue instanceof GuestOrderError && [404, 422].includes(issue.status)) {
      error.value = issue.status === 404 ? t('pos.guest.expired') : issue.message || t('pos.guest.submit_failed')
    } else if (issue instanceof GuestOrderError && issue.code === 'pos_guest_queue_full') {
      error.value = t('pos.guest.queue_full')
    } else {
      ambiguous.value = true
      error.value = t('pos.guest.submit_uncertain')
    }
  } finally {
    if (version === linkVersion) busy.value = false
  }
}

function startAnother() {
  confirmed.value = undefined
  requestId.value = undefined
  ambiguous.value = false
  review.value = false
  void load()
}

watch(capability, () => {
  linkVersion++
  menu.value = undefined
  selected.value = {}
  error.value = ''
  busy.value = false
  startAnother()
}, { immediate: true })
</script>

<template>
  <div class="guest-order flex min-w-0 flex-col overflow-hidden bg-neutral-100 text-neutral-800">
    <header class="shrink-0 border-b border-neutral-200 bg-surface px-3 py-2.5 sm:px-5">
      <div class="mx-auto max-w-3xl">
        <h1 class="text-lg font-bold">{{ t('pos.guest.title') }}</h1>
        <p v-if="menu" class="break-words text-sm text-neutral-600">{{ menu.table.zone }} · {{ menu.table.label }}</p>
      </div>
    </header>
    <main class="mx-auto flex min-h-0 w-full max-w-3xl flex-1 flex-col gap-3 p-2.5 sm:p-4">
      <p v-if="!validLink" role="alert" class="rounded-lg bg-warning-50 p-3 text-warning-800">{{ t('pos.guest.expired') }}</p>
      <template v-else-if="confirmed">
        <section class="min-h-0 space-y-3 overflow-y-auto rounded-xl border border-success-200 bg-surface p-4" aria-live="polite">
          <h2 class="text-lg font-bold">{{ t(`pos.guest.confirmed.${confirmed.status}`) }}</h2>
          <p>{{ t('pos.guest.reference', { reference: confirmed.reference }) }}</p>
          <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="startAnother">
            <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.plus" /></svg>
            {{ t('pos.guest.another') }}
          </button>
        </section>
      </template>
      <template v-else>
        <p v-if="error" role="alert" class="shrink-0 break-words rounded-lg bg-warning-50 px-3 py-2 text-sm text-warning-800">{{ error }}</p>
        <p v-if="busy && !menu" role="status" class="text-sm">{{ t('common.loading') }}</p>
        <button v-else-if="!menu && error" type="button" :class="[btnOutline('neutral'), 'min-h-11 self-start']" @click="load()">
          <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
          {{ t('common.retry') }}
        </button>
        <template v-if="menu">
          <h2 v-if="review" class="shrink-0 px-1 text-base font-semibold">{{ t('pos.guest.review') }}</h2>
          <p v-if="menu.products.length === 0" class="rounded-lg bg-surface p-3">{{ t('pos.guest.empty') }}</p>
          <ul v-else class="min-h-0 flex-1 divide-y divide-neutral-200 overflow-y-auto rounded-xl border border-neutral-200 bg-surface">
            <li v-for="product in review ? items : menu.products" :key="product.id" class="flex min-w-0 flex-wrap items-center justify-between gap-2 p-2.5 sm:px-3">
              <div class="min-w-0 flex-[1_1_10rem]">
                <p class="break-words text-sm font-bold">{{ product.name }}</p>
                <p class="break-words text-sm tabular-nums text-neutral-600">
                  {{ formatMoneyMinor(Math.round(Number(product.unit_price) * 100)) }}
                  <span v-if="product.unit"> / {{ product.unit }}</span>
                </p>
              </div>
              <div v-if="review" class="shrink-0 px-2 text-sm font-medium tabular-nums">× {{ selected[product.id] }}</div>
              <div v-else class="flex shrink-0 items-center gap-1">
                <button type="button" :class="[btnOutline('neutral'), 'min-h-11 min-w-11 justify-center px-1']"
                  :aria-label="t('pos.guest.decrease', { item: product.name })" :disabled="!(selected[product.id] ?? 0)" @click="change(product.id, -1)">
                  <span aria-hidden="true">−</span>
                </button>
                <span class="w-6 text-center text-sm font-semibold tabular-nums" aria-live="polite">{{ selected[product.id] ?? 0 }}</span>
                <button type="button" :class="[btnOutline('primary'), 'min-h-11 min-w-11 justify-center px-1']"
                  :aria-label="t('pos.guest.increase', { item: product.name })"
                  :disabled="(selected[product.id] ?? 0) >= 50 || (!(selected[product.id] ?? 0) && items.length >= 20)"
                  @click="change(product.id, 1)">
                  <span aria-hidden="true">+</span>
                </button>
              </div>
            </li>
          </ul>
          <footer class="shrink-0 rounded-lg border border-primary-200 bg-primary-50 p-2.5">
            <p class="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-1 text-sm">
              <span>{{ t('pos.guest.total') }}</span>
              <strong class="text-lg tabular-nums">{{ formatMoneyMinor(total) }}</strong>
            </p>
            <p v-if="!withinLimit" class="mt-1 text-xs text-warning-800">{{ t('pos.guest.order_limit') }}</p>
            <div class="mt-2 flex flex-wrap gap-2">
              <button v-if="review" type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy || ambiguous" @click="review = false; error = ''">
                <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
                {{ t('pos.guest.change_order') }}
              </button>
              <button type="button" :class="[btnFilled('primary'), 'min-h-11 min-w-0 flex-1 justify-center whitespace-normal']" :disabled="!mayReview"
                @click="review ? submit() : inspect()">
                <svg class="size-4 shrink-0" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24" aria-hidden="true"><path :d="review ? ICONS.send : ICONS.chevronRight" /></svg>
                {{ t(busy ? 'common.loading' : ambiguous ? 'pos.guest.retry_submit' : review ? 'pos.guest.send' : 'pos.guest.review') }}
              </button>
            </div>
          </footer>
        </template>
      </template>
    </main>
  </div>
</template>

<style scoped>
:global(html:has(.guest-order)) { scrollbar-gutter: auto; overflow: hidden; }
:global(#app:has(.guest-order)) { min-height: 100dvh; }
.guest-order { height: 100dvh; padding: env(safe-area-inset-top) env(safe-area-inset-right) env(safe-area-inset-bottom) env(safe-area-inset-left); }
</style>
