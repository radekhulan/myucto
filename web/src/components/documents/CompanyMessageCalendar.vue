<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { companyMessagesApi, companyMessagesPath, type CompanyMessageDeadlineCalendar } from '@/api/companyMessages'
import { ICONS } from '@/components/ui/buttonStyles'

const props = defineProps<{ supplierId: number | null; refreshKey: number; disabled: boolean }>()
const emit = defineEmits<{ openTopic: [event: MouseEvent] }>()
const { locale, t } = useI18n()
const calendar = ref<CompanyMessageDeadlineCalendar | null>(null)
const selectedDate = ref<string | null>(null)
const loading = ref(false)
let requestedMonth: string | undefined
let requestId = 0

const monthFormat = computed(() => new Intl.DateTimeFormat(locale.value, { month: 'long', year: 'numeric', timeZone: 'UTC' }))
const dateFormat = computed(() => new Intl.DateTimeFormat(locale.value, { day: 'numeric', month: 'long', timeZone: 'UTC' }))
const weekdays = computed(() => {
  const narrow = new Intl.DateTimeFormat(locale.value, { weekday: 'short', timeZone: 'UTC' })
  const long = new Intl.DateTimeFormat(locale.value, { weekday: 'long', timeZone: 'UTC' })
  return Array.from({ length: 7 }, (_, index) => {
    const date = new Date(Date.UTC(2024, 0, index + 1))
    return { short: narrow.format(date), label: long.format(date) }
  })
})

const dates = computed(() => {
  const month = calendar.value?.month
  if (!month) return []
  const first = new Date(`${month}-01T00:00:00Z`)
  const offset = (first.getUTCDay() + 6) % 7
  const numberOfDays = new Date(Date.UTC(first.getUTCFullYear(), first.getUTCMonth() + 1, 0)).getUTCDate()
  return Array.from({ length: offset + numberOfDays }, (_, index) => {
    const day = index - offset + 1
    return day > 0 ? `${month}-${String(day).padStart(2, '0')}` : null
  })
})

const itemsByDate = computed(() => {
  const grouped = new Map<string, NonNullable<typeof calendar.value>['items']>()
  for (const topic of calendar.value?.items ?? []) {
    const items = grouped.get(topic.due_on) ?? []
    items.push(topic)
    grouped.set(topic.due_on, items)
  }
  return grouped
})

function displayDate(date: string) {
  return dateFormat.value.format(new Date(`${date}T00:00:00Z`))
}

function dayLabel(date: string) {
  const dateLabel = displayDate(date)
  const count = itemsByDate.value.get(date)?.length ?? 0
  const label = `${dateLabel}, ${t('company_messages.calendar.day_count', count)}`
  return calendar.value && date < calendar.value.today ? `${label}, ${t('company_messages.workflow_overdue')}` : label
}

async function load(month?: string) {
  const id = ++requestId
  if (!props.supplierId) return
  loading.value = true
  try {
    const result = await companyMessagesApi.deadlines(month)
    if (id !== requestId) return
    requestedMonth = month
    calendar.value = result
    if (!selectedDate.value || !itemsByDate.value.has(selectedDate.value)) {
      const activeDates = [...itemsByDate.value.keys()]
      selectedDate.value = activeDates.find(date => date >= result.today) ?? activeDates.at(-1) ?? null
    }
  } catch {
    // Stejný měsíc se znovu načte při dalším obnovení zpráv.
  } finally {
    if (id === requestId) loading.value = false
  }
}

watch(() => props.supplierId, () => {
  calendar.value = null
  selectedDate.value = null
  requestedMonth = undefined
  loading.value = false
  void load()
}, { immediate: true })
watch(() => props.refreshKey, () => { if (!loading.value) void load(requestedMonth) })
onBeforeUnmount(() => { ++requestId })

const navigationClass = 'grid h-8 w-8 place-items-center rounded-md text-neutral-700 hover:bg-neutral-100 disabled:opacity-30'
</script>

<template>
  <section v-if="calendar?.month && (calendar.items.length || calendar.previous_month || calendar.next_month)"
    :aria-label="t('company_messages.calendar.title')" class="min-w-0 rounded-lg border border-neutral-200 bg-surface px-3 py-3">
    <h2 class="flex items-center gap-2 text-sm font-semibold text-neutral-900">
      <svg class="h-4 w-4 text-primary-700" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.calendar" /></svg>
      {{ t('company_messages.calendar.title') }}
    </h2>
    <div class="mt-1 flex items-center justify-between gap-1">
      <button type="button" :class="navigationClass" :disabled="!calendar.previous_month || loading || disabled"
        :aria-label="t('company_messages.calendar.previous')" @click="load(calendar.previous_month ?? undefined)">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
      </button>
      <p class="text-center text-sm font-medium capitalize text-neutral-800" aria-live="polite">
        {{ monthFormat.format(new Date(`${calendar.month}-01T00:00:00Z`)) }}
      </p>
      <button type="button" :class="navigationClass" :disabled="!calendar.next_month || loading || disabled"
        :aria-label="t('company_messages.calendar.next')" @click="load(calendar.next_month ?? undefined)">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
      </button>
    </div>
    <div class="grid grid-cols-7 justify-items-center text-center">
      <abbr v-for="day in weekdays" :key="day.label" :title="day.label" class="my-1 text-[11px] font-medium text-neutral-600 no-underline">{{ day.short }}</abbr>
      <template v-for="(date, index) in dates" :key="date ?? index">
        <button v-if="date && itemsByDate.has(date)" type="button" :aria-label="dayLabel(date)" :aria-pressed="date === selectedDate"
          :aria-current="date === calendar.today ? 'date' : undefined" :disabled="disabled"
          class="relative my-0.5 h-8 w-full max-w-8 rounded-md pb-1 text-xs font-semibold hover:ring-1 hover:ring-inset hover:ring-current"
          :class="[date < calendar.today ? 'bg-danger-50 text-danger-700' : 'bg-primary-50 text-primary-800',
            date === selectedDate ? 'ring-1 ring-inset ring-current' : '']"
          @click="selectedDate = date">
          {{ Number(date.slice(-2)) }}
          <span class="absolute bottom-1 left-1/2 h-1 w-1 -translate-x-1/2 rounded-full bg-current" aria-hidden="true" />
        </button>
        <span v-else class="my-0.5 grid h-8 w-full max-w-8 place-items-center rounded-md text-xs"
          :class="date === calendar.today ? 'font-semibold text-primary-800 ring-1 ring-inset ring-primary-200' : 'text-neutral-500'"
          :aria-current="date === calendar.today ? 'date' : undefined" :aria-hidden="!date ? true : undefined">
          {{ date ? Number(date.slice(-2)) : '' }}
        </span>
      </template>
    </div>
    <div v-if="selectedDate" class="mt-2 border-t border-neutral-200 pt-2">
      <p class="text-xs font-medium" :class="selectedDate < calendar.today ? 'text-danger-700' : 'text-neutral-700'">
        <time :datetime="selectedDate">{{ displayDate(selectedDate) }}</time>
        <span v-if="selectedDate < calendar.today"> · {{ t('company_messages.workflow_overdue') }}</span>
      </p>
      <ul class="mt-1 grid max-h-36 gap-0.5 overflow-auto">
        <li v-for="topic in itemsByDate.get(selectedDate)" :key="topic.id" class="min-w-0">
          <RouterLink :to="{ path: companyMessagesPath, query: { topic: topic.id } }" :aria-disabled="disabled ? true : undefined"
            class="flex items-center justify-between gap-2 rounded-md p-1 text-sm font-medium text-primary-700 hover:bg-primary-50"
            @click="emit('openTopic', $event)">
            <span class="min-w-0 truncate">{{ topic.title }}</span>
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
          </RouterLink>
        </li>
      </ul>
    </div>
  </section>
</template>
