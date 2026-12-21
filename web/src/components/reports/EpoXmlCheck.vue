<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { epoSubmissionsApi, type EpoXmlCheck } from '@/api/epoSubmissions'
import { apiErrorMessage } from '@/api/errors'
import { btnOutline } from '@/components/ui/buttonStyles'

const { t } = useI18n()
const pending = ref(false)
const result = ref<EpoXmlCheck>()
const error = ref('')
const fileInput = ref<HTMLInputElement>()
const fileName = ref('')
async function check(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
  fileName.value = file?.name ?? ''
  result.value = undefined
  error.value = ''
  if (!file) return
  if (file.size === 0 || file.size > 16 * 1024 * 1024) {
    error.value = t('reports.submissions.xmlCheck.size')
    return
  }
  pending.value = true
  try {
    result.value = await epoSubmissionsApi.checkXml(file)
  } catch (e) {
    error.value = apiErrorMessage(e, t('reports.submissions.xmlCheck.error'))
  } finally {
    pending.value = false
  }
}
</script>

<template>
  <details class="rounded-lg border border-neutral-200 bg-surface p-3 text-sm" data-testid="epo-xml-check">
    <summary class="cursor-pointer font-medium">{{ t('reports.submissions.xmlCheck.title') }}</summary>
    <p class="mt-2 text-neutral-600">{{ t('reports.submissions.xmlCheck.help') }}</p>
    <input ref="fileInput" class="hidden" type="file" accept=".xml,application/xml,text/xml" @change="check" />
    <button type="button" class="mt-3" :class="btnOutline('primary')" :disabled="pending" @click="fileInput?.click()">{{ t('reports.submissions.xmlCheck.choose') }}</button>
    <span v-if="fileName" class="ml-3 break-all text-neutral-600">{{ fileName }}</span>
    <div aria-live="polite" class="mt-2 break-words">
      <span v-if="pending">{{ t('reports.submissions.xmlCheck.checking') }}</span>
      <span v-else-if="error" class="text-danger-600">{{ error }}</span>
      <template v-else-if="result">
        <p v-if="result.code" class="font-medium">{{ result.code }} · {{ result.title }}</p>
        <p v-if="result.version" class="text-xs text-neutral-500">{{ t('reports.submissions.xmlCheck.schema', { version: result.version, date: result.date }) }}</p>
        <p :class="result.status === 'passed' ? 'text-success-800' : 'text-danger-600'">{{ t('reports.submissions.xmlCheck.' + result.status) }}</p>
        <ol v-if="result.errors.length" class="list-decimal pl-5 text-xs">
          <li v-for="(message, index) in result.errors" :key="index">{{ message }}</li>
        </ol>
      </template>
    </div>
  </details>
</template>
