import { api } from './client'
import { downloadApiFile } from '@/utils/downloadFile'
// Step-up (heslo / TOTP / passkey proof) je sdílený s EPO — volba podpisového
// certifikátu je rozhodnutí stejné třídy jako správa klíče samotného, takže
// kódování důkazu se nesmí rozejít se zbytkem aplikace.
import { stepUpProofBody, type EpoStepUpProof } from './epoSubmissions'
import type {
  TakeoverEstimatedStart,
  TakeoverGap,
  TakeoverLayerDifference,
  TakeoverLayerOneSided,
} from './payrollTakeover'

/** Stránka seznamu. Bez hodnot platí serverový výchozí strop, ne „všechno". */
export interface PayrollPageParams {
  limit?: number
  offset?: number
}

export function pageParams(page?: PayrollPageParams): Record<string, number> {
  return {
    ...(page?.limit === undefined ? {} : { limit: page.limit }),
    ...(page?.offset === undefined ? {} : { offset: page.offset }),
  }
}

export type PayrollModuleStatus = 'disabled' | 'setup' | 'qualification_required' | 'active' | 'suspended'
export type PayrollSupportStatus = 'supported' | 'manual_review' | 'not_supported'

export interface PayrollModuleState {
  supplier_id: number
  status: PayrollModuleStatus
  start_period: string | null
  row_version: number
  activated_at: string | null
  suspended_at: string | null
  created_at: string | null
  updated_at: string | null
}

export interface PayrollCapability {
  key: string
  status: PayrollSupportStatus
  available: boolean
  min_epic: string
}

export interface PayrollSupportMatrix {
  version: string
  supported_years: number[]
  employment_types: PayrollCapability[]
  features: PayrollCapability[]
}

export interface PayrollCompanyCapabilityBlocker {
  code: 'unsupported_relation_type'
    | 'foreign_employment_regime'
    | 'unsupported_jmhz_scenario'
    | 'foreign_social_jurisdiction'
    | 'foreign_health_jurisdiction'
    | string
  capability_key: string
  source_type: string
  source_id: number
  message: string
  parameters: Record<string, unknown>
}

export interface PayrollCompanyCapabilityAssessment {
  production_ready: boolean
  assessed_from: string | null
  blockers: PayrollCompanyCapabilityBlocker[]
}

export interface PayrollCapabilitiesResponse {
  state: PayrollModuleState
  support_matrix: PayrollSupportMatrix
  company_capability: PayrollCompanyCapabilityAssessment
  /**
   * Stav rozjezdu mezd pro průvodce prvním nastavením. `has_settled_payroll`
   * = existuje aspoň jeden schválený (a dál zaúčtovaný/vyplacený) mzdový běh,
   * tedy firma už mzdy reálně jede. Volitelné schválně: starší odpověď bez
   * klíče průvodce nespustí, místo aby ho ukázala firmě, která mzdy dávno jede.
   */
  onboarding?: {
    has_settled_payroll: boolean
    can_move_start_earlier?: boolean
  }
  /**
   * Na kterém měsíci firma pracuje (`RRRR-MM`): první měsíc od začátku vedení
   * mezd bez schválené mzdy a poslední zpracovaný. Výchozí období mzdových
   * obrazovek; `null` u firmy bez začátku vedení mezd. Volitelné kvůli starší odpovědi.
   */
  periods?: {
    first_open: string | null
    last_processed: string | null
  }
}

export type PayrollRelationType = 'employment' | 'small_scale_employment' | 'dpp' | 'dpc' | 'partner_dependent' | 'statutory_body'
export type PayrollEmploymentStatus = 'planned' | 'preregistered' | 'active' | 'suspended' | 'ended' | 'archived' | 'no_show'
export type PayrollInsuranceParticipation = 'automatic' | 'included' | 'excluded' | 'foreign'
export type PayrollTaxRegime = 'advance' | 'withholding' | 'foreign' | 'manual_review'
/** § 5a odst. 1 písm. a) až c) zák. č. 589/1992 Sb. — tři sazby zaměstnavatele. */
export type PayrollSocialEmployerRateCategory =
  | 'ordinary'
  | 'rescue_and_company_fire_service'
  | 'risk_employment'
/**
 * Prohlášení plátce podle § 6 odst. 4 písm. b) ZDP: zakládá vztah účast na
 * nemocenském pojištění (`ineligible` — vždy zálohová daň), nebo ne (`eligible` —
 * do rozhodné částky srážková)? Ptáme se jen u vztahů, u kterých to z druhu
 * poznat nejde: odměna jednatele/člena orgánu, DPČ, práce společníka pro s. r. o.
 */
export type PayrollOtherWithholdingEligibility = 'unverified' | 'eligible' | 'ineligible'
export type PayrollChecklistStatus = 'pending' | 'completed' | 'not_applicable'

/**
 * Důvod, proč objekt nejde smazat. `message` je věta pro uživatele, podle které
 * se dá jednat — ukazuje se místo zašedlého tlačítka bez vysvětlení.
 * `employment_code` je vyplněný, když osobu blokuje konkrétní pracovní vztah.
 * `period` (první den měsíce) je období, kterého se blokátor vztahu týká.
 */
export interface PayrollDeleteBlocker {
  code: string
  message: string
  employment_id: number | null
  employment_code: string | null
  period?: string | null
}

/** Počty toho, co zmizí spolu s objektem. Klíče se překládají přes i18n. */
export type PayrollDeleteCascade = Record<string, number>

/**
 * Co osobě chybí, aby na ni šlo spustit mzdy. Odvozuje se ze stejných čtyř
 * podmínek, jaké vynucuje uložení profilu — štítek „Vyžaduje doplnění" už tedy
 * nemusí mlčet o tom, co doplnit.
 */
export type PayrollPersonSetupGap =
  | 'name'
  | 'residence'
  | 'contact'
  | 'identifier'
  | 'employment'

/**
 * Zákonný údaj, který osobě chybí. Širší pohled než `setup_gaps` — sahá i na
 * zákonnou evidenci a výplatní účet, tedy na věci, o kterých se účetní dosud
 * dozvídala až u podání nebo u plateb.
 *
 * Server je jediná autorita: seznam, karta osoby i kontrola před během čtou
 * TÝŽ katalog (`PayrollPersonDataGapCatalog`). Klíč se překládá přes
 * `payroll.people.data_gap.*`, texty se sem neposílají.
 *
 * Poslední tři klíče (`jmhz_*`) leží na PRACOVNÍM VZTAHU, ne na osobě. Hlásí se
 * agregovaně za člověka — seznam má jeden řádek na osobu; kdo má vztahů víc,
 * dohledá je na kartě.
 */
export type PayrollPersonDataGapKey =
  | 'employment'
  | 'name'
  | 'identifier'
  | 'residence'
  | 'health_insurance'
  | 'tax_residence'
  | 'payout_account'
  | 'contact'
  | 'citizenship'
  | 'birth_date'
  | 'tax_declaration'
  | 'tax_declaration_signed_on'
  | 'health_insurance_number'
  | 'jmhz_person_identifier'
  | 'jmhz_employment_identifier'
  | 'jmhz_activity_code'

/**
 * `blocking` = bez toho měsíc neprojde (podání se neodešle nebo se nespočítá),
 * `advisory` = doplní se, až bude čas. Nic z toho neblokuje uložení.
 */
export type PayrollPersonDataGapSeverity = 'blocking' | 'advisory'

export interface PayrollPersonDataGap {
  key: PayrollPersonDataGapKey
  severity: PayrollPersonDataGapSeverity
  /** Panel karty osoby pro povel `?person=&panel=&field=`; `null` = nemá panel. */
  panel: string | null
  /** `data-a1-field` cílové položky pro `revealField()`. */
  field: string | null
}

export interface PayrollPersonDataGapCounts {
  blocking: number
  advisory: number
}

/**
 * Pracovní vztah tak, jak ho vidí seznam osob — jen na výběr cíle rychlé akce.
 * Řazeno hlavním vztahem napřed, aby u osoby s jedním použitelným vztahem šlo
 * kliknout rovnou.
 */
export interface PayrollPersonEmploymentRef {
  id: number
  code: string
  relation_type: PayrollRelationType
  status: PayrollEmploymentStatus
  is_primary: boolean
}

export type PayrollAgreementAnnualHoursStatus = 'ok' | 'approaching' | 'exceeded' | 'manual_review_required'

/** Roční součet hodin na DPP (SSOT na serveru: PayrollAgreementAnnualHours). */
export interface PayrollAgreementAnnualHours {
  total_duration_units?: number | null
  remaining_duration_units?: number | null
  year: number
  total_minutes: number | null
  takeover_minutes: number
  limit_minutes: number
  warning_minutes: number
  remaining_minutes: number | null
  status: PayrollAgreementAnnualHoursStatus
}

export interface PayrollPersonListItem {
  id: number
  full_name: string
  /** Jméno a příjmení z platné historie identit; starší osoba je mít nemusí. */
  first_name?: string | null
  last_name?: string | null
  birth_date?: string | null
  /** Nejdřívější nástup a poslední konec vztahů bez archivovaných; `null` konce = trvá. */
  start_date?: string | null
  end_date?: string | null
  /** Pracovní pozice z podmínek hlavního vztahu (CZ-ISCO) a její název z číselníku. */
  cz_isco_code?: string | null
  position_label?: string | null
  /** Jen na žádost (`include_contacts`) a jen uživateli s `payroll.person.read_sensitive`. */
  contacts?: { email: string | null; phone: string | null }
  is_active: boolean
  profile_status: string
  legacy_taxpayer_type: string
  legacy_employment_type: string
  employment_count: number
  relation_types: PayrollRelationType[]
  /**
   * Pracovní vztahy osoby jen v rozsahu, který potřebuje ROZCESTNÍK: agendy
   * jako docházka nebo nepřítomnosti se zužují na `employment_id`, a to seznam
   * dosud neznal. Jede to ve stejném dotazu jako `employment_count` (tentýž
   * poddotaz nad `payroll_employments`), takže seznam nestojí ani požadavek,
   * ani dotaz navíc; plný detail vztahu má dál jen karta osoby.
   */
  employment_refs: PayrollPersonEmploymentRef[]
  setup_gaps: PayrollPersonSetupGap[]
  needs_setup: boolean
  /**
   * Všechno, co osobě chybí — v pořadí, ve kterém se to má doplňovat. Značka
   * v seznamu z toho kreslí počty, karta osoby výčet s doskokem na pole.
   */
  data_gaps: PayrollPersonDataGap[]
  data_gap_counts: PayrollPersonDataGapCounts
  /**
   * Hodiny na DPP v aktuálním roce proti limitu 300 h (§ 75 ZP). `null` nebo
   * chybí, když osoba dohodu o provedení práce nemá.
   */
  dpp_annual_hours?: PayrollAgreementAnnualHours | null
  can_delete: boolean
  delete_blocker: PayrollDeleteBlocker | null
  delete_cascade: PayrollDeleteCascade
}

export interface PayrollEmploymentAccounting {
  gross_debit: string
  gross_credit: string
  employer_insurance_debit: string
  employer_insurance_credit: string
  insurance?: Record<'employee_social' | 'employee_health' | 'employer_social' | 'employer_health', { debit: string; credit: string }>
}

export interface PayrollEmployment {
  id: number
  employee_id: number
  office_id: number | null
  office_code: string | null
  office_name: string | null
  code: string
  relation_type: PayrollRelationType
  /** Jen u výkonu funkce: člen orgánu je zároveň společníkem (523/366). Starší server klíč nemá. */
  statutory_partner?: boolean
  meal_entitlement_basis: PayrollMealEntitlementBasis
  status: PayrollEmploymentStatus
  is_primary: boolean
  start_date: string | null
  actual_start_date: string | null
  /**
   * Nástup je jen dolní odhad z nejstaršího hlášení JMHZ — vztah mohl trvat dřív.
   * Volitelné kvůli starší odpovědi bez klíče.
   */
  start_estimated?: boolean
  end_date: string | null
  archived_at: string | null
  is_legacy_projection: boolean
  monthly_gross_minor: number | null
  row_version: number
  allowed_transitions: PayrollEmploymentStatus[]
  can_delete: boolean
  delete_blocker: PayrollDeleteBlocker | null
  delete_cascade: PayrollDeleteCascade
  accounting: PayrollEmploymentAccounting
  /**
   * Prohlášení k dani platné dnes, přečtené ze zákonné evidence OSOBY.
   * Karta vztahu ho jen ukazuje — nastavuje se výhradně v zákonné evidenci,
   * odkud si ho přebírá i `terms[].tax_declaration_signed`.
   */
  tax_declaration: PayrollEmploymentTaxDeclaration | null
  /**
   * Zdravotní pojišťovna platná dnes, přečtená ze zákonné evidence OSOBY.
   * Stejné pravidlo jako u prohlášení k dani: karta zrcadlí, nenastavuje.
   */
  health_insurer: PayrollEmploymentHealthInsurer | null
  terms: PayrollEmploymentTerms[]
  /**
   * Poslední zúčtované mzdové období vztahu (první den měsíce). Karta podle
   * něj předem pozná, zda jde platnou verzi podmínek opravit na místě
   * a od kdy nejdřív smí začít nová verze. Volitelné kvůli starší odpovědi.
   */
  settled_through?: string | null
  /**
   * Uzavřené mzdové běhy, do jejichž období vztah patří, ale v jejich revizi
   * chybí (založení nebo posun nástupu až po schválení měsíce). Schválený běh
   * se sám nezmění, pomůže jen jeho oprava. Volitelné kvůli starší odpovědi.
   */
  locked_run_gaps?: PayrollLockedRunGap[]
  checklist: PayrollEmploymentChecklistItem[]
  timeline: PayrollEmploymentEvent[]
}

export interface PayrollLockedRunGap {
  run_id: number
  /** Období běhu `RRRR-MM`. */
  period: string
  status: PayrollRunStatus
}

export interface PayrollEmploymentHealthInsurer {
  status: 'verified' | 'unverified' | 'not_applicable'
  code: string | null
  effective_from: string
}

export interface PayrollEmploymentTaxDeclaration {
  status: 'signed' | 'not-signed' | 'unverified'
  effective_from: string
  effective_to: string | null
}

export type PayrollRemunerationType = 'monthly' | 'hourly'
export type PayrollRemunerationBasisKind = 'wage_statement' | 'contract' | 'agreement' | 'internal_regulation' | 'collective_agreement'

export interface PayrollEmploymentTerms {
  work_schedule_mode?: 'shift_plan' | 'calendar' | null
  meal_entitlement_basis?: PayrollMealEntitlementBasis | null
  remuneration_type?: PayrollRemunerationType | null
  hourly_rate_minor?: number | null
  remuneration_basis_kind?: PayrollRemunerationBasisKind | null
  remuneration_basis?: string | null
  id: number
  office_id: number | null
  office_code: string | null
  effective_from: string
  effective_to: string | null
  contract_signed_on: string | null
  planned_start_on: string
  actual_start_on: string | null
  fixed_term_end_on: string | null
  monthly_gross_minor?: number | null
  weekly_hours: string | null
  leave_entitlement_weeks_override?: number | null
  /**
   * Pravděpodobný hodinový výdělek v haléřích (§ 355 ZP). Vyplňuje se jen
   * tam, kde skutečný průměr vzniknout nemůže — u dohody bez odpracovaných
   * dnů v rozhodném období. U běžného vztahu zůstává prázdný.
   */
  probable_hourly_earning_minor?: number | null
  probable_earning_rationale?: string | null
  workload_basis_points: number
  work_place: string | null
  regular_workplace: string | null
  jmhz_workplace_municipality_code: string | null
  jmhz_workplace_country_code: string | null
  /** Plná adresa místa výkonu práce pro JMHZ 2027 (10550 až 10554). */
  jmhz_workplace_address_point_code?: string | null
  jmhz_workplace_street?: string | null
  jmhz_workplace_house_number?: string | null
  jmhz_workplace_orientation_number?: string | null
  jmhz_workplace_postal_code?: string | null
  /** Státní zástupce (JMHZ 2027, 10587); `null` = neuvedeno. */
  jmhz_state_prosecutor?: boolean | null
  jmhz_external_codebook_overlay_key?: string | null
  jmhz_external_codebook_manifest_sha256?: string | null
  jmhz_apz_contribution_status: PayrollVerifiedTriState
  jmhz_apz_instrument_code: string | null
  jmhz_functional_benefits_status: PayrollVerifiedTriState
  jmhz_temporary_assignment_status: PayrollVerifiedTriState
  /**
   * Uživatel dočasného přidělení (agentura práce, § 43a ZP) pro JMHZ 10252,
   * resp. 10492–10494: buď IČO, nebo zahraniční osoba. Jen u přidělení „ano".
   */
  jmhz_assignment_user_kind?: PayrollAssignmentUserKind | null
  jmhz_assignment_user_ico?: string | null
  jmhz_assignment_user_country_code?: string | null
  jmhz_assignment_user_foreign_id?: string | null
  jmhz_assignment_user_name?: string | null
  jmhz_orchard_discount_eligible?: boolean
  jmhz_specific_legal_fact_applies?: boolean
  jmhz_ozp_employment_support_applies?: boolean
  jmhz_deep_mining_work_applies?: boolean
  cz_isco_code: string | null
  activity_code: string | null
  jmhz_relationship_detail_code: string | null
  social_insurance_participation: PayrollInsuranceParticipation
  health_insurance_participation: PayrollInsuranceParticipation
  // Člen družstva nebo SVJ: zaměstnancem pro ZP jen v měsíci se započitatelným příjmem.
  health_association_member?: boolean
  tax_regime: PayrollTaxRegime
  // Nepovinné schválně: obrazovky, které pole nenabízejí, posílají podmínky bez
  // něj a server v takovém případě ponechá uloženou hodnotu (jinak by uložení
  // nesouvisející změny shodilo daňové zařazení jednatele na „neurčeno").
  other_withholding_eligibility?: PayrollOtherWithholdingEligibility
  foreign_legislation_country_code: string | null
  a1_certificate_until: string | null
  // Odvozený příznak, ne samostatné pole: server ho drží v souladu se sazbovou
  // kategorií (§ 5a odst. 1 písm. c) je riziková práce). JMHZ ho čte dál.
  risky_work: boolean
  social_employer_rate_category: PayrollSocialEmployerRateCategory
  social_employer_rate_category_evidence: string | null
  /**
   * Kategorizace rizika JMHZ 10274 u písm. b) § 5a odst. 1: 6 = zdravotnický
   * záchranář, 7 = člen jednotky HZS podniku. U písm. c) je kód vždy 1.
   */
  jmhz_risk_categorization_code?: PayrollRiskCategorizationCode | null
  social_part_time_discount_reason: PayrollSocialPartTimeDiscountReason
  social_part_time_discount_evidence: string | null
  social_part_time_discount_notified_on: string | null
  tax_declaration_signed: boolean
  is_primary: boolean
  change_reason: string | null
  row_version: number
  created_at: string
}

export type PayrollAssignmentUserKind = 'ico' | 'foreign'
export type PayrollRiskCategorizationCode = '6' | '7'

export interface PayrollEmploymentChecklistItem {
  id: number
  phase: 'onboarding' | 'change' | 'offboarding'
  item_key: string
  status: PayrollChecklistStatus
  /**
   * Stav včetně toho, co je doložené dokladem — položka může být splněná, aniž
   * ji někdo ručně odklepl. `status` zůstává ruční evidencí, proto se podle něj
   * dál řídí zápis; pro zobrazení a počítání otevřených povinností platí tenhle.
   * Volitelné kvůli starší odpovědi bez klíče (pak platí `status`).
   */
  effective_status?: PayrollChecklistStatus
  /**
   * Proč je nevyřízená položka přesto splněná: `evidence` = doklad v aplikaci,
   * `predecessor` = událost před začátkem vedení mezd v MyÚčtu vyřídil předchozí program.
   */
  effective_reason?: 'evidence' | 'predecessor' | null
  /** `null` u povinností bez zákonné lhůty (interní kontroly, potvrzení na žádost). */
  due_date: string | null
  completed_at: string | null
  note: string | null
  row_version: number
}

export interface PayrollEmploymentEvent {
  id: number
  // `terms_corrected` = oprava platné verze (přepis na místě), `terms_changed`
  // = nová verze od data. V historii se to nesmí slít — jedno je oprava
  // zápisu, druhé skutečná změna podmínek.
  // `merged` = sloučení jiného vztahu do tohoto; diff nese `merged_from`
  // (odkud data přišla) a `moved` (počty přesunutých řádků) vedle změn from/to.
  event_type: 'created' | 'terms_changed' | 'terms_corrected' | 'status_changed' | 'checklist_changed' | 'relation_type_changed' | 'merged'
  from_status: PayrollEmploymentStatus | null
  to_status: PayrollEmploymentStatus | null
  effective_on: string
  note: string | null
  diff: Record<string, { from: unknown; to: unknown }> | null
  created_at: string
}

/**
 * `risky_work` a sazbová kategorie § 5a odst. 1 popisují TUTÉŽ věc, takže se
 * posílá jedno z nich, ne obojí: obrazovka s výběrem kategorie pošle kategorii
 * a server z ní boolean dopočítá, starší obrazovka pošle boolean a server ho
 * na kategorii přeloží. Poslat obojí a nesouhlasně je chyba, ne tichá volba —
 * proto jsou obě strany nepovinné, ne obě povinné.
 */
export type PayrollSocialPartTimeDiscountReason =
  | 'none'
  | 'age_55_plus'
  | 'child_care_under_10'
  | 'dependent_close_person_care'
  | 'study_under_26'
  | 'retraining_jobseeker'
  | 'disabled_person'
  | 'under_21'

export type PayrollEmploymentTermsPayload = Omit<
  PayrollEmploymentTerms,
  'id' | 'office_code' | 'effective_to' | 'jmhz_external_codebook_overlay_key'
    | 'jmhz_external_codebook_manifest_sha256' | 'row_version' | 'created_at'
    | 'monthly_gross_minor'
    | 'risky_work' | 'social_employer_rate_category'
    | 'social_employer_rate_category_evidence'
    | 'social_part_time_discount_reason' | 'social_part_time_discount_evidence'
    | 'social_part_time_discount_notified_on'
    | 'jmhz_orchard_discount_eligible' | 'jmhz_specific_legal_fact_applies'
    | 'jmhz_ozp_employment_support_applies' | 'jmhz_deep_mining_work_applies'
> & {
  monthly_gross_minor?: number | null
  risky_work?: boolean
  social_employer_rate_category?: PayrollSocialEmployerRateCategory
  social_employer_rate_category_evidence?: string | null
  // Nárok podle § 7a nabízí jen karta vztahu; obrazovky, které o něm nevědí,
  // ho neposílají a server je čte jako „sleva se neuplatňuje". Poslat prázdno
  // je proto v pořádku, poslat nesmysl ne.
  social_part_time_discount_reason?: PayrollSocialPartTimeDiscountReason
  social_part_time_discount_evidence?: string | null
  social_part_time_discount_notified_on?: string | null
  jmhz_orchard_discount_eligible?: boolean
  jmhz_specific_legal_fact_applies?: boolean
  jmhz_ozp_employment_support_applies?: boolean
  jmhz_deep_mining_work_applies?: boolean
}

/**
 * Podmínky pro OPRAVU platné verze.
 *
 * Bez `effective_from`: účinnost drží opravovaná verze a server ji doplní
 * sám. Typ to vynucuje, aby se do PATCH nedalo omylem poslat datum z formuláře
 * nové verze — to by z opravy udělalo posun účinnosti.
 *
 * `monthly_gross_minor` je volitelné a rozlišuje se PŘÍTOMNOSTÍ klíče: chybí =
 * mzdu neřešíme, `null` = mzda není sjednaná.
 *
 * Oprava účinnosti je výslovná volba: datum se posílá jen spolu
 * s `correct_effective_from: true` (server ji přijme jen v relaci uživatele).
 */
export type PayrollEmploymentTermsCorrectionPayload =
  Omit<PayrollEmploymentTermsPayload, 'effective_from'> & {
    monthly_gross_minor?: number | null
    end_recurring_base?: boolean
  } & (
    | { correct_effective_from?: false; effective_from?: never }
    | { correct_effective_from: true; effective_from: string }
  )

/**
 * Varování k uložení podmínek: pole, které neprošlo číselníkovou nebo
 * konzistenční kontrolou, ale v požadavku se neměnilo. Uložení proběhlo,
 * tvrdě se údaj hlídá až tam, kde se použije (podání, výpočet běhu).
 */
export interface PayrollEmploymentSaveWarning {
  field: string
  code: string
  message: string
}

export interface PayrollEmploymentSaveResult {
  employment: PayrollEmployment
  warnings: PayrollEmploymentSaveWarning[]
}

function employmentSaveResult(data: { employment: PayrollEmployment; warnings?: unknown }): PayrollEmploymentSaveResult {
  const warnings = Array.isArray(data.warnings)
    ? data.warnings.filter((item): item is PayrollEmploymentSaveWarning =>
      typeof item === 'object' && item !== null
        && typeof (item as PayrollEmploymentSaveWarning).field === 'string'
        && typeof (item as PayrollEmploymentSaveWarning).message === 'string')
    : []
  return { employment: data.employment, warnings }
}

export interface PayrollEmploymentCreatePayload {
  code: string
  relation_type: PayrollRelationType
  meal_entitlement_basis?: PayrollMealEntitlementBasis
  monthly_gross_minor: number | null
  terms: Omit<PayrollEmploymentTermsPayload, 'workload_basis_points'> & { workload_basis_points?: number }
  /** U DPP: použít otevřenou dohodu osoby místo nové (server případně prodlouží konec). */
  use_open_agreement?: number
  /** U DPP: založit novou dohodu i vedle otevřené. */
  confirm_new_agreement?: boolean
}

/** Otevřená DPP osoby, viz PayrollOpenAgreements::describe() na serveru. */
export interface PayrollOpenAgreement {
  employment_id: number
  employee_id: number
  employee_name: string
  code: string
  status: string
  start_date: string | null
  end_date: string | null
  /** Pokrývá nástup nové dohody, jde ji použít místo nové. */
  reusable: boolean
  /** Na kolik se otevřené dohodě prodlouží sjednaný konec. */
  extend_to: string | null
}

export type PayrollMealEntitlementBasis = 'shift' | 'calendar_day'

export interface PayrollPerson extends PayrollPersonListItem {
  employments: PayrollEmployment[]
}

export interface PayrollPeopleResponse {
  items: PayrollPersonListItem[]
  total: number
  limit: number
  offset: number
}

/**
 * Zúžení seznamu osob. Zužuje server, aby hledání nekončilo na hraně stránky.
 *
 * `needs_setup` je starší, užší pohled (pětice podmínek uložení profilu);
 * server ho pořád přijímá kvůli odkazům zvenčí, ale nabídka na obrazovce ho
 * už neukazuje. `needs_data` = cokoli z katalogu chybí, `blocking_data` =
 * chybí něco, bez čeho měsíc neprojde. `run_finding` = osoby jednoho nálezu
 * kontroly před během; zapíná ho jen odkaz nálezu (`finding`, `period`).
 */
export type PayrollPeopleFilter =
  | 'all'
  | 'active'
  | 'needs_setup'
  | 'needs_data'
  | 'blocking_data'
  | 'tax_declaration_signed_on'
  | 'dpp_hours_limit'
  | 'run_finding'

/** Osoba v rozbalovací nabídce — jen to, čím se dá vybrat. */
export interface PayrollPersonOption {
  id: number
  full_name: string
  is_active: boolean
  needs_setup: boolean
}

export interface PayrollPeopleOptionsResponse {
  items: PayrollPersonOption[]
}

export interface PayrollPersonResponse {
  person: PayrollPerson
}

export interface PayrollPersonCreatePayload {
  /** Celé jméno na kartě osoby; formulář ho skládá z `first_name` a `last_name`. */
  full_name: string
  /**
   * Křestní jméno a příjmení do historické identity osoby. Server si je
   * z `full_name` NEODVOZUJE (migrace 1272), takže bez nich měsíční JMHZ hlásí
   * „Historická identita nemá explicitní jméno a příjmení" a účetní je musí
   * doplnit ručně na kartě. Zakládací formulář je proto vyžaduje.
   */
  first_name: string
  last_name: string
  /** Rodné příjmení pro registraci ČSSZ; formulář ho předvyplní příjmením. */
  birth_surname?: string | null
  birth_date: string | null
  birth_number: string | null
  relation_type: PayrollRelationType
  planned_start_on: string
  fixed_term_end_on?: string | null
  monthly_gross: number | null
  monthly_gross_minor?: number | null
  remuneration_type?: 'monthly' | 'hourly'
  hourly_rate_minor?: number | null
  remuneration_basis_kind?: 'agreement'
  remuneration_basis?: string | null
  work_place?: string | null
  regular_workplace?: string | null
  /** Osobní číslo (kód prvního vztahu); `null` = server ho přidělí sám. */
  employment_code?: string | null
  office_id?: number | null
  /** Výslovné null u dohody ponechá týdenní dobu neurčenou. */
  weekly_hours?: string | null
  /**
   * Zdravotní pojišťovna osoby. Server ji zapíše jako zákonnou evidenci
   * (`health_coverages`) v TÉŽE transakci jako zaměstnance — neplatný kód proto
   * nezaloží ani osobu.
   */
  health_insurer_code?: string | null
  /**
   * Tři tri-state údaje pro měsíční hlášení ČSSZ. Formulář se na ně ptá celou
   * větou a s předvybraným „ne"; když je klient nepošle, zůstane v evidenci
   * `unverified` — hlášení si to vyloží jako „ne", ale zpětně je poznat, že to
   * nikdo výslovně nepotvrdil.
   */
  jmhz_apz_contribution_status?: PayrollVerifiedTriState
  jmhz_apz_instrument_code?: string | null
  jmhz_functional_benefits_status?: PayrollVerifiedTriState
  jmhz_temporary_assignment_status?: PayrollVerifiedTriState
}

export type PayrollPersonProfileStatus = 'missing' | 'legacy' | 'setup' | 'ready'
export type PayrollPersonEditableProfileStatus = Exclude<PayrollPersonProfileStatus, 'missing'>
export type PayrollPayoutMethod = 'cash' | 'bank' | 'mixed' | 'partner_settlement'
export type PayrollSecureDeliveryChannel = 'portal' | 'paper'
export type PayrollPersonAddressType = 'residence' | 'mailing'
export type PayrollPersonContactType = 'email' | 'phone'
export type PayrollPersonIdentifierType =
  | 'birth_number'
  | 'ecp'
  | 'vcp'
  | 'foreign_tax_identifier'
  | 'health_insurance_number'
export type PayrollPersonSex = 'female' | 'male' | 'unspecified'
export type PayrollPersonAccountVerificationSource =
  | 'employee_confirmation'
  | 'bank_document'
  | 'user_verified'

export interface PayrollPersonIdentityHistory {
  id: number
  full_name: string
  first_name: string | null
  last_name: string | null
  title_prefix: string | null
  title_suffix: string | null
  birth_surname_masked: string | null
  birth_date: string | null
  birth_place: string | null
  birth_country_code: string | null
  citizenship_country_code: string | null
  sex: PayrollPersonSex | null
  effective_from: string
  effective_to: string | null
  row_version: number
  /**
   * Údaje této verze, které chybí pro registraci na ČSSZ (`identity.*`).
   * Týž seznam, podle kterého odmítá příprava registrace.
   */
  registration_missing?: string[]
}

export interface PayrollPersonAddress {
  id: number
  address_type: PayrollPersonAddressType
  address_masked: string
  effective_from: string
  effective_to: string | null
  row_version: number
}

export interface PayrollPersonContact {
  id: number
  contact_type: PayrollPersonContactType
  value_masked: string
  is_primary: boolean
  is_active: boolean
  row_version: number
}

export interface PayrollPersonIdentifier {
  id: number
  identifier_type: PayrollPersonIdentifierType
  value_masked: string
  row_version: number
}

export interface PayrollPersonAccount {
  variable_symbol_template?: string | null
  specific_symbol_template?: string | null
  id: number
  label: string
  bank_account_masked: string
  allocation_basis_points: number
  effective_from: string
  effective_to: string | null
  is_active: boolean
  row_version: number
  verification_source: PayrollPersonAccountVerificationSource | null
  verified_on: string | null
  verified_by: number | null
}

export interface PayrollPersonVerifiedAccount {
  id: number
  bank_account_masked: string
  verification_source: PayrollPersonAccountVerificationSource
  verified_on: string
  verified_by: number
  row_version: number
}

/**
 * Odkryté citlivé údaje. Odpověď je `private, no-store` — nikam se neukládá,
 * žije jen v paměti otevřené karty.
 */
export interface PayrollPersonSensitiveReveal {
  employee_id: number
  identifiers: { id: number, identifier_type: PayrollPersonIdentifierType, value: string }[]
  contacts: { id: number, contact_type: PayrollPersonContactType, value: string }[]
  accounts: { id: number, label: string, bank_account: string }[]
  dependants: { id: number, full_name: string, birth_number: string }[]
  addresses: {
    id: number
    address_type: PayrollPersonAddressType
    address: string
    effective_from: string
    effective_to: string | null
  }[]
}

/**
 * Úhrny za jeden měsíc předchozího zpracování, v haléřích. Uživatel je opisuje
 * ze sestavy původního programu, server z nich složí roční kumulaci.
 */
export interface PayrollOpeningMonth {
  month: number
  social_assessment_base_minor_units: number
  health_assessment_base_minor_units: number
  health_employee_contribution_minor_units: number
  health_employer_contribution_minor_units: number
  health_minimum_top_up_minor_units: number
  advance_base_minor_units: number
  advance_tax_minor_units: number
  withholding_base_minor_units: number
  withholding_tax_minor_units: number
  applied_non_refundable_credits_minor_units: number
  applied_child_credit_minor_units: number
  tax_bonus_minor_units: number
  bonus_qualifying_income_minor_units: number
  /** Výslovné potvrzení nulového měsíce; prázdný měsíc není nula. Jen při ukládání. */
  confirmed_zero?: boolean
}

export interface PayrollOpeningBalances {
  year: number
  months: PayrollOpeningMonth[]
  /** Id aktuální verze podle druhu kumulace; oprava se na ně navazuje. */
  openings: Record<string, number | null>
  /** Volitelná uživatelská dohledávka k převzatým úhrnům. */
  source_reference: string
  /** Podané hlášení nebo vydaný roční doklad — počáteční stavy už měnit nelze. */
  locked: boolean
  /** Konkrétní důvod zámku ze serveru; klient si ho nevymýšlí. */
  lock_reason: string | null
  /** Měsíce `YYYY-MM`, které se počítaly nad tímhle stavem a samy se nepřepočítají. */
  approved_periods: string[]
}

/** Jeden zamítnutý řádek tabulkového importu počátečních stavů. */
export interface PayrollOpeningImportError {
  row_number: number
  error_code: string
  field_name: string | null
  error_message: string
}

export interface PayrollOpeningImportPerson {
  employee_id: number
  employee_name: string
  year: number
  months: PayrollOpeningMonth[]
  status: 'ready' | 'unchanged' | 'blocked'
  reason: string | null
}

export interface PayrollOpeningImportPreview {
  format: string
  source_name: string
  row_count: number
  errors: PayrollOpeningImportError[]
  people: PayrollOpeningImportPerson[]
}

export interface PayrollOpeningImportResult {
  format: string
  source_name: string
  saved: number
  unchanged: number
  skipped: { employee_id: number, employee_name: string, year: number, reason: string }[]
}

export interface PayrollOpeningImportPayload {
  format: 'csv' | 'xlsx'
  source_name: string
  content_base64: string
}

/**
 * Zákonná evidence osoby — prohlášení k dani, daňová rezidence, slevy na dani
 * podle § 35ba, sociální a zdravotní příslušnost, sleva pracujícího důchodce,
 * měsíční evidence zdravotního minima, výjimky z minima a vyměřovací základy
 * u jiného zaměstnavatele.
 *
 * Řádky jsou časové řady, takže se posílají a vrací jako celé kolekce; server
 * si z cílového stavu spočítá rozdíl. Hodnoty jsou úmyslně `string | null` —
 * jde o výčty a reference, jejichž povolené hodnoty hlídá server (a validátor
 * mzdového snímku), ne prohlížeč.
 */
export interface PayrollStatutoryEvidenceRow {
  id?: number
  row_version?: number
  effective_from?: string
  effective_to?: string | null
  period_start?: string
  evidence_note?: string | null
  [field: string]: string | number | null | undefined
}

export type PayrollStatutoryEvidenceSection =
  | 'tax_declarations'
  | 'tax_residences'
  | 'tax_credit_claims'
  | 'social_jurisdictions'
  | 'social_discount_claims'
  | 'health_coverages'
  | 'health_month_evidence'
  | 'health_minimum_reductions'
  | 'health_other_employer_bases'
  | 'social_pension_age'
  | 'social_pensions'

export interface PayrollStatutoryEvidence {
  employee_id: number
  effective_on: string
  /** Poslední den uzavřený schválenou mzdou; do něj se historie nepřepisuje. */
  frozen_through: string | null
  /**
   * Běhy, které tu hranici drží. Editor podle nich nabídne „Otevřít mzdu
   * k opravě" místo toho, aby uživatele poslal běh hledat na jinou stránku.
   */
  frozen_runs: PayrollStatutoryEvidenceFrozenRun[]
  sections: Record<PayrollStatutoryEvidenceSection, PayrollStatutoryEvidenceRow[]>
  other_employer_bases: PayrollStatutoryEvidenceRow[]
  /**
   * Co z evidence plyne bez vlastního řádku (sleva na poplatníka z podpisu
   * prohlášení) a nabídka dne dosažení důchodového věku z data narození
   * (`null`, když výpočet jednoznačný není).
   */
  derived?: {
    taxpayer_credit: boolean
    pension_age_suggestion?: string | null
    /** Podepsané věty prohlášení, jejichž začátek neodpovídá § 38k ZDP (jen upozornění). */
    tax_declaration_checks?: PayrollTaxDeclarationCheck[]
  }
  /**
   * Důvody, proč by mzdový běh k datu snímku skončil v ručním posouzení.
   * Klíče jsou tytéž, jaké hlásí `PayrollRunStatutoryInputAssembler`.
   */
  blockers: string[]
}

export interface PayrollStatutoryEvidenceFrozenRun {
  id: number
  row_version: number
  status: string
  period_start: string
  /** Příkaz, kterým se běh otevře k opravě; null = ze svého stavu ho nelze otevřít. */
  command: 'request_correction' | 'reopen' | null
}

export interface PayrollStatutoryEvidencePayload {
  effective_on: string
  sections: Record<PayrollStatutoryEvidenceSection, PayrollStatutoryEvidenceRow[]>
}

/** Sekce s výchozím stavem bez cizího prvku, které hromadné doplnění umí zapsat. */
export interface PayrollStatutoryBulkSectionCounts {
  tax_residences: number
  social_jurisdictions: number
  social_discount_claims: number
}

export interface PayrollStatutoryBulkPersonRef {
  employee_id: number
  full_name: string | null
}

export interface PayrollStatutoryBulkExcluded extends PayrollStatutoryBulkPersonRef {
  /** Kódy: employee_not_found, no_employment_in_period, period_frozen, foreign_element. */
  reasons: string[]
  /** Kódy cizího prvku: address_abroad, foreign_citizenship, foreign_permit, … */
  foreign_elements: string[]
  /** Jen občanství nebo povolení k pobytu: výchozí stav jde doplnit s potvrzením. */
  foreign_confirmable?: boolean
}

export interface PayrollStatutoryBulkSectionState {
  state: 'add' | 'exists' | 'excluded' | 'missing'
  /** U slevy důchodce: age_60_or_more, birth_date_missing, birth_date_invalid. */
  reason: string | null
}

export interface PayrollStatutoryBulkPerson {
  employee_id: number
  full_name: string | null
  status: 'ready' | 'nothing_to_add' | 'excluded'
  reasons: string[]
  foreign_elements: string[]
  effective_from: string | null
  /** run_month, employment_start, after_frozen_period */
  effective_from_basis: string | null
  sections: Record<string, PayrollStatutoryBulkSectionState>
  health_insurer_missing: boolean
  unsigned_declaration_withholding_risk: boolean
  withholding_employment_ids: number[]
}

export interface PayrollStatutoryBulkPreview {
  effective_on: string
  month_start: string
  frozen_through: string | null
  summary: {
    people: number
    ready: number
    nothing_to_add: number
    excluded: number
    sections: PayrollStatutoryBulkSectionCounts
    declaration_missing: number
    unsigned_declaration_withholding_risk: number
    health_insurer_missing: number
    foreign_confirmable?: number
  }
  ready_employee_ids: number[]
  declaration_missing_employee_ids: number[]
  excluded: PayrollStatutoryBulkExcluded[]
  health_insurer_missing: PayrollStatutoryBulkPersonRef[]
  unsigned_declaration_withholding_risk: Array<PayrollStatutoryBulkPersonRef & { employment_ids: number[] }>
  people: PayrollStatutoryBulkPerson[]
}

export interface PayrollStatutoryBulkApplyPayload {
  effective_on: string
  employee_ids: number[]
  sections?: string[]
  /** Server bere jen doslovné `true`. */
  record_unsigned_declaration?: boolean
  /** Cizinci s pobytem a prací v Česku bez A1: česká rezidence a příslušnost. Jen doslovné `true`. */
  confirm_foreign_citizens?: boolean
}

export interface PayrollStatutoryBulkResult {
  effective_on: string
  sections: string[]
  counts: { applied: number, skipped: number, failed: number }
  applied: Array<{ employee_id: number, sections: string[], effective_from: string }>
  skipped: Array<{ employee_id: number, reasons: string[], foreign_elements?: string[] }>
  failed: Array<{ employee_id: number, message: string }>
}

export interface PayrollHealthInsurerBulkPreview {
  period_start: string
  /**
   * `known_*` = pojišťovna, kterou má osoba zapsanou až od pozdějšího měsíce;
   * dialog ji předvyplní.
   */
  people: Array<{
    employee_id: number
    full_name: string
    suggested_from: string
    known_insurer_code?: string | null
    known_from?: string | null
  }>
}

export interface PayrollHealthInsurerAssignment {
  employee_id: number
  insurer_code: string
  /** První den měsíce, od kterého pojišťovna platí (RRRR-MM-DD). */
  effective_from: string
}

export interface PayrollHealthInsurerBulkResult {
  counts: { applied: number, failed: number }
  applied: number[]
  failed: Array<{ employee_id: number, message: string }>
}

/**
 * Od kterého měsíce platí prohlášení podepsané dne `signed_on` (§ 38k ZDP).
 * `legal_from` je měsíc podle zákona, `open_from` první měsíc od něj, který
 * není uzavřený schválenou mzdou; liší-li se, je `frozen` true.
 */
export interface PayrollTaxDeclarationStart {
  signed_on: string
  tax_year: number
  legal_from: string
  basis: 'employment_start' | 'year_start' | 'following_month' | 'after_frozen_period'
  /** Nástup, ke kterému se podpis vztahuje (lhůta 30 dnů), jinak `null`. */
  entry: string | null
  open_from: string
  frozen: boolean
  frozen_through: string | null
}

export interface PayrollTaxDeclarationCheck {
  id: number
  /** Zákonný první měsíc; `null` = prohlášení platí až od dalšího roku. */
  legal_from: string | null
  basis: PayrollDeclarationEffectiveBasis
  warning: 'earlier_than_allowed' | 'later_than_entitled'
}

export type PayrollDeclarationSignState = 'ready' | 'already_signed' | 'period_frozen' | 'after_year_end' | 'timeline_gap' | 'employee_not_found'

export type PayrollDeclarationSignChange = 'add' | 'close_previous' | 'replace'

/** Proč prohlášení platí od daného měsíce (§ 38k ZDP, TaxDeclarationEffectiveMonth). */
export type PayrollDeclarationEffectiveBasis = 'employment_start' | 'year_start' | 'following_month' | 'after_frozen_period'

export interface PayrollDeclarationSignatureDateCandidate {
  id: number
  employee_id: number
  full_name: string
  employee_number: string | null
  effective_from: string
  effective_to: string | null
  row_version: number
  suggested_signed_on: string
}

export interface PayrollDeclarationSignatureDatePage {
  items: PayrollDeclarationSignatureDateCandidate[]
  next_after_id: number | null
  total: number
}

export interface PayrollDeclarationSignatureDateChange {
  id: number
  row_version: number
  signed_on: string
  acknowledge_late_signature?: boolean
}

export interface PayrollDeclarationSignPerson {
  employee_id: number
  full_name: string | null
  state: PayrollDeclarationSignState
  change: PayrollDeclarationSignChange | null
  /** Stav prohlášení, které se podpisem ukončí nebo nahradí (`not-signed`, `unverified`, `signed`). */
  current_status: string | null
  effective_from: string | null
  effective_from_basis: PayrollDeclarationEffectiveBasis | null
  /** Slevu za měsíce uzavřené schválenou mzdou dorovná roční zúčtování. */
  annual_settlement: boolean
  effective_to: string | null
}

export interface PayrollDeclarationSignPreview {
  year: number
  signed_on: string
  /** První měsíc pro stávající zaměstnance; `null` = do roku nepatří žádný měsíc. */
  effective_from: string | null
  effective_from_basis: PayrollDeclarationEffectiveBasis
  annual_settlement: boolean
  frozen_through: string | null
  summary: Record<'people' | PayrollDeclarationSignState, number>
  ready_employee_ids: number[]
  runs_to_recalculate: Array<{ id: number, period_start: string, status: string }>
  people: PayrollDeclarationSignPerson[]
}

export interface PayrollDeclarationSignResult {
  year: number
  signed_on: string
  counts: { applied: number, skipped: number, failed: number }
  applied: Array<{
    employee_id: number
    change: PayrollDeclarationSignChange
    effective_from: string
    effective_from_basis: PayrollDeclarationEffectiveBasis
    annual_settlement: boolean
    effective_to: string | null
  }>
  skipped: Array<{ employee_id: number, reasons: string[] }>
  failed: Array<{ employee_id: number, message: string }>
}

export interface PayrollWorkplaceBulkPreviewItem {
  employment_id: number
  employee_id: number
  full_name: string
  employment_code: string
  state: 'missing' | 'verified' | 'invalid' | 'excluded'
  reason: string | null
  municipality_code: string | null
  municipality_name: string | null
  country_code: string | null
}

export interface PayrollWorkplaceBulkSuggestion {
  municipality_code: string
  municipality_name: string
  country_code: string
  employments: number
}

export interface PayrollWorkplaceBulkPreview {
  period_start: string
  summary: {
    employments: number
    missing: number
    verified: number
    invalid: number
    excluded: number
  }
  suggestions: PayrollWorkplaceBulkSuggestion[]
  missing_employment_ids: number[]
  /** Pracoviště vyplněné, ale číselníkem neověřené: hromadně se nepřepisuje, opravuje se na kartě. */
  unverified: PayrollWorkplaceBulkUnverified[]
  items: PayrollWorkplaceBulkPreviewItem[]
}

export interface PayrollWorkplaceBulkUnverified {
  employment_id: number
  employee_id: number
  full_name: string
  employment_code: string
  work_place: string | null
  municipality_code: string | null
}

export interface PayrollWorkplaceBulkResult {
  period_start: string
  municipality_code: string
  municipality_name: string
  country_code: string
  counts: { applied: number, skipped: number, failed: number }
  applied: Array<{ employment_id: number }>
  skipped: Array<{ employment_id: number, reason: string }>
  failed: Array<{ employment_id: number, message: string }>
  unverified: PayrollWorkplaceBulkUnverified[]
}

export type PayrollTermsBulkMode = 'fill' | 'overwrite'

export interface PayrollTermsBulkPreviewItem {
  employment_id: number
  employee_id: number
  full_name: string
  employment_code: string
  relation_type: PayrollRelationType
  state: 'editable' | 'excluded'
  reason: string | null
  locked_period: string | null
  /** Z platné verze je zúčtovaná mzda: vznikne nová verze od tohoto dne. */
  new_version_from: string | null
  /** Mzda se k vztahu importuje jako částka: hodinovou sazbu hromadně nenastavíme. */
  imported_wage: boolean
  effective_from: string | null
  remuneration_type: 'monthly' | 'hourly' | null
  hourly_rate_minor: number | null
  probable_hourly_earning_minor: number | null
  cz_isco_code: string | null
  activity_code: string | null
  work_place: string | null
  jmhz_workplace_municipality_code: string | null
  /** Ruční účast nebo daňový režim, které výpočet vždy zastaví. */
  unsupported_overrides?: string[]
}

export interface PayrollTermsBulkPreview {
  period_start: string
  relation_type: PayrollRelationType | null
  summary: { employments: number, editable: number, excluded: number }
  editable_employment_ids: number[]
  activity_codes: Array<{ code: string, label: string }>
  items: PayrollTermsBulkPreviewItem[]
}

export interface PayrollTermsBulkChanges {
  hourly_rate_minor?: number
  remuneration_basis_kind?: string
  remuneration_basis?: string
  probable_hourly_earning_minor?: number
  probable_earning_rationale?: string
  cz_isco_code?: string
  activity_code?: string
  jmhz_workplace_municipality_code?: string
  jmhz_workplace_country_code?: string
  /** Vrátit účast na automatickou a daň na zálohu (ruční přepsání výpočet neumí). */
  reset_unsupported_overrides?: boolean
}

export interface PayrollTermsBulkOutcome {
  employment_id: number
  employee_id: number | null
  full_name: string | null
}

export interface PayrollTermsBulkResult {
  period_start: string
  mode: PayrollTermsBulkMode
  counts: { applied: number, skipped: number, failed: number }
  applied: Array<PayrollTermsBulkOutcome & {
    fields: string[]
    kind: 'correction' | 'new_version'
    effective_from: string
    /** Údaje, které se u vztahu záměrně nezapsaly (např. `hourly_rate_imported_wage`). */
    warnings: string[]
  }>
  skipped: Array<PayrollTermsBulkOutcome & { reason: string }>
  failed: Array<PayrollTermsBulkOutcome & { message: string }>
}

export type PayrollBulkClosureGroup = 'expired' | 'inactive' | 'archive'
export type PayrollBulkClosureAction = 'end' | 'archive'

export interface PayrollBulkClosureItem {
  employment_id: number
  employee_id: number
  full_name: string
  employment_code: string
  relation_type: PayrollRelationType
  status: PayrollEmploymentStatus
  row_version: number
  group: PayrollBulkClosureGroup
  action: PayrollBulkClosureAction
  start_on: string | null
  agreed_end_on: string | null
  last_activity_period: string | null
  last_settled_period: string | null
  proposed_on: string
  blocked_reason: 'activity_after_end' | 'settled_after_end' | null
  blocked_period: string | null
  /**
   * Sjednaný konec uplynul před mzdovým obdobím, ze kterého se dialog otevřel.
   * Právě tyto vztahy hlásí kontrola před během; bez období vždy `false`.
   */
  before_period?: boolean
}

export interface PayrollBulkClosurePreview {
  as_of: string
  /** První den mzdového období, kterým je náhled zúžený (`null` = bez období). */
  period_start?: string | null
  /** Do kdy se měří nečinnost: konec posledního schváleného mzdového měsíce, jinak dnešek. */
  activity_reference_on: string
  inactivity_months: number
  archive_after_months: number
  activity_since: string
  archive_before: string
  max_items: number
  summary: { expired: number, inactive: number, archive: number, blocked: number }
  items: PayrollBulkClosureItem[]
}

export interface PayrollBulkClosureCommand {
  employment_id: number
  action: PayrollBulkClosureAction
  effective_on: string
  row_version: number
}

export interface PayrollBulkClosureResult {
  counts: { applied: number, failed: number }
  applied: Array<{ employment_id: number, status: PayrollEmploymentStatus, effective_on: string }>
  failed: Array<{ employment_id: number, code: string, message: string }>
}

export type PayrollForeignPermitKind = 'residence' | 'work'
export type PayrollForeignPermitStatus = 'future' | 'valid' | 'expiring' | 'expired' | 'superseded'

export interface PayrollForeignPermit {
  id: number
  permit_kind: PayrollForeignPermitKind
  permit_label: string
  issuing_country_code: string
  effective_from: string
  valid_until: string
  document_id: number | null
  supersedes_permit_id: number | null
  recorded_at: string
  status: PayrollForeignPermitStatus
}

export interface PayrollForeignPermitAlert {
  permit_id: number
  permit_kind: PayrollForeignPermitKind
  permit_label: string
  valid_until: string
  status: Extract<PayrollForeignPermitStatus, 'expiring' | 'expired'>
  days_remaining: number
}

export interface PayrollForeignPermitView {
  employee_id: number
  as_of: string
  warning_days: number
  history: PayrollForeignPermit[]
  alerts: PayrollForeignPermitAlert[]
}

export interface PayrollForeignPermitPayload {
  /**
   * ID opravovaného oprávnění. Bez něj se zapisuje nové; s ním se přepíše
   * existující. Oprávnění bývalo neměnné, takže překlep neměl cestu ven.
   */
  id?: number | null
  permit_kind: PayrollForeignPermitKind
  permit_label: string
  issuing_country_code: string
  effective_from: string
  valid_until: string
  document_id: number
  supersedes_permit_id?: number | null
}

/** Smazání omylem zapsaného oprávnění — týž endpoint, jen jiné tělo. */
export interface PayrollForeignPermitDeletePayload {
  id: number
  delete: true
}

export interface PayrollPersonProfile {
  personal_number?: string | null
  employee_id: number
  full_name: string
  profile_status: PayrollPersonProfileStatus
  payout_method: PayrollPayoutMethod
  partner_settlement_account_code: string | null
  cash_allocation_basis_points: number
  payout_effective_on: string | null
  payout_default_effective_on?: string
  secure_delivery_channel: PayrollSecureDeliveryChannel
  row_version: number
  identity_history: PayrollPersonIdentityHistory[]
  addresses: PayrollPersonAddress[]
  contacts: PayrollPersonContact[]
  identifiers: PayrollPersonIdentifier[]
  accounts: PayrollPersonAccount[]
  /**
   * Nesrovnané rozdělení výplaty jako VĚTA, ne jako odmítnutí uložení.
   * Tvrdě se odmítá až u karty ve stavu „hotová".
   */
  payout_warnings?: string[]
  /** Do kdy historii kryje schválená mzda — dál zpět už řádek nejde smazat. */
  frozen_through?: string | null
  created_at: string | null
  updated_at: string | null
}

/**
 * Smazání uloženého řádku karty osoby.
 *
 * Karta uměla řádky jen přidávat a měnit, takže omylem přidaná verze jména
 * (formulář nabízí jako výchozí dnešek) nebo účet navíc zůstaly navždy — a
 * účet navíc rozbil součet rozdělení výplaty, čímž zablokoval uložení celé
 * karty. Server smaže jen to, o co se ještě neopírá schválená mzda.
 */
export interface PayrollPersonRowDeletion {
  id: number
  delete: true
  /** Server řadu identifikátorů rozlišuje typem, i když ji jen maže. */
  identifier_type?: PayrollPersonIdentifierType
}

export interface PayrollPersonIdentityPayload {
  id?: number
  full_name: string
  /** `null` u starších verzí, kde jméno nikdo nerozdělil — server je přijímá. */
  first_name: string | null
  last_name: string | null
  title_prefix?: string | null
  title_suffix?: string | null
  birth_surname?: string | null
  birth_surname_source_id?: number
  birth_date?: string | null
  birth_place?: string | null
  birth_country_code?: string | null
  citizenship_country_code?: string | null
  sex?: PayrollPersonSex | null
  effective_from: string
  effective_to: string | null
}

export interface PayrollPersonAddressPayload {
  id?: number
  address_type: PayrollPersonAddressType
  street_line?: string
  city?: string
  postal_code?: string
  country_code?: string
  effective_from: string
  effective_to: string | null
}

export interface PayrollPersonContactPayload {
  id?: number
  contact_type: PayrollPersonContactType
  value?: string | null
  is_primary: boolean
  is_active: boolean
}

export interface PayrollPersonIdentifierPayload {
  id?: number
  identifier_type: PayrollPersonIdentifierType
  value?: string | null
}

export interface PayrollPersonAccountPayload {
  variable_symbol_template?: string | null
  specific_symbol_template?: string | null
  id?: number
  label: string
  bank_account?: string | null
  allocation_basis_points: number
  effective_from: string
  effective_to: string | null
  is_active: boolean
}

export interface PayrollPersonProfilePayload {
  row_version: number
  profile_status: PayrollPersonEditableProfileStatus
  payout_method: PayrollPayoutMethod
  partner_settlement_account_code: string | null
  cash_allocation_basis_points: number
  payout_effective_on: string
  secure_delivery_channel: PayrollSecureDeliveryChannel
  identity_history: (PayrollPersonIdentityPayload | PayrollPersonRowDeletion)[]
  addresses: (PayrollPersonAddressPayload | PayrollPersonRowDeletion)[]
  contacts: (PayrollPersonContactPayload | PayrollPersonRowDeletion)[]
  identifiers: (PayrollPersonIdentifierPayload | PayrollPersonRowDeletion)[]
  accounts: (PayrollPersonAccountPayload | PayrollPersonRowDeletion)[]
  /** Zkouška nanečisto: projde všechny kontroly a nic neuloží. */
  dry_run?: boolean
}

export interface PayrollPersonQuickEditEmploymentPayload {
  id: number
  row_version: number
  monthly_gross_minor?: number | null
  terms: PayrollEmploymentTermsPayload
}

/**
 * Změna osobního čísla (kódu vztahu). Jde mimo `employment`, protože
 * přejmenování nezakládá novou verzi pracovních podmínek.
 */
export interface PayrollPersonQuickEditEmploymentCodePayload {
  employment_id: number
  code: string
}

export interface PayrollPersonQuickEditPayload {
  profile: PayrollPersonProfilePayload
  employment: PayrollPersonQuickEditEmploymentPayload | null
  employment_code?: PayrollPersonQuickEditEmploymentCodePayload | null
}

export interface PayrollPersonQuickEditResponse {
  profile: PayrollPersonProfile
  employment: PayrollEmployment | null
}

export interface PayrollPersonAccountVerificationPayload {
  verification_source: PayrollPersonAccountVerificationSource
  verified_on: string
  row_version: number
}

export type PayrollPayoutDestinationKind = 'bank' | 'cash' | 'partner_settlement'
export type PayrollPayoutAllocationKind = 'fixed' | 'percentage' | 'remainder'

/**
 * Výplatní pravidlo osoby — teprve ono říká, kam čistá mzda skutečně odejde.
 * `payout_method` na kartě je jen deklarace; bez pravidla se výplata nedá
 * zpracovat.
 *
 * `allocation_reference` generuje server (drží identitu vůči zmrazeným
 * alokacím), klient ji nikdy neposílá ani nemění.
 */
export interface PayrollPayoutRule {
  id: number
  supplier_id: number
  employee_id: number
  allocation_reference: string
  destination_kind: PayrollPayoutDestinationKind
  /** `account:<id>` u banky, kód účtu z osnovy u zápočtu, NULL u hotovosti. */
  destination_reference: string | null
  allocation_kind: PayrollPayoutAllocationKind
  amount_minor: number | null
  basis_points: number | null
  priority_no: number
  is_active: boolean
  /**
   * Je cíl pravidla ověřený? `null` u hotovosti a zápočtu na účet společníka —
   * tam ověření nedává smysl a `false` by se četlo jako vada.
   *
   * `false` neblokuje uložení pravidla (musí jít připravit dřív, než ověření
   * proběhne), ale mzdu na takový účet nepůjde připravit k výplatě.
   */
  destination_verified: boolean | null
  row_version: number
  created_at: string | null
  updated_at: string | null
}

/**
 * Nefatální nález nad pravidlem — zápis prošel, ale příprava plateb by na tom
 * spadla. Zpráva ze serveru je česky; panel si vykresluje vlastní i18n větu,
 * `warnings` je strojově čitelný kontrakt pro ostatní konzumenty API.
 */
export interface PayrollPayoutRuleWarning {
  code: 'unverified_destination'
  rule_id: number
  account_id: number | null
  message: string
}

export interface PayrollPayoutRuleProposalRule {
  destination_kind: PayrollPayoutDestinationKind
  destination_reference: string | null
  allocation_kind: PayrollPayoutAllocationKind
  amount_minor: number | null
  basis_points: number | null
  priority_no: number
}

export interface PayrollPayoutRuleProposal {
  payout_method: PayrollPayoutMethod | null
  available: boolean
  applicable: boolean
  has_active_rules: boolean
  /** Česká věta ze serveru — zobrazuje se uživateli tak, jak přijde. */
  blocked_reason: string | null
  rules: PayrollPayoutRuleProposalRule[]
}

export interface PayrollPayoutRulesResponse {
  rules: PayrollPayoutRule[]
  proposal: PayrollPayoutRuleProposal
  warnings: PayrollPayoutRuleWarning[]
}

export interface PayrollPayoutRulePayload {
  destination_kind: PayrollPayoutDestinationKind
  destination_reference: string | null
  allocation_kind: PayrollPayoutAllocationKind
  amount_minor?: number | null
  basis_points?: number | null
  priority_no: number
  is_active: boolean
}

export type PayrollTimeCategory =
  | 'regular'
  | 'overtime'
  | 'night'
  | 'weekend'
  | 'holiday'
  | 'difficult_environment'

export type PayrollTimeWorkSource = 'entries' | 'import_summary' | 'manual_summary'

export interface PayrollTimeMonthState {
  work_source?: PayrollTimeWorkSource
  id: number | null
  employment_id: number
  period_start: string
  status: 'open' | 'approved'
  revision_no: number
  row_version: number
  approved_at: string | null
  reopened_at: string | null
  reopen_reason: string | null
}

export interface PayrollCalendarDay {
  date: string
  weekday: number
  is_weekend: boolean
  is_holiday: boolean
  day_kind: 'workday' | 'non_working' | 'holiday'
  planned_minutes: number
  holiday_code: string | null
  holiday_name: string | null
}

export interface PayrollCalendarVersionDraft {
  name: string
  timezone: string
  schedule_type: 'regular' | 'irregular' | 'shift'
  valid_from: string
  valid_to: string | null
  row_version: number
  month_row_version: number
  week_pattern: Record<string, number>
  days: PayrollCalendarDay[]
  month_open: boolean
  current_valid_from: string | null
}

export interface PayrollWorkCalendar {
  id: number
  employment_id: number
  name: string
  timezone_name: string
  schedule_type: 'regular' | 'irregular' | 'shift'
  week_pattern: Record<string, number>
  weekly_minutes: number
  valid_from: string
  valid_to: string | null
  row_version: number
  fund_minutes: number
  days: PayrollCalendarDay[]
  versions?: Array<Pick<PayrollWorkCalendar, 'id' | 'valid_from' | 'valid_to' | 'timezone_name'>>
}

export interface PayrollShift {
  id: number
  employment_id: number
  calendar_id: number | null
  series_key: string
  revision_no: number
  starts_at: string
  ends_at: string
  timezone_name: string
  break_minutes: number
  net_minutes: number
  remote_work: boolean
  standby_minutes: number
  status: 'draft' | 'published'
  row_version: number
}

export interface PayrollTimeEntry {
  id: number
  employment_id: number
  series_key: string
  revision_no: number
  category: PayrollTimeCategory
  starts_at: string
  ends_at: string
  timezone_name: string
  break_minutes: number
  net_minutes: number
  source_kind: 'manual' | 'import' | 'schedule'
  status: 'draft' | 'approved'
  row_version: number
}

export interface PayrollJmhzWorkSummaryPreview {
  agreement_fund?: {
    source: 'calendar' | 'worked'
    weekly_estimate_hours: string | null
    weekly_hours?: string
    weekdays?: number
  }
  derivation_version: string
  control_catalog_key: string | null
  control_manifest_sha256: string | null
  source_snapshot_sha256: string
  suggestions: {
    standard_fund_hours: string | null
    agreed_fund_hours: string | null
    weekly_work_hours: string | null
    evidence_days: number
    worked_hours: string | null
    /*
     * Podmíněné bloky 10275–10280 a 10471/10472 dopočítané z evidovaných
     * absencí. `null` znamená „nenavrhuje se" — buď je hodnota nulová (nula
     * je v hlášení tvrzení, ne prázdno), nebo měsíc obsahuje absenci, kterou
     * modul neumí doložit; pak jsou `null` i obě odpovědi IN07/IN08 a účetní
     * je vyplní ručně jako dosud.
     */
    unworked_hours_occurred: boolean | null
    work_obstacles_occurred: boolean | null
    unworked_total_hours: string | null
    unworked_paid_hours: string | null
    dpn_without_employer_compensation_hours: string | null
    dpn_with_employer_compensation_hours: string | null
    vacation_hours: string | null
    care_hours: string | null
    employee_obstacle_paid_hours: string | null
    employer_obstacle_hours: string | null
    /*
     * Hodiny nepřítomností BEZ atributu hlášení (PPM, otcovská, rodičovská,
     * neplacené volno, neomluvená absence). ČSSZ se hlásí po dnech
     * v evidenčním listu, ne po hodinách — hodiny slouží k doložení dnů
     * a k pravdivému úhrnu 10275. Dialog se na ně ptá jen tehdy, když daný
     * druh nepřítomnosti v měsíci opravdu je (viz `absence_types`).
     */
    maternity_hours: string | null
    paternity_hours: string | null
    parental_hours: string | null
    unpaid_leave_hours: string | null
    unexcused_hours: string | null
    /** Náhradní volno za přesčas: jen do úhrnu 10275, mzda za ně nepřísluší. */
    compensatory_time_off_hours: string | null
    /** Placené sváteční volno, pouze souhrny v11/v12. */
    holiday_time_off_hours?: string | null
  }
  issues: Array<{ code: string; message: string }>
  /*
   * Svátky v jinak pracovní dny v tisícinách hodiny (od souhrnu v7). Účetní
   * je nezadává; souhrn je při schválení přičte k 10275 a 10276. `null` =
   * nejde vyjádřit v celých tisícinách hodiny a měsíc nejde schválit.
   */
  holiday_millihours?: number | null
  /** Svátky uvnitř nepřítomnosti, za kterou se mzda krátí (jen do 10275). */
  holiday_unpaid_millihours?: number | null
  /** Návrhy z minut nedělitelných třemi, zaokrouhlené na tisícinu hodiny (jen souhrn z intervalů). */
  rounded_suggestions?: string[]
  requires_unworked_hours_followup: boolean
  /** Druhy nepřítomnosti evidované v měsíci, seřazené abecedně. */
  absence_types: string[]
}

export interface PayrollJmhzWorkSummaryRevision {
  id: number
  time_month_id: number
  time_month_revision_no: number
  derivation_version: string
  source_snapshot_sha256: string
  summary_sha256: string
  confirmation_note: string
  conditional_blocks_confirmed: 1 | null
  unworked_hours_occurred: 0 | 1 | null
  work_obstacles_occurred: 0 | 1 | null
  unworked_total_millihours: number | null
  unworked_paid_millihours: number | null
  dpn_without_employer_compensation_millihours: number | null
  dpn_with_employer_compensation_millihours: number | null
  vacation_millihours: number | null
  care_millihours: number | null
  employee_obstacle_paid_millihours: number | null
  employer_obstacle_millihours: number | null
  maternity_millihours: number | null
  paternity_millihours: number | null
  parental_millihours: number | null
  unpaid_leave_millihours: number | null
  unexcused_millihours: number | null
  compensatory_time_off_millihours: number | null
  holiday_time_off_millihours?: number | null
  approved_at: string
}

export interface PayrollJmhzWorkSummaryApproval {
  source_snapshot_sha256: string
  standard_fund_hours: string
  agreed_fund_hours: string
  weekly_work_hours: string
  worked_hours: string
  unworked_hours_occurred: boolean
  work_obstacles_occurred: boolean
  unworked_total_hours: string | null
  unworked_paid_hours: string | null
  dpn_without_employer_compensation_hours: string | null
  dpn_with_employer_compensation_hours: string | null
  vacation_hours: string | null
  care_hours: string | null
  employee_obstacle_paid_hours: string | null
  employer_obstacle_hours: string | null
  maternity_hours: string | null
  paternity_hours: string | null
  parental_hours: string | null
  unpaid_leave_hours: string | null
  unexcused_hours: string | null
  compensatory_time_off_hours: string | null
  holiday_time_off_hours?: string | null
  confirmation_note?: string
}

/**
 * Stav limitů přesčasové práce podle § 93 zákoníku práce. Minuty, ne millihodiny —
 * shodně se zbytkem docházky.
 */
export interface PayrollOvertimeLimitFinding {
  code: string
  severity: 'warning' | 'info'
  message: string
  actual_minutes: number | null
  limit_minutes: number
  scope_from: string
  scope_to: string
  consent_evidenced: boolean
  /** Ustanovení, o které se nález opírá — zobrazuje se jako štítek u věty. */
  provision: string
  /** Porušený zákaz, ne překročený limit: bez ruční výjimky běh neschválíte. */
  requires_override: boolean
}

export type PayrollOvertimeAveragingBasis = 'statutory' | 'collective_agreement'

export interface PayrollOvertimeLimits {
  evidence_status?: 'manual_review_required'
  manual_summary_periods?: string[]
  employment_id: number
  findings: PayrollOvertimeLimitFinding[]
  weeks: Array<{ week_start: string; week_end: string; minutes: number }>
  ordered_year_minutes: number | null
  ordered_year_limit_minutes: number
  agreed_year_minutes: number | null
  averaging_from: string | null
  averaging_to: string | null
  averaging_weeks: number
  averaging_minutes: number | null
  averaging_limit_minutes: number
  averaging_compensated_minutes: number | null
  averaging_basis: PayrollOvertimeAveragingBasis
  averaging_reference: string | null
  prohibited_minutes: Partial<Record<'juvenile' | 'pregnancy' | 'child_under_one' | 'part_time', number>>
  requires_override: boolean
  consent_evidenced: boolean
  limits_from_ruleset: boolean
}

/** Dohoda o práci přesčas nad nařízený rozsah (§ 93 odst. 3). */
export interface PayrollOvertimeConsent {
  id: number
  employment_id: number
  valid_from: string
  valid_to: string | null
  document_reference: string | null
  note: string | null
  row_version: number
  created_at: string
}

export type PayrollOvertimeProtectionKind = 'pregnancy' | 'child_under_one'

/** Zákaz práce přesčas u chráněné skupiny (§ 240 odst. 3). */
export interface PayrollOvertimeProtection {
  id: number
  employment_id: number
  protection: PayrollOvertimeProtectionKind
  valid_from: string
  valid_to: string | null
  document_reference: string | null
  note: string | null
  row_version: number
  created_at: string
}

/** Náhradní volno za práci přesčas (§ 93 odst. 5). */
export interface PayrollOvertimeCompensation {
  id: number
  employment_id: number
  overtime_date: string
  minutes: number
  granted_on: string | null
  document_reference: string | null
  note: string | null
  row_version: number
  created_at: string
}

/** Vyrovnávací období podle § 93 odst. 4 — firemní údaj, ne konstanta. */
export interface PayrollOvertimeAveragingPeriod {
  id: number
  valid_from: string
  valid_to: string | null
  weeks: number
  basis: PayrollOvertimeAveragingBasis
  collective_agreement_reference: string | null
  note: string | null
  row_version: number
  created_at: string
}

export interface PayrollJuvenileWorkTimeFinding {
  code: 'juvenile_daily_shift_exceeded' | 'juvenile_weekly_hours_exceeded' | 'juvenile_rest_between_shifts_too_short' | 'juvenile_night_work' | 'juvenile_break_missing'
  severity: 'warning'
  message: string
  scope_from: string
  scope_to: string
  actual_minutes: number
  limit_minutes: number
  provision: string
}

export interface PayrollTimeOverviewItem {
  employment: {
    id: number
    employee_id: number
    code: string
    relation_type: PayrollRelationType
    status: string
    start_date: string | null
    actual_start_date?: string | null
    end_date: string | null
    full_name: string
  }
  manual_summary?: PayrollManualTimeSummary | null
  /** Vztah má v měsíci hodinové podmínky; jen pak je souhrn importu vybraným zdrojem hodin. */
  hourly_remuneration_in_period?: boolean
  /** Měsíc z importu jde přepnout na směny s ponechanými importovanými částkami. */
  import_amounts_keepable?: boolean
  /** Měsíc přešel z importu na směny: hodiny původního souhrnu proti hodinám ze směn. */
  import_summary_comparison?: {
    import_worked_duration_units: number
    entries_worked_duration_units: number
    differs: boolean
  } | null
  /** Varování k pracovní době mladistvého nad odpracovanými záznamy. */
  juvenile_work_time?: PayrollJuvenileWorkTimeFinding[]
  calendar: PayrollWorkCalendar | null
  month: PayrollTimeMonthState
  summary: {
    fund_minutes: number
    planned_minutes: number
    work_source?: PayrollTimeWorkSource
    worked_duration_units?: number | null
    actual_minutes: number | null
    difference_minutes: number | null
    category_minutes: Record<PayrollTimeCategory, number> | null
    incomplete: boolean
  }
  jmhz_work_summary: {
    preview: PayrollJmhzWorkSummaryPreview | null
    current_revision: PayrollJmhzWorkSummaryRevision | null
  }
  overtime_limits: PayrollOvertimeLimits | null
  overtime_consents: PayrollOvertimeConsent[]
  overtime_protections: PayrollOvertimeProtection[]
  overtime_compensations: PayrollOvertimeCompensation[]
  /**
   * Porovnání dvou evidencí náhradního volna za měsíc: absence typu
   * `compensatory_time_off` (den čerpání) proti `payroll_overtime_compensations`
   * (den přesčasu). Sjednotit je nejde — mají jiný klíč — ale rozpor mezi nimi
   * nesmí zůstat tichý.
   */
  compensatory_time_off_check: PayrollCompensatoryTimeOffCheck | null
  shifts: PayrollShift[]
  entries: PayrollTimeEntry[]
}

export type PayrollCompensatoryTimeOffFinding =
  | 'absence_without_compensation'
  | 'compensation_without_absence'
  | 'grant_date_unknown'

export interface PayrollCompensatoryTimeOffCheck {
  employment_id: number
  period: string
  status: 'ok' | PayrollCompensatoryTimeOffFinding
  findings: PayrollCompensatoryTimeOffFinding[]
  absence_rows: number
  granted_rows: number
  granted_minutes: number
  ungranted_rows: number
}

/**
 * Hranice mezi historií a prací.
 *
 * `payroll_start_period` je první měsíc, který mzdy počítá MyÚčto; `null`
 * znamená, že firma začátek nastavený nemá a historii nejde poznat.
 * `historical` říká, že zobrazené období celé předchází tomu měsíci, takže ho
 * zpracoval předchozí program. Data se dál vypisují — jen nejde o rozdělanou
 * práci, protože mzdový běh za takové období nejde založit.
 */
export interface PayrollHistoricalPeriodInfo {
  payroll_start_period?: string | null
  historical?: boolean
}

export interface PayrollTimeOverview extends PayrollHistoricalPeriodInfo {
  period: string
  incomplete_only: boolean
  /** Zúžení na jeden vztah, které server SKUTEČNĚ uplatnil (§ zúžení z karty). */
  employment_id: number | null
  items: PayrollTimeOverviewItem[]
  total: number
  /** Otevřené (neschválené) měsíce celého výběru podle filtru, ne jen stránky. */
  open_total?: number
  limit: number
  offset: number
}

/**
 * Jeden měsíc historie docházky jednoho vztahu.
 *
 * `summary` nese TÁŽ čísla, jaká za ten měsíc vrátí `timeMonth` — počítá je na
 * serveru jedna sada metod, takže se dvě obrazovky téže evidence nerozejdou.
 */
export interface PayrollTimeHistoryItem {
  manual_summary?: PayrollManualTimeSummary | null
  hourly_remuneration_in_period?: boolean
  manual_summary_history?: PayrollManualTimeSummaryRevision[]
  manual_summary_history_truncated?: boolean
  manual_summary_history_offset?: number
  period: string
  month: PayrollTimeMonthState
  summary: PayrollTimeOverviewItem['summary']
  shift_count: number
  entry_count: number
}

export interface PayrollTimeHistory extends PayrollHistoricalPeriodInfo {
  employment: {
    id: number
    employee_id: number
    code: string
    relation_type: PayrollRelationType
    status: string
    start_date: string | null
    actual_start_date: string | null
    end_date: string | null
    full_name: string
  }
  items: PayrollTimeHistoryItem[]
  total: number
  limit: number
  offset: number
  /** Rozsah, který server SKUTEČNĚ uplatnil — zadaný výřez ho jen zužuje. */
  range: { from: string, to: string }
}

/** Jedna buňka měsíční mřížky docházky = jeden den jednoho vztahu v jedné kategorii. */
export interface PayrollTimeBatchCell {
  employment_id: number
  category: PayrollTimeCategory
  starts_at: string
  ends_at: string
  timezone: string
  break_minutes: number
  supersedes_id: number | null
  row_version: number
  month_row_version: number
}

/**
 * Jeden zápis docházky z řádkového editoru.
 *
 * Proti buňce mřížky přibývá jen § 117: mřížka edituje výhradně hodinové
 * kategorie (`regular`, `overtime`), takže ztížené prostředí se zadává jen tady.
 */
export interface PayrollTimeEntryPayload extends PayrollTimeBatchCell {
  /**
   * § 117 — počet ztěžujících vlivů PRÁVĚ TOHOTO zápisu. `null` znamená „nic se
   * neliší od obvyklého stavu pracoviště", takže se použije počet ze zásady
   * vztahu (`payroll_employment_surcharge_policies.difficult_environment_factors`).
   * Server hodnotu přijme jen u kategorie `difficult_environment` — násobit
   * noční nebo víkendový příplatek počtem vlivů zákon nedovoluje.
   */
  difficulty_factor_count?: number | null
}

/**
 * Proč se odmítla PRÁVĚ TAHLE buňka. `index` míří do pole `cells` požadavku,
 * takže se chyba dá pověsit na konkrétní políčko, ne na celou tabulku.
 */
export interface PayrollTimeBatchFailure {
  index: number
  employment_id: number | null
  date: string
  category: string
  code:
    | 'validation_failed'
    | 'row_version_conflict'
    | 'payroll_time_locked'
    | 'stale_after_conflict'
  message: string
}

export interface PayrollTimeBatchResult {
  saved: number
  failures: PayrollTimeBatchFailure[]
  /** Přenačtená TÁŽ stránka přehledu — uložení nesmí mřížku poslat na začátek. */
  month: PayrollTimeOverview
}

export interface PayrollTimeImportError {
  row_number: number
  error_code: string
  field_name: string | null
  error_message: string
}

export interface PayrollTimeImportPreview {
  format: 'csv' | 'xlsx'
  supported: boolean
  status: 'preview'
  period: string
  original_name: string
  total_rows: number
  accepted_rows: number
  rejected_rows: number
  duplicate_rows: number
  errors: PayrollTimeImportError[]
}

export interface PayrollDailyPlanRow {
  row_number: number
  code: string
  date: string
  type: 'shift' | 'vacation' | 'employee_obstacle' | 'dpn' | 'ocr' | 'unpaid_leave' | 'holiday'
  starts_at: string | null
  ends_at: string | null
  break_minutes: number
  net_minutes: number | null
  status: 'draft' | 'published' | 'requested' | 'approved' | 'holiday' | 'duplicate'
}

export interface PayrollDailyPlanPreview extends PayrollTimeImportPreview {
  preview_token: string
  rows: PayrollDailyPlanRow[]
}

export type PayrollDailyPlanResult = Pick<PayrollTimeImportPreview, 'total_rows' | 'accepted_rows' | 'rejected_rows' | 'duplicate_rows' | 'errors'> & {
  id: number
  rows?: PayrollDailyPlanRow[]
  replayed?: boolean
}

export interface PayrollDailyPlanPayload {
  kind: 'daily_plan'
  period: string
  format: 'xlsx'
  original_name: string
  content: string
  publish_shifts: boolean
  approve_absences: boolean
  insurance_eligibility_confirmed: boolean
  conflicting_benefit_excluded: boolean
}

export type PayrollComponentKind =
  | 'base_wage'
  | 'hourly_wage'
  | 'task_wage'
  | 'bonus'
  | 'premium'
  | 'commission'
  | 'allowance'
  | 'compensation'
  | 'severance'
  | 'competitive_clause'
  | 'backpay'
  | 'non_cash'
  | 'benefit_meal'
  | 'benefit_vehicle'
  | 'benefit_pension'
  | 'benefit_care'
  | 'benefit_education'
  | 'benefit_recreation'
  | 'benefit_health'
  | 'benefit_accommodation'
  | 'risky_savings'
  | 'travel_reimbursement'
  | 'other'

export type PayrollComponentValueKind = 'monetary' | 'non_monetary'
export type PayrollComponentFrequency = 'regular' | 'one_off'
export type PayrollComponentTaxTreatment = 'included' | 'exempt' | 'withholding_candidate' | 'manual_review'
export type PayrollComponentInclusion = 'included' | 'excluded' | 'manual_review'

/**
 * Koš osvobození plnění podle § 6 odst. 9 ZDP. Limit platí na ÚHRN plnění za dané
 * ustanovení, ne na jednu mzdovou složku. Rozhodné období je roční u písm. d) a m),
 * měsíční u písm. i) a za jednu směnu u písm. b).
 */
export type PayrollBenefitExemptionBasket =
  | 'non_cash_health'
  | 'non_cash_leisure'
  | 'old_age_savings'
  | 'meal_per_shift'
  | 'temporary_accommodation'
  | 'recreation'
  | 'food_service_tips'

/**
 * Čím je nezdanění složky podložené. `not_subject_to_tax` NENÍ osvobození —
 * plnění podle § 6 odst. 7 ZDP předmětem daně vůbec není a na mzdovém listu
 * se mezi osvobozené částky nevykazuje.
 */
export type PayrollExemptionBasis =
  | 'not_subject_to_tax'
  | 'statutory_exempt'
  | 'benefit_basket'
  | 'periodic_benefit_limit'

export interface PayrollMealShiftEntitlement {
  company_minimum_work_minutes?: number
  company_count?: number | null
  conflicting_employment_ids?: number[]
  period_start: string
  basis: 'shift' | 'calendar_day' | 'mixed'
  qualifying_count: number | null
  second_contribution_count: number | null
  count: number | null
  complete: boolean
  missing: string[]
}

export interface PayrollBenefitBasketUsage {
  basket: PayrollBenefitExemptionBasket
  statute: string
  /**
   * Počet směn s nárokem, ze kterých se strop poskládal. `null` u košů, jejichž
   * limit na směnách nestojí — nula by tvrdila, že se nic neodpracovalo.
   */
  shift_entitlements: number | null
  entitlement?: PayrollMealShiftEntitlement | null
  /** `null` = osvobozeno bez číselného limitu (§ 6 odst. 9 písm. d) bod 2 od 2027). */
  limit_minor: number | null
  used_before_minor: number
  used_after_minor: number
  remaining_minor: number | null
  exempt_minor: number
  taxable_minor: number
  limit_exceeded: boolean
  unlimited?: boolean
  allocation?: {
    mode: 'uniform_per_entitlement' | 'no_entitlement'
    entitlement_count: number
    amount_per_entitlement_minor: number
    limit_per_entitlement_minor: number
    exempt_per_entitlement_minor: number
    taxable_per_entitlement_minor: number
  } | null
}

export interface PayrollMinimumWageClassificationRules {
  non_monetary: PayrollComponentInclusion
  codes: Record<string, PayrollComponentInclusion>
  kinds: Partial<Record<PayrollComponentKind, PayrollComponentInclusion>>
  fallback: PayrollComponentInclusion
}

export interface PayrollComponent {
  id: number
  supplier_id: number
  code: string
  name: string
  component_kind: PayrollComponentKind
  value_kind: PayrollComponentValueKind
  frequency_kind: PayrollComponentFrequency
  tax_treatment: PayrollComponentTaxTreatment
  social_participation_treatment: PayrollComponentInclusion
  social_treatment: PayrollComponentInclusion
  health_participation_treatment: PayrollComponentInclusion
  health_treatment: PayrollComponentInclusion
  average_earning_treatment: PayrollComponentInclusion
  minimum_wage_treatment?: PayrollComponentInclusion | null
  minimum_wage_reason?: string | null
  effective_minimum_wage_treatment?: PayrollComponentInclusion
  minimum_wage_treatment_editable?: boolean
  enforcement_treatment: PayrollComponentInclusion
  jmhz_treatment: PayrollComponentInclusion
  statistics_treatment: PayrollComponentInclusion
  accounting_debit_code: string | null
  accounting_credit_code: string | null
  annual_limit_minor: number | null
  exemption_basket: PayrollBenefitExemptionBasket | null
  exemption_basis: PayrollExemptionBasis | null
  valid_from: string
  valid_to: string | null
  is_active: boolean
  row_version: number
  created_at: string
  updated_at: string
}

export type PayrollComponentPayload = Omit<
  PayrollComponent,
  'id' | 'supplier_id' | 'row_version' | 'created_at' | 'updated_at'
  | 'effective_minimum_wage_treatment' | 'minimum_wage_treatment_editable'
>

export interface PayrollRiskySavingsItem {
  id: number
  employment_id: number
  period_start: string
  revision_no: number
  risk_factor: PayrollRiskySavingsRiskFactor
  work_category: 3
  qualifying_shift_eighths: number
  right_claimed_on: string
  employee_informed_on: string | null
  pension_company: string
  institution_account_id: number
  institution_account_masked: string | null
  institution_account_row_version: number | null
  institution_account_hash: string | null
  payment_target_name: string | null
  product_reference: string
  variable_symbol: string | null
  specific_symbol: string | null
  payment_message: string | null
  evidence_reference: string | null
  status: 'draft' | 'approved'
  row_version: number
  full_name: string
  employment_code: string
  contribution_id: number | null
  revision_id: number | null
  assessment_base_minor: number | null
  contribution_minor: number | null
  payment_due_on: string | null
  paid_on: string | null
  contribution_status: 'approved' | 'paid' | null
}

export type PayrollRiskySavingsRiskFactor =
  | 'vibration'
  | 'cold'
  | 'heat'
  | 'dynamic_physical_load'

export interface PayrollRiskySavingsEvidencePayload {
  employment_id: number
  period: string
  source_evidence_id: number | null
  row_version: number | null
  risk_factor: PayrollRiskySavingsRiskFactor
  qualifying_shift_eighths: number
  right_claimed_on: string
  employee_informed_on: string | null
  pension_company: string
  institution_account_id: number
  product_reference: string
  variable_symbol: string | null
  specific_symbol: string | null
  payment_message: string | null
  evidence_reference: string | null
  approve: boolean
}

export interface PayrollComponentJmhzTarget {
  attribute_id: string
  name: string
  xsd_mapping: string
  data_type: string
  monthly_marker: string
  parent_attribute_id: string | null
  ancestor_attribute_ids: string[]
  aggregation_role: 'detail' | 'catch_all_total'
  aggregation_scope: 'employment' | 'employee_summary'
}

export type PayrollVerifiedTriState = 'unverified' | 'no' | 'yes'

export interface PayrollEmploymentJmhzEvidenceOptions {
  package_key: string
  manifest_sha256: string
  external_codebooks: {
    overlay_key: string
    manifest_sha256: string
    snapshot_date: string
    effective_from: string
    verified_through: string
    base_spec_manifest_sha256: string
  }
  activity_codes: Array<{
    code: string
    label: string
    relationship_detail_mode: 'forbidden' | 'select' | 'fixed_none'
  }>
  relationship_detail_codes: Array<{ code: string; label: string }>
  apz_instruments: Array<{ code: string; label: string }>
  countries: Array<{ code: string; label: string }>
  tax_identifier_types: Array<{ code: string; label: string }>
  education_levels: Array<{ code: string; label: string }>
  work_mode_codes: Array<{ code: string; label: string }>
  /** Čtyřmístné kódy NKPZ — postavení v zaměstnání (REGZEC 10249). */
  employment_status_codes?: Array<{ code: string; label: string }>
  employment_status_revision?: { effective_from: string; options: Array<{ code: string; label: string }> }
  workplace_progress_codes: Array<{ code: string; label: string }>
  pension_type_codes: Array<{ code: string; label: string }>
  proof_identity_type_codes: Array<{ code: string; label: string }>
  health_restriction_type_codes: Array<{ code: string; label: string }>
  foreign_worker_free_access_reason_codes: Array<{ code: string; label: string }>
  foreign_worker_permit_type_codes: Array<{ code: string; label: string }>
  labour_office_codes: Array<{ code: string; label: string }>
  /** Hodnoty EDV 1.5.0.3, které ČSSZ přijme jen pro události od 1. 1. 2027. */
  from_2027?: {
    employment_types: Array<{ code: string; label: string }>
    free_access_reason_codes: Array<{ code: string; label: string }>
    service_termination_reasons: Array<{ code: string; label: string; employment_types: string[] }>
    /** Čtyřmístné kódy NKPZ podle EDV s názvy účinné revize ČSÚ. */
    employment_status_codes?: Array<{ code: string; label: string }>
  }
}

export interface PayrollJmhzMunicipalityOption {
  code: string
  label: string
}

/** Položka klasifikace zaměstnání CZ-ISCO tak, jak ji vrací našeptávač. */
export interface PayrollCzIscoOption {
  code: string
  label: string
  /** 4 = podskupina, 5 = kategorie. Jiné úrovně endpoint nenabízí. */
  level: number
  parent_code: string | null
  parent_label: string | null
}

/** Provenience připnutého číselníku ČSÚ — do UI jde jako popisek pod polem. */
export interface PayrollCzIscoCodebookInfo {
  package_key: string
  manifest_sha256: string
  classification_version: string
  effective_from: string
  legal_basis: string
  licence: string
  licence_url: string
  source_url: string
  entry_count: number
}

export interface PayrollCzIscoSearchResult {
  items: PayrollCzIscoOption[]
  codebook: PayrollCzIscoCodebookInfo
}

export interface PayrollComponentJmhzMapping {
  id: number
  component_definition_id: number
  package_key: string
  spec_manifest_sha256: string
  target_attribute_id: string
  target_attribute_name: string
  target_xsd_mapping: string
  is_active: boolean
  disabled_at: string | null
  row_version: number
  parent_attribute_id: string | null
  ancestor_attribute_ids: string[]
  aggregation_role: 'detail' | 'catch_all_total' | null
  aggregation_scope: 'employment' | 'employee_summary' | null
  topology_hash: string | null
  is_current_package: boolean
}

export type PayrollComponentJmhzMappingStatus =
  | 'configured'
  | 'missing'
  | 'outside_breakdown'
  | 'excluded'
  | 'manual_review'

export interface PayrollComponentJmhzMappingState {
  component_id: number
  jmhz_treatment: PayrollComponentInclusion
  status: PayrollComponentJmhzMappingStatus
  mapping: PayrollComponentJmhzMapping | null
  /** Neblokující upozornění: zařazení odměny do 10331 z dřívějšího výchozího pravidla čeká na ověření. */
  review_hint?: 'bonus_regularity_unverified' | null
}

export type PayrollRecurringCalculationKind =
  | 'fixed_amount'
  | 'employment_gross_basis_points'
  | 'manual_review'

export type PayrollRecurringAllocationRule =
  | 'full_month'
  | 'calendar_days'
  | 'working_days'
  | 'hours'
  | 'manual_review'

export interface PayrollRecurringComponent {
  id: number
  supplier_id: number
  employee_id: number
  employment_id: number
  employment_code: string
  employee_name: string
  component_id: number
  component_code: string
  component_name: string
  calculation_kind: PayrollRecurringCalculationKind
  amount_minor: number | null
  rate_basis_points: number | null
  valid_from: string
  valid_to: string | null
  allocation_rule: PayrollRecurringAllocationRule
  maximum_amount_minor: number | null
  note: string | null
  is_active: boolean
  row_version: number
  created_by: number | null
  updated_by: number | null
  created_at: string
  updated_at: string
}

export interface PayrollRecurringComponentPayload {
  employment_id: number
  component_id: number
  calculation_kind: PayrollRecurringCalculationKind
  amount_minor: number | null
  rate_basis_points: number | null
  valid_from: string
  valid_to: string | null
  allocation_rule: PayrollRecurringAllocationRule
  maximum_amount_minor: number | null
  note: string | null
  is_active: boolean
}

// `travel` vzniká materializací schváleného vyúčtování pracovní cesty
// (BusinessTripMaterializer, migrace 1308) — do vstupů se dostane bez zásahu
// uživatele, takže ho klient musí znát i popsat.
export type PayrollInputSourceKind = 'manual' | 'recurring' | 'time' | 'absence' | 'import' | 'correction' | 'travel'
export type PayrollInputStatus = 'draft' | 'approved' | 'locked' | 'cancelled'

export interface PayrollInput {
  id: number
  supplier_id: number
  employee_id: number
  employee_name: string
  employment_id: number
  employment_code: string
  relation_type: PayrollRelationType
  component_id: number
  component_code: string
  component_name: string
  component_kind: PayrollComponentKind
  value_kind: PayrollComponentValueKind
  period_start: string
  source_period_start: string | null
  amount_minor: number
  quantity_milliunits: number | null
  source_kind: PayrollInputSourceKind
  external_id: string | null
  import_id: number | null
  recurring_component_id?: number | null
  status: PayrollInputStatus
  component_snapshot_json: string | null
  /** Zmrazený koš osvobození § 6 odst. 9 ZDP — vyplní se až schválením vstupu. */
  benefit_basket?: string | null
  benefit_exempt_minor?: number | null
  benefit_taxable_minor?: number | null
  row_version: number
  created_by: number | null
  approved_by: number | null
  approved_at: string | null
  created_at: string
  updated_at: string
}

export interface PayrollInputPayload {
  employee_id: number
  employment_id: number
  component_id: number
  period: string
  source_period: string | null
  amount_minor: number
  quantity_milliunits: number | null
  source_kind: PayrollInputSourceKind
  external_id: string | null
}

export interface PayrollQuickInputRef {
  id: number
  amount_minor: number
  quantity_milliunits: number | null
  source_kind: PayrollInputSourceKind
  status: PayrollInputStatus
  row_version: number
  source_snapshot: Record<string, unknown> | null
}

/** Všech pět zákonných příplatků § 114 až § 118 ZP. */
export type PayrollSurchargeKind = 'overtime' | 'holiday' | 'night' | 'weekend'
  | 'difficult_environment'

export type PayrollSurchargeCompensationMode =
  | 'surcharge'
  | 'compensatory_time_off'
  | 'included_in_wage'

/**
 * Pevná částka příplatku za hodinu v haléřích (migrace 1845).
 *
 * Vedle sazby v procentech, ne místo ní: u každého druhu se sjednává buď jedno,
 * nebo druhé. `null` u obou znamená zákonné minimum.
 */
interface PayrollSurchargeFixedHourlyFields {
  overtime_fixed_hourly_minor: number | null
  holiday_fixed_hourly_minor: number | null
  night_fixed_hourly_minor: number | null
  weekend_fixed_hourly_minor: number | null
  difficult_environment_fixed_hourly_minor: number | null
}

export interface PayrollMinimumWagePolicy {
  assessment: 'hourly' | 'monthly'
  agreement_reference: string | null
  statutory_weekly_minutes: number | null
  statutory_weekly_reference: string | null
  advance_proof: {
    reference: string
    decided_on: string
    valid_from: string
    valid_to: string | null
  } | null
}

export interface PayrollHourlyPolicyTerms {
  minimum_wage?: PayrollMinimumWagePolicy | null
  included_overtime: {
    agreement_kind: 'contract'
    agreement_reference: string
    scope_kind: 'annual_hours' | 'manager_statutory'
    calendar_year: number
    annual_limit_duration_units: number
    manager_proof_reference: string | null
    opening_used_duration_units: number
    opening_as_of: string
    opening_reference: string
  } | null
  included_agreement_premiums: Array<{
    kind: 'night' | 'weekend' | 'difficult_environment'
    date_from: string
    date_to: string
    scope_duration_units: number
    included_hourly_minor: number
    agreement_reference: string
    opening_used_duration_units: number
    opening_reference: string
    opening_as_of: string
  }>
}

/** Jedna verze sjednané zásady příplatků na pracovním vztahu (migrace 1624). */
export interface PayrollEmploymentSurchargePolicy
  extends Record<string, unknown>, PayrollSurchargeFixedHourlyFields {
  id: number
  employment_id: number
  valid_from: string
  valid_to: string | null
  overtime_mode: PayrollSurchargeCompensationMode
  holiday_mode: Exclude<PayrollSurchargeCompensationMode, 'included_in_wage'>
  difficult_environment_factors: number | null
  overtime_rate_bp: number | null
  holiday_rate_bp: number | null
  night_rate_bp: number | null
  weekend_rate_bp: number | null
  difficult_environment_rate_bp: number | null
  /** Sjednaná sazba odměny za pracovní pohotovost § 140 ZP (migrace 1926); null = zákonné minimum. */
  standby_rate_bp?: number | null
  hourly_terms?: PayrollHourlyPolicyTerms | null
  agreement_reference: string | null
  note: string | null
  row_version: number
}

export interface PayrollEmploymentSurchargePolicyPayload
  extends Record<string, unknown>, PayrollSurchargeFixedHourlyFields {
  valid_from: string
  overtime_mode: PayrollSurchargeCompensationMode
  holiday_mode: Exclude<PayrollSurchargeCompensationMode, 'included_in_wage'>
  difficult_environment_factors: number | null
  overtime_rate_bp: number | null
  holiday_rate_bp: number | null
  night_rate_bp: number | null
  weekend_rate_bp: number | null
  difficult_environment_rate_bp: number | null
  standby_rate_bp?: number | null
  hourly_terms?: PayrollHourlyPolicyTerms | null
  agreement_reference: string | null
  note: string | null
}

/**
 * Oprava OTEVŘENÉ verze zásady.
 *
 * `valid_from` tu chybí schválně: server ho z opravy ignoruje. Začátek
 * nepoužité verze se posouvá vlastní operací
 * (`moveEmploymentSurchargePolicyStart`), která posune i hranici předchozí verze.
 */
export interface PayrollEmploymentSurchargePolicyUpdatePayload
  extends Record<string, unknown>, PayrollSurchargeFixedHourlyFields {
  overtime_mode: PayrollSurchargeCompensationMode
  holiday_mode: Exclude<PayrollSurchargeCompensationMode, 'included_in_wage'>
  difficult_environment_factors: number | null
  overtime_rate_bp: number | null
  holiday_rate_bp: number | null
  night_rate_bp: number | null
  weekend_rate_bp: number | null
  difficult_environment_rate_bp: number | null
  standby_rate_bp?: number | null
  hourly_terms?: PayrollHourlyPolicyTerms | null
  agreement_reference: string | null
  note: string | null
  row_version: number
}

/** Ukončení platnosti otevřené verze; zásada se nemaže, jen se uzavře. */
export interface PayrollEmploymentSurchargePolicyClosePayload extends Record<string, unknown> {
  valid_to: string
  row_version: number
}

/** Co o druhu příplatku říká ZÁKON — proti tomu se sjednané odchylky měří. */
export interface PayrollSurchargeKindInfo {
  kind: PayrollSurchargeKind
  section: string
  label: string
  component_code: string
  basis: 'average_earning' | 'minimum_wage_hourly'
  statutory_rate_basis_points: number
  /** Jen § 116 a § 118 dovolují sjednat NIŽŠÍ sazbu, než je zákonné minimum. */
  allows_lower_agreed_rate: boolean
  allows_compensatory_time_off: boolean
  allows_quick_manual_entry: boolean
}

export interface PayrollEmploymentSurchargePolicies {
  policies: PayrollEmploymentSurchargePolicy[]
  statutory_default: {
    overtime_mode: PayrollSurchargeCompensationMode
    holiday_mode: PayrollSurchargeCompensationMode
    difficult_environment_factors: number | null
  }
  kinds: PayrollSurchargeKindInfo[]
  /** Odměna za pracovní pohotovost § 140 ZP — zákonné minimum ze sady pravidel. */
  standby?: {
    section: string
    component_code: string
    statutory_rate_basis_points: number
  }
  ruleset_id: string
}

/** Druhy zákonných příplatků, které jde zadat ručně v rychlém měsíčním vstupu. */
export type PayrollQuickSurchargeKind =
  | 'night'
  | 'weekend'
  | 'holiday'
  | 'difficult_environment'

/**
 * Stav jednoho druhu příplatku u jednoho pracovního vztahu a měsíce.
 *
 * `entry_available` je jediná pravda o tom, jestli pole jde vyplnit; prohlížeč
 * ji NEODVOZUJE. Podmínky jsou zákonné (§ 115 bez sjednané zásady, § 117 bez
 * počtu vlivů, chybějící průměrný výdělek) a musí je posoudit server — jinak by
 * se dvě obrazovky téže firmy mohly rozejít.
 */
export interface PayrollQuickSurchargeState {
  kind: PayrollQuickSurchargeKind
  label: string
  section: string
  component_code: string
  basis: 'average_earning' | 'minimum_wage_hourly'
  basis_hourly_minor: number | null
  /** Vždy AKTUÁLNĚ schválený průměr, ne ten zmrazený u přesčasu. */
  average_hourly_minor: number | null
  average_snapshot_id: number | null
  average_snapshot_version: number | null
  rate_basis_points: number | null
  rate_is_agreed: boolean
  /**
   * Sjednaná pevná částka za hodinu v haléřích (migrace 1845). Je-li vyplněná,
   * počítá se z ní, ne ze sazby — `rate_basis_points` pak drží jen zákonné
   * minimum, proti kterému se částka poměřuje.
   */
  agreed_fixed_hourly_minor: number | null
  requires_factors: boolean
  default_factors: number | null
  hours_milli: number | null
  factors: number | null
  amount_minor: number
  managed_amount_minor: number
  row_version: number | null
  status: PayrollInputStatus | null
  managed_elsewhere: boolean
  /** Nárok za tenhle měsíc už drží docházka — ručně ho zadat nelze. */
  from_attendance: boolean
  conflict: boolean
  available: boolean
  entry_available: boolean
  /** Podklad chybí, ale vlastní uložený řádek jde aspoň vymazat. */
  clear_only: boolean
  unavailable_reason: string | null
}

/**
 * Titul, kterým je nahrazena doba vyňatá ze základní měsíční mzdy: dovolená
 * (§ 222 ZP), náhrada při DPN od zaměstnavatele (§ 192 ZP), dávka nemocenského
 * pojištění, jiná placená překážka (§ 199 a § 208 ZP) a neplacená doba.
 */
export type PayrollWageReplacementTitle = 'vacation' | 'sickness_compensation'
  | 'state_benefit' | 'paid_obstacle' | 'unpaid' | 'holiday_time_off'

/** Odkud hodnota v buňce sloupce mzdové složky přišla. */
export type PayrollQuickComponentSource = 'import' | 'recurring' | 'manual' | 'attendance' | 'surcharge'

/**
 * Co s buňkou jde udělat — rozhoduje server:
 * `manual` vlastní zadání, `import` hodnota z importu (úprava = ruční přepis),
 * `override` ruční přepis importu, `managed` jen ke čtení.
 */
export type PayrollQuickComponentMode = 'manual' | 'import' | 'override' | 'managed'

export interface PayrollQuickComponentCell {
  amount_minor: number
  quantity_milliunits: number | null
  status: PayrollInputStatus | null
  source: PayrollQuickComponentSource
  mode: PayrollQuickComponentMode
  input_id: number | null
  component_id: number | null
  row_version: number | null
  external_id: string | null
  /** Importní hodnota, kterou ruční přepis nahradil (zůstává jako doklad dávky). */
  override_of: {
    input_id: number
    amount_minor: number
    quantity_milliunits: number | null
    external_id: string | null
  } | null
  input_count: number
  has_recurring: boolean
  entry_available: boolean
}

/** Sloupec mzdové složky, který rychlý vstup umí ukázat. */
export interface PayrollQuickComponentColumn {
  code: string
  name: string
  kind: string
  unit: 'money'
  /** Jde složku v rychlém vstupu nově zadat? Jinak je sloupec jen pro přehled. */
  editable_in_quick: boolean
  /** Počet vztahů s hodnotou za celé (zúžené) období, ne za stránku. */
  rows_with_value: number
  counts_in_gross: boolean
}

/** Součtový řádek za celé (zúžené) období. */
export interface PayrollQuickInputTotals {
  rows: number
  base_amount_minor: number
  overtime_amount_minor: number
  bonus_amount_minor: number
  surcharge_amount_minor: number
  other_amount_minor: number
  excluded_from_gross_amount_minor: number
  gross_preview_minor: number
  surcharges: Partial<Record<PayrollQuickSurchargeKind, number>>
  components: Record<string, {
    amount_minor: number
    quantity_milliunits: number | null
    rows_with_value: number
  }>
}

export interface PayrollQuickInputProration {
  fund_minutes: number
  replaced_minutes: number
  /** Titul náhrady → minuty. Titul bez minut se nevrací. */
  replaced_minutes_by_title: Partial<Record<PayrollWageReplacementTitle, number>>
  amount_minor: number
}

export type PayrollQuickClosedRunStatus = 'approved' | 'posted' | 'payment_ready' | 'paid' | 'closed'

export interface PayrollQuickClosedRun {
  run_id: number
  status: PayrollQuickClosedRunStatus
  period: string
}

export interface PayrollManualTimeSegment {
  date_from: string
  date_to: string
  worked_duration_units: number
  overtime_duration_units: number | null
  worked_days: number | null
}

export interface PayrollManualTimeSummary {
  id: number
  time_month_revision_no: number
  content_sha256: string
  /** `null` = první zadání bez vlastního důvodu (server drží interní výchozí text). */
  reason: string | null
  segments: PayrollManualTimeSegment[]
}

export interface PayrollWorkedTime {
  hourly_rate_minor?: number | null
  available_sources?: Array<Exclude<PayrollTimeWorkSource, 'manual_summary'>>
  month: (Pick<PayrollTimeMonthState, 'id' | 'status' | 'revision_no' | 'row_version'> & { work_source: PayrollTimeWorkSource }) | null
  manual_summary: PayrollManualTimeSummary | null
  suggested_segments: Array<{ date_from: string; date_to: string }>
  import_suggestion?: Pick<PayrollManualTimeSegment, 'worked_duration_units' | 'overtime_duration_units' | 'worked_days'> & {
    content_sha256: string
    ordinary_month_candidate?: boolean
  } | null
  worked_duration_units: number | null
  overtime_duration_units: number | null
  worked_days: number | null
  jmhz_confirmed: boolean
  /** Měsíc z importu jde přepnout na směny s ponechanými importovanými částkami. */
  import_amounts_keepable?: boolean
  /** Publikované směny měsíce z importu, které jde převzít jako odpracovaný čas. */
  published_shift_count?: number
}

export interface PayrollManualTimeSummaryRevision extends PayrollManualTimeSummary {
  created_by: number | null
  created_by_name: string | null
  created_at: string
}

export interface PayrollManualTimeSummaryPayload {
  employment_id: number
  row_version: number
  /** Při prvním zadání bez náhrady jiného zdroje volitelný; server doplní výchozí důvod. */
  reason: string | null
  replace_source: boolean
  import_source_sha256?: string
  segments: PayrollManualTimeSegment[]
}

export interface PayrollHourlyPremiumSegment {
  date_from: string
  date_to: string
  night_duration_units: number | null
  weekend_duration_units: number | null
  holiday_work_duration_units: number | null
  holiday_work_days: Array<{ date: string; duration_units: number }>
  overtime_work_days: Array<{ date: string; duration_units: number }>
  difficult_exposures: Array<{ duration_units: number; factors: number }> | null
}

/** null = skupina se nepotvrzuje ručně, server ji posuzuje automaticky při každém výpočtu. */
export interface PayrollHourlyHolidayEvidence {
  nonworked_holidays: Array<{ date: string; duration_units: number }> | null
  holiday_time_off_grants: Array<{ entitlement_id: number; entitlement_revision: number; granted_on: string; duration_units: number; absence_id: number }> | null
  overtime_time_off_allocations: Array<{ work_date: string; granted_on: string; duration_units: number; absence_id: number; reference: string }> | null
}

export interface PayrollHourlyEvidence extends PayrollHourlyHolidayEvidence {
  id: number
  revision_no: number
  reason: string
  work_source_hash?: string
  premium_segments: PayrollHourlyPremiumSegment[]
}

export type PayrollHourlyAutomaticKey = 'nonworked_holidays' | 'holiday_time_off_grants' | 'overtime_time_off_allocations'

export interface PayrollHourlyEvidenceResponse {
  work_source: PayrollTimeWorkSource | 'settlement_only'
  options: {
    nonworked_holidays: Array<{ date: string; available_duration_units: number; valid?: boolean; reason?: string }>
    holiday_time_off_entitlements: Array<{ entitlement_id: number; entitlement_revision: number; work_date: string | null; due_on: string | null; available_duration_units: number; valid?: boolean; reason?: string }>
    overtime_time_off_entitlements?: Array<{ work_date: string; due_on?: string; available_duration_units: number; valid?: boolean; reason?: string }>
    time_off_absences: Array<{ absence_id: number; date: string; available_duration_units: number; kind: 'holiday' | 'overtime'; valid?: boolean; reason?: string }>
  }
  can_write: boolean
  period: string
  employment_id: number
  row_version: number
  work_source_hash: string
  segments_suggested: Array<{ date_from: string; date_to: string; overtime_duration_units: number | null; overtime_mode: PayrollSurchargeCompensationMode }>
  evidence: PayrollHourlyEvidence | null
  /** Části, u nichž nárok v měsíci objektivně nevzniká; server je posoudí jako výslovnou nulu. */
  automatic_assessment?: Partial<Record<PayrollHourlyAutomaticKey, string>> | []
  history: Array<{ id: number; revision_no: number; reason: string | null; created_by_name: string | null; created_at: string }>
  history_offset: number
  history_has_more: boolean
}

export interface PayrollMinimumWageFraction {
  raw_numerator_minor: number
  raw_denominator: number
  analytical_minor: number
}

export interface PayrollMinimumWagePreview {
  complete: boolean
  claim: { ready: boolean; duration_units: number | null; payable_minor: number | null; [key: string]: unknown }
  blockers: Array<{ code: string; message: string; context: unknown }>
  evidence_hash: string
  assessment_evidence: {
    assessment: 'hourly' | 'monthly'
    threshold: PayrollMinimumWageFraction | null
    eligible: PayrollMinimumWageFraction | null
    ordinary_payable_minor: number | null
    company_rounding: PayrollWageRounding
    statutory_floor_rounding: 'ceil'
    policy_payable_minor: number | null
    excluded: Array<{
      component_id?: number
      component_version?: number
      component_code?: string
      input_ids?: number[]
      premium_kind?: string
      reason: string
      analytical_minor?: number | null
      [key: string]: unknown
    }>
    parts: Array<{
      term_id: number
      date_from: string
      date_to: string
      regular_worked_duration_units: number
      stated_weekly_minutes: number | null
      minimum_base40_minor: number | null
      minimum_hourly_minor: number | null
      analytical_minor: number
      [key: string]: unknown
    }>
  }
}

export interface PayrollHourlyWagePreview {
  minimum_wage?: PayrollMinimumWagePreview | null
  settlement_only?: boolean
  complete: boolean
  blockers: Array<{ code: string; message: string; context: Record<string, unknown> }>
  rounding: PayrollWageRounding
  evidence_hash: string
  payable_total_minor: number | null
  included_allocations: Array<{
    kind: string
    purpose: string
    ready: boolean
    date_from: string
    date_to: string
    duration_units: number
    premium_kind?: string
  }>
  entitlements: Array<{
    kind: string
    purpose: string
    ready: boolean
    work_date: string
    duration_units: number
    due_on?: string
    granted_on?: string
    entitlement_id?: number
    entitlement_revision?: number
    absence_id?: number
  }>
  claims: Array<{
    ready: boolean
    worked_duration_units: number
    purpose: string
    component_code: string
    duration_units: number | null
    raw_numerator_minor: number | null
    raw_denominator: number | null
    analytical_minor: number | null
    payable_minor: number | null
    rounding: PayrollWageRounding
    segments: Array<{
      term_id?: number
      term_row_version?: number | null
      policy_version_id?: number
      policy_revision_no?: number
      date_from?: string
      date_to?: string
      date?: string
      granted_on?: string
      duration_units?: number
      regular_worked_duration_units?: number
      minimum_hourly_minor?: number | null
      hourly_rate_minor?: number | null
      monthly_gross_minor?: number | null
      /** Doba noci nebo víkendu odvozená automaticky ze směn (bez překryvného záznamu). */
      derived_from_shifts?: boolean
      raw_numerator_minor?: number
      raw_denominator?: number
      raw_fraction?: Record<string, unknown>
      [key: string]: unknown
    }>
  }>
}

export type PayrollQuickHoursStatus = 'missing' | 'review' | 'approved' | 'closed'
export type PayrollQuickHoursFilter = 'all' | 'hourly' | 'imported' | PayrollQuickHoursStatus
export type PayrollQuickInputSortKey = 'last_name' | 'code' | 'start_date'
export interface PayrollQuickInputSort { key: PayrollQuickInputSortKey; dir: 'asc' | 'desc' }

export interface PayrollImportedHoursPreview {
  token: string
  needs_terms: boolean
  month_approved: boolean
  effective_from: string
  date_to: string
  relation_type: 'dpp' | 'dpc'
  worked_duration_units: number
  worked_days: number | null
  overtime_known: boolean
  imported_wage_minor: number | null
  hourly_rate_minor: number | null
  suggested_rate_minor: number | null
  basis: string | null
}

export interface PayrollImportedHoursPayload {
  token: string
  confirm_ordinary_month: true
  hourly_rate_minor?: number
  basis?: string
  worked_duration_units: number
  worked_days: number | null
}

export interface PayrollQuickInputRow {
  hours_status?: PayrollQuickHoursStatus | null
  imported_hours_conversion?: boolean
  imported_hours_status?: 'open' | 'approved' | null
  hourly_wage_preview?: PayrollHourlyWagePreview | null
  /** Hodinová mzda už je ve vstupech (zamčené podklady běhu); náhled ji nepřičítá. */
  hourly_claims_in_inputs?: boolean
  worked_time?: PayrollWorkedTime | null
  hourly_remuneration_in_period?: boolean
  employee_id: number
  employment_id: number
  employment_row_version: number
  full_name: string
  birth_number_masked: string | null
  employment_code: string
  relation_type: PayrollRelationType
  effective_status: PayrollEmploymentStatus
  suspended_in_month: boolean
  /** Lehký příznak pro přehled; úplné absence se vracejí jen kartám stránky. */
  away_in_month?: boolean
  /**
   * Běh, ve kterém je mzda vztahu za měsíc uzavřená (schválený a dál).
   * Řádek je pak jen ke čtení; karty přehledu klíč neposílají.
   */
  closed_run?: PayrollQuickClosedRun | null
  base_amount_minor: number
  base_managed_elsewhere: boolean
  /** Pravidelné složky vztahu, ze kterých za měsíc ještě nevznikl vstup. */
  recurring_pending_count?: number
  base_conflict: boolean
  partial_month: boolean
  base_requires_entry: boolean
  /**
   * Doklad ke krácení měsíční mzdy za absence (§ 109 odst. 1 ZP): fond měsíce
   * podle individuálního rozvrhu a minuty nahrazené jiným titulem. `null`
   * znamená, že vztah v měsíci žádnou absenci nemá.
   */
  base_proration?: PayrollQuickInputProration | null
  /** Vyplněné jen tehdy, když krácení nešlo spočítat a základ musí zadat účetní. */
  base_proration_unsupported_reason?: string | null
  overtime_mode: 'hours' | 'amount'
  overtime_hours_milli: number | null
  overtime_amount_minor: number
  /**
   * Rozpad § 114 odst. 1 na dosaženou mzdu a příplatek. Ve formuláři je pole
   * jedno, ale mzdový list musí doložit, který zákonný nárok byl uspokojen
   * (§ 142 odst. 5 ZP), takže se obě poloviny zobrazují zvlášť. U náhradního
   * volna je příplatek 0 a dosažená mzda se platí.
   */
  overtime_wage_minor?: number | null
  overtime_premium_minor?: number | null
  agreed_monthly_gross_minor?: number | null
  /** Fond a sazba příplatku pro náhled ještě neuloženého přesčasu; `null` = nelze spočítat. */
  overtime_preview?: { fund_minutes: number; premium_hourly_minor: number; rounding: string } | null
  overtime_row_version?: number | null
  overtime_hourly_rate_minor: number | null
  overtime_average_snapshot_id: number | null
  overtime_average_snapshot_version: number | null
  overtime_hours_available: boolean
  overtime_hours_relation_supported: boolean
  overtime_managed_elsewhere: boolean
  overtime_conflict: boolean
  bonus_amount_minor: number
  bonus_managed_elsewhere: boolean
  bonus_conflict: boolean
  /** Zákonné příplatky § 115 až § 118 po druzích. Přesčas má vlastní pole. */
  surcharges: Record<PayrollQuickSurchargeKind, PayrollQuickSurchargeState>
  surcharge_amount_minor: number
  other_amount_minor: number
  non_monetary_amount_minor: number
  excluded_from_gross_amount_minor: number
  gross_preview_minor: number
  /**
   * Rozpad po mzdových složkách mimo pevná pole, klíč = kód. Je to pohled na
   * částky, které už jsou v polích a v `other_amount_minor` — nesčítat znovu.
   */
  components?: Record<string, PayrollQuickComponentCell>
  inputs: {
    base: PayrollQuickInputRef | null
    overtime: PayrollQuickInputRef | null
    overtime_wage?: PayrollQuickInputRef | null
    overtime_premium?: PayrollQuickInputRef | null
    bonus: PayrollQuickInputRef | null
  }
  blockers: string[]
}

export interface PayrollQuickInputMonth extends PayrollHistoricalPeriodInfo {
  period: string
  items: PayrollQuickInputRow[]
  /** Počet vztahů v měsíci; `items` je jen aktuální stránka. */
  total: number
  hours_counts?: Record<'hourly' | PayrollQuickHoursStatus, number>
  imported_hours_count?: number
  columns?: PayrollQuickComponentColumn[]
  totals?: PayrollQuickInputTotals
  /** Pravidelné složky účinné v měsíci, ze kterých ještě nevznikl vstup (celý měsíc). */
  recurring_pending?: { employments: number; assignments: number }
  /** Základní mzdy jen předvyplněné ze sjednaných podmínek, bez vstupu (celý měsíc). */
  unsaved_suggestions?: { employments: number; amount_minor: number }
}

export type PayrollEmployeeCardStatusFilter = 'active' | 'away' | 'attention' | 'all'

export interface PayrollEmployeeCardAbsence {
  id: number
  employment_id: number
  absence_type: string
  date_from: string
  date_to: string
  status: 'requested' | 'approved'
}

export interface PayrollEmployeeCardRow extends PayrollQuickInputRow {
  absences: PayrollEmployeeCardAbsence[]
}

export interface PayrollEmployeeCardMonth extends PayrollHistoricalPeriodInfo {
  period: string
  items: PayrollEmployeeCardRow[]
  /** Počet vztahů odpovídajících serverovému filtru. */
  total: number
  /** Všechny osoby firmy, včetně těch bez účinného vztahu v měsíci. */
  company_headcount: number
  /** Souhrn celého měsíce, nikoli jen zobrazené stránky nebo filtru. */
  summary: {
    people: number
    gross_preview_minor: number
    away: number
    attention: number
  }
}

/**
 * Co se z dávky neuložilo a proč — pole po poli.
 *
 * Jeden vadný řádek nesmí shodit uložení celé stránky, takže server ukládá,
 * co jde, a zbytek vrací sem. `field` míří na konkrétní políčko formuláře;
 * `row` znamená, že selhal celý řádek (typicky konflikt verze vztahu).
 */
export interface PayrollQuickInputFailure {
  employment_id: number
  /** `surcharge_<druh>` míří na pole konkrétního zákonného příplatku. */
  field: 'row' | 'base' | 'overtime' | 'bonus' | `surcharge_${PayrollQuickSurchargeKind}`
    | `component:${string}`
  code: string
  message: string
  current_row_version: number | null
}

export interface PayrollQuickInputSaveResult {
  month: PayrollQuickInputMonth
  failures: PayrollQuickInputFailure[]
}

export interface PayrollInputBatchFailure {
  id: number
  code: string
  message: string
}

/**
 * Průběh hromadné akce podle filtru. Na velkém měsíci server vrátí
 * `complete = false` a kurzor `next_after_id`, od kterého se pokračuje.
 */
interface PayrollInputBatchProgress {
  skipped: PayrollInputBatchFailure[]
  failed: PayrollInputBatchFailure[]
  remaining: number
  complete: boolean
  next_after_id: number
}

/** Výsledek hromadného schválení mzdových vstupů. */
export interface PayrollInputApproveBatchResult extends PayrollInputBatchProgress {
  approved: number[]
}

export interface PayrollInputCancelBatchResult extends PayrollInputBatchProgress {
  cancelled: number[]
}

export interface PayrollInputWholeCrownsResult {
  preview_hash: string
  rounded: Array<{ id: number, employee_name: string, component_name: string, from_minor: number, to_minor: number }>
  skipped: Array<{ id: number, employee_name: string, component_name: string, amount_minor: number, reason: string }>
}

export interface PayrollInputBatchPayload {
  ids?: number[]
  period?: string
  employment_id?: number
  /** Tytéž klíče jako parametry výpisu (`q`, `status`, `component_id`, …). */
  filter?: Record<string, string | number>
  after_id?: number
}

/** Souhrn za CELÝ filtr, ne za zobrazenou stránku. */
export interface PayrollInputsSummary {
  total: number
  draft_total: number
  amount_total_minor: number
  draft_amount_total_minor: number
}

/** Podle čeho server seskupuje výpis vstupů (`group_by`). */
export type PayrollInputGroupBy = 'employee' | 'component' | 'period'

export interface PayrollInputGroup {
  key: number
  label: string
  secondary: string | null
  count: number
  draft_count: number
  amount_minor: number
}

export interface PayrollInputFacets {
  components: Array<{ id: number, code: string, name: string, count: number }>
  imports: Array<{ id: number, source_name: string, created_at: string, count: number }>
}

export interface PayrollInputsPage extends PayrollHistoricalPeriodInfo {
  items: PayrollInput[]
  total: number
  summary: PayrollInputsSummary | null
  groups: PayrollInputGroup[] | null
  group_total: number | null
  facets: PayrollInputFacets | null
}

export interface PayrollQuickInputSavePayload {
  period: string
  rows: Array<{
    employment_id: number
    employment_row_version: number
    /** null = pole zůstalo prázdné; 0 = uživatel zadal nulový základ. */
    base_amount_minor: number | null
    overtime_mode: 'hours' | 'amount'
    overtime_hours_milli: number | null
    overtime_amount_minor: number | null
    overtime_average_snapshot_id: number | null
    overtime_average_snapshot_version: number | null
    bonus_amount_minor: number
    /**
     * Druh, který v požadavku NENÍ, se nemění. Vyprázdnění se posílá výslovným
     * `hours_milli: null` — jinak by klient se schovanou sekcí každým uložením
     * zrušil, co zadal někdo jiný.
     */
    surcharges?: Partial<Record<PayrollQuickSurchargeKind, {
      hours_milli: number | null
      factors?: number | null
    }>>
    /**
     * Buňky sloupců mzdových složek, na které uživatel sáhl. Složka, která tu
     * není, se nemění. `revert` zruší ruční přepis importované hodnoty.
     */
    components?: Record<string,
      | { amount_minor: number | null, row_version: number | null }
      | { revert: true, row_version: number | null }
    >
    versions: {
      base: number | null
      overtime: number | null
      bonus: number | null
      surcharges?: Partial<Record<PayrollQuickSurchargeKind, number | null>>
    }
  }>
}

export interface PayrollInputImpactMoney {
  minor_units: number
  currency: string
}

export interface PayrollInputPreview {
  support_status: PayrollSupportStatus
  blocker: string | null
  component_snapshot: Record<string, unknown>
  impact: Record<string, PayrollInputImpactMoney> | null
  annual_limit_minor: number | null
  annual_used_minor: number
  annual_after_minor: number
  annual_limit_exceeded: boolean
  exemption_basket: PayrollBenefitBasketUsage | null
  meal_entitlement?: PayrollMealShiftEntitlement | null
  /** Vztah v měsíci vstupu neplatí (skončil / ještě nezačal); uložit jde, běh vstup zastaví. */
  employment_warning?: {
    code: 'employment_ended_before_period' | 'employment_starts_after_period'
    message: string
    start_date: string | null
    end_date: string | null
    status: string
  } | null
}

export interface PayrollRecurringMaterialization {
  period: string
  created_count: number
  replayed_count: number
  manual_review_count: number
  created: Array<{ recurring_component_id: number; input_id: number; amount_minor: number }>
  replayed: Array<{ recurring_component_id: number; input_id: number; amount_minor: number }>
  manual_review: Array<{
    recurring_component_id: number
    employment_id: number
    component_id: number
    reason: string
    employee_id?: number | null
    full_name?: string | null
  }>
}

export interface PayrollInputImportIssue {
  row_number: number
  error_code: string
  field_name: string | null
  error_message: string
}

export interface PayrollInputImportPreviewRow {
  row_number: number
  payload: Record<string, unknown>
  impact: PayrollInputPreview
}

export interface PayrollInputImportPreview {
  format: 'csv' | 'xlsx'
  source_name: string
  period: string
  content_hash: string
  row_count: number
  accepted_count: number
  rejected_count: number
  duplicate_count: number
  rows: PayrollInputImportPreviewRow[]
  errors: PayrollInputImportIssue[]
  duplicates: PayrollInputImportIssue[]
}

export interface PayrollInputImportRow {
  id: number
  source_row_number: number
  external_id: string | null
  status: 'valid' | 'error' | 'accepted' | 'duplicate'
  input_id: number | null
  normalized_payload: Record<string, unknown>
  errors: Array<{ code: string; field: string | null; message: string }>
  created_at: string
}

export interface PayrollInputImportResult {
  id: number
  supplier_id: number
  period_start: string
  source_kind: 'csv' | 'xlsx' | 'api'
  source_name: string
  content_hash: string
  status: 'preview' | 'accepted' | 'partial' | 'rejected'
  row_count: number
  accepted_count: number
  rejected_count: number
  duplicate_count: number
  row_version: number
  accepted_at: string | null
  created_by: number | null
  created_at: string
  replayed: boolean
  rows: PayrollInputImportRow[]
}

export interface PayrollInputImportPayload {
  period: string
  format: 'csv' | 'xlsx'
  source_name: string
  content_base64: string
}

export interface PayrollInsuranceDetailAccounts {
  employee_social_insurance_credit: string
  employee_health_insurance_credit: string
  partner_social_insurance_credit: string
  partner_health_insurance_credit: string
  employer_social_insurance_credit: string
  employer_health_insurance_credit: string
  employer_social_insurance_debit: string
  employer_health_insurance_debit: string
}

export interface PayrollEmployerAccounts extends PayrollInsuranceDetailAccounts {
  employment_gross_debit: string
  employment_gross_credit: string
  partner_gross_debit: string
  partner_gross_credit: string
  statutory_gross_debit: string
  statutory_gross_credit: string
  employer_insurance_debit: string
  social_insurance_credit: string
  health_insurance_credit: string
  income_tax_credit: string
  /**
   * Srážková daň zvláštní sazbou (§ 6 odst. 4 a § 36 odst. 2 písm. p) ZDP).
   * Vlastní účet, ne táž 342 jako záloha: odvádí se jinou platbou, v jiném
   * termínu a vykazuje jiným hlášením, takže na společném účtu nejde saldo
   * přiřadit k jedné z obou daní.
   */
  withholding_tax_credit: string
  /** Dobrovolné srážky ze mzdy (§ 146 písm. b) zákoníku práce). */
  other_deductions_credit: string
  /**
   * Exekuční a insolvenční srážky (§ 276 a násl. o. s. ř., § 398 odst. 3 IZ).
   * Vlastní účet, ne táž 379 jako dobrovolné srážky: peníze jdou soudnímu
   * exekutorovi nebo insolvenčnímu správci, ne oprávněnému z dohody o srážkách,
   * takže na společném účtu nejde saldo přiřadit k jedné z obou skupin.
   */
  enforcement_deductions_credit: string
  /**
   * Výnos z paušální náhrady nákladů plátce mzdy (§ 270 odst. 2 o. s. ř.,
   * 648). Prázdný řetězec = nenastaveno, paušál zůstává na závazku jako dřív.
   */
  enforcement_fee_revenue_credit: string
  /**
   * Závazek z odměny za výkon funkce jednatele, který není společníkem (523/331).
   * Prázdný řetězec = nenastaveno, odměna jednatele jde proti 366 jako dřív.
   */
  statutory_nonpartner_gross_credit: string
  partner_settlement_credit: string
  /**
   * Povinný příspěvek zaměstnavatele na spoření u rizikové práce
   * (z. č. 324/2025 Sb.). Zákonný sociální náklad, ne mzda — 527 MD / 379 D.
   */
  risky_savings_debit: string
  risky_savings_credit: string
  /**
   * Záporná čistá mzda: zaměstnanec dluží zaměstnavateli (typicky doplatek ZP
   * do minimálního vyměřovacího základu v měsíci bez peněžního příjmu).
   * Závazkový účet mzdy se překlopí na pohledávku — 335, tedy AKTIVNÍ účet.
   */
  employee_receivable_debit: string
  /**
   * Daňově NEuznatelná část benefitu podle § 25 odst. 1 písm. h) ZDP —
   * nedaňová je právě ta část, která je u zaměstnance OSVOBOZENÁ.
   */
  non_deductible_benefit_debit: string
  /** Cestovní náhrada je náhrada výdaje podle části sedmé ZP, ne mzda. */
  travel_expense_debit: string
  /** Zákonné pojištění odpovědnosti (vyhl. 125/1993 Sb.) — 548 MD / 379.400 D. */
  accident_insurance_debit: string
  accident_insurance_credit: string
}

export interface PayrollAccountOption {
  id: number
  account_code: string
  name: string
  /**
   * `asset` je tu kvůli `employee_receivable_debit` (335). Nabídka účtů ho
   * posílá až od chvíle, kdy tuhle předkontaci šlo nastavit — bez něj by
   * jediné pole s pohledávkou nemělo z čeho vybírat. `revenue` kvůli výnosu
   * z paušálu plátce mzdy (`enforcement_fee_revenue_credit`).
   */
  account_type: 'expense' | 'liability' | 'asset' | 'revenue'
  is_synthetic: boolean
  parent_id: number | null
  is_active: boolean
}

export interface PayrollOffice {
  id: number
  code: string
  name: string
  social_security_variable_symbol: string | null
  test_social_security_variable_symbol: string | null
  is_active: boolean
  row_version: number
}

export type PayrollOfficeOption = Pick<PayrollOffice, 'id' | 'code' | 'name'>

export interface PayrollOnboardingDefaults {
  default_office_id: number | null
  default_health_insurer_code: string | null
  offices: PayrollOfficeOption[]
}

export interface PayrollOfficeRegistration {
  id: number
  office_id: number
  effective_from: string
  social_security_variable_symbol: string
  source_reference: string
  created_by: number | null
  created_at: string
}

/**
 * Sazba zákonného pojištění odpovědnosti zaměstnavatele (vyhláška
 * č. 125/1993 Sb.). `institution_code` odkazuje na účet pojistitele vedený
 * v Nastavení mezd → Instituce (`institution_type = 'statutory_insurance'`) —
 * tam se zadává bankovní účet a variabilní symbol, tady jen sazba a od kdy
 * platí.
 */
export interface PayrollAccidentInsuranceRate {
  id: number
  institution_code: string
  rate_per_mille: string
  effective_from: string
  created_at: string
}

/** Jedna činnost sazebníku přílohy č. 2 — kód OKEČ, ne CZ-NACE. */
export interface PayrollAccidentInsuranceActivity {
  ordinal: number
  okec_code: string
  label: string
}

/**
 * Sazbová skupina přílohy č. 2 vyhlášky č. 125/1993 Sb.
 *
 * `kind` rozlišuje, čím je skupina daná: `classified` výčtem kódů OKEČ,
 * `hazard` věcným kritériem nebezpečnosti (10,5 ‰) a `residual` zbytkově
 * (5,6 ‰). Poslední dvě žádný kód nemají a `label` u nich nese text kritéria.
 */
export interface PayrollAccidentInsuranceRateGroup {
  ordinal: number
  key: string
  rate_per_mille: string
  kind: 'classified' | 'hazard' | 'residual'
  label: string | null
  activities: PayrollAccidentInsuranceActivity[]
}

/** Právní identita sazebníku — co, z jaké novely a od kdy platí. */
export interface PayrollAccidentInsuranceRateLegal {
  decree: string
  annex: string
  annex_title: string
  rates_source: string
  rates_effective_from: string
  activity_list_source: string
  activity_list_effective_from: string
  classification: string
  classification_note: string
  classification_retired_on: string
  classification_successor: string
  minimum_quarterly_premium_czk: number
  minimum_quarterly_premium_source: string
  rate_selection_rule: string
  source_url: string
}

/**
 * NEZÁVAZNÝ návrh sazby. Hledá se podle názvu činnosti CZ-NACE, nikdy podle
 * čísla kódu — příloha používá zrušenou OKEČ, kde stejné číslo znamená jinou
 * činnost (OKEČ 62 = letecká doprava, CZ-NACE 62 = IT).
 */
export interface PayrollAccidentInsuranceRateSuggestion {
  group_key: string
  rate_per_mille: string
  okec_code: string
  label: string
  score: number
}

export interface PayrollAccidentInsuranceRateSchedule {
  schedule: {
    groups: PayrollAccidentInsuranceRateGroup[]
    legal: PayrollAccidentInsuranceRateLegal
    codebook: {
      package_key: string
      manifest_sha256: string
      schema_version: string
      group_count: number
      activity_count: number
    }
  }
  nace: { code: string; display: string; name: string | null; status: string } | null
  suggestions: PayrollAccidentInsuranceRateSuggestion[]
  suggestions_binding: false
}

export interface PayrollEmployerSettings {
  meal_minimum_work_minutes?: number | null
  supplier_id: number
  row_version: number
  employer_registration_number: string | null
  social_security_office_code: string | null
  default_health_insurer_code: string | null
  payroll_contact_name: string | null
  payroll_contact_email: string | null
  payroll_contact_phone: string | null
  wage_rounding: PayrollWageRounding
  posting_granularity?: PayrollPostingGranularity
  posting_accounts_required?: boolean
  default_office_code: string | null
  accounts: PayrollEmployerAccounts
  offices: PayrollOffice[]
  created_at: string | null
  updated_at: string | null
}

export interface PayrollEmployerSettingsResponse {
  settings: PayrollEmployerSettings
}

export interface PayrollOfficePayload {
  code: string
  name: string
  social_security_variable_symbol: string | null
  test_social_security_variable_symbol: string | null
  is_active: boolean
}

export interface PayrollEmployerSettingsPayload {
  meal_minimum_work_minutes?: number | null
  row_version: number
  default_office_code: string
  employer_registration_number: string | null
  social_security_office_code: string | null
  default_health_insurer_code: string | null
  payroll_contact_name: string | null
  payroll_contact_email: string | null
  payroll_contact_phone: string | null
  wage_rounding: PayrollWageRounding
  posting_granularity?: PayrollPostingGranularity
  accounts?: PayrollEmployerAccounts
  offices: PayrollOfficePayload[]
}

export type PayrollWageRounding = 'ceil' | 'half_up'

/** Zaúčtování mzdového předpisu: souhrnně za firmu a středisko, nebo po zaměstnancích. */
export type PayrollPostingGranularity = 'summary' | 'employee'

export type PayrollRegzelEnvironment = 'production' | 'test'

export interface PayrollJmhzExternalIdentifierStatus {
  id: number
  value_masked: string
  valid_from: string
  valid_to: string | null
  source_kind: 'trusted_receipt' | 'verified_manual_import'
  row_version: number
}

export interface PayrollJmhzIdentityStatus {
  employee_id: number
  employment_id: number
  environment: PayrollRegzelEnvironment
  on_date: string
  person_external_identifier: PayrollJmhzExternalIdentifierStatus | null
  employment_external_identifier: PayrollJmhzExternalIdentifierStatus | null
  /**
   * Přihláška vztahu, která je na cestě, když některé číslo chybí:
   * `queued` = připravená ve frontě, `awaiting_result` = čeká na protokol ČSSZ.
   */
  pending_registration?: {
    submission_id: number
    state: 'queued' | 'awaiting_result'
    submitted_on: string | null
  } | null
}

export interface PayrollJmhzRevealedIdentifier {
  id: number
  value: string
}

export interface PayrollJmhzIdentityReveal {
  person_external_identifier: PayrollJmhzRevealedIdentifier | null
  employment_external_identifier: PayrollJmhzRevealedIdentifier | null
}

export interface PayrollJmhzIdentityPayload {
  environment: PayrollRegzelEnvironment
  person_external_identifier?: string | null
  employment_external_identifier?: string | null
  valid_from: string
  source_reference?: string | null
  evidence_confirmed: true
  /** Přepsat chybně opsané číslo (jen ruční zápis, ne číslo z protokolu). */
  replace_existing?: boolean
}

export type PayrollSubmissionObligationStatus =
  | 'open'
  | 'prepared'
  | 'submitted'
  | 'fulfilled'
  | 'overdue'
  | 'cancelled'
  | 'manual_review'

export type PayrollSubmissionDeadlinePhase =
  | 'not_open'
  | 'open'
  | 'due_soon'
  | 'due_today'
  | 'overdue'
  | 'awaiting_result'
  | 'fulfilled'
  | 'action_required'
  | 'cancelled'

/** Skupina agend; klasifikuje ji server, klient ji z kódu agendy neodvozuje. */
export type PayrollSubmissionAgendaGroup = 'jmhz' | 'health' | 'other'

export interface PayrollSubmissionOverviewItem {
  id: number
  environment: PayrollRegzelEnvironment
  agenda_code: string
  agenda_group: PayrollSubmissionAgendaGroup
  subject_type: string
  subject_reference: string
  /** Lidsky čitelný `subject_reference`, jen tam, kde jde ověřit — jinak `null`. */
  subject_label: string | null
  /** Osoba, které se povinnost týká (vztah → zaměstnanec); proklik na kartu. */
  subject_employee_id?: number | null
  period_start: string
  period_end: string
  obligation_kind: string
  preferred_channel: string
  /** Kanál, kterým poslední podání skutečně odešlo (`isds`), jinak `null`. */
  dispatch_channel?: string | null
  /** Kudy podání odejde, dokud neodešlo (volba fronty podání); `null` = neurčeno, platí plán povinnosti. */
  planned_channel?: string | null
  status: PayrollSubmissionObligationStatus
  row_version: number
  earliest_submission_on: string
  due_on: string
  calendar_basis: string
  deadline: {
    phase: PayrollSubmissionDeadlinePhase
    days_to_due: number
    is_action_required: boolean
    is_overdue: boolean
  }
  latest_submission: {
    id: number
    status: string
    /** Optimistický zámek pro zahození rozdělaného odeslání. */
    row_version: number
    submission_kind: string
    channel: string
    submitted_at: string | null
    decided_at: string | null
  } | null
  /**
   * Ruční uzavření podání, na které úřad neodpoví.
   *
   * `authority_reports_result === false` znamená, že od úřadu strojový
   * výsledek NEPŘIJDE (přehled zdravotní pojišťovně) — řádek by jinak zůstal
   * navždy „čeká na výsledek podání" a čekal by na nic.
   *
   * Volitelné kvůli starší odpovědi ze cache: chybějící pole znamená „nevíme",
   * tedy tlačítko se neukáže. Fail-closed je tu správně — nabídnout uzavření
   * tam, kde ho server odmítne, je horší než ho na chvíli nenabídnout.
   */
  settlement?: {
    authority_reports_result: boolean
    can_settle: boolean
    /** Lze prohlásit za podané mimo aplikaci (na portálu úřadu)? */
    can_file_externally?: boolean
    /** Čím je doručení doložené: `delivered` | `receipt` | `accepted`. */
    delivery_proof: string | null
  }
  /** Poslední ruční potvrzení přijetí posledního podání; `null` = žádné. */
  manual_acceptance?: PayrollSubmissionManualAcceptance | null
}

/** Varianta ručního přijetí: ČSSZ podání přijala beze změny, nebo upravené. */
export type PayrollSubmissionManualAcceptanceVariant = 'unchanged' | 'changed_by_authority'

/**
 * Ruční potvrzení, že úřad podání přijal — výrok ÚČETNÍ, ne protokol úřadu.
 * `contradiction` nese pozdější ověřený protokol, který s ním nesouhlasí.
 */
export interface PayrollSubmissionManualAcceptance {
  id: number
  submission_id: number
  variant: PayrollSubmissionManualAcceptanceVariant
  status_before: string
  note: string
  authority_accepted_on: string | null
  attachment_artifact_id: number | null
  recorded_by: number
  recorded_by_name: string | null
  /** UTC, `YYYY-MM-DD HH:MM:SS`. */
  recorded_at: string
  contradiction: {
    receipt_id: number
    remote_status: string | null
    received_at: string
    is_resolved: boolean
  } | null
}

export interface PayrollSubmissionManualAcceptanceOverview {
  submission: {
    id: number
    environment: PayrollRegzelEnvironment
    agenda_code: string
    status: string
    row_version: number
  }
  supported: boolean
  can_accept: boolean
  blocked_reason: string | null
  /** Od nejnovějšího. */
  history: PayrollSubmissionManualAcceptance[]
}

export interface PayrollSubmissionManualAcceptanceInput {
  rowVersion: number
  variant: PayrollSubmissionManualAcceptanceVariant
  note: string
  acceptedOn: string | null
  attachment: File | null
  idempotencyKey: string
}

export interface PayrollSubmissionManualAcceptanceResult {
  environment: PayrollRegzelEnvironment
  acceptance: PayrollSubmissionManualAcceptance
  submission: { id: number; status: string; row_version: number }
  created: boolean
}

export interface PayrollSubmissionOverviewResponse {
  environment: PayrollRegzelEnvironment
  period: string
  /** `null` = bez filtru; jinak platí `items`, `total` i oba souhrny pro tuhle skupinu. */
  agenda_group: PayrollSubmissionAgendaGroup | null
  summary: {
    total: number
    open: number
    prepared: number
    submitted: number
    fulfilled: number
    overdue: number
    manual_review: number
    other: number
  }
  deadline_summary: Record<PayrollSubmissionDeadlinePhase, number>
  /** Povinnosti období bez řádku v evidenci (ještě nepřipravené), podle fáze lhůty. */
  unprepared_deadline_summary?: Record<PayrollSubmissionDeadlinePhase, number>
  /** Proč hlášení JMHZ za období teď nejde zmrazit ani odeslat; `null` = jde. */
  jmhz_preparation_gate?: PayrollJmhzPreparationGate | null
  items: PayrollSubmissionOverviewItem[]
  total: number
  limit: number
  offset: number
}

/**
 * Kudy umí aplikace agendu odeslat. `none` znamená „neumíme" — a pak je
 * v `blocked_reason` věta proč, nikdy prázdno.
 */
export type PayrollSubmissionDispatchMode =
  | 'vrep_jmhz'
  | 'vrep_registration'
  | 'vrep_cssz_form'
  | 'isds_payroll'
  | 'isds_health'
  | 'none'

/** Jeden řádek fronty odchozích podání. */
export interface PayrollSubmissionQueueItem {
  submission_id: number
  submission_status: string
  /** Optimistický zámek pro zahození rozdělaného odeslání. */
  submission_row_version: number
  submission_kind: string
  submission_channel: string
  created_at: string
  corrects_submission_id: number | null
  obligation_id: number
  agenda_code: string
  subject_type: string
  subject_reference: string
  /** Jméno zaměstnance / účtárna / pojišťovna; `null`, když se ověřit nedá. */
  subject_label: string | null
  /** Osoba, které se podání týká (vztah → zaměstnanec); proklik na kartu. */
  subject_employee_id?: number | null
  period_start: string
  period_end: string
  /** Akce registrace ČSSZ (A1 přihláška, A2 odhláška, A3 změna, A4 oprava); jinak `null`. */
  registration_action?: string | null
  /** Podání odešlo a rozhoduje o něm úřad; lhůta k podání už neběží. */
  awaiting_response?: boolean
  can_withdraw: boolean
  obligation_kind: string
  obligation_status: PayrollSubmissionObligationStatus
  earliest_submission_on: string
  due_on: string
  deadline: {
    phase: PayrollSubmissionDeadlinePhase
    days_to_due: number
    is_action_required: boolean
    is_overdue: boolean
  }
  dispatch: {
    mode: PayrollSubmissionDispatchMode
    /** Druhý rovnocenný kanál, když existuje (JMHZ jde VREP i datovkou). */
    alternate_mode: PayrollSubmissionDispatchMode | null
    /** Kudy podání odejde bez volby: primární, je-li připravený, jinak alternativní. */
    default_mode: PayrollSubmissionDispatchMode
    /** Připravené kanály, mezi kterými účetní volí (VREP jen se zvoleným certifikátem). */
    modes: PayrollSubmissionDispatchMode[]
    dispatchable: boolean
    /** Celá věta, proč odeslat nejde. Vyplněná právě když `dispatchable` je `false`. */
    blocked_reason: string | null
  }
  blocking_issue_count: number
  attempt: {
    id: number
    attempt_no: number
    status: string
    channel: string
    error_code: string | null
    error_message: string | null
    sent_at: string | null
    correlation_reference: string | null
  } | null
  outbox: {
    id: number
    dispatch_state: string
    acceptance_state: string
    correlation_reference: string | null
  } | null
}

export type PayrollSubmissionQueueSort = 'due' | 'agenda'

/**
 * Velikost PORCE hromadného odeslání. Musí odpovídat
 * `PayrollSubmissionQueueService::MAX_BATCH_SIZE` — server větší porci odmítne.
 */
export const PAYROLL_QUEUE_BATCH_SIZE = 25

export interface PayrollSubmissionQueueResponse {
  environment: PayrollRegzelEnvironment
  items: PayrollSubmissionQueueItem[]
  total: number
  limit: number
  offset: number
  agenda_code: string | null
  sort: PayrollSubmissionQueueSort
  /** Agendy ve frontě i s počty — nad CELOU frontou, ne nad stránkou. */
  agendas: { agenda_code: string; count: number }[]
  /** `total` je nad celou frontou, zbytek nad načtenou stránkou. */
  summary: {
    total: number
    ready: number
    /** Odeslaná podání, na jejichž odpověď se čeká. */
    waiting: number
    blocked: number
    overdue: number
  }
}

/** Výsledek jedné položky dávky. `ok` rozhoduje, ostatní pole se podle něj liší. */
export interface PayrollSubmissionQueueBatchItemResult {
  ok: boolean
  submission_id: number
  dispatched: boolean
  message: string
  mode?: PayrollSubmissionDispatchMode
  correlation_reference?: string | null
  error_code?: string
  /** Odchozí zpráva datové schránky, když podání šlo do fronty ISDS. */
  outbox?: {
    id: number
    created: boolean
    recipient: { box_id: string; name: string } | null
    subject: string
    transport: { automatic: boolean; channel: string; reason: string | null }
  } | null
}

export interface PayrollSubmissionQueueBatchResult {
  environment: PayrollRegzelEnvironment
  results: PayrollSubmissionQueueBatchItemResult[]
  summary: { requested: number; sent: number; failed: number }
}

export interface PayrollChangeSweepResult {
  environment: PayrollRegzelEnvironment
  /** Kolik vztahů se porovnalo (jen ty, u kterých se pohnul zdroj). */
  scanned: number
  /** U kolika z nich vznikl návrh povinnosti. */
  changed: number
  /** Kolik se nepodařilo přečíst; zkusí se znovu při příštím běhu. */
  skipped: number
  /** Kolik návrhů opravdu nově vzniklo (opakovaná kontrola vrací 0). */
  created: number
  /** `true` = strop porce byl vyčerpán, další vztahy čekají. */
  has_more: boolean
}

/**
 * Výsledek zahození rozdělaného odeslání. Pokusy se z historie NEMAŽOU —
 * dostanou terminální stav a zůstanou i s tím, co úřad odpověděl.
 */
export interface PayrollSubmissionAbandonResult {
  submission: { id: number; status: string; row_version: number }
  /** ID pokusů, které se tímhle uzavřely. */
  abandoned_attempts: number[]
  /**
   * Řádné podání JMHZ zamítnuté zpracováním se znovu zmrazí s novým GUID.
   * `null` = GUID se neměnil (jiná agenda nebo podání bez výsledku zpracování).
   */
  refreeze?: {
    refrozen: boolean
    submission_guid: string
    previous_submission_guid: string
    renewed_form_guids: number
    artifact_id: number | null
    submission_row_version: number
  } | null
}

/**
 * Výsledek ručního uzavření povinnosti, na kterou úřad neodpoví.
 *
 * Mění se POVINNOST, ne stav podání: `accepted` u podání smí zapsat jen
 * ověřený protokol úřadu, a ten tady žádný není. Podání proto zůstane
 * „odesláno" a jde v odpovědi ven schválně, ať je to vidět.
 */
export interface PayrollSubmissionSettlementResult {
  environment: PayrollRegzelEnvironment
  obligation: { id: number; status: string; row_version: number }
  submission: { id: number; status: string }
  outbox_id: number | null
  delivery_proof: string | null
}

export interface PayrollSubmissionQueueDispatchResult {
  submission_id: number
  mode: PayrollSubmissionDispatchMode
  dispatched: boolean
  /** `true` = úřad už vrátil protokol; `false` = teprve zpracovává. */
  settled: boolean
  correlation_reference: string | null
  attempt: Record<string, unknown> | null
  outbox: Record<string, unknown> | null
  /** Věta pro účetní: co se stalo a co se stane dál. */
  message: string
}

/**
 * Jeden měsíční přehled pro účetní ({@see PayrollMonthlyChecklistItem.action}):
 * u KAŽDÉ položky platí právě jedno ze tří — `send` (jde odeslat rovnou),
 * `generate` (není hotová / jde jen o platbu či úkon — odkaz vede tam, kde se
 * to udělá), nebo `manual` (appka to poslat neumí, `reason` říká proč).
 */
export type PayrollMonthlyChecklistActionKind = 'send' | 'generate' | 'manual' | 'await'

/** Odchozí zpráva datové schránky k poslednímu podání řádku. */
export interface PayrollMonthlyChecklistDispatch {
  outbox_id: number
  dispatch_state: string
  delivered_at: string | null
  has_receipt: boolean
  delivery_proof: 'delivered' | 'receipt' | 'accepted' | null
}

/**
 * Co se má připravit, když je akce „Připravit". Není to odkaz na obrazovku —
 * klient tímhle zavolá přípravu pro TUHLE agendu, TOHLE období a TUHLE
 * pojišťovnu a teprve pak otevře `path` s hotovým podáním.
 */
export interface PayrollMonthlyChecklistPreparation {
  agenda_code: string
  period: string
  insurer_code: string | null
  /** Vědomé potvrzení varování kontroly 290 (sleva po splatnosti pojistného). */
  confirm_late_discount?: boolean
  /** Vědomé odeslání do 48 h po přijaté změně údajů zaměstnance (REGZEC A3). */
  confirm_registration_settling?: boolean
}

export interface PayrollMonthlyChecklistAction {
  kind: PayrollMonthlyChecklistActionKind
  label: string
  path: string | null
  reason: string | null
  /** `null` = položka se připravuje jinde, tlačítko je jen odkaz. */
  prepare: PayrollMonthlyChecklistPreparation | null
  /** Příprava teď spustit nejde (období neskončilo, ročník nejde sestavit); věta je i v `reason`. */
  prepare_blocked?: PayrollJmhzPreparationGate | null
  /** Nepřipravené podání případu dávky nemocenského pojištění. */
  sickness?: { case_id: number, document: 'nempri' | 'nempri_transfer' | 'hzupn' } | null
}

/**
 * `agenda_duty` = měsíční povinnost, která ještě NEMÁ založené podání
 * (JMHZ, přehled o platbě pojistného za pojišťovnu). Ostatní hodnoty sdílí
 * doménu s {@see PayrollDeadlineSource}.
 */
/** `predecessor_jmhz` = převzatý měsíc, za který nikdo nepodal JMHZ (Q15-17). */
export type PayrollMonthlyChecklistSource = PayrollDeadlineSource | 'agenda_duty' | 'predecessor_jmhz' | 'awaiting_run'

export interface PayrollMonthlyChecklistItem {
  key: string
  source: PayrollMonthlyChecklistSource
  agenda_code: string | null
  /**
   * U zdrojů `submission` a `checklist` nese jen surový kód/`item_key` —
   * lidský název dodává frontend (viz `agendaLabel()` v panelu) z
   * `agenda_code` přes i18n, stejně jako to dělá záložka „Další povinnosti".
   * U ostatních zdrojů je to už čitelný text z backendu.
   */
  agenda_label: string
  /** `null` = appka pro tenhle řádek nemá ověřený lidský popis (viz backend). */
  subject: string | null
  period: string | null
  earliest_submission_on?: string
  due_on: string
  phase: string
  days_to_due: number
  is_overdue: boolean
  status: string
  document: { format: string | null; note: string }
  /**
   * `applicable=false` = pojem se na tenhle řádek vůbec nevztahuje (např.
   * příjemce u úkolu v kartě zaměstnance) — zobrazí se „netýká se", NE
   * „neznámo". `applicable=true` s prázdným `label` a `note` je naopak
   * poctivé „nevíme, ověřte".
   */
  recipient: { label: string | null; note: string; applicable: boolean }
  channel: { label: string | null; note: string; applicable: boolean }
  /**
   * Splněno = ODESLÁNO A PŘIJATÉ. Zrušené podání povinnost nesplnilo, takže
   * `done` u něj zůstává `false` a akce vede na přípravu nového.
   */
  done: boolean
  /** Otevřené oznámení HOZ z jiného měsíce než zvoleného (osmidenní lhůta). */
  outside_period?: boolean
  /** Poslední podání povinnosti (jen řádky evidence podání). */
  submission_id: number | null
  /** Připravené podání, které jde odeslat frontou přímo z přehledu. */
  dispatchable: boolean
  /** Proč podání ve zvoleném prostředí odeslat nejde, i když ho připravit lze. */
  send_blocked?: string | null
  /** Kudy podání odejde frontou; `null` u řádků bez podání. */
  dispatch_mode: PayrollSubmissionDispatchMode | null
  /** Připravené kanály, mezi kterými účetní volí; výchozí je `dispatch_mode`. */
  dispatch_modes?: PayrollSubmissionDispatchMode[]
  dispatch: PayrollMonthlyChecklistDispatch | null
  /** Splněno doručením do schránky úřadu, který výsledek neposílá (PPZ, HOZ). */
  fulfilled_by_delivery: boolean
  action: PayrollMonthlyChecklistAction
}

export interface PayrollMonthlyChecklistPreparationResult {
  agenda_code: string
  period: string
  insurer_code: string | null
  /** Kolik podání vzniklo — JMHZ se zmrazí za každou mzdovou účtárnu zvlášť. */
  prepared: number
  submission_ids: number[]
  /** Kam se má uživatel podívat na hotové podání. */
  path: string
  /** Mzdové účtárny bez variabilního symbolu ČSSZ, za které se hlášení nepřipravilo. */
  skipped_offices?: { office_id: number, name: string }[]
  warning?: string | null
}

export type PayrollMonthGuideStepKey = 'inputs' | 'people' | 'registrations' | 'check' | 'run' | 'submissions' | 'payments' | 'closure'
export type PayrollMonthGuideStepState = 'done' | 'todo' | 'waiting' | 'awaiting' | 'unavailable'

export interface PayrollMonthGuideCodeCount {
  code: string
  count: number
}

export interface PayrollMonthGuideStep {
  key: PayrollMonthGuideStepKey
  state: PayrollMonthGuideStepState
  remaining: number
  action: string | null
  facts: {
    codes?: PayrollMonthGuideCodeCount[]
    stopping?: number
    attendance_batches?: { count: number, persons: number } | null
    registration_a1?: {
      total: number
      preparable: number
      incomplete: number
      overdue: number
      too_early: number
      from: string
      to: string
    } | null
    hoz_open?: number | null
    hoz_waiting?: number
    /** Nástupy bez jakéhokoli oznámení pojišťovně, ani připraveného. */
    hoz_missing?: number
    unprepared_overdue?: number | null
    source?: 'readiness' | 'run' | null
    by_impact?: Record<'blocking' | 'approval' | 'revision' | 'anytime', number> | null
    bulk_actions?: { kind: PayrollRunReadinessBulkKind, count: number, employee_ids?: number[] }[]
    findings?: { code: string, impact: string, message: string, count: number }[]
    status?: PayrollRun['status'] | null
    summary?: PayrollMonthlyChecklistResponse['summary']
    jmhz?: { total: number, done: number } | null
    not_open?: number
    pending_receipts?: number
    coverage?: { liability_count: number, uncovered_count: number } | null
    coverage_unknown?: boolean
    documents_total?: number | null
  } | null
}

export interface PayrollMonthGuideResponse {
  period: string
  /** První mzdové období firmy, když zvolený měsíc předchází začátku vedení mezd (kroky jsou prázdné). */
  before_start: string | null
  can_move_start_earlier?: boolean
  current_step: PayrollMonthGuideStepKey | null
  runs: { id: number, status: PayrollRun['status'], office_id: number | null, approve_blocker_count: number }[]
  steps: PayrollMonthGuideStep[]
}

export interface PayrollMonthlyChecklistResponse {
  environment: PayrollRegzelEnvironment
  period: string
  /** Nejstarší měsíc s nesplněným měsíčním hlášením, jinak předchozí měsíc. */
  suggested_period?: string
  window: { from: string; to: string }
  summary: { total: number; send: number; generate: number; manual: number; await: number; done: number }
  items: PayrollMonthlyChecklistItem[]
}

/** Fáze zákonného termínu — prahy drží backend, UI je jen barví. */
export type PayrollDeadlinePhase = 'overdue' | 'due_today' | 'due_soon' | 'open'
  | 'awaiting_result' | 'action_required' | 'undated'

export type PayrollDeadlineSource = 'submission' | 'levy' | 'checklist'
  | 'registration_change' | 'tax_statement' | 'sickness_case'
  | 'annual_settlement' | 'foreign_permit'
  | 'taxable_income_request' | 'pension_request' | 'business_trip'

export interface PayrollDeadlineItem {
  source: PayrollDeadlineSource
  /** `payroll_obligation:12` — stabilní klíč řádku napříč prameny. */
  reference: string
  /** Kód agendy, druh závazku nebo klíč položky checklistu. */
  title: string
  subject: string
  period: string | null
  /** `null` u položky bez zákonné lhůty (fáze `undated`). */
  due_on: string | null
  phase: PayrollDeadlinePhase
  days_to_due: number | null
  is_overdue: boolean
  /** Kam se to řeší — routa aplikace, ne externí odkaz. */
  path: string
  status?: string
  submission_status?: string | null
  /** Podání: kdy odešlo (UTC), u neodeslaného `null`. */
  submitted_at?: string | null
  /** Podání odešlo až po lhůtě — u fáze `awaiting_result` místo „po termínu". */
  submitted_late?: boolean
  /** Podání odešlo datovou schránkou; odpověď úřadu se tam vyzvedává ručně. */
  dispatched_via_isds?: boolean
  remaining_minor?: number
  employee_id?: number
  employment_id?: number
  checklist_phase?: string
  /** Návrh registrační povinnosti z detekce změn — proklik vede na jeho splnění. */
  proposal_id?: number
  action_code?: number | null
  detected_on?: string
  deadline_source?: string | null
  deadline_source_status?: string | null
  deadline_ruleset_id?: string
  /**
   * Položka checklistu, jejíž lhůta uplynula dřív, než firma aktivovala mzdy
   * v aplikaci: původní lhůta. Položka je ve fázi `undated`, po termínu není.
   */
  lapsed_due_on?: string | null
  /** Roční vyúčtování: `dpzvd6` (zálohová daň) nebo `dpsvd2` (srážková). */
  form_code?: string
  /** Zdaňovací období, ZA které se vyúčtování podává. */
  statement_year?: number
  /** Lhůta bez elektronického prodloužení — u DPZVD6 dřívější než `due_on`. */
  statutory_due_on?: string
  /** Prodloužená lhůta při elektronickém podání; DPSVD2 žádnou nemá. */
  electronic_due_on?: string | null
  /** U obou vyúčtování `false` — lhůtu prodloužit nelze. */
  extendable?: boolean
  /** Roční zúčtování: kolik lidí s příjmem ještě nemá rozhodnuto o žádosti. */
  undecided_count?: number
  /** Povolení cizince, jehož platnost končí. */
  permit_id?: number
  permit_label?: string
  /** Žádost o potvrzení o zdanitelných příjmech (§ 38j odst. 3 ZDP). */
  request_id?: number
  /** Pracovní cesta, jejíž doklady nebo vyúčtování čekají (§ 183 ZP). */
  trip_id?: number
  trip_label?: string
  /** Období vyúčtování cesty `YYYY-MM` — proklik otevře správný měsíc. */
  trip_period?: string
}

/** Žádost zaměstnance o potvrzení o zdanitelných příjmech (§ 38j odst. 3 ZDP). */
export interface PayrollTaxableIncomeRequest {
  id: number
  employee_id: number
  employment_id: number | null
  requested_on: string
  income_year: number
  /** Deset dnů od žádosti. */
  due_on: string
  deadline_source: string
  /** `certificate_issued` = od žádosti bylo potvrzení vystaveno v aplikaci. */
  status: 'open' | 'certificate_issued' | 'completed'
  completed_on: string | null
  completion_kind: 'document' | 'manual' | null
  note: string | null
  row_version: number
}

export interface PayrollTaxableIncomeRequestPayload {
  requested_on: string
  income_year: number
  employment_id?: number | null
  note?: string | null
}

export type PayrollPensionRequestKind = 'eldp' | 'jmh_correction' | 'insurance_period_confirmation'
  | 'compensation_confirmation' | 'legacy_confirmation'
export type PayrollPensionRequestLegacyKind = 'excluded_periods' | 'deep_mining' | 'risky_work' | 'rescuer'
export type PayrollPensionRequester = 'cssz' | 'ossz' | 'employee' | 'former_employee' | 'survivor'

/**
 * Výzva nebo žádost v důchodovém pojištění: evidenční list na výzvu nebo po
 * úmrtí, oprava hlášení na výzvu (§ 38a odst. 1), potvrzení podle § 42
 * a § 37 odst. 2 a podle znění do 31. 12. 2025. Lhůtu počítá server.
 */
export interface PayrollPensionRequest {
  id: number
  employee_id: number
  employment_id: number | null
  request_kind: PayrollPensionRequestKind
  legacy_kind: PayrollPensionRequestLegacyKind | null
  requester: PayrollPensionRequester
  requester_reference: string | null
  received_on: string
  period_year: number | null
  period_from: string | null
  period_to: string | null
  death_on: string | null
  stated_due_on: string | null
  due_on: string
  deadline_rule: string
  deadline_source: string
  eldp_statement_id: number | null
  eldp_environment: PayrollRegzelEnvironment | null
  /** `statement_*` = výzva navázaná na připravený evidenční list a stav jeho povinnosti. */
  status: 'open' | 'statement_prepared' | 'statement_submitted' | 'statement_fulfilled' | 'completed'
  completed_on: string | null
  completion_kind: 'eldp_statement' | 'document' | 'manual' | null
  completion_reference: string | null
  copy_delivered_on: string | null
  note: string | null
  row_version: number
}

export interface PayrollPensionRequestPayload {
  request_kind: PayrollPensionRequestKind
  legacy_kind?: PayrollPensionRequestLegacyKind | null
  requester: PayrollPensionRequester
  requester_reference?: string | null
  received_on: string
  employment_id?: number | null
  period_year?: number | null
  period_from?: string | null
  period_to?: string | null
  death_on?: string | null
  stated_due_on?: string | null
  note?: string | null
}

export interface PayrollDeadlineOverview {
  as_of: string
  horizon_days: number
  window: { from: string; to: string }
  summary: Record<string, number>
  items: PayrollDeadlineItem[]
}

/**
 * Skupina přehledu termínů: fáze × pramen × druh povinnosti. U lidí
 * (`per_person`) se položky neposílají — dotahuje je stránkovaně
 * {@link payrollApi.deadlineGroupItems}; jednočlenná skupina je nese rovnou.
 */
export interface PayrollDeadlineGroup {
  key: string
  phase: PayrollDeadlinePhase
  source: PayrollDeadlineSource
  title: string
  per_person: boolean
  count: number
  oldest_due_on: string | null
  newest_due_on: string | null
  /** Nejzápornější = nejstarší prodlení; `null` ve skupině bez termínu. */
  min_days_to_due: number | null
  max_days_to_due: number | null
  is_overdue: boolean
  items: PayrollDeadlineItem[]
}

export interface PayrollDeadlineGroupedOverview {
  as_of: string
  horizon_days: number
  window: { from: string; to: string }
  summary: Record<string, number>
  groups: PayrollDeadlineGroup[]
}

export interface PayrollDeadlinePersonItem extends PayrollDeadlineItem {
  item_id?: number
  personal_number?: string | null
}

export interface PayrollDeadlineGroupItemsPage {
  total: number
  offset: number
  limit: number
  items: PayrollDeadlinePersonItem[]
}

export interface PayrollDeadlineGroupItemsQuery {
  phase: PayrollDeadlinePhase
  source: PayrollDeadlineSource
  title: string
  q?: string
  offset?: number
  limit?: number
  environment?: PayrollRegzelEnvironment
  horizon_days?: number
}

/** Buď výčet `item_ids`, nebo celá skupina (`phase` + `item_key`). */
export type PayrollDeadlineChecklistCompletePayload = {
  note: string
  after_id?: number
} & (
  | { item_ids: number[] }
  | { phase: PayrollDeadlinePhase; item_key: string; horizon_days?: number; q?: string }
)

export interface PayrollDeadlineChecklistFailure {
  item_id: number
  employment_id: number | null
  subject: string
  code: string
  message: string
}

export interface PayrollDeadlineChecklistCompleteResult {
  completed: number[]
  skipped: { item_id: number; code: string; message: string }[]
  failed: PayrollDeadlineChecklistFailure[]
  remaining: number
  complete: boolean
  next_after_id: number
}

export interface PayrollOperationalHealth {
  document_batches: {
    queued: number
    running: number
    retry_wait: number
    failed: number
    oldest_pending_at: string | null
    oldest_pending_age_seconds: number | null
    last_completed_at: string | null
  }
  period_export_jobs: {
    queued: number
    processing: number
    retry_wait: number
    failed: number
    oldest_pending_at: string | null
    oldest_pending_age_seconds: number | null
    last_completed_at: string | null
  }
  submissions: {
    rejected: number
    correction_required: number
    open_blocker_or_error_issues: number
  }
  isds_outbox: {
    failed: number
    send_uncertain: number
    rejected: number
    /** Ostré zprávy odeslané před víc než hodinou bez doložené doručenky. */
    awaiting_receipt?: number
  }
  archive_capacity: {
    measured: boolean
    content_bytes: number | null
    object_count: number | null
    components: Record<
      'generated_documents' | 'payment_exports' | 'period_exports' | 'submission_artifacts',
      { measured: boolean; content_bytes: number | null; object_count: number | null }
    >
  }
  reconciliation: {
    open: number
    diff: number
    blocked: number
    not_materialized: number
    periods: number
    oldest_first_seen_at: string | null
  }
  overdue_unpaid_liabilities: number
}

export type PayrollStatutoryAgendaCapability =
  | 'manual_review'
  | 'prepared_only'
  | 'not_supported'

export interface PayrollStatutoryAgendaCapabilityItem {
  agenda_code: 'NEMPRI' | 'HZUPN' | 'ELDP' | 'STATUTORY_ACCIDENT_INSURANCE'
  replacement_mode: 'fully_replaced' | 'partially_replaced' | 'standalone' | 'unknown'
  capability: PayrollStatutoryAgendaCapability
  transport_capability: 'not_supported' | 'isds'
  evidence_supported: boolean
  reason_code: string
  workflow_codes: string[]
}

export interface PayrollStatutoryObligationEvidence {
  id: number
  environment: PayrollRegzelEnvironment
  agenda_code: 'NEMPRI' | 'HZUPN' | 'STATUTORY_ACCIDENT_INSURANCE'
  employee_id: number | null
  full_name: string | null
  period_start: string
  period_end: string
  case_reference: string
  receipt_reference: string
  completed_on: string
  payment_amount_minor: number | null
  payment_currency: 'CZK' | null
  document_id: number
  document_title: string
  document_sha256: string
  capability_matrix_version: string
  capability_matrix_sha256: string
  attestation_version: string
  created_by: number
  created_at: string
}

export interface PayrollStatutoryObligationOverview {
  environment: PayrollRegzelEnvironment
  period: string
  matrix_version: string
  matrix_sha256: string
  agendas: PayrollStatutoryAgendaCapabilityItem[]
  evidence: PayrollStatutoryObligationEvidence[]
}

interface PayrollStatutoryObligationEvidencePayloadBase {
  environment: PayrollRegzelEnvironment
  period: string
  case_reference: string
  receipt_reference: string
  completed_on: string
  document_id: number
}

export type PayrollStatutoryObligationEvidencePayload =
  PayrollStatutoryObligationEvidencePayloadBase & (
    | {
      agenda_code: 'NEMPRI' | 'HZUPN'
      employee_id: number
      manual_submission_confirmed: true
    }
    | {
      agenda_code: 'STATUTORY_ACCIDENT_INSURANCE'
      payment_amount: string
      manual_payment_confirmed: true
    }
  )

export interface PayrollSubmissionDetail {
  submission: {
    id: number
    environment: PayrollRegzelEnvironment
    obligation_id: number
    agenda_code: string
    subject_type: string
    subject_reference: string
    /** Lidsky čitelný `subject_reference`, jen tam, kde jde ověřit — jinak `null`. */
    subject_label: string | null
    /** Osoba, které se podání týká (vztah → zaměstnanec); proklik na kartu. */
    subject_employee_id?: number | null
    period_start: string
    period_end: string
    submission_kind: string
    channel: string
    status: string
    row_version: number
    source_revision_id: number | null
    corrects_submission_id: number | null
    correlation_reference: string | null
    submitted_at: string | null
    decided_at: string | null
    created_at: string
    updated_at: string
  }
  parts: Array<{
    id: number
    part_reference: string
    agenda_code: string
    subject_reference: string
    status: string
    source_entity_type: string
    source_entity_reference: string
    row_version: number
    created_at: string
    updated_at: string
  }>
  artifacts: Array<{
    id: number
    part_id: number | null
    artifact_kind: string
    direction: string
    mime_type: string
    byte_size: number
    xsd_version: string | null
    catalog_version: string | null
    channel: string
    created_at: string
  }>
  receipts: Array<{
    id: number
    part_id: number | null
    artifact_id: number
    receipt_reference: string
    correlation_reference: string | null
    protocol_code: string
    remote_status: string | null
    verification_status: string
    received_at: string
    created_at: string
  }>
  issues: Array<{
    id: number
    part_id: number | null
    severity: string
    validation_stage: string
    issue_code: string
    entity_type: string | null
    entity_reference: string | null
    is_resolved: boolean
    row_version: number
    resolved_at: string | null
    created_at: string
    updated_at: string
  }>
}

export type PayrollSubmissionInboxProblemKind =
  | 'due_soon'
  | 'due_today'
  | 'overdue'
  | 'rejected'
  | 'waiting_for_identity'
  | 'manual_review'

export type PayrollSubmissionInboxEscalationLevel = 'due_soon' | 'due_today' | 'overdue'

export type PayrollSubmissionInboxStatus = 'open' | 'acknowledged' | 'snoozed' | 'resolved'

export interface PayrollSubmissionInboxItem {
  id: number
  obligation_id: number
  submission_id: number | null
  agenda_code: string
  subject_type: string
  subject_reference: string
  /** Lidsky čitelný `subject_reference`, jen tam, kde jde ověřit — jinak `null`. */
  subject_label: string | null
  /** Osoba, které se povinnost týká (vztah → zaměstnanec); proklik na kartu. */
  subject_employee_id?: number | null
  period_start: string
  period_end: string
  due_on: string
  problem_kind: PayrollSubmissionInboxProblemKind
  escalation_level: PayrollSubmissionInboxEscalationLevel
  status: PayrollSubmissionInboxStatus
  snoozed_until: string | null
  snooze_reason: string | null
  acknowledged_at: string | null
  resolved_at: string | null
  row_version: number
  created_at: string
  updated_at: string
}

/**
 * Výběr stavů inboxu. Filtruje SERVER, aby `total` popisoval právě ty řádky,
 * které stránka ukáže; `unresolved` je výchozí, protože inbox je pracovní
 * seznam. Vyřešená položka je doklad, že se problém vyřešil — proto jde
 * dohledat, ne že by se zahodila.
 */
export type PayrollSubmissionInboxStatusFilter = 'unresolved' | 'resolved' | 'all'

export interface PayrollSubmissionInboxResponse {
  environment: PayrollRegzelEnvironment
  status: PayrollSubmissionInboxStatusFilter
  summary: {
    total: number
    open: number
    acknowledged: number
    snoozed: number
  }
  items: PayrollSubmissionInboxItem[]
  total: number
  limit: number
  offset: number
}

export interface PayrollHealthPaymentOverview {
  schema_reference: 'payroll-health-payment-overview.v1'
  document_kind: 'internal_health_payment_overview'
  official_submission: {
    supported: false
    reason_code: string
  }
  supplier_id: number
  run_id: number
  revision_id: number
  revision_no: number
  period: string
  currency_code: 'CZK'
  insurer: {
    code: string
  }
  source: {
    statutory_result_id: number
    statutory_result_hash: string
    ruleset_id: string
    ruleset_hash: string
  }
  totals: {
    person_count: number
    assessment_base_minor_units: number
    employee_contribution_minor_units: number
    employer_contribution_minor_units: number
    total_contribution_minor_units: number
  }
  people: Array<{
    employee_reference: string
    display_name: string
    assessment_base_minor_units: number
    employee_contribution_minor_units: number
    employer_contribution_minor_units: number
    total_contribution_minor_units: number
  }>
  /** Živá read-only projekce platebního ledgeru; není součástí otisku PPZ. */
  payment_reconciliation: {
    liability_ids: number[]
    expected_minor: number
    liability_minor: number
    liability_difference_minor: number
    bank_settled_minor: number
    outgoing_remaining_minor: number
    incoming_remaining_minor: number
    bank_remaining_minor: number
    state: 'missing' | 'mismatch' | 'open' | 'partially_settled' | 'settled'
    closing_blocked: boolean
    blockers: Array<'liability_missing' | 'liability_difference' | 'bank_unsettled'>
    /** Splatnost nejbližší nezaplacené úhrady pojistného (`RRRR-MM-DD`). */
    due_on?: string | null
  }
  sha256: string
  filename: string
}

/**
 * Mzdová účtárna = registrace u OSSZ. Přehled o výši pojistného se podává za
 * registraci, takže běh přes víc účtáren dá víc přehledů. `submittable` je
 * false, dokud účtárna nemá variabilní symbol zaměstnavatele.
 */
export interface PayrollJmhzPvpojOffice {
  office_id: number
  code: string
  name: string
  social_security_variable_symbol: string | null
  submittable: boolean
}

export interface PayrollJmhzCodebookEntry {
  item_code: string
  label: string
  ordinal: number
}

export interface PayrollJmhzEmployerAnnualEvidence {
  id: number
  report_year: number
  revision_no: number
  previous_revision_id: number | null
  schema_reference: string
  spec_manifest_sha256: string
  collective_agreement_types: string[]
  ownership_form: string
  average_headcount_hundredths: number
  average_disabled_headcount_hundredths: number
  disabled_share_hundredths: number
  ozp_reporting_office_id: number | null
  evidence_reference: string | null
  payload_sha256: string
  created_at: string
}

export interface PayrollJmhzEmployerAnnualEvidenceView {
  evidence: PayrollJmhzEmployerAnnualEvidence | null
  offices: Array<{ id: number; code: string; name: string }>
  collective_agreement_types: PayrollJmhzCodebookEntry[]
  ownership_forms: PayrollJmhzCodebookEntry[]
  suggestion: {
    average_headcount_hundredths: number
    employees: number
    other_relations: number
    headcount_reported: boolean
    previous_year: { report_year: number; ownership_form: string; collective_agreement_types: string[] } | null
  }
}

export interface PayrollJmhzEmployerAnnualEvidencePayload {
  expected_revision_id: number | null
  collective_agreement_types: string[]
  ownership_form: string
  average_headcount: string
  average_disabled_headcount: string
  ozp_reporting_office_id: number | null
  evidence_reference: string | null
}

export interface PayrollJmhzPvpojPreview {
  schema_reference: 'payroll-jmhz-pvpoj-preview.v1'
  document_kind: 'internal_jmhz_pvpoj_preview'
  workflow_status: 'preview_only'
  official_submission: {
    supported: false
    reason_code: string
  }
  xsd: {
    bundle_version: string
    schema_version: string
    entry_point: string
    namespace: string
  }
  supplier_id: number
  run_id: number
  revision_id: number
  revision_no: number
  period: string
  currency_code: 'CZK'
  office: {
    office_id: number
    code: string
    name: string
    variable_symbol: string
  }
  office_allocation: {
    method: string
    root_result_is_single_source_of_truth: boolean
    offices: Array<{
      office_id: number
      employee_contribution_minor_units: number
      employer_contribution_minor_units: number
      amount_minor_units: number
    }>
  }
  source: {
    revision_input_hash: string
    statutory_result_id: number
    statutory_result_hash: string
    ruleset_id: string
    ruleset_hash: string
  }
  pvpoj: {
    pojistne: {
      zakladZamestnavateleA?: number
      pojistneZamestnavateleA?: number
      zakladZamestnavateleB?: number
      pojistneZamestnavateleB?: number
      zakladZamestnavateleC?: number
      pojistneZamestnavateleC?: number
      pojistneZamestnavateleCelkem: number
      pojistneZamestnance: number
      pojistneCelkem: number
    }
    slevaZamestnavatele?: {
      pocetZamestnancu: number
      uhrnVymerovacichZakladu: number
      pojistneSleva: number
    }
    slevyZamestnancu?: {
      pocetZamestnancu: number
      uhrnVymerovacichZakladu: number
      pojistneSleva: number
    }
    pojistneUhrada: number
  }
  reconciliation: Array<{
    employee_reference: string
    relationship_references: string[]
    capped_assessment_base_minor_units: number
    employee_contribution_before_discount_minor_units: number
    employee_discount_minor_units: number
    employee_contribution_minor_units: number
  }>
  sha256: string
  filename: string
}

export interface PayrollJmhzOrdinaryEvidenceFacts {
  reportable_wage_deductions_recorded: boolean
  employee_social_discount_claimed: boolean
  specific_legal_fact_occurred: boolean
  ozp_employment_support_claimed: boolean
  deep_mining_work_occurred: boolean
}

/**
 * Pracovní vztah revize, za který se ordinary evidence potvrzuje.
 *
 * Evidence je zmrazená per vztah, takže revize s víc lidmi (a každá revize
 * přes dvě mzdové účtárny) potřebuje jedno potvrzení na každý řádek.
 */
export interface PayrollJmhzOrdinaryEvidenceScope {
  risk_shifts_optional?: boolean
  employee_id: number
  employment_id: number
  employee_name: string
  confirmed: boolean
  resolution: 'confirmed' | 'automatic_on_preparation' | 'attention_required'
  attention_code: string | null
  attention_message: string | null
  attention_context?: {
    reason?: string
    field?: string
    stored_xsd?: string
    current_xsd?: string
    stored_controls?: string
    current_controls?: string
    /** Dohody o srážkách bez rozhodnutí o věřiteli (výdělek OZP). */
    agreement_ids?: number[]
  }
}

export interface PayrollJmhzOrdinaryEvidenceState {
  scopes: PayrollJmhzOrdinaryEvidenceScope[]
  evidences: PayrollJmhzOrdinaryEvidence[]
}

export interface PayrollJmhzOrdinaryEvidence {
  id: number
  run_id: number
  revision_id: number
  revision_no: number
  employee_id: number
  employment_id: number
  period_start: string
  schema_reference: 'payroll-jmhz-ordinary-evidence.v1'
  source_manifest_sha256: string
  facts: PayrollJmhzOrdinaryEvidenceFacts
  /** Výdělek OZP (10347 až 10353), jen u vztahu s IN28. */
  ozp_wage?: PayrollJmhzOzpWage | null
  source_kind: 'explicit_confirmation' | 'derived_from_frozen_payroll_sources'
  confirmed_at: string
  created_at: string
  created: boolean
}

/** Údaje výdělku OZP, které zadává účetní (10347, 10348). */
export interface PayrollJmhzOzpWageInput {
  payment_date: string
  cash_paid: boolean
  /** Dny odvodu sociálního (10570) a zdravotního pojištění (10571), hlášení od 01/2027. */
  social_insurance_paid_on?: string
  health_insurance_paid_on?: string
}

/** Zmrazený výdělek OZP; srážky v haléřích podle atributu 10350 až 10353. */
export interface PayrollJmhzOzpWage extends PayrollJmhzOzpWageInput {
  employer_deductions_made: boolean
  employer_deductions_minor: Partial<Record<'10350' | '10351' | '10352' | '10353', number>> | []
  employer_deduction_sources: Array<{ agreement_id: number, jmhz_target: string, applied_minor_units: number }>
}

export interface PayrollJmhzPreparation {
  id: number
  environment: 'test' | 'production'
  run_id: number
  source_revision_id: number
  period_start: string
  scenario_key: string
  builder_version: string
  readiness_status: 'blocked' | 'source_ready'
  issue_count: number
  issues: Array<{
    code: string
    entity_type: string
    count: number
    attribute_ids: string[]
  }>
  source_manifest_sha256: string
  readiness_sha256: string
  snapshot_fingerprint: string
  official_submission_supported: false
  created: boolean
}

export interface PayrollJmhzFrozenSubmission {
  submission_id: number
  part_id: number
  artifact_id: number
  status: string
  row_version: number
  environment: PayrollJmhzTransportEnvironment
  source_snapshot_hash: string
  artifact_sha256: string
  created: boolean
  submission_guid: string
  variable_symbol: string
}

export interface PayrollJmhzIsdsRecipient {
  environment: PayrollJmhzTransportEnvironment
  box_id: string
  name: string
  note: string
}

export interface PayrollJmhzIsdsEnqueueResult {
  outbox_id: number
  created: boolean
  environment: PayrollJmhzTransportEnvironment
  recipient: PayrollJmhzIsdsRecipient
  subject: string
  sender_ident: string
  attachment: {
    filename: string
    mime: string
    sha256: string
    bytes: number
  }
  transport: {
    automatic: boolean
    /**
     * `mobile_key` = odešle se z aplikace, ale až po potvrzení relace
     * v Mobilním klíči — jiný stav než „nejde to" (`manual_upload`).
     */
    channel: 'gateway' | 'mobile_key' | 'manual_upload'
    reason: string | null
  }
  response_hint: {
    subject_prefix: string
    attachment_prefix: string
    note: string
  }
}

/**
 * Druh nápravy nálezu, tedy místo v aplikaci, kam UI účetní pošle
 * (`JmhzBlockerCatalog::KINDS`).
 */
export type PayrollJmhzRemediationKind =
  | 'employment_terms'
  | 'employment_profile'
  | 'employment_identity'
  | 'registration'
  | 'employee_identity'
  | 'statutory_evidence'
  | 'opening_balances'
  | 'dependants'
  | 'absences'
  | 'averages'
  | 'time'
  | 'runs'
  | 'components'
  | 'ordinary_evidence'
  | 'employer_annual'
  | 'office'
  | 'annual_settlement'
  | 'deferred_income'
  | 'takeover'
  | 'workplace'
  | 'correction'
  | 'submission'
  | 'retry'
  | 'manual'
  | 'support'

export interface PayrollJmhzXmlDryRunBlocker {
  code: string
  entity_type: string
  entity_id: number | null
  attribute_ids: string[]
  /** Důvod česky ze serveru jako záloha, když kód nemá překlad. */
  reason?: string
  /** Důvod serveru je přesnější než obecný popisek kódu (konkrétní věta zdroje, údaj podle atributu). */
  reason_specific?: boolean
  action?: string
  message?: string | null
  remediation?: { kind: PayrollJmhzRemediationKind, field: string | null }
  /** Hromadná náprava pro více zaměstnanců se stejnou chybou zdrojové evidence. */
  bulk_remediation_path?: string | null
  /** Nález na vztahu nebo osobě, kvůli kterému lze vztah odložit z řádného hlášení. */
  deferrable?: boolean
  /**
   * Údaj hlášení čte ze schváleného mzdového běhu: po opravě údaje je potřeba
   * opravná revize běhu, jinak příprava hlášení čte dál starou hodnotu.
   */
  needs_revision?: boolean
}

/** Nález blokace zmrazení hlášení se jménem a odkazem na opravu. */
export interface PayrollJmhzFreezeBlocker extends PayrollJmhzXmlDryRunBlocker {
  /** Jméno zaměstnance nebo pracovního vztahu; `null` u nálezu bez osoby. */
  label: string | null
  /** Cesta v aplikaci, kde se údaj opravuje; `null` = není kam jít. */
  remediation_path: string | null
  /** Mzdové běhy měsíce, kde se po opravě údaje otevírá oprava běhu; `null` = revize není potřeba. */
  revision_path?: string | null
  /**
   * `true` = údaj je v evidenci už opravený a zbývá jen opravná revize,
   * `false` = nejdřív opravit údaj, `null` = server to neumí posoudit.
   */
  fixed_in_source?: boolean | null
}

/**
 * Proč hlášení JMHZ za období teď nejde připravit (zmrazit) ani odeslat:
 * období ještě neskončilo (`available_from` říká, od kdy to půjde), nebo
 * ročník hlášení aplikace ještě sestavit neumí. Účetní to vlastními údaji
 * neodstraní, proto se podle toho akce zneaktivní.
 */
export interface PayrollJmhzPreparationGate {
  code: 'jmhz_period_not_finished' | 'jmhz_spec_version_unavailable' | string
  message: string
  available_from: string | null
}

/** Vztahy vynechané z hlášení (odložené) a co to znamená pro kontroly. */
export interface PayrollJmhzDryRunDeferred {
  purpose: 'deferral' | 'correction_scope'
  deferral_ids: number[]
  employment_ids: number[]
  employee_ids: number[]
  summary_excluded_employee_ids: number[]
  blockers: PayrollJmhzXmlDryRunBlocker[]
  /** Propustné kontroly součtu formulářů, jejichž varování je při odložení očekávané. */
  expected_warning_control_ids: number[]
}

export type PayrollJmhzDeferralState =
  | 'pending'
  | 'omitted'
  | 'to_complete'
  | 'completing'
  | 'completed'
  | 'revoked'
  | 'stale'

export interface PayrollJmhzDeferral {
  id: number
  row_version: number
  status: 'active' | 'revoked'
  state: PayrollJmhzDeferralState
  run_id: number
  source_revision_id: number
  revision_no: number | null
  office_id: number | null
  employee_id: number
  employee_name: string | null
  employment_id: number
  reason: string
  blocker_codes: string[]
  created_at: string
  created_by: number
  revoked_at: string | null
  revoke_reason: string | null
  regular_submission_id: number | null
  regular_status: string | null
  correction_submission_id: number | null
  correction_status: string | null
  can_revoke: boolean
  can_complete: boolean
}

export interface PayrollJmhzDeferralList {
  environment: 'test' | 'production'
  run_id: number
  period_start: string
  due_on: string
  overdue: boolean
  open_count: number
  /** Odložení starší revize, která lze převzít do aktuální. */
  carry_over_count?: number
  /** Odložení čekající na doplnění opravným hlášením. */
  completable_count?: number
  deferrals: PayrollJmhzDeferral[]
}

/** Odkud lze z chyby zmrazení odložit dotčené osoby jedním rozhodnutím. */
export interface PayrollJmhzDeferralContext {
  preparation_id: number
  environment: 'test' | 'production'
  office_id: number | null
  /** `null` = všechny osoby s nálezem, který lze odložit. */
  employment_ids: number[] | null
  count: number
  firm_blocker_count?: number
}

export interface PayrollJmhzBulkDeferral {
  created: boolean
  deferral_ids: number[]
  source_revision_id: number
  employment_ids: number[]
  people: { employee_id: number, office_id: number | null, employment_ids: number[], blocker_codes: string[] }[]
  firm_blocker_count: number
}

export interface PayrollJmhzDeferralCarryOver {
  created: boolean
  deferral_ids: number[]
  employment_ids: number[]
  source_revision_id: number
}

export interface PayrollJmhzDeferralCompleteAll {
  submissions: PayrollJmhzCorrectiveSubmission[]
  completed_employment_ids: number[]
  still_blocked_employment_ids: number[]
  preparation_id: number
}

export interface PayrollJmhzDeferralCreated {
  created: boolean
  deferral_ids: number[]
  employee_id: number
  employment_ids: number[]
  office_id: number | null
  source_revision_id: number
  blocker_codes: string[]
}

/**
 * `not_evaluable` a `unverifiable` se nesmí slít: první znamená, že kontrolu
 * lokálně vyhodnotit NELZE (rozhodne až protokol ČSSZ) a odeslání nebrání,
 * druhé že vyhodnotit ji lze, ale chybí předpoklad — a odeslání brání.
 * Backend je rozlišuje v `JmhzControlOutcome` a `counts` klíčuje všemi.
 */
export type PayrollJmhzControlOutcome =
  | 'passed'
  | 'failed'
  | 'not_applicable'
  | 'not_evaluable'
  | 'unverifiable'
  | 'unimplemented'

export interface PayrollJmhzControlFinding {
  control_id: number
  name: string
  outcome: PayrollJmhzControlOutcome
  scope: string
  passability: 'blocking' | 'passable' | 'unavailable'
  technical: boolean
  part: string
  form_ordinal: number | null
  message: string
  attribute_ids: string[]
  error_code: number | null
}

export interface PayrollJmhzControlReport {
  schema_reference: string
  catalog_key: string
  catalog_manifest_sha256: string
  submittable: boolean
  counts: Record<PayrollJmhzControlOutcome, number>
  deviations: { control_id: number, reason: string }[]
  blocking: PayrollJmhzControlFinding[]
  warnings: PayrollJmhzControlFinding[]
  coverage_gaps: PayrollJmhzControlFinding[]
  evaluated: PayrollJmhzControlFinding[]
}

export interface PayrollJmhzXmlDryRun {
  status: 'blocked' | 'dry_run_valid' | 'dry_run_incomplete'
  preparation_id: number
  /** Proč hlášení za období zatím nejde zmrazit; `null` = jde. */
  preparation_gate?: PayrollJmhzPreparationGate | null
  /** Obsah prošel; nepropustné vady plynou jen z toho, že období ještě neskončilo. */
  waiting_for_period_end?: boolean
  /** Kontroly, které u neskončeného období selžou jen kvůli dnešnímu datu. */
  date_only_control_ids?: number[]
  blockers: PayrollJmhzXmlDryRunBlocker[]
  deferred?: PayrollJmhzDryRunDeferred | null
  /** Nad 1500 formulářů dílčí balíky hlášení; do 1500 prázdné. */
  packages?: {
    ordinal: number
    xml: string
    xml_sha256: string
    submittable: boolean
    blocking: PayrollJmhzControlFinding[]
  }[]
  controls?: PayrollJmhzControlReport
  deadline?: {
    period_start: string
    earliest_submission_on: string
    due_on: string
    calendar_basis: string
    ruleset_id: string
  } | null
  xml?: string
  xml_sha256?: string
  schema?: {
    package_key: string
    data_version: string
    bundle_sha256: string
    document_sha256: string
  }
  official_submission: {
    supported: false
    reason_code: string
    reason: string
  }
}

/** PREZEC26 = částečné přihlášení před nástupem, REGZEC25 = plná registrace. */
export type PayrollRegistrationAgenda = 'PREZEC26' | 'REGZEC25'

export interface PayrollRegistrationDeadline {
  earliest_registration_on: string
  due_on: string
  calendar_basis: string
  ruleset_id: string
  /** `false` = lhůta se podle dnešních pravidel neodvozuje (nástup před 1. 7. 2026). */
  derived?: boolean
  notice?: string | null
  /** `false` = podání zákonnou lhůtu nemá (storno A8 z jiného důvodu), `due_on` je jen milník. */
  statutory?: boolean
}

export interface PayrollRegistrationEmployerDeadline {
  earliest_registration_on: string
  due_on: string
  deemed_employer_from: string
  no_show_notification_due_on: string
  calendar_basis: string
  ruleset_id: string
}

export interface PayrollRegistrationPreview {
  employment_id: number
  agenda_code: PayrollRegistrationAgenda
  interaction: string
  action_code: number
  xml: string
  xml_sha256: string
  /** Test XML: náhled ověřil XML proti připnutému XSD ČSSZ (nevalidní XML náhled odmítne). */
  schema_validation?: { valid: boolean; schema_version: string }
  deadline: PayrollRegistrationDeadline
  employer_registration: PayrollRegistrationEmployerDeadline | null
  /** Neblokující upozornění (zástupný variabilní symbol zaměstnavatele…). */
  warnings?: PayrollRegistrationPreviewWarning[]
  official_submission: { supported: false, reason: string }
  /**
   * Český zaměstnanec před nástupem: zaměstnavatel volí mezi částečným
   * přihlášením (P1, výchozí) a plnou registrací A1 (`registration_mode=full`).
   */
  before_start_choice?: boolean
}

/** Kam vede proklik z hlášky přípravy registrace (a jejích upozornění). */
export type PayrollRegistrationProblemTarget = 'person' | 'employer_settings'

export interface PayrollRegistrationPreviewWarning {
  code: string
  field: string
  message: string
  target: PayrollRegistrationProblemTarget
}

/**
 * Jeden chybějící údaj z odmítnuté přípravy registrace
 * (`error.problems` u kódu `registration_data_incomplete`). Server je vrací
 * všechny najednou; `panel` + `field` je adresa pole na kartě osoby.
 */
export interface PayrollRegistrationMissingItem {
  field: string
  label: string
  message: string
  panel: string | null
  target: PayrollRegistrationProblemTarget
}

/** `full` = plná registrace A1 před nástupem místo výchozího P1. */
export type PayrollRegistrationMode = 'auto' | 'full'

/**
 * Doplňující volby registrace. `startNotKnownInAdvance`: zaměstnanec začal
 * pracovat bez předchozího ohlášení, lhůta je osm dnů od prvního plnění
 * (§ 19 odst. 1 písm. b) zákona č. 323/2025 Sb.).
 */
export interface PayrollRegistrationOptions {
  startNotKnownInAdvance?: boolean
  /** Připravit znovu: nová věta ze stejné události místo zastaralého podání. */
  replacesSubmissionId?: number | null
}

export interface PayrollRegistrationCurrent {
  submission_id: number
  period_start?: string | null
  agenda_code: string
  status: string
  created_at: string
  submitted_at: string | null
  /** Podání už opustilo frontu (odesláno, zpracováno nebo přijato). */
  sent: boolean
}

export interface PayrollRegistrationSubmission {
  submission_id: number
  obligation_id: number
  part_id: number
  artifact_id: number
  /** Nejdál `ready`. „Připraveno" není „přihlášeno". */
  status: string
  row_version: number
  environment: string
  agenda_code: PayrollRegistrationAgenda
  interaction: string
  artifact_sha256: string
  created: boolean
  /**
   * Připravená změna nebo oprava bez data skončení ve formátu REGZEC25, kterou
   * ČSSZ od 24. 12. 2026 odmítne. Místo odeslání se nabízí Připravit znovu.
   */
  vintage_expired?: boolean
  /** Podání, které nová věta nahradila (zrušené jako `cancelled_in_time`). */
  replaced_submission_id?: number | null
  deadline: PayrollRegistrationDeadline
  before_start_choice?: boolean
}

export interface PayrollRegistrationA1Address {
  street: string | null
  house_number: string | null
  orientation_number: string | null
  city: string | null
  postal_code: string | null
  country_code: string | null
  ruian_point: string | null
}

export interface PayrollRegistrationA1TaxResidency {
  country_code: string | null
  identifier_type: string | null
  identifier: string | null
  residence_address: PayrollRegistrationA1Address | null
}

export interface PayrollRegistrationA1Employment {
  activity_code: string | null
  relationship_detail_code: string | null
  actual_start_on: string | null
  contract_start_on: string | null
  small_scale: boolean | null
  employment_status_code: string | null
  work_mode_code: string | null
  continuous_operation: boolean | null
  prevailing_workplace_code: string | null
  expected_workplaces: string | null
  contract_workplace: string | null
  workplace_city: string | null
  workplace_municipality_code: string | null
  profession_code: string | null
  required_education_code: string | null
  position_name: string | null
  leadership: boolean | null
}

export interface PayrollRegistrationA1Pension {
  type_code: string | null
  received_from: string | null
  early_retirement: boolean
  reduced_retirement_age: boolean
}

export interface PayrollRegistrationA1HealthRestriction {
  type_code: string | null
  from: string | null
  to: string | null
}

export interface PayrollRegistrationA1Facts {
  highest_education_code: string | null
  disability_card: boolean
  health_restrictions: PayrollRegistrationA1HealthRestriction[]
}

export interface PayrollRegistrationA1ForeignLegislation {
  applies: boolean
  country_code: string | null
}

export interface PayrollRegistrationA1ProofIdentity {
  type_code: string | null
  number: string | null
  foreign_issuer: string | null
  country_code: string | null
}

export interface PayrollRegistrationA1ForeignWorker {
  free_access: boolean | null
  free_access_reason_code: string | null
  permit_type_code: string | null
  issuing_labour_office_code: string | null
  permit_identifier: string | null
  permit_from: string | null
  permit_to: string | null
  /** REGZEC27 (nástup od 1. 1. 2027), ID 10568 a 10569. */
  stay_valid_from?: string | null
  stay_valid_to?: string | null
}

export interface PayrollRegistrationA1Attachment {
  name: string | null
  description: string | null
  data_base64: string
}

/** Cizozemský nositel pojištění (`forin`); povinný u druhu činnosti „N". */
export interface PayrollRegistrationA1ForeignInsurance {
  /** P = poslední, S = současný nositel. */
  current: string | null
  name: string | null
  street: string | null
  house_number: string | null
  orientation_number: string | null
  postal_code: string | null
  city: string | null
  country_code: string | null
  identifier: string | null
  sector: string | null
}

export interface PayrollRegistrationA1ProfilePayload {
  effective_on: string
  row_version: number
  permanent_address: PayrollRegistrationA1Address
  tax_residency: PayrollRegistrationA1TaxResidency | null
  employment: PayrollRegistrationA1Employment
  pension: PayrollRegistrationA1Pension | null
  health_insurance_code: string | null
  facts: PayrollRegistrationA1Facts | null
  foreign_legislation: PayrollRegistrationA1ForeignLegislation | null
  proof_identity: PayrollRegistrationA1ProofIdentity | null
  foreign_worker: PayrollRegistrationA1ForeignWorker | null
  czech_residence_address: PayrollRegistrationA1Address | null
  contact_address: PayrollRegistrationA1Address | null
  attachments: PayrollRegistrationA1Attachment[]
  /** Jen varianta OST; server klíč nevrací, dokud oddíl není vyplněný. */
  foreign_insurance?: PayrollRegistrationA1ForeignInsurance | null
}

/** Vada, na které by přísné sestavení A1 padlo, i s cestou k poli. */
export interface PayrollRegistrationA1Problem {
  field: string | null
  code: string
  message: string
  /** Jazykově nezávislý tvar hlášky (missing, too_long, digits, country, date, status_*). */
  message_key?: string | null
  params?: Record<string, string | number>
}

export interface PayrollRegistrationA1Profile extends PayrollRegistrationA1ProfilePayload {
  reference_hash: string
  created_at: string
  created: boolean
  /** `draft` = uloženo rozpracované, `verified` = prošlo přísnou kontrolou. */
  status: 'draft' | 'verified'
  problems: PayrollRegistrationA1Problem[]
}

export interface PayrollRegistrationA1Check {
  complete: boolean
  problems: PayrollRegistrationA1Problem[]
  warnings?: PayrollRegistrationWarning[]
}

/** Chybějící údaj, který se z kmenových dat odvodit nedá. */
export interface PayrollRegistrationA1DraftGap {
  field: string
  message: string
}

/**
 * Údaj, který má formulář jinak než kmenová data.
 *
 * Slouží dvěma věcem: nabídce zápisu zpátky do kmenových dat (`writeback`,
 * vždy) a upozornění, že ODESLANÁ registrace nese jinou hodnotu, než jaká dnes
 * platí (`diverged`, jen po odeslání).
 */
export interface PayrollRegistrationA1DraftDivergence {
  field: string
  /** Lidský název údaje — v UI se nikdy neukazuje název sloupce. */
  label: string
  stored: string | null
  suggested: string | null
  /** Dá se hodnota zapsat zpátky do kmenových dat? */
  writable: boolean
  /** Věta „proč to nejde"; `null` u zapsatelného údaje. */
  reason: string | null
}

/** Výsledek zápisu do kmenových dat: co se zapsalo a co ne a proč. */
export interface PayrollRegistrationA1MasterDataResult {
  written: { field: string, label: string, value: string | null }[]
  skipped: { field: string, label: string, reason: string }[]
  view: PayrollRegistrationA1View
}

export interface PayrollRegistrationA1Draft {
  effective_on: string
  row_version: number
  citizenship_country_code: string | null
  foreigner: boolean
  variant: string | null
  variant_error: string | null
  suggested: PayrollRegistrationA1ProfilePayload
  sources: Record<string, string>
  missing: PayrollRegistrationA1DraftGap[]
  /** Odešla za tenhle vztah registrace? Rozpracovaný profil nic nehlásí. */
  submitted: boolean
  /** Rozdíly proti kmenovým datům, nabídnuté k zápisu zpátky. */
  writeback: PayrollRegistrationA1DraftDivergence[]
  /** Totéž, ale jen u ODESLANÉ registrace — podklad pro upozornění na A3. */
  diverged: PayrollRegistrationA1DraftDivergence[]
  /** Zaměstnavatel na chráněném trhu práce — jen tam se vyplňuje 10258. */
  protected_labor_market?: boolean
}

export interface PayrollRegistrationA1View {
  profile: PayrollRegistrationA1Profile | null
  draft: PayrollRegistrationA1Draft
  warnings?: PayrollRegistrationWarning[]
}

export type PayrollRegistrationEventInteraction =
  | 'termination'
  | 'change'
  | 'correction'
  | 'variable_symbol_transfer'
  | 'czech_legislation_start'
  | 'czech_legislation_end'
  | 'cancellation'

export interface PayrollRegistrationEvent {
  id: number
  employment_id: number
  environment: PayrollJmhzTransportEnvironment
  interaction: PayrollRegistrationEventInteraction
  action_code: 2 | 3 | 4 | 5 | 6 | 7 | 8
  effective_on: string
  source_kind: string
  source_reference: string
  snapshot_fingerprint: string
  approved_at: string
  consumed: boolean
  created: boolean
}

/**
 * Druh povinnosti, kterou detekce našla.
 *
 * Změna kódu zdravotní pojišťovny vyrábí OBĚ: hlášení do registru pojištěnců
 * i oznámení pojišťovnám podle § 10 odst. 1 písm. b) zákona č. 48/1997 Sb.
 * JMHZ tu druhou nenahrazuje.
 */
export type PayrollRegistrationChangeDuty = 'regzec_change' | 'health_insurer_change'

export interface PayrollRegistrationChangeFinding {
  path: string
  group: string
  action_code: number
  /** Hodnoty citlivých údajů se z API nevracejí — `from`/`to` jsou pak `null`. */
  sensitive: boolean
  from: string | null
  to: string | null
}

export interface PayrollRegistrationChangeProposal {
  id: number
  duty_kind: PayrollRegistrationChangeDuty
  action_code: number | null
  status: string
  detected_on: string
  /** Navržená platnost změny (začátek nové verze jména, jinak den zjištění). */
  effective_on?: string
  due_on: string
  deadline_source: string
  deadline_ruleset_id: string
  findings: PayrollRegistrationChangeFinding[]
  changes: Record<string, unknown>
  unsupported: { path: string; reason_code: string }[]
  /** Dá se splnit jedním kliknutím jako událost A3. */
  fileable: boolean
  created: boolean
}

export interface PayrollRegistrationChangeDetection {
  as_of: string
  reason_code: string | null
  proposals: PayrollRegistrationChangeProposal[]
  /** Hlásitelné údaje, ke kterým aplikace nemá zmrazený výchozí stav. */
  without_baseline: Record<string, string>
}

export interface PayrollRegistrationPensionPeriodInput {
  from: string
  to: string
}

/** Vztah přihlášený dřív (ONZ), u kterého chybí nebo čeká dohlášení A3. */
export interface PayrollRegistrationCompletionCandidate {
  employment_id: number
  employee_id: number
  employee_name: string
  code: string
  relation_type: string
  status: string
  start_date: string | null
  end_date: string | null
  /** Stav profilu A1, ze kterého se dohlášení skládá; `null` = profil chybí. */
  profile_status: 'draft' | 'verified' | null
  profile_effective_on: string | null
  completion_event_id: number | null
  completion_effective_on: string | null
  completion_submission_id: number | null
  completion_submission_status: string | null
  /**
   * Dohlášení vyřídil předchozí program: `registration` = odeslaná registrace
   * v historii podání předchozím programem, `deadline` = lhůta uplynula před
   * začátkem vedení mezd v MyÚčtu.
   */
  predecessor_reason?: 'registration' | 'deadline' | null
  predecessor_submission_id?: number | null
  predecessor_submitted_at?: string | null
  predecessor_action?: 'A1' | 'A3' | null
  predecessor_program?: string | null
}

export interface PayrollRegistrationCompletionCandidates {
  items: PayrollRegistrationCompletionCandidate[]
  today: string
}

export interface PayrollRegistrationCompletionResult {
  effective_on: string
  completion: 'full' | 'minimal'
  results: Array<{
    employment_id: number
    status: 'prepared' | 'failed'
    event_id: number | null
    submission_id: number | null
    created: boolean
    code: string | null
    message: string | null
  }>
}

/** Vztah, který potřebuje přihlášku REGZEC A1 (hromadná příprava). */
export interface PayrollRegistrationA1Candidate {
  employment_id: number
  employee_id: number
  employee_name: string
  code: string
  relation_type: string
  status: string
  start_date: string | null
  end_date: string | null
  profile_status: 'verified' | 'draft' | 'missing'
  complete: boolean
  problems: Array<{ field: string | null, code: string, message: string }>
  after_pre_registration: boolean
  deadline: {
    earliest_registration_on: string
    due_on: string
    derived: boolean
    overdue: boolean
    /** Okno přihlášky se ještě neotevřelo; půjde podat od `earliest_registration_on`. */
    too_early?: boolean
  } | null
  warnings: Array<{
    code: string
    employment_id: number
    employment_code: string
    message: string
  }>
}

export interface PayrollRegistrationA1Candidates {
  items: PayrollRegistrationA1Candidate[]
  from: string
  to: string
  today: string
}

export interface PayrollRegistrationA1BatchResult {
  results: Array<{
    employment_id: number
    status: 'prepared' | 'skipped'
    submission_id: number | null
    agenda_code: string | null
    created: boolean
    code: string | null
    message: string | null
  }>
}

export interface PayrollRegistrationA1Defaults {
  work_mode_code?: string | null
  continuous_operation?: boolean | null
  workplace_city?: string | null
  position_name?: string | null
  leadership?: boolean | null
  profession_code?: string | null
  highest_education_code?: string | null
}

export interface PayrollRegistrationA1DefaultsResult {
  results: Array<{
    employment_id: number
    status: 'verified' | 'draft' | 'skipped' | 'failed'
    changed: string[]
    message: string | null
    problems: Array<{ field: string | null, code: string, message: string }>
  }>
  counts: Record<'verified' | 'draft' | 'skipped' | 'failed', number>
}

/** Varování před podáním, které podání neblokuje (překryv 603/604). */
export interface PayrollRegistrationWarning {
  code: string
  field: string
  message: string
  employment_id: number
}

export interface PayrollRegistrationEventInput {
  environment: PayrollJmhzTransportEnvironment
  interaction: PayrollRegistrationEventInteraction
  effective_on: string
  source_reference?: string
  /** A3 dohlášení údajů z profilu A1: celý profil, nebo jen co ONZ nevedla. */
  completion?: 'full' | 'minimal'
  ended_by_death?: boolean
  /** Schválení A2 s výjimkou bez přijatého opravného JMHZ (důvod aspoň 10 znaků). */
  jmhz_corrections_override_reason?: string
  unemployment?: {
    mode?: 'provided' | 'not_provided_2' | 'not_provided_3'
    early_termination_reason?: string
    average_net_earnings?: string
    pension_periods?: PayrollRegistrationPensionPeriodInput[]
    employment_type?: '1' | '2' | '3' | '4'
    termination_reason?: string
    service_termination_reason?: string
    entitlement?: boolean
    paid_in_full?: boolean
    replacement?: string
    golden_handshake?: string
    severance_pay?: string
    disposal?: string
  }
  changes?: Record<string, unknown>
  corrections?: Record<string, unknown>
  discovered_on?: string
  /** A3: den, kdy se zaměstnavatel o změně dozvěděl (začátek osmidenní lhůty). */
  learned_on?: string
  source_submission_id?: number
  new_variable_symbol?: string
  foreign_insurance?: {
    current: 'P' | 'S'
    name: string
    country_code: string
    identifier?: string
    street?: string
    house_number?: string
    orientation_number?: string
    postal_code?: string
    city?: string
    sector?: string
  }
  /** A8: `true` = nenastoupil (8 dnů), `false` = jiný důvod se zdůvodněním v příloze. */
  not_started?: boolean
  explanation_attachment?: {
    name: string
    description: string | null
    data_base64: string
  }
  /**
   * A2 u zaměstnance převzatého z ONZ bez A3: OIČ a ID PPV ověřené proti
   * Seznamu zaměstnanců na ePortálu ČSSZ (ručně zapsaná čísla).
   */
  identifiers_verified_in_cssz_list?: boolean
}

/** Ručně spuštěný VREP přenos jedné zmrazené PREZEC/REGZEC registrace. */
export interface PayrollRegistrationTransportResult {
  agenda_code: PayrollRegistrationAgenda
  submission_class: 'CSSZ_PREZEC' | 'CSSZ_REGZEC'
  payload_sha256: string
  attempt: PayrollJmhzTransportAttempt
  acknowledgement: PayrollJmhzTransportAcknowledgement | null
  /** `true` až po načtení protokolu o zpracování z ČSSZ. */
  settled: boolean
}

export interface PayrollRegistrationTransportStatus {
  agenda_code: PayrollRegistrationAgenda
  submission_class: 'CSSZ_PREZEC' | 'CSSZ_REGZEC'
  attempt: PayrollJmhzTransportAttempt | null
}

/** Formuláře ČSSZ odesílané přes VREP mimo JMHZ a registrace. */
export type PayrollCsszFormAgenda = 'NEMPRI' | 'HZUPN' | 'OZUSPOJ'

export interface PayrollCsszFormTransportResult {
  agenda_code: PayrollCsszFormAgenda
  submission_class: 'CSSZ_NEM_PRI' | 'CSSZ_OZUSPOJ'
  form: 'NEMPRI25' | 'HZUPN20' | 'OZUSPOJ23'
  payload_sha256: string
  attempt: PayrollJmhzTransportAttempt
  acknowledgement: PayrollJmhzTransportAcknowledgement | null
  settled: boolean
  /** Protokol ČSSZ je uložený u podání, výsledek se zapisuje ručně. */
  manual_review: boolean
}

export interface PayrollCsszFormTransportStatus {
  agenda_code: PayrollCsszFormAgenda
  submission_class: 'CSSZ_NEM_PRI' | 'CSSZ_OZUSPOJ'
  form: 'NEMPRI25' | 'HZUPN20' | 'OZUSPOJ23'
  attempt: PayrollJmhzTransportAttempt | null
}

export interface PayrollCsszFormTransportPoll {
  attempt: PayrollJmhzTransportAttempt
  acknowledgement: PayrollJmhzTransportAcknowledgement | null
  settled: boolean
  manual_review: boolean
}

export interface PayrollRegzelProfile {
  supplier_id: number
  social_enterprise: boolean
  employment_agency: boolean
  protected_labor_market: boolean
  tax_office_code: string | null
  tax_office_workplace_code: string | null
  payer_reference_number: string | null
  is_complete: boolean
  evidence_confirmed_at: string
  row_version: number
  updated_at: string
}

export interface PayrollRegzelProfilePayload {
  row_version: number
  social_enterprise: boolean
  employment_agency: boolean
  protected_labor_market: boolean
  tax_office_code: string
  tax_office_workplace_code: string | null
  payer_reference_number: string | null
  evidence_confirmed: boolean
}

export interface PayrollRegzelProfileResponse {
  profile: PayrollRegzelProfile | null
  supplemental_preparation_available: boolean
  suggested_tax_office_workplace_code: string | null
}

/**
 * Evidenční list důchodového pojištění. `submission_status` je vždy
 * `prepared` — odeslání spouští člověk mimo tuhle obrazovku.
 */
export interface PayrollEldpPrepared {
  statement_id: number
  created: boolean
  statement_kind: 'annual' | 'termination'
  /** Typ tiskopisu: 01 roční/na výzvu, 02 při skončení, 51/52 opravný. */
  eldp_type?: string
  corrects_statement_id?: number | null
  section_count: number
  insurance_days: number
  excluded_days_total: number
  due_on: string
  earliest_submission_on: string
  obligation_id: number
  submission_id: number
  part_id: number
  artifact_id: number
  submission_status: string
  xml_sha256: string
  environment: PayrollRegzelEnvironment
}

export interface PayrollEldpStatement {
  id: number
  /** 1 = původní list, vyšší = opravný list. */
  statement_sequence?: number
  corrects_statement_id?: number | null
  statement_kind: 'annual' | 'termination'
  period_from: string
  period_to: string
  section_count: number
  insurance_days: number
  excluded_days_total: number
  deducted_days_total: number
  due_on: string
  earliest_submission_on: string
  xml_sha256: string
  payload: Record<string, unknown>
}

export interface PayrollEldpSupport {
  agenda_code: string
  evidence_schema: string
  submission_schema_available: boolean
  stops_at_status: string
  legal_basis: string
  annual_employer_duty: boolean
  last_annual_year: number
  deadline_rulesets: string[]
  /** Od kterého roku musí výzva nést vlastní lhůtu. */
  authority_request_due_on_required_from_year?: number
}

/**
 * Důchodové údaje zaměstnance k evidenčnímu listu. Všechny klíče se posílají
 * vždy, i prázdné: „nic jsem nezadala" a „důchod nepobírá" se jinak nedají
 * rozlišit.
 */
export interface PayrollEldpPensionStatus {
  /** Den dosažení důchodového věku, je-li do konce vykazovaného roku. */
  pension_age_reached_on: string | null
  /** Den, od kterého je zaměstnanec poživatelem předčasného starobního důchodu. */
  early_pension_from: string | null
  /** První měsíc výplaty starobního důchodu v plné výši, `RRRR-MM`. */
  full_pension_paid_from: string | null
  /** Účast na důchodovém pojištění v cizině. */
  foreign_insurance: boolean
}

/**
 * Přípustnost samostatného evidenčního listu pro zvolený vztah a rok.
 *
 * `routine` je pravdivé jen u let, kdy roční evidenční list zaměstnavatele
 * opravdu existoval. Od roku 2026 je každá povolená cesta výjimka, kterou
 * spouští událost (skončení zaměstnání, výzva úřadu), ne konec roku.
 */
export interface PayrollEldpEligibility {
  allowed: boolean
  routine: boolean
  reason: string
  rule: string
  employment_end_date: string | null
  authority_request_available: boolean
  last_annual_year: number
}

export type PayrollEldpAuthorityStatus = 'submitted' | 'accepted'

export interface PayrollEldpManualEvidence {
  id: number
  statement_id: number
  obligation_id: number
  authority_status: PayrollEldpAuthorityStatus
  confirmation_document_id: number
  confirmation_sha256: string
  confirmation_byte_size: number
  confirmation_mime_type: string
  authority_reference: string
  confirmed_on: string
  recorded_by: number
  recorded_at: string | null
}

export interface PayrollEldpManualCompletionOverview {
  statement_id: number
  obligation_id: number
  obligation_status: string
  obligation_row_version: number
  submission_id: number
  local_submission_status: string
  evidence: PayrollEldpManualEvidence[]
}

export interface PayrollEldpManualCompletionResult extends PayrollEldpManualEvidence {
  created: boolean
  obligation_status: string
  obligation_row_version: number
  local_submission_status: string
  submission_id: number
}

export interface PayrollRegzelSnapshot {
  id: number
  environment: PayrollRegzelEnvironment
  office_id: number
  document_type: 'REGZELDOPL25'
  interaction_code: 'supplemental_information'
  mapping_version: string
  xsd_version: string
  source_snapshot_hash: string
  xml_sha256: string
  xml_byte_size: number
  request_fingerprint?: string
  created_at?: string
  created?: boolean
}

export type PayrollBusinessDayRule = 'none' | 'previous_business_day' | 'next_business_day'
export type PayrollBalanceRoundingMode = 'exact_minor_units' | 'nearest_crown' | 'up_to_crown'
export type PayrollOptionalPolicyState = 'not_used' | 'manual_review' | 'configured'
export type PayrollDeliveryChannel = 'disabled' | 'employee_portal' | 'smime_email' | 'manual_handover'
export type PayrollPolicySourceKind = 'manual' | 'import' | 'migration' | 'system'

export interface PayrollEmployerPolicy {
  id: number
  supplier_id: number
  valid_from: string
  valid_to: string | null
  payday_day: number
  payday_month_offset: 0 | 1
  payday_business_day_rule: PayrollBusinessDayRule
  balance_rounding_mode: PayrollBalanceRoundingMode
  home_office_policy: PayrollOptionalPolicyState
  travel_expense_policy: PayrollOptionalPolicyState
  leave_entitlement_weeks: number
  pay_monthly_holiday_at_average?: boolean
  /**
   * Výchozí sazby zákonných příplatků § 114 až § 118 pro celou firmu
   * (migrace 1846). Procento v bázových bodech, pevná částka v haléřích za
   * hodinu — u jednoho druhu vždy jen jedno z obojího.
   *
   * `null` znamená „firma výchozí sazbu nemá": vztah bez vlastního sjednání
   * pak dostane zákonné minimum. Sjednání na vztahu má přednost vždycky.
   */
  overtime_rate_bp: number | null
  holiday_rate_bp: number | null
  night_rate_bp: number | null
  weekend_rate_bp: number | null
  difficult_environment_rate_bp: number | null
  overtime_fixed_hourly_minor: number | null
  holiday_fixed_hourly_minor: number | null
  night_fixed_hourly_minor: number | null
  weekend_fixed_hourly_minor: number | null
  difficult_environment_fixed_hourly_minor: number | null
  /**
   * Jediný přepínač automatiky, který něco dělá: schválená revize se zaúčtuje
   * sama. Vypnutý znamená „účetní si zaúčtování vyvolá sama", ne „neúčtuje se".
   * Automatický výpočet a automatická příprava plateb tu bývaly taky, ale
   * nikdo je nečetl — přepínač přijde až s funkcí.
   */
  automatic_posting_enabled: boolean
  delivery_channel: PayrollDeliveryChannel
  delivery_verified_on: string | null
  source_kind: PayrollPolicySourceKind
  source_reference: string | null
  created_by: number | null
  updated_by: number | null
  row_version: number
  created_at: string
  updated_at: string
}

export type PayrollEmployerPolicyPayload = Omit<
  PayrollEmployerPolicy,
  'id' | 'supplier_id' | 'created_by' | 'updated_by' | 'created_at' | 'updated_at'
>

export type PayrollDimensionType = 'cost_center' | 'project' | 'activity'

export interface PayrollDimension {
  id: number
  supplier_id: number
  dimension_type: PayrollDimensionType
  code: string
  name: string
  valid_from: string
  valid_to: string | null
  is_active: boolean
  default_account_code: string | null
  /** Hodnota firemní dimenze (Firma → Dimenze), na kterou se mzdy účtují. */
  dimension_value_id: number | null
  created_by: number | null
  updated_by: number | null
  row_version: number
  created_at: string
  updated_at: string
}

/** Hodnota firemní dimenze, na kterou lze mzdovou dimenzi navázat. */
export interface PayrollCompanyDimensionValue {
  id: number
  type_id: number
  type_name: string
  type_kind: string
  code: string
  name: string
}

export type PayrollDimensionPayload = Omit<
  PayrollDimension,
  'id' | 'supplier_id' | 'created_by' | 'updated_by' | 'created_at' | 'updated_at'
>

export interface PayrollEmploymentDimension {
  id: number
  supplier_id: number
  employment_id: number
  dimension_id: number
  dimension_type: PayrollDimensionType
  dimension_code: string
  dimension_name: string
  /** Podíl vztahu na hodnotě v procentech; bez rozpadu 100. */
  share_percent: number
  valid_from: string
  valid_to: string | null
  created_by: number | null
  updated_by: number | null
  row_version: number
  created_at: string
  updated_at: string
}

export interface PayrollEmploymentDimensionPayload {
  dimension_id: number
  valid_from: string
  valid_to: string | null
  row_version?: number
}

/** Procentní rozpad vztahu mezi víc hodnot jednoho typu (součet 100 %). */
export interface PayrollEmploymentDimensionSplitPayload {
  dimension_type: PayrollDimensionType
  valid_from: string
  valid_to: string | null
  shares: { dimension_id: number; share_percent: number }[]
}

export interface PayrollDimensionCostReportDimension {
  type_id: number
  type_name: string
  value_id: number
  code: string
  name: string
}

export interface PayrollDimensionCostReportRow {
  employment_id: number | null
  employee_id: number | null
  employee_name: string | null
  employment_code: string | null
  cost_center: string | null
  dimensions: PayrollDimensionCostReportDimension[]
  wages_minor: number
  insurance_minor: number
  other_minor: number
  total_minor: number
  unallocated_reason?: 'employer_insurance_not_allocatable' | 'firm_level_cost' | null
}

export interface PayrollDimensionCostReport {
  year: number
  /** false = firma dimenze nepoužívá, report se nezobrazuje */
  enabled: boolean
  rows: PayrollDimensionCostReportRow[]
  by_dimension: {
    type_id: number | null
    type_name: string | null
    value_id: number | null
    code: string
    name: string
    total_minor: number
  }[]
  totals: { wages_minor: number; insurance_minor: number; other_minor: number; total_minor: number }
}

/**
 * Navazující agendy karty zaměstnance. Pořadí drží server (repository), aby se
 * rozcestník i souhrn řadily stejně a nedaly se rozejít.
 */
export type PayrollAgendaKey =
  | 'absences'
  | 'time'
  | 'quick_inputs'
  | 'statutory_evidence'
  | 'dependants'
  | 'components'
  | 'travel'
  | 'average_earnings'
  | 'deduction_agreements'
  | 'enforcement'
  | 'insolvency'
  | 'personnel_file'
  | 'documents'
  | 'annual_settlement'

export interface PayrollAgendaSummaryItem {
  key: PayrollAgendaKey
  /** Kolik záznamů agenda pro tenhle vztah (resp. osobu) vede. */
  count: number
  /** Datum posledního záznamu; `null` = agenda je prázdná. */
  last_on: string | null
  /** Souhrnná nebo poslední částka, kde má smysl; jinak `null`. */
  amount_minor: number | null
}

export interface PayrollEmploymentAgendaSummary {
  employment_id: number
  employee_id: number
  /** Chybí agendy, na které volající nemá oprávnění — ne nula, která by lhala. */
  agendas: PayrollAgendaSummaryItem[]
}

export interface PayrollSetupCheckItem {
  code: string
  /**
   * `pending` = kontrola nevyšla, ale nastavení neblokuje (nepovinná
   * připravenost). Chyběl tu a stránka pak u takové kontroly vypsala syrový
   * klíč překladu — viz `PayrollSetupCheckService::addCheck()`.
   */
  status: 'ok' | 'blocked' | 'pending'
  message: string
}

export interface PayrollSetupCheck {
  ready: boolean
  effective_on: string
  policy_id: number | null
  checks: PayrollSetupCheckItem[]
  blockers: string[]
}

export type PayrollInstitutionType =
  | 'social_security'
  | 'tax_office'
  | 'health_insurer'
  | 'statutory_insurance'
  | 'other_recipient'

export type PayrollInstitutionAccountSource =
  | 'official_registry'
  | 'official_document'
  | 'institution_notice'
  | 'user_verified'
  | 'imported'

export interface PayrollInstitutionAccount {
  id: number
  supplier_id: number
  institution_id: number
  institution_type: PayrollInstitutionType
  institution_code: string
  institution_name: string
  /**
   * Čitelné číslo účtu instituce. `null` jen u poškozeného nebo nedokončeného
   * záznamu — pak zbývá maskovaná podoba.
   */
  bank_account: string | null
  bank_account_masked: string
  currency_code: string
  variable_symbol: string | null
  specific_symbol: string | null
  constant_symbol: string | null
  valid_from: string
  valid_to: string | null
  source_kind: PayrollInstitutionAccountSource
  source_reference: string
  verified_on: string
  verified_by: number | null
  row_version: number
  created_at: string
  updated_at: string
  /**
   * Smazat jde jen účet, ze kterého se nikdy neplatilo. Vazbu nedrží cizí klíč
   * (příjemce si závazky nesou jako text), takže o ni rozhoduje server a
   * frontend se jeho verdiktem řídí — sám si ji dovodit neumí.
   */
  can_delete: boolean
  delete_blocker: PayrollDeleteBlocker | null
}

export interface PayrollInstitutionAccountCreatePayload {
  institution_type: PayrollInstitutionType
  institution_code: string
  institution_name: string
  bank_account: string
  currency_code: string
  variable_symbol: string | null
  specific_symbol: string | null
  constant_symbol: string | null
  valid_from: string
  valid_to: string | null
  source_kind: PayrollInstitutionAccountSource
  source_reference: string
  verified_on: string
}

export interface PayrollInstitutionAccountUpdatePayload {
  row_version: number
  /**
   * Kód instituce je klasifikace platebního cíle, ne obsah dokladu — jde
   * opravit, dokud se o účet neopírá závazek čekající na platbu. Číslo účtu,
   * typ instituce, měna a začátek platnosti neměnné zůstávají.
   */
  institution_code: string
  institution_name: string
  variable_symbol: string | null
  specific_symbol: string | null
  constant_symbol: string | null
  valid_to: string | null
  source_kind: PayrollInstitutionAccountSource
  source_reference: string
  verified_on: string
}

export type PayrollDocumentKind =
  | 'payslip'
  | 'payroll_sheet'
  | 'taxable_income_advance_certificate'
  | 'taxable_income_withholding_certificate'
  | 'employment_certificate'
  | 'average_earnings_certificate'
  | 'average_earnings_statement'
  | 'annual_settlement_result'
  | 'monthly_bundle'
  | 'wage_statement'

export type PayrollTaxCertificateKind = Extract<
  PayrollDocumentKind,
  | 'taxable_income_advance_certificate'
  | 'taxable_income_withholding_certificate'
>

export interface PayrollTaxCertificateGenerationPayload {
  supersedes_document_id: number | null
  correction_reason: string | null
}

/**
 * Souhrn doručení dokumentu — kdy byl předán osobně, kdy si ho účetní sama
 * stáhla, kdy odešlo externí oznámení a (nově) kdy odešel zabezpečený odkaz
 * a kdy si ho zaměstnanec sám vyzvedl.
 *
 * `self_downloaded_at` NENÍ totéž co `downloaded_at`: `downloaded_at` je
 * stažení ÚČETNÍ v aplikaci, `self_downloaded_at` je převzetí ZAMĚSTNANCEM
 * přes zabezpečený odkaz — smysluplná událost „převzato", kterou UI nesmí
 * s tou první plést.
 *
 * Volitelné (`item.delivery`): server ho posílá jen u dokumentu, který má
 * aspoň jednu doručovací událost.
 */
export interface PayrollDocumentDeliverySummary {
  handed_over_at: string | null
  downloaded_at: string | null
  external_notification_at: string | null
  secure_link_sent_at: string | null
  self_downloaded_at: string | null
  /** Stav posledního odkazu; `null`, když dokument žádný nedostal. */
  secure_link_state?: 'queued' | 'failed' | 'sent' | 'revoked' | 'expired' | null
  /** Odkaz čeká na další pokus, protože předchozí selhal. */
  secure_link_retrying?: boolean
}

export interface PayrollDocument {
  id: number
  run_id: number | null
  revision_id: number | null
  annual_revision_id?: number | null
  annual_revision_no?: number
  tax_year?: number
  purpose?: string
  revision_no?: number
  revision_status?: 'approved' | 'superseded'
  office_id?: number | null
  office_name?: string | null
  employee_id: number | null
  employee_name?: string | null
  employment_id?: number
  employment_end_date?: string
  employment_exit_revision_id?: number | null
  employment_exit_revision_no?: number
  document_kind: PayrollDocumentKind
  document_revision_no?: number
  supersedes_document_id?: number | null
  /** Nahradila ho novější verze. Počítá server, aby to platilo i přes stránkování. */
  superseded?: boolean
  file_sha256: string
  size_bytes: number
  mime_type: 'application/pdf' | 'application/zip'
  suggested_filename: string
  created_at: string
  delivery?: PayrollDocumentDeliverySummary
}

/** Stav fronty odeslání zabezpečeného odkazu (viz `PayrollDocumentDeliveryAction`). */
export type PayrollSecureLinkDispatchState = 'pending' | 'sending' | 'sent' | 'failed' | 'cancelled'

/**
 * Zabezpečený odkaz na osobní dokument, jak ho vidí ÚČETNÍ — bez tokenu a bez
 * URL. Samotný odkaz zná jen zaměstnanec ve své schránce, API ho záměrně
 * nikdy nevrací (viz `PayrollDocumentDeliveryAction`).
 */
export interface PayrollDocumentSecureLink {
  id: number
  document_id: number
  employee_id: number
  recipient_masked: string
  dispatch_state: PayrollSecureLinkDispatchState
  attempt_count: number
  last_error_code: string | null
  expires_at: string | null
  sent_at: string | null
  revoked_at: string | null
  first_downloaded_at: string | null
  last_downloaded_at: string | null
  download_count: number
  is_live: boolean
}

/** Důvod, proč server zabezpečené odeslání odmítl (409 `secure_delivery_blocked`). */
export type PayrollSecureDeliveryBlockedReason =
  | 'secure_delivery_disabled'
  | 'employer_channel_not_portal'
  | 'employer_channel_unverified'
  | 'employee_prefers_paper'
  | 'recipient_email_missing'
  | 'recipient_email_ambiguous'
  | 'document_not_personal'
  | string

export interface PayrollDocumentSecureLinkCreateResult {
  link_id: number
  created: boolean
  recipient_masked: string
  expires_at: string | null
}

/**
 * Výsledek hromadného rozeslání pásek revize. Nese jen počty a důvody
 * přeskočených osob — adresy ani odkazy server nevrací.
 */
export interface PayrollRevisionPayslipDeliveryResult {
  total: number
  queued: number
  already_queued: number
  skipped: {
    document_id: number
    employee_id: number
    employee_name: string
    reason: PayrollSecureDeliveryBlockedReason
    message: string
  }[]
}

export interface PayrollDocumentRevision {
  run_id: number
  revision_id: number
  revision_no: number
  status: 'approved' | 'superseded'
  office_id: number | null
  office_name: string | null
  /** Dávka dokumentů revize, která ještě běží nebo čeká ve frontě. */
  open_batch_id?: number | null
}

export interface PayrollDocumentList {
  period: string
  revisions: PayrollDocumentRevision[]
  items: PayrollDocument[]
  total: number
  limit: number
  offset: number
}

export interface PayrollAnnualDocumentList {
  year: number
  items: PayrollDocument[]
  total: number
  limit: number
  offset: number
}

export type PayrollPeriodExportScope = 'monthly' | 'annual'

export interface PayrollPeriodExport {
  id: number
  scope: PayrollPeriodExportScope
  period_start: string
  period_end: string
  file_sha256: string
  size_bytes: number
  suggested_filename: string
}

export type PayrollPeriodExportJobStatus =
  | 'queued'
  | 'processing'
  | 'retry_wait'
  | 'failed'
  | 'completed'

export type PayrollPeriodExportPartKind =
  | 'document'
  | 'submission_artifact'
  | 'submission_protocol'
  | 'payment_export'
  | 'archive'

/**
 * Průběh podle částí jobu. Části vznikají až prvním zpracováním, takže
 * `planned: false` / `total: null` znamená „plán ještě neexistuje" — ne nulu.
 */
export interface PayrollPeriodExportJobProgress {
  planned: boolean
  total: number | null
  completed: number
  failed: number
  pending: number
  current_part_kind: PayrollPeriodExportPartKind | null
}

export interface PayrollPeriodExportJob {
  id: number
  scope: PayrollPeriodExportScope
  period_start: string
  period_end: string
  status: PayrollPeriodExportJobStatus
  attempt_count: number
  available_at: string
  export_id: number | null
  last_error_code: string | null
  last_error_message: string | null
  created_at: string
  started_at: string | null
  completed_at: string | null
  progress?: PayrollPeriodExportJobProgress
}

export type PayrollYearCloseStatus = 'open' | 'closed'

export type PayrollYearCloseBlockerCode =
  | 'schema_unavailable'
  | 'missing_months'
  | 'takeover_months_missing'
  | 'open_corrections'
  | 'unfinished_runs'
  | 'open_submissions'
  | 'open_leave'
  | 'open_enforcement'
  | 'reconciliation_differences'

/**
 * Nález, který se ukáže, ale rok nedrží. `open_liabilities` = odvod bez
 * doloženého bankovního pohybu; příkaz odešel v den výplaty, výpis dorazí
 * o týdny později. Rozhodnutí zavřít rok patří účetní.
 */
export type PayrollYearCloseWarningCode = 'open_liabilities' | 'takeover_layers_mismatch' | 'takeover_start_estimated'

export interface PayrollYearCloseWarningItem {
  liability_id: number
  period: string
  liability_kind: string
  direction: 'outgoing' | 'incoming'
  employee_name: string | null
  currency_code: string
  amount_minor: number
  settled_minor: number
  uncovered_minor: number
}

export interface PayrollYearCloseWarning {
  code: PayrollYearCloseWarningCode
  count: number
  items: PayrollYearCloseWarningItem[]
  truncated: boolean
  /** Jen u `takeover_layers_mismatch`: rozdíly počátečních stavů a převzatých mezd. */
  differences?: TakeoverLayerDifference[]
  opening_only?: TakeoverLayerOneSided[]
  takeover_only?: TakeoverLayerOneSided[]
  /** Jen u `takeover_start_estimated`: vztahy s nástupem odhadnutým z hlášení. */
  estimated_starts?: TakeoverEstimatedStart[]
}

export interface PayrollYearCloseBlocker {
  code: PayrollYearCloseBlockerCode
  runs?: Array<{ run_id: number; office_id: number | null; office_name: string | null; period: string; status: string }>
  truncated?: boolean
  count?: number
  months?: string[]
  tables?: string[]
  /** Jen u `takeover_months_missing`: komu chybí převzaté úhrny a za které měsíce. */
  people?: TakeoverGap[]
}

export interface PayrollYearClose {
  id: number | null
  supplier_id: number
  calendar_year: number
  status: PayrollYearCloseStatus
  row_version: number
  closed_at: string | null
  closed_by: number | null
  reopened_at: string | null
  reopened_by: number | null
  created_at: string | null
  updated_at: string | null
}

export interface PayrollYearCloseStatusResponse {
  closure: PayrollYearClose
  blockers: PayrollYearCloseBlocker[]
  warnings?: PayrollYearCloseWarning[]
}

export interface PayrollAnnualReportMonth {
  period: string
  approved_revision_count: number
  headcount: number
  gross_minor: number | null
  employer_cost_minor: number | null
}

export interface PayrollAnnualReport {
  year: number
  totals: {
    approved_revision_count: number
    headcount_person_months: number
    gross_minor: number | null
    employer_cost_minor: number | null
  }
  months: PayrollAnnualReportMonth[]
}

/* ── Roční vyúčtování daně (DPZVD6, DPSVD2) ───────────────────────────────── */

/** Typ vyúčtování: řádné, řádné-opravné, dodatečné, dodatečné-opravné. */
export type PayrollTaxStatementVariant = 'B' | 'O' | 'D' | 'E'

export type PayrollTaxStatementForm = 'dpzvd6' | 'dpsvd2'

/** Část I. vyúčtování zálohové daně — sloupce v celých korunách. */
export interface PayrollDependentActivityMonth {
  month: number
  headcount: number
  /** Úhrny měsíce jsou z počátečních stavů převzatých z předchozího programu. */
  taken_over?: boolean
  advance_due: number
  advance_withheld: number
  prescribed: number
  annual_overpayment: number
  bonus_paid: number
  /** Sl. 8 = sl. 4 + sl. 5. */
  adjustments: number
  /** Sl. 9 = sl. 1 − sl. 3 − sl. 4 − sl. 5; může být záporná. */
  settled_amount: number
  correction_difference: number
  remitted: number
}

export interface PayrollTaxStatementWorkplace {
  municipality_code: string | null
  municipality_name: string | null
  district_name: string | null
  headcount: number
}

export interface PayrollDependentActivityStatement {
  form_code: 'dpzvd6'
  year: number
  variant: PayrollTaxStatementVariant
  months: PayrollDependentActivityMonth[]
  total: Omit<PayrollDependentActivityMonth, 'month' | 'headcount' | 'taken_over'>
  annual_overpayment_total: number
  annual_bonus_top_up_total: number
  overpayment_payouts: { month: number; amount: number }[]
  workplaces: PayrollTaxStatementWorkplace[]
  /** Nenulový počet = povinná příloha č. 2, kterou aplikace neumí naplnit. */
  non_resident_count: number
  warnings: string[]
  /** Proč XML nejde sestavit (chybějící převzaté měsíce); prázdné = lze. */
  blockers?: string[]
  taken_over_months?: number[]
  /** U koho převzaté úhrny chybí — jen náhled, do tiskopisu nejde. */
  takeover_gaps?: TakeoverGap[]
}

/** Část I. vyúčtování srážkové daně — částky v HALÉŘÍCH (schéma má 2 des. místa). */
export interface PayrollWithholdingTaxMonth {
  month: number
  taken_over?: boolean
  tax_due_minor: number
  tax_withheld_minor: number
  due_with_return_minor: number
  declaration_linked_minor: number
  prescribed_minor: number
  /** Sl. 8a = sl. 1 − sl. 7. */
  settled_amount_minor: number
  correction_difference_minor: number
  remitted_minor: number
}

export interface PayrollWithholdingTaxStatement {
  form_code: 'dpsvd2'
  year: number
  variant: PayrollTaxStatementVariant
  /** 772 = příjmy fyzických osob, 771 = právnických. */
  income_kind: string
  months: PayrollWithholdingTaxMonth[]
  total: Omit<PayrollWithholdingTaxMonth, 'month' | 'taken_over'>
  /** Ř. 5 části II. = odvedeno − mělo být sraženo. Záporná = zbývá doplatit. */
  balance_minor: number
  warnings: string[]
  blockers?: string[]
  taken_over_months?: number[]
  takeover_gaps?: TakeoverGap[]
  /** Daň ze mzdy vyplacené mimo aplikaci; `null` = vedení mezd v tomto roce nezačíná. */
  prior_withholding?: {
    suggested_month: number
    month: number | null
    amount_minor: number | null
  } | null
}

/** Srážková daň, kterou do DPSVD2 doplní uživatel (mzda vyplacená mimo aplikaci). */
export interface PayrollPriorWithholding {
  month: number
  amount_minor: number
}

export interface PayrollTaxStatementPreview {
  year: number
  statements: {
    dpzvd6: PayrollDependentActivityStatement | null
    dpsvd2: PayrollWithholdingTaxStatement
  }
}

/* ── Roční zúčtování záloh a daňového zvýhodnění (§ 38ch ZDP) ─────────────── */

/** Požádal poplatník o roční zúčtování? `unknown` NENÍ „nepožádal". */
export type PayrollAnnualSettlementRequestStatus =
  | 'unknown'
  | 'requested'
  | 'not_requested'
  | 'withdrawn'

/** Doklady od předchozích plátců daně (§ 38ch odst. 3). */
export type PayrollAnnualSettlementPriorEmployers =
  | 'unknown'
  | 'none'
  | 'all_documented'
  | 'missing'

/** Podá nebo je povinen podat přiznání? (§ 38g, § 38ch odst. 1 věta druhá) */
export type PayrollAnnualSettlementFilingObligation =
  | 'unknown'
  | 'none'
  | 'required'

/** Položky uplatňované až ročně (§ 38h odst. 6) — modul je neumí spočítat. */
export type PayrollAnnualSettlementAnnualClaims =
  | 'unknown'
  | 'none'
  | 'present'
  | 'present_unsupported'

export type PayrollAnnualSettlementCaregiverStatus = 'unknown' | 'none' | 'present'

export interface PayrollAnnualSettlementCaregiver {
  id?: number
  position?: number
  given_name: string
  family_name: string
  birth_date: string
  /** Leden až prosinec; A = uplatňoval(a), N = neuplatňoval(a). */
  months_mask: string
}

/** Jak zúčtování dopadlo. */
export type PayrollAnnualSettlementOutcome =
  | 'overpayment'
  | 'overpayment_below_threshold'
  | 'no_difference'
  | 'underpayment_not_withheld'

/**
 * Proč zúčtování provést nelze. Kód je klíč do slovníku
 * (`payroll.annual_settlement.blocker.*`), nikdy se nezobrazuje syrový.
 */
/*
 * `request_date_missing` a `prior_documents_date_missing` jsou neúplné
 * dvojice pole+datum. Dřív je odmítal konstruktor žádosti, takže se evidence
 * vůbec neuložila; teď se uloží a chybějící datum je překážka PROVEDENÍ — je
 * to jediné, čím se doloží lhůta podle § 38ch odst. 1 a 3.
 */
export type PayrollAnnualSettlementBlocker =
  | 'not_requested'
  | 'requested_after_deadline'
  | 'declaration_not_signed'
  | 'declaration_unverified'
  | 'prior_employer_documents_missing'
  | 'request_date_in_future'
  | 'prior_employer_documents_inconsistent'
  | 'prior_employer_documents_late'
  | 'must_file_tax_return'
  | 'filing_obligation_unknown'
  | 'annual_only_claims_unsupported'
  | 'annual_only_claims_unknown'
  | 'external_certificate_unverified'
  | 'external_certificate_incomplete'
  | 'accumulator_missing'
  | 'no_approved_months'
  | 'settlement_deadline_passed'
  | 'tax_year_not_finished'
  | 'taxpayer_credit_evidence_missing'
  | 'non_resident'
  | 'credit_evidence_unverified'
  | 'child_evidence_unverified'
  | 'child_claim_conflict'
  | 'child_jmhz_evidence_incomplete'
  | 'takeover_child_claim_missing'
  | 'already_settled'
  | 'ruleset_year_not_covered'
  | 'request_date_missing'
  | 'prior_documents_date_missing'
  | 'late_declaration_incomplete'
  | 'late_declaration_after_deadline'
  | 'late_declaration_date_invalid'
  | 'late_declaration_month_already_signed'
  | 'late_declaration_month_without_employment'
  | 'annual_claims_inconsistent'
  | 'annual_claim_evidence_unverified'
  | 'spouse_credit_conditions_not_met'
  | 'preschool_credit_conditions_not_met'

export interface PayrollAnnualSettlementRequest {
  id?: number
  employee_id?: number
  tax_year: number
  request_status: PayrollAnnualSettlementRequestStatus
  requested_on: string | null
  request_evidence_reference: string | null
  prior_employers: PayrollAnnualSettlementPriorEmployers
  prior_documents_received_on: string | null
  filing_obligation: PayrollAnnualSettlementFilingObligation
  filing_obligation_reason: string | null
  annual_claims: PayrollAnnualSettlementAnnualClaims
  annual_claims_note: string | null
  other_household_caregiver_status: PayrollAnnualSettlementCaregiverStatus
  other_household_caregivers: PayrollAnnualSettlementCaregiver[]
  /** § 38k odst. 7: dodatečné prohlášení k dani, měsíce jako maska „A"/„N" od ledna. */
  late_declaration_signed_on?: string | null
  late_declaration_months_mask?: string | null
  late_declaration_evidence_reference?: string | null
  note: string | null
  row_version: number
}

export interface PayrollAnnualSettlementResult {
  schema_version: string
  tax_year: number
  performed: boolean
  blockers: PayrollAnnualSettlementBlocker[]
  outcome: PayrollAnnualSettlementOutcome | null
  rounded_tax_base_minor_units: number
  tax_before_credits_minor_units: number
  annual_credits_minor_units: number
  applied_credits_minor_units: number
  child_entitlement_minor_units: number
  child_credit_minor_units: number
  annual_tax_bonus_minor_units: number
  tax_after_all_credits_minor_units: number
  tax_difference_minor_units: number
  bonus_difference_minor_units: number
  settlement_difference_minor_units: number
  payable_minor_units: number
  annual_bonus_threshold_met: boolean
  annual_bonus_candidate_minor_units?: number
  annual_bonus_income_threshold_met?: boolean
  annual_bonus_amount_threshold_met?: boolean
  annual_bonus_eligible?: boolean
  annual_bonus_eligibility_reason?:
    | 'income_below_threshold'
    | 'amount_below_threshold'
    | 'eligible'
  bonus_qualifying_income_minor_units?: number
  bonus_minimum_income_minor_units?: number
  bonus_minimum_amount_minor_units?: number
  monthly_tax_bonus_minor_units?: number
  tax_base_before_deductions_minor_units?: number
  non_taxable_deductions_minor_units?: number
  enforcement_credit_minor_units?: number
  trace?: PayrollAnnualSettlementTrace
}

export interface PayrollAnnualSettlementTrace {
  total_advance_tax_minor_units?: number
  non_taxable?: {
    donation?: {
      claimed_minor_units: number
      threshold_met: boolean
      cap_minor_units: number
      deducted_minor_units: number
    }
    housing_interest?: {
      claimed_minor_units: number
      months: number
      cap_minor_units: number
      deducted_minor_units: number
    }
    retirement_and_care?: {
      claimed_minor_units: number
      cap_minor_units: number
      deducted_minor_units: number
    }
  }
  credits?: {
    spouse?: {
      months: number
      ztp_p_months: number
      amount_minor_units: number
    }
    preschool?: {
      children: Array<{
        child_reference: string
        expenses_minor_units: number
        cap_minor_units: number
        amount_minor_units: number
      }>
      minimum_wage_minor_units: number
      amount_minor_units: number
    }
  }
  spouse_credit_failures?: string[]
  preschool_credit_failures?: Record<string, string[]>
}

export type PayrollAnnualDeductionKind =
  | 'donation'
  | 'blood_donation'
  | 'organ_donation'
  | 'stem_cell_donation'
  | 'housing_interest'
  | 'pension_savings'
  | 'life_insurance'
  | 'long_term_investment'
  | 'long_term_care_insurance'
  | 'enforcement_stop'

export interface PayrollAnnualDeduction {
  id?: number
  kind: PayrollAnnualDeductionKind
  amount_minor_units: number | null
  quantity: number | null
  months_mask: number | null
  housing_acquired_before_2021: boolean
  counterparty_name: string | null
  evidence_status: 'verified' | 'unverified'
  evidence_reference: string | null
  note: string | null
}

export interface PayrollAnnualSpouseClaim {
  spouse_dependant_id: number
  child_dependant_id: number
  months_mask: number
  ztp_p_months_mask: number
  spouse_income_minor_units: number | null
  evidence_status: 'verified' | 'unverified'
  evidence_reference: string | null
  note: string | null
}

/** § 35bd odst. 6 písm. a) až c) ZDP. */
export type PayrollAnnualPreschoolFacilityKind =
  | 'kindergarten'
  | 'children_group'
  | 'licensed_care'

export interface PayrollAnnualPreschoolClaim {
  child_dependant_id: number
  facility_kind: PayrollAnnualPreschoolFacilityKind
  facility_name: string | null
  expenses_minor_units: number
  households_count: number
  agreed_cap_minor_units: number | null
  claimed_by_other_taxpayer: boolean
  claimed_as_business_expense: boolean
  grandchild_care_replaces_parents: boolean
  /** § 38l odst. 2 písm. g) bod 2: totéž dítě vyživuje další poplatník. */
  other_supporting_taxpayer: boolean
  other_taxpayer_name: string | null
  other_taxpayer_claimed_minor_units: number | null
  other_taxpayer_confirmation_reference: string | null
  /** § 38l odst. 2 písm. g) bod 3: písemná dohoda poplatníků. */
  agreement_reference: string | null
  evidence_status: 'verified' | 'unverified'
  evidence_reference: string | null
  note: string | null
}

export type PayrollAnnualDependantRelation =
  | 'spouse'
  | 'child_own'
  | 'child_adopted'
  | 'child_in_care'
  | 'child_of_spouse'
  | 'grandchild'
  | 'partner'

export interface PayrollAnnualDependant {
  id: number
  relation: PayrollAnnualDependantRelation
  full_name: string
  birth_date: string
  ztp_p: boolean
}

export interface PayrollAnnualClaimsSet {
  deductions: PayrollAnnualDeduction[]
  spouse: PayrollAnnualSpouseClaim | null
  preschool: PayrollAnnualPreschoolClaim[]
}

export interface PayrollAnnualClaimsView extends PayrollAnnualClaimsSet {
  /** Sleva za umístění dítěte existuje od zdaňovacího období 2027. */
  preschool_available: boolean
  dependants: PayrollAnnualDependant[]
  statute: {
    counted_donation_values: Partial<Record<PayrollAnnualDeductionKind, number>>
  }
}

export interface PayrollAnnualSettlementStoredOutcome {
  id: number
  employee_id: number
  tax_year: number
  annual_revision_id: number
  outcome: PayrollAnnualSettlementOutcome
  tax_difference_minor: number
  bonus_difference_minor: number
  settlement_difference_minor: number
  payable_minor: number
  settled_on: string
  /** Běh, revize a období, ve kterých se doplatek vyplatil (§ 38ch odst. 5). */
  payout_run_id: number | null
  payout_revision_id: number | null
  payout_period_start: string | null
}

export interface PayrollAnnualSettlementListItem {
  employee_id: number
  employee_name: string
  request_status: PayrollAnnualSettlementRequestStatus | null
  requested_on: string | null
  prior_employers: PayrollAnnualSettlementPriorEmployers | null
  filing_obligation: PayrollAnnualSettlementFilingObligation | null
  annual_claims: PayrollAnnualSettlementAnnualClaims | null
  row_version: number | null
  outcome_id: number | null
  outcome: PayrollAnnualSettlementOutcome | null
  tax_difference_minor: number | null
  bonus_difference_minor: number | null
  settlement_difference_minor: number | null
  payable_minor: number | null
  settled_on: string | null
  payout_run_id: number | null
  payout_revision_id: number | null
  payout_period_start: string | null
  annual_revision_id: number | null
}

export interface PayrollAnnualSettlementList {
  tax_year: number
  /** § 38ch odst. 1 a 3 — poslední den pro žádost i pro doklady. */
  request_deadline: string
  settlement_deadline: string
  /** Období mzdy, v němž se přeplatek nejpozději vrací (§ 38ch odst. 5). */
  payout_period: string
  payout_threshold_minor: number
  /** První měsíc mezd v MyÚčtu (`YYYY-MM`), nebo `null`. */
  payroll_start_period?: string | null
  items: PayrollAnnualSettlementListItem[]
  /** Počet lidí v CELÉM zúžení, ne na načtené stránce. */
  total: number
  limit: number
  offset: number
  search: string
  state: PayrollAnnualSettlementListState
}

/** Pojmenované zúžení přehledu, ne dopočet ze stránky. */
export type PayrollAnnualSettlementListState =
  | 'all'
  | 'requested'
  | 'settled'
  | 'unsettled'
  | 'request_undecided'

export interface PayrollAnnualSettlementCreditRow {
  label: string
  amount_minor_units: number
}

export interface PayrollAnnualSettlementChildRow {
  label: string
  months: number
  amount_minor_units: number
}

/**
 * Kód údaje, který § 38ch odst. 3 žádá a na potvrzení chybí. Klíč do slovníku
 * `payroll.annual_settlement.certificate.field.*`.
 */
export type PayrollAnnualSettlementCertificateField =
  | 'gross_income'
  | 'advance_base'
  | 'advance_tax'
  | 'credit_35ba'
  | 'credit_35c'
  | 'tax_bonus'

/**
 * Potvrzení od předchozího plátce daně (§ 38ch odst. 3, tiskopis 25 5460).
 *
 * Částky jsou `null`, když je potvrzení nenese. `null` NENÍ nula — nula je
 * doložený údaj, kdežto `null` znamená, že zúčtování provést nelze.
 */
export interface PayrollAnnualSettlementCertificate {
  certificate_reference: string
  payer_name: string | null
  payer_tax_identification: string | null
  /** § 38ch odst. 3 věta druhá — do 15. února po uplynutí období. */
  received_on: string | null
  /**
   * Tiskopisové „za období od–do" u předchozího plátce.
   *
   * Rozhoduje o tom, jestli poplatník pobíral mzdu POSTUPNĚ (§ 38ch odst. 1),
   * nebo od dvou plátců SOUČASNĚ — překryv dvou období zvedne blokátor
   * `must_file_tax_return`, protože zúčtování pak provést nelze a poplatník
   * musí podat přiznání (§ 38g odst. 1 a 2).
   *
   * `null` znamená „nevíme", NE „souběh nebyl": historická potvrzení období
   * nenesou a povinné pole by je zablokovalo. Bez období se tedy souběh jen
   * nedá prokázat — netvrdí se, že nenastal.
   */
  employment_from: string | null
  employment_to: string | null
  /** ř. 1 tiskopisu — úhrn zúčtovaných příjmů. */
  gross_income_minor_units: number | null
  /** ř. 5 tiskopisu — základ daně. */
  advance_base_minor_units: number | null
  /** ř. 8 tiskopisu — záloha na daň celkem. */
  advance_tax_minor_units: number | null
  /** Úhrn poskytnutých měsíčních slev podle § 35ba. */
  non_refundable_credit_minor_units: number | null
  /** Úhrn poskytnutých měsíčních slev podle § 35c. */
  child_credit_minor_units: number | null
  /** ř. 9 tiskopisu — úhrn vyplacených měsíčních daňových bonusů. */
  tax_bonus_minor_units: number | null
  evidence_status: 'unverified' | 'verified'
  evidence_reference: string | null
  missing_statutory_fields: PayrollAnnualSettlementCertificateField[]
}

export interface PayrollAnnualSettlementPreview {
  tax_year: number
  employee_id: number
  request: PayrollAnnualSettlementRequest
  result: PayrollAnnualSettlementResult
  credit_rows: PayrollAnnualSettlementCreditRow[]
  child_rows: PayrollAnnualSettlementChildRow[]
  certificates: PayrollAnnualSettlementCertificate[]
  annual_claims?: PayrollAnnualClaimsView
  already_settled: PayrollAnnualSettlementStoredOutcome | null
  document?: PayrollDocument | null
}

export interface PayrollAnnualSettlementRun {
  tax_year: number
  employee_id: number
  performed: boolean
  created?: boolean
  result: PayrollAnnualSettlementResult
  outcome?: PayrollAnnualSettlementStoredOutcome | null
  already_settled?: PayrollAnnualSettlementStoredOutcome | null
  document?: PayrollDocument
}

export interface PayrollAnnualSettlementRequestPayload {
  request_status: PayrollAnnualSettlementRequestStatus
  requested_on: string | null
  request_evidence_reference: string | null
  prior_employers: PayrollAnnualSettlementPriorEmployers
  prior_documents_received_on: string | null
  filing_obligation: PayrollAnnualSettlementFilingObligation
  filing_obligation_reason: string | null
  annual_claims: PayrollAnnualSettlementAnnualClaims
  annual_claims_note: string | null
  other_household_caregiver_status: PayrollAnnualSettlementCaregiverStatus
  other_household_caregivers: PayrollAnnualSettlementCaregiver[]
  /** § 38k odst. 7: dodatečné prohlášení k dani, měsíce jako maska „A"/„N" od ledna. */
  late_declaration_signed_on: string | null
  late_declaration_months_mask: string | null
  late_declaration_evidence_reference: string | null
  note: string | null
  row_version?: number
}

/**
 * Zápis potvrzení od jiného plátce. Prázdná částka se posílá jako `null`,
 * ne jako nula — nula je doložený údaj a znamenala by, že se s ní počítá.
 */
export interface PayrollAnnualSettlementCertificatePayload {
  certificate_reference: string
  payer_name: string | null
  payer_tax_identification: string | null
  received_on: string | null
  /** Tiskopisové „za období od–do"; `null` = „nevíme", ne „souběh nebyl". */
  employment_from: string | null
  employment_to: string | null
  gross_income_minor_units: number | null
  advance_base_minor_units: number | null
  advance_tax_minor_units: number | null
  non_refundable_credit_minor_units: number | null
  child_credit_minor_units: number | null
  tax_bonus_minor_units: number | null
  evidence_status: 'unverified' | 'verified'
  evidence_reference: string | null
}

export interface PayrollEmploymentExitReadinessItem {
  available: boolean
  readiness_code: string | null
}

export interface PayrollEmploymentExitDocumentList {
  employment_id: number
  readiness: {
    employment_certificate: PayrollEmploymentExitReadinessItem & {
      deduction_claim_ids: number[]
      /**
       * Všechny pokračující srážky ke dni skončení (§ 313 odst. 1 písm. e) ZP):
       * exekuce, dohody o srážkách i insolvence, s předvyplněním z evidence.
       * Starší server klíč neposílá — pak platí jen `deduction_claim_ids`.
       */
      deduction_sources?: PayrollEmploymentCertificateDeductionSource[]
    }
    average_earnings_certificate: PayrollEmploymentExitReadinessItem & {
      decisive_year: number | null
      decisive_quarter: number | null
    }
    average_earnings_statement: PayrollEmploymentExitReadinessItem & {
      decisive_year: number | null
      decisive_quarter: number | null
    }
  }
  items: PayrollDocument[]
}

/** Mzdový výměr § 136 ZP: připravenost a předvyplnění formuláře. */
export interface PayrollWageStatementReadiness {
  available: boolean
  readiness_code: string | null
  message: string | null
  effective_from: string | null
  payment_place: string
}

export interface PayrollWageStatementDocument extends PayrollDocument {
  effective_from?: string
  wage_statement_revision_id?: number | null
  wage_statement_revision_no?: number
}

export interface PayrollWageStatementList {
  employment_id: number
  readiness: PayrollWageStatementReadiness
  items: PayrollWageStatementDocument[]
}

export interface PayrollWageStatementPayload {
  effective_from: string
  payment_place: string
  note: string | null
}

export type PayrollTerminationReasonKind =
  | 'none'
  | 'gross_breach'
  | 'sickness_regime_breach'
  | 'organizational'
  | 'health'
  | 'employer_breach'
  | 'employee_unilateral'
  | 'agreement'

export interface PayrollPensionInsurancePeriod {
  from: string
  to: string
}

/* ── Skončení pracovního vztahu (jediný zdroj důvodu skončení) ─────────── */

export type PayrollTerminationMethod =
  | 'employer_notice'
  | 'agreement'
  | 'employee_notice'
  | 'employer_immediate'
  | 'employee_immediate'
  | 'probation_employer'
  | 'probation_employee'
  | 'fixed_term_expiry'
  | 'death'
  | 'foreigner_permit'
  | 'other'

export type PayrollTerminationGround =
  | 'none'
  | 'organizational'
  | 'health_long_term'
  | 'health_work_injury'
  | 'max_exposure'
  | 'requirements_unmet'
  | 'breach_gross'
  | 'breach_serious'
  | 'breach_minor_repeated'
  | 'sickness_regime'
  | 'criminal_conviction'
  | 'health_no_transfer'
  | 'wage_not_paid'

export type PayrollTerminationSurvivorRelationship = 'spouse_partner' | 'child' | 'parent'

export interface PayrollTerminationIssue {
  code: string
  severity: 'blocker' | 'warning' | 'info'
  params: Record<string, string | number | null>
}

export interface PayrollTerminationRecord {
  id: number
  employment_id: number
  termination_method: PayrollTerminationMethod
  legal_ground: PayrollTerminationGround
  employee_stated_reason: string | null
  severance_multiple_override: number | null
  severance_override_reason: string | null
  working_time_account_applies: boolean
  /**
   * Den, kdy povinný nastoupil k jinému plátci nebo mu vznikl jiný příjem
   * (§ 299 odst. 4 věta druhá o. s. ř.). Násobky odstupného za měsíce od
   * tohoto dne se počítají spolu s tím příjmem.
   */
  other_income_from: string | null
  /** Nezabavitelnou částku za tyto měsíce započítává nový plátce. */
  other_payer_applies_protected_amount: boolean
  work_injury_compensation_payer: PayrollWorkInjuryCompensationPayer | null
  work_injury_compensation_paid_on: string | null
  death_tax_assessment: string | null
  death_tax_assessed_by: number | null
  death_tax_assessed_at: string | null
  row_version: number
  updated_at: string
}

/** Kdo vyplácí jednorázovou náhradu podle § 271ca ZP. */
export type PayrollWorkInjuryCompensationPayer = 'employer' | 'insurer'

export interface PayrollTerminationInputRef {
  id: number
  period_start: string
  amount_minor: number
  quantity_milliunits: number | null
  status: string
}

export interface PayrollTerminationSurvivor {
  id: number
  full_name: string
  relationship: PayrollTerminationSurvivorRelationship
  shared_household: boolean
  bank_account: string | null
  note: string | null
  entitled: boolean
  share_basis_points: number
  limit_share_minor: number
}

export interface PayrollTerminationA2Prefill {
  ended_by_death: boolean
  /** Proč server čistý průměr nespočítal (pole zůstane k ručnímu doplnění). */
  average_net_note?: string | null
  unemployment: null | {
    mode: 'provided'
    employment_type: '1'
    termination_reason: string
    average_net_earnings: string | null
    entitlement?: boolean
    settlement_kind?: 'golden_handshake' | 'replacement'
    settlement_amount?: string
  }
}

export interface PayrollTerminationOverview {
  employment: {
    id: number
    employee_id: number
    relation_type: string
    status: string
    start_date: string
    end_date: string
  }
  /** Běžící exekuční případy osoby, ke kterým se po skončení vystavuje oznámení (§ 295 odst. 2 o. s. ř.). */
  enforcement_cases?: number
  termination: PayrollTerminationRecord | null
  derived: null | {
    regzec_reason_code: string
    unemployment_office_kind: PayrollTerminationReasonKind
    ended_by_death: boolean
    settlement_reportable: boolean
    severance_basis: 'organizational' | 'max_exposure' | null
    work_injury_compensation: boolean
    stated_reason_allowed: boolean
  }
  average: {
    year: number
    quarter: number
    snapshot_id: number | null
    hourly_minor: number | null
    monthly_gross_minor: number | null
    monthly_net_minor: number | null
  }
  leave_settlement: {
    year: number
    state: 'nothing' | 'blocked' | 'payout' | 'overdraft' | 'not_recoverable' | 'settled'
    settlement?: 'payout' | 'overdraft'
    minutes: number
    balance_minutes: number
    average_hourly_minor: number | null
    amount_minor: number
    input: PayrollTerminationInputRef | null
  }
  severance: {
    /** `insurer` = jednorázovou náhradu § 271ca ZP vyplácí pojišťovna, vstup nevzniká. */
    state: 'not_applicable' | 'reason_missing' | 'blocked' | 'ready' | 'created' | 'insurer'
    kind: 'severance' | 'work_injury_compensation' | null
    statutory_multiple: number
    multiple: number
    rule: string
    tenure_start: string | null
    counted_previous: Array<{ start: string, end: string }>
    monthly_average_minor: number | null
    amount_minor: number
    /** Počet násobků průměru, ze kterých se sráží zvlášť (§ 299 odst. 4 o. s. ř.). */
    garnishment_multiple: number | null
    /** Poslední den doby poskytování odstupného. */
    garnishment_period_to: string | null
    work_injury_payer: PayrollWorkInjuryCompensationPayer | null
    work_injury_paid_on: string | null
    input: PayrollTerminationInputRef | null
    override_reason?: string | null
  }
  death: null | {
    limit_minor: number | null
    entitled_group: PayrollTerminationSurvivorRelationship | null
    survivors: PayrollTerminationSurvivor[]
    active_deductions: { enforcement_cases: number, deduction_agreements: number }
    tax_assessment: string | null
    tax_assessed_at: string | null
  }
  a2_prefill: PayrollTerminationA2Prefill | null
  issues: PayrollTerminationIssue[]
  options: {
    methods: PayrollTerminationMethod[]
    allowed_grounds: Record<PayrollTerminationMethod, PayrollTerminationGround[]>
  }
}

export interface PayrollTerminationPayload {
  termination_method: PayrollTerminationMethod
  legal_ground: PayrollTerminationGround
  employee_stated_reason: string | null
  severance_multiple_override: number | null
  severance_override_reason: string | null
  working_time_account_applies: boolean
  other_income_from?: string | null
  other_payer_applies_protected_amount?: boolean
  row_version?: number
}

export interface PayrollTerminationSurvivorPayload {
  full_name: string
  relationship: PayrollTerminationSurvivorRelationship
  shared_household: boolean
  bank_account: string | null
  note: string | null
}

/** Oddelene potvrzeni podle § 313 odst. 2 zakoniku prace. */
export interface PayrollAverageEarningsCertificateEvidence {
  termination_assessment_complete: boolean
  termination_reason_kind: PayrollTerminationReasonKind
  employee_stated_reason: string | null
  pension_insurance_periods: PayrollPensionInsurancePeriod[]
  correction_reason: string | null
}

/** Samostatne potvrzeni o prumernem vydelku podle § 356 odst. 1 a 2. */
export interface PayrollAverageEarningsStatementEvidence {
  requested_purpose: string
  correction_reason: string | null
}

export type PayrollDocumentBatchStatus =
  | 'queued'
  | 'running'
  | 'retry_wait'
  | 'failed'
  | 'completed'

export type PayrollDocumentBatchItemStatus =
  | 'queued'
  | 'processing'
  | 'retry_wait'
  | 'failed'
  | 'succeeded'

export interface PayrollDocumentBatch {
  id: number
  run_id: number
  revision_id: number
  period_start: string
  status: PayrollDocumentBatchStatus
  item_count: number
  succeeded_count: number
  failed_count: number
  bundle_document_id: number | null
  bundle_filename: string | null
  created_at: string
  started_at: string | null
  completed_at: string | null
  updated_at: string
  /** Položka čeká déle než tick workeru — fronta stojí (chybí cron). */
  worker_stalled?: boolean
  waiting_since?: string | null
  /** Worker se nepodařilo spustit (např. zakázaný exec); dávku pak doběhne cron. */
  worker_start_error?: { code: string, message: string }
}

export interface PayrollDocumentBatchItem {
  id: number
  batch_id: number
  employee_id: number
  employee_name: string
  status: PayrollDocumentBatchItemStatus
  attempt_count: number
  available_at: string
  document_id: number | null
  last_error_code: string | null
  last_error_message: string | null
  completed_at: string | null
  updated_at: string
}

/**
 * Roční dávka dokumentů má vlastní frontu: rozsahem je zdaňovací období, ne běh
 * a revize. Navíc zná `skipped` — osoba, která potvrzení za rok už má, se
 * nepřegeneruje, protože jeho nahrazení je oprava s povinným důvodem.
 * `annual_settlement_result` je hromadné roční zúčtování žadatelů (§ 38ch ZDP).
 */
export type PayrollAnnualDocumentBatchKind =
  | 'payroll_sheet'
  | 'taxable_income_advance_certificate'
  | 'taxable_income_withholding_certificate'
  | 'annual_settlement_result'

export type PayrollAnnualDocumentBatchScope = 'selected' | 'all'

export type PayrollAnnualDocumentBatchItemStatus =
  | PayrollDocumentBatchItemStatus
  | 'skipped'

export interface PayrollAnnualDocumentBatch {
  id: number
  tax_year: number
  document_kind: PayrollAnnualDocumentBatchKind
  scope: PayrollAnnualDocumentBatchScope
  status: PayrollDocumentBatchStatus
  item_count: number
  succeeded_count: number
  failed_count: number
  skipped_count: number
  created_at: string
  started_at: string | null
  completed_at: string | null
  updated_at: string
}

export interface PayrollAnnualDocumentBatchItem
  extends Omit<PayrollDocumentBatchItem, 'status'> {
  status: PayrollAnnualDocumentBatchItemStatus
}

export type PayrollEmploymentCertificateDeductionSourceKind =
  | 'enforcement_claim'
  | 'deduction_agreement'
  | 'insolvency'

export interface PayrollEmploymentCertificateDeductionSource {
  source_kind: PayrollEmploymentCertificateDeductionSourceKind
  source_claim_id: number
  label: string
  beneficiary: string
  ordering_authority: string
  decision_reference: string
}

export interface PayrollEmploymentCertificateDeductionEvidence {
  source_claim_id: number
  source_kind?: PayrollEmploymentCertificateDeductionSourceKind
  beneficiary: string
  ordering_authority: string
  decision_reference: string
}

export interface PayrollEmploymentCertificatePensionPeriod {
  category: 'I' | 'II'
  from: string
  to: string
}

export interface PayrollEmploymentCertificateEvidence {
  work_description: string
  achieved_qualification: string
  exposure_assessment_complete: boolean
  exposure_facts: string[]
  deduction_assessment_complete: boolean
  deductions: PayrollEmploymentCertificateDeductionEvidence[]
  pension_category_assessment_complete: boolean
  pre1993_pension_category_periods: PayrollEmploymentCertificatePensionPeriod[]
  dpp_issuance_basis: null | 'wage_deductions' | 'sickness_insurance'
  correction_reason: string | null
}

export type PayrollRunStatus =
  | 'draft'
  | 'inputs_locked'
  | 'calculated'
  | 'reviewed'
  | 'approved'
  | 'posted'
  | 'payment_ready'
  | 'paid'
  | 'closed'
  | 'correction_pending'
  | 'reopened'
  | 'cancelled'

/**
 * Příkazy mzdového běhu, které API přijímá.
 *
 * `lock_and_calculate` je sloučený krok „Spočítat mzdy": zamkne vstupy a
 * rovnou spočítá. Mezi zamknutím a výpočtem se nic lidského nedělo, takže to
 * byla dvě kliknutí na jednu práci. Server pod tím pořád volá oba příkazy
 * v jedné transakci a zapíše obě auditní události, takže `lock_inputs`
 * i `calculate` zůstávají volatelné samostatně.
 *
 * `review` (samostatná kontrola) se v UI už nenabízí — u jedné účetní je to
 * druhý podpis téhož člověka — ale příkaz i stav `reviewed` zůstávají kvůli
 * starším datům a API. Schválení si kontrolu zapíše samo.
 *
 * `refresh_inputs` („Obnovit podklady") založí u otevřené revize nový snímek
 * vstupů a vrátí běh k přepočtu. `calculate` sám počítá ze zmrazeného snímku,
 * takže vstup schválený až po zámku by jinak do revize nedostal.
 */
export type PayrollRunCommand =
  | 'lock_inputs'
  | 'lock_and_calculate'
  | 'calculate'
  | 'refresh_inputs'
  | 'review'
  | 'approve'
  | 'post'
  | 'prepare_payments'
  | 'mark_paid'
  | 'request_correction'
  | 'withdraw_correction'
  | 'discard_correction'
  | 'change_payment_date'
  | 'exclude_employee'
  | 'include_employee'
  | 'reopen'
  | 'cancel'
  | 'close'

/** Druh mzdového běhu: spočítaný modulem, nebo převzatý z jiného programu. */
export type PayrollRunKind = 'calculated' | 'takeover'

/**
 * Co se při příkazu doopravdy stalo. Samotný přechod stavu to neřekne: firma
 * v daňové evidenci projde `post` bez účetního zápisu a běh, kde je celá čistá
 * mzda zápočtem na účet společníka, projde platbami bez jediné platby.
 * Uživateli se to musí říct nahlas, ne zamlčet.
 */
export type PayrollRunOutcomeCode =
  | 'posted'
  | 'already_posted'
  | 'posting_not_applicable'
  | 'payments_prepared'
  | 'payments_not_applicable'
  | 'payments_settled'
  | 'inputs_unchanged'
  | 'correction_discarded'

export interface PayrollRunOutcome {
  outcome: PayrollRunOutcomeCode
  details: Record<string, unknown>
}

export interface PayrollRunSocialCapAllocation {
  employee_id: number
  employment_ids: number[]
  evidence_reference: string
}

export interface PayrollRunValidation {
  id: number
  severity: 'blocker' | 'warning' | 'info'
  code: string
  entity_type: string
  entity_id: number | null
  /** Osobní číslo a druh vztahu; server je posílá jen u osoby s více vztahy. */
  employment_code?: string | null
  employment_relation_type?: string | null
  message: string
  remediation_path: string | null
  requires_override: boolean
  /*
   * Varování s `requires_override` zastaví schválení běhu, dokud za něj někdo
   * nepřevezme odpovědnost. Tyhle tři sloupce nesou, kdo to byl, kdy a proč —
   * bez nich karta běhu jen mlčky ukáže nálepku a uživatel neví, co má udělat.
   */
  override_reason: string | null
  overridden_by: number | null
  overridden_by_name: string | null
  overridden_at: string | null
  /** Jde varování trvale skrýt (katalog na serveru; blokující chyby nikdy). */
  hideable?: boolean
  /** Ke komu se skrytí po osobách váže: osoba, nebo pracovní vztah. */
  subject_type?: PayrollWarningSubjectType | null
  /** Dosud neskryté osoby (vztahy), kterých se varování týká. */
  subject_ids?: number[]
}

export type PayrollWarningSubjectType = 'employee' | 'employment'

/** Trvalé skrytí varování: celý typ ve firmě (`supplier`), nebo jedna osoba / vztah. */
export interface PayrollWarningSuppression {
  id: number
  code: string
  subject_type: 'supplier' | PayrollWarningSubjectType
  subject_id: number | null
  subject_label: string | null
  reason: string | null
  created_by: number | null
  created_by_name: string | null
  created_at: string
}

export interface PayrollWarningSuppressionList {
  items: PayrollWarningSuppression[]
  hideable_codes: string[]
}

export interface PayrollRunValidationOverrideResponse {
  granted: boolean
  /** false = výjimku odklepl tentýž člověk, který běh počítal (politika, ne blokace) */
  four_eyes_met: boolean
  idempotent_replay: boolean
  run: PayrollRun
  validation: PayrollRunValidation
}

export interface PayrollRunValidationBulkOverrideResponse {
  granted_count: number
  /** Validace skupiny, které už schválené byly — opakované volání je nezdvojí. */
  skipped_count: number
  four_eyes_met: boolean
  idempotent_replay: boolean
  run: PayrollRun
  validations: PayrollRunValidation[]
}

export interface PayrollIncomeTaxRate {
  decimal: string
  numerator: number
  scale: number
  denominator: number
}

export interface PayrollIncomeTaxRateStep {
  label: string
  input_minor_units: number
  rate: PayrollIncomeTaxRate
  unrounded_numerator: number
  unrounded_denominator: number
  rounding_mode: string
  output_minor_units: number
}

export interface PayrollIncomeTaxAdvanceResult {
  taxable_income_minor_units: number
  rounded_tax_base_minor_units: number
  low_rate_base_minor_units: number
  high_rate_base_minor_units: number
  rate_steps: PayrollIncomeTaxRateStep[]
  tax_before_credits_minor_units: number
  non_refundable_credits_minor_units: number
  child_credit_minor_units: number
  tax_bonus_eligible: boolean
  tax_after_credits_minor_units: number
  tax_bonus_minor_units: number
  tax_bonus_candidate_minor_units?: number
  tax_bonus_minimum_income_minor_units?: number
  tax_bonus_minimum_amount_minor_units?: number
  tax_bonus_income_threshold_met?: boolean
  tax_bonus_amount_threshold_met?: boolean
  tax_bonus_eligibility_reason?:
    | 'eligible'
    | 'declaration_not_signed'
    | 'income_below_threshold'
    | 'amount_below_threshold'
  ruleset_id: string
  ruleset_hash: string
}

export interface PayrollIncomeTaxRelationshipResult {
  relationship_reference: string
  kind:
    | 'employment'
    | 'small-scale-employment'
    | 'dpp'
    | 'dpc'
    | 'managing-partner-dependent'
    | 'statutory-body'
  taxable_base_minor_units: number
  regime: 'advance' | 'withholding' | 'manual-review'
  withholding_group: string | null
}

export interface PayrollIncomeTaxWithholdingGroup {
  group: string
  base_minor_units: number
  tax_minor_units: number
  rate_step: PayrollIncomeTaxRateStep
}

export interface PayrollIncomeTaxResult {
  status: 'calculated' | 'manual-review'
  calculation_date: string
  employee_reference: string
  payer_reference: string
  relationships: PayrollIncomeTaxRelationshipResult[]
  advance_tax: PayrollIncomeTaxAdvanceResult | null
  withholding_groups: PayrollIncomeTaxWithholdingGroup[]
  withholding_base_minor_units: number
  withholding_tax_minor_units: number
  claimed_non_refundable_credits_minor_units: number
  applied_non_refundable_credits_minor_units: number
  claimed_child_credit_minor_units: number
  applied_child_credit_minor_units: number
  annual_accumulator: Record<string, unknown>
  issues: string[]
  policy_id: string
  policy_hash: string
  ruleset_id: string
  ruleset_hash: string
}

/** Zmrazený rozpis pásky; starší revize nemají hodinový detail. */
export interface PayrollPayslipIncomeLine {
  label: string
  amount_minor_units: number
  hourly_detail?: {
    claim_id: number
    purpose: string
    work_period_start: string
    sequence_no: number
    display_basis: 'full_claim' | 'delta'
    quantity_duration_units: number | null
    quantity_text: string | null
    rate_minor: number | null
    full_payable_minor: number
    previous_payable_minor: number
    delta_amount_minor: number
    worked_duration_delta_units: number
  }
}

export interface PayrollPayslipHourlyClaim {
  component_code?: string
  sequence_no?: number
  quantity_text?: string
  previous_payable_minor?: number
  delta_amount_minor?: number
  worked_duration_delta_units?: number
  segment_display_adjustment_minor?: number | null
  segment_role?: 'minimum_threshold' | 'claim'
  minimum_assessment?: PayrollMinimumWagePreview['assessment_evidence'] | null
  employment_id: number
  claim_id: number
  purpose: string
  label: string
  work_period_start: string
  full_duration_units: number
  full_worked_duration_units: number
  raw_numerator_minor: number
  raw_denominator: number
  analytical_minor: number
  payable_minor: number
  rounding_adjustment_minor: number
  segments: Array<{
    date_from: string
    date_to: string
    term_id?: number | null
    duration_units: number
    quantity_text: string | null
    rate_minor: number | null
    monthly_gross_minor?: number | null
    rate_label?: string | null
    raw_numerator_minor: number
    raw_denominator: number
    analytical_minor: number
  }>
}

export interface PayrollPayslipDocument {
  schema_version: string
  income_lines: PayrollPayslipIncomeLine[]
  hourly_claims?: PayrollPayslipHourlyClaim[]
}

export interface PayrollRunResultPerson {
  employee_id: number
  payslip_document?: PayrollPayslipDocument
  statutory?: {
    person_reference: string
    status: 'calculated' | 'manual_review' | 'error'
    // Osoba vyřazená pro vlastní chybějící evidenci nemá výsledek daně, jen své důvody.
    income_tax?: PayrollIncomeTaxResult | null
    social_cap_allocation_evidence_reference?: string
    social_insurance?: {
      capped_assessment_base_minor_units: number
      unallocated_annual_maximum_base_minor_units?: number
      relationships: Array<{
        relationship_id: string
        assessment_base_minor_units: number
        annual_maximum_allocation_order: number | null
        participation: { status: string }
      }>
    } | null
    issues?: string[]
  }
}

export interface PayrollRunResultSnapshot {
  totals?: {
    cash_payable_minor?: number
    /** `null`, když volající nemá právo `payroll.enforcement`. */
    enforcement_withheld_minor?: number | null
    payable_after_enforcement_minor?: number
  }
  /** Počet osob v revizi; jen v detailu běhu. Výsledky osob nese `runPeople()`. */
  person_count?: number | null
}

export type PayrollRunPeopleSortKey =
  | 'name'
  | 'gross_minor'
  | 'insurance_minor'
  | 'tax_minor'
  | 'net_minor'
  | 'payable_minor'

export interface PayrollRunPersonEmployment {
  id: number
  code: string
  relation_type: string
}

/** Řádek přehledu osob ve spočítaném běhu; částky v haléřích. */
export interface PayrollRunPersonRow {
  employee_id: number
  full_name: string
  result_status: 'calculated' | 'manual_review' | 'error' | null
  gross_minor: number | null
  employee_social_minor: number | null
  employee_health_minor: number | null
  insurance_minor: number | null
  advance_tax_minor: number | null
  withholding_tax_minor: number | null
  tax_minor: number | null
  tax_bonus_minor: number | null
  net_minor: number | null
  payable_minor: number | null
  employments: PayrollRunPersonEmployment[]
  findings: { blockers: number, warnings: number }
  has_finding: boolean
}

export interface PayrollRunPeopleTotals {
  gross_minor: number
  insurance_minor: number
  tax_minor: number
  tax_bonus_minor: number
  net_minor: number
  payable_minor: number
}

export interface PayrollRunPeoplePage {
  run_id: number
  period_start: string
  revision_id: number | null
  revision_no: number | null
  revision_status: string | null
  items: PayrollRunPersonRow[]
  total: number
  limit: number
  offset: number
  sort: PayrollRunPeopleSortKey
  dir: 'asc' | 'desc'
  /** Součty za celý zúžený výběr; `null` u běhu bez výsledku. */
  totals: PayrollRunPeopleTotals | null
}

export interface PayrollRunPersonDetail {
  run_id: number
  period_start: string
  revision_id: number
  revision_no: number
  revision_status: string
  person: {
    employee_id: number
    full_name: string
    employments: PayrollRunPersonEmployment[]
  }
  result: PayrollRunResultPerson
}

/**
 * Kolik mzdových závazků běhu je doložených skutečným bankovním pohybem nebo
 * zaúčtovaným pokladním dokladem. Není to úkol pro účetní: běh se do stavu
 * `paid` překlopí sám, jakmile `uncovered_count` klesne na nulu. `null`
 * znamená, že za běh ještě nejsou platební závazky, nebo není co platit.
 */
export interface PayrollRunPaymentCoverage {
  liability_count: number
  settled_count: number
  uncovered_count: number
  required_minor: number
  settled_minor: number
  uncovered_minor: number
  incoming_unsettled_count: number
}

/** Výsledek automatického překlopení běhu do `paid` po pohybu v ledgeru. */
export interface PayrollRunAutoSettlement {
  state: 'settled' | 'pending' | 'skipped' | 'failed'
  coverage?: {
    liability_count: number
    uncovered_count: number
    required_minor: number
    settled_minor: number
  }
  reason?: string
}

export interface PayrollRunExclusion {
  id: number
  employee_id: number
  full_name: string
  reason: string
  excluded_at: string
  excluded_by: number | null
  excluded_by_name: string | null
  excluded_revision_no: number
  active: boolean
  settled_revision_no: number | null
}

export interface PayrollRunEmploymentRepairInput {
  id: number
  row_version: number
  amount_minor: number
  component_name: string
}

export interface PayrollRunEmploymentRepair {
  employment_id: number
  inputs: PayrollRunEmploymentRepairInput[]
}

export interface PayrollRun {
  id: number
  supplier_id: number
  office_id: number | null
  period_start: string
  payment_date: string
  status: PayrollRunStatus
  posting_required?: boolean
  /**
   * Odkud pochází výsledek běhu. `takeover` je zrcadlo měsíce, který zpracoval
   * předchozí mzdový program: nemá revizi, neprochází workflow a nezaúčtovává
   * se. Chybí-li pole (starší odpověď serveru), je to běžný spočítaný běh.
   */
  run_kind?: PayrollRunKind
  current_revision_no: number
  row_version: number
  revision_id: number | null
  revision_no: number | null
  revision_kind: 'regular' | 'correction' | null
  revision_status: string | null
  payment_materialization_supported: boolean
  can_delete: boolean
  /** Proč běh smazat nejde. `null` = jde, nebo rozhodnutí není k dispozici. */
  delete_blocker: string | null
  result_snapshot: PayrollRunResultSnapshot | null
  available_commands: PayrollRunCommand[]
  employment_repair?: { employment_id: number, revision_id: number } | null
  validations: PayrollRunValidation[]
  /** Kolik kontrol běhu je trvale skrytých — do `validations` se nedostanou. */
  hidden_validation_count?: number
  payment_coverage?: PayrollRunPaymentCoverage | null
  /**
   * Co se od zmrazení snímku otevřené revize změnilo v podkladech. `null`
   * u běhu, kde podklady obnovit nejde (koncept, schválený, uzavřený…).
   */
  source_drift?: PayrollRunSourceDrift | null
  /**
   * Vztahy, které do období uzavřeného běhu patří, ale schválená revize je
   * nezná (zaměstnanec založený po schválení, nástup posunutý dozadu). Do běhu
   * je dostane jen jeho oprava. Volitelné kvůli starší odpovědi.
   */
  missing_employments?: PayrollRunMissingEmployment[]
  /**
   * Osoby vědomě vyřazené z běhu: `active` = vyřazené z otevřené revize,
   * jinak odešly bez nich schválená revize a čekají na doplatek opravou.
   */
  exclusions?: PayrollRunExclusion[]
  average_change?: PayrollRunAverageChange | null
}

export interface PayrollRunAverageChangeCompensation {
  input_id: number
  component_name: string
  quantity_milliunits: number | null
  amount_minor: number
  average_hourly_minor: number | null
  expected_amount_minor: number | null
}

export interface PayrollRunAverageChangeEmployment {
  employment_id: number
  employee_id: number
  full_name: string
  average_changed: boolean
  frozen_average_hourly_minor: number | null
  current_average_hourly_minor: number | null
  compensations: PayrollRunAverageChangeCompensation[]
}

export interface PayrollRunAverageChange {
  approved: boolean
  action: 'request_correction' | 'reopen' | 'refresh_inputs' | null
  average_changed_count: number
  compensation_count: number
  compensation_difference_minor: number
  compensation_unknown_count: number
  employments: PayrollRunAverageChangeEmployment[]
}

export interface PayrollRunMissingEmployment {
  employment_id: number
  employee_id: number
  full_name: string
  employment_code: string
  relation_type: PayrollRelationType
  start_date: string | null
}

/**
 * Změny podkladů od vzniku snímku otevřené revize. Nenulový `total` znamená,
 * že schválení server odmítne, dokud se podklady neobnoví a běh nepřepočítá.
 */
export interface PayrollRunSourceDrift {
  worked_time_changed?: number
  employment_terms_changed?: number
  average_earnings_changed?: number
  remuneration_changed: number
  total: number
  inputs_added: number
  inputs_changed: number
  inputs_removed: number
  absences_added: number
  absences_changed: number
  absences_removed: number
  employments_added: number
  employments_removed: number
  statutory_evidence_changed: number
  snapshot_created_at: string
}

export type PayrollRunHistoryTotalKey =
  | 'cash_payable_minor'
  | 'enforcement_withheld_minor'
  | 'payable_after_enforcement_minor'

export interface PayrollRunHistoryTotalDiff {
  before: number | null
  after: number | null
  delta: number | null
}

export interface PayrollRunRevisionDiff {
  input_changed: boolean
  ruleset_changed: boolean
  result_changed: boolean
  totals: Partial<Record<PayrollRunHistoryTotalKey, PayrollRunHistoryTotalDiff>>
}

export interface PayrollRunRevisionHistory {
  id: number
  revision_no: number
  previous_revision_id: number | null
  revision_kind: 'regular' | 'correction'
  status: string
  created_at: string
  calculated_at: string | null
  reviewed_at: string | null
  approved_at: string | null
  ruleset_manifest_hash: string
  input_snapshot_hash: string
  result_snapshot_hash: string | null
  totals: Partial<Record<PayrollRunHistoryTotalKey, number | null>> | null
  diff_from_previous: PayrollRunRevisionDiff | null
}

export interface PayrollRunHistoryEvent {
  id: number
  revision_id: number | null
  event_type: string
  from_status: PayrollRunStatus | null
  to_status: PayrollRunStatus | null
  reason: string | null
  actor_name: string | null
  created_at: string
}

export interface PayrollRunHistory {
  run_id: number
  revisions: PayrollRunRevisionHistory[]
  events: PayrollRunHistoryEvent[]
}

/**
 * Jeden nález kontroly PŘED zahájením běhu. Neblokuje — je to informace pro
 * rozhodnutí „opravdu zahájit?", ne podmínka.
 */
export interface PayrollRunReadinessFinding {
  code: string
  severity: 'blocker' | 'warning' | 'info'
  /**
   * Odpověď na jedinou otázku, která účetní zajímá: dá se to opravit potom?
   *
   * - `anytime`  — dá, a nic to nestojí. Informace, ne závora.
   * - `revision` — dá, ale po zamknutí vstupů to stojí opravnou revizi.
   * - `blocking` — nedá; výpočet nemá z čeho vyjít.
   */
  impact: 'anytime' | 'revision' | 'approval' | 'blocking'
  /**
   * `setup` = nastavení firmy, dořeší se při rozjezdu a pak je pokoj.
   * `monthly` = práce, která se opakuje každý měsíc.
   * `person` = údaj na kartě osoby.
   */
  scope: 'setup' | 'monthly' | 'person'
  message: string
  remediation_path: string | null
  /** Kolika vztahů/položek se nález týká. */
  count: number
  /** Skutečný počet dotčených záznamů; `entities` je na serveru oříznutý. */
  entity_total?: number
  /**
   * Jen u nálezu s oříznutým výčtem: odkaz na seznam zaměstnanců zúžený na
   * VŠECHNY osoby nálezu a jejich počet (osoba s více vztahy je tam jednou).
   */
  people_total?: number
  people_list_path?: string
  /** `label` je lidský název konkrétní věci — nález MUSÍ jmenovat, čeho se týká. */
  /** `gaps` = klíče chybějících údajů osoby (`PayrollPersonDataGapKey`) u nálezu `person_data_gap`. */
  entities: { entity_type: string, entity_id: number | null, label: string | null, message?: string, remediation_path?: string | null, gaps?: string[] }[]
  /** Varování, které v běhu čeká na výjimku; do té doby běh nejde schválit. */
  requires_override?: boolean
  /** Jde nález trvale skrýt; `subject_ids` jsou VŠECHNY dotčené osoby (vztahy). */
  hideable?: boolean
  subject_type?: PayrollWarningSubjectType | null
  subject_ids?: number[]
  /** Hromadné opravy ze seznamu zaměstnanců (`/payroll/people?bulk=`), které nález nabízí. */
  bulk_actions?: { kind: PayrollRunReadinessBulkKind, count: number, employee_ids?: number[] }[]
}

export type PayrollRunReadinessBulkKind =
  | 'statutory_defaults'
  | 'declaration_signed'
  | 'tax_declaration_signed_on'
  | 'health_insurer'
  | 'workplace'
  | 'closure'
  | 'annual_settlement_request'
  | 'annual_settlement_request_safe'
  | 'payout_defaults'

/**
 * Kontrola před zahájením mzdového běhu. Čtecí, nic neukládá — stejný vzor
 * jako `blockers` u roční uzávěrky. `null`, když se seznam ptal bez období
 * nebo je běh za období už za zámkem (tam nálezy visí na revizi).
 */
export interface PayrollRunReadiness {
  period_start: string
  payment_date: string
  office_id: number | null
  /** `true` = nic nezastaví. NEznamená „nic nechybí" — od toho je `has_findings`. */
  ready: boolean
  has_findings: boolean
  findings: PayrollRunReadinessFinding[]
}

export interface PayrollRunsPage {
  runs: PayrollRun[]
  total: number
  limit: number
  offset: number
  readiness: PayrollRunReadiness | null
  /**
   * Návrh data výplaty pro dotázané období podle sjednané mzdové politiky
   * (den, posun měsíce, posun na pracovní den včetně státních svátků).
   * `null`, když se seznam ptal bez období. Počítá ho server — vzorec musí
   * dát TOTÉŽ datum, ze kterého pak visí splatnost odvodů a lhůty hlášení.
   */
  suggested_payment_date: string | null
  /** Měsíce `YYYY-MM` od začátku vedení mezd před obdobím, za které neexistuje běh. */
  missing_previous_periods?: string[]
  /** Období, na které jde posunout začátek vedení mezd (chybějící měsíce zpracoval předchozí program). */
  advance_start_to?: string | null
}

export interface PayrollPayoutDefaultsPreviewRow {
  employee_id: number
  full_name: string
  payout_method: string | null
  applicable: boolean
  destination_kind: string | null
  blocked_reason: string | null
}

export interface PayrollPayoutDefaultsBulkResult {
  applied: number[]
  skipped: Array<{ employee_id: number, full_name: string, reason: string }>
}

export interface PayrollRunCommandResponse {
  command: PayrollRunCommand
  from_status: PayrollRunStatus
  to_status: PayrollRunStatus
  run: PayrollRun
  revision: Record<string, unknown> | null
  idempotent_replay: boolean
  outcome: PayrollRunOutcome | null
}

export type PayrollDependantRelation =
  | 'child_own'
  | 'child_adopted'
  | 'child_in_care'
  | 'child_of_spouse'
  | 'grandchild'
  | 'spouse'
  | 'partner'

export type PayrollDependantClaimReason =
  | 'own_household'
  | 'shared_custody'
  | 'adoption'
  | 'foster_care'
  | 'study_start'
  | 'study_continues'
  | 'other'

export type PayrollDependantBlocker =
  | 'relation_not_child'
  | 'evidence_unverified'
  | 'shared_household_unconfirmed'
  | 'other_claimant_not_excluded'
  | 'declaration_missing'
  | 'outside_existence'
  | 'ztp_p_before_grant'
  | 'superseded'

export interface PayrollDependantCredit {
  status: 'calculated' | 'manual_review'
  rate_key: string | null
  monthly_credit_minor_units: number | null
  manual_review_reason: string | null
}

/** JMHZ 10453: vyživuje tytéž děti v téže domácnosti i jiná osoba. */
export type PayrollDependantCaregiverStatus = 'unknown' | 'none' | 'present'

/**
 * Kdo zvýhodnění na dítě uplatňuje. `claimed_by_other` = dítě s pořadím „N"
 * (JMHZ 10440): drží pořadí v domácnosti, zvýhodnění uplatňuje jiná osoba.
 */
export type PayrollDependantCreditStatus = 'claimed' | 'claimed_by_other'

export interface PayrollDependantClaim {
  id: number
  child_reference: string
  child_order: number
  credit_status: PayrollDependantCreditStatus
  claim_reason: PayrollDependantClaimReason | null
  ztp_p: boolean
  evidence_status: 'verified' | 'unverified'
  evidence_reference: string | null
  shared_household_confirmed: boolean
  other_claimant_excluded: boolean
  other_household_caregiver_status: PayrollDependantCaregiverStatus
  other_caregiver_given_name: string | null
  other_caregiver_family_name: string | null
  other_caregiver_birth_date: string | null
  other_caregiver_birth_number_masked: string | null
  effective_from: string
  effective_to: string | null
  superseded_by_id: number | null
  is_frozen: boolean
  blockers: PayrollDependantBlocker[]
  credit: PayrollDependantCredit
  row_version: number
}

export interface PayrollDependant {
  id: number
  relation: PayrollDependantRelation
  full_name: string
  given_name: string | null
  family_name: string | null
  birth_date: string
  birth_number_masked: string | null
  has_birth_number: boolean
  ztp_p: boolean
  /** Den přiznání průkazu ZTP/P; null = neevidováno (starší záznam, import). */
  ztp_p_granted_on?: string | null
  /** První měsíc dvojnásobného zvýhodnění odvozený ze dne přiznání (§ 35c odst. 10). */
  ztp_p_double_from?: string | null
  student: boolean
  existence_from: string
  existence_to: string | null
  note: string | null
  can_claim_monthly: boolean
  row_version: number
  claims: PayrollDependantClaim[]
}

export interface PayrollDependantsResponse {
  employee_id: number
  effective_on: string
  frozen_through: string | null
  dependants: PayrollDependant[]
}

export interface PayrollDependantPayload {
  relation: PayrollDependantRelation
  full_name: string
  given_name: string | null
  family_name: string | null
  birth_date: string
  birth_number?: string | null
  ztp_p: boolean
  ztp_p_granted_on?: string | null
  student: boolean
  existence_from: string
  existence_to: string | null
  note: string | null
  row_version?: number
}

export interface PayrollDependantClaimPayload {
  child_order: number
  credit_status: PayrollDependantCreditStatus
  claim_reason: PayrollDependantClaimReason | null
  evidence_status: 'verified' | 'unverified'
  evidence_reference: string | null
  shared_household_confirmed: boolean
  other_claimant_excluded: boolean
  other_household_caregiver_status: PayrollDependantCaregiverStatus
  other_caregiver_given_name: string | null
  other_caregiver_family_name: string | null
  other_caregiver_birth_date: string | null
  /** Prázdné (null) ponechá uložené rodné číslo beze změny. */
  other_caregiver_birth_number?: string | null
  ztp_p: boolean
  effective_from: string
  effective_to: string | null
  row_version?: number
}

/**
 * Volba podpisového certifikátu pro mzdová podání na ČSSZ.
 *
 * Certifikáty se nahrávají v jednom trezoru (Systém → Elektronické podpisy);
 * tady se jen vybírá, KTERÝ z nich podepisuje podání téhle firmy — a odděleně
 * pro testovací a produkční prostředí, protože testovací certifikát bývá jiný
 * a záměna se pozná až z protokolu ČSSZ, typicky po termínu.
 */
export type PayrollSigningEnvironment = 'production' | 'test'

export interface PayrollSigningCertificate {
  id: number
  label: string
  subject: string
  issuer: string
  /** Kanonický hex (bez oddělovačů a vedoucích nul); `null`, když ho neznáme. */
  serial_hex: string | null
  /** Totéž decimálně — ČSSZ tiskne sériové číslo na papíře v tomhle zápisu. */
  serial_decimal: string | null
  valid_from: string | null
  valid_to: string | null
  expired: boolean
  not_yet_valid: boolean
  usable_now: boolean
  expires_in_days: number | null
  enabled_for_supplier: boolean
  ik_mpsv_present: boolean
}

export interface PayrollSigningWarning {
  code: string
  message: string
}

export interface PayrollSigningProfile {
  environment: string
  credential_id: number
  owner_user_id: number
  cssz_registered_serial: string | null
  row_version: number
  created_at: string | null
  updated_at: string | null
  /** `false`, když volbu uložil jiný uživatel svým certifikátem. */
  certificate_accessible: boolean
  certificate: PayrollSigningCertificate | null
  expired: boolean
}

export interface PayrollSigningProfileView {
  environment: PayrollSigningEnvironment
  environments: PayrollSigningEnvironment[]
  storage_available: boolean
  profile: PayrollSigningProfile | null
  certificates: PayrollSigningCertificate[]
  warnings: PayrollSigningWarning[]
}

export interface PayrollSigningProfileResult {
  environment: PayrollSigningEnvironment
  profile: PayrollSigningProfile
  warnings: PayrollSigningWarning[]
}

export interface PayrollSigningProfilePayload {
  environment: PayrollSigningEnvironment
  credential_id: number
  /** Prázdné = uložit bez ověření proti oznámení o pověření. */
  cssz_registered_serial?: string | null
  /** Posílá se jen při ZMĚNĚ existující volby — u prvního uložení ho backend odmítne. */
  row_version?: number | null
}

/**
 * Ledger odeslaných měsíčních hlášení na ČSSZ.
 *
 * Přírůstkový a nikdy se nepřepisuje: každý pokus o odeslání zakládá vlastní
 * řádek, takže několik pokusů k jednomu podání je normální stav a zároveň
 * doklad o tom, co se dělo — ne nepořádek, který by se měl schovat.
 */
export type PayrollJmhzTransportEnvironment = 'test' | 'production'

/**
 * Stavy pokusu. `awaiting_protocol` NENÍ přijaté podání: ČSSZ potvrzuje
 * převzetí okamžitě a o výsledku rozhoduje až později. Hotovo znamená teprve
 * `completed`, tedy „dotáhli jsme protokol o zpracování".
 *
 * `possibly_delivered`: požadavek odešel, odpověď nedorazila. Opakovat jde
 * jen po dohledání protokolu a výslovném potvrzení, se stejným GUID.
 */
export type PayrollJmhzTransportStatus =
  | 'prepared'
  | 'sent'
  | 'awaiting_protocol'
  | 'completed'
  | 'failed'
  | 'expired'
  | 'possibly_delivered'

export interface PayrollSubmissionRetryConfirmation {
  confirmed_attempts: number[]
  submission_guid: string | null
}

export interface PayrollJmhzTransportAttempt {
  id: number
  supplier_id: number
  environment: string
  submission_id: number
  channel: string
  attempt_no: number
  status: PayrollJmhzTransportStatus
  /**
   * Smí se pokus trvale smazat? Jen v historii pokusů; server ho odvodí
   * stejným pravidlem, jakým smazání hlídá (pokus, který úřad nepřevzal).
   */
  can_delete?: boolean
  /** Období hlášení z povinnosti; `null` u pokusu, jehož podání už v evidenci není. */
  period_start: string | null
  period_end: string | null
  /** Druh a stav podání, ke kterému pokus patří; `null` jen u osiřelého ledgeru. */
  submission_kind: string | null
  submission_status: string | null
  corrects_submission_id: number | null
  /** Agenda a předmět podání; historie slévá JMHZ, registrace i nemocenské. */
  agenda_code?: string | null
  subject_reference?: string | null
  subject_label?: string | null
  subject_employee_id?: number | null
  /** Akce registrace ČSSZ (A1 až A4); jinak `null`. */
  registration_action?: string | null
  /** CorrelationID přidělené branou VREP; bez něj se na výsledek nelze zeptat. */
  correlation_reference: string | null
  request_sha256: string | null
  response_http_status: number | null
  error_code: string | null
  error_message: string | null
  /** Kdy se automatika ozve příště — u čekajícího pokusu dotaz, u dotaženého uzavření. */
  next_retry_at: string | null
  /** Kolikrát jsme se ČSSZ ptali na výsledek. Roste i po neúspěšném dotazu. */
  poll_count: number
  last_polled_at: string | null
  /** Proč poslední dotaz nedal odpověď; `null` = poslední dotaz prošel. */
  last_poll_error: string | null
  sent_at: string | null
  completed_at: string | null
  /** Kdy byla transakce u VREP uzavřena. `null` = transakce ještě visí otevřená. */
  closed_at: string | null
  close_attempts: number
  close_error: string | null
  /** Kdy a proč účetní uzavřený pokus uvolnila k novému odeslání zamítnutého podání. */
  released_at?: string | null
  released_reason?: string | null
  row_version: number
  created_by: number | null
  created_at: string
  updated_at: string
  /**
   * Protokol dotažený tímhle pokusem, který se uložil jako neověřený a zatím
   * nemá ověřeného dvojníka. Nese ho jen přehled; `null` = není co ověřovat.
   */
  unverified_receipt_id?: number | null
  /** Dílčí balík rozděleného hlášení, který pokus odeslal; `null` = nerozdělené. */
  package_ordinal?: number | null
  /** Počet dílčích balíků hlášení; 0 = nerozdělené. */
  package_count?: number
}

/** Výsledek znovu ověření uloženého protokolu ČSSZ. */
export interface PayrollJmhzProtocolReverification {
  outcome: 'verified' | 'already_verified' | 'failed'
  verified: boolean
  receipt_id: number
  verified_receipt_id: number | null
  remote_status: string | null
  submission_id: number
  submission_status: string
  code: string | null
  message: string | null
}

/** Zmrazené storno nebo opravné podání připravené k odeslání. */
export interface PayrollJmhzCorrectiveSubmission {
  submission_id: number
  part_id: number
  artifact_id: number
  status: string
  row_version: number
  environment: PayrollJmhzTransportEnvironment
  artifact_sha256: string
  created: boolean
  submission_kind: 'cancellation' | 'correction'
  /** Podání, které se ruší nebo opravuje — bez něj se posloupnost nedá dohledat. */
  corrects_submission_id: number
  submission_guid: string
  variable_symbol: string
  month: number
  year: number
}

export interface PayrollJmhzCorrectableComponent {
  form_guid: string
  person_external_identifier: string
  employment_external_identifier: string
  /** Jméno podle ID PPV; u převzatých dat může chybět. */
  employee_name?: string | null
}

export interface PayrollJmhzContentCorrectionForm {
  employee_name: string | null
  person_external_identifier: string
  employment_external_identifier: string
  effective_state: 'accepted' | 'rejected' | 'cancelled' | 'missing'
  /**
   * Kolik chyb protokol ČSSZ vytkl právě tomuhle pracovnímu vztahu.
   *
   * Počítá se z uložených výsledků formulářů, takže označení funguje i pro
   * hlášení odeslané datovou schránkou, kde se aplikace na výsledek nikam
   * nedoptává a dotazovací pokus tu žádný není.
   */
  protocol_error_count: number
  action: 'correct_values' | 'complete_form'
  /** Přijatý formulář se proti podání změnil; null = neporovnáno. */
  changed?: boolean | null
  required?: boolean
}

export interface PayrollJmhzContentCorrectionPreparation {
  id: number
  source_revision_id: number
  revision_no: number
  period_start: string
  created_at: string
  document_sha256: string
}

export interface PayrollJmhzContentCorrectionPreparations {
  environment: PayrollJmhzTransportEnvironment
  submission_id: number
  preparations: PayrollJmhzContentCorrectionPreparation[]
  auto_selected_preparation_id: number | null
  run_id?: number
  /** Aktuální schválená revize běhu; z ní lze připravit novou přípravu. */
  current_revision_id?: number | null
}

export interface PayrollJmhzContentCorrectionCandidates {
  environment: PayrollJmhzTransportEnvironment
  submission_id: number
  preparation_id: number
  document_sha256: string
  forms: PayrollJmhzContentCorrectionForm[]
  /** Vztahy s nálezem, které teď opravit nejde; opravu ostatních nezastaví. */
  blocked_forms?: PayrollJmhzXmlDryRunBlocker[]
}

/** Návazné podání, které už formulář opravilo nebo stornovalo. */
export interface PayrollJmhzFormAmendment {
  submission_id: number
  status: string
  submission_kind: string
}

/** Formulář řádného hlášení a zda jde jeho měsíc anulovat nulovým opravným hlášením. */
export interface PayrollJmhzZeroAmendmentForm {
  form_guid: string
  person_external_identifier: string
  employment_external_identifier: string
  employment_id: number | null
  employee_id: number | null
  employee_name: string | null
  employment_start: string | null
  employment_end: string | null
  annullable: boolean
  blocker: { code: string; message: string } | null
  amendments: PayrollJmhzFormAmendment[]
}

export interface PayrollJmhzZeroAmendmentCandidates {
  environment: PayrollJmhzTransportEnvironment
  submission_id: number
  submission_status: string
  situation: 'amendment_unreportable_month'
  month: number
  year: number
  /** Storno součásti je ještě možné (do lhůty, mimo leden až březen 2026). */
  cancellation_allowed: boolean
  forms: PayrollJmhzZeroAmendmentForm[]
}

export type PayrollJmhzPost20Situation = 'invalid_employment' | 'late_termination' | 'date_change'

export interface PayrollJmhzPost20Month {
  period: string
  submission_id: number
  submission_status: string
  form_guid: string
  scope: 'outside' | 'partial' | 'inside'
  action: 'annul' | 'amended' | 'review' | 'manual' | 'choose_variant'
  annullable: boolean
  blocker: { code: string; message: string } | null
  amendments: PayrollJmhzFormAmendment[]
  /** Formulář s příjmem nebo pojistným: VAR 1 (plnění vráceno) a VAR 2 (nevráceno). */
  variants?: PayrollJmhzPost20Variant[]
}

export interface PayrollJmhzPost20Variant {
  key: 'returned' | 'not_returned'
  route: 'content_correction' | 'manual_deferred_income'
  supported: boolean
}

export interface PayrollJmhzPost20Guide {
  environment: PayrollJmhzTransportEnvironment
  employment_id: number
  situation: PayrollJmhzPost20Situation
  employment_start: string | null
  employment_end: string | null
  regzec_actions: number[]
  registration: {
    events: Array<{ id: number; action_code: number; effective_on: string; submitted: boolean }>
    prepared: boolean
    submitted: boolean
  }
  months: PayrollJmhzPost20Month[]
  status: 'open' | 'partially_done' | 'complete'
  order: 'together' | 'amendments_first'
  lookback_months: number
  warnings: string[]
}

export interface PayrollJmhzTransportHistory {
  environment: PayrollJmhzTransportEnvironment
  attempts: PayrollJmhzTransportAttempt[]
  ready_submissions: PayrollJmhzReadySubmission[]
  dispatched_submissions: PayrollJmhzDispatchedSubmission[]
  /** Poslední ruční potvrzení přijetí k zobrazeným podáním. */
  manual_acceptances?: PayrollSubmissionManualAcceptance[]
  inbox_protocols?: PayrollJmhzInboxProtocol[]
  total: number
  /** Roky, za které firma nějaké hlášení odesílala — nabídka rychlého filtru. */
  years?: number[]
  limit: number
  offset: number
}

export interface PayrollJmhzInboxProtocol {
  submission_id: number
  message_id: number
  external_message_id: string
  received_at: string
}

export interface PayrollJmhzReadySubmission {
  submission_id: number
  /**
   * Seznam připravených podání je parametrizovaný agendou. „Stav odeslání" si
   * o něj říká jen pro JMHZ (je to obrazovka kanálu VREP/APEP a jiná agenda
   * tudy odeslat nejde), ale kód agendy chodí s každým řádkem, aby se nedalo
   * splést, co se odesílá.
   */
  agenda_code: string
  submission_kind: string
  /**
   * `submitted` / `processing` jen u hlášení rozděleného do dílčích balíků,
   * kterému odeslání spadlo uprostřed: zbylé balíky se musí dát doposlat.
   */
  submission_status: 'ready' | 'submitted' | 'processing'
  corrects_submission_id: number | null
  period_start: string
  period_end: string
  created_at: string
  outbox_id: number | null
  outbox_dispatch_state: string | null
  outbox_acceptance_state: string | null
  outbox_external_message_id: string | null
  /** Počet dílčích balíků (hlášení nad 1500 formulářů); 0 = nerozdělené. */
  package_count?: number
  /** Kolik balíků už odešlo (pokus, po kterém mohl balík opustit aplikaci). */
  packages_sent?: number
}

/**
 * Hlášení, které opustilo aplikaci DATOVOU SCHRÁNKOU.
 *
 * Odeslání datovkou nezakládá dotazovací pokus a ze stavu `ready` podání
 * odejde hned při zařazení do fronty. Bez tohohle seznamu by z přehledu
 * zmizelo úplně a s ním storno i oprava.
 */
export interface PayrollJmhzDispatchedSubmission {
  submission_id: number
  agenda_code: string
  submission_kind: string
  submission_status: string
  corrects_submission_id: number | null
  period_start: string
  period_end: string
  created_at: string
  outbox_id: number
  outbox_dispatch_state: string
  outbox_acceptance_state: string
  outbox_external_message_id: string | null
  /** Spisová značka, kterou aplikace razítkovala do odchozí zprávy. */
  outbox_correlation_reference: string
  outbox_recipient_box_id: string | null
  outbox_sent_at: string | null
  outbox_delivered_at: string | null
  outbox_receipt_attached_at: string | null
}

/** Potvrzení o PŘEVZETÍ zprávy, ne o přijetí podání. */
export interface PayrollJmhzTransportAcknowledgement {
  correlation_id: string
  poll_interval_seconds: number | null
  gateway_timestamp: string | null
}

/** Kontrola z katalogu ČSSZ dohledaná ke kódu chyby. */
export interface PayrollJmhzProtocolControl {
  name: string
  detail: string | null
  area: string | null
  category: string | null
  /** Atributy, kterých se kontrola týká — bez nich se hláška nedá dohledat v datech. */
  attribute_ids: string[]
}

/** Kód nápravy chyby z protokolu ČSSZ (`JmhzProtocolRemediationCatalog::CODES`). */
export type PayrollJmhzProtocolRemediationCode =
  | 'jmhz_protocol_correction_guid_invalid'
  | 'jmhz_protocol_correction_form_unpaired'
  | 'jmhz_protocol_tax_withholding_with_declaration'
  | 'jmhz_protocol_tax_nonresident_with_declaration'
  | 'jmhz_protocol_tax_reliefs_without_declaration'
  | 'jmhz_protocol_tax_advance_with_withholding'
  | 'jmhz_protocol_employment_not_found_at_cssz'
  | 'jmhz_protocol_person_not_found_at_cssz'
  | 'jmhz_protocol_tax_withholding_with_advance'
  | 'jmhz_protocol_regular_submission_duplicate'

/** Odkud je postup nápravy doložený (`JmhzProtocolRemediationCatalog::SOURCES`). */
export type PayrollJmhzProtocolRemediationSource =
  | 'cssz_faq_2026_06_09'
  | 'cssz_control_catalog_1_4_2_10'

/** Co s chybou z protokolu udělat a kde v aplikaci. */
export interface PayrollJmhzProtocolRemediation {
  code: PayrollJmhzProtocolRemediationCode
  kind: PayrollJmhzRemediationKind
  field: string | null
  source: PayrollJmhzProtocolRemediationSource
  /** Atributy, které nesmí mít žádnou hodnotu, ani nulu. */
  empty_attribute_ids: string[]
}

export interface PayrollJmhzProtocolError {
  /**
   * Číselný kód z protokolu (DIS = ID kontroly + 20000, cJMHZ = + 40000,
   * případně kód post DIS validace evidence ČSSZ, např. 103901608).
   */
  code: number
  message: string
  origin: 'dis' | 'cjmhz' | 'platform'
  control_id: number | null
  form_guid: string | null
  ik_mpsv: string | null
  id_ppv: string | null
  /**
   * `null` u chyby, kterou náš katalog nezná — prostor kódů ČSSZ je širší.
   * Taková chyba se ukazuje syrová, nikdy se neskrývá.
   */
  control: PayrollJmhzProtocolControl | null
  /** Doložený postup nápravy; `null` u chyby, ke které ho neznáme. */
  remediation?: PayrollJmhzProtocolRemediation | null
  /**
   * Kontrola 22 ve variantě „shodné R nebo S už existuje": nejde o zamítnutí,
   * originál podání je u ČSSZ.
   */
  original_at_cssz?: boolean
  /** Testovací ČSSZ chce formulář 2027 dřív než ostrá; na přihlášce není co opravovat. */
  test_environment_form_2027?: boolean
  /** ID PPV vztahu, který ČSSZ pro zaměstnance už eviduje a s nímž se přihláška kryje. */
  existing_employment_id?: string | null
}

/** `status` je jméno případu výčtu na backendu, tedy PascalCase. */
export type PayrollJmhzProtocolStatus =
  | 'ProcessedAndComplete'
  | 'NotAccepted'
  | 'Rejected'
  | 'PartiallyAccepted'
  | 'Processing'
  | 'ContainsPassableErrors'

export interface PayrollJmhzProtocolReport {
  status: PayrollJmhzProtocolStatus
  /** Jediná chyba „shodné podání už existuje": originál je u ČSSZ, podání se nezamítlo. */
  original_at_cssz?: boolean
  errors: PayrollJmhzProtocolError[]
}

export interface PayrollJmhzTransportPoll {
  attempt: PayrollJmhzTransportAttempt
  acknowledgement: PayrollJmhzTransportAcknowledgement | null
  /** `true` teprve tehdy, když ČSSZ vrátila protokol o zpracování. */
  settled: boolean
  report: PayrollJmhzProtocolReport | null
}

/**
 * Protokol ČSSZ načtený ze souboru z datové schránky.
 *
 * Podání odeslané cizím softwarem naše aplikace nezná, takže přehled stavu
 * odeslání by u takové firmy zůstal prázdný, i když podala. Načtený protokol
 * je doklad o podání — ale NENÍ to náš pokus o odeslání, a v přehledu se tak
 * ani nesmí tvářit.
 */
export type PayrollJmhzImportedProtocolKind =
  | 'processing'
  | 'completeness'
  | 'partial_submission'

export interface PayrollJmhzImportedProtocol {
  id: number
  supplier_id: number
  environment: string
  protocol_kind: PayrollJmhzImportedProtocolKind
  /** Ověřený variabilní symbol; cizí protokol se neuloží. */
  variable_symbol: string
  period_month: number | null
  period_year: number | null
  /** `idPodani` — GUID, kterým se protokol páruje k podání. */
  submission_guid: string | null
  correlation_reference: string | null
  /** Kód stavu hlášení 1–6 podle číselníku ČSSZ. */
  status_code: number
  status_name: PayrollJmhzProtocolStatus
  error_count: number
  protocol_dated_at: string | null
  submitted_at: string | null
  source_filename: string | null
  payload_sha256: string
  row_version: number
  imported_by: number | null
  created_at: string
  updated_at: string
  /**
   * Vysvětlené chyby. Seznam protokolů je NENESE — dotahují se na vyžádání
   * přes `jmhzImportedProtocolErrors()` pro jeden rozbalený řádek.
   */
  errors?: PayrollJmhzProtocolError[]
  /** `false`, když se uložený originál nepodařilo znovu přečíst. */
  detail_available?: boolean
}

export interface PayrollJmhzImportedProtocolHistory {
  environment: PayrollJmhzTransportEnvironment
  protocols: PayrollJmhzImportedProtocol[]
  total: number
  limit: number
  offset: number
}

export interface PayrollJmhzImportedProtocolErrors {
  environment: PayrollJmhzTransportEnvironment
  protocol_id: number
  errors: PayrollJmhzProtocolError[]
  detail_available: boolean
}

export interface PayrollJmhzImportedProtocolResult {
  environment: PayrollJmhzTransportEnvironment
  protocol: PayrollJmhzImportedProtocol
  /** `false` u opakovaného načtení téhož protokolu — řádek se přepsal. */
  created: boolean
  errors: PayrollJmhzProtocolError[]
}

/**
 * Stažení mzdového dokumentu přes jednorázový grant.
 *
 * Stojí mimo `payrollApi`, aby se na něj šlo odkázat i zevnitř objektu bez
 * kruhové reference v typu.
 */
async function downloadDocumentById(
  documentId: number,
  suggestedFilename: string,
): Promise<void> {
  const grant = await api.post<{ token: string; expires_at: string }>(
    `/payroll/documents/${documentId}/download-grant`,
  ).then(response => response.data)
  const response = await api.get<Blob>(
    `/payroll/documents/${documentId}/download`,
    {
      responseType: 'blob',
      headers: { 'X-Payroll-Download-Token': grant.token },
    },
  )
  const objectUrl = URL.createObjectURL(response.data)
  try {
    const anchor = document.createElement('a')
    anchor.href = objectUrl
    anchor.download = suggestedFilename
    document.body.appendChild(anchor)
    anchor.click()
    anchor.remove()
  } finally {
    URL.revokeObjectURL(objectUrl)
  }
}

function startPeriodExport(
  scope: PayrollPeriodExportScope,
  period: string | number,
): Promise<PayrollPeriodExportJob> {
  return api.post<PayrollPeriodExportJob>(
    `/payroll/exports/${scope}/${period}`,
    {},
  ).then(response => response.data)
}

function periodExportJob(jobId: number): Promise<PayrollPeriodExportJob> {
  return api.get<PayrollPeriodExportJob>(
    `/payroll/exports/jobs/${jobId}`,
  ).then(response => response.data)
}

async function downloadPeriodExportFile(
  job: PayrollPeriodExportJob,
  period: string | number,
): Promise<PayrollPeriodExport> {
  if (job.status !== 'completed' || job.export_id === null) {
    throw new Error('Export mezd se nedokončil v očekávaném čase.')
  }
  const filename = `mzdy-${String(period)}.zip`
  const grant = await api.post<{
    grant_id: number
    export_id: number
    token: string
    expires_at: string
  }>(
    `/payroll/exports/jobs/${job.id}/download-grants`,
    { ttl_seconds: 120 },
  ).then(response => response.data)
  const response = await api.post<Blob>(
    '/payroll/exports/download',
    { token: grant.token },
    { responseType: 'blob' },
  )
  const objectUrl = URL.createObjectURL(response.data)
  try {
    const anchor = document.createElement('a')
    anchor.href = objectUrl
    anchor.download = filename
    document.body.appendChild(anchor)
    anchor.click()
    anchor.remove()
  } finally {
    URL.revokeObjectURL(objectUrl)
  }

  return {
    id: job.export_id,
    scope: job.scope,
    period_start: job.period_start,
    period_end: job.period_end,
    file_sha256: '',
    size_bytes: 0,
    suggested_filename: filename,
  }
}

async function fetchSubmissionArtifact(
  submissionId: number,
  artifactId: number,
) {
  const grant = await api.post<{ token: string; expires_at: string }>(
    `/payroll/submissions/${submissionId}/artifacts/${artifactId}/download-grant`,
  ).then(response => response.data)
  try {
    return await api.get<Blob>(
      `/payroll/submissions/${submissionId}/artifacts/${artifactId}/download`,
      { responseType: 'blob', headers: { 'X-Payroll-Download-Token': grant.token } },
    )
  } catch (error: any) {
    const data = error?.response?.data
    if (data instanceof Blob) {
      try {
        error.response.data = JSON.parse(await data.text())
      } catch {
        error.response.data = data
      }
    }
    throw error
  }
}

export const payrollApi = {
  capabilities: () =>
    api.get<PayrollCapabilitiesResponse>('/payroll/capabilities').then(response => response.data),
  activation: () =>
    api.get<{
      state: PayrollModuleState
      company_capability: PayrollCompanyCapabilityAssessment
    }>('/payroll/settings/activation')
      .then(response => response.data),
  setActivation: (payload: { enabled: boolean; start_period: string | null; row_version: number }) =>
    api.put<{ state: PayrollModuleState }>('/payroll/settings/activation', payload).then(response => response.data.state),
  /** Posun začátku vedení mezd za měsíce zpracované předchozím programem (jen dopředu, server hlídá podmínky). */
  advancePayrollStart: (startPeriod: string) =>
    api.post<{ state: PayrollModuleState; moved: { from: string; to: string } }>(
      '/payroll/settings/activation/advance-start',
      { start_period: startPeriod },
    ).then(response => response.data),
  /**
   * Stránka seznamu osob. Filtr i hledání jdou na server — kdyby zužoval
   * prohlížeč, hledal by jen v načtené stránce a člověka ze třetí stránky by
   * prohlásil za neexistujícího.
   */
  peoplePage: (params: {
    limit: number
    offset: number
    filter?: PayrollPeopleFilter
    q?: string
    sort_key?: string
    sort_dir?: 'asc' | 'desc'
    include_contacts?: boolean
    /** Jen s `filter: 'run_finding'`: kód nálezu, období a datum výplaty z odkazu nálezu. */
    finding?: string
    period?: string
    payment_date?: string
  }) =>
    api.get<PayrollPeopleResponse>('/payroll/people', {
      params: {
        limit: params.limit,
        offset: params.offset,
        filter: params.filter,
        finding: params.finding,
        period: params.period,
        payment_date: params.payment_date,
        q: params.q === '' ? undefined : params.q,
        sort_key: params.sort_key,
        sort_dir: params.sort_dir,
        include_contacts: params.include_contacts ? 1 : undefined,
      },
    }).then(response => response.data),
  /**
   * Jména osob pro rozbalovací nabídky. Levný pohled: server ho zvládne jedním
   * dotazem, protože nepočítá rozhodnutí o smazatelnosti, které si stránkovaný
   * seznam osob počítá řádek po řádku.
   */
  peopleOptions: () =>
    api.get<PayrollPeopleOptionsResponse>('/payroll/people', { params: { view: 'options' } })
      .then(response => response.data.items),
  createPerson: (payload: PayrollPersonCreatePayload) =>
    api.post<PayrollPersonResponse>('/payroll/people', payload)
      .then(response => response.data.person),
  person: (id: number) =>
    api.get<PayrollPersonResponse>(`/payroll/people/${id}`).then(response => response.data.person),
  personProfile: (id: number) =>
    api.get<{ profile: PayrollPersonProfile }>(`/payroll/people/${id}/profile`)
      .then(response => response.data.profile),
  /** Zákonná evidence osoby k danému dni včetně celé historie a blokátorů běhu. */
  statutoryEvidence: (employeeId: number, effectiveOn: string) =>
    api.get<{ evidence: PayrollStatutoryEvidence }>(
      `/payroll/people/${employeeId}/statutory-evidence`,
      { params: { effective_on: effectiveOn } },
    ).then(response => response.data.evidence),
  /**
   * První měsíc prohlášení poplatníka podepsaného daného dne (§ 38k ZDP).
   * Pravidlo drží server (nástupy osoby, lhůty, hranice schválené mzdy);
   * formulář se jen ptá a nic neodvozuje sám.
   */
  taxDeclarationStart: (employeeId: number, signedOn: string) =>
    api.get<{ start: PayrollTaxDeclarationStart }>(
      `/payroll/people/${employeeId}/statutory-evidence/tax-declaration-start`,
      { params: { signed_on: signedOn } },
    ).then(response => response.data.start),
  saveStatutoryEvidence: (
    employeeId: number,
    payload: PayrollStatutoryEvidencePayload,
  ) =>
    api.put<{ evidence: PayrollStatutoryEvidence }>(
      `/payroll/people/${employeeId}/statutory-evidence`,
      payload,
    ).then(response => response.data.evidence),
  /** Náhled hromadného doplnění výchozí zákonné evidence; `employee_ids: null` = osoby běhu za měsíc. */
  payoutDefaultsPreview: (employeeIds: number[] | null) =>
    api.post<{ people: PayrollPayoutDefaultsPreviewRow[], truncated?: boolean }>('/payroll/payout-rules/defaults/preview', { employee_ids: employeeIds })
      .then(response => ({ people: response.data.people, truncated: response.data.truncated === true })),
  payoutDefaultsApply: (employeeIds: number[]) =>
    api.post<PayrollPayoutDefaultsBulkResult>('/payroll/payout-rules/defaults/apply', { employee_ids: employeeIds })
      .then(response => response.data),
  statutoryBulkDefaultsPreview: (payload: { effective_on: string, employee_ids?: number[] | null }) =>
    api.post<{ preview: PayrollStatutoryBulkPreview }>(
      '/payroll/statutory-evidence/bulk-defaults/preview',
      payload,
    ).then(response => response.data.preview),
  statutoryBulkDefaultsApply: (payload: PayrollStatutoryBulkApplyPayload) =>
    api.post<{ result: PayrollStatutoryBulkResult }>(
      '/payroll/statutory-evidence/bulk-defaults/apply',
      payload,
    ).then(response => response.data.result),
  /** Osoby s trvajícím vztahem v měsíci, které nemají zdravotní pojišťovnu. */
  healthInsurerBulkPreview: (periodStart: string) =>
    api.post<{ preview: PayrollHealthInsurerBulkPreview }>(
      '/payroll/statutory-evidence/health-insurer-bulk/preview',
      { period_start: periodStart },
    ).then(response => response.data.preview),
  healthInsurerBulkApply: (assignments: PayrollHealthInsurerAssignment[]) =>
    api.post<{ result: PayrollHealthInsurerBulkResult }>(
      '/payroll/statutory-evidence/health-insurer-bulk/apply',
      { assignments },
    ).then(response => response.data.result),
  declarationSignatureDates: (params: { period?: string, after_id?: number }) =>
    api.get<PayrollDeclarationSignatureDatePage>(
      '/payroll/statutory-evidence/declaration-signature-dates',
      { params },
    ).then(response => response.data),
  saveDeclarationSignatureDates: (items: PayrollDeclarationSignatureDateChange[]) =>
    api.post<{ updated: number }>(
      '/payroll/statutory-evidence/declaration-signature-dates',
      { items },
    ).then(response => response.data),
  /** Náhled hromadného zápisu podepsaných prohlášení; `employee_ids: null` = osoby se vztahem v roce. */
  declarationSignBulkPreview: (payload: { year: number, signed_on: string, employee_ids?: number[] | null }) =>
    api.post<{ preview: PayrollDeclarationSignPreview }>(
      '/payroll/statutory-evidence/declaration-signed-bulk/preview',
      payload,
    ).then(response => response.data.preview),
  declarationSignBulkApply: (payload: { year: number, signed_on: string, employee_ids: number[] }) =>
    api.post<{ result: PayrollDeclarationSignResult }>(
      '/payroll/statutory-evidence/declaration-signed-bulk/apply',
      payload,
    ).then(response => response.data.result),
  /** Náhled hromadného doplnění místa výkonu práce pro JMHZ; `employment_ids: null` = všechny vztahy. */
  workplaceBulkPreview: (payload: { period_start: string, employment_ids?: number[] | null }) =>
    api.post<{ preview: PayrollWorkplaceBulkPreview }>(
      '/payroll/employments/workplace-bulk/preview',
      payload,
    ).then(response => response.data.preview),
  workplaceBulkApply: (payload: {
    period_start: string
    municipality_code: string
    country_code: string
    employment_ids: number[]
  }) =>
    api.post<{ result: PayrollWorkplaceBulkResult }>(
      '/payroll/employments/workplace-bulk/apply',
      payload,
    ).then(response => response.data.result),
  /** Náhled hromadné úpravy podmínek vztahů měsíce; nic nezapisuje. */
  termsBulkPreview: (payload: {
    period_start: string
    relation_type?: PayrollRelationType | null
    employment_ids?: number[] | null
  }) =>
    api.post<{ preview: PayrollTermsBulkPreview }>(
      '/payroll/employments/terms-bulk/preview',
      payload,
    ).then(response => response.data.preview),
  termsBulkApply: (payload: {
    period_start: string
    mode: PayrollTermsBulkMode
    changes: PayrollTermsBulkChanges
    employment_ids: number[]
  }) =>
    api.post<{ result: PayrollTermsBulkResult }>(
      '/payroll/employments/terms-bulk/apply',
      payload,
    ).then(response => response.data.result),
  /** Náhled hromadného ukončení skončených dohod a archivace; nic nezapisuje. */
  bulkClosurePreview: (payload: { inactivity_months?: number, archive_after_months?: number, period?: string } = {}) =>
    api.post<{ preview: PayrollBulkClosurePreview }>(
      '/payroll/employments/bulk-closure/preview',
      payload,
    ).then(response => response.data.preview),
  bulkClosureApply: (
    items: PayrollBulkClosureCommand[],
    criteria: { inactivity_months: number, archive_after_months: number },
  ) =>
    api.post<{ result: PayrollBulkClosureResult }>(
      '/payroll/employments/bulk-closure/apply',
      { items, ...criteria },
    ).then(response => response.data.result),
  foreignPermits: (employeeId: number, asOf?: string) =>
    api.get<{ permits: PayrollForeignPermitView }>(
      `/payroll/people/${employeeId}/foreign-permits`,
      { params: asOf === undefined ? {} : { as_of: asOf } },
    ).then(response => response.data.permits),
  createForeignPermit: (
    employeeId: number,
    payload: PayrollForeignPermitPayload | PayrollForeignPermitDeletePayload,
  ) =>
    api.post<{ permits: PayrollForeignPermitView }>(
      `/payroll/people/${employeeId}/foreign-permits`,
      payload,
    ).then(response => response.data.permits),
  deleteForeignPermit: (employeeId: number, permitId: number) =>
    api.post<{ permits: PayrollForeignPermitView }>(
      `/payroll/people/${employeeId}/foreign-permits`,
      { id: permitId, delete: true },
    ).then(response => response.data.permits),
  /** Žádosti o potvrzení o zdanitelných příjmech (§ 38j odst. 3 ZDP). */
  taxableIncomeRequests: (employeeId: number) =>
    api.get<{ requests: PayrollTaxableIncomeRequest[] }>(
      `/payroll/people/${employeeId}/taxable-income-requests`,
    ).then(response => response.data.requests),
  createTaxableIncomeRequest: (employeeId: number, payload: PayrollTaxableIncomeRequestPayload) =>
    api.post<{ requests: PayrollTaxableIncomeRequest[] }>(
      `/payroll/people/${employeeId}/taxable-income-requests`,
      payload,
    ).then(response => response.data.requests),
  completeTaxableIncomeRequest: (employeeId: number, requestId: number, completedOn: string) =>
    api.post<{ requests: PayrollTaxableIncomeRequest[] }>(
      `/payroll/people/${employeeId}/taxable-income-requests`,
      { id: requestId, complete: true, completed_on: completedOn },
    ).then(response => response.data.requests),
  deleteTaxableIncomeRequest: (employeeId: number, requestId: number) =>
    api.post<{ requests: PayrollTaxableIncomeRequest[] }>(
      `/payroll/people/${employeeId}/taxable-income-requests`,
      { id: requestId, delete: true },
    ).then(response => response.data.requests),
  /** Výzvy a žádosti v důchodovém pojištění u osoby. */
  pensionRequests: (employeeId: number) =>
    api.get<{ requests: PayrollPensionRequest[] }>(
      `/payroll/people/${employeeId}/pension-requests`,
    ).then(response => response.data.requests),
  createPensionRequest: (employeeId: number, payload: PayrollPensionRequestPayload) =>
    api.post<{ requests: PayrollPensionRequest[] }>(
      `/payroll/people/${employeeId}/pension-requests`,
      payload,
    ).then(response => response.data.requests),
  completePensionRequest: (employeeId: number, requestId: number, completedOn: string, reference: string | null) =>
    api.post<{ requests: PayrollPensionRequest[] }>(
      `/payroll/people/${employeeId}/pension-requests`,
      { id: requestId, complete: true, completed_on: completedOn, completion_reference: reference },
    ).then(response => response.data.requests),
  recordPensionRequestCopy: (employeeId: number, requestId: number, deliveredOn: string) =>
    api.post<{ requests: PayrollPensionRequest[] }>(
      `/payroll/people/${employeeId}/pension-requests`,
      { id: requestId, copy_delivered: true, copy_delivered_on: deliveredOn },
    ).then(response => response.data.requests),
  deletePensionRequest: (employeeId: number, requestId: number) =>
    api.post<{ requests: PayrollPensionRequest[] }>(
      `/payroll/people/${employeeId}/pension-requests`,
      { id: requestId, delete: true },
    ).then(response => response.data.requests),
  /** Potvrzení o době důchodového pojištění v roce (§ 42) jako PDF ke stažení. */
  downloadPensionInsuranceCertificate: async (employeeId: number, requestId: number): Promise<void> => {
    const response = await api.get<Blob>(
      `/payroll/people/${employeeId}/pension-requests/${requestId}/certificate`,
      { responseType: 'blob' },
    )
    const objectUrl = URL.createObjectURL(response.data)
    try {
      const anchor = document.createElement('a')
      anchor.href = objectUrl
      anchor.download = `potvrzeni-doba-duchodoveho-pojisteni-${requestId}.pdf`
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally {
      URL.revokeObjectURL(objectUrl)
    }
  },
    /** Počáteční stavy zákonných kumulací za rok — úhrny z předchozího zpracování. */
  statutoryOpenings: (employeeId: number, year: number) =>
    api.get<{ openings: PayrollOpeningBalances }>(
      `/payroll/people/${employeeId}/statutory-openings`,
      { params: { year } },
    ).then(response => response.data.openings),
  saveStatutoryOpenings: (
    employeeId: number,
    payload: { year: number, source_reference?: string, months: PayrollOpeningMonth[] },
  ) =>
    api.put<{ openings: PayrollOpeningBalances }>(
      `/payroll/people/${employeeId}/statutory-openings`,
      payload,
    ).then(response => response.data.openings),
  /**
   * Tabulkový import počátečních stavů za CELOU firmu. Soubor nese sloupec
   * `employee_id`, takže jeden převod vyřídí všechny převzaté zaměstnance.
   */
  previewStatutoryOpeningImport: (payload: PayrollOpeningImportPayload) =>
    api.post<{ preview: PayrollOpeningImportPreview }>(
      '/payroll/statutory-openings/import/preview',
      payload,
    ).then(response => response.data.preview),
  applyStatutoryOpeningImport: (payload: PayrollOpeningImportPayload) =>
    api.post<{ import: PayrollOpeningImportResult }>(
      '/payroll/statutory-openings/import/apply',
      payload,
    ).then(response => response.data.import),
  statutoryOpeningImportTemplate: () =>
    api.get<Blob>('/payroll/statutory-openings/import/template', { responseType: 'blob' })
      .then(response => response.data),
  /** Označení vztahu pro import docházky — párovací klíč CSV, ne údaj o vztahu. */
  renameEmployment: (employmentId: number, rowVersion: number, code: string) =>
    api.patch<{ employment: PayrollEmployment }>(
      `/payroll/employments/${employmentId}/code`,
      { row_version: rowVersion, code },
    ).then(response => response.data.employment),
  /** Oprava druhu vztahu založeného s nesprávným druhem (např. importem registrace). */
  changeEmploymentRelationType: (
    employmentId: number,
    rowVersion: number,
    relationType: PayrollRelationType,
    note: string | null,
  ) =>
    api.patch<{ employment: PayrollEmployment, warnings: Array<{ code: string, message: string }> }>(
      `/payroll/employments/${employmentId}/relation-type`,
      { row_version: rowVersion, relation_type: relationType, note },
    ).then(response => response.data),
  /**
   * Sloučení vztahu do jiného vztahu téže osoby: data se přesunou k cíli
   * a tento vztah se smaže. Vrací cílový vztah a varování ze serveru.
   */
  mergeEmployment: (
    employmentId: number,
    rowVersion: number,
    target: { id: number, row_version: number },
    adoptTerms: boolean,
    note: string | null,
  ) =>
    api.post<{ employment: PayrollEmployment, warnings: Array<{ code: string, message: string }>, merged_employment_id: number }>(
      `/payroll/employments/${employmentId}/merge-into`,
      {
        row_version: rowVersion,
        target_employment_id: target.id,
        target_row_version: target.row_version,
        adopt_terms: adoptTerms,
        note,
      },
    ).then(response => response.data),
  setEmploymentMealEntitlementBasis: (
    employmentId: number,
    rowVersion: number,
    mealEntitlementBasis: PayrollMealEntitlementBasis,
  ) =>
    api.patch<{ employment: PayrollEmployment }>(
      `/payroll/employments/${employmentId}/meal-entitlement-basis`,
      { row_version: rowVersion, meal_entitlement_basis: mealEntitlementBasis },
    ).then(response => response.data.employment),
  /** Člen orgánu je zároveň společníkem: odměna za výkon funkce proti 366, ne 331. */
  setEmploymentStatutoryPartner: (employmentId: number, rowVersion: number, statutoryPartner: boolean) =>
    api.patch<{ employment: PayrollEmployment }>(
      `/payroll/employments/${employmentId}/statutory-partner`,
      { row_version: rowVersion, statutory_partner: statutoryPartner },
    ).then(response => response.data.employment),
  /** Oprava skutečného nástupu vztahu, který už začal (jde do JMHZ jako datum nástupu). */
  correctEmploymentActualStart: (
    employmentId: number,
    rowVersion: number,
    actualStartOn: string,
    note: string | null,
  ) =>
    api.post<{ employment: PayrollEmployment }>(
      `/payroll/employments/${employmentId}/actual-start`,
      { row_version: rowVersion, actual_start_on: actualStartOn, note },
    ).then(response => response.data.employment),
  /** Nástup odhadnutý z hlášení je ověřený a platí beze změny. */
  confirmEmploymentStart: (employmentId: number, rowVersion: number) =>
    api.post<{ employment: PayrollEmployment }>(
      `/payroll/employments/${employmentId}/start-confirmation`,
      { row_version: rowVersion },
    ).then(response => response.data.employment),
  savePersonProfile: (id: number, payload: PayrollPersonProfilePayload) =>
    api.put<{ profile: PayrollPersonProfile }>(`/payroll/people/${id}/profile`, payload)
      .then(response => response.data.profile),
  /**
   * Kontrola karty PŘED uložením. Projde tutéž zápisovou cestu včetně kontrol,
   * které vidí až uložený stav, a pak transakci vrátí zpět — nic se neuloží
   * a rozdělaná práce zůstává ve formuláři.
   */
  checkPersonProfile: (id: number, payload: PayrollPersonProfilePayload) =>
    api.put<{ profile: PayrollPersonProfile }>(
      `/payroll/people/${id}/profile`,
      { ...payload, dry_run: true },
    ).then(response => response.data.profile),
  /**
   * Odkrytí maskovaných údajů. Endpoint existoval od začátku, ale nikdo ho nevolal —
   * karta zaměstnance tak ukazovala „••••4523" bez možnosti se na vlastní data podívat.
   *
   * `reason` je povinný (10–500 znaků) a zapisuje se do auditní stopy. Kartě stačí
   * konstantní důvod: kdo se dívá a kdy, plyne ze záznamu, a dialog na každý pohled
   * by z běžné práce udělal obřad.
   */
  revealPersonSensitive: (id: number) =>
    api.post<{ sensitive: PayrollPersonSensitiveReveal }>(
      `/payroll/people/${id}/sensitive-reveal`,
      { reason: 'Zobrazení údajů na kartě zaměstnance' },
    ).then(response => response.data.sensitive),
  personDependants: (id: number) =>
    api.get<PayrollDependantsResponse>(`/payroll/people/${id}/dependants`)
      .then(response => response.data),
  createPersonDependant: (id: number, payload: PayrollDependantPayload) =>
    api.post<PayrollDependantsResponse>(`/payroll/people/${id}/dependants`, payload)
      .then(response => response.data),
  savePersonDependant: (id: number, dependantId: number, payload: PayrollDependantPayload) =>
    api.put<PayrollDependantsResponse>(
      `/payroll/people/${id}/dependants/${dependantId}`,
      payload,
    ).then(response => response.data),
  createPersonDependantClaim: (
    id: number,
    dependantId: number,
    payload: PayrollDependantClaimPayload,
  ) =>
    api.post<PayrollDependantsResponse>(
      `/payroll/people/${id}/dependants/${dependantId}/claims`,
      payload,
    ).then(response => response.data),
  savePersonDependantClaim: (
    id: number,
    dependantId: number,
    claimId: number,
    payload: PayrollDependantClaimPayload,
  ) =>
    api.put<PayrollDependantsResponse>(
      `/payroll/people/${id}/dependants/${dependantId}/claims/${claimId}`,
      payload,
    ).then(response => response.data),
  /**
   * Smazání omylem založené vyživované osoby. Evidence uměla osoby jen
   * zakládat a měnit, takže osoba zapsaná u špatného zaměstnance zůstala
   * navždy a blokovala rodné číslo i u toho správného.
   */
  deletePersonDependant: (id: number, dependantId: number, rowVersion: number) =>
    api.put<PayrollDependantsResponse>(
      `/payroll/people/${id}/dependants/${dependantId}`,
      { row_version: rowVersion, delete: true },
    ).then(response => response.data),
  /** Smazání nároku, který nikdy neměl vzniknout (schválenou mzdu server hlídá). */
  deletePersonDependantClaim: (
    id: number,
    dependantId: number,
    claimId: number,
    rowVersion: number,
  ) =>
    api.put<PayrollDependantsResponse>(
      `/payroll/people/${id}/dependants/${dependantId}/claims/${claimId}`,
      { row_version: rowVersion, delete: true },
    ).then(response => response.data),
  savePersonQuickEdit: (id: number, payload: PayrollPersonQuickEditPayload) =>
    api.put<PayrollPersonQuickEditResponse>(`/payroll/people/${id}/quick-edit`, payload)
      .then(response => response.data),
  verifyPersonAccount: (
    personId: number,
    accountId: number,
    payload: PayrollPersonAccountVerificationPayload,
  ) =>
    api.post<{ account: PayrollPersonVerifiedAccount }>(
      `/payroll/people/${personId}/accounts/${accountId}/verify`,
      payload,
    ).then(response => response.data.account),
  personPayoutRules: (personId: number) =>
    api.get<PayrollPayoutRulesResponse>(
      `/payroll/people/${personId}/payout-rules`,
    ).then(response => response.data),
  createPersonPayoutRule: (personId: number, payload: PayrollPayoutRulePayload) =>
    api.post<{ rule: PayrollPayoutRule; warnings: PayrollPayoutRuleWarning[] }>(
      `/payroll/people/${personId}/payout-rules`,
      payload,
    ).then(response => response.data),
  updatePersonPayoutRule: (
    personId: number,
    ruleId: number,
    payload: PayrollPayoutRulePayload & { row_version: number },
  ) =>
    api.put<{ rule: PayrollPayoutRule; warnings: PayrollPayoutRuleWarning[] }>(
      `/payroll/people/${personId}/payout-rules/${ruleId}`,
      payload,
    ).then(response => response.data),
  // Server pravidlo jen deaktivuje (zmrazené alokace na něj odkazují), proto
  // DELETE vrací celý řádek. `row_version` jde v těle — axios ho u DELETE
  // posílá přes `data`.
  deactivatePersonPayoutRule: (personId: number, ruleId: number, rowVersion: number) =>
    api.delete<{ rule: PayrollPayoutRule; warnings: PayrollPayoutRuleWarning[] }>(
      `/payroll/people/${personId}/payout-rules/${ruleId}`,
      { data: { row_version: rowVersion } },
    ).then(response => response.data),
  applyPersonPayoutRuleDefaults: (personId: number) =>
    api.post<PayrollPayoutRulesResponse>(
      `/payroll/people/${personId}/payout-rules/apply-defaults`,
    ).then(response => response.data),
  createEmployment: (personId: number, payload: PayrollEmploymentCreatePayload) =>
    api.post<{ employment: PayrollEmployment; warnings?: PayrollEmploymentSaveWarning[]; reused?: boolean; extended_to?: string | null }>(`/payroll/people/${personId}/employments`, payload)
      // `reused` = server místo nové DPP použil otevřenou dohodu osoby.
      .then(response => ({
        ...employmentSaveResult(response.data),
        reused: response.data.reused === true,
        extended_to: response.data.extended_to ?? null,
      })),
  // Mzda smí jet i s novou verzí podmínek — „od září bereš víc" je jedna
  // změna, ne dvě. Klíč je volitelný: kdo ho nepošle, mzdy se nedotkne.
  remunerationOptions: (effectiveFrom: string) =>
    api.get<{ minimum_hourly_40h_minor: number | null; ruleset_id: string | null }>(
      '/payroll/employments/remuneration-options', { params: { effective_from: effectiveFrom } },
    ).then(response => response.data),
  addEmploymentTerms: (
    employmentId: number,
    rowVersion: number,
    payload: PayrollEmploymentTermsPayload & { monthly_gross_minor?: number | null; end_recurring_base?: boolean },
  ) =>
    api.put<{ employment: PayrollEmployment; warnings?: PayrollEmploymentSaveWarning[] }>(`/payroll/employments/${employmentId}/terms`, {
      row_version: rowVersion,
      ...payload,
    }).then(response => employmentSaveResult(response.data)),
  /**
   * OPRAVA platné verze podmínek — přepis na místě, bez nové verze.
   *
   * `effective_from` se běžně neposílá: účinnost je vlastnost opravované
   * verze a server si ji doplní z uložené hodnoty. Posune se jen výslovnou
   * opravou (`correct_effective_from: true`).
   */
  correctEmploymentTerms: (
    employmentId: number,
    rowVersion: number,
    payload: PayrollEmploymentTermsCorrectionPayload,
  ) =>
    api.patch<{ employment: PayrollEmployment; warnings?: PayrollEmploymentSaveWarning[] }>(
      `/payroll/employments/${employmentId}/terms/current`,
      { row_version: rowVersion, ...payload },
    ).then(response => employmentSaveResult(response.data)),
  employmentJmhzEvidenceOptions: () =>
    api.get<{ options: PayrollEmploymentJmhzEvidenceOptions }>(
      '/payroll/jmhz/employment-evidence-options',
    ).then(response => response.data.options),
  searchJmhzMunicipalities: (query: string, limit = 20) =>
    api.get<{ items: PayrollJmhzMunicipalityOption[] }>(
      '/payroll/jmhz/municipalities',
      { params: { q: query, limit } },
    ).then(response => response.data.items),
  // Hledání v CZ-ISCO běží na serveru — číselník má skoro dva tisíce položek
  // a do bundlu nepatří. Dotaz kratší než dva znaky vrátí 422, volající ho
  // proto vůbec nemá posílat.
  searchCzIsco: (query: string, limit = 20, effectiveOn?: string) =>
    api.get<PayrollCzIscoSearchResult>(
      '/payroll/cz-isco',
      { params: { q: query, limit, ...(effectiveOn ? { effective_on: effectiveOn } : {}) } },
    ).then(response => response.data),
  transitionEmployment: (
    employmentId: number,
    target: PayrollEmploymentStatus,
    payload: { row_version: number; effective_on: string; note?: string | null },
  ) =>
    api.post<{ employment: PayrollEmployment }>(
      `/payroll/employments/${employmentId}/transitions/${target}`,
      payload,
    ).then(response => response.data.employment),
  /**
   * Smazání vztahu, který vůbec neměl vzniknout. Není to náhrada za „nenástup" —
   * ten je záznam o tom, že člověk byl přijat a nenastoupil.
   */
  deleteEmployment: (employmentId: number, rowVersion: number) =>
    api.delete<{ deleted: boolean; cascade: PayrollDeleteCascade }>(
      `/payroll/employments/${employmentId}`,
      { data: { row_version: rowVersion } },
    ).then(response => response.data.cascade),
  deletePerson: (employeeId: number) =>
    api.delete<{ deleted: boolean; cascade: PayrollDeleteCascade }>(
      `/payroll/people/${employeeId}`,
    ).then(response => response.data.cascade),
  updateEmploymentChecklist: (
    employmentId: number,
    itemKey: string,
    payload: {
      row_version: number
      status: PayrollChecklistStatus
      note?: string | null
      /** Den žádosti zaměstnance — jen potvrzení o zdanitelných příjmech (§ 38j odst. 3 ZDP). */
      requested_on?: string | null
    },
  ) =>
    api.put<{ employment: PayrollEmployment }>(
      `/payroll/employments/${employmentId}/checklist/${itemKey}`,
      payload,
    ).then(response => response.data.employment),
  accountOptions: () =>
    api.get<{ accounts: PayrollAccountOption[] }>('/payroll/settings/account-options')
      .then(response => response.data.accounts),
  employerSettings: () =>
    api.get<PayrollEmployerSettingsResponse>('/payroll/settings/employer').then(response => response.data.settings),
  onboardingDefaults: () =>
    api.get<PayrollOnboardingDefaults>('/payroll/onboarding-defaults').then(response => response.data),
  saveEmployerSettings: (payload: PayrollEmployerSettingsPayload) =>
    api.put<PayrollEmployerSettingsResponse>('/payroll/settings/employer', payload).then(response => response.data.settings),
  officeRegistrations: (officeId: number) =>
    api.get<{ registrations: PayrollOfficeRegistration[] }>(`/payroll/settings/offices/${officeId}/registrations`)
      .then(response => response.data.registrations),
  createOfficeRegistration: (officeId: number, payload: Pick<PayrollOfficeRegistration,
    'effective_from' | 'social_security_variable_symbol' | 'source_reference'>) =>
    api.post<{ registration: PayrollOfficeRegistration }>(`/payroll/settings/offices/${officeId}/registrations`, payload)
      .then(response => response.data.registration),
  /**
   * Vezme zpět poslední uloženou registraci účtárny.
   *
   * Existuje kvůli špatně zadanému datu účinnosti: dřívější účinnost už
   * doplnit nejde, protože nová verze musí navazovat až za poslední uloženou.
   */
  deleteOfficeRegistration: (officeId: number, registrationId: number) =>
    api.delete<{ deleted: boolean }>(
      `/payroll/settings/offices/${officeId}/registrations/${registrationId}`,
    ).then(response => response.data.deleted),
  accidentInsuranceRates: () =>
    api.get<{ rates: PayrollAccidentInsuranceRate[] }>('/payroll/settings/accident-insurance-rates')
      .then(response => response.data.rates),
  createAccidentInsuranceRate: (payload: Pick<PayrollAccidentInsuranceRate,
    'institution_code' | 'rate_per_mille' | 'effective_from'>) =>
    api.post<{ rate: PayrollAccidentInsuranceRate }>('/payroll/settings/accident-insurance-rates', payload)
      .then(response => response.data.rate),
  // Celý sazebník přílohy č. 2 najednou — 8 skupin a 98 činností se do jedné
  // odpovědi vejdou, takže filtrování běží v prohlížeči a endpoint nemá dotaz.
  accidentInsuranceRateSchedule: () =>
    api.get<PayrollAccidentInsuranceRateSchedule>('/payroll/settings/accident-insurance-rate-schedule')
      .then(response => response.data),
  /**
   * `agenda_group` filtruje na SERVERU. Odfiltrovat si skupinu až z přijaté
   * stránky by znamenalo pager počítaný přes všechny agendy nad tabulkou,
   * která ukazuje jen jednu.
   */
  submissionOverview: (
    environment: PayrollRegzelEnvironment,
    period: string,
    options?: PayrollPageParams & { agenda_group?: PayrollSubmissionAgendaGroup },
  ) =>
    api.get<PayrollSubmissionOverviewResponse>('/payroll/submissions/overview', {
      params: {
        environment,
        period,
        ...(options?.agenda_group ? { agenda_group: options.agenda_group } : {}),
        ...pageParams(options),
      },
    }).then(response => response.data),
  /**
   * Fronta odchozích podání — všechno připravené a neodeslané napříč agendami.
   *
   * Na rozdíl od `submissionOverview` NEBERE období: podání po lhůtě je
   * typicky ze staršího měsíce, než jaký má účetní nastavený, a v přehledu
   * by ho proto nenašla.
   */
  submissionQueue: (
    environment: PayrollRegzelEnvironment,
    options?: PayrollPageParams & {
      agenda_code?: string | null
      sort?: PayrollSubmissionQueueSort
      submission_id?: number
    },
  ) =>
    api.get<PayrollSubmissionQueueResponse>('/payroll/submissions/queue', {
      params: {
        environment,
        ...(options?.submission_id ? { submission_id: options.submission_id } : {}),
        ...(options?.agenda_code ? { agenda_code: options.agenda_code } : {}),
        ...(options?.sort ? { sort: options.sort } : {}),
        ...pageParams(options),
      },
    }).then(response => response.data),
  /**
   * Hromadné odeslání JEDNÉ PORCE dávky (nejvýš `PAYROLL_QUEUE_BATCH_SIZE`).
   *
   * Odpověď je vždy 200 s výsledkem každé položky — „37 odesláno, 3 selhala"
   * není chyba požadavku. Volající porce řetězí sám, aby viděl průběh.
   */
  dispatchSubmissionBatch: (
    environment: PayrollRegzelEnvironment,
    items: { submission_id: number; idempotency_key: string; mode?: PayrollSubmissionDispatchMode }[],
  ) =>
    api.post<PayrollSubmissionQueueBatchResult>(
      '/payroll/submissions/queue/dispatch',
      { environment, items },
    ).then(response => response.data),
  /**
   * Zkontroluje hlásitelné změny u všech aktivních vztahů firmy.
   *
   * Bez tohohle běhu se změna zjistí jen tehdy, když někdo otevře kartu
   * konkrétního zaměstnance — a osmidenní lhůta mezitím tiše uteče.
   */
  detectPayrollChangesForCompany: (environment: PayrollRegzelEnvironment) =>
    api.post<PayrollChangeSweepResult>(
      '/payroll/submissions/queue/detect-changes',
      { environment },
    ).then(response => response.data),
  /**
   * Odeslání jednoho podání z fronty. `Idempotency-Key` je povinný: bez něj
   * by druhé kliknutí založilo druhé podání za totéž období, které úřad
   * odmítne jako duplicitu a vzít zpět už nejde.
   */
  dispatchSubmissionFromQueue: (
    environment: PayrollRegzelEnvironment,
    submissionId: number,
    idempotencyKey: string,
  ) =>
    api.post<PayrollSubmissionQueueDispatchResult>(
      `/payroll/submissions/queue/${submissionId}/dispatch`,
      { environment },
      { headers: { 'Idempotency-Key': idempotencyKey } },
    ).then(response => response.data),
  /**
   * Zahodí rozdělané odeslání, aby šlo podat znovu.
   *
   * Úřad zprávu převezme, ale zpracovat ji odmítne — třeba proto, že certifikát,
   * kterým je e-podání podepsané, není u OSSZ zapsaný v registru podávajících.
   * Odeslané pak nic není, ale podání uvízne ve stavu, ze kterého nevede cesta
   * zpět, a povinnost je z aplikace trvale nepodatelná.
   *
   * Důvodů takového odmítnutí je víc, než kolik jich jde z protokolu spolehlivě
   * rozpoznat, takže o opakování rozhoduje účetní, která odpověď úřadu vidí.
   * `reason` je povinný a putuje do ledgeru i do auditní stopy.
   */
  abandonSubmissionInQueue: (
    environment: PayrollRegzelEnvironment,
    submissionId: number,
    rowVersion: number,
    reason: string,
  ) =>
    api.post<PayrollSubmissionAbandonResult>(
      `/payroll/submissions/queue/${submissionId}/abandon`,
      { environment, row_version: rowVersion, reason },
    ).then(response => response.data),
  /**
   * „Zrušit přípravu" u zmrazeného, ale neodeslaného řádného měsíčního hlášení:
   * po opravě mzdy jde hlášení připravit znovu z opravené revize. Server
   * odmítne podání, které se už odesílalo. `confirm_not_sent` potvrzuje, že
   * hlášení neodešlo ani ručně přes ePortál; `reason` jde do auditní stopy.
   */
  withdrawUnsentSubmissionInQueue: (
    environment: PayrollRegzelEnvironment,
    submissionId: number,
    rowVersion: number,
    reason: string,
  ) =>
    api.post<{ submission: { id: number; status: string; row_version: number } }>(
      `/payroll/submissions/queue/${submissionId}/withdraw`,
      { environment, row_version: rowVersion, reason, confirm_not_sent: true },
    ).then(response => response.data),
  /**
   * Výslovné potvrzení opakování u podání „možná doručeno" (požadavek odešel,
   * odpověď nedorazila). Samo nic neodesílá, jen uvolní odeslání se stejným
   * GUID. Server ho odmítne, pokud je k podání načtený protokol se stejným
   * GUID (originál je u ČSSZ). `reason` je povinný a jde do ledgeru.
   */
  confirmSubmissionRetry: (
    environment: PayrollRegzelEnvironment,
    submissionId: number,
    reason: string,
  ) =>
    api.post<PayrollSubmissionRetryConfirmation>(
      `/payroll/submissions/queue/${submissionId}/confirm-retry`,
      { environment, reason },
    ).then(response => response.data),
  /**
   * Potvrdí, že je povinnost vyřízená, protože od úřadu už nic nepřijde.
   *
   * Zdravotní pojišťovna na přehled o platbě pojistného neodpovídá ničím, co
   * by šlo strojově přečíst — povinnost by tedy zůstala navždy „čeká na
   * výsledek". Server pustí jen agendu, u které je tohle doložené; u JMHZ
   * a registrací výsledek dorazí sám.
   *
   * `rowVersion` je verze POVINNOSTI (`item.row_version`), ne podání — mění
   * se povinnost. `note` je povinná a jde do historie, aby bylo poznat, že
   * měsíc uzavřel člověk a o co se opřel.
   */
  settleSubmission: (
    environment: PayrollRegzelEnvironment,
    submissionId: number,
    rowVersion: number,
    note: string,
  ) =>
    api.post<PayrollSubmissionSettlementResult>(
      `/payroll/submissions/${submissionId}/settle`,
      { environment, row_version: rowVersion, note },
    ).then(response => response.data),
  /**
   * Účetní podala hlášení MIMO aplikaci — na portálu úřadu — a dává to vědět.
   *
   * Od `settleSubmission` se liší tím, že projde i tam, kde úřad výsledek
   * normálně posílá sám (JMHZ): na podání, které aplikace neodeslala, žádný
   * protokol nedorazí. Uzavírá se POVINNOST, stav podání zůstává — aplikace
   * ho neodeslala a předstírat opak by bylo lhaní o původu.
   */
  markSubmissionFiledExternally: (
    environment: PayrollRegzelEnvironment,
    submissionId: number,
    rowVersion: number,
    filedOn: string,
    note: string,
  ) =>
    api.post<PayrollSubmissionSettlementResult>(
      `/payroll/submissions/${submissionId}/filed-externally`,
      { environment, row_version: rowVersion, filed_on: filedOn, note },
    ).then(response => response.data),
  /** Smí se podání ručně označit za přijaté a co se už ručně potvrdilo. */
  submissionManualAcceptance: (
    environment: PayrollRegzelEnvironment,
    submissionId: number,
  ) =>
    api.get<PayrollSubmissionManualAcceptanceOverview>(
      `/payroll/submissions/${submissionId}/manual-acceptance`,
      { params: { environment } },
    ).then(response => response.data),
  /**
   * Ruční označení podání za přijaté podle aplikace úřadu. Podání přejde na
   * přijaté se všemi následky, ale zůstává poznat, že to tvrdí člověk:
   * pozdější ověřený protokol má přednost a rozpor se ukáže jako nález.
   */
  acceptSubmissionManually: (
    environment: PayrollRegzelEnvironment,
    submissionId: number,
    input: PayrollSubmissionManualAcceptanceInput,
  ) => {
    const fd = new FormData()
    fd.append('environment', environment)
    fd.append('row_version', String(input.rowVersion))
    fd.append('variant', input.variant)
    fd.append('note', input.note)
    if (input.acceptedOn) fd.append('accepted_on', input.acceptedOn)
    if (input.attachment) fd.append('file', input.attachment)
    return api.post<PayrollSubmissionManualAcceptanceResult>(
      `/payroll/submissions/${submissionId}/manual-acceptance`,
      fd,
      {
        headers: {
          'Content-Type': 'multipart/form-data',
          'Idempotency-Key': input.idempotencyKey,
        },
      },
    ).then(response => response.data)
  },
  /**
   * Jeden měsíční přehled: co se za zvolené období generuje/odesílá, kam,
   * jakou cestou, do kdy a co s tím — přes VŠECHNY agendy i to, co appka
   * jen počítá nebo drží jako úkol bez podání (viz {@see PayrollMonthlyChecklistItem}).
   */
  monthGuide: (period: string, environment: PayrollRegzelEnvironment = 'production', signal?: AbortSignal) =>
    api.get<PayrollMonthGuideResponse>('/payroll/month-guide', {
      params: { period, environment },
      signal,
    }).then(response => response.data),
  monthlyChecklist: (environment: PayrollRegzelEnvironment, period: string, signal?: AbortSignal) =>
    api.get<PayrollMonthlyChecklistResponse>('/payroll/submissions/monthly-checklist', {
      params: { environment, period },
      signal,
    }).then(response => response.data),
  /**
   * Připraví JEDNU povinnost z přehledu — podání za tu agendu, to období
   * a tu pojišťovnu. Vrací, kolik podání vzniklo a kam se má uživatel podívat.
   */
  prepareMonthlyChecklistItem: (
    environment: PayrollRegzelEnvironment,
    preparation: PayrollMonthlyChecklistPreparation,
  ) =>
    api.post<PayrollMonthlyChecklistPreparationResult>(
      '/payroll/submissions/monthly-checklist/prepare',
      { environment, ...preparation },
    ).then(response => response.data),
  operationalHealth: () =>
    api.get<PayrollOperationalHealth>('/payroll/operational-health')
      .then(response => response.data),
  /**
   * Blížící se a zmeškané zákonné termíny za firmu. Bez období: jde o to, co
   * hoří teď, ne o vybraný měsíc.
   */
  deadlines: (
    environment: PayrollRegzelEnvironment = 'production',
    horizonDays?: number,
  ) => api.get<PayrollDeadlineOverview>('/payroll/deadlines', {
    params: {
      environment,
      ...(horizonDays === undefined ? {} : { horizon_days: horizonDays }),
    },
  }).then(response => response.data),
  /** Tentýž přehled po skupinách — u stovek lidí jeden řádek na druh povinnosti. */
  deadlineGroups: (
    environment: PayrollRegzelEnvironment = 'production',
    horizonDays?: number,
  ) => api.get<PayrollDeadlineGroupedOverview>('/payroll/deadlines/groups', {
    params: {
      environment,
      ...(horizonDays === undefined ? {} : { horizon_days: horizonDays }),
    },
  }).then(response => response.data),
  deadlineGroupItems: (query: PayrollDeadlineGroupItemsQuery) =>
    api.get<PayrollDeadlineGroupItemsPage>('/payroll/deadlines/items', { params: query })
      .then(response => response.data),
  /**
   * Hromadné odškrtnutí položek checklistu. Velká skupina se zpracuje po
   * dávkách: dokud `complete` není `true`, pošle se znovu s `after_id`.
   */
  completeDeadlineChecklist: (payload: PayrollDeadlineChecklistCompletePayload) =>
    api.post<PayrollDeadlineChecklistCompleteResult>('/payroll/deadlines/checklist/complete', payload)
      .then(response => response.data),
  statutoryObligationOverview: (
    environment: PayrollRegzelEnvironment,
    period: string,
  ) => api.get<PayrollStatutoryObligationOverview>(
    '/payroll/submissions/statutory-obligations',
    { params: { environment, period } },
  ).then(response => response.data),
  recordStatutoryObligationEvidence: (
    payload: PayrollStatutoryObligationEvidencePayload,
    idempotencyKey: string,
  ) => api.post<{
    evidence: PayrollStatutoryObligationEvidence
    created: boolean
  }>(
    '/payroll/submissions/statutory-obligations/evidence',
    payload,
    { headers: { 'Idempotency-Key': idempotencyKey } },
  ).then(response => response.data),
  submissionDetail: (submissionId: number) =>
    api.get<PayrollSubmissionDetail>(`/payroll/submissions/${submissionId}`)
      .then(response => response.data),
  submissionInbox: (
    environment: PayrollRegzelEnvironment,
    page?: PayrollPageParams & { status?: PayrollSubmissionInboxStatusFilter },
  ) =>
    api.get<PayrollSubmissionInboxResponse>('/payroll/submissions/inbox', {
      params: {
        environment,
        ...(page?.status === undefined ? {} : { status: page.status }),
        ...pageParams(page),
      },
    }).then(response => response.data),
  acknowledgeSubmissionInboxItem: (itemId: number, rowVersion: number) =>
    api.post<{ id: number; status: string; row_version: number }>(
      `/payroll/submissions/inbox/${itemId}/acknowledge`,
      { row_version: rowVersion },
    ).then(response => response.data),
  snoozeSubmissionInboxItem: (
    itemId: number,
    rowVersion: number,
    snoozedUntil: string,
    reason: string,
  ) =>
    api.post<{ id: number; status: string; row_version: number; snoozed_until: string }>(
      `/payroll/submissions/inbox/${itemId}/snooze`,
      { row_version: rowVersion, snoozed_until: snoozedUntil, reason },
    ).then(response => response.data),
  readSubmissionArtifactXml: async (submissionId: number, artifactId: number): Promise<string> =>
    (await fetchSubmissionArtifact(submissionId, artifactId)).data.text(),
  downloadSubmissionArtifact: async (
    submissionId: number,
    artifact: PayrollSubmissionDetail['artifacts'][number],
  ): Promise<void> => {
    const response = await fetchSubmissionArtifact(submissionId, artifact.id)
    const disposition = response.headers['content-disposition']
    const matchedFilename = typeof disposition === 'string'
      ? /filename="([^"]+)"/u.exec(disposition)?.[1]
      : undefined
    const extension = artifact.mime_type === 'application/xml'
      ? 'xml'
      : artifact.mime_type === 'application/pdf'
        ? 'pdf'
        : artifact.mime_type === 'application/zip'
          ? 'zip'
          : artifact.mime_type === 'application/json'
            ? 'json'
            : 'bin'
    const objectUrl = URL.createObjectURL(response.data)
    try {
      const anchor = document.createElement('a')
      anchor.href = objectUrl
      anchor.download = matchedFilename
        ?? `mzdove-podani-${submissionId}-artefakt-${artifact.id}.${extension}`
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally {
      URL.revokeObjectURL(objectUrl)
    }
  },
  /**
   * Mzdové účtárny, za které se z revize podává. Bez nich nemá uživatel kde
   * zjistit, kterou registraci má do náhledu poslat.
   */
  jmhzPvpojOffices: (revisionId: number) =>
    api.get<{ offices: PayrollJmhzPvpojOffice[] }>(
      `/payroll/submissions/jmhz-pvpoj/${revisionId}/offices`,
    ).then(response => response.data.offices),
  jmhzEmployerAnnualEvidence: (reportYear: number) =>
    api.get<PayrollJmhzEmployerAnnualEvidenceView>(
      `/payroll/submissions/jmhz-employer-annual-evidence/${reportYear}`,
    ).then(response => response.data),
  saveJmhzEmployerAnnualEvidence: (
    reportYear: number,
    payload: PayrollJmhzEmployerAnnualEvidencePayload,
  ) => api.post<PayrollJmhzEmployerAnnualEvidenceView>(
    `/payroll/submissions/jmhz-employer-annual-evidence/${reportYear}`,
    payload,
  ).then(response => response.data),
  jmhzPvpojPreview: (revisionId: number, officeId?: number | null) =>
    api.get<PayrollJmhzPvpojPreview>(
      `/payroll/submissions/jmhz-pvpoj/${revisionId}`,
      officeId == null ? undefined : { params: { office: officeId } },
    ).then(response => response.data),
  jmhzOrdinaryEvidence: (revisionId: number) =>
    api.get<PayrollJmhzOrdinaryEvidenceState>(
      `/payroll/submissions/jmhz-ordinary-evidence/${revisionId}`,
    ).then(response => response.data),
  jmhzIdentity: (
    employmentId: number,
    environment: PayrollRegzelEnvironment,
    onDate: string,
  ) => api.get<{ identity: PayrollJmhzIdentityStatus }>(
    `/payroll/jmhz/identities/${employmentId}`,
    { params: { environment, on_date: onDate } },
  ).then(response => response.data.identity),
  saveJmhzIdentity: (
    employmentId: number,
    payload: PayrollJmhzIdentityPayload,
  ) => api.put<{ assigned: Record<string, unknown> }>(
    `/payroll/jmhz/identities/${employmentId}`,
    payload,
  ).then(response => response.data.assigned),
  /**
   * Odkrytí plné hodnoty OIČ / ID PPV. Maska stačí na „je to vyplněné", ale ne
   * na porovnání s protokolem ČSSZ — a jediná dřívější cesta k hodnotě vedla
   * přes „Opravit", které ji přepíše.
   *
   * `reason` je povinný (10–500 znaků) a jde do auditní stopy. Kartě stačí
   * konstantní důvod: kdo se dívá a kdy, plyne ze záznamu, a dialog na každé
   * nahlédnutí by z běžné kontroly udělal obřad.
   */
  revealJmhzIdentity: (
    employmentId: number,
    environment: PayrollRegzelEnvironment,
    onDate: string,
  ) => api.post<{ reveal: PayrollJmhzIdentityReveal }>(
    `/payroll/jmhz/identities/${employmentId}/reveal`,
    {
      environment,
      on_date: onDate,
      reason: 'Zobrazení identifikátorů ČSSZ na kartě pracovního vztahu',
    },
  ).then(response => response.data.reveal),
  /**
   * `ozpWage` jen u vztahu s podporou zaměstnávání OZP (IN28): datum úhrady
   * mzdy včetně pojistného (10347) a výplata v hotovosti (10348). Srážky
   * 10349 až 10353 server odvodí ze zmrazené revize.
   */
  confirmJmhzOrdinaryEvidence: (
    revisionId: number,
    employmentId: number,
    idempotencyKey: string,
    ozpWage?: PayrollJmhzOzpWageInput,
    riskShiftCount?: number,
  ) => api.post<PayrollJmhzOrdinaryEvidence>(
    `/payroll/submissions/jmhz-ordinary-evidence/${revisionId}/${employmentId}`,
    {
      facts: {
        reportable_wage_deductions_recorded: false,
        employee_social_discount_claimed: false,
        specific_legal_fact_occurred: false,
        ozp_employment_support_claimed: ozpWage !== undefined,
        deep_mining_work_occurred: false,
      },
      evidence_confirmed: true,
      ...(ozpWage === undefined ? {} : { ozp_wage: ozpWage }),
      ...(riskShiftCount === undefined ? {} : { risk_shift_count: riskShiftCount }),
    },
    { headers: { 'Idempotency-Key': idempotencyKey } },
  ).then(response => response.data),
  freezeJmhzPreparation: (
    revisionId: number,
    idempotencyKey: string,
    environment: 'test' | 'production' = 'production',
  ) => api.post<PayrollJmhzPreparation>(
    `/payroll/submissions/jmhz-preparation/${revisionId}`,
    { environment },
    { headers: { 'Idempotency-Key': idempotencyKey } },
  ).then(response => response.data),
  jmhzXmlDryRun: (
    preparationId: number,
    environment: 'test' | 'production' = 'production',
    officeId?: number | null,
  ) => api.get<PayrollJmhzXmlDryRun>(
    `/payroll/submissions/jmhz-xml-dry-run/${preparationId}`,
    {
      params: officeId == null
        ? { environment }
        : { environment, office: officeId },
    },
  ).then(response => response.data),
  /**
   * `confirmLateDiscount`: účetní vědomě potvrdila varování kontroly 290
   * (hlášení po splatnosti se slevou na pojistném). Bez potvrzení server
   * vrátí 409 s kódem {@link PAYROLL_JMHZ_LATE_DISCOUNT_CONFIRMATION}.
   */
  freezeJmhzSubmission: (
    preparationId: number,
    obligationId: number | null,
    environment: PayrollJmhzTransportEnvironment,
    officeId?: number | null,
    confirmLateDiscount = false,
    confirmRegistrationSettling = false,
  ) => api.post<PayrollJmhzFrozenSubmission>(
    `/payroll/submissions/jmhz-freeze/${preparationId}`,
    {
      environment,
      ...(obligationId == null ? {} : { obligation_id: obligationId }),
      ...(officeId == null ? {} : { office: officeId }),
      ...(confirmLateDiscount ? { confirm_late_discount: true } : {}),
      ...(confirmRegistrationSettling ? { confirm_registration_settling: true } : {}),
    },
  ).then(response => response.data),
  /** Odložení vztahů z řádného hlášení za mzdový běh revize. */
  jmhzDeferrals: (
    revisionId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.get<PayrollJmhzDeferralList>(
    '/payroll/submissions/jmhz-deferrals',
    { params: { revision: revisionId, environment } },
  ).then(response => response.data),
  /**
   * Odloží blokovaný vztah (a s ním souběžné vztahy téže osoby v registraci)
   * z řádného hlášení. Důvod je povinný a jde do auditní stopy.
   */
  deferJmhzEmployment: (input: {
    environment: PayrollJmhzTransportEnvironment
    preparationId: number
    employmentId: number
    officeId?: number | null
    reason: string
  }) => api.post<PayrollJmhzDeferralCreated>(
    '/payroll/submissions/jmhz-deferrals',
    {
      environment: input.environment,
      preparation_id: input.preparationId,
      employment_id: input.employmentId,
      ...(input.officeId == null ? {} : { office: input.officeId }),
      reason: input.reason,
    },
  ).then(response => response.data),
  revokeJmhzDeferral: (
    deferralId: number,
    rowVersion: number,
    reason: string,
  ) => api.post<{ revoked_ids: number[], employee_id: number, source_revision_id: number }>(
    `/payroll/submissions/jmhz-deferrals/${deferralId}/revoke`,
    { row_version: rowVersion, reason },
  ).then(response => response.data),
  /** Odloží jedním důvodem všechny dotčené osoby přípravy (nebo zadané vztahy). */
  deferJmhzEmployments: (input: {
    environment: PayrollJmhzTransportEnvironment
    preparationId: number
    officeId?: number | null
    employmentIds?: number[] | null
    reason: string
  }) => api.post<PayrollJmhzBulkDeferral>(
    '/payroll/submissions/jmhz-deferrals/bulk',
    {
      environment: input.environment,
      preparation_id: input.preparationId,
      ...(input.officeId == null ? {} : { office: input.officeId }),
      ...(input.employmentIds == null ? {} : { employment_ids: input.employmentIds }),
      reason: input.reason,
    },
  ).then(response => response.data),
  /** Převezme trvající odložení starší revize do revize přípravy. */
  carryOverJmhzDeferrals: (input: {
    environment: PayrollJmhzTransportEnvironment
    preparationId: number
    officeId?: number | null
  }) => api.post<PayrollJmhzDeferralCarryOver>(
    '/payroll/submissions/jmhz-deferrals/carry-over',
    {
      environment: input.environment,
      preparation_id: input.preparationId,
      ...(input.officeId == null ? {} : { office: input.officeId }),
    },
  ).then(response => response.data),
  /** Doplní všechny odložené vztahy jedním opravným hlášením za registraci. */
  completeAllJmhzDeferrals: (
    revisionId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.post<PayrollJmhzDeferralCompleteAll>(
    '/payroll/submissions/jmhz-deferrals/complete-all',
    { revision: revisionId, environment },
  ).then(response => response.data),
  /** Doplní formulář odloženého vztahu opravným hlášením (jen zmrazí). */
  completeJmhzDeferral: (
    deferralId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.post<PayrollJmhzCorrectiveSubmission & { preparation_id: number, completed_employment_ids: number[] }>(
    `/payroll/submissions/jmhz-deferrals/${deferralId}/complete`,
    { environment },
  ).then(response => response.data),
  previewEmploymentRegistration: (
    employmentId: number,
    environment: 'test' | 'production' = 'production',
    eventId?: number | null,
    mode: PayrollRegistrationMode = 'auto',
    options: PayrollRegistrationOptions = {},
  ) => api.get<PayrollRegistrationPreview>(
    `/payroll/submissions/registration/${employmentId}`,
    {
      params: {
        environment,
        ...(eventId == null ? {} : { event_id: eventId }),
        ...(mode === 'full' ? { registration_mode: 'full' } : {}),
        ...(options.startNotKnownInAdvance === true ? { start_not_known_in_advance: true } : {}),
      },
    },
  ).then(response => response.data),
  /** Živá přihláška vztahu (P1/A1) po načtení karty; `null` = žádná není. */
  currentEmploymentRegistration: (
    employmentId: number,
    environment: 'test' | 'production' = 'production',
  ) => api.get<{ submission: PayrollRegistrationCurrent | null }>(
    `/payroll/submissions/registration/${employmentId}/current`,
    { params: { environment } },
  ).then(response => response.data.submission),
  prepareEmploymentRegistration: (
    employmentId: number,
    environment: 'test' | 'production' = 'production',
    eventId?: number | null,
    mode: PayrollRegistrationMode = 'auto',
    options: PayrollRegistrationOptions = {},
  ) => api.post<PayrollRegistrationSubmission>(
    `/payroll/submissions/registration/${employmentId}`,
    {
      environment,
      ...(eventId == null ? {} : { event_id: eventId }),
      ...(mode === 'full' ? { registration_mode: 'full' } : {}),
      ...(options.startNotKnownInAdvance === true ? { start_not_known_in_advance: true } : {}),
      ...(options.replacesSubmissionId == null ? {} : { replaces_submission_id: options.replacesSubmissionId }),
    },
  ).then(response => response.data),
  employmentRegistrationA1Profile: (
    employmentId: number,
  ) => api.get<PayrollRegistrationA1View>(
    `/payroll/submissions/registration/${employmentId}/a1-profile`,
  ).then(response => response.data),
  saveEmploymentRegistrationA1Profile: (
    employmentId: number,
    payload: PayrollRegistrationA1ProfilePayload,
  ) => api.put<{ profile: PayrollRegistrationA1Profile }>(
    `/payroll/submissions/registration/${employmentId}/a1-profile`,
    payload,
  ).then(response => response.data.profile),
  /**
   * Kontrola úplnosti profilu A1. Nic neukládá — vrací seznam vadných polí,
   * aby je formulář označil tam, kde se vyplňují. Pravidla drží server, jinak
   * by se kontrola ve formuláři rozešla s tou, na které padá podání.
   */
  checkEmploymentRegistrationA1Profile: (
    employmentId: number,
    payload: PayrollRegistrationA1ProfilePayload,
  ) => api.post<PayrollRegistrationA1Check>(
    `/payroll/submissions/registration/${employmentId}/a1-profile/check`,
    payload,
  ).then(response => response.data),
  /**
   * Opačný směr než „Vyplnit znovu podle karty": hodnota z formuláře se
   * zapíše do evidence osoby a pracovního vztahu. Odpověď říká, co se zapsalo,
   * co ne a proč, a nese přepočítaný seznam rozdílů.
   */
  writeEmploymentRegistrationA1MasterData: (
    employmentId: number,
    fields: string[],
  ) => api.post<PayrollRegistrationA1MasterDataResult>(
    `/payroll/submissions/registration/${employmentId}/a1-profile/master-data`,
    { fields },
  ).then(response => response.data),
  /**
   * Přepočet detekce změn hlásitelných do registru pojištěnců.
   *
   * POST, ne GET: přepočet zakládá návrhy povinností s běžící osmidenní
   * lhůtou, takže to není bezpečná operace, kterou by směl zopakovat prefetch.
   */
  detectEmploymentRegistrationChanges: (
    employmentId: number,
    environment: PayrollJmhzTransportEnvironment = 'production',
  ) => api.post<PayrollRegistrationChangeDetection>(
    `/payroll/submissions/registration/${employmentId}/changes`,
    { environment },
  ).then(response => response.data),
  /**
   * Ohlásí navrženou změnu. `effectiveOn` (volitelné) přepíše navrženou
   * platnost změny; osmidenní lhůta tím nehne, běží ode dne zjištění.
   */
  fileEmploymentRegistrationChange: (
    employmentId: number,
    proposalId: number,
    environment: PayrollJmhzTransportEnvironment = 'production',
    effectiveOn?: string | null,
  ) => api.post<{ event: PayrollRegistrationEvent; proposal_id: number }>(
    `/payroll/submissions/registration/${employmentId}/changes/${proposalId}/file`,
    {
      environment,
      ...(effectiveOn ? { effective_on: effectiveOn } : {}),
    },
  ).then(response => response.data),
  dismissEmploymentRegistrationChange: (
    employmentId: number,
    proposalId: number,
    note: string,
    environment: PayrollJmhzTransportEnvironment = 'production',
  ) => api.post<{ proposal_id: number; status: string }>(
    `/payroll/submissions/registration/${employmentId}/changes/${proposalId}/dismiss`,
    { environment, note },
  ).then(response => response.data),
  employmentRegistrationEvents: (
    employmentId: number,
    environment: PayrollJmhzTransportEnvironment = 'production',
  ) => api.get<{ items: PayrollRegistrationEvent[] }>(
    `/payroll/submissions/registration/${employmentId}/events`,
    { params: { environment } },
  ).then(response => response.data.items),
  approveEmploymentRegistrationEvent: (
    employmentId: number,
    payload: PayrollRegistrationEventInput,
  ) => api.post<PayrollRegistrationEvent>(
    `/payroll/submissions/registration/${employmentId}/events`,
    payload,
  ).then(response => response.data),
  registrationCompletionCandidates: (
    environment: PayrollJmhzTransportEnvironment,
  ) => api.get<PayrollRegistrationCompletionCandidates>(
    '/payroll/submissions/registration-completion',
    { params: { environment } },
  ).then(response => response.data),
  completeRegistrationProfiles: (payload: {
    environment: PayrollJmhzTransportEnvironment
    employment_ids: number[]
    completion: 'full' | 'minimal'
    effective_on?: string
  }) => api.post<PayrollRegistrationCompletionResult>(
    '/payroll/submissions/registration-completion',
    payload,
  ).then(response => response.data),
  registrationA1Candidates: (
    environment: PayrollJmhzTransportEnvironment,
    period: { from?: string, to?: string } = {},
  ) => api.get<PayrollRegistrationA1Candidates>(
    '/payroll/submissions/registration-a1',
    { params: { environment, ...period } },
  ).then(response => response.data),
  setRegistrationA1Defaults: (payload: {
    employment_ids: number[]
    defaults: PayrollRegistrationA1Defaults
    overwrite: boolean
    split_house_number: boolean
  }) => api.post<PayrollRegistrationA1DefaultsResult>(
    '/payroll/submissions/registration-a1/defaults',
    payload,
  ).then(response => response.data),
  prepareRegistrationA1Batch: (payload: {
    environment: PayrollJmhzTransportEnvironment
    employment_ids: number[]
  }) => api.post<PayrollRegistrationA1BatchResult>(
    '/payroll/submissions/registration-a1',
    payload,
  ).then(response => response.data),
  sendEmploymentRegistrationTransport: (
    submissionId: number,
    environment: PayrollJmhzTransportEnvironment,
    idempotencyKey: string,
  ) => api.post<PayrollRegistrationTransportResult>(
    `/payroll/submissions/registration-transport/${submissionId}`,
    { environment },
    { headers: { 'Idempotency-Key': idempotencyKey } },
  ).then(response => response.data),
  employmentRegistrationTransportStatus: (
    submissionId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.get<PayrollRegistrationTransportStatus>(
    `/payroll/submissions/registration-transport/${submissionId}`,
    { params: { environment } },
  ).then(response => response.data),
  /**
   * Ruční dotaz na výsledek PREZEC/REGZEC. Registrace nemají automatický poll;
   * každé síťové volání vyvolá účetní z detailu pracovního vztahu.
   */
  pollEmploymentRegistrationTransportAttempt: (
    attemptId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.post<PayrollJmhzTransportPoll>(
    `/payroll/submissions/registration-transport/${attemptId}/poll`,
    { environment },
  ).then(response => response.data),
  closeEmploymentRegistrationTransportAttempt: (
    attemptId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.post<{
    closed: boolean
    already_closed: boolean
    attempt: PayrollJmhzTransportAttempt
  }>(
    `/payroll/submissions/registration-transport/${attemptId}/close`,
    { environment },
  ).then(response => response.data),
  /** NEMPRI, HZUPN a OZUSPOJ přes VREP; výsledek se zjišťuje ručně. */
  sendCsszFormTransport: (
    submissionId: number,
    environment: PayrollJmhzTransportEnvironment,
    idempotencyKey: string,
  ) => api.post<PayrollCsszFormTransportResult>(
    `/payroll/submissions/cssz-form-transport/${submissionId}`,
    { environment },
    { headers: { 'Idempotency-Key': idempotencyKey } },
  ).then(response => response.data),
  csszFormTransportStatus: (
    submissionId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.get<PayrollCsszFormTransportStatus>(
    `/payroll/submissions/cssz-form-transport/${submissionId}`,
    { params: { environment } },
  ).then(response => response.data),
  pollCsszFormTransportAttempt: (
    attemptId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.post<PayrollCsszFormTransportPoll>(
    `/payroll/submissions/cssz-form-transport/${attemptId}/poll`,
    { environment },
  ).then(response => response.data),
  closeCsszFormTransportAttempt: (
    attemptId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.post<{
    closed: boolean
    already_closed: boolean
    attempt: PayrollJmhzTransportAttempt
  }>(
    `/payroll/submissions/cssz-form-transport/${attemptId}/close`,
    { environment },
  ).then(response => response.data),
  downloadJmhzPvpojPreview: async (
    preview: PayrollJmhzPvpojPreview,
  ): Promise<void> => {
    const response = await api.get<Blob>(
      `/payroll/submissions/jmhz-pvpoj/${preview.revision_id}/download`,
      {
        responseType: 'blob',
        // Stažení musí trefit TUTÉŽ registraci jako náhled — jinak by soubor
        // pojmenovaný podle jedné účtárny nesl čísla jiné.
        params: { office: preview.office.office_id },
      },
    )
    const objectUrl = URL.createObjectURL(response.data)
    try {
      const anchor = document.createElement('a')
      anchor.href = objectUrl
      anchor.download = preview.filename
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally {
      URL.revokeObjectURL(objectUrl)
    }
  },
  healthPaymentOverviews: (revisionId: number) =>
    api.get<{
      items: PayrollHealthPaymentOverview[]
      /** Pojišťovny, jejichž přehled nešel sestavit; přehledy ostatních se vypíšou dál. */
      failures?: Array<{ insurer_code: string; code: string; message: string }>
      electronic_submission: {
        direct_portal: { supported: false; reason_code: string }
        isds: {
          supported: true
          requires_ready: true
          requires_production_gate: true
          requires_user_confirmation: true
        }
      }
    }>(`/payroll/submissions/health-overviews/${revisionId}`)
      .then(response => response.data),
  downloadHealthPaymentOverview: async (
    overview: PayrollHealthPaymentOverview,
  ): Promise<void> => {
    const response = await api.get<Blob>(
      `/payroll/submissions/health-overviews/${overview.revision_id}/${overview.insurer.code}/download`,
      { responseType: 'blob' },
    )
    const disposition = response.headers['content-disposition']
    const matchedFilename = typeof disposition === 'string'
      ? /filename="([^"]+)"/u.exec(disposition)?.[1]
      : undefined
    const contentType = String(
      response.headers['content-type'] ?? response.data.type,
    )
    const extension = contentType.includes('pdf') ? 'pdf' : 'xml'
    const objectUrl = URL.createObjectURL(response.data)
    try {
      const anchor = document.createElement('a')
      anchor.href = objectUrl
      anchor.download = matchedFilename
        ?? `zp-prehled-${overview.period}-${overview.insurer.code}-revize-${overview.revision_id}.${extension}`
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally {
      URL.revokeObjectURL(objectUrl)
    }
  },
  eldpStatement: (params: {
    employment_id: number
    year: number
    environment: PayrollRegzelEnvironment
  }) =>
    api.get<{
      statement: PayrollEldpStatement | null
      supported: PayrollEldpSupport
      eligibility: PayrollEldpEligibility
      manual_completion: PayrollEldpManualCompletionOverview | null
    }>('/payroll/submissions/eldp', { params })
      .then(response => response.data),
  prepareEldp: (payload: {
    employment_id: number
    year: number
    environment: PayrollRegzelEnvironment
    excluded_days_confirmed: boolean
    death_on?: string | null
    requested_by_authority: boolean
    authority_request_received_on: string | null
    /** Lhůta uvedená ve výzvě; od roku 2027 ji neurčuje zákon, ale výzva. */
    authority_request_due_on?: string | null
    /** Výslovně potvrzené důchodové údaje; kód ELDP i vedení listu na nich stojí. */
    pension_status: PayrollEldpPensionStatus
    note: string
    idempotency_key: string
    /** Opravný evidenční list k poslednímu zmrazenému listu rozsahu. */
    correction?: boolean
    /** Datum vyhotovení; bez něj server vezme konec posledního zúčtovaného měsíce. */
    prepared_on?: string | null
    /** Výzva z evidence výzev; údaje výzvy (doručení, lhůta, úmrtí) převezme server z ní. */
    pension_request_id?: number | null
  }) =>
    api.post<{ statement: PayrollEldpPrepared }>('/payroll/submissions/eldp', payload)
      .then(response => response.data.statement),
  /**
   * Stejnopis zmrazeného evidenčního listu (PDF): pro zaměstnance, nebo pro
   * evidenci zaměstnavatele s polem pro podpis pojištěnce.
   */
  downloadEldpCopy: async (params: {
    employment_id: number
    year: number
    environment: PayrollRegzelEnvironment
    variant?: 'employee' | 'employer'
  }): Promise<void> => {
    const response = await api.get<Blob>('/payroll/submissions/eldp/copy', {
      params,
      responseType: 'blob',
    })
    const objectUrl = URL.createObjectURL(response.data)
    try {
      const anchor = document.createElement('a')
      anchor.href = objectUrl
      anchor.download = params.variant === 'employer'
        ? `stejnopis-eldp-${params.year}-${params.employment_id}-evidence.pdf`
        : `stejnopis-eldp-${params.year}-${params.employment_id}.pdf`
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally {
      URL.revokeObjectURL(objectUrl)
    }
  },
  completeEldp: (statementId: number, payload: {
    environment: PayrollRegzelEnvironment
    expected_obligation_row_version: number
    authority_status: PayrollEldpAuthorityStatus
    confirmation_document_id: number
    authority_reference: string
    confirmed_on: string
    idempotency_key: string
  }) =>
    api.post<{ manual_completion: PayrollEldpManualCompletionResult }>(
      `/payroll/submissions/eldp/${statementId}/manual-completion`,
      payload,
    ).then(response => response.data.manual_completion),
  regzelProfile: () =>
    api.get<PayrollRegzelProfileResponse>('/payroll/submissions/regzel/profile')
      .then(response => response.data),
  saveRegzelProfile: (payload: PayrollRegzelProfilePayload) =>
    api.put<{ profile: PayrollRegzelProfile }>('/payroll/submissions/regzel/profile', payload)
      .then(response => response.data.profile),
  regzelSnapshots: (environment: PayrollRegzelEnvironment, page?: PayrollPageParams) =>
    api.get<{
      environment: PayrollRegzelEnvironment
      items: PayrollRegzelSnapshot[]
      total: number
      limit: number
      offset: number
    }>('/payroll/submissions/regzel/snapshots', {
      params: { environment, ...pageParams(page) },
    }).then(response => response.data),
  /**
   * Bez `evidence_confirmed` — správnost údajů se potvrzuje jednou při uložení
   * profilu, ne znovu před každou přípravou XML. Server flag už nevyžaduje.
   */
  prepareRegzel: (payload: {
    office_id: number
    environment: PayrollRegzelEnvironment
    idempotency_key: string
  }) =>
    api.post<{ snapshot: PayrollRegzelSnapshot }>('/payroll/submissions/regzel/prepare', payload)
      .then(response => response.data.snapshot),
  downloadRegzelSnapshot: async (snapshot: PayrollRegzelSnapshot): Promise<void> => {
    const response = await api.get<Blob>(
      `/payroll/submissions/regzel/snapshots/${snapshot.id}/xml`,
      {
        params: { environment: snapshot.environment },
        responseType: 'blob',
      },
    )
    const objectUrl = URL.createObjectURL(response.data)
    try {
      const anchor = document.createElement('a')
      anchor.href = objectUrl
      anchor.download = `REGZELDOPL25-${snapshot.environment === 'test' ? 'TEST' : 'PRODUKCE'}-${snapshot.id}.xml`
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally {
      URL.revokeObjectURL(objectUrl)
    }
  },
  employerPolicies: (effectiveOn?: string, page?: PayrollPageParams) =>
    api.get<{ policies: PayrollEmployerPolicy[]; total: number }>('/payroll/settings/policies', {
      params: {
        ...(effectiveOn ? { effective_on: effectiveOn } : {}),
        ...pageParams(page),
      },
    }).then(response => ({
      items: response.data.policies,
      total: response.data.total,
    })),
  createEmployerPolicy: (payload: PayrollEmployerPolicyPayload) =>
    api.post<{ policy: PayrollEmployerPolicy }>('/payroll/settings/policies', payload)
      .then(response => response.data.policy),
  updateEmployerPolicy: (id: number, payload: PayrollEmployerPolicyPayload) =>
    api.put<{ policy: PayrollEmployerPolicy }>(`/payroll/settings/policies/${id}`, payload)
      .then(response => response.data.policy),
  payrollSetupCheck: (effectiveOn: string) =>
    api.get<{ setup: PayrollSetupCheck }>('/payroll/setup-check', {
      params: { effective_on: effectiveOn },
    }).then(response => response.data.setup),
  institutionAccounts: (effectiveOn?: string) =>
    api.get<{ accounts: PayrollInstitutionAccount[] }>('/payroll/settings/institution-accounts', {
      params: effectiveOn ? { effective_on: effectiveOn } : undefined,
    }).then(response => response.data.accounts),
  createInstitutionAccount: (payload: PayrollInstitutionAccountCreatePayload) =>
    api.post<{ account: PayrollInstitutionAccount }>('/payroll/settings/institution-accounts', payload)
      .then(response => response.data.account),
  updateInstitutionAccount: (id: number, payload: PayrollInstitutionAccountUpdatePayload) =>
    api.put<{ account: PayrollInstitutionAccount }>(`/payroll/settings/institution-accounts/${id}`, payload)
      .then(response => response.data.account),
  deleteInstitutionAccount: (id: number, rowVersion: number) =>
    api.delete<{ deleted: boolean; cascade: PayrollDeleteCascade }>(
      `/payroll/settings/institution-accounts/${id}`,
      { data: { row_version: rowVersion } },
    ).then(response => response.data.cascade),
  payrollDimensions: (dimensionType?: PayrollDimensionType) =>
    api.get<{ dimensions: PayrollDimension[] }>('/payroll/settings/dimensions', {
      params: dimensionType ? { type: dimensionType } : undefined,
    }).then(response => response.data.dimensions),
  createPayrollDimension: (payload: PayrollDimensionPayload) =>
    api.post<{ dimension: PayrollDimension }>('/payroll/settings/dimensions', payload)
      .then(response => response.data.dimension),
  updatePayrollDimension: (id: number, payload: PayrollDimensionPayload) =>
    api.put<{ dimension: PayrollDimension }>(`/payroll/settings/dimensions/${id}`, payload)
      .then(response => response.data.dimension),
  deletePayrollDimension: (id: number) =>
    api.delete<{ deleted: boolean }>(`/payroll/settings/dimensions/${id}`)
      .then(response => response.data.deleted),
  payrollCompanyDimensionValues: () =>
    api.get<{ values: PayrollCompanyDimensionValue[] }>('/payroll/settings/dimensions/company-values')
      .then(response => response.data.values),
  dimensionCostReport: (year: number) =>
    api.get<{ report: PayrollDimensionCostReport }>(`/payroll/reports/dimension-costs/${year}`)
      .then(response => response.data.report),
  /**
   * Souhrn navazujících agend jednoho vztahu (rozcestník na kartě zaměstnance).
   *
   * Jeden dotaz místo deseti: bez něj by karta musela sáhnout do každé agendy
   * zvlášť a tři z nich vracejí celý měsíc za celou firmu. Agendy, na které
   * uživatel nemá právo, server do odpovědi vůbec nedá.
   */
  employmentAgendaSummary: (employmentId: number) =>
    api.get<{ summary: PayrollEmploymentAgendaSummary }>(
      `/payroll/employments/${employmentId}/agenda-summary`,
    ).then(response => response.data.summary),
  employmentSurchargePolicies: (employmentId: number, effectiveOn?: string) =>
    api.get<PayrollEmploymentSurchargePolicies>(
      `/payroll/employments/${employmentId}/surcharge-policies`,
      { params: effectiveOn ? { effective_on: effectiveOn } : {} },
    ).then(response => response.data),
  hourlyEvidence: (employmentId: number, period: string, offset = 0) =>
    api.get<PayrollHourlyEvidenceResponse>(`/payroll/employments/${employmentId}/hourly-evidence`, { params: { period, offset } }).then(response => response.data),
  saveHourlyEvidence: (employmentId: number, payload: PayrollHourlyHolidayEvidence & {
    period: string
    row_version: number
    reason?: string
    work_source_hash: string
    premium_segments: PayrollHourlyPremiumSegment[]
  }) => api.post<PayrollHourlyEvidenceResponse>(`/payroll/employments/${employmentId}/hourly-evidence`, payload).then(response => response.data),
  createEmploymentSurchargePolicy: (
    employmentId: number,
    payload: PayrollEmploymentSurchargePolicyPayload,
  ) => api.post<{ policy: PayrollEmploymentSurchargePolicy }>(
    `/payroll/employments/${employmentId}/surcharge-policies`,
    payload,
  ).then(response => response.data.policy),
  updateEmploymentSurchargePolicy: (
    employmentId: number,
    policyId: number,
    payload: PayrollEmploymentSurchargePolicyUpdatePayload,
  ) => api.put<{ policy: PayrollEmploymentSurchargePolicy }>(
    `/payroll/employments/${employmentId}/surcharge-policies/${policyId}`,
    payload,
  ).then(response => response.data.policy),
  moveEmploymentSurchargePolicyStart: (
    employmentId: number,
    policyId: number,
    payload: { valid_from: string, row_version: number },
  ) => api.post<{ policy: PayrollEmploymentSurchargePolicy }>(
    `/payroll/employments/${employmentId}/surcharge-policies/${policyId}/valid-from`,
    payload,
  ).then(response => response.data.policy),
  closeEmploymentSurchargePolicy: (
    employmentId: number,
    policyId: number,
    payload: PayrollEmploymentSurchargePolicyClosePayload,
  ) => api.post<{ policy: PayrollEmploymentSurchargePolicy }>(
    `/payroll/employments/${employmentId}/surcharge-policies/${policyId}/close`,
    payload,
  ).then(response => response.data.policy),

  employmentDimensions: (employmentId: number) =>
    api.get<{ dimensions: PayrollEmploymentDimension[] }>(`/payroll/employments/${employmentId}/dimensions`)
      .then(response => response.data.dimensions),
  createEmploymentDimension: (employmentId: number, payload: PayrollEmploymentDimensionPayload) =>
    api.post<{ dimension: PayrollEmploymentDimension }>(
      `/payroll/employments/${employmentId}/dimensions`,
      payload,
    ).then(response => response.data.dimension),
  updateEmploymentDimension: (
    employmentId: number,
    assignmentId: number,
    payload: PayrollEmploymentDimensionPayload,
  ) =>
    api.put<{ dimension: PayrollEmploymentDimension }>(
      `/payroll/employments/${employmentId}/dimensions/${assignmentId}`,
      payload,
    ).then(response => response.data.dimension),
  splitEmploymentDimension: (employmentId: number, payload: PayrollEmploymentDimensionSplitPayload) =>
    api.post<{ dimensions: PayrollEmploymentDimension[] }>(
      `/payroll/employments/${employmentId}/dimension-splits`,
      payload,
    ).then(response => response.data.dimensions),
  /**
   * `employeeId` zúží seznam na jednu osobu už na serveru. Zužovat načtenou
   * stránku v prohlížeči nešlo: dokument z jiné strany se tiše neprojevil.
   */
  listDocuments: (period: string, page?: PayrollPageParams, employeeId?: number) =>
    api.get<PayrollDocumentList>('/payroll/documents', {
      params: {
        period,
        ...pageParams(page),
        ...(employeeId ? { employee_id: employeeId } : {}),
      },
    }).then(response => response.data),
  /**
   * Skryje nahrazenou verzi dokumentu ze seznamu. Soubor se nemaže - tabulka
   * dokumentů je neměnná, protože je to doklad o tom, co zaměstnanec dostal.
   */
  hideDocument: (documentId: number) =>
    api.delete<{
      document_id: number
      document_kind: string
      document_revision_no: number
    }>(`/payroll/documents/${documentId}`).then(response => response.data),
  listAnnualDocuments: (year: number, page?: PayrollPageParams, employeeId?: number) =>
    api.get<PayrollAnnualDocumentList>('/payroll/documents/annual', {
      params: {
        year,
        ...pageParams(page),
        ...(employeeId ? { employee_id: employeeId } : {}),
      },
    }).then(response => response.data),
  listAnnualSettlements: (
    year: number,
    page?: PayrollPageParams,
    filters?: { search?: string; state?: PayrollAnnualSettlementListState; employees?: number[] },
  ) =>
    api.get<PayrollAnnualSettlementList>(`/payroll/annual-settlements/${year}`, {
      params: {
        ...pageParams(page),
        ...(filters?.search ? { search: filters.search } : {}),
        ...(filters?.state && filters.state !== 'all' ? { state: filters.state } : {}),
        ...(filters?.employees?.length ? { employees: filters.employees.join(',') } : {}),
      },
    }).then(response => response.data),
  previewAnnualSettlement: (year: number, employeeId: number) =>
    api.get<PayrollAnnualSettlementPreview>(
      `/payroll/annual-settlements/${year}/people/${employeeId}`,
    ).then(response => response.data),
  bulkSetAnnualSettlementRequestStatus: (
    year: number,
    employeeIds: number[],
    requestStatus: 'requested' | 'not_requested',
  ) =>
    api.put<{ created: number, updated: number }>(
      `/payroll/annual-settlements/${year}/requests/bulk`,
      { employee_ids: employeeIds, request_status: requestStatus },
    ).then(response => response.data),
  saveAnnualSettlementRequest: (
    year: number,
    employeeId: number,
    payload: PayrollAnnualSettlementRequestPayload,
  ) =>
    api.put<{ request: PayrollAnnualSettlementRequest }>(
      `/payroll/annual-settlements/${year}/people/${employeeId}/request`,
      payload,
    ).then(response => response.data.request),
  /**
   * Uloží CELÝ seznam potvrzení od předchozích plátců za rok (§ 38ch odst. 3).
   * Doklady dávají smysl jen jako úplná sada od všech předchozích plátců,
   * takže se posílají jedním požadavkem, ne po řádcích.
   */
  saveAnnualSettlementCertificates: (
    year: number,
    employeeId: number,
    certificates: PayrollAnnualSettlementCertificatePayload[],
  ) =>
    api.put<{ certificates: PayrollAnnualSettlementCertificate[] }>(
      `/payroll/annual-settlements/${year}/people/${employeeId}/certificates`,
      { certificates },
    ).then(response => response.data.certificates),
  /** Uloží celou sadu ročně uplatňovaných položek za rok (nezdanitelné části, sleva na manžela). */
  saveAnnualSettlementAnnualClaims: (
    year: number,
    employeeId: number,
    payload: PayrollAnnualClaimsSet,
  ) =>
    api.put<PayrollAnnualClaimsSet>(
      `/payroll/annual-settlements/${year}/people/${employeeId}/annual-claims`,
      payload,
    ).then(response => response.data),
  /**
   * Provede roční zúčtování. Nesplněné podmínky NEJSOU chyba — vrátí se
   * `performed: false` a seznam překážek, které má obrazovka vypsat.
   */
  settleAnnualSettlement: (year: number, employeeId: number) =>
    api.post<PayrollAnnualSettlementRun>(
      `/payroll/annual-settlements/${year}/people/${employeeId}/settle`,
      {},
    ).then(response => response.data),
  cancelAnnualSettlement: (year: number, employeeId: number, outcomeId: number, reason: string) =>
    api.post<{ tax_year: number; employee_id: number; cancelled: boolean }>(
      `/payroll/annual-settlements/${year}/people/${employeeId}/cancel`,
      { outcome_id: outcomeId, reason },
    ).then(response => response.data),
  yearCloseStatus: (year: number) =>
    api.get<PayrollYearCloseStatusResponse>(`/payroll/year-close/${year}`)
      .then(response => response.data),
  closeYear: (year: number, rowVersion: number) =>
    api.post<{ closure: PayrollYearClose }>(`/payroll/year-close/${year}/close`, {
      row_version: rowVersion,
    }).then(response => response.data.closure),
  reopenYear: (year: number, rowVersion: number, reason: string) =>
    api.post<{ closure: PayrollYearClose }>(`/payroll/year-close/${year}/reopen`, {
      row_version: rowVersion,
      reason,
    }).then(response => response.data.closure),
  annualReport: (year: number) =>
    api.get<{ report: PayrollAnnualReport }>(`/payroll/reports/annual/${year}`)
      .then(response => response.data.report),
  /**
   * Podklad obou ročních vyúčtování naráz — DPZVD6 i DPSVD2 čerpají z jednoho
   * zmrazeného výsledku, takže je nemá smysl tahat dvěma dotazy.
   */
  taxStatementPreview: (
    year: number,
    variant: PayrollTaxStatementVariant = 'B',
    prior?: PayrollPriorWithholding,
  ) =>
    api.get<PayrollTaxStatementPreview>('/payroll/reports/tax-statement/preview', {
      params: {
        year,
        variant,
        ...(prior ? { prior_withholding_month: prior.month, prior_withholding_minor: prior.amount_minor } : {}),
      },
    }).then(response => response.data),
  /** URL ke stažení XML jedné písemnosti; stahuje se přes `downloadApiFile`. */
  taxStatementXmlUrl: (
    year: number,
    form: PayrollTaxStatementForm,
    variant: PayrollTaxStatementVariant = 'B',
    discoveredOn?: string,
    prior?: PayrollPriorWithholding,
  ) => {
    const params = new URLSearchParams({ year: String(year), form, variant })
    if (discoveredOn) params.set('d_zjist', discoveredOn)
    if (prior) {
      params.set('prior_withholding_month', String(prior.month))
      params.set('prior_withholding_minor', String(prior.amount_minor))
    }
    return `/payroll/reports/tax-statement?${params.toString()}`
  },
  generatePayrollSheet: (employeeId: number, year: number) =>
    api.post<PayrollDocument>(
      `/payroll/people/${employeeId}/documents/payroll-sheet/${year}`,
      {},
    ).then(response => response.data),
  generateTaxCertificate: (
    employeeId: number,
    year: number,
    kind: PayrollTaxCertificateKind,
    payload: PayrollTaxCertificateGenerationPayload,
  ) => {
    const routeKind = kind === 'taxable_income_advance_certificate'
      ? 'advance'
      : 'withholding'
    return api.post<PayrollDocument>(
      `/payroll/people/${employeeId}/documents/tax-certificate/${routeKind}/${year}`,
      payload,
    ).then(response => response.data)
  },
  generateMonthlyBundle: (runId: number, revisionId: number, idempotencyKey: string) =>
    api.post<PayrollDocument>(
      `/payroll/runs/${runId}/revisions/${revisionId}/documents/monthly-bundle`,
      {},
      { headers: { 'Idempotency-Key': idempotencyKey } },
    ).then(response => response.data),
  /** Přehled mezd za měsíc (všichni zaměstnanci) jako PDF; nearchivuje se. */
  downloadMonthlyOverview: async (period: string): Promise<void> => {
    const response = await api.get<Blob>('/payroll/documents/monthly-overview', {
      params: { period },
      responseType: 'blob',
    })
    const objectUrl = URL.createObjectURL(response.data)
    try {
      const anchor = document.createElement('a')
      anchor.href = objectUrl
      anchor.download = `prehled-mezd-${period}.pdf`
      document.body.appendChild(anchor)
      anchor.click()
      anchor.remove()
    } finally {
      URL.revokeObjectURL(objectUrl)
    }
  },
  startPeriodExport,
  periodExportJob,
  downloadPeriodExportFile,
  /** Znovu odpálí worker na pozadí pro job, který uvízl ve frontě. */
  runPeriodExportJob: (jobId: number) =>
    api.post<PayrollPeriodExportJob>(
      `/payroll/exports/jobs/${jobId}/run`,
      {},
    ).then(response => response.data),
  /**
   * Složená cesta „zařaď a stáhni" pro volání bez vlastního pollingu.
   * Stránka mzdových dokumentů si polluje sama, aby uměla ukázat průběh.
   */
  downloadPeriodExport: async (
    scope: PayrollPeriodExportScope,
    period: string | number,
  ): Promise<PayrollPeriodExport> => {
    let job = await startPeriodExport(scope, period)
    for (let poll = 0; job.status !== 'completed' && poll < 120; poll += 1) {
      if (job.status === 'failed') {
        throw new Error(job.last_error_message ?? 'Export mezd selhal.')
      }
      await new Promise<void>((resolve) => window.setTimeout(resolve, 1000))
      job = await periodExportJob(job.id)
    }

    return downloadPeriodExportFile(job, period)
  },
  employmentExitDocuments: (employmentId: number) =>
    api.get<PayrollEmploymentExitDocumentList>(
      `/payroll/employments/${employmentId}/documents/exit`,
    ).then(response => response.data),
  wageStatements: (employmentId: number) =>
    api.get<PayrollWageStatementList>(
      `/payroll/employments/${employmentId}/documents/wage-statement`,
    ).then(response => response.data),
  generateWageStatement: (
    employmentId: number,
    payload: PayrollWageStatementPayload,
    idempotencyKey: string,
  ) =>
    api.post<PayrollWageStatementDocument>(
      `/payroll/employments/${employmentId}/documents/wage-statement`,
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    ).then(response => response.data),
  employmentTermination: (employmentId: number) =>
    api.get<PayrollTerminationOverview>(
      `/payroll/employments/${employmentId}/termination`,
    ).then(response => response.data),
  saveEmploymentTermination: (employmentId: number, payload: PayrollTerminationPayload) =>
    api.put<PayrollTerminationOverview>(
      `/payroll/employments/${employmentId}/termination`,
      payload,
    ).then(response => response.data),
  settleTerminationLeave: (employmentId: number) =>
    api.post<PayrollTerminationOverview>(
      `/payroll/employments/${employmentId}/termination/leave-settlement`,
    ).then(response => response.data),
  reverseTerminationLeave: (employmentId: number) =>
    api.post<PayrollTerminationOverview>(
      `/payroll/employments/${employmentId}/termination/leave-settlement/reverse`,
    ).then(response => response.data),
  createTerminationSeverance: (employmentId: number, garnishmentMultiple?: number | null) =>
    api.post<PayrollTerminationOverview>(
      `/payroll/employments/${employmentId}/termination/severance-input`,
      garnishmentMultiple ? { garnishment_multiple: garnishmentMultiple } : {},
    ).then(response => response.data),
  createTerminationWorkInjuryCompensation: (
    employmentId: number,
    payload: { payer: PayrollWorkInjuryCompensationPayer, paid_on: string },
  ) =>
    api.post<PayrollTerminationOverview>(
      `/payroll/employments/${employmentId}/termination/work-injury-compensation`,
      payload,
    ).then(response => response.data),
  addTerminationSurvivor: (employmentId: number, payload: PayrollTerminationSurvivorPayload) =>
    api.post<PayrollTerminationOverview>(
      `/payroll/employments/${employmentId}/termination/survivors`,
      payload,
    ).then(response => response.data),
  removeTerminationSurvivor: (employmentId: number, survivorId: number) =>
    api.delete<PayrollTerminationOverview>(
      `/payroll/employments/${employmentId}/termination/survivors/${survivorId}`,
    ).then(response => response.data),
  assessTerminationDeathTax: (employmentId: number, assessment: string, rowVersion: number) =>
    api.post<PayrollTerminationOverview>(
      `/payroll/employments/${employmentId}/termination/death-tax-assessment`,
      { assessment, row_version: rowVersion },
    ).then(response => response.data),
  generateEmploymentCertificate: (
    employmentId: number,
    payload: PayrollEmploymentCertificateEvidence,
    idempotencyKey: string,
  ) =>
    api.post<PayrollDocument>(
      `/payroll/employments/${employmentId}/documents/exit/employment-certificate`,
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    ).then(response => response.data),
  generateAverageEarningsCertificate: (
    employmentId: number,
    payload: PayrollAverageEarningsCertificateEvidence,
    idempotencyKey: string,
  ) =>
    api.post<PayrollDocument>(
      `/payroll/employments/${employmentId}/documents/exit/average-earnings-certificate`,
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    ).then(response => response.data),
  generateAverageEarningsStatement: (
    employmentId: number,
    payload: PayrollAverageEarningsStatementEvidence,
    idempotencyKey: string,
  ) =>
    api.post<PayrollDocument>(
      `/payroll/employments/${employmentId}/documents/exit/average-earnings-statement`,
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    ).then(response => response.data),
  generateDocumentBatch: (runId: number, revisionId: number) =>
    api.post<{ batch: PayrollDocumentBatch }>(
      `/payroll/runs/${runId}/revisions/${revisionId}/documents/batch`,
      {},
      { headers: { 'Idempotency-Key': `payroll-document-batch:${runId}:${revisionId}` } },
    ).then(response => response.data.batch),
  documentBatch: (batchId: number) =>
    api.get<{ batch: PayrollDocumentBatch }>(
      `/payroll/documents/batches/${batchId}`,
    ).then(response => response.data.batch),
  runDocumentBatch: (batchId: number) =>
    api.post<{ batch: PayrollDocumentBatch }>(
      `/payroll/documents/batches/${batchId}/run`,
      {},
    ).then(response => response.data.batch),
  documentBatchItems: (batchId: number, page?: PayrollPageParams) =>
    api.get<{ items: PayrollDocumentBatchItem[], total: number }>(
      `/payroll/documents/batches/${batchId}/items`,
      { params: pageParams(page) },
    ).then(response => response.data),
  retryDocumentBatchItem: (batchId: number, itemId: number) =>
    api.post<{ item: PayrollDocumentBatchItem }>(
      `/payroll/documents/batches/${batchId}/items/${itemId}/retry`,
      {},
    ).then(response => response.data.item),
  /**
   * Roční dokumenty se ZAŘAZUJÍ, negenerují. Dřív tu byla smyčka jeden
   * požadavek na zaměstnance; u pěti set lidí spolehlivě spadla na timeoutu
   * nebo na zavření záložky. Teď jde ven jeden požadavek a běh přežije
   * i zavřený prohlížeč.
   */
  enqueueAnnualDocumentBatch: (
    kind: PayrollAnnualDocumentBatchKind,
    year: number,
    scope: PayrollAnnualDocumentBatchScope,
    employeeId: number | null,
  ) => {
    const routeKind = kind === 'payroll_sheet'
      ? 'payroll-sheet'
      : kind === 'taxable_income_advance_certificate'
        ? 'advance'
        : kind === 'annual_settlement_result'
          ? 'annual-settlement'
          : 'withholding'
    return api.post<{ batch: PayrollAnnualDocumentBatch }>(
      `/payroll/documents/annual-batches/${routeKind}/${year}`,
      { scope, employee_id: employeeId },
      {
        headers: {
          'Idempotency-Key':
            `annual-document-batch:${year}:${kind}:${scope}:${employeeId ?? 'all'}`,
        },
      },
    ).then(response => response.data.batch)
  },
  unresolvedAnnualDocumentBatches: (year: number) =>
    api.get<{ batches: PayrollAnnualDocumentBatch[] }>(
      `/payroll/documents/annual-batches/unresolved/${year}`,
    ).then(response => response.data.batches),
  annualDocumentBatch: (batchId: number) =>
    api.get<{ batch: PayrollAnnualDocumentBatch }>(
      `/payroll/documents/annual-batches/${batchId}`,
    ).then(response => response.data.batch),
  annualDocumentBatchItems: (batchId: number, page?: PayrollPageParams) =>
    api.get<{ items: PayrollAnnualDocumentBatchItem[], total: number }>(
      `/payroll/documents/annual-batches/${batchId}/items`,
      { params: pageParams(page) },
    ).then(response => response.data),
  retryAnnualDocumentBatchItem: (batchId: number, itemId: number) =>
    api.post<{ item: PayrollAnnualDocumentBatchItem }>(
      `/payroll/documents/annual-batches/${batchId}/items/${itemId}/retry`,
      {},
    ).then(response => response.data.item),
  /**
   * Stránka seznamu běhů. `result_snapshot` nese jen `totals` — osobní rozpad
   * v seznamu není, ten stránkuje `runPeople()` pro jeden konkrétní běh.
   * Bez `limit` platí serverový výchozí strop, ne „všechno".
   */
  runsPage: (period?: string, page?: { limit?: number, offset?: number }) =>
    api.get<PayrollRunsPage>('/payroll/runs', {
      params: {
        ...(period ? { period } : {}),
        ...(page?.limit === undefined ? {} : { limit: page.limit }),
        ...(page?.offset === undefined ? {} : { offset: page.offset }),
      },
    }).then(response => response.data),
  runs: (period?: string) =>
    api.get<PayrollRunsPage>('/payroll/runs', {
      params: period ? { period } : undefined,
    }).then(response => response.data.runs),
  /** Jeden běh se souhrnem výsledku; výsledky osob nese `runPeople()`. */
  run: (runId: number) =>
    api.get<{ run: PayrollRun }>(`/payroll/runs/${runId}`)
      .then(response => response.data.run),
  /** Stránka přehledu osob ve spočítaném běhu; řadí, hledá a stránkuje server. */
  runPeople: (runId: number, params: {
    limit?: number
    offset?: number
    sort?: PayrollRunPeopleSortKey
    dir?: 'asc' | 'desc'
    q?: string
    findings?: boolean
  } = {}) =>
    api.get<PayrollRunPeoplePage>(`/payroll/runs/${runId}/people`, {
      params: {
        ...(params.limit === undefined ? {} : { limit: params.limit }),
        ...(params.offset === undefined ? {} : { offset: params.offset }),
        ...(params.sort === undefined ? {} : { sort: params.sort }),
        ...(params.dir === undefined ? {} : { dir: params.dir }),
        ...(params.q ? { q: params.q } : {}),
        ...(params.findings ? { findings: 1 } : {}),
      },
    }).then(response => response.data),
  /** Celý výsledek jedné osoby v aktuální revizi běhu (rozpad výpočtu). */
  runPerson: (runId: number, employeeId: number) =>
    api.get<PayrollRunPersonDetail>(`/payroll/runs/${runId}/people/${employeeId}`)
      .then(response => response.data),
  /** Lehká auditní historie bez vstupních a výsledkových snapshotů. */
  runHistory: (runId: number) =>
    api.get<{ history: PayrollRunHistory }>(`/payroll/runs/${runId}/history`)
      .then(response => response.data.history),
  /**
   * Založení běhu může vrátit varování — typicky že za totéž období už
   * existuje běh s jiným rozsahem účtárny. Není to chyba (účtárny jsou
   * legitimní), ale zamlčet to nejde: uzávěrka roku se dívá jen na to,
   * jestli je aspoň jeden běh uzavřený.
   */
  createRun: (payload: {
    period_start: string
    payment_date: string
    office_id: number | null
  }) =>
    api.post<{ run: PayrollRun & { warnings?: { code: string, message: string }[] } }>(
      '/payroll/runs',
      payload,
    ).then(response => response.data.run),
  deleteRun: (runId: number, rowVersion: number) =>
    api.delete<void>(`/payroll/runs/${runId}`, {
      data: { row_version: rowVersion },
    }).then(() => undefined),
  runEmploymentRepair: (id: number) =>
    api.get<{ repair: PayrollRunEmploymentRepair | null }>(`/payroll/runs/${id}/employment-repair`)
      .then(response => response.data.repair),
  repairRunEmployment: (id: number, operation: 'release' | 'recalculate' | 'discard', payload: {
    row_version: number
    employment_id?: number
    reason?: string
    inputs?: Omit<PayrollRunEmploymentRepairInput, 'component_name'>[]
  }) => api.post<{ run: PayrollRun, repair: PayrollRunEmploymentRepair | null }>(
    `/payroll/runs/${id}/employment-repair/${operation}`, payload,
  ).then(response => response.data),
  commandRun: (
    runId: number,
    command: PayrollRunCommand,
    payload: {
      row_version: number
      reason?: string
      payment_date?: string
      employee_id?: number
      employment_id?: number
      social_cap_allocation?: PayrollRunSocialCapAllocation
    },
    idempotencyKey: string,
  ) =>
    api.post<PayrollRunCommandResponse>(
      `/payroll/runs/${runId}/commands/${command}`,
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    ).then(response => response.data),
  /**
   * Schválení výjimky u varování, které blokuje schválení běhu. Odůvodnění je
   * povinné a server na něj má minimum — prázdná nebo jednoslovná odpověď
   * neprojde.
   */
  overrideRunValidation: (
    runId: number,
    validationId: number,
    payload: { row_version: number; reason: string },
    idempotencyKey: string,
  ) =>
    api.post<PayrollRunValidationOverrideResponse>(
      `/payroll/runs/${runId}/validations/${validationId}/override`,
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    ).then(response => response.data),
  /** Odvolání výjimky — jen dokud běh není schválený. */
  revokeRunValidationOverride: (
    runId: number,
    validationId: number,
    payload: { row_version: number },
    idempotencyKey: string,
  ) =>
    api.delete<PayrollRunValidationOverrideResponse>(
      `/payroll/runs/${runId}/validations/${validationId}/override`,
      {
        data: payload,
        headers: { 'Idempotency-Key': idempotencyKey },
      },
    ).then(response => response.data),
  /**
   * Hromadné schválení výjimky u skupiny kontrol jednoho kódu. Jedno
   * odůvodnění za celou skupinu; server zapíše auditní událost ke každé
   * validaci zvlášť a už schválené přeskočí.
   */
  overrideRunValidationsBulk: (
    runId: number,
    payload: { row_version: number; code: string; validation_ids: number[]; reason: string },
    idempotencyKey: string,
  ) =>
    api.post<PayrollRunValidationBulkOverrideResponse>(
      `/payroll/runs/${runId}/validations/override-bulk`,
      payload,
      { headers: { 'Idempotency-Key': idempotencyKey } },
    ).then(response => response.data),
  /** Trvale skrytá varování firmy a kódy, které skrýt jde. */
  listWarningSuppressions: () =>
    api.get<PayrollWarningSuppressionList>('/payroll/warning-suppressions')
      .then(response => response.data),
  /**
   * Trvalé skrytí varování. Bez `subject_ids` se skryje celý typ ve firmě,
   * jinak jen u vyjmenovaných osob (pracovních vztahů).
   */
  hideWarning: (payload: { code: string, subject_ids?: number[], reason?: string | null }) =>
    api.post<{ created: number, skipped: number }>('/payroll/warning-suppressions', payload)
      .then(response => response.data),
  restoreWarnings: (ids: number[]) =>
    api.post<{ restored: number }>('/payroll/warning-suppressions/restore', { ids })
      .then(response => response.data),
  /**
   * Stažení dokumentu, o kterém známe jen `id` a název souboru.
   *
   * Používá to dávka pásek: hotový ZIP zná jen `bundle_document_id` +
   * `bundle_filename`, celý řádek dokumentu k němu na stránce není. Načítat ho
   * jen kvůli stažení by bylo volání navíc — grant i tak jede na `id`.
   */
  downloadDocumentById,
  downloadDocument: (payrollDocument: PayrollDocument): Promise<void> =>
    downloadDocumentById(
      payrollDocument.id,
      payrollDocument.suggested_filename,
    ),
  /**
   * Účetní strana zabezpečeného doručení (§ karta zaměstnance a seznam
   * dokumentů). Odpověď NIKDY nenese token ani URL — to zná jen zaměstnanec
   * ve své schránce (viz `PayrollDocumentDeliveryAction`).
   */
  documentSecureLinks: (documentId: number) =>
    api.get<{ links: PayrollDocumentSecureLink[] }>(
      `/payroll/documents/${documentId}/secure-links`,
    ).then(response => response.data.links),
  sendDocumentSecureLink: (documentId: number) =>
    api.post<PayrollDocumentSecureLinkCreateResult>(
      `/payroll/documents/${documentId}/secure-links`,
      {},
    ).then(response => response.data),
  sendRevisionPayslips: (runId: number, revisionId: number) =>
    api.post<PayrollRevisionPayslipDeliveryResult>(
      `/payroll/runs/${runId}/revisions/${revisionId}/documents/secure-links`,
      {},
    ).then(response => response.data),
  revokeDocumentSecureLink: (documentId: number, linkId: number) =>
    api.delete<{ revoked: boolean }>(
      `/payroll/documents/${documentId}/secure-links/${linkId}`,
    ).then(response => response.data),
  timeMonth: (
    period: string,
    incomplete = false,
    page?: PayrollPageParams,
    employmentId?: number | null,
    /** Hledání podle jména nebo kódu vztahu. */
    search?: string,
  ) =>
    api.get<PayrollTimeOverview>('/payroll/time/month', {
      params: {
        period,
        incomplete: incomplete ? 1 : 0,
        ...pageParams(page),
        ...(employmentId ? { employment_id: employmentId } : {}),
        ...(search && search.trim() !== '' ? { q: search.trim() } : {}),
      },
    }).then(response => response.data),
  /**
   * Historie docházky JEDNOHO vztahu po měsících, sestupně a stránkovaně.
   *
   * Strop stránky je na serveru dvanáct měsíců — každý měsíc stojí několik
   * dotazů, takže „načti celou historii" se neobjednává.
   */
  timeHistory: (
    employmentId: number,
    params?: { from?: string, to?: string, limit?: number, offset?: number, manual_summary_offset?: number },
  ) =>
    api.get<PayrollTimeHistory>('/payroll/time/history', {
      params: {
        employment_id: employmentId,
        ...(params?.from ? { from: params.from } : {}),
        ...(params?.to ? { to: params.to } : {}),
        ...(params?.limit ? { limit: params.limit } : {}),
        ...(params?.offset ? { offset: params.offset } : {}),
        ...(params?.manual_summary_offset !== undefined ? { manual_summary_offset: params.manual_summary_offset } : {}),
      },
    }).then(response => response.data),
  timeCalendarDraft: (employmentId: number, date: string) =>
    api.get<PayrollCalendarVersionDraft>(`/payroll/time/calendars/${employmentId}/draft`, { params: { date } })
      .then(response => response.data),
  saveTimeCalendar: (employmentId: number, payload: Record<string, unknown>) =>
    api.put<{ calendar: PayrollWorkCalendar }>(`/payroll/time/calendars/${employmentId}`, payload)
      .then(response => response.data.calendar),
  saveShift: (payload: Record<string, unknown>) =>
    api.post<{ shift: PayrollShift; month: PayrollTimeMonthState }>('/payroll/time/shifts', payload)
      .then(response => response.data),
  saveTimeEntry: (payload: PayrollTimeEntryPayload) =>
    api.post<{ entry: PayrollTimeEntry; month: PayrollTimeMonthState }>('/payroll/time/entries', payload)
      .then(response => response.data),
  /** Zrušení chybné směny nebo záznamu času bez náhrady (oprava jde přes `supersedes_id`). */
  unpublishTimeShifts: (period: string, payload: { employment_id: number, row_version: number }) =>
    api.post<{ month: PayrollTimeMonthState, unpublished_shift_ids: number[] }>(
      `/payroll/time/months/${period}/unpublish-shifts`, payload,
    ).then(response => response.data),
  cancelTimeRecord: (
    kind: 'shifts' | 'entries',
    id: number,
    payload: { employment_id: number; row_version: number; month_row_version: number },
  ) =>
    api.post<{ month: PayrollTimeMonthState }>(`/payroll/time/${kind}/${id}/cancel`, payload)
      .then(response => response.data),
  /**
   * Dávkové uložení buněk měsíční mřížky. `page` a `employmentId` se posílají
   * v query, aby odpověď nesla TU stránku přehledu, kterou má uživatel před
   * sebou — jedno uložení = jeden požadavek, ne uložení plus přenačtení.
   */
  saveTimeEntryBatch: (
    payload: { period: string; timezone: string; cells: PayrollTimeBatchCell[] },
    page?: PayrollPageParams,
    employmentId?: number | null,
    incomplete = false,
    search?: string,
  ) =>
    api.post<PayrollTimeBatchResult>('/payroll/time/entries/batch', payload, {
      params: {
        period: payload.period,
        incomplete: incomplete ? 1 : 0,
        ...pageParams(page),
        ...(employmentId ? { employment_id: employmentId } : {}),
        ...(search && search.trim() !== '' ? { q: search.trim() } : {}),
      },
    }).then(response => response.data),
  saveOvertimeConsent: (payload: {
    employment_id: number
    id?: number | null
    valid_from: string
    valid_to: string | null
    document_reference: string | null
    note: string | null
    row_version: number
  }) =>
    api.post<{ consent: PayrollOvertimeConsent }>('/payroll/time/overtime-consents', payload)
      .then(response => response.data.consent),
  saveOvertimeProtection: (payload: {
    employment_id: number
    id?: number | null
    protection: PayrollOvertimeProtectionKind
    valid_from: string
    valid_to: string | null
    document_reference: string | null
    note: string | null
    row_version: number
  }) =>
    api.post<{ protection: PayrollOvertimeProtection }>('/payroll/time/overtime-protections', payload)
      .then(response => response.data.protection),
  saveOvertimeCompensation: (payload: {
    employment_id: number
    id?: number | null
    overtime_date: string
    minutes: number
    granted_on: string | null
    document_reference: string | null
    note: string | null
    row_version: number
  }) =>
    api.post<{ compensation: PayrollOvertimeCompensation }>('/payroll/time/overtime-compensations', payload)
      .then(response => response.data.compensation),
  listOvertimeAveragingPeriods: () =>
    api.get<{ periods: PayrollOvertimeAveragingPeriod[] }>('/payroll/time/overtime-averaging-periods')
      .then(response => response.data.periods),
  saveOvertimeAveragingPeriod: (payload: {
    id?: number | null
    valid_from: string
    valid_to: string | null
    weeks: number
    basis: PayrollOvertimeAveragingBasis
    collective_agreement_reference: string | null
    note: string | null
    row_version: number
  }) =>
    api.post<{ period: PayrollOvertimeAveragingPeriod }>('/payroll/time/overtime-averaging-periods', payload)
      .then(response => response.data.period),
  downloadTimeImportTemplate: (kind: 'entries' | 'daily_plan') => downloadApiFile(
    `/payroll/time/imports/template?kind=${kind}`,
    kind === 'entries' ? 'myucto-zaznamy-casu.csv' : 'myucto-plan-a-nepritomnosti.xlsx',
  ),
  previewDailyPlanImport: (payload: PayrollDailyPlanPayload) =>
    api.post<{ preview: PayrollDailyPlanPreview }>('/payroll/time/imports/preview', payload)
      .then(response => response.data.preview),
  importDailyPlan: (payload: PayrollDailyPlanPayload & { preview_token: string }) =>
    api.post<{ import: PayrollDailyPlanResult }>('/payroll/time/imports', payload)
      .then(response => response.data.import),
  previewTimeImport: (payload: { period: string; format: 'csv' | 'xlsx'; original_name: string; content: string }) =>
    api.post<{ preview: PayrollTimeImportPreview }>('/payroll/time/imports/preview', payload)
      .then(response => response.data.preview),
  importTime: (payload: { period: string; format: 'csv' | 'xlsx'; original_name: string; content: string }) =>
    api.post<{ import: Record<string, unknown> }>('/payroll/time/imports', payload)
      .then(response => response.data.import),
  restoreTimeWorkSource: (period: string, payload: {
    employment_id: number; row_version: number; reason: string; replace_source: true; source: 'entries' | 'import_summary'
  }) => api.post<{ month: PayrollTimeMonthState }>(`/payroll/time/months/${period}/work-source`, payload).then(response => response.data),
  /**
   * „Počítat ze směn": zruší neschválené mzdové vstupy z importu docházky
   * vztahu za měsíc a přepne zdroj hodin na docházku. Schválené nebo zamčené
   * vstupy server nezmění a odpoví 409 `import_inputs_approved`.
   */
  switchTimeToEntries: (period: string, payload: {
    employment_id: number; row_version: number; reason?: string
    /** „Zapisovat směny, částky ponechat": importované vstupy se nezruší. */
    keep_import_inputs?: boolean
    /** Publikované směny měsíce se převezmou jako odpracovaný čas. */
    take_over_shifts?: boolean
  }) =>
    api.post<{ month: PayrollTimeMonthState; changed: boolean; cancelled_input_ids: number[]; created_entry_ids?: number[] }>(
      `/payroll/time/months/${period}/switch-to-entries`, payload,
    ).then(response => response.data),
  saveManualTimeSummary: (period: string, payload: PayrollManualTimeSummaryPayload) =>
    api.post<{ month: PayrollTimeMonthState; manual_summary: PayrollManualTimeSummary }>(
      `/payroll/time/months/${period}/manual-summary`, payload,
    ).then(response => response.data),
  importedHoursPreview: (period: string, employmentId: number) =>
    api.get<PayrollImportedHoursPreview>(`/payroll/time/months/${period}/imported-hours/${employmentId}/convert`).then(response => response.data),
  convertImportedHours: (period: string, employmentId: number, payload: PayrollImportedHoursPayload) =>
    api.post<{ month: PayrollTimeMonthState; cancelled_input_id: number | null; payable_total_minor: number }>(
      `/payroll/time/months/${period}/imported-hours/${employmentId}/convert`, payload,
    ).then(response => response.data),
  approveTimeMonth: (period: string, payload: {
    employment_id: number
    row_version: number
    jmhz_work_summary?: PayrollJmhzWorkSummaryApproval
  }) =>
    api.post<{ month: PayrollTimeMonthState }>(`/payroll/time/months/${period}/approve`, payload)
      .then(response => response.data.month),
  reopenTimeMonth: (period: string, payload: { employment_id: number; row_version: number; reason: string }) =>
    api.post<{ month: PayrollTimeMonthState }>(`/payroll/time/months/${period}/reopen`, payload)
      .then(response => response.data.month),
  componentCatalog: (effectiveOn?: string) =>
    api.get<{ components: PayrollComponent[]; minimum_wage_classification?: PayrollMinimumWageClassificationRules }>('/payroll/components', {
      params: effectiveOn ? { effective_on: effectiveOn } : undefined,
    }).then(response => response.data),
  components: (effectiveOn?: string) =>
    api.get<{ components: PayrollComponent[] }>('/payroll/components', {
      params: effectiveOn ? { effective_on: effectiveOn } : undefined,
    }).then(response => response.data.components),
  riskySavings: (period: string) =>
    api.get<{
      items: PayrollRiskySavingsItem[]
      minimum_shift_eighths: number
      rate_basis_points: number
    }>('/payroll/risky-savings', { params: { period } })
      .then(response => response.data),
  saveRiskySavingsEvidence: (payload: PayrollRiskySavingsEvidencePayload) =>
    api.put<{ evidence: PayrollRiskySavingsItem }>(
      '/payroll/risky-savings/evidence',
      payload,
    ).then(response => response.data.evidence),
  createComponent: (payload: PayrollComponentPayload) =>
    api.post<{ component: PayrollComponent }>('/payroll/components', payload)
      .then(response => response.data.component),
  updateComponent: (id: number, rowVersion: number, payload: PayrollComponentPayload) =>
    api.put<{ component: PayrollComponent }>(`/payroll/components/${id}`, {
      ...payload,
      row_version: rowVersion,
    }).then(response => response.data.component),
  deleteComponent: (id: number, rowVersion: number) =>
    api.delete<{ deleted: true; cascade: PayrollDeleteCascade }>(
      `/payroll/components/${id}`,
      { data: { row_version: rowVersion } },
    ).then(response => response.data.cascade),
  componentJmhzTargets: () =>
    api.get<{
      package_key: string
      manifest_sha256: string
      topology_hash: string
      targets: PayrollComponentJmhzTarget[]
    }>('/payroll/components/jmhz-targets').then(response => response.data),
  componentJmhzMappings: () =>
    api.get<{ items: PayrollComponentJmhzMappingState[] }>('/payroll/components/jmhz-mappings')
      .then(response => response.data.items),
  saveComponentJmhzMapping: (
    componentId: number,
    targetAttributeId: string,
    rowVersion: number | null,
  ) => api.put<PayrollComponentJmhzMappingState>(
    `/payroll/components/${componentId}/jmhz-mapping`,
    { target_attribute_id: targetAttributeId, row_version: rowVersion },
  ).then(response => response.data),
  removeComponentJmhzMapping: (componentId: number, rowVersion: number) =>
    api.delete(`/payroll/components/${componentId}/jmhz-mapping`, {
      data: { row_version: rowVersion },
    }),
  recurringComponents: (employmentId?: number, page?: PayrollPageParams) =>
    api.get<{
      recurring_components: PayrollRecurringComponent[]
      total: number
      limit: number
      offset: number
    }>('/payroll/recurring-components', {
      params: {
        ...(employmentId ? { employment_id: employmentId } : {}),
        ...pageParams(page),
      },
    }).then(response => response.data),
  createRecurringComponent: (payload: PayrollRecurringComponentPayload) =>
    api.post<{ recurring_component: PayrollRecurringComponent }>('/payroll/recurring-components', payload)
      .then(response => response.data.recurring_component),
  updateRecurringComponent: (
    id: number,
    rowVersion: number,
    payload: PayrollRecurringComponentPayload,
  ) =>
    api.put<{ recurring_component: PayrollRecurringComponent }>(`/payroll/recurring-components/${id}`, {
      ...payload,
      row_version: rowVersion,
    }).then(response => response.data.recurring_component),
  deleteRecurringComponent: (id: number, rowVersion: number) =>
    api.delete<{ deleted: true; cascade: PayrollDeleteCascade }>(
      `/payroll/recurring-components/${id}`,
      { data: { row_version: rowVersion } },
    ).then(response => response.data.cascade),
  materializeRecurringComponents: (period: string) =>
    api.post<{ materialization: PayrollRecurringMaterialization }>(
      '/payroll/recurring-components/materialize',
      { period },
    ).then(response => response.data.materialization),
  /**
   * `employmentId` zúží seznam na jeden vztah už na serveru, ne až za stránkováním.
   * `filters` jsou parametry z `payrollInputFilterParams()`; `groupBy` vrátí
   * místo řádků souhrnné skupiny stránkované po skupinách.
   */
  /**
   * `periodTo` rozšiřuje výpis z jednoho měsíce na rozsah (historie jednoho
   * vztahu). Bez něj se nemění nic — server bere `period` jako přesnou shodu.
   * Seskupení `period` dává jeden řádek na měsíc, nejnovější nahoře.
   */
  inputs: (
    period: string,
    page?: PayrollPageParams,
    employmentId?: number,
    filters: Record<string, string | number> = {},
    groupBy: PayrollInputGroupBy | null = null,
    periodTo?: string,
  ) =>
    api.get<{
      inputs: PayrollInput[]
      total: number
      summary?: PayrollInputsSummary
      groups?: PayrollInputGroup[] | null
      group_total?: number | null
      facets?: PayrollInputFacets
    } & PayrollHistoricalPeriodInfo>('/payroll/inputs', {
      params: {
        period,
        ...pageParams(page),
        ...(employmentId ? { employment_id: employmentId } : {}),
        ...filters,
        ...(groupBy ? { group_by: groupBy } : {}),
        ...(periodTo ? { period_to: periodTo } : {}),
      },
    }).then((response): PayrollInputsPage => ({
      items: response.data.inputs,
      total: response.data.total,
      summary: response.data.summary ?? null,
      groups: response.data.groups ?? null,
      group_total: response.data.group_total ?? null,
      facets: response.data.facets ?? null,
      payroll_start_period: response.data.payroll_start_period ?? null,
      historical: response.data.historical ?? false,
    })),
  /**
   * Stáhne CELÝ filtr výpisu jako XLSX nebo PDF, ne zobrazenou stránku.
   * `filters` jsou tytéž parametry jako u `inputs()`; seskupení export nemění.
   * Rozsah měsíců se posílá jako `filters.period_to` — server ho přijímá
   * a promítá do hlavičky i názvu souboru, takže ho musí unést i náhradní
   * název, kdyby odpověď hlavičku `Content-Disposition` nenesla.
   */
  exportInputs: (
    format: 'xlsx' | 'pdf',
    period: string,
    employmentId?: number,
    filters: Record<string, string | number> = {},
  ): Promise<void> => {
    const params = new URLSearchParams({ period })
    if (employmentId) params.set('employment_id', String(employmentId))
    for (const [key, value] of Object.entries(filters)) params.set(key, String(value))
    const periodTo = filters.period_to === undefined ? '' : String(filters.period_to)
    const span = periodTo === '' || periodTo === period ? period : `${period}_${periodTo}`
    return downloadApiFile(
      `/payroll/inputs/export.${format}?${params.toString()}`,
      `mzdove-vstupy-${span}.${format}`,
    ).then(() => undefined)
  },
  /**
   * Hranice historie chodí vedle `month`, ne v něm — přibalí se tedy k měsíci,
   * aby ji volající dostal bez druhého tvaru odpovědi.
   */
  quickInputs: (period: string, page?: PayrollPageParams, employmentId?: number, q?: string, hoursStatus?: PayrollQuickHoursFilter, sort?: PayrollQuickInputSort) =>
    api.get<{ month: PayrollQuickInputMonth } & PayrollHistoricalPeriodInfo>('/payroll/quick-inputs', {
      params: {
        period,
        ...pageParams(page),
        ...(employmentId ? { employment_id: employmentId } : {}),
        ...(q ? { q } : {}),
        ...(hoursStatus && hoursStatus !== 'all' ? { hours_status: hoursStatus } : {}),
        ...(sort ? { sort: sort.key, dir: sort.dir } : {}),
      },
    }).then(response => ({
      ...response.data.month,
      payroll_start_period: response.data.payroll_start_period ?? null,
      historical: response.data.historical ?? false,
    })),
  employeeCards: (
    period: string,
    page: PayrollPageParams,
    filters: { search: string, status: PayrollEmployeeCardStatusFilter },
  ) => api.get<{ month: PayrollEmployeeCardMonth } & PayrollHistoricalPeriodInfo>('/payroll/quick-inputs', {
    params: {
      period,
      view: 'cards',
      ...pageParams(page),
      search: filters.search,
      status: filters.status,
    },
  }).then(response => ({
    ...response.data.month,
    payroll_start_period: response.data.payroll_start_period ?? null,
    historical: response.data.historical ?? false,
  })),
  /**
   * Zúžení se posílá i při ukládání — odpověď je táž stránka, ze které se
   * plní formulář, a ta musí zůstat zúžená.
   */
  saveQuickInputs: (
    payload: PayrollQuickInputSavePayload,
    page?: PayrollPageParams,
    employmentId?: number,
    q?: string,
    hoursStatus?: PayrollQuickHoursFilter,
    sort?: PayrollQuickInputSort,
  ) =>
    api.put<{ month: PayrollQuickInputMonth, failures?: PayrollQuickInputFailure[] }>(
      '/payroll/quick-inputs',
      payload,
      {
        params: {
          ...pageParams(page),
          ...(employmentId ? { employment_id: employmentId } : {}),
          ...(q ? { q } : {}),
          ...(hoursStatus && hoursStatus !== 'all' ? { hours_status: hoursStatus } : {}),
          ...(sort ? { sort: sort.key, dir: sort.dir } : {}),
        },
      },
    ).then(response => ({
      month: response.data.month,
      failures: response.data.failures ?? [],
    })),
  previewInput: (payload: PayrollInputPayload) =>
    api.post<{ preview: PayrollInputPreview }>('/payroll/inputs/preview', payload)
      .then(response => response.data.preview),
  createInput: (payload: PayrollInputPayload) =>
    api.post<{ input: PayrollInput }>('/payroll/inputs', payload)
      .then(response => response.data.input),
  updateInput: (id: number, rowVersion: number, payload: PayrollInputPayload) =>
    api.put<{ input: PayrollInput }>(`/payroll/inputs/${id}`, {
      ...payload,
      row_version: rowVersion,
    }).then(response => response.data.input),
  approveInput: (id: number, rowVersion: number) =>
    api.post<{ input: PayrollInput }>(`/payroll/inputs/${id}/approve`, {
      row_version: rowVersion,
    }).then(response => response.data.input),
  /**
   * Hromadné schválení mzdových vstupů.
   *
   * Bez `ids` si dávku poskládá server ze všech konceptů období odpovídajících
   * `filter` — právě z těch, kvůli kterým mzdový běh drží blokátor
   * `draft_inputs_present`. Strop 500 platí jen pro výčet `ids`.
   */
  approveInputsBatch: (payload: PayrollInputBatchPayload) =>
    api.post<PayrollInputApproveBatchResult>('/payroll/inputs/approve-batch', payload)
      .then(response => response.data),
  /** Hromadné zrušení konceptů — výčtem `ids` nebo podle `filter`. */
  cancelInputsBatch: (payload: PayrollInputBatchPayload) =>
    api.post<PayrollInputCancelBatchResult>('/payroll/inputs/cancel-batch', payload)
      .then(response => response.data),
  /**
   * Haléřové vstupy období zaokrouhlí nahoru na celé koruny, aby je přijalo
   * měsíční hlášení. Uzamčené a vypočtené vstupy vrátí v `skipped` s důvodem.
   */
  roundInputsWholeCrowns: (payload: {
    period: string
    filter: Record<string, string | number>
  } & ({ dry_run: true } | { preview_hash: string })) =>
    api.post<PayrollInputWholeCrownsResult>('/payroll/inputs/round-whole-crowns', payload)
      .then(response => response.data),
  cancelInput: (id: number, rowVersion: number) =>
    api.post<{ input: PayrollInput }>(`/payroll/inputs/${id}/cancel`, {
      row_version: rowVersion,
    }).then(response => response.data.input),
  reverseMealInputsBatch: (items: { id: number, row_version: number }[], reason: string) =>
    api.post<{ reversed: number[], failed: PayrollInputBatchFailure[] }>('/payroll/inputs/reverse-meal-batch', { items, reason })
      .then(response => response.data),
  reverseBenefitInput: (id: number, rowVersion: number, reason: string) =>
    api.post<{ input: PayrollInput }>(`/payroll/inputs/${id}/reverse-benefit`, {
      row_version: rowVersion,
      reason,
    }).then(response => response.data.input),
  previewInputImport: (payload: PayrollInputImportPayload) =>
    api.post<{ preview: PayrollInputImportPreview }>('/payroll/input-imports/preview', payload)
      .then(response => response.data.preview),
  applyInputImport: (payload: PayrollInputImportPayload) =>
    api.post<{ import: PayrollInputImportResult }>('/payroll/input-imports/apply', payload)
      .then(response => response.data.import),
  signingProfile: (environment: PayrollSigningEnvironment) =>
    api.get<PayrollSigningProfileView>('/payroll/submissions/signing-profile', {
      params: { environment },
    }).then(response => response.data),
  saveSigningProfile: (
    payload: PayrollSigningProfilePayload,
    proof: EpoStepUpProof,
  ) => api.put<PayrollSigningProfileResult>('/payroll/submissions/signing-profile', {
    environment: payload.environment,
    credential_id: payload.credential_id,
    cssz_registered_serial: payload.cssz_registered_serial ?? '',
    // Klíč se vynechá úplně, když volba ještě neexistuje: backend bere i `null`
    // jako „neposláno", ale posílat pole, které nemá význam, jen svádí k tomu
    // začít ho posílat i s nesmyslnou hodnotou.
    ...(payload.row_version ? { row_version: payload.row_version } : {}),
    ...stepUpProofBody(proof),
  }).then(response => response.data),
  deleteSigningProfile: (
    environment: PayrollSigningEnvironment,
    proof: EpoStepUpProof,
  ) => api.delete<{ environment: PayrollSigningEnvironment; deleted: boolean }>(
    '/payroll/submissions/signing-profile',
    { data: { environment, ...stepUpProofBody(proof) } },
  ).then(response => response.data),
  /** Stránka pokusů o odeslání, od nejnovějšího. */
  jmhzTransportHistory: (
    environment: PayrollJmhzTransportEnvironment,
    page?: PayrollPageParams & { focus_submission_id?: number },
    /** Rychlý filtr podle OBDOBÍ hlášení, ne podle dne odeslání. */
    period?: { year: number | null; month: number | null },
    signal?: AbortSignal,
  ) =>
    api.get<PayrollJmhzTransportHistory>('/payroll/submissions/jmhz-transport', {
      signal,
      params: {
        environment,
        ...(page?.focus_submission_id ? { focus_submission_id: page.focus_submission_id } : {}),
        ...pageParams(page),
        year: period?.year ?? undefined,
        month: period?.month ?? undefined,
      },
    }).then(response => response.data),
  sendJmhzTransport: (
    submissionId: number,
    variableSymbol: string,
    environment: PayrollJmhzTransportEnvironment,
    idempotencyKey: string,
  ) => api.post<PayrollJmhzTransportPoll>(
    `/payroll/submissions/${submissionId}/jmhz-transport`,
    { environment, variable_symbol: variableSymbol },
    { headers: { 'Idempotency-Key': idempotencyKey } },
  ).then(response => response.data),
  enqueueJmhzIsds: (
    submissionId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.post<PayrollJmhzIsdsEnqueueResult>(
    `/payroll/submissions/${submissionId}/jmhz-isds`,
    { environment },
  ).then(response => response.data),
  /**
   * Dotaz na výsledek. Server může převzít VS ze zmrazeného hlášení.
   */
  pollJmhzTransportAttempt: (
    attemptId: number,
    variableSymbol: string | undefined,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.get<PayrollJmhzTransportPoll>(
    `/payroll/submissions/jmhz-transport/${attemptId}`,
    { params: { variable_symbol: variableSymbol, environment } },
  ).then(response => response.data),
  /** Uložený protokol pokusu; ČSSZ se znovu nedotazuje. */
  jmhzTransportStoredProtocol: (
    attemptId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.get<PayrollJmhzTransportPoll>(
    `/payroll/submissions/jmhz-transport/${attemptId}/protocol`,
    { params: { environment } },
  ).then(response => response.data),
  /**
   * Uzavření transakce. Podací protokol ho vyžaduje, ale až po dotažení
   * protokolu — uzavřít dřív znamená přijít o výsledek.
   */
  closeJmhzTransportAttempt: (
    attemptId: number,
    variableSymbol: string | undefined,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.post<{
    closed: boolean
    already_closed: boolean
    attempt: PayrollJmhzTransportAttempt
  }>(
    `/payroll/submissions/jmhz-transport/${attemptId}/close`,
    { environment },
    { params: { variable_symbol: variableSymbol, environment } },
  ).then(response => response.data),
  /**
   * Znovu ověří uložený protokol, který se při dotažení neověřil. Stav podání
   * se změní jen tehdy, když protokol projde celým ověřením podpisu ČSSZ.
   */
  reverifyJmhzProtocol: (
    submissionId: number,
    receiptId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.post<PayrollJmhzProtocolReverification>(
    `/payroll/submissions/${submissionId}/jmhz-protocol-reverify`,
    { environment, receipt_id: receiptId },
  ).then(response => response.data),
  /**
   * Trvale smaže pokus o odeslání z historie.
   *
   * Běžná cesta ven je ZAHOZENÍ pokusu (`abandonSubmissionInQueue`) — řádek
   * zůstane i s odpovědí úřadu. Tohle je pro záznam, který nic nedokládá:
   * server pustí jen pokus bez dodejky a bez protokolu. `rowVersion` je
   * povinná, aby nešlo smazat pokus, do kterého mezitím dorazil protokol.
   */
  deleteJmhzTransportAttempt: (
    attemptId: number,
    rowVersion: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.delete<{
    deleted: true
    attempt_id: number
    submission_id: number
    attempt_no: number
    channel: string
    status: string
    correlation_reference: string | null
  }>(
    `/payroll/submissions/jmhz-transport/${attemptId}`,
    { data: { environment, row_version: rowVersion }, params: { environment } },
  ).then(response => response.data),
  /**
   * Storno celého podání za období. Jen ho ZMRAZÍ — odesílá se pak stejnou
   * cestou jako řádné hlášení, aby mu patřil tentýž ledger pokusů.
   */
  cancelJmhzSubmission: (
    submissionId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.post<PayrollJmhzCorrectiveSubmission>(
    `/payroll/submissions/${submissionId}/jmhz-cancel`,
    { environment },
  ).then(response => response.data),
  /** Vztahy načtené ze zmrazeného řádného XML; zákonné identifikátory se neopisují ručně. */
  jmhzCorrectableComponents: (
    submissionId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.get<{
    environment: PayrollJmhzTransportEnvironment
    submission_id: number
    components: PayrollJmhzCorrectableComponent[]
  }>(
    `/payroll/submissions/${submissionId}/jmhz-cancel-components`,
    { params: { environment } },
  ).then(response => response.data),
  /** Opravné podání, které stornuje jen vyjmenované pracovněprávní vztahy. */
  cancelJmhzSubmissionComponents: (
    submissionId: number,
    environment: PayrollJmhzTransportEnvironment,
    formGuids: string[],
  ) => api.post<PayrollJmhzCorrectiveSubmission>(
    `/payroll/submissions/${submissionId}/jmhz-cancel-components`,
    { environment, form_guids: formGuids },
  ).then(response => response.data),
  jmhzContentCorrectionPreparations: (
    submissionId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.get<PayrollJmhzContentCorrectionPreparations>(
    `/payroll/submissions/${submissionId}/jmhz-content-correction-preparations`,
    { params: { environment } },
  ).then(response => response.data),
  jmhzContentCorrectionCandidates: (
    submissionId: number,
    preparationId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.get<PayrollJmhzContentCorrectionCandidates>(
    `/payroll/submissions/${submissionId}/jmhz-content-correction`,
    { params: { environment, preparation_id: preparationId } },
  ).then(response => response.data),
  freezeJmhzContentCorrection: (
    submissionId: number,
    preparationId: number,
    environment: PayrollJmhzTransportEnvironment,
    employmentExternalIdentifiers: string[],
  ) => api.post<PayrollJmhzCorrectiveSubmission>(
    `/payroll/submissions/${submissionId}/jmhz-content-correction`,
    {
      environment,
      preparation_id: preparationId,
      employment_external_identifiers: employmentExternalIdentifiers,
    },
  ).then(response => response.data),
  /** Formuláře přijatého řádného hlášení a zda jde jejich měsíc anulovat. */
  jmhzZeroAmendmentCandidates: (
    submissionId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.get<PayrollJmhzZeroAmendmentCandidates>(
    `/payroll/submissions/${submissionId}/jmhz-zero-amendment`,
    { params: { environment } },
  ).then(response => response.data),
  /**
   * Nulové opravné hlášení, které anuluje měsíc vybraných vztahů. Situaci
   * server vyžaduje výslovně; z dat ji neodvozuje.
   */
  freezeJmhzZeroAmendment: (
    submissionId: number,
    environment: PayrollJmhzTransportEnvironment,
    formGuids: string[],
  ) => api.post<PayrollJmhzCorrectiveSubmission>(
    `/payroll/submissions/${submissionId}/jmhz-zero-amendment`,
    { environment, form_guids: formGuids, situation: 'amendment_unreportable_month' },
  ).then(response => response.data),
  /** Průvodce postupem po 20. dni pro jeden pracovní vztah. */
  jmhzPost20Guide: (
    employmentId: number,
    situation: PayrollJmhzPost20Situation,
    environment: PayrollJmhzTransportEnvironment,
  ) => api.get<PayrollJmhzPost20Guide>(
    `/payroll/submissions/jmhz-post20/${employmentId}`,
    { params: { environment, situation } },
  ).then(response => response.data),
  /** Protokoly načtené ze souboru, od nejnovějšího období. */
  jmhzImportedProtocols: (
    environment: PayrollJmhzTransportEnvironment,
    page?: PayrollPageParams,
    /** Rychlý filtr podle období hlášení — protokol ho nese ve vlastních sloupcích. */
    period?: { year: number | null; month: number | null },
    signal?: AbortSignal,
  ) =>
    api.get<PayrollJmhzImportedProtocolHistory>(
      '/payroll/submissions/jmhz-protocol-import',
      {
        signal,
        params: {
          environment,
          ...pageParams(page),
          year: period?.year ?? undefined,
          month: period?.month ?? undefined,
        },
      },
    ).then(response => response.data),
  /**
   * Vysvětlené chyby jednoho protokolu. Seznam je nenese — počítají se z
   * uloženého originálu, takže dotáhnout je pro celou stránku by znamenalo
   * číst desítky XML kvůli jedinému rozbalenému řádku.
   */
  jmhzImportedProtocolErrors: (
    protocolId: number,
    environment: PayrollJmhzTransportEnvironment,
  ) =>
    api.get<PayrollJmhzImportedProtocolErrors>(
      `/payroll/submissions/jmhz-protocol-import/${protocolId}/errors`,
      { params: { environment } },
    ).then(response => response.data),
  /**
   * Načte XML protokol z datové schránky. Server ho odmítne, pokud jeho
   * variabilní symbol nepatří téhle firmě — cizí doklad se neuloží.
   */
  importJmhzProtocol: (
    file: File,
    environment: PayrollJmhzTransportEnvironment,
  ) => {
    const fd = new FormData()
    fd.append('file', file)
    fd.append('environment', environment)
    return api.post<PayrollJmhzImportedProtocolResult>(
      '/payroll/submissions/jmhz-protocol-import',
      fd,
      {
        params: { environment },
        headers: { 'Content-Type': 'multipart/form-data' },
      },
    ).then(response => response.data)
  },
  /**
   * Podání, která za firmu podal předchozí mzdový program (převod z PAMICA,
   * nahrané XML hlášení). Bez obsahu podání — ten leží zapečetěný na serveru.
   */
  jmhzExternalSubmissions: (environment: PayrollJmhzTransportEnvironment) =>
    api.get<{
      environment: PayrollJmhzTransportEnvironment
      items: PayrollJmhzExternalSubmission[]
      /** Převzaté měsíce, za které v historii není žádné hlášení (`YYYY-MM`). */
      missing_periods?: string[]
      /** Převzaté měsíce s hlášením předchozího programu bez dokladu o odeslání (`YYYY-MM`). */
      unsent_periods?: string[]
    }>(
      '/payroll/submissions/jmhz-external',
      { params: { environment } },
    ).then(response => response.data),
  /** Jedno převzaté podání se všemi formuláři (osoba, akce, den účinnosti). */
  jmhzExternalSubmission: (id: number, environment: PayrollJmhzTransportEnvironment) =>
    api.get<PayrollJmhzExternalSubmissionDetail>(
      `/payroll/submissions/jmhz-external/${id}`,
      { params: { environment } },
    ).then(response => response.data),
  /** Odebere záznam z historie převzatých podání (neodpovídá skutečnosti). */
  deleteJmhzExternalSubmission: (id: number, environment: PayrollJmhzTransportEnvironment) =>
    api.delete<{ deleted: boolean; id: number }>(
      `/payroll/submissions/jmhz-external/${id}`,
      { params: { environment } },
    ).then(response => response.data),
  /** Potvrdí, že řádné hlášení vybraných převzatých měsíců podal předchozí program mimo MyÚčto. */
  attestJmhzExternalSubmissions: (
    payload: { periods: string[]; submitted_on: string; note?: string | null },
    environment: PayrollJmhzTransportEnvironment,
  ) =>
    api.post<{ attested: Array<{ id: number; period: string }> }>(
      '/payroll/submissions/jmhz-external/attestations',
      payload,
      { params: { environment } },
    ).then(response => response.data),
  revokeJmhzExternalAttestation: (id: number, environment: PayrollJmhzTransportEnvironment) =>
    api.delete<{ revoked: boolean; id: number; period: string }>(
      `/payroll/submissions/jmhz-external/attestations/${id}`,
      { params: { environment } },
    ).then(response => response.data),
  /** Řádná hlášení předchozího programu převzatá jako kořen opravného JMHZ. */
  jmhzExternalRoots: (environment: PayrollJmhzTransportEnvironment) =>
    api.get<{ environment: PayrollJmhzTransportEnvironment; items: PayrollJmhzExternalRoot[] }>(
      '/payroll/submissions/jmhz-external-roots',
      { params: { environment } },
    ).then(response => response.data),
  /** Vztahy schválené revize, ke kterým lze zadat GUID formulářů původního hlášení. */
  jmhzExternalRootCandidates: (
    revisionId: number,
    officeId: number | null,
    environment: PayrollJmhzTransportEnvironment,
  ) =>
    api.get<PayrollJmhzExternalRootCandidates>(
      '/payroll/submissions/jmhz-external-roots/candidates',
      { params: { environment, revision_id: revisionId, ...(officeId === null ? {} : { office: officeId }) } },
    ).then(response => response.data),
  /** Převezme řádné hlášení předchozího programu z původního XML nebo ze zadaných GUID. */
  attachJmhzExternalRoot: (payload: PayrollJmhzExternalRootRequest, environment: PayrollJmhzTransportEnvironment) =>
    api.post<PayrollJmhzExternalRoot & { created: boolean }>(
      '/payroll/submissions/jmhz-external-roots',
      { ...payload, environment },
    ).then(response => response.data),
}

export type PayrollJmhzExternalRootMode = 'original_xml' | 'guid_reference'

export interface PayrollJmhzExternalRoot {
  id: number
  environment: PayrollJmhzTransportEnvironment
  submission_id: number
  mode: PayrollJmhzExternalRootMode
  submission_guid: string
  period: string
  form_count: number
  unmatched_form_count: number
  original_sha256: string | null
  note: string
  created_by: number
  created_at: string
  submission_status: string
}

export interface PayrollJmhzExternalRootCandidates {
  preparation_id: number
  period: string
  variable_symbol: string
  employments: Array<{
    employment_id: number
    employee_id: number
    employee_name: string | null
    employment_external_identifier: string
  }>
}

export interface PayrollJmhzExternalRootRequest {
  revision_id: number
  office: number | null
  mode: PayrollJmhzExternalRootMode
  note: string
  xml_base64?: string
  submission_guid?: string
  forms?: Array<{ employment_id: number; form_guid: string }>
  forms_confirmed?: boolean
}

/** Podání ČSSZ předchozím mzdovým programem (historie převzatých podání). */
export interface PayrollJmhzExternalSubmission {
  id: number
  /** `manual_attestation` = účetní potvrdila podání mimo MyÚčto, doklad v aplikaci není. */
  source: 'pamica' | 'jmhz_xml' | 'manual_attestation'
  /** Poznámka k potvrzení podání mimo MyÚčto. */
  note?: string | null
  document_kind: 'monthly' | 'registration'
  period: string | null
  submission_type: 'R' | 'O' | 'S' | null
  submission_guid: string | null
  status: 'sent' | 'not_sent'
  filled_at: string | null
  submitted_at: string | null
  accepted_at: string | null
  form_count: number
  matched_forms: number
  program: string | null
  file_name: string | null
  updated_at: string | null
  /** Počet formulářů podle akce: A1/A2/A3 u registrací, R/O/S u hlášení. */
  actions?: Record<string, number>
  /** Osoby podání; u měsíčního hlášení jen prvních pár, celý seznam je v detailu. */
  people?: PayrollJmhzExternalSubmissionPerson[]
  effective_from?: string | null
  effective_to?: string | null
}

export interface PayrollJmhzExternalSubmissionPerson {
  employee_id: number | null
  employment_id: number | null
  /** `null` = formulář se se vztahem v MyÚčtu nespároval. */
  name: string | null
  code: string | null
  action: string | null
  effective_on: string | null
}

export interface PayrollJmhzExternalSubmissionForm extends PayrollJmhzExternalSubmissionPerson {
  position: number
  source_relation_ref: string | null
  form_type: string | null
  unreadable: boolean
}

export interface PayrollJmhzExternalSubmissionDetail extends PayrollJmhzExternalSubmission {
  forms: PayrollJmhzExternalSubmissionForm[]
  corrects: { id: number; period: string | null; submission_type: string | null; submitted_at: string | null } | null
}
