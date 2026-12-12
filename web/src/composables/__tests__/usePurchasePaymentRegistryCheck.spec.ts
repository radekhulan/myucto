import { effectScope, reactive } from 'vue'
import { describe, expect, it, vi } from 'vitest'
import { usePurchasePaymentRegistryCheck } from '../usePurchasePaymentRegistryCheck'

const preview = vi.hoisted(() => vi.fn())
vi.mock('@/api/purchaseInvoices', () => ({ purchaseInvoicesApi: { previewPaymentRegistry: preview } }))

describe('usePurchasePaymentRegistryCheck', () => {
  it('ověří nový účet až po dopsání a zahodí pozdní odpověď k předchozímu účtu', async () => {
    vi.useFakeTimers()
    const scope = effectScope()
    try {
      const current = reactive({ vendor_id: 1, account_number: '', bank_code: '0100', iban: '' })
      let finishFirst: (value: object) => void = () => undefined
      preview.mockImplementationOnce(() => new Promise(resolve => { finishFirst = resolve }))
      preview.mockResolvedValueOnce({ account_verified: 'not_listed', checked_at: '2026-12-10T12:15:00Z' })
      const check = scope.run(() => usePurchasePaymentRegistryCheck(() => current))!

      current.account_number = '100'
      current.account_number = '1000000005'
      await vi.advanceTimersByTimeAsync(349)
      expect(preview).not.toHaveBeenCalled()
      await vi.advanceTimersByTimeAsync(1)
      expect(preview).toHaveBeenCalledTimes(1)

      current.account_number = '2000000010'
      await vi.advanceTimersByTimeAsync(350)
      expect(check.result.value?.status).toBe('not_listed')
      finishFirst({ account_verified: 'verified', checked_at: '2026-12-10T12:10:00Z' })
      await Promise.resolve()

      expect(check.result.value?.status).toBe('not_listed')
      expect(check.result.value?.checkedAt).toBe('2026-12-10T12:15:00Z')
    } finally {
      scope.stop()
      vi.useRealTimers()
    }
  })
})
