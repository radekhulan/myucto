<script setup lang="ts">
import { onMounted, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { posGuestOrders, type GuestProduct } from '@/api/posGuestOrders'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'
import { formatDateTime, formatMoney } from '@/composables/useFormat'

const props = defineProps<{
  supplierId: number
  tableId: number
  canManage: boolean
  canReview: boolean
  canAccept: boolean
}>()
const emit = defineEmits<{ close: [], changed: [] }>()
const { t } = useI18n()

type Inbox = Awaited<ReturnType<typeof posGuestOrders.status>>
type Issued = Awaited<ReturnType<typeof posGuestOrders.issue>>
type Catalog = Awaited<ReturnType<typeof posGuestOrders.catalog>>
const inbox = ref<Inbox>()
const issued = ref<Issued>()
const catalog = ref<Catalog>()
const selected = ref(new Map<number, GuestProduct>())
const query = ref('')
const error = ref('')
const statusMessage = ref('')
const busy = ref(false)
const searching = ref(false)
const showCatalog = ref(false)
const showRevoke = ref(false)
let refreshSequence = 0
let pollTimer: ReturnType<typeof setInterval>

async function refresh(quiet = false) {
  const request = ++refreshSequence
  try {
    const current = await posGuestOrders.status(props.supplierId, props.tableId)
    if (refreshSequence !== request) return
    inbox.value = current
    if (issued.value?.id !== current.link?.id) issued.value = undefined
  } catch (issue) {
    if (refreshSequence === request && !quiet) error.value = apiErrorMessage(issue, t('pos.guest.staff.load_failed'))
  }
}

async function act(change: () => Promise<void>) {
  if (busy.value) return
  ++refreshSequence
  busy.value = true
  error.value = ''
  statusMessage.value = ''
  try {
    await change()
  } catch (issue) {
    error.value = apiErrorMessage(issue, t('pos.guest.staff.save_failed'))
  } finally {
    await refresh(true)
    busy.value = false
  }
}

async function lookup() {
  if (!props.canManage || searching.value) return
  searching.value = true
  error.value = ''
  try {
    const next = await posGuestOrders.catalog(props.supplierId, query.value.trim())
    if (catalog.value && catalog.value.source !== next.source) selected.value = new Map()
    catalog.value = next
  } catch (issue) {
    error.value = apiErrorMessage(issue, t('pos.guest.staff.load_failed'))
  } finally {
    searching.value = false
  }
}

function showSelection() {
  showCatalog.value = true
  showRevoke.value = false
  selected.value = new Map()
  query.value = ''
  catalog.value = undefined
  void lookup()
}

function toggle(product: GuestProduct) {
  if (selected.value.has(product.id)) selected.value.delete(product.id)
  else if (selected.value.size < 80) selected.value.set(product.id, product)
}

function issue() {
  if (!catalog.value || !selected.value.size || !props.canManage) return
  const source = catalog.value.source
  void act(async () => {
    issued.value = await posGuestOrders.issue(props.supplierId, props.tableId, source, [...selected.value.keys()])
    if (inbox.value) inbox.value = { ...inbox.value, link: issued.value }
    showCatalog.value = false
  })
}

function revoke() {
  void act(async () => {
    inbox.value = await posGuestOrders.revoke(props.supplierId, props.tableId)
    issued.value = undefined
    showRevoke.value = false
  })
}

function decide(id: number, decision: 'accept' | 'dismiss') {
  if (!props.canReview || (decision === 'accept' && !props.canAccept)) return
  void act(async () => {
    await posGuestOrders.review(props.supplierId, id, decision)
    statusMessage.value = t(`pos.guest.staff.${decision}_done`)
    emit('changed')
  })
}

async function copy() {
  if (!issued.value) return
  try {
    await navigator.clipboard.writeText(issued.value.url)
    statusMessage.value = t('pos.guest.staff.copied')
  } catch {
    const input = document.getElementById('pos-guest-share-link')
    if (input instanceof HTMLInputElement) { input.focus(); input.select() }
  }
}

onMounted(() => {
  void refresh()
  pollTimer = setInterval(() => { if (!busy.value && !document.hidden) void refresh(true) }, 8000)
})
onUnmounted(() => { ++refreshSequence; clearInterval(pollTimer) })
</script>

<template>
  <div class="grid min-w-0 gap-4">
    <header class="flex flex-wrap items-center justify-between gap-2">
      <div class="min-w-0">
        <h3 class="break-words font-bold">{{ t('pos.guest.staff.inbox') }}</h3>
        <p v-if="inbox" class="break-words text-sm text-neutral-600">{{ inbox.table.zone }} · {{ inbox.table.label }}</p>
      </div>
      <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy" @click="emit('close')">
        <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
        {{ t('pos.guest.staff.back') }}
      </button>
    </header>
    <p v-if="error" role="alert" class="break-words rounded-lg bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
    <p v-if="statusMessage" role="status" class="break-words rounded-lg bg-success-50 p-3 text-sm text-success-800">{{ statusMessage }}</p>
    <p v-if="!inbox && !error" role="status" class="text-sm">{{ t('common.loading') }}</p>
    <template v-if="inbox">
      <section v-if="canManage" class="grid min-w-0 gap-3 rounded-xl border border-neutral-200 bg-surface p-3">
        <header class="flex flex-wrap items-center justify-between gap-2">
          <div class="min-w-0">
            <h4 class="font-semibold">{{ t('pos.guest.staff.link') }}</h4>
            <p class="break-words text-sm text-neutral-600">{{ inbox.link
              ? t('pos.guest.staff.expires', { date: formatDateTime(inbox.link.expires_at) })
              : t('pos.guest.staff.inactive') }}</p>
          </div>
          <div v-if="!showCatalog && !showRevoke" class="flex flex-wrap gap-2">
            <button type="button" :class="[btnOutline('primary'), 'min-h-11']" :disabled="busy" @click="showSelection">
              <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.qr" /></svg>
              {{ t(inbox.link ? 'pos.guest.staff.replace' : 'pos.guest.staff.create') }}
            </button>
            <button v-if="inbox.link" type="button" :class="[btnOutline('danger'), 'min-h-11']" :disabled="busy" @click="showRevoke = true">
              {{ t('pos.guest.staff.revoke') }}
            </button>
          </div>
        </header>
        <div v-if="showRevoke" class="grid gap-2 rounded-lg bg-warning-50 p-3 text-sm">
          <p>{{ t('pos.guest.staff.revoke_hint') }}</p>
          <div class="flex flex-wrap gap-2">
            <button type="button" :class="[btnFilled('danger'), 'min-h-11']" :disabled="busy" @click="revoke">{{ t('pos.guest.staff.revoke') }}</button>
            <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy" @click="showRevoke = false">{{ t('common.cancel') }}</button>
          </div>
        </div>

        <div v-if="issued && !showCatalog && !showRevoke" class="grid min-w-0 items-center gap-3 min-[520px]:grid-cols-[auto_minmax(0,1fr)]">
          <img :src="issued.qr_data_uri" width="160" height="160" class="size-40 justify-self-center rounded-md bg-white" :alt="t('pos.guest.staff.qr_alt')" />
          <div class="grid min-w-0 gap-2">
            <label for="pos-guest-share-link" class="text-sm">{{ t('pos.guest.staff.share') }}</label>
            <input id="pos-guest-share-link" type="text" class="min-h-11 min-w-0" :class="formInput" :value="issued.url" readonly />
            <button type="button" :class="[btnOutline('neutral'), 'min-h-11 justify-self-start']" @click="copy">
              <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.copy" /></svg>
              {{ t('pos.guest.staff.copy') }}
            </button>
          </div>
        </div>

        <div v-if="showCatalog" class="grid min-w-0 gap-2.5">
          <p class="text-sm">{{ t('pos.guest.staff.select_hint') }}</p>
          <p v-if="inbox.link" class="rounded-md bg-warning-50 p-2 text-sm text-warning-800">{{ t('pos.guest.staff.replace_hint') }}</p>
          <form class="flex flex-wrap items-center gap-2" @submit.prevent="lookup">
            <input v-model="query" type="search" :class="[formInput, 'min-h-11 min-w-0 flex-[1_1_10rem]']" maxlength="80"
              :aria-label="t('pos.catalog_search')" :placeholder="t('pos.catalog_search')" />
            <button type="submit" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="searching || busy">
              <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.search" /></svg>
              {{ t('pos.guest.staff.search') }}
            </button>
          </form>
          <p v-if="searching" role="status" class="text-sm">{{ t('common.loading') }}</p>
          <p v-else-if="catalog && !catalog.products.length" class="text-sm text-neutral-600">{{ t('pos.guest.empty') }}</p>
          <ul v-if="catalog?.products.length" class="max-h-64 divide-y divide-neutral-200 overflow-auto rounded-lg border border-neutral-200">
            <li v-for="product in catalog.products" :key="product.id">
              <label class="flex min-h-11 cursor-pointer items-center gap-2 px-2 py-1.5 text-sm">
                <input type="checkbox" class="size-4 shrink-0" :checked="selected.has(product.id)"
                  :disabled="busy || (selected.size >= 80 && !selected.has(product.id))" @change="toggle(product)" />
                <span class="min-w-0 flex-1 break-words">{{ product.name }}</span>
                <span class="shrink-0 tabular-nums text-neutral-600">{{ formatMoney(product.unit_price) }}</span>
              </label>
            </li>
          </ul>
          <p class="text-sm text-neutral-600">{{ t('pos.guest.staff.selected', { count: selected.size }) }}</p>
          <div class="flex flex-wrap gap-2">
            <button type="button" :class="[btnFilled('primary'), 'min-h-11']" :disabled="busy || searching || !selected.size" @click="issue">
              {{ t(inbox.link ? 'pos.guest.staff.replace' : 'pos.guest.staff.create') }}
            </button>
            <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy" @click="showCatalog = false">{{ t('common.cancel') }}</button>
          </div>
        </div>
      </section>

      <section class="grid min-w-0 gap-2.5">
        <div class="flex flex-wrap items-center justify-between gap-2">
          <h4 class="font-semibold">{{ t('pos.guest.staff.pending', { count: inbox.pending.length }) }}</h4>
          <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy" @click="refresh()">
            <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.cycle" /></svg>
            {{ t('pos.guest.staff.refresh') }}
          </button>
        </div>
        <p v-if="!inbox.pending.length" class="rounded-lg border border-dashed border-neutral-300 p-3 text-sm text-neutral-600">{{ t('pos.guest.staff.no_pending') }}</p>
        <p v-else-if="canReview && !canAccept" class="text-sm text-warning-800">{{ t('pos.guest.staff.reopen_hint') }}</p>
        <article v-for="order in inbox.pending" :key="order.id" class="grid min-w-0 gap-2 rounded-xl border border-warning-200 bg-surface p-3">
          <div class="flex flex-wrap items-baseline justify-between gap-2">
            <h5 class="font-semibold">#{{ order.reference }}</h5>
            <span class="text-sm tabular-nums text-neutral-600">{{ formatDateTime(order.created_at) }}</span>
          </div>
          <ul class="grid gap-1">
            <li v-for="(item, idx) in order.items" :key="idx" class="flex min-w-0 items-start justify-between gap-2 text-sm">
              <span class="min-w-0 break-words">{{ item.quantity }} × {{ item.name }}</span>
              <span class="shrink-0 tabular-nums">{{ formatMoney(item.unit_price) }}</span>
            </li>
          </ul>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <strong class="tabular-nums">{{ formatMoney(order.total_amount) }}</strong>
            <div v-if="canReview" class="flex flex-wrap gap-2">
              <button type="button" :class="[btnOutline('danger'), 'min-h-11']" :disabled="busy" @click="decide(order.id, 'dismiss')">
                {{ t('pos.guest.staff.dismiss') }}
              </button>
              <button type="button" :class="[btnFilled('primary'), 'min-h-11']" :disabled="busy || !canAccept" @click="decide(order.id, 'accept')">
                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
                {{ t('pos.guest.staff.accept') }}
              </button>
            </div>
          </div>
        </article>
      </section>
    </template>
    <button v-else-if="error" type="button" :class="[btnOutline('neutral'), 'min-h-11 justify-self-start']" @click="refresh()">{{ t('common.retry') }}</button>
  </div>
</template>
