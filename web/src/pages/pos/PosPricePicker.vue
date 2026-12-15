<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { usePosCampaignWindow } from './usePosCampaignWindow'
import { posPricingApi, type PosPriceLevel, type PosPriceQuote, type PosPricingLineInput } from '@/api/posPricing'
import { btnFilled, btnOutline } from '@/components/ui/buttonStyles'
import { formInput, formLabel } from '@/components/ui/formStyles'
import Modal from '@/components/ui/Modal.vue'

const props = defineProps<{
  company: number
  lines: PosPricingLineInput[]
  buyer?: number
  currentLevel?: number
}>()
const emit = defineEmits<{ close: [], select: [quote: PosPriceQuote] }>()
const { t } = useI18n()
const levels = ref<PosPriceLevel[]>([])
const selected = ref(props.currentLevel ?? 0)
const loading = ref(true)
const busy = ref(false)
const error = ref('')
const request = new AbortController()

const current = computed(() => levels.value.find(level => level.id === selected.value))
const campaignWindow = usePosCampaignWindow()
const campaignPeriod = computed(() => campaignWindow(current.value?.campaign_from, current.value?.campaign_to))

async function load() {
  loading.value = true
  try {
    levels.value = await posPricingApi.levels(props.company, request.signal)
    if (!current.value) selected.value = 0
  } catch (issue) {
    if (!request.signal.aborted) error.value ||= apiErrorMessage(issue, t('pos.pricing.load_failed'))
  } finally {
    loading.value = false
  }
}

onMounted(load)

onUnmounted(() => request.abort())

async function apply() {
  if (busy.value || !selected.value || !levels.value.some(level => level.id === selected.value)) return
  busy.value = true
  error.value = ''
  try {
    const quote = await posPricingApi.quote(props.company, selected.value, props.lines, props.buyer, request.signal)
    if (!request.signal.aborted) emit('select', quote)
  } catch (issue) {
    if (!request.signal.aborted) {
      error.value = apiErrorMessage(issue, t('pos.pricing.quote_failed'))
      if (apiErrorCode(issue) === 'pos_price_level_unavailable') await load()
    }
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Modal :title="t('pos.pricing.title')" width-class="max-w-md" @close="emit('close')">
    <form id="pos-price-picker-form" class="space-y-3" @submit.prevent="apply">
      <p v-if="loading" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
      <p v-if="error" role="alert" class="text-sm text-danger-700">{{ error }}</p>
      <label v-if="levels.length" :class="formLabel">{{ t('pos.pricing.level') }}
        <select v-model="selected" :class="[formInput, 'min-h-11']" :disabled="busy">
          <option :value="0" disabled>{{ t('pos.pricing.choose') }}</option>
          <option v-for="level in levels" :key="level.id" :value="level.id">{{ level.campaign_name || level.name }}</option>
        </select>
      </label>
      <p v-else-if="!loading && !error" class="text-sm text-neutral-600">{{ t('pos.pricing.empty') }}</p>
      <p v-if="current?.campaign_name || campaignPeriod" class="break-words text-sm text-neutral-600">
        <span v-if="current?.campaign_name">{{ current.name }}<template v-if="campaignPeriod"> · </template></span>{{ campaignPeriod }}
      </p>
    </form>
    <template #footer>
      <div class="flex flex-wrap justify-end gap-2">
        <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" @click="emit('close')">{{ t('common.cancel') }}</button>
        <button type="submit" form="pos-price-picker-form" :class="[btnFilled('primary'), 'min-h-11']"
          :disabled="loading || busy || !levels.some(level => level.id === selected)">{{ t('pos.pricing.apply') }}</button>
      </div>
    </template>
  </Modal>
</template>
