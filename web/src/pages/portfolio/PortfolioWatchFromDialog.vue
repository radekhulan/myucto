<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { portfolioAgendasApi, type ObligationCompany } from '@/api/portfolioAgendas'
import { apiErrorMessage } from '@/api/errors'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import DateInput from '@/components/ui/DateInput.vue'
import { appIsoDate } from '@/utils/date'

/** Od kterého termínu se hlídají podání a platby. Starší období podala kancelář v jiném programu. */
const props = defineProps<{ companies: ObligationCompany[] }>()
const emit = defineEmits<{ close: []; saved: [companies: number] }>()
const { t } = useI18n()
const editable = computed(() => props.companies.filter(company => company.can_edit))
const unset = computed(() => editable.value.filter(company => !company.watch_from))
const scope = ref<'unset' | 'all'>(unset.value.length ? 'unset' : 'all')
const date = ref(`${appIsoDate().slice(0, 7)}-01`)
const busy = ref(false)
const error = ref('')
const target = computed(() => scope.value === 'unset' ? unset.value : editable.value)

async function save() {
  if (busy.value || !date.value || !target.value.length) return
  busy.value = true
  error.value = ''
  try {
    const result = await portfolioAgendasApi.saveWatchFrom(date.value, target.value.map(company => company.id))
    emit('saved', result.companies)
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    busy.value = false
  }
}
function close() { if (!busy.value) emit('close') }

const actions = computed<DialogAction[]>(() => [
  { key: 'dismiss', icon: 'x', label: t('common.close'), disabled: busy.value, run: close },
  { key: 'save-watch-from', icon: 'check', label: t('portfolio.watch.save', { n: target.value.length }), tier: 'primary', disabled: busy.value || !date.value || !target.value.length, loading: busy.value, run: save },
])
</script>

<template>
  <Modal :title="t('portfolio.watch.title')" width-class="max-w-lg" @close="close">
    <div class="grid gap-4 text-sm" data-test="watch-from-dialog">
      <p class="text-neutral-700">{{ t('portfolio.watch.intro') }}</p>
      <label class="grid gap-1 font-medium">
        {{ t('portfolio.watch.date') }}
        <DateInput v-model="date" class="max-w-48" />
        <span class="text-xs font-normal text-neutral-600">{{ t('portfolio.watch.date_hint') }}</span>
      </label>
      <fieldset class="grid gap-2">
        <legend class="mb-1 font-medium">{{ t('portfolio.watch.scope') }}</legend>
        <label class="flex cursor-pointer items-center gap-2"><input v-model="scope" type="radio" value="unset" :disabled="!unset.length">{{ t('portfolio.watch.scope_unset', { n: unset.length }) }}</label>
        <label class="flex cursor-pointer items-center gap-2"><input v-model="scope" type="radio" value="all">{{ t('portfolio.watch.scope_all', { n: editable.length }) }}</label>
      </fieldset>
      <p v-if="error" role="alert" class="rounded-md bg-danger-50 p-2 text-danger-700">{{ error }}</p>
    </div>
    <DialogActions :actions="actions" />
  </Modal>
</template>
