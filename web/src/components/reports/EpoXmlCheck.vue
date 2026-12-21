<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { epoSubmissionsApi, type EpoXmlCheck } from '@/api/epoSubmissions'
import { apiErrorMessage } from '@/api/errors'

const { t } = useI18n()
const pending = ref(false)
const result = ref<EpoXmlCheck>()
const error = ref('')
async function check(event: Event) {
  const input = event.target as HTMLInputElement
  const file = input.files?.[0]
  input.value = ''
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
    <input class="mt-3 max-w-full" type="file" accept=".xml,application/xml,text/xml" :disabled="pending"
      :aria-label="t('reports.submissions.xmlCheck.title')" @change="check" />
    <div aria-live="polite" class="mt-2 break-words">
      <span v-if="pending">{{ t('reports.submissions.xmlCheck.checking') }}</span>
      <span v-else-if="error" class="text-danger-600">{{ error }}</span>
      <template v-else-if="result">
        <p v-if="result.code" class="font-medium">{{ result.code }} {{ result.title }} {{ result.version }} {{ result.date }}</p>
        <p :class="result.status === 'passed' ? 'text-success-700' : 'text-danger-600'">{{ t('reports.submissions.xmlCheck.' + result.status) }}</p>
        <ol v-if="result.errors.length" class="list-decimal pl-5 text-xs">
          <li v-for="(message, index) in result.errors" :key="index">{{ message }}</li>
        </ol>
      </template>
    </div>
  </details>
</template>
