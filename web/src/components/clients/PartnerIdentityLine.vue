<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { clientsApi, type Client } from '@/api/clients'
import type { PartnerDocumentCheck } from '@/api/partnerIdentity'
import { btnOutlineSm } from '@/components/ui/buttonStyles'
import { partnerChangeBlockedText, partnerIdentityMismatches } from './partnerIdentity'

export type PartnerIdentityPart = { key: string; text: string; warn?: boolean; title?: string }

/**
 * Řádek „IČO · DIČ · plátce DPH" pod výběrem odběratele / dodavatele (editor i detail
 * dokladu). Údaje jsou z karty. S `documentCheck` porovná kartu s údaji uloženými na
 * dokladu (snapshot): do Knihy DPH a KH jde údaj z dokladu, takže rozdíl IČO nebo DIČ
 * ukáže upozornění s akcí „Převzít údaje z karty" (vlastní provedení dělá rodič).
 *
 * Karta s nezjištěným plátcovstvím (`is_vat_payer` null) se ověří na pozadí v ARES/VIES;
 * výsledek uloží server na kartu, takže se dotaz pro tutéž kartu neopakuje.
 */
const props = defineProps<{
  client: (Pick<Client, 'ic' | 'dic'> & { is_vat_payer?: boolean | null; id?: number | null }) | null
  documentHasVat?: boolean
  extraParts?: PartnerIdentityPart[]
  documentCheck?: PartnerDocumentCheck | null
  canTakeFromCard?: boolean
}>()

const emit = defineEmits<{ (e: 'take-from-card'): void }>()

const { t } = useI18n()

/** Výsledky ověření plátcovství v této relaci podle ID karty (null = registry nerozhodly). */
const vatChecks = ref(new Map<number, boolean | null>())
const vatChecking = ref<number | null>(null)
const attempted = new Set<number>()

watch(() => [props.client?.id, props.client?.is_vat_payer, props.client?.ic, props.client?.dic] as const, async ([id, isVatPayer, ic, dic]) => {
  if (!id || isVatPayer != null || attempted.has(id) || !((ic ?? '').trim() || (dic ?? '').trim())) return
  attempted.add(id)
  vatChecking.value = id
  try {
    const r = await clientsApi.getVatStatus(id)
    vatChecks.value.set(id, r.source === 'unknown' ? null : r.is_vat_payer)
  } catch {
    vatChecks.value.set(id, null)
  } finally {
    if (vatChecking.value === id) vatChecking.value = null
  }
}, { immediate: true })

const parts = computed<PartnerIdentityPart[]>(() => {
  const c = props.client
  if (!c) return []
  const out: PartnerIdentityPart[] = []
  const ic = (c.ic ?? '').trim()
  const dic = (c.dic ?? '').trim()
  if (ic) out.push({ key: 'ic', text: t('client.partner_info.ic', { value: ic }) })
  // Slovenské DIČ s prefixem je IČ DPH (#120).
  if (dic) out.push({ key: 'dic', text: t(dic.toUpperCase().startsWith('SK') ? 'client.partner_info.ic_dph' : 'client.partner_info.dic', { value: dic }) })
  const checked = c.id != null && vatChecks.value.has(c.id) ? vatChecks.value.get(c.id) : undefined
  const isVatPayer = c.is_vat_payer ?? checked
  if (isVatPayer === true) {
    out.push({ key: 'vat', text: t('client.partner_info.vat_payer') })
  } else if (isVatPayer === false) {
    const warn = !!props.documentHasVat
    out.push({ key: 'vat', text: t('client.partner_info.non_vat_payer'), warn, title: warn ? t('client.partner_info.non_vat_payer_with_vat') : undefined })
  } else if (c.id != null && vatChecking.value === c.id) {
    out.push({ key: 'vat', text: t('client.partner_info.vat_checking') })
  } else if (checked === null) {
    out.push({ key: 'vat', text: t('client.partner_info.vat_unknown'), title: t('client.partner_info.vat_unknown_hint') })
  }
  return [...out, ...(props.extraParts ?? [])]
})

const mismatches = computed(() => partnerIdentityMismatches(props.documentCheck, props.client))
const blockedText = computed(() => partnerChangeBlockedText(t, props.documentCheck?.blocked))
const mismatchLines = computed(() => mismatches.value.map(m => ({
  field: m.field,
  text: t(`client.partner_identity.mismatch_${m.field}`, {
    document: (m.document ?? '').trim() || t('client.partner_identity.none'),
    card: (m.card ?? '').trim() || t('client.partner_identity.none'),
  }),
})))
</script>

<template>
  <div v-if="parts.length || mismatchLines.length">
    <p v-if="parts.length" data-test="partner-identity" class="mt-1 text-xs text-neutral-500 leading-snug">
      <template v-for="(p, i) in parts" :key="p.key">
        <span v-if="i > 0" aria-hidden="true"> · </span>
        <span :data-test="`partner-identity-${p.key}`" :class="p.warn ? 'text-warning-700 font-medium' : ''" :title="p.title">{{ p.text }}</span>
      </template>
      <template v-if="$slots.default">
        <span aria-hidden="true"> · </span>
        <slot />
      </template>
    </p>
    <div v-if="mismatchLines.length" data-test="partner-identity-mismatch" role="status"
      class="mt-1.5 rounded-md border border-warning-200 bg-warning-50 px-3 py-2 text-xs text-warning-800 leading-snug">
      <p v-for="m in mismatchLines" :key="m.field" :data-test="`partner-identity-mismatch-${m.field}`" class="font-medium">{{ m.text }}</p>
      <p>{{ t('client.partner_identity.mismatch_effect') }}</p>
      <div v-if="canTakeFromCard" class="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1">
        <button type="button" :class="btnOutlineSm('warning')" data-test="partner-identity-take"
          :disabled="!!blockedText" :title="blockedText ?? undefined" @click="emit('take-from-card')">
          {{ t('client.partner_identity.take_from_card') }}
        </button>
        <span v-if="blockedText" data-test="partner-identity-blocked" class="text-neutral-600">{{ blockedText }}</span>
      </div>
    </div>
  </div>
</template>
