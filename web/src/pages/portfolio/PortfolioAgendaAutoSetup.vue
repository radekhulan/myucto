<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { portfolioAgendasApi, type AgendaAutoProposal, type AgendaAutoSetupResult } from '@/api/portfolioAgendas'
import { apiErrorMessage } from '@/api/errors'
import { formatDate } from '@/composables/useFormat'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import EmptyState from '@/components/ui/EmptyState.vue'

const props = defineProps<{ year: number }>()
const emit = defineEmits<{ close: []; saved: [result: AgendaAutoSetupResult] }>()
const { t } = useI18n()
const preview = ref<AgendaAutoSetupResult | null>(null)
const loading = ref(true)
const busy = ref(false)
const error = ref('')
const groups = computed(() => {
  const result = new Map<number, { id: number; name: string; items: AgendaAutoProposal[] }>()
  for (const proposal of preview.value?.proposals ?? []) {
    const group = result.get(proposal.company_id) ?? { id: proposal.company_id, name: proposal.company_name, items: [] }
    group.items.push(proposal)
    result.set(proposal.company_id, group)
  }
  return [...result.values()]
})

async function load() {
  loading.value = true
  error.value = ''
  try {
    preview.value = await portfolioAgendasApi.autoSetup(props.year, true)
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    loading.value = false
  }
}

onMounted(() => { void load() })

function close() { if (!busy.value) emit('close') }

async function confirm() {
  if (busy.value || !preview.value?.rules) return
  busy.value = true
  error.value = ''
  try {
    emit('saved', await portfolioAgendasApi.autoSetup(props.year, false))
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    busy.value = false
  }
}

const actions = computed<DialogAction[]>(() => [
  { key: 'dismiss', icon: 'x', label: t('common.close'), disabled: busy.value, run: close },
  {
    key: 'apply-auto-setup', icon: 'check', label: t('portfolio.agendas.auto.confirm'), tier: 'primary', show: !!preview.value?.rules,
    disabled: busy.value || loading.value, loading: busy.value, run: confirm,
  },
])
</script>

<template>
  <Modal :title="t('portfolio.agendas.auto.title', { year })" width-class="max-w-2xl" @close="close">
    <div class="grid gap-3" data-test="agenda-auto-dialog">
      <p v-if="loading" class="text-sm text-neutral-600" role="status">{{ t('common.loading') }}</p>
      <EmptyState v-else-if="error && !preview" variant="failed" :title="error" @action="load" />
      <EmptyState v-else-if="preview && !preview.rules" icon="checkCircle" accent="success" :title="t('portfolio.agendas.auto.empty')"
        :message="t('portfolio.agendas.auto.empty_hint')" data-test="agenda-auto-empty" />
      <template v-else-if="preview">
        <p class="text-sm text-neutral-700" data-test="agenda-auto-summary">
          {{ t('portfolio.agendas.auto.summary', { rules: preview.rules, companies: preview.companies }) }}
          {{ t('portfolio.agendas.auto.keeps_saved') }}
        </p>
        <section v-for="group in groups" :key="group.id" class="rounded-lg border border-neutral-200 p-3" :data-auto-company="group.id">
          <h3 class="mb-2 break-words text-sm font-semibold">{{ group.name }}</h3>
          <ul class="grid gap-2">
            <li v-for="item in group.items" :key="`${item.agenda}:${item.effective_from}`" class="min-w-0 text-sm" :data-auto-agenda="item.agenda">
              <span class="font-medium">{{ t(`portfolio.agendas.catalog.${item.agenda}`) }}</span>
              <span class="text-neutral-700"> · {{ item.enabled
                ? t('portfolio.agendas.auto.enabled_from', { cadence: t(`portfolio.agendas.cadences.${item.cadence}`), date: formatDate(item.effective_from) })
                : t('portfolio.agendas.auto.disabled_from', { date: formatDate(item.effective_from) }) }}</span>
              <span class="block break-words text-xs text-neutral-600">{{ t(`portfolio.agendas.default_reasons.${item.reason}`) }}</span>
            </li>
          </ul>
        </section>
      </template>
      <p v-if="error && preview" role="alert" class="rounded-md bg-danger-50 p-2 text-sm text-danger-700">{{ error }}</p>
    </div>
    <DialogActions :actions="actions" />
  </Modal>
</template>
