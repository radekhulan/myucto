/**
 * Saldokontní, daňové a peněžní účty, které nesmí stát na položce dokladu jako protiúčet
 * výnosu nebo nákladu. Zrcadlo backendového SSOT `SettlementAccounts::PREFIXES`.
 */
export const SETTLEMENT_ACCOUNT_PREFIXES = ['311', '321', '314', '324', '325', '33', '34', '221', '211'] as const

export function isSettlementAccount(code: string): boolean {
  const trimmed = code.trim()
  return SETTLEMENT_ACCOUNT_PREFIXES.some(prefix => trimmed.startsWith(prefix))
}

/**
 * Účet, který smí stát na položce vydané i přijaté faktury a v pravidlech výnosů a nákladů:
 * aktivní a mimo saldokontní, daňové a peněžní účty. Rozvahové účty (131, 395, 042, 378)
 * patří sem také. Zrcadlo backendového `ProductPostingDefaults::validateDocumentItemAccount`.
 */
export function isDocumentItemAccount(account: { account_code: string; is_active: boolean }): boolean {
  return account.is_active && !isSettlementAccount(account.account_code)
}
