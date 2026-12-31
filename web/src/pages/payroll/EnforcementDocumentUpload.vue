<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { documentsApi, type DocItem } from '@/api/documents'
import { btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import { useToast } from '@/composables/useToast'

const emit = defineEmits<{ uploaded: [document: DocItem] }>()
const { t } = useI18n()
const toast = useToast()
const input = ref<HTMLInputElement | null>(null)
const uploading = ref(false)

async function upload(event: Event) {
  const element = event.target as HTMLInputElement
  const file = element.files?.[0]
  element.value = ''
  if (!file) return
  uploading.value = true
  try {
    const result = await documentsApi.upload([file], { zipMode: 'keep' })
    const id = result.root_ids?.[0]
    if (id === undefined) {
      toast.error(t('payroll.enforcement.document_upload_failed'))
      return
    }
    emit('uploaded', await documentsApi.get(id))
  } catch (error: any) {
    toast.error(error?.response?.data?.error?.message || t('payroll.enforcement.document_upload_failed'))
  } finally {
    uploading.value = false
  }
}
</script>

<template>
  <div class="mt-2 flex flex-wrap items-center gap-2 text-xs text-neutral-500">
    <input ref="input" type="file" accept="application/pdf,image/*,.zfo" class="hidden" data-test="enforcement-document-file" @change="upload">
    <button type="button" :class="btnOutlineSm('primary')" :disabled="uploading" data-test="enforcement-document-upload" @click="input?.click()">
      <svg class="h-4 w-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.upload" /></svg>
      {{ uploading ? t('linked_documents.uploading') : t('payroll.enforcement.document_upload') }}
    </button>
    <span>{{ t('payroll.enforcement.document_upload_hint') }}</span>
  </div>
</template>
