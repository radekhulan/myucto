<script setup lang="ts">
import { ref, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import TagInput from '@/components/documents/TagInput.vue'
import TagChip from './TagChip.vue'
import { setEntityTags, type EntityTag } from '@/api/entityTags'
import { apiErrorMessage } from '@/api/errors'
import { useToast } from '@/composables/useToast'
import { btnFilled, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'

/**
 * Štítky na detailu klienta, zakázky nebo nabídky. Ukládají se samostatnou akcí
 * (`POST /api/{resource}/{id}/tags`) bez úpravy ostatních polí, stejně jako u faktury.
 */
const props = defineProps<{ resource: 'clients' | 'projects' | 'sales-quotes'; entityId: number; tags?: EntityTag[] | null; canEdit: boolean }>()
const emit = defineEmits<{ (e: 'update:tags', tags: EntityTag[]): void }>()
const { t } = useI18n()
const toast = useToast()
const inputId = useId()
const editing = ref(false)
const saving = ref(false)
const draft = ref<string[]>([])

function start() {
  draft.value = (props.tags ?? []).map(tag => tag.name)
  editing.value = true
}

async function save() {
  saving.value = true
  try {
    emit('update:tags', await setEntityTags(props.resource, props.entityId, draft.value))
    editing.value = false
    toast.success(t('entity_tags.saved'))
  } catch (e) {
    toast.error(apiErrorMessage(e))
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div v-if="tags?.length || canEdit" data-test="entity-tags">
    <div v-if="!editing" class="flex flex-wrap items-center gap-1">
      <TagChip v-for="tag in tags ?? []" :key="tag.id" :name="tag.name" :color="tag.color" />
      <button v-if="canEdit" type="button" class="cursor-pointer text-xs text-primary-700 hover:underline whitespace-nowrap"
        data-test="entity-tags-edit" @click="start">
        {{ tags?.length ? t('entity_tags.edit') : t('entity_tags.add') }}
      </button>
    </div>
    <div v-else class="flex flex-wrap items-start gap-2">
      <label :for="inputId" class="sr-only">{{ t('entity_tags.label') }}</label>
      <TagInput v-model="draft" :resource="resource" :input-id="inputId" :autofocus="true" :known="tags ?? []" class="w-full sm:w-96" />
      <div class="flex flex-wrap items-center gap-2">
        <button type="button" :class="btnOutlineSm('neutral')" class="whitespace-nowrap" :disabled="saving" @click="editing = false">
          <svg class="h-3.5 w-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.x" /></svg>
          {{ t('common.cancel') }}
        </button>
        <button type="button" :class="btnFilled('primary')" class="whitespace-nowrap" :disabled="saving" data-test="entity-tags-save" @click="save">
          <svg class="h-4 w-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" :d="ICONS.check" /></svg>
          {{ t('entity_tags.save') }}
        </button>
      </div>
    </div>
  </div>
</template>
