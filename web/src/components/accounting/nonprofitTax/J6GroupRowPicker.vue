<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { nonprofitTaxJ6Api } from '@/api/nonprofitTaxJ6'
import { ICONS, btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formInput } from '@/components/ui/formStyles'
import { dateLabel, money } from './j6Labels'
import type { J6MergedGroup } from './j6SourceGroups'
import { sourceViews, type J6SourceView } from './j6SourceView'

/**
 * Výběr řádků skupiny pro skupinový zápis (rozdělení kohort, darů od různých dárců). Nabízí jen nerozhodnuté řádky
 * skupiny bez výjimky (seznam skupiny ze serveru); doklad, popis a protistranu ukazuje podle stránek podkladu s filtrem
 * skupiny (server ho vyhodnotí klíčem skupiny, stránka tedy nese jen řádky skupiny). Do PICK_ALL_LIMIT nerozhodnutých
 * řádků načte všechny stránky a hledání (doklad, protistrana, popis) i řazení platí pro celou skupinu; větší skupina se
 * prochází po stránkách a hledání s řazením platí na stránce (serverové hledání podle kontextu zápisu je navazující krok).
 */
const props = defineProps<{ supplierId: number; periodId: number; draftId: number; group: J6MergedGroup; selected: ReadonlySet<string> | null }>()
const emit = defineEmits<{ done: [ids: Set<string> | null]; cancel: []; failed: [error: unknown] }>()
const { t, locale } = useI18n()

const PAGE_LIMIT = 100
/**
 * Nejvýš tolik nerozhodnutých řádků skupiny (i s výjimkami, které stránky podkladu nesou) výběr načte celé (10 stránek
 * podkladu); víc = procházení po stránkách.
 */
const PICK_ALL_LIMIT = 1000
const undecided = computed(() => Math.max(0, props.group.rows - props.group.decided))
type Sort = 'date' | 'document' | 'partner' | 'amount'
const eligible = ref<Set<string>>(new Set())
const choice = ref<Set<string>>(new Set())
const views = ref<J6SourceView[]>([])
const after = ref<string | null>(null)
const cursor = ref<string | null>(null)
const back = ref<(string | null)[]>([])
const loading = ref(true)
const sort = ref<Sort>('date')
const search = ref('')
/** Počet řádků přečtených při načítání celé skupiny (null = celá skupina se nenačítá). */
const reading = ref<number | null>(null)
/** Celá skupina je načtená: hledání a řazení platí napříč stránkami, stránkování se nenabízí. */
const whole = ref(false)
let ticket = 0

const shown = computed(() => {
  const needle = search.value.trim().toLocaleLowerCase(locale.value)
  const list = views.value.filter(view => eligible.value.has(view.row.id) && (!needle
    || [view.entry?.document_no, view.entry?.partner, view.entry?.description].some(text => text?.toLocaleLowerCase(locale.value).includes(needle))))
  const key = (view: J6SourceView): string | number => sort.value === 'amount' ? view.row.amount_cents
    : sort.value === 'document' ? view.entry?.document_no ?? '' : sort.value === 'partner' ? view.entry?.partner ?? '' : view.row.date
  return [...list].sort((a, b) => {
    const left = key(a)
    const right = key(b)
    return typeof left === 'number' && typeof right === 'number' ? left - right : String(left).localeCompare(String(right), locale.value)
  })
})

/** Načtené stránky seznamu způsobilých řádků (průběh u velké skupiny); zavřený výběr čtení ukončí. */
const scanned = ref(0)
let alive = true
onBeforeUnmount(() => { alive = false })
async function loadEligible() {
  const ids = new Set<string>()
  let position: string | null = null
  do {
    const page = await nonprofitTaxJ6Api.sourceGroupRows(props.supplierId, props.periodId, props.draftId, props.group.key, true, position)
    if (!alive) return
    for (const row of page.rows) if (row.exception === null) ids.add(row.source_id)
    scanned.value += page.rows.length
    position = page.after !== position ? page.after : null
  } while (position)
  eligible.value = ids
  choice.value = props.selected ? new Set([...props.selected].filter(id => ids.has(id))) : new Set(ids)
}
async function load(position: string | null) {
  const current = ++ticket
  loading.value = true
  try {
    const page = await nonprofitTaxJ6Api.draftSource(props.supplierId, props.periodId, props.draftId, position, PAGE_LIMIT,
      { group: props.group.key, decided: 'no' })
    if (current !== ticket) return
    views.value = sourceViews(page)
    after.value = page.after
    cursor.value = position
  } catch (value) {
    if (current === ticket) emit('failed', value)
  } finally {
    if (current === ticket) loading.value = false
  }
}
function toggle(id: string, on: boolean) {
  const next = new Set(choice.value)
  if (on) next.add(id)
  else next.delete(id)
  choice.value = next
}
function pageAll(on: boolean) {
  const next = new Set(choice.value)
  for (const view of shown.value) {
    if (on) next.add(view.row.id)
    else next.delete(view.row.id)
  }
  choice.value = next
}
/** Celá skupina do PICK_ALL_LIMIT řádků: všechny stránky podkladu s filtrem skupiny za sebou (průběh jako u seznamu). */
async function loadWhole() {
  const current = ++ticket
  loading.value = true
  const all: J6SourceView[] = []
  let position: string | null = null
  reading.value = 0
  try {
    do {
      const page = await nonprofitTaxJ6Api.draftSource(props.supplierId, props.periodId, props.draftId, position, PAGE_LIMIT, { group: props.group.key, decided: 'no' })
      if (current !== ticket || !alive) return
      all.push(...sourceViews(page))
      reading.value = all.length
      position = page.after !== position ? page.after : null
    } while (position)
    views.value = all
    whole.value = true
  } catch (value) {
    if (current === ticket) emit('failed', value)
  } finally {
    if (current === ticket) { loading.value = false; reading.value = null }
  }
}
async function next() {
  if (!after.value) return
  back.value.push(cursor.value)
  await load(after.value)
}
async function previous() {
  const position = back.value.pop()
  if (position === undefined) return
  await load(position)
}
function done() {
  emit('done', choice.value.size === eligible.value.size ? null : new Set(choice.value))
}
onMounted(async () => {
  try {
    await loadEligible()
    if (!alive) return
    if (undecided.value <= PICK_ALL_LIMIT) await loadWhole()
    else await load(null)
  } catch (value) {
    loading.value = false
    emit('failed', value)
  }
})
</script>

<template>
  <section class="space-y-3" data-test="group-row-picker">
    <p class="text-sm text-neutral-600">{{ t('nonprofitTaxJ6.groups.pickHint') }}</p>
    <div class="flex flex-wrap items-end justify-between gap-2">
      <p class="text-sm" data-test="group-pick-count">{{ t('nonprofitTaxJ6.groups.pickCount', { count: choice.size, total: eligible.size }) }}</p>
      <label class="flex flex-col text-xs text-neutral-600">{{ t('nonprofitTaxJ6.groups.pickSearch') }}
        <input v-model="search" type="search" data-test="group-pick-search" maxlength="200" :class="formInput" class="mt-1 h-9 min-w-[12rem]" :placeholder="t('nonprofitTaxJ6.groups.pickSearchPlaceholder')" />
      </label>
      <label class="flex flex-col text-xs text-neutral-600">{{ t(whole ? 'nonprofitTaxJ6.groups.sortAll' : 'nonprofitTaxJ6.groups.sort') }}
        <select v-model="sort" data-test="group-pick-sort" :class="formInput" class="mt-1 h-9">
          <option v-for="value in (['date', 'document', 'partner', 'amount'] as const)" :key="value" :value="value">{{ t('nonprofitTaxJ6.groups.sorts.' + value) }}</option>
        </select>
      </label>
    </div>
    <div class="flex flex-wrap gap-2">
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="group-pick-page-all" :disabled="!shown.length" @click="pageAll(true)">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t(whole ? 'nonprofitTaxJ6.groups.shownPick' : 'nonprofitTaxJ6.groups.pagePick') }}
      </button>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="group-pick-page-none" :disabled="!shown.length" @click="pageAll(false)">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t(whole ? 'nonprofitTaxJ6.groups.shownUnpick' : 'nonprofitTaxJ6.groups.pageUnpick') }}
      </button>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="group-pick-none" :disabled="!choice.size" @click="choice = new Set()">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.trash" /></svg>{{ t('nonprofitTaxJ6.groups.unpickAll') }}
      </button>
    </div>
    <p v-if="loading" class="text-sm text-neutral-600" data-test="group-pick-loading">{{ reading !== null ? t('nonprofitTaxJ6.groups.pickReading', { count: reading, total: undecided }) : eligible.size || !scanned ? t('nonprofitTaxJ6.loading') : t('nonprofitTaxJ6.groups.pickScanning', { count: scanned, total: group.rows - group.decided }) }}</p>
    <p v-else-if="!shown.length" data-test="group-pick-empty" class="rounded-lg border border-neutral-200 bg-surface p-3 text-sm text-neutral-600">
      {{ t(search.trim() ? 'nonprofitTaxJ6.source.noMatch' : after ? 'nonprofitTaxJ6.source.continueSearch' : 'nonprofitTaxJ6.groups.pickEmpty') }}
    </p>
    <ul v-else class="divide-y divide-neutral-100 rounded-lg border border-neutral-200 bg-surface">
      <li v-for="view in shown" :key="view.row.id" data-test="group-pick-row">
        <label class="flex cursor-pointer items-start gap-3 p-3 text-sm hover:bg-neutral-50">
          <input type="checkbox" class="mt-1" :checked="choice.has(view.row.id)" :data-test="'group-pick-' + view.row.id" @change="toggle(view.row.id, ($event.target as HTMLInputElement).checked)" />
          <span class="min-w-0 flex-1">
            <span class="flex flex-wrap items-baseline justify-between gap-2">
              <strong>{{ view.entry?.document_no || (view.entry ? '—' : t('nonprofitTaxJ6.source.entryMissing')) }}</strong>
              <span class="font-mono whitespace-nowrap">{{ money(locale, view.row.amount_cents) }}</span>
            </span>
            <span class="block text-xs text-neutral-600">{{ [dateLabel(locale, view.row.date), view.entry?.partner, view.entry?.description].filter(Boolean).join(' · ') }}</span>
          </span>
        </label>
      </li>
    </ul>
    <p v-if="!whole && !loading" data-test="group-pick-paged" class="text-xs text-neutral-500">{{ t('nonprofitTaxJ6.groups.pickPaged', { limit: PICK_ALL_LIMIT }) }}</p>
    <div v-if="!whole" class="flex flex-wrap gap-2">
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading || !back.length" @click="previous"><svg class="h-4 w-4 shrink-0 rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.previous') }}</button>
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" :disabled="loading || !after" @click="next"><svg class="h-4 w-4 shrink-0 -rotate-90" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.chevron" /></svg>{{ t('nonprofitTaxJ6.next') }}</button>
    </div>
    <p class="text-xs text-neutral-500">{{ t('nonprofitTaxJ6.source.liveContext') }}</p>
    <div class="flex flex-wrap justify-end gap-2 border-t border-neutral-200 pt-3">
      <button type="button" class="whitespace-nowrap" :class="btnOutline('neutral')" data-test="group-pick-cancel" @click="emit('cancel')">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.x" /></svg>{{ t('nonprofitTaxJ6.cancel') }}
      </button>
      <button type="button" class="whitespace-nowrap" :class="btnFilled('primary')" data-test="group-pick-done" :disabled="loading || !choice.size" @click="done">
        <svg class="h-4 w-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path :d="ICONS.check" /></svg>{{ t('nonprofitTaxJ6.groups.pickDone') }}
      </button>
    </div>
  </section>
</template>
