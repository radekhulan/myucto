import type { EetCapabilities } from '@/api/eet'
import type { PaymentMethod } from '@/api/invoices'

export type RemotePaymentContext = {
  channel: 'bank_transfer' | 'card_online' | 'cash_on_delivery'
  contact_context: 'remote'
}

/**
 * Okolnosti úhrady pro EET u forem, které zákazník platí na dálku. Posílají se až po
 * potvrzení v okně, forma na faktuře sama nedokládá, jak platba proběhla. `null` =
 * hromadně potvrdit nejde (hotovost, karta na terminálu, zápočet), patří do „Přijmout platbu“.
 */
export function remotePaymentContext(method?: PaymentMethod | null): RemotePaymentContext | null {
  switch (method ?? 'bank_transfer') {
    case 'bank_transfer':
    case 'direct_debit':
      return { channel: 'bank_transfer', contact_context: 'remote' }
    case 'card_online':
      return { channel: 'card_online', contact_context: 'remote' }
    case 'cash_on_delivery':
      return { channel: 'cash_on_delivery', contact_context: 'remote' }
    default:
      return null
  }
}

/** Eviduje firma tržby k danému dni? Rozhoduje server, tady jde jen o to, na co se okno zeptá. */
export function eetActiveOn(
  capabilities: Pick<EetCapabilities, 'enabled' | 'regime' | 'active_from'> | null,
  day: string,
): boolean {
  return capabilities?.enabled === true
    && capabilities.regime === 'standard'
    && (!capabilities.active_from || day >= capabilities.active_from.slice(0, 10))
}
