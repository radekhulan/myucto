<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DphCrossCheckDocument, DphCrossCheckFinding } from '@/api/reports'
import type { PartnerDocumentKind } from '@/api/partnerIdentity'
import { formatDate } from '@/composables/useFormat'
import { useAuthStore } from '@/stores/auth'
import PaginationBar from '@/components/ui/PaginationBar.vue'
import DphCrossCheckDocumentLink from './DphCrossCheckDocumentLink.vue'
import PartnerFromCardDialog from '@/components/clients/PartnerFromCardDialog.vue'
import { partnerChangeBlockedText } from '@/components/clients/partnerIdentity'

/**
 * Tuzemská plnění v KH (A.4/A.5, B.2/B.3) s DIČ protistrany, které není platné české DIČ.
 * Každý doklad má odkaz na detail, na kartu partnera a, když karta nese jiné DIČ,
 * rovnou převzetí údajů z karty (zakázané v podaném nebo uzavřeném období).
 */
const props = defineProps<{ findings: DphCrossCheckFinding[] }>()
const emit = defineEmits<{ (e: 'changed'): void }>()
const { t } = useI18n()
const auth = useAuthStore()

const pageSize = 20
const pages = reactive<Record<string, number>>({})

const blocking = computed(() => props.findings.find(f => f.check === 'counterparty_dic_invalid') ?? null)
// Vybraná oprava (§ 42a, § 46, § 74b…) bez českého DIČ v KH chybí úplně, není ani v souhrnném řádku.
const correction = computed(() => props.findings.find(f => f.check === 'counterparty_dic_correction_missing') ?? null)
const info = computed(() => props.findings.find(f => f.check === 'counterparty_dic_foreign_customer') ?? null)
// Tvar DIČ sedí, ale ne kontrolní číslice: EPO ho odmítne, doklad v KH ale zůstává (neblokuje).
const checksum = computed(() => props.findings.find(f => f.check === 'counterparty_dic_checksum') ?? null)

function textKey(f: DphCrossCheckFinding): string {
  if (f.check === 'counterparty_dic_correction_missing') return 'correction_missing'
  if (f.blocking) return 'invalid'
  return f.check === 'counterparty_dic_checksum' ? 'checksum' : 'foreign_customer'
}

function paged(f: DphCrossCheckFinding): DphCrossCheckDocument[] {
  const page = pages[f.check] ?? 1
  return f.documents.slice((page - 1) * pageSize, page * pageSize)
}

function issueText(d: DphCrossCheckDocument): string {
  return t(`reports.counterparty_dic.issue.${d.issue ?? 'invalid_format'}`)
}

function canWrite(d: DphCrossCheckDocument): boolean {
  return !auth.isClientRole && auth.canWrite(d.source === 'purchase' ? 'purchase_invoices' : 'invoices')
}

const dialog = ref<{ kind: PartnerDocumentKind; id: number } | null>(null)
function take(d: DphCrossCheckDocument): void {
  dialog.value = { kind: d.source === 'purchase' ? 'purchase' : 'sale', id: d.invoice_id }
}
</script>

<template>
  <template v-for="(f, i) in [correction, blocking, checksum, info]" :key="f?.check ?? `none-${i}`">
    <div v-if="f" :data-test="`counterparty-dic-${f.check}`"
      :class="f.blocking ? 'bg-danger-50 border-danger-500/40 text-danger-700' : 'bg-neutral-50 border-neutral-300 text-neutral-600'"
      class="border rounded-md p-3 text-sm space-y-2">
      <strong>{{ t(`reports.counterparty_dic.${textKey(f)}_title`) }}</strong>
      <div>{{ t(`reports.counterparty_dic.${textKey(f)}_note`) }}</div>
      <ul class="space-y-1.5">
        <li v-for="d in paged(f)" :key="(d.doc_type ?? d.source) + d.invoice_id" class="flex flex-wrap items-center gap-x-2 gap-y-1" data-test="counterparty-dic-document">
          <DphCrossCheckDocumentLink :document="d" />
          <span v-if="d.partner_name">{{ d.partner_name }}</span>
          <span v-if="d.section" class="text-xs">{{ d.section }}</span>
          <span v-if="d.tax_date" class="text-xs">{{ t('reports.pending_approval.duzp') }} {{ formatDate(d.tax_date) }}</span>
          <span class="font-mono text-xs">{{ t('reports.counterparty_dic.on_document', { dic: d.document_dic || t('client.partner_identity.none') }) }}</span>
          <span v-if="d.card_dic && d.differs_from_card" class="font-mono text-xs">{{ t('reports.counterparty_dic.on_card', { dic: d.card_dic }) }}</span>
          <span class="text-xs">({{ issueText(d) }})</span>
          <button v-if="d.can_take_card && canWrite(d)" type="button" data-test="counterparty-dic-take"
            class="cursor-pointer text-xs font-medium underline hover:no-underline disabled:cursor-not-allowed disabled:no-underline disabled:opacity-60"
            :disabled="!!d.blocked" :title="partnerChangeBlockedText(t, d.blocked) ?? undefined" @click="take(d)">
            {{ t('client.partner_identity.take_from_card') }}
          </button>
          <RouterLink v-else-if="d.partner_id && auth.canWrite('clients') && !auth.isClientRole" :to="`/clients/${d.partner_id}/edit`"
            class="text-xs font-medium underline hover:no-underline" data-test="counterparty-dic-card">
            {{ t('reports.counterparty_dic.fix_card') }}
          </RouterLink>
          <span v-if="d.can_take_card && d.blocked" class="w-full text-xs opacity-80">{{ partnerChangeBlockedText(t, d.blocked) }}</span>
        </li>
      </ul>
      <PaginationBar embedded :page="pages[f.check] ?? 1" :per-page="pageSize" :total="f.documents.length" @update:page="pages[f.check] = $event" />
      <p v-if="f.blocking" class="text-xs text-danger-600">{{ t('reports.counterparty_dic.download_gate_hint') }}</p>
    </div>
  </template>
  <PartnerFromCardDialog v-if="dialog" :kind="dialog.kind" :invoice-id="dialog.id"
    @close="dialog = null" @applied="emit('changed')" />
</template>
