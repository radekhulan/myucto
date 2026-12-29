<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\AnnualSettlement;

/**
 * Důvody, proč roční zúčtování NELZE provést.
 *
 * Každý důvod je uzavřená množina — buď je splněné všechno, nebo se
 * nedopočítává nic. Roční zúčtování je právní úkon plátce daně, ne odhad:
 * § 38ch odst. 3 přímo říká, že plátce zúčtování „neprovede", chybí-li doklady,
 * a odst. 1 věta druhá totéž u poplatníka, který podá nebo je povinen podat
 * přiznání. „Aspoň částečně" tady žádnou oporu nemá.
 *
 * Kódy jsou stabilní — jde o klíče do i18n a do uloženého snapshotu, takže se
 * nepřejmenovávají. Věta pro člověka žije ve frontendu, ne tady.
 */
enum AnnualSettlementBlocker: string
{
    /**
     * § 38ch odst. 1: o zúčtování musí poplatník POŽÁDAT. Bez žádosti není co
     * provádět — a podle § 38h odst. 9 je jeho daňová povinnost splněna
     * sraženými zálohami.
     */
    case NotRequested = 'not_requested';

    /**
     * § 38ch odst. 1: žádost nejpozději do 15. února po uplynutí zdaňovacího
     * období.
     */
    case RequestedAfterDeadline = 'requested_after_deadline';
    case RequestDateInFuture = 'request_date_in_future';

    /**
     * § 38k odst. 4 a § 38ch odst. 1: prohlášení k dani u tohoto plátce.
     * Bez podepsaného prohlášení plátce podle § 38h odst. 5 vůbec nepřihlíží ke
     * slevám a roční zúčtování nepřipadá v úvahu.
     */
    case DeclarationNotSigned = 'declaration_not_signed';

    /** Prohlášení je v evidenci vedené jako nedoložené — to není totéž co podepsané. */
    case DeclarationUnverified = 'declaration_unverified';

    /**
     * § 38ch odst. 3: doklady od všech předchozích plátců za uplynulé zdaňovací
     * období. Nepředloží-li je poplatník do 15. února, plátce zúčtování
     * neprovede.
     */
    case PriorEmployerDocumentsMissing = 'prior_employer_documents_missing';
    case PriorEmployerDocumentsInconsistent = 'prior_employer_documents_inconsistent';

    /** Doklady předchozích plátců došly, ale až po 15. únoru (§ 38ch odst. 3 věta druhá). */
    case PriorEmployerDocumentsLate = 'prior_employer_documents_late';

    /**
     * § 38ch odst. 1 věta druhá ve spojení s § 38g: poplatníkovi, který podá
     * nebo je povinen podat přiznání, zúčtování provést nelze.
     */
    case MustFileTaxReturn = 'must_file_tax_return';

    /**
     * Nevíme, zda poplatník přiznání podá nebo musí podat. „Nevíme" není
     * „nemusí" — dokud to není zodpovězené, zúčtování se neprovádí.
     */
    case FilingObligationUnknown = 'filing_obligation_unknown';

    /**
     * Poplatník uplatňuje něco, co se uplatňuje AŽ ROČNĚ (§ 38h odst. 6):
     * nezdanitelné části základu daně podle § 15, slevu na manžela
     * (§ 35ba odst. 1 písm. b), § 35bb) nebo slevu za zastavenou exekuci
     * (§ 35 odst. 4). Modul pro ně nemá datový model ani doložení, takže je
     * neumí spočítat — a spočítat zúčtování bez nich by znamenalo vyrobit číslo,
     * které je prokazatelně nižší, než na jaké má poplatník nárok.
     */
    case AnnualOnlyClaimsUnsupported = 'annual_only_claims_unsupported';

    /** O ročně uplatňovaných položkách nevíme nic. Viz výše — „nevíme" ≠ „žádné". */
    case AnnualOnlyClaimsUnknown = 'annual_only_claims_unknown';

    /**
     * Žádost tvrdí, že poplatník ročně uplatňuje položky, ale v evidenci žádné
     * nejsou — nebo naopak v evidenci jsou, ale žádost říká „žádné" či „nevíme".
     * Rozpor se nerozhoduje za účetní ani jedním směrem: vynechat evidované
     * položky by poplatníka připravilo o odpočet, uplatnit je proti žádosti by
     * znamenalo uznat něco, co poplatník nežádal.
     */
    case AnnualClaimsInconsistent = 'annual_claims_inconsistent';

    /**
     * Ročně uplatňovaná položka (§ 15, § 35 odst. 4, sleva na manžela) nemá
     * doložení. § 38l odst. 1 a 2 vyjmenovává doklady (potvrzení o daru,
     * o zaplacených úrocích, o příspěvcích, o příjmu manžela …), bez nichž ji
     * plátce uznat nesmí.
     */
    case AnnualClaimEvidenceUnverified = 'annual_claim_evidence_unverified';

    /**
     * Sleva na manžela je uplatněná, ale podle evidence nejsou splněné podmínky
     * § 35bb: příjem manžela nad limit nebo neznámý, v některém označeném měsíci
     * není na jeho počátku vyživované dítě do 3 let nebo manžel, ZTP/P mimo
     * měsíce nároku. Které podmínky to jsou, nese stopa výsledku.
     */
    case SpouseCreditConditionsNotMet = 'spouse_credit_conditions_not_met';

    /**
     * Sleva za umístění dítěte (§ 35bd) je uplatněná, ale podle evidence nejsou
     * splněné podmínky: rok před účinností (2027), vnuk bez péče nahrazující péči
     * rodičů, dítě v roce nežilo s poplatníkem, slevu v téže domácnosti uplatňuje
     * jiný poplatník, výdaje jsou uplatněné jako výdaj na dosažení příjmů, dohoda
     * o stropu nad minimální mzdou nebo ruleset bez minimální mzdy. Které
     * podmínky to jsou, nese stopa výsledku (`preschool_credit_failures`).
     */
    case PreschoolCreditConditionsNotMet = 'preschool_credit_conditions_not_met';

    /**
     * § 38ch odst. 4 mluví o ÚHRNU mezd od všech plátců. Potvrzení od
     * předchozího plátce, které je v evidenci vedené jako nedoložené, do úhrnu
     * vzít nejde.
     */
    case ExternalCertificateUnverified = 'external_certificate_unverified';

    /**
     * Potvrzení od předchozího plátce sice v evidenci je, ale nenese všechno,
     * co § 38ch odst. 3 vyjmenovává: kromě zúčtované mzdy a sražených záloh
     * také POSKYTNUTÉ MĚSÍČNÍ SLEVY podle § 35ba a 35c a VYPLACENÉ MĚSÍČNÍ
     * DAŇOVÉ BONUSY. Bez těch položek by roční porovnání bonusů podle
     * § 35d odst. 7 vycházelo z neúplného úhrnu — a vyšel by přeplatek, který
     * poplatníkovi nenáleží.
     *
     * Které údaje konkrétně chybí, nese stopa výsledku
     * (`missing_statutory_fields` u každého potvrzení). Prázdné pole se NIKDY
     * nečte jako nula: `null` je „na potvrzení to není", `0` je „je tam nula".
     * Padá to i tehdy, chybí-li jediná složka jediného potvrzení.
     */
    case ExternalCertificateIncomplete = 'external_certificate_incomplete';

    /**
     * Roční kumulace daně pro daný rok v evidenci není (chybí opening balance
     * nebo schválené měsíce). Bez ní není z čeho počítat.
     */
    case AccumulatorMissing = 'accumulator_missing';

    /** V roce není ani jeden uzavřený měsíc — není co zúčtovávat. */
    case NoApprovedMonths = 'no_approved_months';

    /**
     * § 38ch odst. 4: zúčtování provede plátce nejpozději do 31. března.
     * Po termínu se v aplikaci neprovádí — opravy jdou cestou § 38i, ne
     * opožděným zúčtováním.
     */
    case SettlementDeadlinePassed = 'settlement_deadline_passed';

    /**
     * Zdaňovací období ještě neskončilo.
     *
     * § 38ch odst. 1 mluví o žádosti „nejpozději do 15. února PO UPLYNUTÍ
     * zdaňovacího období" a odst. 4 o výpočtu daně „z úhrnu mezd … za uplynulé
     * zdaňovací období". Roční zúčtování je tedy úkon nad UZAVŘENÝM rokem; do
     * 31. 12. žádný úhrn za rok neexistuje.
     *
     * Bez téhle překážky by šlo spustit zúčtování uprostřed roku: roční daň by
     * se spočítala jen z uzavřených měsíců, ale roční sleva na poplatníka se
     * podle § 35ba odst. 1 písm. a) nekrátí, takže by z toho vyšel přeplatek,
     * který poplatníkovi nenáleží — a `AlreadySettled` by pak zablokovala řádné
     * zúčtování po konci roku. Je to protějšek {@see SettlementDeadlinePassed}
     * ze spodní strany lhůty.
     */
    case TaxYearNotFinished = 'tax_year_not_finished';

    /**
     * Dřívější překážka „prohlášení podepsané, ale chybí řádek slevy na
     * poplatníka". Už se NEVYDÁVÁ: sleva na poplatníka se odvozuje přímo
     * z podepsaného prohlášení ({@see \MyInvoice\Service\Payroll\IncomeTax\TaxpayerCreditEntitlement}),
     * takže mezera, kterou hlídala, nemůže vzniknout. Hodnota zůstává, aby
     * šel přečíst dřív uložený výsledek posouzení.
     */
    case TaxpayerCreditEvidenceMissing = 'taxpayer_credit_evidence_missing';

    /** Neověřená rezidence nebo nároky nerezidenta vyžadující přiznání podle § 38g odst. 2. */
    case NonResident = 'non_resident';

    /**
     * Nárok na slevu podle § 35ba je v evidenci vedený jako nedoložený.
     * § 38l odst. 2 vyjmenovává, čím se každá z nich prokazuje; bez toho ji
     * plátce uznat nesmí ani měsíčně, natož ročně.
     */
    case CreditEvidenceUnverified = 'credit_evidence_unverified';

    /** Nárok na daňové zvýhodnění není doložený podle § 38l odst. 3 a 4. */
    case ChildEvidenceUnverified = 'child_evidence_unverified';

    /**
     * Nároky na děti si odporují: dítě má v jednom měsíci dvě různá pořadí,
     * chybí potvrzení o společně hospodařící domácnosti, není vyloučeno souběžné
     * uplatnění druhým poplatníkem (§ 35c odst. 9), nebo pořadí v některém
     * měsíci netvoří souvislou řadu od jedné (§ 35c odst. 1 a 10).
     */
    case ChildClaimConflict = 'child_claim_conflict';

    /**
     * Uplatněné dítě nemá úplnou identitu pro JMHZ nebo není zodpovězeno,
     * zda daňové zvýhodnění v některém měsíci uplatňovala jiná osoba ve
     * společné domácnosti. Po provedení se roční podklad zmrazí, proto tento
     * údaj nelze bezpečně doplňovat až při pozdějším podání JMHZ.
     */
    case ChildJmhzEvidenceIncomplete = 'child_jmhz_evidence_incomplete';

    /**
     * V měsících převzatých z předchozího mzdového programu se uplatnilo
     * daňové zvýhodnění na dítě (sleva nebo bonus), ale evidence dětí v MyÚčtu
     * na ně nárok nemá — typicky proto, že dítě je zadané až od měsíce, kdy
     * firma začala vést mzdy v MyÚčtu. Roční nárok se počítá z evidence
     * (§ 35c odst. 10), takže by zúčtování zvýhodnění, které zaměstnanec
     * u předchozího programu dostal, vyrovnalo jako neoprávněné. Náprava je
     * zpětné zadání nároku od prvního měsíce, kdy ho zaměstnanec uplatňoval.
     */
    case TakeoverChildClaimMissing = 'takeover_child_claim_missing';

    /** Roční zúčtování už za tento rok proběhlo (§ 38ch odst. 4 — jednou ročně). */
    case AlreadySettled = 'already_settled';

    /** Ruleset daně z příjmů nepokrývá celý rok, takže roční sazby nejsou odvoditelné. */
    case RulesetYearNotCovered = 'ruleset_year_not_covered';

    /**
     * Žádost je vedená jako podaná, ale bez data podání.
     *
     * § 38ch odst. 1 váže žádost na lhůtu do 15. února; bez data se dodržení
     * lhůty nedá doložit, takže zúčtování neproběhne. Evidence se ale uloží —
     * datum je typicky to poslední, co účetní opisuje z papírové žádosti, a
     * odmítnout kvůli němu celý formulář znamenalo zahodit i to, co je
     * vyplněné správně.
     */
    case RequestDateMissing = 'request_date_missing';

    /**
     * Doklady předchozích plátců jsou vedené jako doložené, ale bez data
     * převzetí. § 38ch odst. 3 je váže na tutéž lhůtu — bez data se nedá
     * rozhodnout, jestli došly včas. Viz {@see RequestDateMissing}.
     */
    case PriorDocumentsDateMissing = 'prior_documents_date_missing';

    /**
     * § 38k odst. 7: dodatečné prohlášení k dani nemá den podpisu, měsíce, za
     * které platí, nebo údaj, kde je podepsané prohlášení uložené.
     */
    case LateDeclarationIncomplete = 'late_declaration_incomplete';

    /** § 38k odst. 7: dodatečné prohlášení je podepsané po 15. únoru. */
    case LateDeclarationAfterDeadline = 'late_declaration_after_deadline';

    /** Den podpisu dodatečného prohlášení je v budoucnu nebo před začátkem roku zúčtování. */
    case LateDeclarationDateInvalid = 'late_declaration_date_invalid';

    /** Měsíc dodatečného prohlášení už kryje podepsané prohlášení v měsíční evidenci. */
    case LateDeclarationMonthAlreadySigned = 'late_declaration_month_already_signed';

    /** Dodatečné prohlášení je zadané i za měsíc, ve kterém u plátce netrval pracovní vztah. */
    case LateDeclarationMonthWithoutEmployment = 'late_declaration_month_without_employment';
}
