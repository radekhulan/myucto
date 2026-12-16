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

/**
 * U neuhrazeného dokladu stojí „Spárovat s bankou“ hned za hlavní akcí úhrady, před úpravou
 * a odesláním. Jinak ji limit tlačítek v hlavičce (`desktop-inline`) u správce odsune do „…“,
 * protože místo zaberou Upravit vystavenou / Upravit (force).
 * Je-li úhrada jen sekundární akcí (primární je upomínka), předběhne úpravu spolu s párováním.
 */
export function prioritizeBankMatch(actions: ActionItem[], paymentKeys: readonly string[]): ActionItem[] {
  const bankMatch = actions.find(a => a.key === 'bank-match')
  if (!bankMatch || !isShown(bankMatch)) return actions
  const payments = actions.filter(a => paymentKeys.includes(a.key) && isShown(a) && (a.tier ?? 'secondary') === 'secondary')
  const lead = [...payments, bankMatch]
  return [...lead, ...actions.filter(a => !lead.includes(a))]
}
