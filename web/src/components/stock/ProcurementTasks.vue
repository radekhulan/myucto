<script setup lang="ts">
import { ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { apiErrorMessage } from '@/api/errors'
import { purchaseOrdersApi, type ProcurementTask } from '@/api/purchaseOrders'
import { btnOutlineSm } from '@/components/ui/buttonStyles'
import { useAuthStore } from '@/stores/auth'

const props = defineProps<{ orderId: number }>()
const { t, n } = useI18n()
const auth = useAuthStore()
const tasks = ref<ProcurementTask[]>([])
const notes = ref<Record<number, string>>({})
const busy = ref(false)
const error = ref('')

async function load(id: number) {
  try {
    const result = await purchaseOrdersApi.reviewTasks(id)
    if (props.orderId === id) tasks.value = result
  } catch (e) {
    if (props.orderId === id) error.value = apiErrorMessage(e)
  }
}

async function resolve(task: ProcurementTask, outcome: 'resolved' | 'returned') {
  const note = notes.value[task.id]?.trim()
  if (!note) return
  const id = props.orderId
  error.value = ''
  busy.value = true
  try {
    await purchaseOrdersApi.resolveReviewTask(id, task.id, outcome, note)
    await load(id)
  } catch (e) {
    if (props.orderId === id) error.value = apiErrorMessage(e)
  } finally {
    busy.value = false
  }
}

watch(() => props.orderId, id => { tasks.value = []; notes.value = {}; error.value = ''; void load(id) }, { immediate: true })
</script>

<template>
  <section v-if="tasks.length || error" class="rounded-lg border border-neutral-200 bg-surface mb-4 p-4">
    <h2 class="font-semibold mb-2">{{ t('flow_procurement.my_tasks') }}</h2>
    <p v-if="error" class="text-sm text-danger-600" role="alert">{{ error }}</p>
    <ul class="divide-y divide-neutral-200">
      <li v-for="task in tasks" :key="task.id" class="py-2 space-y-2 text-sm">
        <p class="font-medium">{{ task.facts.description }} · {{ t(`flow_procurement.task_${task.status}`) }}</p>
        <p>{{ t(`flow_procurement.issue_${task.issue_code}`, { quantity: n((task.issue_code === 'over_ordered' ? task.facts.order_variance : task.facts.delivery_variance) ?? 0), unit: task.facts.unit }) }}</p>
        <p v-if="task.requester_name" class="text-neutral-600">{{ t('flow_procurement.requested_by', { name: task.requester_name }) }}</p>
        <p v-if="task.request_note">{{ task.request_note }}</p>
        <p v-if="task.resolution_note">{{ task.resolution_note }}</p>
        <RouterLink v-if="auth.canRead('purchase_invoices')" class="inline-block text-primary-700 hover:underline" :to="`/purchase-invoices/${task.purchase_invoice_id}`">{{ t('flow_procurement.open_invoice') }}</RouterLink>
        <div v-if="task.status === 'open'" class="flex flex-wrap items-end gap-2">
          <label class="grow">{{ t('flow_procurement.resolution_note') }}
            <input v-model="notes[task.id]" maxlength="500" class="block w-full rounded border border-neutral-300 px-2 py-1.5" />
          </label>
          <button type="button" :class="btnOutlineSm('success')" :disabled="busy || !notes[task.id]?.trim()" @click="resolve(task, 'resolved')">{{ t('flow_procurement.resolve_task') }}</button>
          <button type="button" :class="btnOutlineSm()" :disabled="busy || !notes[task.id]?.trim()" @click="resolve(task, 'returned')">{{ t('flow_procurement.return_task') }}</button>
        </div>
      </li>
    </ul>
  </section>
</template>
