<script setup lang="ts">
import { onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { clientsApi } from '@/api/clients'
import Modal from '@/components/ui/Modal.vue'
import SearchableSelect from '@/components/ui/SearchableSelect.vue'
import { btnFilled, ICONS } from '@/components/ui/buttonStyles'
import { apiErrorMessage } from '@/api/errors'

interface Choice { value: number, label: string, secondary?: string }

const props = defineProps<{ selected?: Choice }>()
const emit = defineEmits<{ close: [], select: [choice: Choice] }>()
const { t } = useI18n()
const options = ref<Choice[]>([])
const selected = ref<Choice | undefined>(props.selected)
const loading = ref(false)
const truncated = ref(false)
const error = ref('')
let version = 0

onUnmounted(() => { ++version })

async function search(query: string) {
  const request = ++version
  loading.value = true
  error.value = ''
  try {
    const response = await clientsApi.list({ q: query.trim() || undefined, role: 'customers', archived: false, per_page: 40 })
    if (request !== version) return
    truncated.value = response.data.length >= 40
    options.value = response.data.filter(client => !client.simplified_only && client.street && client.city && client.zip)
      .map(client => ({ value: client.id, label: client.company_name, secondary: client.ic ?? undefined }))
  } catch (issue) {
    if (request === version) error.value = apiErrorMessage(issue, t('pos.buyer.load_failed'))
  } finally {
    if (request === version) loading.value = false
  }
}
</script>

<template>
  <Modal :title="t('pos.buyer.title')" width-class="max-w-xl" @close="$emit('close')">
    <form class="space-y-3" @submit.prevent="selected && emit('select', selected)">
      <SearchableSelect :model-value="selected?.value ?? null" :options="options"
        :selected-option="selected" :loading="loading" :truncated="truncated" remote teleport
        :aria-label="t('invoice.client')" :placeholder="t('invoice.select_client')" :loading-label="t('common.loading')"
        input-class="min-h-11" @search="search"
        @update:model-value="value => selected = options.find(option => option.value === value)" />
      <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
      <p class="text-sm text-neutral-600">{{ t('pos.buyer.help') }}</p>
      <div class="flex justify-end">
        <button type="submit" :class="[btnFilled('primary'), 'min-h-11']" :disabled="!selected">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.check" /></svg>
          {{ t('common.confirm') }}
        </button>
      </div>
    </form>
  </Modal>
</template>
