<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import ClientSearchSelect from '@/components/ui/ClientSearchSelect.vue'
import { apiErrorMessage } from '@/api/errors'
import { clientsApi, type Client, type ClientMergeIssue, type ClientMergePlan } from '@/api/clients'
import { useToast } from '@/composables/useToast'

/**
 * Sloučení duplicitních karet partnera: vybraná karta zůstává, ostatní se do ní sloučí
 * (doklady, zápočty, bankovní účty, kontakty… přejdou na ni, sloučené karty se archivují).
 * Před potvrzením ukáže náhled po kartách: kolik vazeb se přesune, které údaje se doplní
 * a co sloučení brání. Ze skupiny duplicit (`cards`) i z detailu karty (`searchable`:
 * druhou kartu uživatel vyhledá).
 */
type Card = { id: number; company_name: string; ic: string | null; dic: string | null; archived?: boolean }

const props = withDefaults(defineProps<{
  cards: Card[]
  /** Detail karty: druhou kartu ke sloučení vybere uživatel vyhledáním. */
  searchable?: boolean
}>(), { searchable: false })
const emit = defineEmits<{ (e: 'close'): void; (e: 'merged', targetId: number): void }>()

const { t, te } = useI18n()
const toast = useToast()

const picked = ref<Card | null>(null)
const pickedId = ref<number | null>(null)
const all = computed<Card[]>(() => {
  const list = [...props.cards]
  if (picked.value && !list.some(c => c.id === picked.value?.id)) list.push(picked.value)
  return list
})
const targetId = ref<number | null>(null)
const selected = ref<Set<number>>(new Set())
const plans = ref<ClientMergePlan[]>([])
const loading = ref(false)
const merging = ref(false)
const error = ref<string | null>(null)

function defaultTarget(): number | null {
  const active = all.value.filter(c => !c.archived)
  return (active[0] ?? all.value[0])?.id ?? null
}

function onPicked(client: Client | null): void {
  picked.value = client ? { id: client.id, company_name: client.company_name, ic: client.ic ?? null, dic: client.dic ?? null, archived: !!client.archived_at } : null
  resetSelection()
}

function resetSelection(): void {
  if (targetId.value === null || !all.value.some(c => c.id === targetId.value)) targetId.value = defaultTarget()
  selected.value = new Set(all.value.filter(c => c.id !== targetId.value).map(c => c.id))
}

const sources = computed(() => all.value.filter(c => c.id !== targetId.value && selected.value.has(c.id)))

function toggle(id: number): void {
  const next = new Set(selected.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  selected.value = next
}

let version = 0
async function loadPreview(): Promise<void> {
  const current = ++version
  error.value = null
  plans.value = []
  if (targetId.value === null || sources.value.length === 0) return
  loading.value = true
  try {
    const result = await Promise.all(sources.value.map(s => clientsApi.mergePreview(targetId.value as number, s.id)))
    if (current === version) plans.value = result
  } catch (e) {
    if (current === version) error.value = apiErrorMessage(e)
  } finally {
    if (current === version) loading.value = false
  }
}

watch(targetId, () => {
  selected.value = new Set(all.value.filter(c => c.id !== targetId.value).map(c => c.id))
})
watch(selected, () => { void loadPreview() })
onMounted(() => { resetSelection() })

const canMerge = computed(() => plans.value.length > 0 && plans.value.length === sources.value.length && plans.value.every(p => p.can_merge))

function tableLabel(table: string): string {
  const key = `client.merge.table.${table}`
  return te(key) ? t(key) : table
}

function fieldLabel(field: string): string {
  const key = `client.merge.field.${field}`
  return te(key) ? t(key) : field
}

function issueText(issue: ClientMergeIssue): string {
  const key = `client.merge.issue.${issue.code}`
  if (!te(key)) return issue.message
  const params = { ...(issue.params ?? {}) } as Record<string, string | number>
  if (typeof params.table === 'string') params.table = tableLabel(params.table)
  if (typeof params.field === 'string') params.field = fieldLabel(params.field)
  return t(key, params)
}

async function merge(): Promise<void> {
  if (targetId.value === null || !canMerge.value) return
  merging.value = true
  error.value = null
  let done = 0
  try {
    for (const s of sources.value) {
      await clientsApi.merge(targetId.value, s.id)
      done++
    }
    toast.success(t('client.merge.done', { count: done }))
    emit('merged', targetId.value)
  } catch (e) {
    error.value = apiErrorMessage(e)
    if (done > 0) emit('merged', targetId.value)
  } finally {
    merging.value = false
  }
}

const actions = computed<DialogAction[]>(() => [
  { key: 'cancel', label: t('common.cancel'), run: () => emit('close') },
  {
    key: 'merge', label: t('client.merge.confirm', { count: sources.value.length }), tier: 'primary', variant: 'warning', icon: 'link',
    disabled: !canMerge.value || merging.value || loading.value, loading: merging.value, run: merge,
    disabledReason: plans.value.some(p => !p.can_merge) ? t('client.merge.blocked') : undefined,
  },
])
</script>

<template>
  <Modal :title="t('client.merge.title')" width-class="max-w-3xl" @close="emit('close')">
    <p class="text-sm text-neutral-700">{{ t('client.merge.intro') }}</p>

    <div v-if="searchable" class="mt-3" data-test="client-merge-search">
      <label class="block text-xs font-medium text-neutral-600 mb-1">{{ t('client.merge.search_label') }}</label>
      <ClientSearchSelect v-model="pickedId" role="customers" teleport :placeholder="t('client.merge.search_placeholder')" @selected="onPicked" />
    </div>

    <table v-if="all.length > 1" class="mt-3 w-full text-sm" data-test="client-merge-cards">
      <thead>
        <tr class="text-left text-xs text-neutral-500">
          <th class="py-1 pr-3 font-medium">{{ t('client.merge.keep') }}</th>
          <th class="py-1 pr-3 font-medium">{{ t('client.merge.merge_col') }}</th>
          <th class="py-1 font-medium">{{ t('client.merge.card') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="c in all" :key="c.id" class="border-t border-neutral-100">
          <td class="py-1.5 pr-3">
            <input v-model="targetId" type="radio" name="client-merge-target" :value="c.id" :data-test="`client-merge-target-${c.id}`" />
          </td>
          <td class="py-1.5 pr-3">
            <input type="checkbox" :checked="c.id !== targetId && selected.has(c.id)" :disabled="c.id === targetId"
              :data-test="`client-merge-source-${c.id}`" @change="toggle(c.id)" />
          </td>
          <td class="py-1.5">
            <span class="font-medium">{{ c.company_name }}</span>
            <span class="ml-2 text-xs text-neutral-500">
              <template v-if="c.ic">{{ t('client.merge.ic', { value: c.ic }) }}</template>
              <template v-if="c.dic"> · {{ t('client.merge.dic', { value: c.dic }) }}</template>
            </span>
            <span v-if="c.archived" class="ml-2 rounded bg-neutral-100 px-1.5 py-0.5 text-xs text-neutral-600">{{ t('client.merge.archived') }}</span>
          </td>
        </tr>
      </tbody>
    </table>
    <p v-else-if="searchable" class="mt-3 text-sm text-neutral-500">{{ t('client.merge.pick_hint') }}</p>

    <div v-if="loading" class="mt-3 text-sm text-neutral-500">{{ t('client.merge.loading') }}</div>
    <div v-for="plan in plans" :key="plan.source.id" class="mt-3 rounded-lg border border-neutral-200 p-3" data-test="client-merge-plan">
      <div class="text-sm font-medium text-neutral-800">
        {{ t('client.merge.plan_title', { source: plan.source.company_name, target: plan.target.company_name }) }}
      </div>
      <ul v-if="plan.conflicts.length" class="mt-2 space-y-1" data-test="client-merge-conflicts">
        <li v-for="(c, i) in plan.conflicts" :key="i" class="text-sm text-danger-700">{{ issueText(c) }}</li>
      </ul>
      <table v-if="plan.references.length" class="mt-2 w-full text-sm">
        <thead>
          <tr class="text-left text-xs text-neutral-500">
            <th class="py-1 pr-3 font-medium">{{ t('client.merge.what') }}</th>
            <th class="py-1 pr-3 text-right font-medium">{{ t('client.merge.moved') }}</th>
            <th class="py-1 font-medium">{{ t('client.merge.note') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="r in plan.references" :key="r.table + r.column" class="border-t border-neutral-100">
            <td class="py-1 pr-3">{{ tableLabel(r.table) }}</td>
            <td class="py-1 pr-3 text-right tabular-nums">{{ r.rows }}</td>
            <td class="py-1 text-xs text-neutral-500">
              <template v-if="r.merged">{{ t('client.merge.merged_rows', { count: r.merged }) }}</template>
              <template v-if="r.discarded">{{ t('client.merge.discarded_rows', { count: r.discarded }) }}</template>
            </td>
          </tr>
        </tbody>
      </table>
      <p v-else class="mt-2 text-sm text-neutral-500">{{ t('client.merge.no_references') }}</p>
      <p v-if="Object.keys(plan.fill).length" class="mt-2 text-xs text-neutral-600">
        {{ t('client.merge.fill', { fields: Object.keys(plan.fill).map(fieldLabel).join(', ') }) }}
      </p>
      <ul v-if="plan.warnings.length" class="mt-2 space-y-1">
        <li v-for="(w, i) in plan.warnings" :key="i" class="text-xs text-warning-700">{{ issueText(w) }}</li>
      </ul>
    </div>

    <p class="mt-3 text-xs text-neutral-500">{{ t('client.merge.effect') }}</p>
    <p v-if="error" class="mt-2 text-sm text-danger-700" data-test="client-merge-error">{{ error }}</p>
    <DialogActions :actions="actions" />
  </Modal>
</template>
