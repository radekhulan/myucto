/**
 * Příjem podle § 6 odst. 4 ZDP se do roku 2026 daní srážkou, od roku 2027
 * zálohou ze samostatného základu. Zrcadlí `SeparateTaxBaseRegime` na serveru;
 * rozhoduje zdaňovací období, ne den výplaty.
 */
const FIRST_SEPARATE_ADVANCE_TAX_YEAR = 2027

/** Klíč popisku pro rok, období `RRRR-MM` nebo datum `RRRR-MM-DD`. */
export function separateTaxKey(key: string, period: number | string | null | undefined): string {
  const year = typeof period === 'number' ? period : Number.parseInt(period ?? '', 10)
  return year >= FIRST_SEPARATE_ADVANCE_TAX_YEAR ? `${key}_from2027` : key
}
