<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission;

use MyInvoice\Service\Codebook\HealthInsurers;
use MyInvoice\Service\Payroll\Submission\HealthInsurance\HealthInsuranceSubmissionService;

/**
 * Lidsky čitelný „předmět" mzdové povinnosti z jejího `subject_reference` —
 * u agendových povinností (`payroll_obligations`) je to interní složený klíč
 * (`payroll_run:8:office:4`, `payroll_run:8:111`,
 * `health_bulk_notification:2026-08:111`, `employment:37`, …), ne text pro
 * účetní.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * Proč je tohle SDÍLENÁ třída, ne kopie ve třech panelech
 * ═══════════════════════════════════════════════════════════════════════════
 * Stejná ošklivá syrová hodnota se objevila na třech místech nezávisle:
 * v měsíčním přehledu ({@see PayrollMonthlyChecklistService}), v inboxu
 * ({@see \MyInvoice\Action\Payroll\PayrollSubmissionInboxAction}) a v přehledu
 * podání ({@see \MyInvoice\Action\Payroll\PayrollSubmissionOverviewAction}) —
 * všechny tři čtou tentýž sloupec `payroll_obligations.subject_reference`.
 * Kdyby si formát každý panel vykládal po svém, dřív nebo později by se
 * rozešly v tom, co je „ověřené" a co ne.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * Proč je vstupem i `agendaCode`, ne jen `subjectReference`
 * ═══════════════════════════════════════════════════════════════════════════
 * `payroll_run:{runId}:{X}` má DVA různé významy podle agendy, které samotný
 * tvar řetězce nerozliší: u JMHZ/REGZEL je `X` doslovné `office:{officeId}`
 * (čtyři segmenty), u přehledu o platbě pojistného (PPZ) je `X` rovnou kód
 * pojišťovny (tři segmenty — `JmhzSubmissionBridgeService::runReference()`
 * vs. `HealthInsuranceSubmissionService::register()`). Bez agendy by tenhle
 * rozdíl šel jen HÁDAT podle počtu dvojteček — a to je přesně ten druh
 * odhadu, který si tahle třída nesmí dovolit.
 *
 * ═══════════════════════════════════════════════════════════════════════════
 * Pravidlo: radši nic než hádaný popis
 * ═══════════════════════════════════════════════════════════════════════════
 * Rozpoznané tvary:
 *   zdravotní agendy (HOZ/PPZ) — poslední segment je kód pojišťovny (viz
 *   `HealthInsuranceSubmissionService::register()`, `$subjectReference =
 *   "...:" . $insurerCode`),
 *   `payroll_run:{runId}:office:{officeId}` (JMHZ, REGZEL) — účtárna JE
 *   užitečný doplněk, protože firma s víc účtárnami by jinak měla dva řádky
 *   bez rozlišení,
 *   cokoliv jiného (typicky `payroll_run:{runId}` bez účtárny, nebo
 *   `employment:{id}` / `payroll_employment:{id}` u ELDP/OZUSPOJ/PREZEC/
 *   REGZEC/NEMPRI) — tahle třída nezná jméno osoby ani účtárny na tomhle
 *   řádku dat a interní ID by nikomu nic neřeklo, takže se radši NEUKÁŽE NIC,
 *   než syrové ID. Jméno osoby k vztahu dohledá dotazem
 *   {@see PayrollObligationSubjectResolver} přes {@see self::employmentId()}.
 */
final class PayrollObligationSubjectFormatter
{
    /**
     * Id pracovního vztahu, je-li předmětem povinnosti. Registrace, OZUSPOJ
     * a dávky nemocenského vedou vztah jako `payroll_employment:{id}`, ELDP
     * a zdravotní pojišťovny jako `employment:{id}`.
     */
    public static function employmentId(string $subjectReference): ?int
    {
        if (preg_match(
            '/^(?:payroll_)?employment:([1-9][0-9]*)$/D',
            $subjectReference,
            $matches,
        ) !== 1) {
            return null;
        }

        return (int) $matches[1];
    }

    /** Id mzdové účtárny z `payroll_run:{runId}:office:{officeId}`. */
    public static function officeId(string $subjectReference): ?int
    {
        return preg_match('/^payroll_run:[1-9][0-9]*:office:([1-9][0-9]*)$/D', $subjectReference, $matches) === 1
            ? (int) $matches[1]
            : null;
    }

    public static function humanSubject(
        string $agendaCode,
        string $subjectReference,
    ): ?string {
        if (in_array($agendaCode, [
            HealthInsuranceSubmissionService::AGENDA_BULK_NOTIFICATION,
            HealthInsuranceSubmissionService::AGENDA_PAYMENT_OVERVIEW,
        ], true)) {
            // Oznámení za jednu osobu (nástup, skončení, rodičovská) vede
            // předmět jako `employment:{id}` — poslední segment je id vztahu,
            // ne kód pojišťovny. Dřív z něj vznikla „zdravotní pojišťovna 236".
            if (self::employmentId($subjectReference) !== null) {
                return null;
            }

            return self::insurerLabel($subjectReference);
        }
        if (str_starts_with($subjectReference, 'payroll_run:')) {
            $parts = explode(':', $subjectReference);
            if (count($parts) === 4 && $parts[2] === 'office') {
                return 'mzdová účtárna ' . $parts[3];
            }

            return null;
        }

        return null;
    }

    /**
     * Poslední segment `subject_reference` je u zdravotních agend kód
     * pojišťovny. Když formát neodpovídá, radši žádný název pojišťovny
     * než hádaný.
     */
    private static function insurerLabel(string $subjectReference): ?string
    {
        $parts = explode(':', $subjectReference);
        $code = end($parts);
        if ($code === '' || $code === false) {
            return null;
        }

        return self::insurerName($code);
    }

    /**
     * Kód pojišťovny se doplňuje zkratkou z číselníku („VZP (111)"), protože
     * samotné „111" účetní s pojišťovnou nespojí, ale kód potřebuje - pod ním
     * se pojišťovna eviduje v platebních účtech institucí. Neznámý kód zůstane
     * holý; vymýšlet si k němu název by bylo horší než ho neukázat.
     *
     * Veřejné, protože týž popisek potřebuje i povinnost, která ještě žádný
     * `subject_reference` nemá
     * ({@see PayrollMonthlyAgendaDutyService}) — a druhá kopie téhle dvouřádkové
     * úvahy je přesně to, kvůli čemu tahle třída vznikla.
     */
    public static function insurerName(string $insurerCode): string
    {
        $abbreviation = HealthInsurers::abbreviation($insurerCode);

        return $abbreviation !== null
            ? $abbreviation . ' (' . $insurerCode . ')'
            : 'zdravotní pojišťovna ' . $insurerCode;
    }
}
