<script setup lang="ts">
import { ref, computed, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { useAuthStore } from '@/stores/auth'
import { useToast } from '@/composables/useToast'
import { accountingApi, type ChartAccount } from '@/api/accounting'
import type { BankTransaction } from '@/api/bank'
import { bankPostingApi, bankPostingErrorMessage, type PostResult } from '@/api/bankPosting'
import { btnFilledSm, btnOutlineSm, ICONS } from '@/components/ui/buttonStyles'
import PostTransactionModal from './PostTransactionModal.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import RepostModal from '@/components/accounting/RepostModal.vue'
import WorkspaceTeleport from '@/components/workspace/WorkspaceTeleport.vue'

const props = defineProps<{ tx: BankTransaction; currency: string; canRequestDocument?: boolean }>()
const emit = defineEmits<{ changed: []; posted: [{ result: PostResult; debit: string; credit: string }]; 'request-document': [] }>()

const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()

const posting = computed(() => props.tx.posting ?? null)
const payrollPostingBlocked = computed(() => posting.value?.payroll_posting_blocked === true)
const isIgnored = computed(() => props.tx.match_status === 'ignored')
const periodClosed = computed(() => props.tx.period_closed === true || posting.value?.note === 'period_closed')

// Cizí měnu ručně zaúčtovat LZE — automatika ji odmítá (pravidla pracují s CZK částkou), ale
// člověk s doklady v ruce ji zaúčtovat umí. Bez toho by cizoměnové pohyby visely ve frontě navždy
// a nešly zaúčtovat vůbec nijak (back-end to povoluje přes assertPostableTx(allowForeign: true)).
const canPost = computed(() =>
  auth.canWrite('bank.post') && !payrollPostingBlocked.value && !isIgnored.value && !periodClosed.value
    && (posting.value === null || posting.value.status === null),
)

const busy = ref(false)
const showModal = ref(false)
const repostOpen = ref(false)

/**
 * Přeúčtovat = OPRAVA kontace, která v deníku je — na rozdíl od „Zrušit zaúčtování",
 * které pohyb vrátí do fronty a nechá ho nezaúčtovaný. Bez toho se špatná kontace
 * opravovala jen tou okliku (unpost → znovu zaúčtovat), která v zamčeném období
 * vůbec nejde: `unpost` odmítne storno mimo otevřené a nezamčené období, kdežto
 * přeúčtování tam zápis stornuje protizápisem a opravu zapíše novým zápisem (§35).
 *
 * Bankovní invarianty (pohyb na 221 = částka výpisu, analytika vlastního účtu) hlídá
 * server toutéž cestou jako u ručního zaúčtování — viz BankPostingService::prepareRepostLines().
 */
const canRepost = computed(() =>
  !payrollPostingBlocked.value && posting.value?.status === 'posted' && auth.canWrite('accounting'))

async function onReposted() {
  toast.success(t('accounting.repost.done'))
  emit('changed')
}

/*
 * Dialog přeúčtování zůstává TADY (spolu s kontrolou práva a stavu), ale
 * spouští ho položka „…" nabídky, kterou skládá `BankTransactionRow`. Kdyby
 * si nabídku otevírala sama, měl by řádek dvě „…" vedle sebe.
 */
defineExpose({ canRepost, openRepost: () => { repostOpen.value = true } })

// Inline override kontace při schvalování
const overrideOpen = ref(false)
const accounts = ref<ChartAccount[]>([])
const activeAccounts = computed(() =>
  accounts.value.filter(a => a.is_active).sort((a, b) => a.account_code.localeCompare(b.account_code)),
)
const overrideDebit = ref('')
const overrideCredit = ref('')
const accountListId = `posting-row-actions-coa-${useId()}`

async function toggleOverride() {
  overrideOpen.value = !overrideOpen.value
  if (overrideOpen.value) {
    overrideDebit.value = posting.value?.debit_account_code ?? ''
    overrideCredit.value = posting.value?.credit_account_code ?? ''
    if (accounts.value.length === 0) {
      try { accounts.value = await accountingApi.listAccounts() } catch { /* datalist jen našeptává */ }
    }
  }
}

async function approve() {
  if (busy.value || !posting.value?.suggestion_id) return
  busy.value = true
  try {
    const overrides = overrideOpen.value && overrideDebit.value && overrideCredit.value
      ? { debit_account_code: overrideDebit.value, credit_account_code: overrideCredit.value }
      : undefined
    await bankPostingApi.approveSuggestion(posting.value.suggestion_id, overrides)
    toast.success(t('bank.posting.posted_done'))
    emit('changed')
  } catch (e) {
    toast.error(bankPostingErrorMessage(e, t))
    emit('changed') // suggestion_not_pending → parent reload
  } finally {
    busy.value = false
  }
}

async function reject() {
  if (busy.value || !posting.value?.suggestion_id) return
  busy.value = true
  try {
    const res = await bankPostingApi.rejectSuggestion(posting.value.suggestion_id)
    if (res.rule_disabled) toast.warning(t('bank.posting.rule_disabled_toast'))
    emit('changed')
  } catch (e) {
    toast.error(bankPostingErrorMessage(e, t))
    emit('changed')
  } finally {
    busy.value = false
  }
}

const unpostConfirm = ref(false)

function unpost() {
  if (busy.value) return
  unpostConfirm.value = true
}

async function confirmUnpost() {
  unpostConfirm.value = false
  if (busy.value) return
  busy.value = true
  try {
    await bankPostingApi.unpost(props.tx.id)
    toast.success(t('bank.posting.unpost_done'))
    emit('changed')
  } catch (e) {
    toast.error(bankPostingErrorMessage(e, t))
  } finally {
    busy.value = false
  }
}

function onPosted(payload: { result: PostResult; debit: string; credit: string }) {
  showModal.value = false
  emit('posted', payload)
  emit('changed')
}
</script>

<template>
  <!-- Návrh má tři tlačítka: řadí se přímo do pruhu akcí řádku, aby s „…" zabrala nejvýš dva řádky. -->
  <div v-if="!payrollPostingBlocked" :class="!canPost && posting?.status === 'suggested' ? 'contents' : 'inline-flex flex-col items-end gap-1'">
    <!-- Zaúčtovat… -->
    <button v-if="canPost" @click="showModal = true" :disabled="busy" :class="btnFilledSm('primary')">
      <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.coin"/></svg>
      {{ t('bank.posting.action_post') }}
    </button>

    <!-- Návrh: Schválit / Odmítnout -->
    <template v-else-if="posting?.status === 'suggested' && auth.canWrite('bank.post')">
      <div class="contents">
        <button @click="approve" :disabled="busy || periodClosed"
          :title="periodClosed ? t('bank.posting.period_closed_badge') : undefined"
          :class="btnFilledSm('success')">
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.check"/></svg>
          {{ t('bank.posting.action_approve') }}
        </button>
        <button @click="reject" :disabled="busy" :class="btnOutlineSm('neutral')">
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.x"/></svg>
          {{ t('bank.posting.action_reject') }}
        </button>
        <button type="button" @click="toggleOverride" :disabled="busy" :class="btnOutlineSm('primary')" :aria-expanded="overrideOpen" data-test="posting-override">
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.edit"/></svg>
          {{ t('bank.posting.override_accounts') }}
        </button>
      </div>
      <div v-if="overrideOpen" class="order-last flex w-full items-center justify-end gap-1">
        <input v-model="overrideDebit" :list="accountListId" type="text" :placeholder="t('bank.posting.debit')"
          class="w-20 h-7 px-1.5 border border-neutral-300 rounded text-xs font-mono" />
        <span class="text-neutral-400">/</span>
        <input v-model="overrideCredit" :list="accountListId" type="text" :placeholder="t('bank.posting.credit')"
          class="w-20 h-7 px-1.5 border border-neutral-300 rounded text-xs font-mono" />
      <datalist :id="accountListId">
          <option v-for="a in activeAccounts" :key="a.id" :value="a.account_code">{{ a.account_code }} - {{ a.name }}</option>
        </datalist>
      </div>
    </template>

    <!-- Zaúčtováno: opravit kontaci (Přeúčtovat) nebo zaúčtování zrušit úplně. -->
    <!--
      Přeúčtovat je vzácný administrativní zásah, takže patří do „…" nabídky
      řádku (skládá ji `BankTransactionRow` a spouští přes `openRepost()`).
      Dvě plná tlačítka pod sebou dělala z každého zaúčtovaného řádku dva
      pruhy. Zrušit zaúčtování zůstává vidět — je to běžnější oprava.
    -->
    <div v-else-if="posting?.status === 'posted' && auth.canWrite('bank.unpost')"
      class="inline-flex flex-wrap items-center justify-end gap-1">
      <button @click="unpost" :disabled="busy" :class="btnOutlineSm('neutral')">
        <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" :d="ICONS.uturn"/></svg>
        {{ t('bank.posting.action_unpost') }}
      </button>
    </div>

    <ConfirmDialog v-if="unpostConfirm"
      :title="t('bank.posting.action_unpost')" :message="t('bank.posting.unpost_confirm')"
      :confirm-label="t('bank.posting.action_unpost')" variant="danger"
      @confirm="confirmUnpost" @cancel="unpostConfirm = false" />

    <WorkspaceTeleport>
      <PostTransactionModal v-if="showModal" :tx="tx" :currency="currency" :can-request-document="canRequestDocument"
        @posted="onPosted" @close="showModal = false" @request-document="emit('request-document')" />
      <RepostModal v-if="repostOpen" :open="repostOpen" source="bank-transactions" :doc-id="tx.id"
        :doc-label="tx.description || tx.variable_symbol"
        @close="repostOpen = false" @reposted="onReposted" @dimensions-saved="emit('changed')" />
    </WorkspaceTeleport>
  </div>
</template>
