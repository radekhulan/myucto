<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Modal from '@/components/ui/Modal.vue'
import DialogActions, { type DialogAction } from '@/components/ui/DialogActions.vue'
import { apiErrorMessage } from '@/api/errors'
import { partnerIdentityApi, type PartnerCardComparison, type PartnerDocumentKind, type PartnerField } from '@/api/partnerIdentity'
import { useToast } from '@/composables/useToast'

/**
 * Potvrzení „Převzít údaje z karty": porovná údaje partnera uložené na dokladu
 * (název, IČO, DIČ, adresa) s kartou a po potvrzení je na dokladu přepíše. Stejná
 * akce pro přijaté (dodavatel) i vydané doklady (odběratel), z detailu i editoru.
 */
const props = defineProps<{ kind: PartnerDocumentKind; invoiceId: number }>()
const emit = defineEmits<{ (e: 'close'): void; (e: 'applied'): void }>()

const { t } = useI18n()
const toast = useToast()

const comparison = ref<PartnerCardComparison | null>(null)
const loading = ref(true)
const applying = ref(false)
const error = ref<string | null>(null)

const LABELS: Record<string, PartnerField[]> = {
  name: ['company_name', 'first_name', 'last_name'],
  ic: ['ic'],
  dic: ['dic'],
  address: ['street', 'city', 'zip', 'country_iso2'],
}

/** Řádky srovnání: název, IČO, DIČ, adresa (adresa i jméno složené z dílčích polí). */
const rows = computed(() => {
  const fields = comparison.value?.fields ?? []
  const value = (side: 'document' | 'card', names: PartnerField[]) => names
    .map(n => (fields.find(f => f.field === n)?.[side] ?? '').trim())
    .filter(v => v !== '')
    .join(names === LABELS.address ? ', ' : ' ')
  return Object.entries(LABELS).map(([key, names]) => ({
    key,
    label: t(`client.partner_identity.field_${key}`),
    document: value('document', names),
    card: value('card', names),
    differs: fields.some(f => names.includes(f.field) && f.differs),
  }))
})

const title = computed(() => t(props.kind === 'purchase' ? 'client.partner_identity.take_vendor_title' : 'client.partner_identity.take_client_title'))
const sameText = computed(() => t(props.kind === 'purchase' ? 'client.partner_identity.same_vendor' : 'client.partner_identity.same_client'))

onMounted(async () => {
  try {
    comparison.value = await partnerIdentityApi.preview(props.kind, props.invoiceId)
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    loading.value = false
  }
})

async function apply(): Promise<void> {
  applying.value = true
  try {
    const result = await partnerIdentityApi.apply(props.kind, props.invoiceId)
    if (result.changed) {
      toast.success(t('client.partner_identity.taken'))
      emit('applied')
    } else {
      toast.info(result.message ?? sameText.value)
    }
    emit('close')
  } catch (e) {
    error.value = apiErrorMessage(e)
  } finally {
    applying.value = false
  }
}

const canApply = computed(() => !!comparison.value && !comparison.value.same && !comparison.value.blocked)
const actions = computed<DialogAction[]>(() => [
  { key: 'cancel', label: t(canApply.value ? 'common.cancel' : 'common.close'), run: () => emit('close') },
  {
    key: 'apply', label: t('client.partner_identity.take_from_card'), tier: 'primary', variant: 'warning', icon: 'check',
    show: canApply.value || !!comparison.value?.blocked,
    disabled: !canApply.value || applying.value, loading: applying.value,
    disabledReason: comparison.value?.blocked_message ?? undefined,
    run: apply,
  },
])
</script>

<template>
  <Modal :title="title" width-class="max-w-2xl" @close="emit('close')">
    <p v-if="loading" class="text-sm text-neutral-500">{{ t('common.loading') }}</p>
    <template v-else-if="comparison">
      <p v-if="comparison.same" data-test="partner-from-card-same" class="text-sm text-neutral-700">{{ sameText }}</p>
      <template v-else>
        <p class="mb-3 text-sm text-neutral-700">{{ t('client.partner_identity.confirm_intro') }}</p>
        <div class="overflow-x-auto">
          <table class="w-full text-sm" data-test="partner-from-card-table">
            <thead>
              <tr class="text-left text-xs text-neutral-500">
                <th class="py-1 pr-3 font-medium"></th>
                <th class="py-1 pr-3 font-medium">{{ t('client.partner_identity.on_document') }}</th>
                <th class="py-1 font-medium">{{ t('client.partner_identity.on_card') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="r in rows" :key="r.key" class="border-t border-neutral-100 align-top" :data-test="`partner-from-card-${r.key}`">
                <th class="py-1.5 pr-3 text-left font-medium text-neutral-600 whitespace-nowrap">{{ r.label }}</th>
                <td class="py-1.5 pr-3" :class="r.differs ? 'text-danger-700 line-through decoration-danger-300' : 'text-neutral-700'">{{ r.document || '–' }}</td>
                <td class="py-1.5" :class="r.differs ? 'text-success-700 font-medium' : 'text-neutral-700'">{{ r.card || '–' }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <p class="mt-3 text-xs text-neutral-500">{{ t('client.partner_identity.confirm_effect') }}</p>
      </template>
    </template>
    <p v-if="error" class="mt-3 text-sm text-danger-700" data-test="partner-from-card-error">{{ error }}</p>
    <DialogActions :actions="actions" />
  </Modal>
</template>
