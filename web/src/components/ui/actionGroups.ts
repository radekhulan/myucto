import type { ActionItem } from './ActionBar.vue'

/**
 * Nadpisy skupin v nabídce „…“ detailu dokladu (vydaná i přijatá faktura).
 * Obě stránky skládají nabídku ze stejných skupin, aby se v nich uživatel orientoval stejně.
 */
export function documentActionGroups(t: (key: string) => string) {
  return {
    payments: t('common.action_groups.payments'),
    communication: t('common.action_groups.communication'),
    accounting: t('common.action_groups.accounting'),
    documents: t('common.action_groups.documents'),
    create: t('common.action_groups.create'),
  }
}

const isShown = (a: ActionItem) => a.show === undefined || !!a.show

export function prioritizeAfterPayment(actions: ActionItem[], paymentKeys: readonly string[], key: 'send' | 'bank-match'): ActionItem[] {
  const next = actions.find(a => a.key === key)
  if (!next || !isShown(next)) return actions
  const payments = actions.filter(a => paymentKeys.includes(a.key) && isShown(a) && (a.tier ?? 'secondary') === 'secondary')
  const lead = [...payments, next]
  return [...lead, ...actions.filter(a => !lead.includes(a))]
}
