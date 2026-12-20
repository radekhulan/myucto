<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '@/api/client'
import { apiErrorMessage } from '@/api/errors'
import type { StockTransition } from '@/api/settings'
import { useSupplierStore } from '@/stores/supplier'
import { useAuthStore } from '@/stores/auth'
import { useDemoMode } from '@/composables/useDemoMode'
import { formatMoney, formatDate, formatDateTime } from '@/composables/useFormat'
import { btnOutline } from '@/components/ui/buttonStyles'
import TabIcon from '@/components/ui/TabIcon.vue'

interface Review {
  current: StockTransition & { positions_hash: string }
  history: { version: number; snapshot: Review['current']; review_note: string; created_by: number; created_at: string }[]
  can_save: boolean
}
const props = defineProps<{ date: string }>()
const { t } = useI18n()
const local = (key: string) => t('stock.opening_review.' + key)
const auth = useAuthStore()
const { blockDemoMutation } = useDemoMode()
const sid = useSupplierStore().currentSupplierId
const state = ref<Review>()
const busy = ref(false)
const error = ref('')
const note = ref('')
const version = ref(0)
const selected = computed(() => state.value?.history.find(row => row.version === version.value))
const prior = (code: string) => selected.value?.snapshot.rows.find(row => row.account === code)?.stock ?? 0

async function load(save = false) {
  if (busy.value || (save && blockDemoMutation())) return
  const headers = { 'X-Supplier-Id': String(sid) }
  const url = '/stock/opening-reviews'
  const date = props.date
  busy.value = true
  error.value = ''
  try {
    const { data } = save
      ? await api.post<Review>(url, { supplier_id: sid, date, hash: state.value?.current.hash, version: state.value?.history[0]?.version ?? 0, note: note.value }, { headers })
      : await api.get<Review>(url, { params: { date }, headers })
    state.value = data
    version.value = data.history[0]?.version ?? 0
    note.value = ''
  } catch (e) { error.value = apiErrorMessage(e, t('common.error')) }
  finally { busy.value = false }
}
onMounted(() => load())
</script>

<template>
  <div class="space-y-3 pt-3" data-test="opening-review">
    <p class="text-neutral-600">{{ local('help') }}</p>
    <p v-if="error" role="alert" class="text-danger-700">{{ error }}</p>
    <button type="button" :disabled="busy" :class="btnOutline('neutral')" @click="load()"><TabIcon name="cycle" />{{ local('refresh') }}</button>
    <template v-if="state">
      <h3 class="font-semibold">{{ formatDate(state.current.starts_on) }} · {{ local(state.current.opening ? 'final' : 'estimate') }}</h3>
      <label v-if="state.history.length" class="block">{{ local('version') }}
        <select v-model="version" class="form-select max-w-full">
          <option v-for="row in state.history" :key="row.version" :value="row.version">{{ row.version }} · {{ formatDateTime(row.created_at) }} · #{{ row.created_by }}</option>
        </select>
      </label>
      <p v-if="selected" class="break-words">{{ selected.review_note }}</p>
      <p v-if="selected && selected.snapshot.positions_hash !== state.current.positions_hash" class="text-warning-800">{{ local('changed') }}</p>
      <div class="overflow-x-auto">
        <table class="w-full whitespace-nowrap text-right tabular-nums">
          <thead><tr><th v-for="key in ['account','version','stock','change','ledger','difference']" :key="key" class="px-2 py-1 first:text-left">{{ local(key) }}</th></tr></thead>
          <tbody><tr v-for="row in state.current.rows" :key="row.account" class="border-t border-neutral-200">
            <th class="px-2 py-1 text-left">{{ row.account }}</th>
            <td class="px-2">{{ selected ? formatMoney(prior(row.account)) : '•' }}</td>
            <td class="px-2">{{ formatMoney(row.stock) }}</td>
            <td class="px-2">{{ selected ? formatMoney(row.stock - prior(row.account)) : '•' }}</td>
            <td class="px-2">{{ formatMoney(row.book) }}</td>
            <td class="px-2" :class="{ 'text-danger-700': row.difference }">{{ formatMoney(row.difference) }}</td>
          </tr></tbody>
        </table>
      </div>
      <p v-if="state.current.blocked" class="text-danger-700">{{ local('alert') }}</p>
      <form v-if="state.can_save && auth.canWrite('accounting.journal.post')" class="flex flex-wrap gap-3 items-end" @submit.prevent="load(true)">
        <label class="grow">{{ local('note') }}<input v-model.trim="note" class="form-input mt-1 block w-full" required :disabled="busy" maxlength="500" /></label>
        <button type="submit" :disabled="busy || !note" :class="btnOutline('primary')"><TabIcon name="check" />{{ local('save') }}</button>
      </form>
    </template>
  </div>
</template>
