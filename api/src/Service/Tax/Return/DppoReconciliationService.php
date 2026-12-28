<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\Accounting\FiscalPeriodKey;

/**
 * Featura A — „Rekonciliace proti PODANÉMU přiznání" (`private/REAL_data_followup_UX.md` §A,
 * epic issue #18 follow-up). Read-only: nahraje se EPO XML od účetní (to, co bylo
 * REÁLNĚ podáno), aplikace ho naparsuje ({@see DppoEpoXmlParser}) a porovná řádek-po-řádku
 * ({@see DppoReconciliationDiffBuilder}) s vlastním výpočtem ({@see DppoReturnCalculator}
 * nad podklady {@see DppoReturnDataProvider} a uloženými ručními vstupy draftu/finále přiznání
 * za dané období). NIC neukládá, nic neúčtuje — čistě diagnostický náhled.
 *
 * Provozně ověřeno (2026-07, DPH varianta stejného principu): najde reálné vady v datech
 * dřív, než je odhalí kontrola/účetní. Doplňkově kontroluje IČO/DIČ a zdaňovací období
 * podaného XML proti aktuální firmě — časté selhání je omylem nahraný soubor jiné firmy/roku.
 *
 * VADA 2 (audit `private/AUDIT-*`): rok podaného XML (podle účetního období se stejnými daty) proti vybranému roku na
 * obrazovce je TVRDÁ kontrola ({@see FiledDppoPeriod}) — při neshodě se vyhodí {@see TaxReturnException}
 * ('reconcile_year_mismatch', 422) PŘED výpočtem, nikdy se nespočítá ani nevykreslí nesmyslný
 * řádkový diff (2024 XML na obrazovce 2025 dřív tiše ukazovalo fiktivní rozdíly). Cizí IČO
 * a jiný začátek téhož období oproti tomu zůstávají jen varováním (`warnings`): podání cizí firmy se dá
 * porovnat záměrně, rok podání ne.
 */
final class DppoReconciliationService
{
    public const OTHER_COMPANY = 'Nahrané přiznání patří jiné firmě, zkontrolujte, že jste nahráli správný soubor. IČO v přiznání / IČO aktuální firmy: ';

    public function __construct(
        private readonly TaxReturnRepository $returns,
        private readonly TaxConstantsRepository $constants,
        private readonly DppoReturnDataProvider $data,
        private readonly DppoReturnCalculator $calc,
        private readonly DppoEpoXmlParser $parser,
        private readonly DppoReconciliationDiffBuilder $diffBuilder,
        private readonly TaxReturnService $service,
        private readonly Connection $db,
    ) {}

    /** Patří podané přiznání jiné firmě? Bez IČO na jedné straně to určit nejde; úvodní nuly nerozhodují. */
    public static function isOtherCompany(string $filedIc, string $ownIc): bool
    {
        return $filedIc !== '' && $ownIc !== '' && ltrim($filedIc, '0') !== ltrim($ownIc, '0');
    }

    /**
     * @return array<string,mixed>
     */
    public function reconcile(int $supplierId, int $year, string $xml, string $variant = 'radne', int $variantSeq = 1): array
    {
        $parsed = $this->parser->parse($xml);

        $supplier = $this->loadSupplierIdentity($supplierId);
        $filedIc = $parsed['supplier']['ic'];
        $otherCompany = self::isOtherCompany($filedIc, $supplier['ic'])
            ? self::OTHER_COMPANY . $filedIc . ($parsed['supplier']['name'] !== '' ? " ({$parsed['supplier']['name']})" : '') . ' / ' . $supplier['ic']
            : null;
        try {
            [$uploadedYear, $periodNotice] = (new FiledDppoPeriod(new AccountingPeriodRepository($this->db)))->resolve($supplierId, $parsed['zdobd_od'], $parsed['zdobd_do']);
        } catch (TaxReturnException $e) {
            // U cizího podání by hláška o období radila založit období, které firma nemá.
            throw $otherCompany !== null ? new TaxReturnException('filed_other_company', $otherCompany, 422, previous: $e) : $e;
        }
        if ($uploadedYear !== $year) {
            throw new TaxReturnException(
                'reconcile_year_mismatch',
                sprintf(
                    'Nahrané přiznání je za rok %s, ale porovnáváš rok %s — nahraj přiznání za rok %s.',
                    FiscalPeriodKey::label($uploadedYear),
                    FiscalPeriodKey::label($year),
                    FiscalPeriodKey::label($year)
                ),
                422
            );
        }

        try {
            $const = $this->constants->forTaxPeriod((new AccountingPeriodRepository($this->db))->findByYear($supplierId, $year), $year);
        } catch (\OutOfRangeException $e) {
            throw new TaxReturnException('missing_tax_constants', $e->getMessage(), 422);
        }

        $row = $this->returns->find($supplierId, $year, 'po', $variant, $variantSeq);
        $inputs = $row !== null ? (array) $row['inputs'] : [];

        // Přiznání 504 se porovnává stejným výpočtem, jaký ukazuje koncept: s uloženými volbami a bez údajů, které už neplatí.
        $draft = $this->service->nonprofitDraft($supplierId, $year, $inputs, $variant, $variantSeq);
        $gathered = $draft['podklady'] ?? $this->data->gather($supplierId, $year);
        $result = $draft['result'] ?? $this->calc->compute($gathered, $inputs, $const);
        $invalid = $draft['podklady']['invalid_inputs'] ?? [];

        $diff = $this->diffBuilder->build((array) $result['lines'], DppoReconciliationDiffBuilder::filedLines($parsed));
        $tableB = $this->diffBuilder->buildTableB(
            DppoXmlBuilder::tableBValues((array) ($result['depreciation_by_group'] ?? [])),
            (array) ($parsed['table_b'] ?? []),
        );

        $moved = DppoReconciliationDiffBuilder::movedNegativeLinesNotice($result, $diff['rows']);
        $warnings = $moved === null ? [] : [$moved];
        // Při vadné příloze ztrát (`removal` je null) výpočet uložený odečet dál používá; bez uplatněného odečtu se porovnání netýká.
        $used = array_filter($invalid, static fn (array $item): bool => $item['removal'] === null);
        $omitted = array_diff_key($invalid, $used);
        if ($omitted !== []) {
            $warnings[] = self::invalidInputsNotice('Některé uložené údaje přiznání už neplatí, porovnání proto počítá bez nich: ', $omitted);
        }
        if ($used !== [] && (float) ($result['summary']['loss_applied'] ?? 0) > 0) {
            $warnings[] = self::invalidInputsNotice('Přílohu daňových ztrát nejde sestavit, porovnání proto uložený odečet použilo bez ní: ', $used);
        }
        // Finální přiznání drží typ, se kterým vzniklo; přiznání z doby před volbou typu mají A.
        $ownType = ($row['status'] ?? null) === 'final'
            ? ($row['computed']['podklady']['return_type']['code'] ?? DppoReturnType::REGULAR)
            : $this->service->dppoReturnType($supplierId, $year, $inputs, $variant)['code'];
        foreach (array_filter([$otherCompany, $periodNotice, DppoReturnType::difference($parsed['typ_dapdpp'], $ownType)]) as $notice) {
            $warnings[] = ErrorCatalog::lookup($notice, Locale::current());
        }
        if (in_array($parsed['dapdpp_forma'], ['D', 'E'], true)) {
            $warnings[] = 'Nahrané přiznání je DODATEČNÉ (forma ' . $parsed['dapdpp_forma'] . ') — řádky VetaO '
                . 'už nesou PLNÉ přepočtené hodnoty (ne jen rozdíl); rozdílový blok V. oddílu '
                . '(kc_dppiv1/2/3) je vrácen zvlášť v poli „amendment".';
        }

        return [
            'filing' => [
                'dokument' => $parsed['dokument'],
                'verze_pis' => $parsed['verze_pis'],
                'dapdpp_forma' => $parsed['dapdpp_forma'],
                'typ_dapdpp' => $parsed['typ_dapdpp'],
                'typ_zo' => $parsed['typ_zo'],
                'zdobd_od' => $parsed['zdobd_od'],
                'zdobd_do' => $parsed['zdobd_do'],
                'supplier' => $parsed['supplier'],
                'rate_pct' => $parsed['rate_pct'],
            ],
            'amendment' => $parsed['amendment'],
            'deductions' => $parsed['deductions'],
            'extra' => $parsed['extra'],
            'diff' => $diff,
            // Tabulka B přílohy č. 1 II. oddílu (odpisy) zvlášť, do souhrnu řádků II. oddílu se nepočítá.
            'table_b' => $tableB,
            'warnings' => $warnings,
            'variant' => $variant,
            'variant_seq' => $variantSeq,
            'return_status' => $row['status'] ?? null,
        ];
    }

    /** @param array<int,array<string,mixed>> $items */
    private static function invalidInputsNotice(string $intro, array $items): string
    {
        return ErrorCatalog::lookup($intro, Locale::current())
            . implode(' ', array_map(static fn (array $item): string => PreFinalizeCheckService::invalidInputSource($item) . $item['message'], $items));
    }

    /** @return array{ic:string,dic:string} */
    private function loadSupplierIdentity(int $supplierId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT ic, dic FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new TaxReturnException('supplier_not_found', 'Firma nenalezena.', 404);
        }
        return ['ic' => (string) ($row['ic'] ?? ''), 'dic' => (string) ($row['dic'] ?? '')];
    }
}
