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
