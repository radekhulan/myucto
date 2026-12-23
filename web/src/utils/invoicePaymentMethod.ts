import type { PaymentMethod } from '@/api/invoices'

export function invoicePaymentMethodLabel(
  t: (key: string, values: Record<string, string>, options: { locale?: string }) => string,
  method?: PaymentMethod | null,
  gatewayName?: string | null,
  locale?: string,
): string {
  const name = method === 'card_online' ? gatewayName?.trim() : undefined
  return name
    ? t('payment_method.card_online_named', { name }, { locale })
    : t(`payment_method.${method || 'bank_transfer'}`, {}, { locale })
}
