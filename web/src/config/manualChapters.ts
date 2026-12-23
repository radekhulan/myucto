import { PAYROLL_MANUAL_CHAPTERS } from '@/config/payrollManualChapters'

export type ManualChapterRule = [RegExp, string]

export const MANUAL_CHAPTERS: ManualChapterRule[] = [
  [/^\/property\/funds(?:\/|$)/, '118_Zalohy_a_prijmy_vlastniku'],
  [/^\/property(?:\/|$)/, '116_Registr_domu_a_jednotek'],
  [/^\/imports\/money-s3(?:\/|$)/, '106_Prechod_z_Money_S3'],
  [/^\/imports\/pohoda(?:\/|$)/, '107_Prechod_z_POHODY'],
  [/^\/imports\/pamica(?:\/|$)/, '108_Prechod_z_PAMICA'],
  [/^\/imports\/premier(?:\/|$)/, '109_Prechod_z_PREMIER'],
  [/^\/imports\/abra-flexi(?:\/|$)/, '110_Prechod_z_ABRA_Flexi'],
  [/^\/imports\/checks(?:\/|$)/, '126_Kontrola_dat_po_prevodu'],
  [/^\/imports\/stereo-nx(?:\/|$)/, '21_Importy'],
  [/^\/imports(?:\/|$)/, '21_Importy'],
  [/^\/accounting\/setup-assistant(?:\/|$)/, '65_Sablony'],
  [/^\/admin\/bank-rule-templates(?:\/|$)/, '65_Sablony'],
  [/^\/templates(?:\/|$)/, '65_Sablony'],
  [/^\/purchase-invoices\/payment-orders(?:\/|$)/, '26_Platebni_prikazy'],
  [/^\/purchase-invoices\/ai-import(?:\/|$)/, '25_AI_extrakce'],
  [/^\/purchase-invoices\/export(?:\/|$)/, '24_Export_prijatych'],
  [/^\/purchase-invoices\/import(?:\/|$)/, '21_Importy'],
  [/^\/purchase-invoices(?:\/|$)/, '23_Prijate_faktury'],
  [/^\/invoices\/ai-import(?:\/|$)/, '21_Importy'],
  [/^\/invoices\/export(?:\/|$)/, '20_Exporty'],
  [/^\/invoices\/import(?:\/|$)/, '21_Importy'],
  [/^\/invoices\/new(?:\/|$)/, '15_Faktura_editor'],
  [/^\/invoices\/\d+(?:\/|$)/, '16_Faktura_PDF'],
  [/^\/invoices(?:\/|$)/, '14_Faktury'],
  [/^\/sales-quotes(?:\/|$)/, '124_Nabidky'],
  [/^\/recurring(?:\/|$)/, '17_Pravidelne_fakturace'],
  [/^\/clients(?:\/|$)/, '18_Klienti'],
  [/^\/projects(?:\/|$)/, '19_Zakazky'],
  [/^\/bank(?:\/|$)/, '29_Banka'],
  [/^\/gopay(?:\/|$)/, '33_GoPay'],
  [/^\/accounting\/cash(?:\/|$)/, '32_Pokladna'],
  [/^\/pos(?:\/|$)/, '32_Pokladna'],
  [/^\/other-items(?:\/|$)/, '52_Ucetni_denik'],
  [/^\/documents(?:\/|$)|^\/document-requests(?:\/|$)/, '34_Dokumenty'],
  [/^\/logbook(?:\/|$)/, '36_Kniha_jizd'],
  [/^\/stock(?:\/|$)/, '37_Sklad'],
  [/^\/eshop\/shoptet(?:\/|$)/, '39_Shoptet'],
  [/^\/eshop(?:\/|$)/, '38_Eshop'],
  [/^\/reports\/dph-book(?:\/|$)/, '42_Kniha_DPH'],
  [/^\/reports\/vat-by-dimension(?:\/|$)/, '42_Kniha_DPH'],
  [/^\/reports\/shv(?:\/|$)/, '44_Souhrnne_hlaseni'],
  [/^\/reports\/oss(?:-threshold)?(?:\/|$)/, '45_OSS'],
  [/^\/reports\/income-tax(?:\/|$)/, '43_Dan_z_prijmu'],
  [/^\/accounting\/nonprofit-dppo(?:\/|$)/, '43_Dan_z_prijmu'],
  // Oznámení podle § 38da a § 38e je popsané v kapitole o dani z příjmů,
  // ne u mezd: mzdových příjmů se obě podání netýkají.
  [/^\/reports\/foreign-income(?:\/|$)/, '43_Dan_z_prijmu'],
  [/^\/reports\/submissions(?:\/|$)/, '49_Archiv_podani_a_rekonciliace'],
  [/^\/reports\/monthly-export(?:\/|$)/, '48_Hromadny_export'],
  [/^\/reports\/(?:dph|kh|s74b|vat-corrections|vat-coefficient|s46)(?:\/|$)/, '41_Vykazy_DPH'],
  [/^\/reports\/(?:cnb-rate-audit|invoice-series-completeness)(?:\/|$)/, '46_Ucetni_kontroly_a_inventarizace'],
  [/^\/tax(?:\/|$)/, '47_Danovy_optimalizator'],
  [/^\/portfolio(?:\/|$)/, '51_Prehled_firem'],
  [/^\/automation(?:\/|$)/, '53_Automat'],
  [/^\/accounting\/manual-posting-queue(?:\/|$)/, '54_Rucni_fronta_doctovani'],
  [/^\/accounting\/general-ledger(?:\/|$)/, '55_Hlavni_kniha'],
  [/^\/accounting\/trial-balance(?:\/|$)/, '56_Obratova_predvaha'],
  [/^\/accounting\/balance-sheet(?:\/|$)/, '57_Rozvaha'],
  [/^\/accounting\/statement-mapping(?:\/|$)/, '57_Rozvaha'],
  [/^\/dimension-stats(?:\/|$)|^\/accounting\/dimension-profit(?:\/|$)|^\/company\/dimensions(?:\/|$)/, '114_Dimenze'],
  [/^\/purchase-approvals(?:\/|$)/, '114_Dimenze'],
  [/^\/purchase\/procurement(?:\/|$)/, '127_Flow_dokladu'],
  [/^\/accounting\/income-statement-by-function(?:\/|$)/, '59_Vysledovka_ucelova'],
  [/^\/accounting\/income-statement(?:\/|$)/, '58_Vysledovka_druhova'],
  [/^\/accounting\/saldo(?:\/|$)/, '60_Saldokonto'],
  [/^\/accounting\/unsettled-advances(?:\/|$)/, '60_Saldokonto'],
  [/^\/accounting\/document-completeness(?:\/|$)/, '61_Uplnost_dokladu'],
  [/^\/accounting\/monthly-check(?:\/|$)/, '62_Mesicni_kontrola'],
  [/^\/accounting\/monthly-report(?:\/|$)/, '63_Mesicni_report'],
  [/^\/accounting\/parallel-run(?:\/|$)/, '111_Soubeh_se_starym_systemem'],
  ...PAYROLL_MANUAL_CHAPTERS,
  [/^\/accounting\/payroll(?:\/|$)/, '64_Mzdy'],
  [/^\/accounting\/assets(?:\/|$)|^\/accounting\/small-assets(?:\/|$)/, '28_Majetek'],
  [/^\/accounting\/accounts(?:\/|$)/, '66_Ucetni_osnova'],
  [/^\/accounting\/offsets(?:\/|$)/, '67_Zapocty'],
  [/^\/admin\/accounting-activation(?:\/|$)/, '68_Aktivace_ucetnictvi'],
  [/^\/accounting\/balance-inventory(?:\/|$)/, '69_Inventarizace_rozvahovych_uctu'],
  [/^\/accounting\/section18-statements(?:\/|$)/, '70_Vykazy_podle_paragrafu_18'],
  [/^\/reports\/related-parties(?:\/|$)/, '71_Propojene_osoby'],
  [/^\/accounting\/nonprofit-capital(?:\/|$)/, '119_Investicni_zdroje_a_fondy'],
  [/^\/accounting\/nonprofit-funding(?:\/|$)/, '117_Granty_a_ucelove_dary'],
  [/^\/accounting\/nonprofit-membership(?:\/|$)/, '120_Clenove_a_clenske_prispevky'],
  [/^\/accounting\/periods(?:\/|$)/, '72_Uzaverka'],
  [/^\/accounting\/ai-assistant(?:\/|$)/, '123_AI_asistent'],
  [/^\/accounting\/journal(?:\/|$)/, '52_Ucetni_denik'],
  [/^\/accounting\/internal-documents(?:\/|$)/, '52_Ucetni_denik'],
  [/^\/accounting\/accruals(?:\/|$)/, '125_Casove_rozliseni'],
  [/^\/accounting\/(?:journal-rebook|posting-backfill)(?:\/|$)/, '52_Ucetni_denik'],
  [/^\/accounting(?:\/|$)|^\/utilities(?:\/|$)/, '73_Ucetni_nastroje'],
  [/^\/tax-evidence(?:\/|$)/, '74_Danova_evidence'],
  [/^\/admin\/suppliers(?:\/|$)/, '95_Multi_supplier'],
  [/^\/payment-cards(?:\/|$)/, '31_Platebni_karty'],
  [/^\/eet(?:\/|$)/, '121_EET'],
  [/^\/credit-cards(?:\/|$)/, '112_Kreditni_karty'],
  [/^\/admin\/databox(?:\/|$)/, '97_Datova_schranka'],
  [/^\/admin\/isds-gateway(?:\/|$)/, '98_Odesilaci_brana_ISDS'],
  [/^\/isds-gateway\/callback(?:\/|$)/, '98_Odesilaci_brana_ISDS'],
  [/^\/admin\/electronic-signatures(?:\/|$)/, '99_Elektronicke_podpisy'],
  [/^\/admin\/tax-constants(?:\/|$)/, '100_Danove_konstanty'],
  [/^\/admin\/(?:users|roles|activity-log|cron-jobs)(?:\/|$)/, '101_Bezpecnost'],
  [/^\/admin\/update(?:\/|$)/, '102_Aktualizace'],
  [/^\/admin\/(?:diagnostics|support)(?:\/|$)/, '999_Reseni_problemu'],
  [/^\/profile\/mcp-server(?:\/|$)/, '105_MCP_server'],
  [/^\/profile\/api-tokens(?:\/|$)/, '103_API'],
  [/^\/activation(?:\/|$)|^\/hosting(?:\/|$)/, '104_Licence_a_aktivace'],
  [/^\/instance-admin\/profile(?:\/|$)/, '08_Prihlaseni'],
  [/^\/instance-admin(?:\/|$)/, '96_Nastaveni'],

  [/^\/admin(?:\/|$)/, '96_Nastaveni'],
  [/^\/profile(?:\/|$)/, '101_Bezpecnost'],
  [/^\/portal\/mcp(?:\/|$)/, '105_MCP_server'],
  [/^\/portal(?:\/|$)/, '09_Klientsky_portal'],
  [/^\/crm(?:\/|$)/, '11_Zisk'],
  [/^\/group-stats(?:\/|$)/, '12_Trzby'],
  [/^\/stats(?:\/|$)/, '12_Trzby'],
  [/^\/purchase-stats(?:\/|$)/, '13_Naklady'],
  [/^\/$/, '10_Prehled'],
]

export function manualChapter(path: string): string | undefined {
  return MANUAL_CHAPTERS.find(([pattern]) => pattern.test(path))?.[1]
}

/**
 * Cesta, podle které se hledá kapitola. Stránka se záložkami v query stringu
 * (Importy mezd) by jinak na všech záložkách vedla do téže kapitoly — agenda
 * přechodu z jiného mzdového programu ale má svou vlastní. Záložka se proto
 * připojí jako segment; žádná z těch stránek nemá podroutu, takže se to
 * s ničím nesrazí.
 */
export function manualChapterPath(path: string, tab: unknown): string {
  return typeof tab === 'string' && /^[a-z_]+$/.test(tab) ? `${path}/${tab}` : path
}

const MANUAL_SUBSECTIONS: Record<string, string> = {
  '/admin/integrations/webhooks': '103_API#103927-odchozi-webhooky',
  '/reports/oss-threshold': '45_OSS#45103-sledovani-prahu-v-aplikaci',
}

export function manualHelpHref(path: string, tab: unknown, canonicalBaseUrl?: string | null): string {
  const context = manualChapterPath(path.replace(/\/$/, '') || '/', tab)
  const chapter = MANUAL_SUBSECTIONS[context] ?? manualChapter(context)
  const href = chapter ? `/manual?ch=${chapter}` : '/manual'
  if (!canonicalBaseUrl) return href

  try {
    return `${new URL(canonicalBaseUrl).origin}${href}`
  } catch {
    return href
  }
}
