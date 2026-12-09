<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Client } from '@/api/clients'

export type PartnerIdentityPart = { key: string; text: string; warn?: boolean; title?: string }

const props = defineProps<{
  client: Pick<Client, 'ic' | 'dic' | 'is_vat_payer'> | null
  documentHasVat?: boolean
  extraParts?: PartnerIdentityPart[]
}>()

const { t } = useI18n()

const parts = computed<PartnerIdentityPart[]>(() => {
  const c = props.client
  if (!c) return []
  const out: PartnerIdentityPart[] = []
  const ic = (c.ic ?? '').trim()
  const dic = (c.dic ?? '').trim()
  if (ic) out.push({ key: 'ic', text: t('client.partner_info.ic', { value: ic }) })
  if (dic) out.push({ key: 'dic', text: t('client.partner_info.dic', { value: dic }) })
  if (c.is_vat_payer === true) {
    out.push({ key: 'vat', text: t('client.partner_info.vat_payer') })
  } else if (c.is_vat_payer === false) {
    const warn = !!props.documentHasVat
    out.push({ key: 'vat', text: t('client.partner_info.non_vat_payer'), warn, title: warn ? t('client.partner_info.non_vat_payer_with_vat') : undefined })
  } else {
    out.push({ key: 'vat', text: t('client.partner_info.vat_unverified') })
  }
  return [...out, ...(props.extraParts ?? [])]
})
</script>

<template>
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
</template>
