<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import { membershipApi, type MembershipListFilters, type ReminderPreview, type ReminderSendResult, type ReminderSkipped } from '@/api/nonprofitMembership'
import { formatDate, formatDateTime, formatMoneyMinor } from '@/composables/useFormat'
import { errorBox, membershipError, warningBox } from './membershipFormat'

/**
 * Upomínky neuhrazených předpisů po splatnosti: náhled (komu, za co, kdo se přeskočí) a odeslání.
 * Jeden člen z detailu (memberIds) nebo hromadně nad filtrem seznamu (filters). Server dluh i příjemce při
 * odeslání počítá znovu, náhled je jen podklad pro rozhodnutí.
 */
const props = defineProps<{ supplier: number; canSend: boolean; memberIds?: number[] | null; filters?: MembershipListFilters | null }>()
const emit = defineEmits<{ done: [result: ReminderSendResult]; close: []; lock: [locked: boolean] }>()
const { t, te } = useI18n()

const preview = ref<ReminderPreview | null>(null)
const result = ref<ReminderSendResult | null>(null)
const loading = ref(false), sending = ref(false), error = ref('')
watch(sending, value => emit('lock', value))
let alive = true
onBeforeUnmount(() => { alive = false })

async function load() {
  const supplier = props.supplier
  loading.value = true; error.value = ''
  try {
    const body = props.memberIds?.length
      ? { member_ids: props.memberIds }
      : { filters: { search: props.filters?.search, year: props.filters?.year ?? undefined, title_key: props.filters?.title_key } }
    const data = await membershipApi.reminderPreview(supplier, body)
    if (alive && supplier === props.supplier) preview.value = data
  } catch (e) {
    if (alive) error.value = membershipError({ t, te }, e)
  } finally {
    if (alive) loading.value = false
  }
}
onMounted(() => { void load() })

async function send() {
  const ids = preview.value?.items.map(item => item.member_id) ?? []
  if (!ids.length || sending.value) return
  const supplier = props.supplier
  sending.value = true; error.value = ''
  try {
    const data = await membershipApi.sendReminders(supplier, ids)
    if (!alive || supplier !== props.supplier) return
    result.value = data
    emit('done', data)
  } catch (e) {
    if (alive) error.value = membershipError({ t, te }, e)
  } finally {
    if (alive) sending.value = false
  }
}

const names = computed(() => {
  const map = new Map<number, string>()
  for (const row of [...(preview.value?.items ?? []), ...(preview.value?.skipped ?? [])]) {
    map.set(row.member_id, [row.member_number, row.name].filter(Boolean).join(' · ') || t('nonprofitMembership.erasure.erasedMemberLabel', { id: row.member_id }))
  }
  return map
})
const label = (id: number) => names.value.get(id) ?? `#${id}`
const skipReason = (row: ReminderSkipped) => t(`nonprofitMembership.reminders.skip_${row.reason}`)
const recipientCount = computed(() => preview.value?.items.length ?? 0)

const actions = computed<DialogAction[]>(() => [
  { key: 'reminders-close', label: t('nonprofitMembership.close'), icon: 'x', disabled: sending.value, run: () => emit('close') },
  { key: 'reminders-send', label: t('nonprofitMembership.reminders.send', { count: recipientCount.value }), icon: 'send', tier: 'primary', variant: 'warning',
    show: props.canSend && result.value === null, disabled: loading.value || sending.value || recipientCount.value === 0,
    disabledReason: t('nonprofitMembership.reminders.nobody'), run: () => { void send() } },
])
</script>

<template>
  <section class="space-y-3" data-section="member-reminders">
    <p class="text-sm text-neutral-500">{{ t('nonprofitMembership.reminders.help') }}</p>
    <p v-if="loading" role="status" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <p v-if="error" role="alert" :class="errorBox" data-section="reminders-error">{{ error }}</p>

    <template v-if="result">
      <p role="status" class="text-sm text-success-600" data-section="reminders-result">
        {{ t('nonprofitMembership.reminders.done', { sent: result.sent.length, skipped: result.skipped.length, failed: result.failed.length }) }}
      </p>
      <ul v-if="result.failed.length" class="space-y-1 text-sm text-danger-600" data-section="reminders-failed">
        <li v-for="row in result.failed" :key="row.member_id">{{ label(row.member_id) }}: {{ row.message }}</li>
      </ul>
      <ul v-if="result.skipped.length" class="space-y-1 text-sm text-neutral-600" data-section="reminders-result-skipped">
        <li v-for="row in result.skipped" :key="row.member_id">{{ label(row.member_id) }}: {{ skipReason(row) }}</li>
      </ul>
    </template>

    <template v-else-if="preview">
      <p class="text-sm" data-section="reminders-summary">
        {{ t('nonprofitMembership.reminders.summary', { count: preview.items.length, total: formatMoneyMinor(preview.total_open_cents), date: formatDate(preview.as_of), skipped: preview.skipped.length }) }}
      </p>
      <p v-if="preview.truncated" :class="warningBox" data-section="reminders-truncated">{{ t('nonprofitMembership.reminders.truncated') }}</p>
      <p v-if="!canSend" :class="warningBox" data-section="reminders-no-right">{{ t('nonprofitMembership.reminders.noRight') }}</p>
      <div v-if="preview.items.length" class="max-h-96 overflow-auto rounded border border-neutral-200">
        <table class="w-full text-sm" data-section="reminders-items">
          <thead class="sticky top-0 bg-neutral-50 text-xs uppercase tracking-wide text-neutral-500">
            <tr>
              <th scope="col" class="px-3 py-2 text-left font-medium">{{ t('nonprofitMembership.reminders.member') }}</th>
              <th scope="col" class="px-3 py-2 text-left font-medium">{{ t('nonprofitMembership.reminders.claims') }}</th>
              <th scope="col" class="px-3 py-2 text-right font-medium">{{ t('nonprofitMembership.reminders.openAmount') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-neutral-100">
            <tr v-for="item in preview.items" :key="item.member_id" class="align-top" data-section="reminder-item" :data-member="item.member_id">
              <td class="px-3 py-2">
                <p class="break-words font-medium">{{ label(item.member_id) }}</p>
                <p class="break-all text-xs text-neutral-500" data-field="reminder-email">{{ item.main_email || t('nonprofitMembership.reminders.otherRecipient') }}</p>
                <p v-if="item.last_reminder_at" class="text-xs text-warning-700" data-field="reminder-last">{{ t('nonprofitMembership.reminders.lastAt', { date: formatDateTime(item.last_reminder_at) }) }}</p>
              </td>
              <td class="px-3 py-2 text-xs">
                <p v-for="claim in item.claims" :key="claim.claim_id">
                  {{ claim.title_key }} · {{ t('nonprofitMembership.dueDate') }} {{ formatDate(claim.due_date) }}<template v-if="claim.variable_symbol"> · {{ t('nonprofitMembership.variableSymbol') }} <span class="font-mono">{{ claim.variable_symbol }}</span></template>
                </p>
              </td>
              <td class="whitespace-nowrap px-3 py-2 text-right font-mono tabular-nums">{{ formatMoneyMinor(item.open_cents) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <p v-else class="text-sm text-neutral-500" data-section="reminders-empty">{{ t('nonprofitMembership.reminders.nobody') }}</p>
      <div v-if="preview.skipped.length" data-section="reminders-skipped">
        <h3 class="mb-1 text-sm font-semibold text-neutral-700">{{ t('nonprofitMembership.reminders.skippedTitle', { count: preview.skipped.length }) }}</h3>
        <ul class="space-y-1 text-sm text-neutral-600">
          <li v-for="row in preview.skipped" :key="row.member_id" data-section="reminder-skipped" :data-reason="row.reason">{{ label(row.member_id) }}: {{ skipReason(row) }}</li>
        </ul>
      </div>
    </template>
    <DialogActions :actions="actions" />
  </section>
</template>
