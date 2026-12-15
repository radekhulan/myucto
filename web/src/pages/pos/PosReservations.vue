<script setup lang="ts">
import { computed, onUnmounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import type { GastroTable } from '@/api/posGastro'
import { posReservationsApi, type GastroReservation, type GastroReservationCommand } from '@/api/posReservations'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'

const props = defineProps<{
  supplierId: number
  tables: readonly GastroTable[]
  canWrite: boolean
  connected: boolean
  initialDay?: string
}>()
const emit = defineEmits<{ table: [id: number], busy: [value: boolean], day: [value: string] }>()
const { t, locale } = useI18n()
const localZone = 'Europe/Prague'
const durationOptions = [15, 30, 45, 60, 90, 120, 150, 180, 240, 360, 480, 720]
const isoDate = new Intl.DateTimeFormat('sv-SE', { timeZone: localZone, year: 'numeric', month: '2-digit', day: '2-digit' })
const day = ref(props.initialDay ?? isoDate.format(new Date()))
const rows = ref<GastroReservation[]>([])
const page = ref(1)
const hasMore = ref(false)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const saved = ref('')
const showForm = ref(false)
const tableId = ref<number>()
const startTime = ref('18:00')
const guests = ref(2)
const duration = ref(90)
const guestName = ref('')
const guestPhone = ref('')
const cancellation = ref<number>()
let listRequest: AbortController | null = null
let lastAttempt: { data: string, key: string } | null = null
let visible = true

const validDay = computed(() => /^20\d{2}-\d{2}-\d{2}$/.test(day.value))
const clock = computed(() => new Intl.DateTimeFormat(locale.value, { timeZone: localZone, hour: '2-digit', minute: '2-digit' }))
const dayAndClock = computed(() => new Intl.DateTimeFormat(locale.value, {
  timeZone: localZone, month: 'short', day: 'numeric', hour: '2-digit', minute: '2-digit',
}))

function localTime(value: string) {
  return (value.slice(0, 10) === day.value ? clock.value : dayAndClock.value).format(new Date(value))
}

async function load(reset = true) {
  listRequest?.abort()
  loading.value = false
  error.value = ''
  if (reset) {
    rows.value = []
    page.value = 1
    hasMore.value = false
  }
  if (!validDay.value) return
  const next = reset ? 1 : page.value + 1
  const controller = new AbortController()
  listRequest = controller
  loading.value = true
  try {
    const data = await posReservationsApi.day(props.supplierId, day.value, next, controller.signal)
    if (controller.signal.aborted) return
    const known = new Set(rows.value.map(row => row.id))
    rows.value = reset ? data.reservations : [...rows.value, ...data.reservations.filter(row => !known.has(row.id))]
    page.value = next
    hasMore.value = data.has_more
  } catch (issue) {
    if (!controller.signal.aborted) error.value = apiErrorMessage(issue, t('pos.reservations.load_failed'))
  } finally {
    if (listRequest === controller && !controller.signal.aborted) loading.value = false
  }
}

function shiftDay(diff: number) {
  const start = new Date(`${day.value}T00:00:00Z`)
  if (Number.isNaN(start.getTime())) return
  start.setUTCDate(start.getUTCDate() + diff)
  const next = start.toISOString().slice(0, 10)
  if (next >= '2000-01-01' && next <= '2099-12-31') day.value = next
}

function startBooking() {
  error.value = ''
  saved.value = ''
  showForm.value = !showForm.value
  if (tableId.value === undefined && props.tables.length === 1) tableId.value = props.tables[0]?.id
}

async function change(action: () => Promise<void>, successText: string) {
  if (!props.canWrite || !props.connected || busy.value) return
  busy.value = true
  emit('busy', true)
  error.value = ''
  saved.value = ''
  try {
    await action()
    if (!visible) return
    saved.value = successText
    await load()
  } catch (issue) {
    if (visible) error.value = apiErrorMessage(issue, t('pos.reservations.save_failed'))
  } finally {
    if (visible) {
      busy.value = false
      emit('busy', false)
    }
  }
}

function book() {
  if (!tableId.value || !guestName.value.trim() || !validDay.value || !startTime.value) return
  const data = {
    table_id: tableId.value,
    starts_at: `${day.value}T${startTime.value}`,
    duration_minutes: duration.value,
    guests: guests.value,
    guest_name: guestName.value.trim(),
    guest_phone: guestPhone.value.trim(),
  }
  const fingerprint = JSON.stringify(data)
  if (lastAttempt?.data !== fingerprint) lastAttempt = { data: fingerprint, key: crypto.randomUUID() }
  const request = { ...data, request_key: lastAttempt.key }
  void change(async () => {
    await posReservationsApi.book(props.supplierId, request)
    if (!visible) return
    showForm.value = false
    guestName.value = ''
    guestPhone.value = ''
    lastAttempt = null
  }, t('pos.reservations.booked_notice'))
}

function transition(row: GastroReservation, command: GastroReservationCommand) {
  void change(async () => {
    await posReservationsApi.command(props.supplierId, row.id, command)
    cancellation.value = undefined
  }, t('pos.reservations.updated_notice'))
}

watch(day, value => {
  if (validDay.value) emit('day', value)
  cancellation.value = undefined
  saved.value = ''
  void load()
}, { immediate: true })
onUnmounted(() => {
  visible = false
  listRequest?.abort()
  if (busy.value) emit('busy', false)
})
</script>

<template>
  <section class="grid min-w-0 gap-3" :aria-label="t('pos.reservations.title')">
    <div class="flex min-w-0 flex-wrap items-end justify-between gap-2">
      <div class="grid min-w-0 flex-auto grid-cols-[auto_minmax(0,1fr)_auto] items-end gap-1.5 sm:max-w-sm">
        <button type="button" :class="[btnOutline('neutral'), 'min-h-11 px-2.5']"
          :aria-label="t('pos.reservations.previous_day')" :title="t('pos.reservations.previous_day')"
          :disabled="busy || !validDay" @click="shiftDay(-1)">
          <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
        </button>
        <label class="min-w-0 text-sm">{{ t('pos.reservations.day') }}
          <input v-model="day" type="date" min="2000-01-01" max="2099-12-31" required :disabled="busy" :class="[formInput, 'mt-1 min-h-11']" />
        </label>
        <button type="button" :class="[btnOutline('neutral'), 'min-h-11 px-2.5']"
          :aria-label="t('pos.reservations.next_day')" :title="t('pos.reservations.next_day')" :disabled="busy || !validDay" @click="shiftDay(1)">
          <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
        </button>
      </div>
      <button v-if="canWrite" type="button" :class="[btnOutline('primary'), 'min-h-11']" :aria-expanded="showForm"
        :disabled="busy || !connected || !tables.length || !validDay" @click="startBooking">
        <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
        {{ t('pos.reservations.new') }}
      </button>
    </div>

    <form v-if="showForm && canWrite" class="grid min-w-0 items-end gap-3 rounded-lg border border-neutral-200 p-3 sm:grid-cols-2" @submit.prevent="book">
      <label class="min-w-0 text-sm">{{ t('pos.reservations.guest_name') }}
        <input v-model.trim="guestName" type="text" maxlength="120" required :disabled="busy" :class="[formInput, 'mt-1 min-h-11']" />
      </label>
      <label class="min-w-0 text-sm">{{ t('pos.reservations.guest_phone') }}
        <input v-model.trim="guestPhone" type="tel" maxlength="32" :disabled="busy" :class="[formInput, 'mt-1 min-h-11']" />
      </label>
      <div class="min-w-0 text-sm">
        <label for="pos-reservation-table">{{ t('pos.reservations.table') }}</label>
        <select id="pos-reservation-table" v-model="tableId" required :disabled="busy" :class="[formInput, 'mt-1 min-h-11']">
          <option :value="undefined" disabled>{{ t('pos.gastro.choose_table') }}</option>
          <option v-for="table in tables" :key="table.id" :value="table.id">{{ table.zone }} · {{ table.label }}</option>
        </select>
      </div>
      <label class="min-w-0 text-sm">{{ t('pos.reservations.guests') }}
        <input v-model.number="guests" type="number" min="1" max="99" inputmode="numeric" required :disabled="busy" :class="[formInput, 'mt-1 min-h-11']" />
      </label>
      <label class="min-w-0 text-sm">{{ t('pos.reservations.starts_at') }}
        <input v-model="startTime" type="time" required :disabled="busy" :class="[formInput, 'mt-1 min-h-11']" />
      </label>
      <div class="min-w-0 text-sm">
        <label for="pos-reservation-duration">{{ t('pos.reservations.duration') }}</label>
        <select id="pos-reservation-duration" v-model.number="duration" :disabled="busy" :class="[formInput, 'mt-1 min-h-11']">
          <option v-for="minutes in durationOptions" :key="minutes" :value="minutes">{{ t('pos.reservations.duration_minutes', { minutes }) }}</option>
        </select>
      </div>
      <div class="flex flex-wrap justify-end gap-2 sm:col-span-2">
        <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy" @click="showForm = false">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button type="submit" :class="[btnFilled('primary'), 'min-h-11']" :disabled="busy || !connected || !validDay">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t('pos.reservations.book') }}
        </button>
      </div>
    </form>

    <p v-if="error" role="alert" class="rounded-md bg-danger-50 p-3 text-sm text-danger-700">{{ error }}</p>
    <p v-if="saved" role="status" class="rounded-md bg-success-50 p-3 text-sm text-success-800">{{ saved }}</p>
    <p v-if="loading && !rows.length" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
    <p v-else-if="!rows.length && !error && validDay" class="rounded-lg border border-dashed border-neutral-300 p-3 text-sm text-neutral-600">
      {{ t('pos.reservations.empty') }}
    </p>

    <ul v-if="rows.length" class="grid min-w-0 gap-2">
      <li v-for="row in rows" :key="row.id" class="grid min-w-0 gap-2 rounded-lg border border-neutral-200 bg-surface p-3">
        <div class="flex min-w-0 flex-wrap items-center justify-between gap-2">
          <div class="flex min-w-0 items-baseline gap-2">
            <strong class="min-w-0 break-words">{{ row.guest_name }}</strong>
            <span class="shrink-0 rounded px-2 py-0.5 text-xs font-medium"
              :class="row.status === 'booked' ? 'bg-primary-50 text-primary-800' : row.status === 'arrived' ? 'bg-success-50 text-success-800' : 'bg-neutral-100 text-neutral-700'">
              {{ t('pos.reservations.status.' + row.status) }}
            </span>
          </div>
          <button type="button" :class="[btnOutline('neutral'), 'min-h-11 max-w-full']" :disabled="busy" @click="emit('table', row.table_id)">
            <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.list" /></svg>
            <span class="truncate" :title="`${row.zone} · ${row.label}`">{{ row.zone }} · {{ row.label }}</span>
          </button>
        </div>
        <p class="flex min-w-0 flex-wrap items-baseline gap-x-3 gap-y-1 text-sm text-neutral-700">
          <span class="tabular-nums">{{ t('pos.reservations.time_range', { start: localTime(row.starts_at), end: localTime(row.ends_at) }) }}</span>
          <span>{{ t('pos.reservations.guests_count', row.guests) }}</span>
          <span v-if="row.guest_phone" class="break-words">{{ row.guest_phone }}</span>
        </p>
        <div v-if="canWrite && (row.status === 'booked' || row.status === 'arrived')" class="flex flex-wrap items-center gap-2">
          <template v-if="cancellation === row.id">
            <span class="w-full text-sm text-warning-800">{{ t('pos.reservations.cancel_prompt') }}</span>
            <button type="button" :class="[btnOutline('danger'), 'min-h-11']" :disabled="busy || !connected" @click="transition(row, 'cancel')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ t('pos.reservations.cancel_confirm') }}
            </button>
            <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy" @click="cancellation = undefined">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" /></svg>
              {{ t('common.back') }}
            </button>
          </template>
          <template v-else>
            <button type="button" :class="[btnOutline('success'), 'min-h-11']" :disabled="busy || !connected"
              @click="transition(row, row.status === 'booked' ? 'arrive' : 'complete')">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
              {{ t(row.status === 'booked' ? 'pos.reservations.arrive' : 'pos.reservations.complete') }}
            </button>
            <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="busy || !connected"
              @click="cancellation = row.id">
              <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" /></svg>
              {{ t('pos.reservations.cancel') }}
            </button>
          </template>
        </div>
      </li>
    </ul>
    <button v-if="hasMore" type="button" :class="[btnOutline('neutral'), 'min-h-11 justify-self-start']" :disabled="loading || busy" @click="load(false)">
      <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.plus" /></svg>
      {{ t('pos.reservations.more') }}
    </button>
  </section>
</template>
