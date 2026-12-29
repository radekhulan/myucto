<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { payrollApi, type PayrollPersonListItem } from '@/api/payroll'
import { MAX_DECLARATION_PEOPLE } from '@/api/payrollTaxpayerDeclarations'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { personalNumberLabel } from '@/pages/payroll/employmentLifecycleUi'

const selected = defineModel<Map<number, string>>({ required: true })
const { t } = useI18n()
const pageSize = 25
const search = ref('')
const query = ref('')
const page = ref(1)
const total = ref(0)
const people = ref<PayrollPersonListItem[]>([])
const loading = ref(false)
const failed = ref(false)
const unselectedOnPage = computed(() => people.value.filter(person => !selected.value.has(person.id)))
const atLimit = computed(() => selected.value.size >= MAX_DECLARATION_PEOPLE)

async function load(targetPage: number) {
  if (loading.value) return
  loading.value = true
  failed.value = false
  try {
    const result = await payrollApi.peoplePage({ limit: pageSize, offset: (targetPage - 1) * pageSize, q: query.value })
    page.value = targetPage
    total.value = result.total
    people.value = result.items
  } catch {
    people.value = []
    total.value = 0
    failed.value = true
  } finally {
    loading.value = false
  }
}

function searchPeople() {
  if (loading.value) return
  query.value = search.value.trim()
  void load(1)
}

function personLabel(person: PayrollPersonListItem): string {
  const employment = person.employment_refs.find(item => item.is_primary) ?? person.employment_refs[0]
  const number = personalNumberLabel(t, employment?.code)
  return number ? `${person.full_name} (${number})` : person.full_name
}

function toggle(id: number, name: string, checked: boolean) {
  const next = new Map(selected.value)
  if (checked && !atLimit.value) next.set(id, name)
  if (!checked) next.delete(id)
  selected.value = next
}

function selectPage() {
  const next = new Map(selected.value)
  for (const person of unselectedOnPage.value) {
    if (next.size >= MAX_DECLARATION_PEOPLE) break
    next.set(person.id, personLabel(person))
  }
  selected.value = next
}

onMounted(() => { void load(page.value) })
</script>

<template>
  <div class="space-y-2">
    <div class="flex flex-wrap items-end gap-2">
      <label class="min-w-0 flex-1 text-sm font-medium text-neutral-700">
        {{ t('payroll.taxpayer_declaration.find_people') }}
        <input
          v-model="search"
          type="search"
          class="mt-1 block h-9 w-full rounded-md border border-neutral-300 bg-surface px-3 text-sm"
          data-test="taxpayer-declaration-search"
          :disabled="loading"
          @keydown.enter.prevent="searchPeople"
        >
      </label>
      <button type="button" class="whitespace-nowrap" :class="btnOutlineSm('neutral')" :disabled="loading" @click="searchPeople">
        <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.search" /></svg>
        {{ t('payroll.taxpayer_declaration.search') }}
      </button>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-2">
      <p class="text-sm text-neutral-700" aria-live="polite" data-test="taxpayer-declaration-selected-count">
        {{ t('payroll.taxpayer_declaration.selected', { count: selected.size, limit: MAX_DECLARATION_PEOPLE }) }}
      </p>
      <div class="flex flex-wrap gap-2">
        <button
          type="button"
          class="whitespace-nowrap"
          :class="btnOutlineSm('neutral')"
          :disabled="loading || unselectedOnPage.length === 0 || atLimit"
          @click="selectPage"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t('payroll.taxpayer_declaration.select_page') }}
        </button>
        <button
          type="button"
          class="whitespace-nowrap"
          :class="btnOutlineSm('neutral')"
          :disabled="selected.size === 0"
          @click="selected = new Map()"
        >
          <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          {{ t('payroll.taxpayer_declaration.clear_selection') }}
        </button>
      </div>
    </div>

    <details v-if="selected.size" class="rounded-lg border border-neutral-200 text-sm">
      <summary class="cursor-pointer px-3 py-2 text-neutral-700">{{ t('payroll.taxpayer_declaration.view_selection') }}</summary>
      <ul class="max-h-40 divide-y divide-neutral-200 overflow-y-auto border-t border-neutral-200">
        <li v-for="[id, name] in selected" :key="id" class="flex items-center justify-between gap-2 px-3 py-1.5">
          <span class="min-w-0 break-words">{{ name }}</span>
          <button type="button" class="whitespace-nowrap" :class="btnOutlineSm('neutral')" :aria-label="t('payroll.taxpayer_declaration.remove_person', { name })" @click="toggle(id, name, false)">
            <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.x" /></svg>
          </button>
        </li>
      </ul>
    </details>

    <p v-if="loading" role="status" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <p v-else-if="failed" role="alert" class="text-sm text-danger-700">{{ t('payroll.person_search.load_failed') }}</p>
    <p v-else-if="people.length === 0" class="text-sm text-neutral-500">{{ t('payroll.person_search.no_results') }}</p>
    <div v-else class="rounded-lg border border-neutral-200">
      <ul class="max-h-52 divide-y divide-neutral-200 overflow-y-auto">
        <li v-for="person in people" :key="person.id">
          <label class="flex items-center gap-2 px-3 py-2 text-sm text-neutral-800">
            <input
              type="checkbox"
              class="rounded border-neutral-300 text-payroll-600"
              :checked="selected.has(person.id)"
              :disabled="atLimit && !selected.has(person.id)"
              :data-test="`taxpayer-declaration-pick-${person.id}`"
              @change="toggle(person.id, personLabel(person), ($event.target as HTMLInputElement).checked)"
            >
            <span class="min-w-0 break-words">{{ personLabel(person) }}</span>
          </label>
        </li>
      </ul>
      <PaginationBar :page="page" :per-page="pageSize" :total="total" embedded @update:page="load" />
    </div>
  </div>
</template>
