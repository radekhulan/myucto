import { useI18n } from 'vue-i18n'
import { apiErrorCode } from '@/api/errors'
import { confirmDialog } from '@/composables/useConfirmDialog'
import { formatMoneyMinor } from '@/composables/useFormat'

interface TargetChange {
  recipient_name: string
  amount_minor: number
  previous_account: string | null
  account: string
  account_changed: boolean
  symbols: Array<{
    kind: 'variable_symbol' | 'specific_symbol' | 'constant_symbol'
    previous: string | null
    current: string | null
  }>
}

/**
 * Odešle platbu a při změně účtu nebo symbolů instituce si vyžádá potvrzení.
 * Vrací `null`, když uživatel nové údaje nepotvrdí.
 */
export function usePaymentTargetChange() {
  const { t } = useI18n()

  function describe(change: TargetChange): string {
    const values = {
      name: change.recipient_name,
      amount: formatMoneyMinor(change.amount_minor, 'CZK'),
      current: change.account,
      previous: change.previous_account ?? '',
    }
    const key = !change.account_changed
      ? 'same_account'
      : change.previous_account === null ? 'account_unknown' : 'account'
    const none = t('payroll.payments.target_change.none')
    return [
      t(`payroll.payments.target_change.${key}`, values),
      ...change.symbols.map(symbol => t(`payroll.payments.target_change.${symbol.kind}`, {
        current: symbol.current ?? none,
        previous: symbol.previous ?? none,
      })),
    ].join(', ')
  }

  async function sendConfirmed<T>(
    send: (confirmation?: string) => Promise<T>,
  ): Promise<T | null> {
    let confirmation: string | undefined
    for (;;) {
      try {
        return await send(confirmation)
      } catch (error) {
        if (apiErrorCode(error) !== 'payment_target_changed') throw error
        const detail = (error as {
          response: { data: { error: { changes: TargetChange[], confirmation: string } } }
        }).response.data.error
        const confirmed = await confirmDialog({
          title: t('payroll.payments.target_change.title'),
          message: [
            t('payroll.payments.target_change.intro'),
            ...detail.changes.map(describe),
          ].join('\n\n'),
          confirmLabel: t('payroll.payments.target_change.confirm'),
        })
        if (!confirmed) return null
        confirmation = detail.confirmation
      }
    }
  }

  return { sendConfirmed }
}
