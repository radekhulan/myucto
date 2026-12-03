<script setup lang="ts">
import { computed, onMounted, ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import TagChip from './TagChip.vue'
import {
  DEFAULT_TAG_COLOR, TAG_CATEGORIES, entityTagSettingsApi,
  type ManagedEntityTag, type TagCategory,
} from '@/api/entityTags'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { useDemoMode } from '@/composables/useDemoMode'
import { btnFilledSm, btnIconSm, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'

/**
 * Nastavení → Štítky: firemní číselník štítků s barvou a kategoriemi. Kategorie určuje,
 * u kterých záznamů se štítek nabízí; odebraná kategorie odebere štítek i z jejích záznamů.
 */
const props = defineProps<{ canWrite: boolean }>()
const { t } = useI18n()
const toast = useToast()
const { blockDemoMutation } = useDemoMode()
const uid = useId()

const PALETTE = ['#64748b', '#dc2626', '#ea580c', '#ca8a04', '#16a34a', '#0d9488', '#2563eb', '#7c3aed', '#db2777', '#78350f']

interface Draft { name: string; color: string; categories: TagCategory[] }
const tags = ref<ManagedEntityTag[]>([])
const loading = ref(true)
const busy = ref(false)
const search = ref('')
const creating = ref<Draft | null>(null)
const editingId = ref<number | null>(null)
const draft = ref<Draft>(emptyDraft())
const errors = ref<Record<string, string[]>>({})

const visible = computed(() => {
  const q = search.value.trim().toLowerCase()
  return q === '' ? tags.value : tags.value.filter(tag => tag.name.toLowerCase().includes(q))
})

function emptyDraft(): Draft {
  return { name: '', color: DEFAULT_TAG_COLOR, categories: [...TAG_CATEGORIES] }
}

async function load() {
  loading.value = true
  try {
    tags.value = await entityTagSettingsApi.list()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    loading.value = false
  }
}

function startCreate() {
  editingId.value = null
  errors.value = {}
  creating.value = emptyDraft()
}

function startEdit(tag: ManagedEntityTag) {
  creating.value = null
  errors.value = {}
  editingId.value = tag.id
  draft.value = { name: tag.name, color: tag.color, categories: [...tag.categories] }
}

function cancel() {
  creating.value = null
  editingId.value = null
  errors.value = {}
}

function fieldErrors(e: unknown): Record<string, string[]> {
  const fields = (e as { response?: { data?: { error?: { fields?: Record<string, string[]> } } } })?.response?.data?.error?.fields
  return fields ?? {}
}

async function saveCreate() {
  if (!creating.value || blockDemoMutation()) return
  busy.value = true
  errors.value = {}
  try {
    await entityTagSettingsApi.create({ ...creating.value, name: creating.value.name.trim() })
    creating.value = null
    toast.success(t('entity_tags.manage.created'))
    await load()
  } catch (e) {
    errors.value = fieldErrors(e)
    if (!Object.keys(errors.value).length) toast.error(apiErrorMessage(e))
  } finally {
    busy.value = false
  }
}

async function saveEdit(tag: ManagedEntityTag) {
  if (blockDemoMutation()) return
  const removed = tag.categories.filter(category => !draft.value.categories.includes(category))
  if (removed.length) {
    const usage = await entityTagSettingsApi.get(tag.id).then(detail => detail.usage).catch(() => null)
    const affected = usage ? removed.reduce((sum, category) => sum + (usage[category] ?? 0), 0) : 0
    const categories = removed.map(category => t(`entity_tags.categories.${category}`)).join(', ')
    // Neznámý počet (počty se nenačetly) je potřeba potvrdit stejně jako známé použití.
    const message = usage === null
      ? t('entity_tags.manage.remove_categories_confirm_unknown', { name: tag.name, categories })
      : affected > 0 ? t('entity_tags.manage.remove_categories_confirm', { name: tag.name, count: affected, categories }) : null
    if (message !== null && !window.confirm(message)) return
  }
  busy.value = true
  errors.value = {}
  try {
    await entityTagSettingsApi.update(tag.id, { ...draft.value, name: draft.value.name.trim() })
    editingId.value = null
    toast.success(t('entity_tags.manage.updated'))
    await load()
  } catch (e) {
    errors.value = fieldErrors(e)
    if (!Object.keys(errors.value).length) toast.error(apiErrorMessage(e))
  } finally {
    busy.value = false
  }
}

async function remove(tag: ManagedEntityTag) {
  if (blockDemoMutation()) return
  const usage = await entityTagSettingsApi.get(tag.id).then(detail => detail.usage).catch(() => null)
  const count = usage ? Object.values(usage).reduce((sum, n) => sum + n, 0) : 0
  const message = count > 0
    ? t('entity_tags.manage.delete_confirm_used', { name: tag.name, count })
    : t('entity_tags.manage.delete_confirm', { name: tag.name })
  if (!window.confirm(message)) return
  busy.value = true
  try {
    await entityTagSettingsApi.remove(tag.id)
    toast.success(t('entity_tags.manage.deleted'))
    await load()
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    busy.value = false
  }
}

function toggleCategory(target: Draft, category: TagCategory) {
  target.categories = target.categories.includes(category)
    ? target.categories.filter(item => item !== category)
    : TAG_CATEGORIES.filter(item => item === category || target.categories.includes(item))
}

onMounted(load)
</script>

<template>
  <section class="space-y-3" data-test="entity-tag-manager">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div>
        <h3 class="text-sm font-semibold text-neutral-700">{{ t('entity_tags.manage.title') }}</h3>
        <p class="text-xs text-neutral-500 mt-0.5">{{ t('entity_tags.manage.hint') }}</p>
      </div>
      <div class="flex flex-wrap items-center gap-2">
        <input v-if="tags.length > 8" v-model="search" type="search" :placeholder="t('entity_tags.manage.search')" :aria-label="t('entity_tags.manage.search')"
          class="h-8 w-48 px-2 border border-neutral-300 rounded-md text-sm" />
        <button v-if="props.canWrite && !creating" type="button" :class="btnOutlineSm('primary')" class="whitespace-nowrap" data-test="entity-tag-new" @click="startCreate">
          <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.plus" /></svg>
          {{ t('entity_tags.manage.new') }}
        </button>
      </div>
    </div>

    <div v-if="creating" class="rounded-md border border-primary-500/30 bg-primary-50/40 p-3 space-y-3" data-test="entity-tag-create-form">
      <div class="grid grid-cols-1 md:grid-cols-[1fr_auto] gap-3">
        <label class="text-xs font-medium text-neutral-700">{{ t('entity_tags.manage.name') }}
          <input v-model="creating.name" maxlength="64" required class="mt-1 w-full h-9 px-3 border border-neutral-300 rounded-md text-sm bg-surface" data-test="entity-tag-name" />
          <span v-if="errors.name" class="block mt-1 text-danger-500">{{ errors.name[0] }}</span>
        </label>
        <div class="text-xs font-medium text-neutral-700">{{ t('entity_tags.manage.color') }}
          <div class="mt-1 flex flex-wrap items-center gap-1.5">
            <button v-for="color in PALETTE" :key="color" type="button" class="w-6 h-6 rounded-full ring-offset-1 ring-offset-surface"
              :class="creating.color === color ? 'ring-2 ring-primary-500' : ''" :style="{ backgroundColor: color }"
              :aria-label="color" :aria-pressed="creating.color === color" @click="creating.color = color" />
            <input v-model="creating.color" type="color" class="w-8 h-7 border border-neutral-300 rounded-md" :aria-label="t('entity_tags.manage.custom_color')" />
          </div>
          <span v-if="errors.color" class="block mt-1 text-danger-500">{{ errors.color[0] }}</span>
        </div>
      </div>
      <fieldset>
        <legend class="text-xs font-medium text-neutral-700 mb-1">{{ t('entity_tags.manage.categories') }}</legend>
        <div class="flex flex-wrap gap-x-4 gap-y-1">
          <label v-for="category in TAG_CATEGORIES" :key="category" class="inline-flex items-center gap-1.5 text-sm">
            <input type="checkbox" class="rounded border-neutral-300 text-primary-600" :checked="creating.categories.includes(category)"
              @change="toggleCategory(creating, category)" />
            {{ t(`entity_tags.categories.${category}`) }}
          </label>
        </div>
        <span v-if="errors.categories" class="block mt-1 text-xs text-danger-500">{{ errors.categories[0] }}</span>
      </fieldset>
      <div class="flex flex-wrap items-center gap-2">
        <TagChip :name="creating.name.trim() || t('entity_tags.manage.preview')" :color="creating.color" />
        <div class="flex flex-wrap items-center gap-2 ml-auto">
          <button type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap" :disabled="busy" @click="cancel">
            <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.x" /></svg>
            {{ t('common.cancel') }}
          </button>
          <button type="button" :class="btnFilledSm('primary')" class="whitespace-nowrap" :disabled="busy || !creating.name.trim() || !creating.categories.length"
            data-test="entity-tag-create" @click="saveCreate">
            <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.check" /></svg>
            {{ t('entity_tags.manage.create') }}
          </button>
        </div>
      </div>
    </div>

    <p v-if="loading" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <p v-else-if="!tags.length && !creating" class="text-sm text-neutral-500">{{ t('entity_tags.manage.empty') }}</p>
    <ul v-else class="divide-y divide-neutral-100 rounded-md border border-neutral-200">
      <li v-for="tag in visible" :key="tag.id" class="px-3 py-2" :data-test="`entity-tag-${tag.id}`">
        <div v-if="editingId !== tag.id" class="flex flex-wrap items-center gap-2">
          <TagChip :name="tag.name" :color="tag.color" />
          <span class="flex flex-wrap gap-1 text-xs text-neutral-500">
            <span v-for="category in tag.categories" :key="category" class="px-1.5 py-0.5 rounded bg-neutral-100 text-neutral-600">{{ t(`entity_tags.categories.${category}`) }}</span>
          </span>
          <div v-if="props.canWrite" class="flex items-center gap-1 ml-auto">
            <button type="button" :class="btnIconSm('neutral')" :title="t('entity_tags.manage.edit')" :aria-label="t('entity_tags.manage.edit')" :disabled="busy" @click="startEdit(tag)">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit" /></svg>
            </button>
            <button type="button" :class="btnIconSm('danger')" :title="t('entity_tags.manage.delete')" :aria-label="t('entity_tags.manage.delete')" :disabled="busy" @click="remove(tag)">
              <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.trash" /></svg>
            </button>
          </div>
        </div>
        <div v-else class="space-y-3 py-1">
          <div class="grid grid-cols-1 md:grid-cols-[1fr_auto] gap-3">
            <label class="text-xs font-medium text-neutral-700">{{ t('entity_tags.manage.name') }}
              <input v-model="draft.name" :id="`${uid}-name-${tag.id}`" maxlength="64" required class="mt-1 w-full h-9 px-3 border border-neutral-300 rounded-md text-sm bg-surface" />
              <span v-if="errors.name" class="block mt-1 text-danger-500">{{ errors.name[0] }}</span>
            </label>
            <div class="text-xs font-medium text-neutral-700">{{ t('entity_tags.manage.color') }}
              <div class="mt-1 flex flex-wrap items-center gap-1.5">
                <button v-for="color in PALETTE" :key="color" type="button" class="w-6 h-6 rounded-full ring-offset-1 ring-offset-surface"
                  :class="draft.color === color ? 'ring-2 ring-primary-500' : ''" :style="{ backgroundColor: color }"
                  :aria-label="color" :aria-pressed="draft.color === color" @click="draft.color = color" />
                <input v-model="draft.color" type="color" class="w-8 h-7 border border-neutral-300 rounded-md" :aria-label="t('entity_tags.manage.custom_color')" />
              </div>
            </div>
          </div>
          <fieldset>
            <legend class="text-xs font-medium text-neutral-700 mb-1">{{ t('entity_tags.manage.categories') }}</legend>
            <div class="flex flex-wrap gap-x-4 gap-y-1">
              <label v-for="category in TAG_CATEGORIES" :key="category" class="inline-flex items-center gap-1.5 text-sm">
                <input type="checkbox" class="rounded border-neutral-300 text-primary-600" :checked="draft.categories.includes(category)"
                  @change="toggleCategory(draft, category)" />
                {{ t(`entity_tags.categories.${category}`) }}
              </label>
            </div>
            <span v-if="errors.categories" class="block mt-1 text-xs text-danger-500">{{ errors.categories[0] }}</span>
          </fieldset>
          <div class="flex flex-wrap items-center gap-2">
            <TagChip :name="draft.name.trim() || tag.name" :color="draft.color" />
            <div class="flex flex-wrap items-center gap-2 ml-auto">
              <button type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap" :disabled="busy" @click="cancel">
                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.x" /></svg>
                {{ t('common.cancel') }}
              </button>
              <button type="button" :class="btnFilledSm('primary')" class="whitespace-nowrap" :disabled="busy || !draft.name.trim() || !draft.categories.length" @click="saveEdit(tag)">
                <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.check" /></svg>
                {{ t('common.save') }}
              </button>
            </div>
          </div>
        </div>
      </li>
    </ul>
  </section>
</template>
