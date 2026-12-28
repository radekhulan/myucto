<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Shared;

use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoComputation;
use MyInvoice\Service\Tax\Return\DppoDeductionAppendix;
use MyInvoice\Service\Tax\Return\DppoEpoXmlParser;
use MyInvoice\Service\Tax\Return\DppoForeignIncome;
use MyInvoice\Service\Tax\Return\DppoReconciliationDiffBuilder;
use MyInvoice\Service\Tax\Return\DppoReconciliationService;
use MyInvoice\Service\Tax\Return\DppoReturnCalculator;
use MyInvoice\Service\Tax\Return\FiledDppoPeriod;
use MyInvoice\Service\Tax\Return\DppoReturnDataProvider;
use MyInvoice\Service\Tax\Return\DppoReturnType;
use MyInvoice\Service\Tax\Return\TaxLossService;
use MyInvoice\Service\Tax\Return\TaxReturnException;
use MyInvoice\Service\Tax\Return\TaxReturnService;
use MyInvoice\Service\Tax\Return\TaxpayerTypeCodebook;

/**
 * Převzetí podaného přiznání k DPPO (EPO XML, řádné, opravné i dodatečné) do
 * rozpracovaného přiznání MyÚčta a do evidence daňových ztrát.
 *
 * Co se z podání přebírá a co MyÚčto spočte z účetnictví, určuje sdílené pravidlo
 * {@see FiledDppoInputs} (totéž volá převod z PREMIER). Náhled ({@see preview()}) nic
 * neukládá: ukáže navržené vstupy, dosavadní vstupy přiznání a porovnání výpočtu
 * s navrženými vstupy proti podání, rozdělené na řádky spočtené z účetnictví a na řádky
 * ze vstupů. Převzetí ({@see apply()}) vstupy uloží přes {@see TaxReturnService::saveInputs()}
 * (stejná sanitizace a kontrola verze jako ruční uložení) a zapíše do evidence ztrát
 * ztrátu vzniklou v roce podání a ztrátu uplatněnou na ř. 230.
 *
 * Finální přiznání se nikdy nemění. Rozpracované se přepíše jen na výslovné přání
 * (`$replaceDraft`); přepíšou se jen vstupy, které převzetí vlastní ({@see OWNED_KEYS}),
 * ostatní (lhůta, účet pro přeplatek, poznámky…) zůstanou.
 */
final class FiledDppoImporter
{
    /** Vstupy přiznání, které převzetí nastaví (nebo vynuluje, když je podání nemá). */
    public const OWNED_KEYS = [
        'manual_increase_items', 'manual_decrease_items', 'loss_carryforward', 'rnd_deduction',
        'education_deduction', 'donations', 'donation_items', 'disabled_employees_avg',
        'disabled_employees_severe_avg', 'stopped_execution_credit',
        'rnd_periods', 'education_periods', 'rnd_group', 'foreign_tax_full', 'foreign_tax_states',
        'partner_education', 'partner_rnd', 'partner_credits', 'return_type',
    ];

    /** Řádky spočtené z účetnictví a karet majetku; rozdíl na nich převzetí neřeší. */
    public const ACCOUNTING_LINES = [10, 40, 50, 150, 160];

    /** Mezisoučty a výsledné řádky; rozdíl na nich je jen důsledkem rozdílu jinde. */
    public const DERIVED_LINES = [70, 170, 200, 220, 250, 270, 290, 310, 320, 330, 333, 334, 335, 340, 360];

    public const TEXTS = [
        'line' => 'Úprava základu z podaného přiznání (ř. %s)',
        'line40' => 'Nedaňové výdaje z podaného přiznání nad nedaňové účty (ř. 40)',
        'line40_travel' => 'Vrácení PHM do základu u paušálu na dopravu (ř. 40 z podaného přiznání)',
        'travel' => 'Paušální výdaj na dopravu (§ 24 odst. 2 písm. zt), ř. 112 z podaného přiznání',
    ];

    /** Atributy mimo řádky II. oddílu, které jsou jen informativní (převzetí je nepotřebuje). */
    private const INFORMATIVE_EXTRA = ['kc_ii_220', 'kc_ii320_330', 'kc_ii270_280', 'kc_ii_332'];

    /** Převzetí před určením roku podle účetního období zapsalo hospodářský rok pod rok jeho konce. */
    public const ALREADY_TAKEN = 'Podání za stejné období už je převzaté i do jiného roku. Zrušte tam převzetí, jinak se ztráta uplatní dvakrát. Rok: ';
    public const DUPLICATE_LOSS = 'Toto období už má zapsanou ztrátu nebo její uplatnění v jiném roce. Před převzetím zrušte převzetí v původním přiznání, u finálního ho nejdřív vraťte do rozpracovaného. Rok: ';
    public const TYPE_UNSUPPORTED = 'Podání má typ přiznání (položka 04), který aplikace nesestavuje. Další přiznání za toto období podejte v portálu EPO. Typ v podání: ';
    public const CANCEL_MISSING = 'Toto přiznání nemá vstupy převzaté z podání.';
    public const CANCEL_FINAL = 'Přiznání je finální. Nejdřív ho vraťte do rozpracovaného stavu, potom převzetí zrušte.';
    /** Začátek hlášení, že evidence ztrát uplatnění podle podání celé nepokrývá. */
    public const LOSS_NOT_COVERED = 'Podání uplatňuje na ř. 230 ztrátu ';
    private const REPLACED = 'Pozdější přiložené podání má stejný začátek nebo konec období a převzít nejde, toto starší proto nemusí platit. Důvod u pozdějšího podání: ';
    public const FINAL_BLOCKED = 'Přiznání za tento rok je finální. Převzít lze jen do rozpracovaného přiznání; nejdřív ho vraťte do rozpracovaného stavu.';

    private const FORMA_VARIANT = ['B' => 'radne', 'O' => 'opravne', 'D' => 'dodatecne', 'E' => 'dodatecne'];

    public function __construct(
        private readonly DppoEpoXmlParser $parser,
        private readonly DppoReturnDataProvider $data,
        private readonly DppoReturnCalculator $calc,
        private readonly DppoReconciliationDiffBuilder $diffBuilder,
        private readonly TaxConstantsRepository $constants,
        private readonly TaxReturnRepository $returns,
        private readonly TaxReturnService $service,
        private readonly TaxLossService $losses,
        private readonly Connection $db,
    ) {}

    /**
     * Náhled převzetí: nic neukládá.
     *
     * @return array<string,mixed>
     */
    public function preview(int $supplierId, string $xml, ?int $year = null, string $variant = 'radne', int $variantSeq = 1): array
    {
        $parsed = $this->parser->parse($xml);
        // Nejdřív firma: u cizího podání by hláška o období radila založit období, které firma nemá.
        $this->assertSameCompany($supplierId, $parsed);
        [$filedYear, $periodNotice] = (new FiledDppoPeriod(new AccountingPeriodRepository($this->db)))->resolve($supplierId, $parsed['zdobd_od'], $parsed['zdobd_do']);
        if ($year !== null && $filedYear !== $year) {
            throw new TaxReturnException('reconcile_year_mismatch', sprintf(
                'Nahrané přiznání je za rok %d, ale přebíráte ho do roku %d. Nahrajte přiznání za rok %d.', $filedYear, $year, $year
            ), 422);
        }
        try {
            $const = $this->constants->forTaxPeriod((new AccountingPeriodRepository($this->db))->findByYear($supplierId, $filedYear), $filedYear);
        } catch (\OutOfRangeException $e) {
            throw new TaxReturnException('missing_tax_constants', $e->getMessage(), 422);
        }

        $row = $this->returns->find($supplierId, $filedYear, 'po', $variant, $variantSeq);
        $current = $row !== null ? (array) $row['inputs'] : [];
        $final = $row !== null && $row['status'] === 'final';
        try {
            // Na rozdíl od porovnání neplatný uložený údaj 504 nevynechává: převzetí ho nemění a uložení by ho mohlo odmítnout.
            // Zapisuje jen do konceptu, a tam jde údaj nejdřív opravit.
            [$gathered, $proposed, $notices, $result] = $this->proposal($supplierId, $filedYear, $xml, $parsed, $const, $current);
        } catch (TaxReturnException $e) {
            if (!$final) throw $e;
            $locale = Locale::current();
            throw new TaxReturnException('return_finalized', ErrorCatalog::lookup(self::FINAL_BLOCKED, $locale) . ErrorCatalog::lookup(' Výpočet navíc hlásí: ', $locale)
                . ErrorCatalog::lookup($e->getMessage(), $locale), 409, previous: $e);
        }
        $diff = $this->diffBuilder->build((array) $result['lines'], DppoReconciliationDiffBuilder::filedLines($parsed));
        $moved = DppoReconciliationDiffBuilder::movedNegativeLinesNotice($result, $diff['rows']);
        if ($moved !== null) $notices[] = $moved;
        $q = $this->db->pdo()->prepare("SELECT r.year,
            EXISTS (SELECT 1 FROM tax_losses l WHERE l.supplier_id = r.supplier_id AND l.taxpayer_type = r.taxpayer_type AND l.origin_year = r.year)
            OR EXISTS (SELECT 1 FROM tax_loss_applications a WHERE a.supplier_id = r.supplier_id AND a.taxpayer_type = r.taxpayer_type AND a.applied_year = r.year) AS has_loss
            FROM income_tax_returns r WHERE r.supplier_id = ? AND r.taxpayer_type = 'po' AND r.year <> ?
            AND JSON_VALUE(r.inputs, '$.filed_source.period_to') = ? ORDER BY r.year");
        $q->execute([$supplierId, $filedYear, $parsed['zdobd_do']]);
        $taken = $q->fetchAll(\PDO::FETCH_ASSOC);
        $lossYears = array_unique(array_column(array_filter($taken, static fn (array $r): bool => (bool) $r['has_loss']), 'year'));
        if ($taken !== []) $notices[] = ErrorCatalog::lookup(self::ALREADY_TAKEN . implode(', ', array_unique(array_column($taken, 'year'))), Locale::current());
        if ($periodNotice !== null) $notices[] = ErrorCatalog::lookup($periodNotice, Locale::current());
        $inputMismatches = 0;
        foreach ($diff['rows'] as &$r) {
            $r['kind'] = in_array($r['line'], self::ACCOUNTING_LINES, true) ? 'accounting'
                : (in_array($r['line'], self::DERIVED_LINES, true) ? 'derived' : 'input');
            if ($r['kind'] === 'input' && !$r['match']) {
                $inputMismatches++;
            }
        }
        unset($r);

        $formaVariant = self::FORMA_VARIANT[$parsed['dapdpp_forma']] ?? 'radne';
        if ($formaVariant !== $variant) {
            $notices[] = sprintf('Podání je %s přiznání, přebírá se do přiznání druhu „%s". Hodnoty dodatečného přiznání jsou plné (ne rozdílové), takže řádné přiznání převzetím dostane stav po dodatečném.',
                $this->formaLabel($parsed['dapdpp_forma']), $variant);
        }

        [$yearLoss, $appliedLoss] = $this->lossFigures($parsed);
        $blocked = $final ? self::FINAL_BLOCKED : null;
        if (!$final && $lossYears !== [] && ($yearLoss > 0 || $appliedLoss > 0)) {
            $blocked = ErrorCatalog::lookup(self::DUPLICATE_LOSS . implode(', ', $lossYears), Locale::current());
        }

        return [
            'year' => $filedYear,
            'variant' => $variant,
            'variant_seq' => $variantSeq,
            'filing' => [
                'dokument' => $parsed['dokument'],
                'dapdpp_forma' => $parsed['dapdpp_forma'],
                'verze_pis' => $parsed['verze_pis'],
                'zdobd_od' => $parsed['zdobd_od'],
                'zdobd_do' => $parsed['zdobd_do'],
                'supplier' => $parsed['supplier'],
            ],
            'current' => [
                'exists' => $row !== null,
                'status' => $row['status'] ?? null,
                'row_version' => $row !== null ? (int) $row['row_version'] : 0,
                'inputs' => $current,
            ],
            'proposed' => $proposed,
            'losses' => ['year_loss' => $yearLoss, 'applied' => $appliedLoss],
            'diff' => $diff,
            'input_mismatches' => $inputMismatches,
            'notices' => $notices,
            'blocked' => $blocked,
            'conflicts' => $this->conflicts($supplierId, array_map(intval(...), array_unique(array_column($taken, 'year'))), (string) $parsed['zdobd_do']),
        ];
    }

    /**
     * Přiznání, u kterých je potřeba převzetí zrušit, od nejnovějšího: převzetí stejného období pod jiným rokem a přiznání,
     * která ztrátu odtud už uplatnila (ztrátu s uplatněním zrušit nejde).
     *
     * @param list<int> $years
     * @return list<array{year:int,variant:string,variant_seq:int,status:string,row_version:int,filed:bool}>
     */
    private function conflicts(int $supplierId, array $years, string $periodTo): array
    {
        if ($years === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($years), '?'));
        $q = $this->db->pdo()->prepare("SELECT r.year, r.variant, r.variant_seq, r.status, r.row_version,
                JSON_VALUE(r.inputs, '$.filed_source.period_to') IS NOT NULL AS filed
            FROM income_tax_returns r
            WHERE r.supplier_id = ? AND r.taxpayer_type = 'po' AND (
                (r.year IN ({$in}) AND JSON_VALUE(r.inputs, '$.filed_source.period_to') = ?)
                OR EXISTS (SELECT 1 FROM tax_loss_applications a JOIN tax_losses l ON l.id = a.loss_id
                    WHERE l.supplier_id = r.supplier_id AND l.taxpayer_type = 'po' AND l.origin_year IN ({$in})
                      AND (a.applied_return_id = r.id OR (a.applied_return_id IS NULL AND a.applied_year = r.year))))
            ORDER BY r.year DESC, r.variant_seq DESC, r.id DESC");
        $q->execute([$supplierId, ...$years, $periodTo, ...$years]);

        return array_map(static fn (array $r): array => [
            'year' => (int) $r['year'],
            'variant' => (string) $r['variant'],
            'variant_seq' => (int) $r['variant_seq'],
            'status' => (string) $r['status'],
            'row_version' => (int) $r['row_version'],
            'filed' => (bool) $r['filed'],
        ], $q->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Zruší převzetí podání: z rozpracovaného přiznání odebere vstupy, které převzetí vlastní, a z evidence ztrát
     * ztrátu a uplatnění zapsané tímto přiznáním. Zálohy předvyplněné z banky zůstanou.
     *
     * @return array{year:int,variant:string,variant_seq:int,row_version:int}
     */
    public function cancel(int $supplierId, int $year, string $variant, int $variantSeq, int $expectedRowVersion): array
    {
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $year, $variant, $variantSeq, $expectedRowVersion): array {
            if ($this->service->isNonprofit($supplierId, $year, 'po')) {
                (new \MyInvoice\Service\Property\Payments\PaymentLocks($this->db))->acquire($supplierId);
            }
            $this->losses->lockNativeContext($supplierId, 'po');
            $row = $this->returns->find($supplierId, $year, 'po', $variant, $variantSeq, true);
            if ($row === null || (int) $row['row_version'] !== $expectedRowVersion) {
                throw new TaxReturnException('version_conflict', 'Přiznání se změnilo. Načtěte ho znovu.', 409);
            }
            $inputs = (array) $row['inputs'];
            if (!isset($inputs['filed_source'])) {
                throw new TaxReturnException('filed_import_missing', self::CANCEL_MISSING, 409);
            }
            if ($row['status'] !== 'draft') {
                throw new TaxReturnException('return_finalized', self::CANCEL_FINAL, 409);
            }
            foreach ([...self::OWNED_KEYS, 'filed_source'] as $key) {
                unset($inputs[$key]);
            }
            if (!isset($inputs['tax_paid_advances_auto'])) {
                unset($inputs['tax_paid_advances']);
            }
            $finals = array_filter($this->returns->listVariants($supplierId, $year, 'po'), static fn (array $v): bool => $v['status'] === 'final');
            $this->losses->releaseFiledImport($supplierId, $year, (int) $row['id'], $finals === []);
            $updated = $this->returns->updateInputs($supplierId, $year, 'po', $inputs, $expectedRowVersion, $variant, $variantSeq);
            if ($updated === null) {
                throw new TaxReturnException('version_conflict', 'Přiznání se změnilo. Načtěte ho znovu.', 409);
            }

            return ['year' => $year, 'variant' => $variant, 'variant_seq' => (int) $updated['variant_seq'], 'row_version' => (int) $updated['row_version']];
        });
    }

    /**
     * Vstupy navržené z podání a výpočet s nimi.
     *
     * @return array{array<string,mixed>,array<string,mixed>,list<string>,array<string,mixed>} podklady, vstupy, hlášení, výsledek
     */
    private function proposal(int $supplierId, int $year, string $xml, array $parsed, array $const, array $current): array
    {
        $gathered = $this->data->gather($supplierId, $year, $current);
        $notices = [];
        $proposed = $this->proposedInputs($parsed, $gathered, $const, $current, $notices);
        $filedType = $parsed['typ_dapdpp'];
        if (in_array($filedType, DppoReturnType::CHOICES, true)) {
            // Typ A má přiznání i bez volby; uložit ho má smysl jen tam, kde by aplikace zvolila jiný nebo se ptala.
            $automatic = (new DppoReturnType($this->db))->resolve($supplierId, $gathered['period'], []);
            if ($filedType !== $automatic['code'] || $automatic['needs_choice']) {
                $proposed['return_type'] = $filedType;
            }
        } elseif ($filedType !== '') {
            $notices[] = ErrorCatalog::lookup(self::TYPE_UNSUPPORTED . $filedType . ' (' . TaxpayerTypeCodebook::returnTypeLabel($filedType) . ')', Locale::current());
        }
        $proposed['filed_source'] = [
            'forma' => $parsed['dapdpp_forma'],
            'verze_pis' => $parsed['verze_pis'],
            'period_to' => (string) ($parsed['zdobd_do'] ?? ''),
            'file_sha1' => sha1($xml),
            'year' => $year,
            'imported_at' => date('Y-m-d\TH:i:s'),
        ];
        $manual = [];
        if ($gathered['accounting_decree'] === '504') {
            $manual = [...($proposed['manual_increase_items'] ?? []), ...($proposed['manual_decrease_items'] ?? [])];
            unset($proposed['manual_increase_items'], $proposed['manual_decrease_items']);
        }
        $result = $this->calc->compute($gathered, $proposed, $const);
        if ($manual !== []) {
            $values = array_column($result['lines'], 'value', 'line');
            foreach ($manual as $item) {
                $line = $item['line'];
                if ((float) ($values[$line] ?? 0) !== (float) $parsed['lines'][$line]) {
                    throw NonprofitDppoComputation::manualItemsUnsupported();
                }
            }
        }
        return [$gathered, $proposed, $notices, $result];
    }

    /**
     * Převezme podání do rozpracovaného přiznání a do evidence ztrát.
     *
     * @return array<string,mixed> náhled + `status` (created|replaced|kept) a hlášení evidence ztrát
     */
    public function apply(
        int $supplierId,
        string $xml,
        ?int $userId,
        ?int $year = null,
        string $variant = 'radne',
        int $variantSeq = 1,
        bool $replaceDraft = false,
        bool $registerLosses = true,
        ?int $expectedRowVersion = null,
    ): array {
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $xml, $userId, $year, $variant, $variantSeq, $replaceDraft, $registerLosses, $expectedRowVersion): array {
            $this->losses->lockNativeContext($supplierId, 'po');
            $preview = $this->preview($supplierId, $xml, $year, $variant, $variantSeq);
            if ($preview['blocked'] !== null) {
                throw new TaxReturnException($preview['current']['status'] === 'final' ? 'return_finalized' : 'filed_loss_duplicate', $preview['blocked'], 409);
            }
            if ($expectedRowVersion !== null && $expectedRowVersion !== $preview['current']['row_version']) {
                throw new TaxReturnException('version_conflict', 'Přiznání se změnilo. Načtěte ho znovu.', 409);
            }
            $filedYear = (int) $preview['year'];
            $status = 'created';
            if ($preview['current']['exists']) {
                if (!$replaceDraft) {
                    $preview['status'] = 'kept';
                    $preview['notices'][] = 'Rozpracované přiznání za tento rok už existuje, vstupy se nepřepsaly.';
                    return $preview;
                }
                $status = 'replaced';
            }
            $this->service->saveInputs($supplierId, $filedYear, 'po', (array) $preview['proposed'], (int) $preview['current']['row_version'], $userId, $variant, $variantSeq);
            $preview['status'] = $status;

            if ($registerLosses) {
                $preview['notices'] = array_merge($preview['notices'], $this->registerLossesInTransaction(
                    $supplierId, $filedYear, $preview['losses']['year_loss'], $preview['losses']['applied'], $variant, $variantSeq
                ));
            }
            return $preview;
        });
    }

    /**
     * Ztráta vzniklá v roce podání a uplatněná na ř. 230 do evidence ztrát. Rok, jehož
     * přiznání je v MyÚčtu finální, má evidenci z vlastního výpočtu a nemění se.
     *
     * @return list<string> hlášení pro uživatele
     */
    public function registerLosses(int $supplierId, int $year, float $yearLoss, float $appliedLoss): array
    {
        return (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(function () use ($supplierId, $year, $yearLoss, $appliedLoss): array {
            $this->losses->lockNativeContext($supplierId, 'po');
            return $this->registerLossesInTransaction($supplierId, $year, $yearLoss, $appliedLoss);
        });
    }

    private function registerLossesInTransaction(int $supplierId, int $year, float $yearLoss, float $appliedLoss, string $variant = 'radne', int $variantSeq = 1): array
    {
        foreach ($this->returns->listVariants($supplierId, $year, 'po') as $v) {
            if (($v['status'] ?? '') === 'final') {
                return [sprintf('Evidence daňových ztrát za rok %d se nemění: přiznání za tento rok je v MyÚčtu finální.', $year)];
            }
        }
        $notices = [];
        $available = (float) ($this->losses->card($supplierId, $year, 'po')['available_total'] ?? 0.0);
        if ($appliedLoss > $available + 0.005) {
            $notices[] = sprintf(
                self::LOSS_NOT_COVERED . '%s Kč, evidence ztrát ale k roku %d eviduje k uplatnění jen %s Kč. Převezměte nejdřív přiznání roku, ve kterém ztráta vznikla, nebo ztrátu doplňte do evidence (CLI tax-return-import.php --loss=ROK:ČÁSTKA). Uplatnění se zapsalo jen do výše evidované ztráty.',
                number_format($appliedLoss, 0, ',', ' '), $year, number_format($available, 0, ',', ' ')
            );
        }
        $returnId = $this->returns->find($supplierId, $year, 'po', $variant, $variantSeq)['id'] ?? null;
        try {
            $this->losses->reconcileFinalize($supplierId, 'po', $year, $yearLoss, $appliedLoss, $returnId !== null ? (int) $returnId : null);
        } catch (\DomainException $e) {
            $notices[] = $e->getMessage();
            return $notices;
        }
        if ($yearLoss > 0.0) {
            $notices[] = sprintf('Do evidence ztrát zapsána daňová ztráta roku %d: %s Kč.', $year, number_format($yearLoss, 0, ',', ' '));
        }
        if (min($appliedLoss, $available) > 0.0) {
            $notices[] = sprintf('Do evidence ztrát zapsáno uplatnění ztráty v roce %d: %s Kč.', $year, number_format(min($appliedLoss, $available), 0, ',', ' '));
        }
        return $notices;
    }

    /**
     * Pro hromadné převzetí: za každý rok firmy poslední podání, roky vzestupně. Podání, jehož období nejde určit, se vždy
     * vrací s důvodem a ostatní roky nezastaví. Volat až ve chvíli, kdy má firma založená účetní období.
     *
     * @template T of array{filing:FiledDppoFiling}
     * @param list<T> $entries
     * @param (callable(T):string)|null $tieBreak poslední kritérium při shodě formy i data (typicky jméno souboru)
     * @return array{0:array<int,T>,1:list<array{entry:T,reason:string}>,2:array<int,string>} podání po letech, odmítnutá, upozornění k období po letech
     */
    public function latestPerYear(int $supplierId, array $entries, string $ic, ?callable $tieBreak = null): array
    {
        $key = static fn (array $e): array => [...$e['filing']->rank(), $tieBreak !== null ? $tieBreak($e) : ''];
        // Dvě řádná podání se nenahrazují, jméno souboru rozhoduje jen mezi opravnými nebo dodatečnými.
        $newer = static fn (array $a, array $b): bool => $a['filing']->forma === 'B' ? $a['filing']->rank() > $b['filing']->rank() : $key($a) > $key($b);
        $entries = array_filter($entries, static fn (array $e): bool => $e['filing']->belongsTo($ic));
        usort($entries, static fn (array $a, array $b): int => $key($b) <=> $key($a));

        $period = new FiledDppoPeriod(new AccountingPeriodRepository($this->db));
        $byYear = $failed = $notices = [];
        foreach ($entries as $entry) {
            try {
                [$year, $notice] = $period->resolve($supplierId, $entry['filing']->periodFrom, $entry['filing']->periodTo);
                if (!isset($byYear[$year])) {
                    $byYear[$year] = $entry;
                    $notices[$year] = $notice;
                }
            } catch (TaxReturnException $e) {
                $failed[] = ['entry' => $entry, 'reason' => $e->getMessage()];
            }
        }
        // Odmítnuté podání mohlo vybrané přiznání nahradit: opravné i dodatečné sdílí začátek nebo konec období, druhé datum
        // může být překlep. Rok se pak nepřevezme vůbec, údaje staršího podání už nemusí platit. Podání bez obou dat žádný
        // rok neurčuje: jen se vypíše, jinak by jediný vadný soubor zastavil převzetí všech let.
        foreach ($failed as $refused) {
            foreach ($byYear as $year => $entry) {
                $mine = $entry['filing'];
                $theirs = $refused['entry']['filing'];
                if ($newer($refused['entry'], $entry) && (($mine->periodFrom === $theirs->periodFrom) || ($mine->periodTo === $theirs->periodTo))) {
                    $failed[] = ['entry' => $entry, 'reason' => self::REPLACED . $refused['reason']];
                    unset($byYear[$year], $notices[$year]);
                }
            }
        }
        ksort($byYear);

        return [$byYear, $failed, array_filter($notices)];
    }

    /**
     * @param array<string,mixed> $parsed
     * @param array<string,mixed> $gathered
     * @param array<string,mixed> $const
     * @param array<string,mixed> $current
     * @param list<string> $notices
     * @return array<string,mixed>
     */
    private function proposedInputs(array $parsed, array $gathered, array $const, array $current, array &$notices): array
    {
        $lines = (array) $parsed['lines'];
        $appendix = (array) ($parsed['appendix'] ?? []);
        $travel = false;
        foreach ((array) ($appendix[FiledDppoInputs::TRAVEL_LINE] ?? []) as $text) {
            $travel = $travel || DppoReturnCalculator::looksLikeFlatRateTravel((string) $text);
        }
        $built = FiledDppoInputs::build($lines, DppoReturnCalculator::accountingAdjustments($gathered), $travel, self::TEXTS, (float) ($parsed['advances_paid'] ?? 0), ReconciliationTolerance::FILING_ROUNDING);

        foreach ($built['shortfalls'] as $line => $s) {
            $notices[] = sprintf(match ($line) {
                40 => 'Část ř. 40 spočtená z účetnictví (nedaňové účty a rozdíl zůstatkových cen vyřazeného majetku, %s Kč) je vyšší než ř. 40 podání (%s Kč), z ř. 40 se nic nepřevzalo. Zkontrolujte daňovou uznatelnost účtů a vyřazení majetku; chybí-li podání část ř. 40, doplňte ji ručně.',
                FiledDppoInputs::TRAVEL_LINE => 'Rozpuštění nedaňových rezerv a opravných položek podle deníku (%s Kč) je vyšší než ř. 112 podání (%s Kč), z ř. 112 se nic nepřevzalo. Zkontrolujte daňovou uznatelnost účtů 554 a 559.',
                default => 'Rozdíl zůstatkových cen vyřazeného majetku podle karet (%s Kč) je vyšší než ř. 160 podání (%s Kč). Zkontrolujte vyřazení majetku.',
            }, number_format($s['computed'], 2, ',', ' '), number_format($s['filed'], 2, ',', ' '));
        }

        $inputs = $current;
        foreach (self::OWNED_KEYS as $key) {
            unset($inputs[$key]);
        }
        $imported = $built['inputs'] + $this->deductionInputs((array) ($parsed['deductions'] ?? []), $notices)
            + $this->foreignInputs($parsed, $current, $notices) + $this->partnerInputs($parsed, $notices);
        foreach (['manual_increase_items', 'manual_decrease_items'] as $key) {
            if (isset($imported[$key])) {
                $imported[$key] = array_map(fn (array $item): array => $this->withAppendixText($item, $appendix), $imported[$key]);
            }
        }
        if (!isset($imported['tax_paid_advances']) && isset($current['tax_paid_advances'])) {
            // Podání zálohy neuvádí (kc_v_1 prázdné): zálohy spárované z banky zůstanou.
            $imported['tax_paid_advances'] = $current['tax_paid_advances'];
        }
        $inputs = array_merge($inputs, $imported, $this->credits($parsed, (float) ($lines[300] ?? 0), $const, $notices));

        $unsupported = [];
        foreach ((array) $parsed['extra'] as $attr => $e) {
            if (!in_array($attr, self::INFORMATIVE_EXTRA, true) && (float) ($e['value'] ?? 0) !== 0.0) {
                $unsupported[] = $attr . ' = ' . number_format((float) $e['value'], 0, ',', ' ');
            }
        }
        if ($unsupported !== []) {
            $notices[] = 'Podání má vyplněné údaje, které převzetí do vstupů nepřenáší (doplňte je v přiznání ručně): ' . implode(', ', $unsupported) . '.';
        }
        return $inputs;
    }

    /**
     * Zápočet zahraniční daně z tabulky I a jejích samostatných příloh. Ř. 210 a 331 podání
     * rozepisuje jen volným textem, proto je doplní uživatel; už zadaný rozpis zůstane.
     *
     * @param array<string,mixed> $parsed
     * @param array<string,mixed> $current
     * @param list<string> $notices
     * @return array<string,mixed>
     */
    private function foreignInputs(array $parsed, array $current, array &$notices): array
    {
        $lines = (array) $parsed['lines'];
        $entered = DppoForeignIncome::inputs(array_intersect_key($current, array_flip(['foreign_exempt_items', 'separate_base_items'])));
        $separate = DppoForeignIncome::separate($entered)['base'] ?? 0.0;
        foreach ([210 => DppoForeignIncome::exempt($entered), 331 => $separate] as $line => $have) {
            $filed = (float) ($lines[$line] ?? 0);
            if (abs($filed - $have) >= 1.0) {
                $notices[] = sprintf('Podání má na ř. %d částku %s Kč. Její rozpis po státech se nepřevzal, doplňte ho v přiznání v části Zahraniční příjmy a samostatný základ daně.',
                    $line, number_format($filed, 0, ',', ' '));
            }
        }
        try {
            return DppoForeignIncome::inputs((array) ($parsed['foreign_tax'] ?? []));
        } catch (TaxReturnException $e) {
            $notices[] = 'Doplňte v přiznání zápočet daně zaplacené v zahraničí. ' . $e->getMessage();
            return [];
        }
    }

    /** Příloha č. 4 komanditní společnosti: podíly na nárocích se převezmou, podíl na zisku a zahraniční příjmy ne. */
    private function partnerInputs(array $parsed, array &$notices): array
    {
        $shares = $parsed['partner_appendix'] ?? null;
        if ($shares === null) {
            return [];
        }
        $notice = 'Podání obsahuje přílohu č. 4 komanditní společnosti. Doplňte v přiznání podíl komplementářů na zisku a ověřte ř. 1, 2, 5 a 9 přílohy.';
        if (($parsed['dokument'] ?? '') !== 'D10') {
            $notices[] = $notice . ' Podíly komplementářů na odpočtech a slevách se z tohoto vzoru nepřevzaly.';
            return [];
        }
        try {
            $inputs = DppoDeductionAppendix::inputs($shares);
            $notices[] = $notice;
            return $inputs;
        } catch (TaxReturnException $e) {
            $notices[] = $notice . ' Podíly na odpočtech a slevách se nepřevzaly: ' . $e->getMessage();
            return [];
        }
    }

    private function deductionInputs(array $filed, array &$notices): array
    {
        $inputs = [];
        foreach ([
            'rnd_periods' => 'odpočet na podporu výzkumu a vývoje',
            'education_periods' => 'odpočet na podporu odborného vzdělávání',
            'rnd_group' => 'odpočtový celek',
        ] as $key => $label) {
            if (empty($filed[$key])) {
                continue;
            }
            try {
                $inputs += DppoDeductionAppendix::inputs([$key => $filed[$key]]);
            } catch (TaxReturnException $e) {
                $notices[] = "Doplňte v přiznání chybějící údaje pro {$label}. " . $e->getMessage();
            }
        }
        return $inputs;
    }

    /**
     * Slevy § 35 (ř. 300) z tabulky H: zaměstnanci se zdravotním postižením se převedou
     * na průměrný přepočtený počet (výpočet slevu spočte z konstanty roku), zastavená
     * exekuce přímo částkou.
     *
     * @param array<string,mixed> $parsed
     * @param array<string,mixed> $const
     * @param list<string> $notices
     * @return array<string,float>
     */
    private function credits(array $parsed, float $line300, array $const, array &$notices): array
    {
        $credits = (array) ($parsed['credits'] ?? []);
        $out = [];
        $perDisabled = (float) ($const['disabled_employee_credit'] ?? 0);
        $perSevere = (float) ($const['disabled_employee_credit_severe'] ?? 0);
        $f1 = (float) ($credits['kc_dpp_f1'] ?? 0);
        $f2 = (float) ($credits['kc_dpp_f2'] ?? 0);
        $f3 = (float) ($credits['kc_dpp_f3'] ?? 0);
        if ($f1 > 0.0 && $perDisabled > 0.0) {
            $out['disabled_employees_avg'] = round($f1 / $perDisabled, 4);
        }
        if ($f2 > 0.0 && $perSevere > 0.0) {
            $out['disabled_employees_severe_avg'] = round($f2 / $perSevere, 4);
        }
        if ($f3 > 0.0) {
            $out['stopped_execution_credit'] = round($f3, 2);
        }
        if ($line300 > 0.0 && $f1 + $f2 + $f3 <= 0.0 && $perDisabled > 0.0) {
            // Bez rozpisu tabulky H je nejčastější sleva na zaměstnance se zdravotním
            // postižením (§ 35 odst. 1 písm. a); přepočtený počet může být i desetinný.
            $out['disabled_employees_avg'] = round($line300 / $perDisabled, 4);
            $notices[] = sprintf('Podání uplatňuje slevu na dani %s Kč (ř. 300) bez rozpisu v tabulce H. Převzata jako sleva na zaměstnance se zdravotním postižením (přepočtený počet %s); jde-li o těžší postižení nebo zastavenou exekuci, opravte ji v přiznání.',
                number_format($line300, 0, ',', ' '), rtrim(rtrim(number_format($out['disabled_employees_avg'], 4, ',', ''), '0'), ','));
        }
        return $out;
    }

    /**
     * Text položky ze zvláštní přílohy podání, když má řádek právě jeden záznam.
     *
     * @param array<string,mixed> $item
     * @param array<int,list<string>> $appendix
     * @return array<string,mixed>
     */
    private function withAppendixText(array $item, array $appendix): array
    {
        $line = (int) ($item['line'] ?? 0);
        $texts = (array) ($appendix[$line] ?? []);
        if (count($texts) === 1 && empty($item['kind'])) {
            $item['text'] = mb_substr(trim((string) $texts[0]) . ' (ř. ' . $line . ' z podaného přiznání)', 0, 255);
        }
        return $item;
    }

    /**
     * Ztráta vzniklá v roce (záporný základ ř. 220, bez něj ř. 200) a ztráta uplatněná (ř. 230).
     *
     * @param array<string,mixed> $parsed
     * @return array{0:float,1:float}
     */
    private function lossFigures(array $parsed): array
    {
        $base = isset($parsed['extra']['kc_ii_220'])
            ? (float) $parsed['extra']['kc_ii_220']['value']
            : (float) ($parsed['lines'][200] ?? 0);
        return [$base < 0.0 ? round(-$base, 2) : 0.0, round(max(0.0, (float) ($parsed['lines'][230] ?? 0)), 2)];
    }

    /** @param array<string,mixed> $parsed */
    private function assertSameCompany(int $supplierId, array $parsed): void
    {
        $stmt = $this->db->pdo()->prepare('SELECT ic FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $ic = $stmt->fetchColumn();
        if ($ic === false) {
            throw new TaxReturnException('supplier_not_found', 'Firma nenalezena.', 404);
        }
        $filedIc = trim((string) ($parsed['supplier']['ic'] ?? ''));
        $ic = trim((string) $ic);
        if (DppoReconciliationService::isOtherCompany($filedIc, $ic)) {
            throw new TaxReturnException('filed_other_company', DppoReconciliationService::OTHER_COMPANY . $filedIc . ' / ' . $ic, 422);
        }
    }

    private function formaLabel(string $forma): string
    {
        return match ($forma) {
            'O' => 'opravné',
            'D', 'E' => 'dodatečné',
            default => 'řádné',
        };
    }
}
