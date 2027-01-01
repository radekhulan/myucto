import { api } from './client'
import type { DocumentListFilterParams, DocumentListInsights } from './documentList'
import { requestSupplierId } from '@/workspace/supplierContext'

export type { BankReconciliationCandidate } from '@/types/bankReconciliation'

export interface BankPaymentCandidate {
  id: number
  statement_id: number
  posted_at: string
  amount: number
  currency: string
  counterparty_name: string | null
  variable_symbol: string | null
  description: string | null
  bank_ref: string | null
  account_number: string
  bank_code: string | null
}

/** Shrnutí párovaného dokladu pro záhlaví dialogu „Spárovat s bankou“. */
export interface BankPaymentCandidateDocument {
  id: number
  type: 'invoice' | 'purchase_invoice'
  number: string | null
  variable_symbol: string | null
  currency: string
  issue_date: string | null
  due_date: string | null
  amount_to_pay: number
  remaining: number
  status: string
}

export type BankBatchMatchTarget = { type: 'invoice' | 'purchase_invoice'; id: number; ref: string | null }
export const BANK_BATCH_MATCH_LIMIT = 100

export interface BankBatchMatchPreview {
  currency: string
  paid_cents: number
  remaining_cents: number
  selected_cents: number | null
  blocked: 'currency' | 'overpayment' | null
  items: BankPaymentCandidate[]
  version: string
}

/** Důvod, proč se platba při vystavení záloh z plateb přeskočí (AdvancesFromPaymentsPlanner). */
export type AdvanceFromPaymentReason =
  | 'already_matched' | 'ignored' | 'not_free' | 'currency' | 'no_variable_symbol'
  | 'unknown_customer' | 'ambiguous_customer' | 'proforma_exists' | 'period_closed'
  | 'date_locked' | 'vat_period_filed' | 'no_vat_rate' | 'customer_changed'
  | 'step_failed' | 'conflict' | 'failed' | 'not_found'

export interface AdvanceFromPaymentRow {
  transaction_id: number
  posted_at: string
  amount: number
  currency: string
  variable_symbol: string | null
  counterparty_name: string | null
  client_id: number | null
  client_name: string | null
  candidates: Array<{ client_id: number; client_name: string }>
  existing_proforma: { id: number; varsymbol: string | null } | null
  item: { description: string; vat_rate_id: number; vat_rate: number; prices_include_vat: boolean; unit: string; source: string } | null
  /** Vznikne i daňový doklad k přijaté platbě (plátce DPH ke dni platby). */
  tax_document: boolean
  ready: boolean
  reason: AdvanceFromPaymentReason | null
  /** Upřesnění důvodu (podané období, hláška kroku). */
  detail: string | null
  step?: string
  created?: boolean
  proforma_id?: number
  proforma_varsymbol?: string | null
  tax_document_id?: number | null
  tax_document_varsymbol?: string | null
}

export interface AdvancesFromPaymentsSummary {
  incoming: number
  ready: number
  skipped: number
  outgoing: number
  ready_amount: number
  tax_documents: number
  created?: number
}

export interface AdvancesFromPaymentsPreview {
  rows: AdvanceFromPaymentRow[]
  summary: AdvancesFromPaymentsSummary
  execute_limit: number
}

export interface BankBatchMatchResult {
  items: Array<{ id: number; posting: MatchPostingResult | null }>
}

export interface BankStatement {
  id: number
  /** Zdroj výpisu: 'gpc' = nahraný/importovaný GPC výpis, 'pdf' = rozparsovaný PDF výpis (banka bez GPC exportu), 'email_notice' = měsíční agregát e-mailových avíz, 'idoklad' = měsíční agregát pohybů z iDokladu, 'import' = migrace z jiného účetního systému. */
  source?: 'gpc' | 'pdf' | 'email_notice' | 'idoklad' | 'bank_api' | 'import'
  file_name: string
  account_number: string
  /** Kód banky (4místný), pokud je u výpisu evidovaný — pro zobrazení „účet / kód". */
  bank_code?: string | null
  /** Vlastní pojmenování účtu z currencies.label (např. "CZK — Fio Bank"), pokud match. */
  account_label: string | null
  currency: string | null
  statement_date: string
  statement_number: string | null
  prev_balance: number | null
  curr_balance: number | null
  balance_calculation?: {
    status: 'calculated' | 'confirmed' | 'missing_anchor' | 'mismatch' | 'unavailable'
    from?: string
    to?: string
    opening?: number | null
    closing?: number | null
    confirmed_closing?: number | null
    fio_month_verified?: boolean
    bank_statement_id?: number | null
    difference?: number | null
    /** Rozdíl mezi zůstatkem hlášeným bankou (avízo) a zůstatkem dopočteným z evidovaných pohybů — nenačtený nebo přebývající pohyb. */
    unexplained_difference?: number | null
    credit?: number
    debit?: number
    transaction_count?: number
  } | null
  transaction_count: number
  matched_count: number
  /** Nespárované pohyby, u kterých se faktura nečeká (vlastní převod, mzda). */
  non_invoice_count?: number
  /** Ignorované pohyby kromě avíz převzatých výpisem (ta nese superseded_count). */
  ignored_count?: number
  /** Avíza, jejichž pohyb převzal oficiální výpis — vyřešená, nepárují se znovu. */
  superseded_count?: number
  /** Počet skutečných pohybů bez aktivního účetního zápisu (ignorované položky se nepočítají). */
  unposted_count: number
  /** Pohyby, které import uložil, ale jejich zpracování (párování, zaúčtování) selhalo. */
  unprocessed_count?: number
  /** Výpis má nezpracované pohyby — dokončí je „Znovu spárovat". */
  processing_failed?: boolean
  imported_at: string
  has_file: boolean
  /** Je k výpisu přiložené PDF (bank_statements.pdf_content)? */
  has_pdf: boolean
  /** Původní název nahraného PDF, pokud je. */
  pdf_name?: string | null
  evidence_pdfs?: Array<{ id: number; pdf_name: string | null }>
  /** Zdrojové výpisy měsíčního výpisu API; v seznamu výpisů jsou skryté. */
  evidence_statements?: Array<{ id: number; file_name: string | null; source: string; statement_date: string | null; transaction_count: number }>
  /** Výpis je zdrojem měsíčního výpisu API (smazat jde jen s odpojením od měsíce). */
  api_evidence?: boolean
  /** Měsíční výpis API (jen v seznamu); průběžně se doplňuje z banky a smazat nejde. */
  api_month?: boolean
}

export type MatchStatus = 'unmatched' | 'auto_exact' | 'auto_partial' | 'manual' | 'ignored'
export type PostingFilter = 'unposted' | 'posted'

/** Sloupce, podle kterých server řadí pohyby (whitelist BankTransactionSort). */
export type BankTransactionSortKey =
  | 'posted_at' | 'amount' | 'variable_symbol' | 'counterparty' | 'invoice' | 'status' | 'posting' | 'account'

/** Zkrácená poznámka účetního zápisu v řádku pohybu (plná verze = JournalNote). */
export interface BankTransactionJournalNote {
  id: number
  body: string
  pinned: boolean
}

export interface BankTransaction {
  id: number
  /** 'statement' = z nahraného výpisu, 'email_notice' = z e-mailového avíza, 'idoklad' = z pohybu importovaného z iDokladu. */
  source?: 'statement' | 'email_notice' | 'idoklad'
  statement_id: number
  posted_at: string
  amount: number
  /** Disponibilní zůstatek účtu z e-mailového avíza (Creditas/Fio/RB); u GPC transakcí null. */
  balance?: number | null
  currency: string | null
  /** Částka v CZK (u korunového pohybu = amount). null = kurz ke dni pohybu není k dispozici. */
  amount_czk?: number | null
  /** Kurz použitý pro amount_czk — týž, jakým se pohyb zaúčtuje (pevný kurz firmy → ČNB). */
  fx_rate?: number | null
  variable_symbol: string | null
  constant_symbol: string | null
  specific_symbol: string | null
  counterparty_account: string | null
  counterparty_bank: string | null
  counterparty_name: string | null
  /** Poslední čtyři číslice platební karty (celé číslo aplikace nezná). */
  card_last4?: string | null
  /** Původní částka platby v cizí měně (karta 5,00 USD z korunového účtu), se znaménkem pohybu. */
  original_amount?: number | string | null
  original_currency?: string | null
  /** Karta firmy podle koncovky a data pohybu — jen v detailu výpisu. */
  card?: import('./paymentCards').PaymentCardSummary | null
  description: string | null
  bank_ref: string | null
  end_to_end_reference?: string | null
  matched_invoice_id: number | null
  matched_purchase_invoice_id?: number | null
  matched_varsymbol?: string | null
  matched_invoice_amount?: number | null
  matched_client_name?: string | null
  /** Číslo přijaté faktury (vendor_invoice_number, fallback varsymbol), pokud je transakce spárovaná s přijatou. */
  matched_purchase_ref?: string | null
  /** Název dodavatele spárované přijaté faktury. */
  matched_vendor_name?: string | null
  /** Seznam vystavených faktur uhrazených touto transakcí (sloučená úhrada → víc než 1). */
  matched_invoices?: MatchedInvoice[]
  matched_purchase_invoices?: MatchedPurchaseInvoice[]
  /** Ostatní pohledávky a závazky, kterým je pohyb přiřazen (match_status zůstává unmatched). */
  matched_other_items?: MatchedOtherItem[]
  matched_membership_claims?: Array<{ claim_id: number; member_id: number; member_number: string; title_key: string; amount_cents: string }>
  ignore_origin?: string | null
  ignore_note?: string | null
  /** Avízo, jehož pohyb převzal oficiální výpis (jen detail výpisu). */
  notice_superseded?: boolean
  resolution?: 'payroll' | 'transfer' | 'outside_saldo' | 'membership' | null
  match_available?: boolean
  ignore_available?: boolean
  match_status: MatchStatus
  /** Kód důvodu posledního neúspěšného automatického párování (#46), např. `no_invoice_with_vs`. */
  match_reason?: string | null
  matched_at: string | null
  /** Datum pohybu nemá otevřené účetní období nebo spadá do účetního zámku. */
  period_closed?: boolean
  /** Dimenze pohybu (typ → hodnota); jen u firmy se zapnutými dimenzemi. */
  dimensions?: import('./dimensions').DimensionMap
  /** Typy z `dimensions`, které pohybu zapsalo pravidlo účtování (ostatní jsou zadané ručně). */
  rule_dimension_types?: number[]
  /** Stav zaúčtování transakce (Epic AUTOMATIZACE) — jen u double_entry firmy, jinak null. */
  posting?: {
    status?: 'posted' | 'suggested' | null
    counter_account_codes?: string[]
    payroll_matched?: boolean
    /** Zaúčtováno mimo saldokontní účty (daň, odvod, poplatek, splátka) — pohyb doklad nečeká. */
    outside_saldo?: boolean
    payroll_posting_blocked?: boolean
    journal_entry_id?: number
    document_no?: string
    /** Poznámky zápisu `journal_entry_id` (připnuté první) — žijí v deníku, pohyb je jen ukazuje. */
    journal_notes?: BankTransactionJournalNote[]
    automated?: boolean
    automation_source?: 'rule' | 'learned' | 'payment_match' | 'transfer' | 'detector' | 'schedule' | 'knn' | 'llm'
    suggestion_id?: number
    suggestion_source?: 'rule' | 'learned' | 'payment_match' | 'transfer' | 'detector' | 'schedule' | 'knn' | 'llm'
    rule_id?: number
    rule_name?: string
    debit_account_code?: string
    credit_account_code?: string
    note?: string
    /** Zdůvodnění čekajícího AI návrhu (LLM text, u KNN „looks_like:#id"). */
    ai_reasoning?: string | null
    ai_confidence_band?: 'suggest' | 'review' | null
    /** AI pohyb neklasifikovala: zúčtovací případ, patří spárovat nebo k němu vytvořit doklad. */
    ai_hint?: 'settlement_case'
    ai_hint_reason?: 'history' | 'institution' | 'known_partner' | string
    transfer?: {
      direction: 'out' | 'in'
      own_account_label: string | null
      pair: { tx_id: number; statement_id: number; posted_at: string; entry_id: number | null } | null
      /** Převod mezi účty v různých měnách: automatika ho jen označí, zaúčtuje se ručně. */
      cross_currency?: boolean
    }
  } | null
}

/** Výsledek zaúčtování z hooku match/rematch (M5) — FE toastuje rozdíl „spárováno" × „a zaúčtováno". */
export interface MatchPostingResult {
  action: 'posted' | 'suggested' | 'skipped'
  reason?: string
  /** `advance_refund_unsettled` = vratka zálohy se nepromítla do zúčtování konečné faktury. */
  warnings?: string[]
}

export interface PayoutAllocation {
  invoice_id: number
  amount_cents: number
}

/** Jedna vystavená faktura uhrazená bankovní transakcí (z invoice_payments). */
export interface MatchedInvoice {
  invoice_id: number
  varsymbol: string | null
  invoice_type: string
  amount: number
  client_name: string | null
}

export interface MatchedOtherItem {
  other_item_id: number
  document_no: string | null
  side: 'receivable' | 'payable'
  partner_name: string | null
  amount: number
  /** Měna úhrady položky (EUR položka může být hrazená korunovým pohybem). */
  currency?: string
  /** EUR úhrada zaúčtovala celý pohyb, žádná jeho část nezbývá pro další přiřazení. */
  whole_movement?: boolean
}

export interface MatchedPurchaseInvoice {
  purchase_invoice_id: number
  ref: string | null
  vendor_name: string | null
  amount: number
  currency: string
}

/** Kandidát na spárování dle částky + data (±14 dní, fallback ±90 dní) — vystavená i přijatá faktura. */
export interface MatchCandidate {
  /** `other_item` = ostatní pohledávka/závazek (kandidáti z /accounting/other-items/bank-candidates). */
  type: 'invoice' | 'purchase_invoice' | 'other_item'
  id: number
  /** Jen u `other_item`: strana položky. */
  side?: 'receivable' | 'payable'
  /** Jen u `other_item`: síla shody 0 až 100, důvody a splátka, jejíž zbytek odpovídá platbě. */
  requires_payment_components?: boolean
  /** Jen u EUR `other_item`: úhradu jde rozdělit na jistinu, úrok a poplatek (bez kalendáře splátek). */
  allows_payment_components?: boolean
  /** Jen u EUR `other_item` a korunového pohybu: banka měnu převedla, zadává se částka v EUR. */
  requires_foreign_amount?: boolean
  match_score?: number
  match_reasons?: Array<'variable_symbol' | 'counterparty_account' | 'installment_amount' | 'installment_due' | 'remaining_amount'>
  installment?: { id: number; position: number; due_on: string; remaining_amount: number } | null
  ref: string | null
  amount: number
  currency: string
  /** Částka přepočtená do měny transakce (jen u cross-currency, jinak null). */
  converted_amount: number | null
  converted_currency: string | null
  issue_date: string
  due_date: string | null
  party: string | null
  /** Faktura je už zaplacená — UI zobrazí varovný štítek (duplicitní/druhá platba). */
  paid: boolean
  /** Doklad už plně kryje jiná platba (banka, pokladna, zápočet). Párování vytvoří druhou úhradu. */
  settled?: boolean
  /** Fallback kandidát bez FX převodu — syrová částka sedí, ale měna faktury neodpovídá
   *  měně transakce (klient zaplatil "stejné číslo" z cizoměnového účtu). Ověřit ručně. */
  currency_mismatch: boolean
}

/** Jedna faktura v návrhu sloučené úhrady. */
export interface SplitSuggestionInvoice {
  id: number
  ref: string | null
  amount: number
  currency: string
  /** Částka přepočtená do měny platby (jen u cross-currency, jinak null). */
  converted: number | null
  /** Faktura je už zaplacená → spárování = rekonciliace existující platby (ne nová úhrada). */
  is_paid?: boolean
  issue_date: string
  due_date: string | null
  vendor_name?: string | null
}

/** Návrh kombinace faktur jednoho klienta, jejíž součet odpovídá příchozí platbě. */
export interface SplitSuggestion {
  document_type?: 'invoice' | 'purchase_invoice'
  /** Sloučená vratka: příchozí platba za více přijatých dobropisů (párují se jako přijaté doklady). */
  refund?: boolean
  client_id: number | null
  client_name: string | null
  currency: string
  total: number
  count: number
  invoices: SplitSuggestionInvoice[]
}

export interface MatchSignalMap { [signal: string]: number }

export interface MatchSuggestionCandidate {
  type: 'invoice' | 'purchase_invoice' | 'split'
  /** Pořadí kandidáta v uloženém návrhu (pro potvrzení); chybí u starší odpovědi. */
  index?: number
  /** Po vyřazení uhrazených kandidátů zbyl jediný — doporučené párování. */
  recommended?: boolean
  invoice_id: number | null
  invoice_ids: number[] | null
  purchase_invoice_id: number | null
  score: number
  signals: MatchSignalMap
  flags: string[]
  fee_amount: number | null
  overpayment_amount: number | null
  display: {
    ref: string | null
    party: string | null
    amount: number
    currency: string
    due_date: string | null
    paid: boolean
    /** Faktura s pozastávkou: část k úhradě nyní (k úhradě − pozastávka). */
    amount_now?: number | null
  }
}

export interface MatchSuggestion {
  id: number
  bank_transaction_id: number
  kind: 'single' | 'split' | 'vs_typo' | 'overpayment' | 'fee_gap'
  reason: string
  top_score: number
  margin: number | null
  deterministic_core: boolean
  status: string
  candidates: MatchSuggestionCandidate[]
  created_at: string
}

/** Stránkovací meta (jednotný kontrakt list endpointů). */
export interface PageMeta {
  total: number
  page: number
  per_page: number
  pages: number
}

/** Souhrn pro měsíční avízo-výpis (source='email_notice') — počítaný na backendu přes
 *  VŠECHNY transakce výpisu, nezávisle na stránkování/filtru transakcí v detailu. */
export interface BankStatementNoticeSummary {
  balance: number | null
  balance_at: string | null
  credit: number
  debit: number
}

export interface BankStatementDetail extends BankStatement {
  credit_total: number
  debit_total: number
  /** Aktuálně načtená stránka transakcí (dle `transactions_meta` + filtru `status`). */
  transactions: BankTransaction[]
  transactions_meta: PageMeta
  insights?: DocumentListInsights
  /** Počet transakcí VÝPISU (ne jen načtené stránky) čekajících na návrh zaúčtování. */
  pending_posting_count: number
  notice_summary: BankStatementNoticeSummary | null
  /** Text chyby, kterou skončilo zpracování pohybů po importu. */
  processing_error?: string | null
}

export interface BankTransactionsParams extends DocumentListFilterParams {
  q?: string
  page?: number
  per_page?: number
  status?: MatchStatus | ''
  posting_status?: PostingFilter | ''
  sort?: BankTransactionSortKey
  direction?: 'asc' | 'desc'
}

/**
 * Varování z importu výpisu:
 * - `transactions_skipped_as_duplicate`: soubor obsahoval pohyby, které se shodují
 *   (fingerprint) s už evidovanými, takže se nezaložily. `parsed/inserted/skipped`
 *   jsou přesná čísla ze StatementImporter.
 * - `processing_failed`: výpis je uložený, ale párování a zaúčtování pohybů selhalo
 *   (`error` = text chyby). Dokončí ho „Znovu spárovat".
 * - `imported_balances_rebased`: první výpis banky na účtu dorovnal stavy výpisů převzatých
 *   z jiného programu (`shift`, `statements`, `opening` = vypočtený počáteční stav, `currency` = měna účtu).
 * - `imported_balances_rebase_held`: posun převzatých výpisů je příliš velký, bez potvrzení se neprovedl.
 * - `imported_balances_rebase_mixed`: převzaté výpisy se stejným číslem účtu pocházejí z různých
 *   účtů původního programu (`sources`), stavy se neposunuly.
 * - `transactions_skipped_as_migrated`: výpis v PDF nezaložil pohyby z období `since`–`until`,
 *   které na účet převzal převod z jiného programu (`skipped` = počet přeskočených).
 * FE si hlášku skládá z i18n — `message` je jen český text pro activity_log.
 */
export interface ImportWarning {
  code: 'transactions_skipped_as_duplicate' | 'transactions_skipped_as_migrated' | 'processing_failed' | 'imported_balances_rebased'
    | 'imported_balances_rebase_held' | 'imported_balances_rebase_mixed' | 'booking_dates_corrected' | 'booking_date_held'
  message?: string
  items?: { amount: number; currency: string; from: string; to: string }[]
  reason?: string
  error?: string
  parsed?: number
  inserted?: number
  skipped?: number
  shift?: number
  statements?: number
  currency?: string
  sources?: string[]
  opening?: number
  since?: string
  until?: string
}

export interface IgnoreNoticeCandidate {
  index: number
  notice_id: number
  posted_at: string
  notice_date: string
  amount: number
  currency: string
  variable_symbol: string | null
  counterparty: string | null
  counterparty_account: string
  reason: 'variable_symbol' | 'counterparty_account'
  ignore_note: string | null
}
export interface IgnoreNoticePreview {
  fingerprint: string
  candidates: IgnoreNoticeCandidate[]
}
export type IgnoreNoticeDecision = { skip: true } | { fingerprint: string; selected: number[] }

export interface ImportResult {
  ignored_transferred?: number
  statement_id: number
  transactions: number
  matched: number
  /** Celý soubor (file_hash) už byl dřív naimportovaný — očekávaná duplicita při
   *  opětovném nahrání téhož výpisu, nic se nezaložilo. Klidné hlášení. */
  duplicate: boolean
  /** PDF patřilo k už existujícímu výpisu (typicky GPC) — jen se k němu přiložilo. */
  attached_to_existing?: boolean
  pdf_name?: string
  /** Počet řádků 075 v souboru (i když je `duplicate` a nic se nezaložilo). */
  parsed_transactions?: number
  /** Počet pohybů přeskočených jako duplicita UVNITŘ jinak nového výpisu (viz `warnings`). */
  skipped_duplicates?: number
  /** Neprázdné jen když `skipped_duplicates > 0` a výpis NENÍ celý duplicitní —
   *  to je podezřelé (přeskočené pohyby v jinak novém souboru), ne očekávaná duplicita. */
  warnings?: ImportWarning[]
  /** Pohyby jsou uložené, ale jejich zpracování selhalo (viz `warnings`). */
  processing_failed?: boolean
  /** Účet výpisu patří jiné firmě uživatele: výpis se naimportoval do ní. */
  target_supplier_id?: number
  target_supplier_name?: string | null
}

/** Kandidát účtu při shodném čísle ve více měnách nebo bankách (#167/#206). */
export interface AmbiguousAccount {
  account_id: number
  code: string
  label: string
  bank_code?: string | null
  account_number?: string
}

/** Účet pro filtr v přehledu výpisů (distinct account_number + jeho label z currencies). */
export interface BankAccountOption {
  account_number: string
  bank_code?: string | null
  label: string | null
}

export interface BankStatementPage {
  items: BankStatement[]
  total: number
  page: number
  limit: number
  /** Roky přítomné ve výpisech (pro filtr rok), descending. */
  years: number[]
  /** Účty přítomné ve výpisech (pro filtr na číslo účtu). */
  accounts: BankAccountOption[]
  /** Je v cfg.php nastavené adresářové skenování (bank_import.scan_root)? Řídí tlačítko „Skenovat adresář". */
  scan_configured: boolean
  /** Počet výpisů s nezpracovanými pohyby přes celý scope (bez filtrů a stránkování). */
  processing_failed_statements?: number
}

export interface BankListParams {
  page?: number
  year?: number | ''
  month?: number | ''
  account?: string
  bank_code?: string
  counterparty_account?: string
  client_id?: number | ''
  amount?: number | string | ''
  posting_status?: 'unposted' | ''
}

/** Jeden bod měsíční řady zůstatku (nativní měna účtu). */
export interface AccountBalanceMonth {
  /** 'YYYY-MM'. */
  month: string
  /** Závěrečný zůstatek za měsíc (carry-forward), null když účet ještě neexistoval. */
  balance: number | null
}

/** Stav jednoho bankovního účtu dle GPC výpisů a zůstatků z e-mailových avíz. */
export interface AccountBalance {
  /** currencies.id */
  id: number
  code: string
  label: string
  account_number: string
  bank_code: string | null
  is_default: boolean
  /** Aktuální stav = nejnovější známý zůstatek (GPC výpis, nebo čerstvější avízo). */
  current_balance: number
  /** Aktuální stav přepočtený na CZK aktuálním kurzem; null když měna nemá kurz. */
  current_balance_czk: number | null
  /** Datum, ke kterému aktuální stav platí (výpis / avízo). */
  statement_date: string
  /** Odkud aktuální stav pochází: GPC výpis, nebo disponibilní zůstatek z avíza. */
  current_source: 'gpc' | 'pdf' | 'email_notice' | 'idoklad' | 'bank_api' | 'import'
  statement_count: number
  months: AccountBalanceMonth[]
}

export interface AccountBalancesResponse {
  base_currency: string
  accounts: AccountBalance[]
  total_czk: {
    current: number
    months: { month: string; balance_czk: number | null }[]
    series: {
      account_id: number
      label: string
      account_number: string
      bank_code: string | null
      months: { month: string; balance_czk: number | null }[]
    }[]
  }
  /** Měny bez jakéhokoli kurzu v cache (nešly přepočíst na CZK). */
  missing_rates: string[]
}

/** Shodné s BankStatementAction::MATCH_SUGGESTIONS_BATCH_LIMIT. */
export const MATCH_SUGGESTIONS_BATCH_LIMIT = 200

const pendingMatchSuggestionChunks = new Map<string, Promise<{ suggestions: MatchSuggestion[] }>>()

/** Souběžné dotazy na tytéž návrhy párování (téže firmy) sdílí jeden rozběhnutý požadavek. */
function shareMatchSuggestionRequest(scope: string, run: () => Promise<{ suggestions: MatchSuggestion[] }>): Promise<{ suggestions: MatchSuggestion[] }> {
  const key = `${requestSupplierId() ?? ''}:${scope}`
  const pending = pendingMatchSuggestionChunks.get(key)
  if (pending) return pending
  const request = run().finally(() => { pendingMatchSuggestionChunks.delete(key) })
  pendingMatchSuggestionChunks.set(key, request)
  return request
}

function fetchMatchSuggestionChunk(ids: number[]): Promise<{ suggestions: MatchSuggestion[] }> {
  return shareMatchSuggestionRequest(`batch:${ids.join(',')}`, () =>
    api.get<{ suggestions: MatchSuggestion[] }>('/bank-match-suggestions', { params: { statement_ids: ids.join(',') } }).then(r => r.data))
}

export const bankApi = {
  list: (params: BankListParams = {}) =>
    api.get<BankStatementPage>('/bank-statements', { params: {
      page: params.page ?? 1,
      ...(params.year !== undefined && params.year !== '' ? { 'filter[year]': params.year } : {}),
      ...(params.month !== undefined && params.month !== '' ? { 'filter[month]': params.month } : {}),
      ...(params.account ? { 'filter[account]': params.account } : {}),
      ...(params.bank_code ? { 'filter[bank_code]': params.bank_code } : {}),
      ...(params.counterparty_account ? { 'filter[counterparty_account]': params.counterparty_account } : {}),
      ...(params.client_id ? { 'filter[client_id]': params.client_id } : {}),
      ...(params.amount !== undefined && params.amount !== '' ? { 'filter[amount]': params.amount } : {}),
      ...(params.posting_status ? { 'filter[posting_status]': params.posting_status } : {}),
    } }).then(r => r.data),
  /** Detail výpisu + STRÁNKOVANÁ transakce (`transactions_meta`). Volitelný filtr `status`. */
  get: (id: number, { page, per_page, status, posting_status, sort, direction, ...filters }: BankTransactionsParams = {}) =>
    api.get<BankStatementDetail>(`/bank-statements/${id}`, { params: {
      ...filters,
      page: page ?? 1,
      ...(per_page ? { per_page } : {}),
      ...(status ? { status } : {}),
      ...(posting_status ? { posting_status } : {}),
      ...(sort ? { sort, direction: direction ?? 'asc' } : {}),
    } }).then(r => r.data),
  /** Přehled zůstatků na účtech dle GPC výpisů (tabulka + měsíční vývoj + CZK součet). */
  accountBalances: () =>
    api.get<AccountBalancesResponse>('/bank-statements/account-balances').then(r => r.data),
  /**
   * Nahraje GPC/ABO výpis. `accountId` (currencies.id) je volitelný — povinný jen
   * u víceměnového účtu se sdíleným číslem účtu, kdy server vrátí 409
   * `ambiguous_account_currency` se seznamem kandidátů (#167).
   */
  upload: (file: File, accountId?: number, reconciliationConfirmations: string[] = [], ignoreDecision?: IgnoreNoticeDecision) => {
    const fd = new FormData()
    fd.append('file', file)
    if (ignoreDecision !== undefined) fd.append('ignore_decision', JSON.stringify(ignoreDecision))
    if (accountId !== undefined) fd.append('account_id', String(accountId))
    if (reconciliationConfirmations.length > 0) {
      fd.append('reconciliation_confirmations', JSON.stringify(reconciliationConfirmations))
    }
    return api.post<ImportResult>('/bank-statements/upload', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data)
  },
  /**
   * Nahraje a rozparsuje PDF výpis banky bez GPC/ABO exportu (Creditas jako první,
   * rozšiřitelné). Stejná 409 `ambiguous_account_currency` volba účtu jako `upload()`.
   */
  importPdf: (file: File, accountId?: number, ignoreDecision?: IgnoreNoticeDecision) => {
    const fd = new FormData()
    fd.append('file', file)
    if (ignoreDecision !== undefined) fd.append('ignore_decision', JSON.stringify(ignoreDecision))
    if (accountId !== undefined) fd.append('account_id', String(accountId))
    return api.post<ImportResult>('/bank-statements/upload-pdf', fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data)
  },
  /** `fallback=true` = v ±14 dnech nic nesedělo, vráceny širší (±90 dní) a/nebo cross-currency návrhy. */
  matchCandidates: (txId: number, search?: string, batch?: boolean) =>
    api.get<{ candidates: MatchCandidate[]; fallback: boolean }>(`/bank-transactions/${txId}/match-candidates`, { params: { search, batch: batch ? '1' : undefined } })
      .then(r => r.data),
  paymentCandidates: (params: { invoiceId?: number; purchaseInvoiceId?: number; search?: string; page?: number; batch?: boolean }) =>
    api.get<{ items: BankPaymentCandidate[]; total: number; page: number; pages: number; limit: number; document?: BankPaymentCandidateDocument }>('/bank-transactions/payment-candidates', {
      params: { invoice_id: params.invoiceId, purchase_invoice_id: params.purchaseInvoiceId, search: params.search, page: params.page, batch: params.batch ? '1' : undefined },
    }).then(r => r.data),
  previewBatchMatch: (target: BankBatchMatchTarget, ids: number[]) =>
    api.post<BankBatchMatchPreview>('/bank-transactions/match-document-batch', {
      [target.type === 'invoice' ? 'invoice_id' : 'purchase_invoice_id']: target.id,
      transaction_ids: ids,
    }).then(r => r.data),
  confirmBatchMatch: (target: BankBatchMatchTarget, ids: number[], version: string) =>
    api.post<BankBatchMatchResult>('/bank-transactions/match-document-batch', {
      [target.type === 'invoice' ? 'invoice_id' : 'purchase_invoice_id']: target.id,
      transaction_ids: ids,
      confirm_version: version,
    }).then(r => r.data),
  matchDocument: (txId: number, ref: { invoiceId?: number; purchaseInvoiceId?: number; forceAdvanceFinal?: boolean; forceDuplicatePayment?: boolean }) =>
    api.post<{
      matched: true; paid_at?: string; purchase_invoice_id?: number; posting?: MatchPostingResult | null
      partial_payment?: boolean; remaining?: number; currency?: string; returned_payment?: boolean
    }>(`/bank-transactions/${txId}/match-document`, {
      ...(ref.invoiceId ? { invoice_id: ref.invoiceId } : {}),
      ...(ref.purchaseInvoiceId ? { purchase_invoice_id: ref.purchaseInvoiceId } : {}),
      ...(ref.forceAdvanceFinal ? { force_advance_final: true } : {}),
      ...(ref.forceDuplicatePayment ? { force_duplicate_payment: true } : {}),
    }).then(r => r.data),
  /** `forceAdvanceFinal` = vědomé párování platby neuhrazené zálohy s konečnou fakturou (po potvrzení). */
  matchManual: (txId: number, ref: { invoiceId?: number; purchaseInvoiceId?: number; varsymbol?: string; forceAdvanceFinal?: boolean; forceDuplicatePayment?: boolean }) =>
    api.post<{
      matched: true; paid_at?: string; purchase_invoice_id?: number; posting?: MatchPostingResult | null
      /** Přijatá faktura: platba nepokryla zbytek, doklad zůstal částečně uhrazený. */
      partial_payment?: boolean; remaining?: number; currency?: string; returned_payment?: boolean
    }>(`/bank-transactions/${txId}/match`, {
      ...(ref.invoiceId ? { invoice_id: ref.invoiceId } : {}),
      ...(ref.purchaseInvoiceId ? { purchase_invoice_id: ref.purchaseInvoiceId } : {}),
      ...(ref.varsymbol ? { varsymbol: ref.varsymbol } : {}),
      ...(ref.forceAdvanceFinal ? { force_advance_final: true } : {}),
      ...(ref.forceDuplicatePayment ? { force_duplicate_payment: true } : {}),
    }).then(r => r.data),
  /** Sloučená úhrada: jedna příchozí platba → více vystavených faktur (téhož klienta). */
  matchMultiple: (txId: number, invoiceIds: number[]) =>
    api.post<{ matched: true; split: true; paid_at?: string; invoice_ids: number[]; final_draft_ids?: number[]; posting?: MatchPostingResult | null }>(
      `/bank-transactions/${txId}/match`, { invoice_ids: invoiceIds },
    ).then(r => r.data),
  matchPayout: (txId: number, allocations: PayoutAllocation[]) =>
    api.post<{ matched: true; posting?: MatchPostingResult | null }>(
      `/bank-transactions/${txId}/match`, { payout_allocations: allocations },
    ).then(r => r.data),
  matchMultiplePurchases: (txId: number, purchaseInvoiceIds: number[]) =>
    api.post<{ matched: true; split: true; purchase_invoice_ids: number[]; posting?: MatchPostingResult | null }>(
      `/bank-transactions/${txId}/match`, { purchase_invoice_ids: purchaseInvoiceIds },
    ).then(r => r.data),
  /** Návrhy sloučené úhrady (kombinace faktur jednoho klienta dle částky + okna dní). */
  splitSuggestions: (txId: number, opts: { invoiceId?: number; purchaseInvoiceId?: number; window?: number; max?: number } = {}) =>
    api.get<{ suggestions: SplitSuggestion[]; window: number; max: number }>(
      `/bank-transactions/${txId}/split-suggestions`,
      { params: {
        ...(opts.invoiceId ? { invoice_id: opts.invoiceId } : {}),
        ...(opts.purchaseInvoiceId ? { purchase_invoice_id: opts.purchaseInvoiceId } : {}),
        // `window: 0` = bez datového omezení, takže se testuje na undefined, ne na falsy.
        ...(opts.window !== undefined ? { window: opts.window } : {}),
        ...(opts.max ? { max: opts.max } : {}),
      } },
    ).then(r => r.data),
  matchSuggestions: (statementId: number) =>
    shareMatchSuggestionRequest(`statement:${statementId}`, () =>
      api.get<{ suggestions: MatchSuggestion[] }>(`/bank-statements/${statementId}/match-suggestions`).then(r => r.data)),
  /**
   * Návrhy párování pro více výpisů najednou (stránka „Všechny pohyby"). Jeden
   * požadavek na dávku až {@link MATCH_SUGGESTIONS_BATCH_LIMIT} výpisů; souběžný dotaz
   * na tutéž sadu výpisů sdílí rozběhnutý požadavek místo nového.
   */
  matchSuggestionsBatch: (statementIds: number[]) => {
    const ids = [...new Set(statementIds.filter(id => Number.isInteger(id) && id > 0))].sort((a, b) => a - b)
    if (ids.length === 0) return Promise.resolve({ suggestions: [] as MatchSuggestion[] })
    const chunks: number[][] = []
    for (let i = 0; i < ids.length; i += MATCH_SUGGESTIONS_BATCH_LIMIT) chunks.push(ids.slice(i, i + MATCH_SUGGESTIONS_BATCH_LIMIT))
    return Promise.all(chunks.map(fetchMatchSuggestionChunk))
      .then(parts => ({ suggestions: parts.flatMap(part => part.suggestions) }))
  },
  acceptMatchSuggestion: (id: number, candidate: number) =>
    api.post<{ matched: true; posting?: MatchPostingResult | null }>(
      `/bank-match-suggestions/${id}/accept`, { candidate_index: candidate },
    ).then(r => r.data),
  rejectMatchSuggestion: (id: number, reason?: string) =>
    api.post<{ rejected: true }>(
      `/bank-match-suggestions/${id}/reject`, reason ? { reason } : {},
    ).then(r => r.data),
  unignore: (txId: number) => api.post<{ unmatched: true }>(`/bank-transactions/${txId}/unignore`).then(r => r.data),
  /** Ruční zadání (nebo smazání: obě hodnoty null) původní částky pohybu v cizí měně. */
  setOriginalAmount: (txId: number, amount: string | null, currency: string | null) =>
    api.put<{ original_amount: number | null; original_currency: string | null; posting: MatchPostingResult | { action: string; reason?: string; message?: string } | null }>(
      `/bank-transactions/${txId}/original-amount`, { amount, currency },
    ).then(r => r.data),
  ignore: (txId: number, note: string | null = null) =>
    api.post<{ ignored: true; ignore_note: string | null }>(`/bank-transactions/${txId}/ignore`, { note }).then(r => r.data),
  unmatch: (txId: number) =>
    api.post<{ unmatched: true }>(`/bank-transactions/${txId}/unmatch`, {}).then(r => r.data),
  deleteTransaction: (txId: number) =>
    api.delete<{ deleted: true; statement_id: number }>(`/bank-transactions/${txId}`).then(r => r.data),
  createPurchaseInvoice: (txId: number, vendorId: number) =>
    api.post<{ purchase_invoice_id: number; vendor_id: number; currency: string }>(
      `/bank-transactions/${txId}/create-purchase-invoice`, { vendor_id: vendorId },
    ).then(r => r.data),
  advancesFromPaymentsPreview: (statementId: number) =>
    api.get<AdvancesFromPaymentsPreview>(`/bank-statements/${statementId}/advances-from-payments`).then(r => r.data),
  advancesFromPaymentsExecute: (statementId: number, items: Array<{ transaction_id: number; client_id: number }>) =>
    api.post<{ rows: AdvanceFromPaymentRow[]; summary: AdvancesFromPaymentsSummary }>(
      `/bank-statements/${statementId}/advances-from-payments`, { items },
    ).then(r => r.data),
  rematch: (statementId: number) =>
    api.post<{
      considered: number; newly_matched: number; newly_partial: number
      still_unmatched: number; taken_over: number; superseded: number
    }>(`/bank-statements/${statementId}/rematch`, {}).then(r => r.data),
  scan: () => api.post<{ scanned: number; imported: number; duplicate: number; errors: number }>(
    '/bank-statements/scan', {},
  ).then(r => r.data),
  delete: (id: number) =>
    api.delete<{ deleted: true }>(`/bank-statements/${id}`).then(r => r.data),
  /**
   * Build download URL pro originální GPC. Vrací absolutní URL — UI ji použije
   * v `<a href>` (browser stáhne přímo). Auth cookie se posílá automaticky.
   */
  gpcExportUrl: (id: number): string => {
    const base = api.defaults.baseURL ?? ''
    return `${base.replace(/\/$/, '')}/bank-statements/${id}/export-gpc`
  },
  unmatchedAllExportUrl: (params: { year?: number; q?: string; account?: string; posting_status?: PostingFilter; sort?: BankTransactionSortKey; direction?: 'asc' | 'desc' }) => {
    const query = new URLSearchParams(Object.entries(params).map(([key, value]) => [key, String(value)]))
    return `/api/bank-statements/export-unmatched?${query}`
  },
  unmatchedExportUrl: (id: number): string => {
    const base = api.defaults.baseURL ?? ''
    return `${base.replace(/\/$/, '')}/bank-statements/${id}/export-unmatched`
  },
  unmatchedRecipients: (id: number) =>
    api.get<{ to: string[]; count: number; account: string }>(`/bank-statements/${id}/unmatched-recipients`).then(r => r.data),
  sendUnmatched: (id: number) =>
    api.post<{ sent_to: string[]; count: number; deferred: boolean }>(`/bank-statements/${id}/send-unmatched`, { confirmed: true }).then(r => r.data),
  downloadUrl: (id: number): string => {
    const base = api.defaults.baseURL ?? ''
    return `${base.replace(/\/$/, '')}/bank-statements/${id}/download`
  },
  /** Download URL přiloženého PDF výpisu (analogie downloadUrl pro GPC). */
  pdfUrl: (id: number): string => {
    const base = api.defaults.baseURL ?? ''
    return `${base.replace(/\/$/, '')}/bank-statements/${id}/pdf`
  },
  uploadPdf: (id: number, file: File) => {
    const fd = new FormData()
    fd.append('file', file)
    return api.post<{ uploaded: true; pdf_name: string }>(`/bank-statements/${id}/pdf`, fd, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }).then(r => r.data)
  },
  deletePdf: (id: number) =>
    api.delete<{ deleted: true }>(`/bank-statements/${id}/pdf`).then(r => r.data),
}
