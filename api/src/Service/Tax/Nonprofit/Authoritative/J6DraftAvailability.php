<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6RevisionRules;

/**
 * Dostupnost akcí konceptu J6 (#451 bod 3): jediné místo, ze kterého API odvozuje příznaky
 * (`capabilities.actions`) a služby odmítají akci. Tvar příznaku jako NonprofitDppoOperationCapability:
 * `{allowed, code, message}`.
 *
 * Stav (`$state`):
 * - can_edit: právo zápisu (služby za routou s ověřeným právem předávají true),
 * - period_status: stav účetního období (null = období neexistuje),
 * - draft: koncept (header, source_manifest_id) nebo null,
 * - legal_context: J6LegalProfileMatch::context, nebo null s legal_error, když profil nejde doložit,
 * - source_finding_count: zjištění ve snímku konceptu (null = koncept nemá neměnný snímek),
 * - source_stale: podklady se od snímku konceptu změnily; null = nezjišťováno. Otisk podkladů prochází celé
 *   období: načtení konceptu ho převezme z přehledu období (current_input_hash), jinak spočítá; odpověď úprav
 *   ho nezjišťuje a náhled i potvrzení ho ověří samy,
 * - rules_changed: koncept podle dřívějších pravidel v období, které nejnovější pravidla čtou jinak (J6RevisionRules::draftRulesChanged);
 *   null = nezjišťováno (odpověď úprav): náhled ani potvrzení se nenabídnou, klient ponechá poslední zjištěný stav,
 * - pending_proposals: nevyřízené návrhy přenosu po obnově.
 *
 * Matice kopíruje skutečné chování: náhled stav období nekontroluje (jen výpočet), potvrzení ano. Skupinové rozhodování
 * (`group`, ověření šablony skupiny) má podmínky náhledu a otevřené období, protože ověřuje šablonu k zápisu.
 */
final class J6DraftAvailability
{
    public const array ACTIONS = ['open', 'restore', 'reset', 'pin', 'preview', 'confirm', 'resolve', 'group'];

    /** @return array<string, array{allowed: bool, code: ?string, message: ?string}> */
    public static function evaluate(array $state): array
    {
        $out = [];
        foreach (self::ACTIONS as $action) {
            $failure = self::failure($action, $state);
            $out[$action] = $failure === null ? ['allowed' => true, 'code' => null, 'message' => null]
                : ['allowed' => false, 'code' => $failure[0], 'message' => $failure[1]];
        }
        return $out;
    }

    /** Odmítne akci stejným důvodem, jaký by ukázal příznak. */
    public static function assert(string $action, array $state): void
    {
        $failure = self::failure($action, $state);
        if ($failure !== null) throw new NonprofitTaxAssessmentException($failure[0], $failure[1], $failure[2]);
    }

    /** @return array{0: string, 1: string, 2: int}|null */
    private static function failure(string $action, array $state): ?array
    {
        if (!in_array($action, self::ACTIONS, true)) throw new \InvalidArgumentException('J6 draft action is invalid.');
        if (($state['can_edit'] ?? false) !== true) {
            return ['nonprofit_tax_not_permitted', 'K této akci nemáte oprávnění uzavírat účetní období.', 403];
        }
        $period = $state['period_status'] ?? null;
        if ($period === null) return ['nonprofit_tax_period_not_found', 'Účetní období nebylo nalezeno.', 404];
        $open = in_array($period, ['open', 'closing'], true);
        $draft = $state['draft'] ?? null;
        $legal = $state['legal_context'] ?? null;
        $error = $state['legal_error'] ?? null;
        // Založení, reset i obnova převezmou postavení z profilu, výpočet ho porovná: bez čitelného profilu nic z toho.
        $legalFailure = is_array($legal) ? null : [(string) ($error['code'] ?? 'nonprofit_tax_legal_profile_unavailable'),
            (string) ($error['message'] ?? 'Právní profil období nejde načíst.'), (int) ($error['status'] ?? 409)];
        if ($action === 'open') {
            return $open ? $legalFailure : ['nonprofit_tax_period_locked', 'V uzamčeném období nelze upravovat koncept daňového posouzení.', 409];
        }
        if (!is_array($draft)) return ['nonprofit_tax_draft_not_found', 'Koncept daňového posouzení nebyl nalezen.', 404];
        if ($action !== 'preview' && !$open) {
            return $action === 'confirm'
                ? ['nonprofit_tax_period_locked', 'V uzamčeném období nelze potvrdit daňové posouzení.', 409]
                : ['nonprofit_tax_period_locked', 'V uzamčeném období nelze upravovat koncept daňového posouzení.', 409];
        }
        $pending = (int) ($state['pending_proposals'] ?? 0);
        // „Začít znovu“ zahodí koncept včetně návrhů, nevyřízené návrhy mu nebrání.
        if ($action === 'reset') return $legalFailure;
        if ($action === 'resolve') {
            return $pending > 0 ? null : ['nonprofit_tax_draft_proposals_none', 'Koncept nemá nevyřízené návrhy přenosu.', 409];
        }
        if ($pending > 0) {
            return ['nonprofit_tax_draft_proposals_pending', 'Koncept má nevyřízené návrhy přenosu z obnovy. Použijte je, nebo zahoďte.', 409];
        }
        if ($legalFailure !== null) return $legalFailure;
        if ($action === 'restore') return null;
        $conflict = J6LegalProfileMatch::conflictWith($draft['header'], $legal);
        if ($conflict !== null) {
            $error = J6LegalProfileMatch::conflictError($draft['header'], $conflict);
            return [$error->errorCode, $error->getMessage(), $error->httpStatus];
        }
        if ($action === 'pin') {
            if (($legal['legal_profile'] ?? null) === null) {
                return ['nonprofit_tax_legal_profile_missing', 'Období nemá potvrzený právní profil DPPO, který by šlo připnout.', 409];
            }
            $legalState = J6LegalProfileMatch::state($draft['header'], $legal);
            return $legalState['pinnable'] || $legalState['state'] === 'pinned_current' ? null
                : ['nonprofit_tax_legal_profile_conflict', 'Ruční posouzení bez doloženého postavení nejde připnout k profilu. Obnovte koncept.', 409];
        }
        $findings = $state['source_finding_count'] ?? null;
        if (!is_int($findings)) return ['nonprofit_tax_draft_source_not_captured', 'Koncept nemá neměnný stránkovaný zdroj. Obnovte koncept.', 409];
        // Obnova zachytí podklady podle platných pravidel a rozhodnutí nezměněných řádků převezme.
        if (($state['rules_changed'] ?? null) === true) {
            $error = J6RevisionRules::rulesChangedError();
            return [$error->errorCode, $error->getMessage(), $error->httpStatus];
        }
        if (array_key_exists('rules_changed', $state) && $state['rules_changed'] === null) {
            return ['nonprofit_tax_draft_rules_unchecked', 'Po úpravě konceptu se neověřovalo, zda podklady odpovídají platným pravidlům. Načtěte koncept znovu.', 409];
        }
        // Náhled uzamčeného období se pouští, zjištění tam ale opravit ani koncept obnovit nejde.
        if ($findings > 0 && !$open) return ['nonprofit_tax_period_locked', 'V uzamčeném období nelze upravovat koncept daňového posouzení.', 409];
        if ($findings > 0) return ['nonprofit_tax_sources_incomplete', NonprofitTaxAssessmentException::MSG_DRAFT_SOURCES_INCOMPLETE, 409];
        if (($state['source_stale'] ?? null) === true) {
            $error = self::staleSources();
            return [$error->errorCode, $error->getMessage(), $error->httpStatus];
        }
        return null;
    }

    /**
     * Podklady se od snímku konceptu změnily. Stejná chyba pro příznak i pro náhled a potvrzení, které
     * změnu zjistí až průchodem podkladů (revizi konceptu už ověřila J6DraftGate::enter).
     */
    public static function staleSources(): NonprofitTaxAssessmentException
    {
        return new NonprofitTaxAssessmentException('nonprofit_tax_draft_source_stale', 'Účetní podklady se od založení konceptu změnily. Obnovte koncept.', 409);
    }
}
