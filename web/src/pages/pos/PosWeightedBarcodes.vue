<script setup lang="ts">
import { computed, onUnmounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { apiErrorCode, apiErrorMessage } from '@/api/errors'
import { posWeightedBarcodesApi, type PosWeightedBarcode, type PosWeightedBarcodeInput } from '@/api/posWeightedBarcodes'
import { btnFilled, btnOutline, ICONS } from '@/components/ui/buttonStyles'
import { formInput, formLabel } from '@/components/ui/formStyles'
import Modal from '@/components/ui/Modal.vue'

const props = defineProps<{ company: number }>()
const { t } = useI18n()
const prefix = ref<PosWeightedBarcodeInput['prefix']>('28')
const plu = ref('')
const sku = ref('')
const verify = ref(true)
const expanded = ref(false)
const loaded = ref(false)
const loading = ref(false)
const saving = ref(false)
const rows = ref<PosWeightedBarcode[]>([])
const page = ref(1)
const pages = ref(0)
const error = ref('')
const removal = ref<PosWeightedBarcode>()
const valid = computed(() => /^[0-9]{4}$/.test(plu.value) && sku.value.trim().length > 0)
let request: AbortController | undefined

function errorText(issue: unknown) {
  switch (apiErrorCode(issue)) {
    case 'pos_weighted_mapping_exists': return t('pos.weighted.mapping_exists')
    case 'pos_weighted_key_invalid': return t('pos.weighted.key_invalid')
    case 'pos_weighted_item_invalid': return t('pos.weighted.item_invalid')
    default: return apiErrorMessage(issue, t('pos.weighted.failure'))
  }
}

async function load(target = 1) {
  request?.abort()
  const controller = new AbortController()
  request = controller
  loading.value = true
  error.value = ''
  try {
    const result = await posWeightedBarcodesApi.list(props.company, target, controller.signal)
    if (controller.signal.aborted) return
    rows.value = result.data
    page.value = result.meta.page
    pages.value = result.meta.pages
    loaded.value = true
  } catch (issue) {
    if (!controller.signal.aborted) error.value = errorText(issue)
  } finally {
    if (request === controller) loading.value = false
  }
}

function toggle(event: Event) {
  expanded.value = (event.target as HTMLDetailsElement).open
  if (expanded.value && !loaded.value && !loading.value) void load()
}

async function add() {
  if (!valid.value || saving.value || loading.value) return
  saving.value = true
  error.value = ''
  try {
    await posWeightedBarcodesApi.add(props.company, {
      prefix: prefix.value, plu: plu.value, sku: sku.value.trim(), verify_weight_digit: verify.value,
    })
    plu.value = ''
    sku.value = ''
    await load(page.value)
  } catch (issue) {
    error.value = errorText(issue)
  } finally {
    saving.value = false
  }
}

async function remove() {
  if (!removal.value || saving.value) return
  saving.value = true
  try {
    await posWeightedBarcodesApi.remove(props.company, removal.value)
    removal.value = undefined
    await load(page.value)
  } catch (issue) {
    error.value = errorText(issue)
    removal.value = undefined
  } finally {
    saving.value = false
  }
}

onUnmounted(() => request?.abort())
</script>

<template>
  <details class="rounded-lg border border-neutral-200 bg-surface" @toggle="toggle">
    <summary class="min-h-11 cursor-pointer px-3 py-2.5 text-sm font-semibold">{{ t('pos.weighted.title') }}</summary>
    <div v-if="expanded" class="min-w-0 space-y-3 border-t border-neutral-200 p-3">
      <p class="text-sm text-neutral-600">{{ t('pos.weighted.hint') }}</p>
      <form class="space-y-3" @submit.prevent="add">
        <div class="grid grid-cols-2 gap-2 min-[480px]:grid-cols-[5.5rem_5.5rem_minmax(0,1fr)]">
          <label :class="formLabel">{{ t('pos.weighted.prefix') }}
            <select v-model="prefix" :class="[formInput, 'min-h-11']">
              <option value="28">28</option>
              <option value="29">29</option>
            </select>
          </label>
          <label :class="formLabel">{{ t('pos.weighted.plu') }}
            <input v-model.trim="plu" :class="[formInput, 'min-h-11 font-mono']" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" placeholder="0042" />
          </label>
          <label :class="[formLabel, 'col-span-2 min-[480px]:col-span-1']">{{ t('pos.weighted.sku') }}
            <input v-model.trim="sku" :class="[formInput, 'min-h-11']" maxlength="50" autocomplete="off" />
          </label>
        </div>
        <div class="flex flex-wrap items-center justify-between gap-2">
          <label class="inline-flex min-h-11 items-center gap-2 text-sm">
            <input v-model="verify" type="checkbox" class="size-4 shrink-0" />
            {{ t('pos.weighted.verify') }}
          </label>
          <button type="submit" :class="[btnFilled('primary'), 'min-h-11']" :disabled="!valid || saving || loading">
            {{ t('pos.weighted.add') }}
          </button>
        </div>
      </form>
      <p v-if="error" role="alert" class="break-words text-sm text-danger-700">{{ error }}</p>
      <p v-if="loading && !loaded" role="status" class="text-sm text-neutral-600">{{ t('common.loading') }}</p>
      <p v-if="loaded && !rows.length" class="text-sm text-neutral-600">{{ t('pos.weighted.empty') }}</p>
      <ul v-if="rows.length" class="max-h-52 divide-y divide-neutral-200 overflow-y-auto rounded-lg border border-neutral-200">
        <li v-for="row in rows" :key="row.prefix + row.plu" class="flex min-w-0 items-center gap-2 px-2 py-1">
          <span class="shrink-0 rounded bg-neutral-100 px-1.5 py-0.5 font-mono text-xs">{{ row.prefix }} {{ row.plu }}</span>
          <div class="min-w-0 flex-1">
            <p class="truncate text-sm font-semibold" :title="row.name">{{ row.name }}</p>
            <p class="truncate text-xs text-neutral-600">{{ row.sku }} · {{ row.unit }}<template v-if="!row.eligible"> · {{ t('pos.weighted.unavailable') }}</template></p>
          </div>
          <button type="button" :class="[btnOutline('neutral'), 'min-h-11 min-w-11 shrink-0 px-2']" :disabled="saving || loading"
            :aria-label="t('pos.weighted.remove_label', { code: row.prefix + row.plu })" @click="removal = row">
            <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.trash" /></svg>
          </button>
        </li>
      </ul>
      <div v-if="pages > 1" class="flex items-center justify-end gap-2">
        <button type="button" :class="[btnOutline('neutral'), 'min-h-11 min-w-11']" :disabled="page <= 1 || loading || saving"
          :aria-label="t('pos.weighted.previous')" @click="load(page - 1)">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronLeft" /></svg>
        </button>
        <span class="text-sm tabular-nums">{{ page }} / {{ pages }}</span>
        <button type="button" :class="[btnOutline('neutral'), 'min-h-11 min-w-11']" :disabled="page >= pages || loading || saving"
          :aria-label="t('pos.weighted.next')" @click="load(page + 1)">
          <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path :d="ICONS.chevronRight" /></svg>
        </button>
      </div>
      <Modal v-if="removal" :title="t('pos.weighted.remove_title')" width-class="max-w-sm" @close="!saving && (removal = undefined)">
        <p>{{ t('pos.weighted.remove_message', { code: removal.prefix + removal.plu, name: removal.name }) }}</p>
        <template #footer>
          <div class="flex justify-end gap-2">
            <button type="button" :class="[btnOutline('neutral'), 'min-h-11']" :disabled="saving" @click="removal = undefined">{{ t('common.cancel') }}</button>
            <button type="button" :class="[btnFilled('danger'), 'min-h-11']" :disabled="saving" @click="remove">{{ t('pos.weighted.remove') }}</button>
          </div>
        </template>
      </Modal>
    </div>
  </details>
</template>
