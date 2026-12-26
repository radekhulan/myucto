import type { EetCapabilities } from '@/api/eet'
import type { PaymentMethod } from '@/api/invoices'
import { isCalendarIsoDate } from '@/utils/date'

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
  switch (method) {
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

type EetPeriod = Pick<EetCapabilities, 'enabled' | 'regime' | 'active_from' | 'active_to'>

export function validEetPeriod(caps: EetPeriod): boolean {
  const { enabled, regime, active_from: from, active_to: to } = caps
  return typeof enabled === 'boolean' && ['standard', 'exempt', 'eet_off'].includes(regime)
    && (from === null || (typeof from === 'string' && isCalendarIsoDate(from)))
    && (to == null || (typeof to === 'string' && isCalendarIsoDate(to)))
    && (!from || !to || from <= to)
}

export function eetActiveOn(capabilities: EetPeriod | null, day: string): boolean {
  return capabilities?.enabled === true
    && capabilities.regime === 'standard'
    && (!capabilities.active_from || day >= capabilities.active_from)
    && (!capabilities.active_to || day <= capabilities.active_to)
}
