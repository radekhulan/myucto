import { computed, onScopeDispose, ref, watch } from 'vue'
import { purchaseInvoicesApi, type PurchasePaymentRegistryCheck } from '@/api/purchaseInvoices'
import type { PaymentAccountVerified } from '@/api/paymentOrders'

type Payee = { vendor_id: number | null; invoice_id?: number | null; account_number: string; bank_code: string; iban: string }
type Verification = { key: string; status: PaymentAccountVerified; checkedAt: string | null }

export function usePurchasePaymentRegistryCheck(payee: () => Payee) {
  const state = ref<Verification | null>(null)
  const busy = ref(false)
  const key = computed(() => {
    const account = payee()
    return JSON.stringify([account.invoice_id, account.vendor_id, account.account_number.trim(), account.bank_code.trim(), account.iban.replace(/\s+/g, '').toUpperCase()])
  })
  const result = computed(() => state.value?.key === key.value ? state.value : null)
  let version = 0
  let timer: ReturnType<typeof setTimeout> | null = null

  function applySaved(check: PurchasePaymentRegistryCheck | null | undefined) {
    version++
    if (timer !== null) clearTimeout(timer)
    busy.value = false
    state.value = check ? { key: key.value, status: check.status, checkedAt: check.checked_at } : null
  }

  watch(key, () => {
    const requestVersion = ++version
    if (timer !== null) clearTimeout(timer)
    const input = payee()
    const vendorId = input.vendor_id
    if (!vendorId) {
      busy.value = false
      return
    }
    const verificationKey = key.value
    busy.value = true
    timer = setTimeout(async () => {
      try {
        const check = await purchaseInvoicesApi.previewPaymentRegistry({ ...input, vendor_id: vendorId })
        if (version === requestVersion) state.value = { key: verificationKey, status: check.account_verified, checkedAt: check.checked_at }
      } catch {
        if (version === requestVersion && state.value?.key === verificationKey) state.value = null
      } finally {
        if (version === requestVersion) busy.value = false
      }
    }, 350)
  }, { flush: 'sync' })

  onScopeDispose(() => {
    version++
    if (timer !== null) clearTimeout(timer)
  })

  return { result, busy, applySaved }
}
