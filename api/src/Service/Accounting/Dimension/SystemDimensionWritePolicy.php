<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Dimension;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingFrameworkRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\PostingException;
use PDO;

final class SystemDimensionWritePolicy
{
    public function __construct(private readonly Connection $db) {}

    public function lockPeriods(int $supplierId): void
    {
        (new DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
    }

    public function lockContext(int $supplierId): void
    {
        try { (new \MyInvoice\Service\Property\PropertyCatalog($this->db))->lockContext($supplierId); }
        catch (\MyInvoice\Service\Property\PropertyException $e) { throw new PostingException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details); }
    }

    private function propertyAssignments(int $supplierId, array $lines, ?string $date, array $previousLines): void
    {
        try {
            $policy = new \MyInvoice\Service\Property\PropertyDimensionPolicy($this->db);
            $date === null ? $policy->assertStructural($supplierId, $lines, $previousLines) : $policy->assertAccountingDate($supplierId, $date, $lines, $previousLines);
        } catch (\MyInvoice\Service\Property\PropertyException $e) { throw new PostingException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details); }
    }

    /**
     * Povinné typy, které řádkům chyběly ve výchozím stavu, takže jim smějí chybět dál ({@see assertJournal()}, `$keptEmpty`).
     * Výchozí stav určuje volající: při uložení dokladu řádky před ním, při vrácení hromadné akce snímek před akcí.
     * Předat smí jen řádky, na které se výjimka vztahuje; řádek, který ve výchozím stavu není, ji nedostane.
     *
     * @param array<int,array<int,mixed>> $baseline řádek => typ => hodnota nebo rozpad ve výchozím stavu
     * @param array<int,mixed> $types typy, u kterých se výjimka připouští (klíč = id typu)
     * @return array<int,array<int,true>> řádek => typy
     */
    public static function missingInBaseline(array $baseline, array $types): array
    {
        $types = array_fill_keys(array_keys($types), true);
        return array_filter(array_map(static fn (array $had): array => array_diff_key($types, $had), $baseline));
    }

    /** @param array<int,array<int,true>> $keptEmpty viz {@see missingInBaseline()} */
    public function assertJournal(array $header, array $lines, array $previousLines = [], array $keptEmpty = []): void
    {
        $context = $header['issuance_posting_batch_context'] ?? null;
        if ($context !== null && !$context instanceof \MyInvoice\Service\Property\Charges\Issuance\IssuancePostingBatchContext) {
            throw new \LogicException('Invalid issuance posting batch capability.');
        }
        $this->assertJournalCore($header, $lines, $previousLines, keptEmpty: $keptEmpty);
        $context?->assertJournalAfterCore($this->db, $header, $lines, $previousLines);
    }

    public function assertPropertyPaymentCarrierJournal(array $header, array $lines, \MyInvoice\Service\Property\Payments\PaymentHistoricalCarrierProof $proof): void
    {
        $this->assertJournalCore($header, $lines, [], $proof);
    }

    public function assertPropertyServiceSettlementJournal(array $header,array $lines,\MyInvoice\Service\Property\Services\Settlement\SettlementHistoricalCarrierProof $proof):void
    {
        $this->assertJournalCore($header,$lines,[],settlement:$proof);
    }

    public function assertPropertyFunding(array $header,array $lines,\MyInvoice\Service\Property\Funds\FundingProof $proof):void
    {$this->assertJournalCore($header,$lines,[],funding:$proof);}
    public function assertPropertyServiceLifecycle(array $header,array $lines,\MyInvoice\Service\Property\Services\Settlement\ServiceLifecycleProof $proof):void
    {$this->assertJournalCore($header,$lines,[],lifecycle:$proof);}

    public function assertPropertyOpening(array $header,array $lines,\MyInvoice\Service\Property\Opening\OpeningOwnerProof $proof,string $part):void
    {
        $this->assertJournalCore($header,$lines,[],null,null,null,null,$proof,$part);
    }

    public function assertClosingCarry(\MyInvoice\Service\Accounting\Closing\ClosingCarryJournalProof|\MyInvoice\Service\Accounting\Conversion\FrameworkConversionJournalProof $proof): void
    {
        $this->assertJournalCore($proof->header, $proof->lines, [], null, $proof);
    }

    public function assertLegalClosing(\MyInvoice\Service\Accounting\Closing\ClosingLegal504Proof $proof): void
    {
        $this->assertJournalCore($proof->header, $proof->lines, [], null, null, $proof);
    }

    public function assertAssetReserveCorrection(\MyInvoice\Service\Accounting\Closing\AssetReserveCorrection504Proof $proof): void
    {
        $this->assertJournalCore($proof->header, $proof->lines, [], null, null, $proof);
    }

    public function assertDeferredTax504(\MyInvoice\Service\Accounting\Closing\DeferredTax504Proof $proof): void
    {
        $this->assertJournalCore($proof->header, $proof->lines, [], null, null, $proof);
    }

    public function assertFx504(\MyInvoice\Service\Accounting\Closing\Fx504JournalProof $proof): void
    {
        $this->assertJournalCore($proof->header, $proof->lines, [], null, null, null, $proof);
    }

    public function assertNonprofitCapital(array $header,array $lines,\MyInvoice\Service\Nonprofit\Capital\CapitalJournalProof $proof):void
    {$this->assertJournalCore($header,$lines,[],capital:$proof);}

    private function assertJournalCore(array $header, array $lines, array $previousLines, ?\MyInvoice\Service\Property\Payments\PaymentHistoricalCarrierProof $proof = null, \MyInvoice\Service\Accounting\Closing\ClosingCarryJournalProof|\MyInvoice\Service\Accounting\Conversion\FrameworkConversionJournalProof|null $closingCarry = null, \MyInvoice\Service\Accounting\Closing\ClosingLegal504Proof|\MyInvoice\Service\Accounting\Closing\AssetReserveCorrection504Proof|\MyInvoice\Service\Accounting\Closing\DeferredTax504Proof|null $assetCarry = null, ?\MyInvoice\Service\Accounting\Closing\Fx504JournalProof $fx = null, ?\MyInvoice\Service\Property\Opening\OpeningOwnerProof $opening = null, string $openingPart = 'journal', ?\MyInvoice\Service\Property\Services\Settlement\SettlementHistoricalCarrierProof $settlement = null, ?\MyInvoice\Service\Property\Services\Settlement\ServiceLifecycleProof $lifecycle = null, ?\MyInvoice\Service\Property\Funds\FundingProof $funding = null, ?\MyInvoice\Service\Nonprofit\Capital\CapitalJournalProof $capital = null, array $keptEmpty = []): void
    {
        if($capital===null)\MyInvoice\Service\Nonprofit\Capital\CapitalUseGuard::assertGenericInsert($header);
        $carried = $capital?->indices($this->db,$header,$lines) ?? $funding?->indices($this->db,$header,$lines) ?? $lifecycle?->indices($this->db,$header,$lines) ?? $settlement?->indices($this->db,$header,$lines) ?? $opening?->indices($this->db,$header,$lines,$openingPart) ?? $assetCarry?->indices($this->db, $header, $lines) ?? $closingCarry?->indices($this->db, $header, $lines) ?? $proof?->indices($this->db, $header, $lines) ?? [];
        $fxRetained = $fx?->assignments($this->db, $header, $lines) ?? [];
        $supplierId = (int) $header['supplier_id'];
        $this->lockJournalPeriod($header);
        (new \MyInvoice\Service\Accounting\Conversion\FrameworkConversionUseGuard($this->db))->assertGenericJournal($header);
        if($opening===null)(new \MyInvoice\Service\Property\Opening\OpeningUseGuard($this->db))->assertGenericJournal($header);
        foreach ($lines as $line) {
            if (($line['dimensions'] ?? []) !== [] || ($line['dimension_splits'] ?? []) !== []) {
                try { (new \MyInvoice\Service\Property\PropertyCatalog($this->db))->lockAccountingContext($supplierId); }
                catch (\MyInvoice\Service\Property\PropertyException $e) { throw new PostingException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details); }
                break;
            }
        }
        if($capital!==null){
            (new \MyInvoice\Service\Property\PropertyDimensionPolicy($this->db))->assertNonprofitCapitalJournal($header,$lines,$capital);
        } elseif($funding!==null){
            (new \MyInvoice\Service\Property\PropertyDimensionPolicy($this->db))->assertFundingJournal($header,$lines,$funding);
        } elseif($lifecycle!==null){
            (new \MyInvoice\Service\Property\PropertyDimensionPolicy($this->db))->assertServiceLifecycleJournal($header,$lines,$lifecycle);
        } elseif ($settlement !== null) {
            try { (new \MyInvoice\Service\Property\PropertyDimensionPolicy($this->db))->assertServiceSettlementJournal($header,$lines,$settlement); }
            catch (\MyInvoice\Service\Property\PropertyException $e) { throw new PostingException($e->errorCode,$e->getMessage(),$e->httpStatus,$e->details); }
        } elseif ($opening !== null) {
            (new \MyInvoice\Service\Property\PropertyDimensionPolicy($this->db))->assertOpeningJournal($header,$lines,$opening,$openingPart);
        } elseif ($fx !== null) {
            try { (new \MyInvoice\Service\Property\PropertyDimensionPolicy($this->db))->assertFx504Journal($header, $lines, $fx); }
            catch (\MyInvoice\Service\Property\PropertyException $e) { throw new PostingException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details); }
        } elseif ($assetCarry !== null) {
            try {
                $policy = new \MyInvoice\Service\Property\PropertyDimensionPolicy($this->db);
                $assetCarry instanceof \MyInvoice\Service\Accounting\Closing\ClosingLegal504Proof
                    ? $policy->assertLegalClosingJournal($header, $lines, $assetCarry)
                    : ($assetCarry instanceof \MyInvoice\Service\Accounting\Closing\DeferredTax504Proof
                        ? $policy->assertDeferredTax504Journal($header, $lines, $assetCarry)
                        : $policy->assertAssetReserveCorrectionJournal($header, $lines, $assetCarry));
            } catch (\MyInvoice\Service\Property\PropertyException $e) { throw new PostingException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details); }
        } elseif ($closingCarry !== null) {
            try { (new \MyInvoice\Service\Property\PropertyDimensionPolicy($this->db))->assertClosingCarryJournal($header, $lines, $closingCarry); }
            catch (\MyInvoice\Service\Property\PropertyException $e) { throw new PostingException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details); }
        } elseif ($proof === null) {
            $this->propertyAssignments($supplierId, $lines, (string) $header['entry_date'], $previousLines);
        } else {
            try { (new \MyInvoice\Service\Property\PropertyDimensionPolicy($this->db))->assertPaymentCarrierJournal($header, $lines, $proof); }
            catch (\MyInvoice\Service\Property\PropertyException $e) { throw new PostingException($e->errorCode, $e->getMessage(), $e->httpStatus, $e->details); }
        }
        $types = $this->types($supplierId, $lines);
        if ($types === [] || !$this->is504($supplierId, (string) $header['entry_date'])) {
            return;
        }
        // Převzetí z dokladu (časové rozlišení) se ověřuje až tady: jen 504 se systémovými typy
        // uzavřenou hodnotu odmítá, jinde by důkaz jen zbytečně zamykal zdrojové řádky.
        $this->assignments($supplierId, $lines, $types, $previousLines, $carried, $fxRetained, $this->carriedAccrualAssignments($header, $lines));
        $stmt = $this->db->pdo()->prepare("SELECT r.id, r.dimension_type_id, r.account_mask, r.enforcement, r.valid_from, r.valid_to
            FROM dimension_account_rules r JOIN dimension_types t ON t.id = r.dimension_type_id
            WHERE r.supplier_id = ? AND r.is_active = 1 AND t.system_key IS NOT NULL ORDER BY r.id FOR UPDATE");
        $stmt->execute([$supplierId]);
        $rules = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $rule) {
            $rules[] = $rule + ['mask' => DimensionAccountMask::parse($rule['account_mask']), 'default_value_id' => null, 'default_from_card' => false];
        }
        foreach ($types as $type) {
            if ($type['system_key'] === 'activity') {
                $rules[] = SystemDimensionSourcePolicy::activityRule((int) $type['id']);
            }
        }
        if ($rules === []) {
            return;
        }
        $stmt = $this->db->pdo()->prepare('SELECT id, account_code, account_type FROM chart_of_accounts WHERE supplier_id = ? ORDER BY id FOR UPDATE');
        $stmt->execute([$supplierId]);
        $accounts = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        foreach ($lines as $line) {
            $account = $accounts[(int) ($line['account_id'] ?? 0)] ?? null;
            if ($account === null) {
                continue;
            }
            $selected = array_values(array_filter($rules, static fn (array $rule): bool => SystemDimensionSourcePolicy::applies(
                (string) ($header['source_type'] ?? 'manual'), $account['account_type'], $rule['enforcement'],
            )));
            $result = DimensionRuleEngine::apply($selected, [$line + ['account_code' => $account['account_code']]], (string) $header['entry_date'], null, false);
            $violations = array_values(array_filter($result['violations'], static fn (array $v): bool => !isset($keptEmpty[(int) ($line['id'] ?? 0)][(int) $v['type_id']])));
            if ($violations !== []) {
                // Změna dimenzí zaúčtovaného zápisu (živého i zápisu stornovaného páru) jmenuje
                // zápis, aby uživatel věděl, který brání; nový zápis číslo ještě nemá.
                $entryId = $previousLines !== [] && isset($header['id']) ? (int) $header['id'] : null;
                throw new PostingException('dimension_required', $this->requiredMessage($supplierId, $violations, $entryId), 422,
                    ['violations' => array_map(static fn (array $v): array => $v + ['line_id' => isset($line['id']) ? (int) $line['id'] : null], $violations)]);
            }
        }
    }

    /**
     * Hláška chybějící systémové dimenze: účet, dimenze a co s tím udělat. Automatický zápis
     * (poplatek, uzavření platby, cestovní náhrada) tak neskončí jen obecným odmítnutím.
     *
     * @param list<array{account_code:string, type_id:int}> $violations
     */
    private function requiredMessage(int $supplierId, array $violations, ?int $entryId = null): string
    {
        $ids = array_values(array_unique(array_map(static fn (array $v): int => (int) $v['type_id'], $violations)));
        $stmt = $this->db->pdo()->prepare('SELECT id, name FROM dimension_types WHERE supplier_id = ? AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$supplierId, ...$ids]);
        $names = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
        $parts = [];
        foreach ($violations as $v) {
            $parts[] = sprintf('řádek %s nemá dimenzi „%s"', $v['account_code'], (string) ($names[$v['type_id']] ?? ('#' . $v['type_id'])));
        }
        return 'Zápis nelze zaúčtovat bez povinných systémových dimenzí: ' . implode('; ', array_unique($parts))
            . '. Doplňte dimenzi na doklad nebo zápis, nebo nastavte výchozí hodnotu v pravidle dimenze (Firma → Dimenze → Pravidla).'
            . ($entryId === null ? '' : ' Zápis: #' . $entryId);
    }

    public function assertAssignments(int $supplierId, array $lines, ?string $date = null, array $previousLines = []): void
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new \LogicException('System dimension validation requires period locks in a transaction.');
        }
        $this->lockContext($supplierId);
        $this->propertyAssignments($supplierId, $lines, $date, $previousLines);
        $types = $this->types($supplierId, $lines);
        if ($types !== [] && ($date === null || $this->is504($supplierId, $date))) {
            $this->assignments($supplierId, $lines, $types, $previousLines);
        }
    }

    public function assertDocumentAssignments(int $supplierId, array $lines, ?string $date, array $previousLines = []): void
    {
        $this->lockContext($supplierId);
        $this->propertyAssignments($supplierId, $lines, $date, $previousLines);
        $types = $this->types($supplierId, $lines);
        if ($types !== []) $this->assignments($supplierId, $lines, $types, $previousLines);
    }

    public function lockJournalPeriod(array $header): void
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new \LogicException('Journal dimension validation requires a transaction.');
        }
        $sql = 'SELECT id FROM accounting_periods WHERE supplier_id = ?';
        $params = [(int) $header['supplier_id']];
        if (!empty($header['period_id'])) {
            $sql .= ' AND id = ?';
            $params[] = (int) $header['period_id'];
        } else {
            $sql .= ' AND starts_on <= ? AND ends_on >= ?';
            array_push($params, $header['entry_date'], $header['entry_date']);
        }
        $stmt = $this->db->pdo()->prepare($sql . ' ORDER BY starts_on, id FOR UPDATE');
        $stmt->execute($params);
        $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    private function types(int $supplierId, array $lines): array
    {
        $ids = [];
        foreach ($lines as $line) {
            foreach (['dimensions', 'dimension_splits'] as $field) {
                foreach (array_keys($line[$field] ?? []) as $id) $ids[(int) $id] = (int) $id;
            }
        }
        $scope = 'supplier_id = ?';
        $params = [$supplierId];
        if ($ids !== []) {
            $scope .= ' OR id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            array_push($params, ...array_values($ids));
        }
        $stmt = $this->db->pdo()->prepare('SELECT id, supplier_id, system_key FROM dimension_types WHERE (' . $scope . ') AND system_key IS NOT NULL ORDER BY id FOR UPDATE');
        $stmt->execute($params);
        $types = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($types as $type) {
            if ((int) $type['supplier_id'] !== $supplierId) {
                throw new PostingException('invalid_dimension_value', 'Systémová dimenze nepatří firmě.', 422);
            }
        }
        return array_column($types, null, 'id');
    }

    private function is504(int $supplierId, string $date): bool
    {
        return (new AccountingFrameworkService($this->db, new AccountingFrameworkRepository($this->db)))->forDateForUpdate($supplierId, $date) === AccountingFrameworkService::CZ_504;
    }

    private function assignments(int $supplierId, array $lines, array $types, array $previousLines, array $carried = [], array $fxRetained = [], array $carriedAccrual = []): void
    {
        // Převzetí z dokladu (časové rozlišení) se slučuje po dvojicích, ostatní zdroje jako dosud.
        $retained = self::mergeRetained($fxRetained + self::retainedAssignments($lines, $previousLines), $carriedAccrual);
        $requested = [];
        foreach ($lines as $index => $line) {
            $fractional = 0;
            foreach ($line['dimension_splits'] ?? [] as $typeId => $shares) {
                if (!isset($types[$typeId])) {
                    continue;
                }
                if (in_array($types[$typeId]['system_key'], ['activity', 'activity_kind', 'tax_regime'], true) && count($shares) > 1) {
                    ++$fractional;
                }
                foreach ($shares as $valueId => $share) {
                    $kept = isset($carried[$index]) || isset($retained[$index]['dimension_splits'][$typeId][$valueId]);
                    self::requestValue($requested, (int) $typeId, (int) $valueId, $kept);
                }
            }
            if ($fractional > 1) {
                throw new PostingException('system_dimension_allocation_ambiguous', 'Rozdělení více systémových dimenzí musí mít společné alokační řádky.', 422);
            }
            foreach ($line['dimensions'] ?? [] as $typeId => $valueId) {
                if (isset($types[$typeId])) {
                    $kept = isset($carried[$index]) || ($retained[$index]['dimensions'][$typeId] ?? null) === (int) $valueId;
                    self::requestValue($requested, (int) $typeId, (int) $valueId, $kept);
                }
            }
        }
        if ($requested === []) {
            return;
        }
        $ids = array_values(array_unique(array_column($requested, 'value_id')));
        sort($ids, SORT_NUMERIC);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT id, type_id, is_active FROM dimension_values WHERE supplier_id = ? AND id IN ({$marks}) ORDER BY id FOR UPDATE");
        $stmt->execute([$supplierId, ...$ids]);
        $values = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        foreach ($requested as $pair) {
            $value = $values[$pair['value_id']] ?? null;
            if ($value === null || (int) $value['type_id'] !== $pair['type_id']) {
                throw new PostingException('invalid_dimension_value', 'Hodnota systémové dimenze nepatří firmě nebo typu.', 422);
            }
            if (!(bool) $value['is_active'] && !$pair['retained']) {
                throw new PostingException('dimension_closed', 'Uzavřenou hodnotu systémové dimenze nelze nově přiřadit.', 422);
            }
        }
    }

    /**
     * Přiřazení, která zápis časového rozlišení (odklad a rozpuštění 381/384, drobný majetek 381/501) převzal ze
     * živých výsledkových řádků dokladu ({@see \MyInvoice\Service\Accounting\Closing\AccrualDeferralService::dimensionAllocations()}).
     * U faktur jsou to hodnoty, které přeúčtování přeneslo z převzatého zápisu ({@see DimensionStamper::carryTakenOver()}):
     * stačí zaúčtovaný řádek firmy, i stornovaný a na kterémkoli účtu. Klíč z požadavku se u faktur zahazuje
     * (PostingService::resolveLines()), nastavuje ho jen razítko.
     * Platí jako zachovaná: hodnotu uzavřenou až po zaúčtování dokladu smí odklad nést dál,
     * protože jen zrcadlí řádek, který ji už nese. Uznává se jen u zdrojů uzávěrky, a jen
     * pro dvojici typ–hodnota, kterou některý z uvedených řádků prokazatelně nese
     * (řádek firmy, zaúčtovaný, nestornovaný, na účtu 5xx/6xx). Výjimkou je zápis ostatní
     * položky: zůstává zdrojem i po stornu či přeúčtování z pozdějšího období (storno je
     * samostatný záporný zdroj, jako dobropis, {@see \MyInvoice\Service\Accounting\Closing\AccrualDeferralService}),
     * takže rozpuštění jeho odkladu nese hodnoty stornovaného řádku.
     *
     * @param list<array<string,mixed>> $lines
     * @return array<int,array{dimensions:array<int,int>,dimension_splits:array<int,array<int,true>>}> index řádku => převzaté hodnoty
     */
    private function carriedAccrualAssignments(array $header, array $lines): array
    {
        // Přeúčtovaná faktura přenáší hodnoty z převzatého zápisu ({@see DimensionStamper}): ten už může být
        // stornovaný a nese je na kterémkoli účtu.
        $repost = in_array((string) ($header['source_type'] ?? ''), ['invoice', 'purchase_invoice'], true);
        if (!$repost && !in_array((string) ($header['source_type'] ?? ''), ['deferred_revenue_accrual', 'prepaid_expense_accrual', 'small_asset_accrual'], true)) {
            return [];
        }
        $ids = [];
        foreach ($lines as $line) {
            foreach ($line['dimension_carry_lines'] ?? [] as $id) {
                $ids[(int) $id] = (int) $id;
            }
        }
        if ($ids === []) {
            return [];
        }
        $supplierId = (int) $header['supplier_id'];
        $ids = array_values($ids);
        sort($ids, SORT_NUMERIC);
        $live = [];
        $scope = $repost ? '' : " AND (e.reversed_by IS NULL OR e.source_type = 'other_item')
                    AND (a.account_code LIKE '5%' OR a.account_code LIKE '6%')";
        foreach (array_chunk($ids, 1000) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $stmt = $this->db->pdo()->prepare(
                "SELECT l.id
                   FROM journal_entry_lines l
                   JOIN journal_entries e    ON e.id = l.entry_id AND e.supplier_id = l.supplier_id
                   JOIN chart_of_accounts a  ON a.id = l.account_id
                  WHERE l.supplier_id = ? AND l.id IN ({$marks})
                    AND e.posted_at IS NOT NULL{$scope}
                  ORDER BY l.id
                  LOCK IN SHARE MODE"
            );
            $stmt->execute([$supplierId, ...$chunk]);
            array_push($live, ...array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []));
        }
        $repo = new DimensionAssignmentRepository($this->db);
        $carriedDims = $repo->lineDimensions($supplierId, $live, true);
        $carriedSplits = $repo->lineSplits($supplierId, $live, true);
        $out = [];
        foreach ($lines as $index => $line) {
            $pairs = [];
            foreach ($line['dimension_carry_lines'] ?? [] as $id) {
                foreach ($carriedDims[(int) $id] ?? [] as $typeId => $valueId) {
                    $pairs[(int) $typeId][(int) $valueId] = true;
                }
                foreach ($carriedSplits[(int) $id] ?? [] as $typeId => $shares) {
                    foreach (array_keys($shares) as $valueId) {
                        $pairs[(int) $typeId][(int) $valueId] = true;
                    }
                }
            }
            if ($pairs === []) {
                continue;
            }
            $kept = ['dimensions' => [], 'dimension_splits' => []];
            foreach ($line['dimensions'] ?? [] as $typeId => $valueId) {
                if (isset($pairs[(int) $typeId][(int) $valueId])) {
                    $kept['dimensions'][(int) $typeId] = (int) $valueId;
                }
            }
            foreach ($line['dimension_splits'] ?? [] as $typeId => $shares) {
                foreach (array_keys($shares) as $valueId) {
                    if (isset($pairs[(int) $typeId][(int) $valueId])) {
                        $kept['dimension_splits'][(int) $typeId][(int) $valueId] = true;
                    }
                }
            }
            $out[$index] = $kept;
        }
        return $out;
    }

    /**
     * Přidá k zachovaným přiřazením převzetí z dokladu (časové rozlišení) po dvojicích
     * typ–hodnota (ne po celém řádku), aby nepřebilo hodnoty zachované z předchozí podoby
     * zápisu. Jiné zdroje (kurzový důkaz 504) se tím nemění.
     *
     * @param array<int,array<string,mixed>> $a
     * @param array<int,array<string,mixed>> $b
     * @return array<int,array<string,mixed>>
     */
    private static function mergeRetained(array $a, array $b): array
    {
        foreach ($b as $index => $kept) {
            foreach ($kept['dimensions'] ?? [] as $typeId => $valueId) {
                $a[$index]['dimensions'][$typeId] ??= $valueId;
            }
            foreach ($kept['dimension_splits'] ?? [] as $typeId => $values) {
                foreach ($values as $valueId => $flag) {
                    $a[$index]['dimension_splits'][$typeId][$valueId] = $flag;
                }
            }
        }
        return $a;
    }

    private static function requestValue(array &$requested, int $typeId, int $valueId, bool $retained): void
    {
        $key = $typeId . ':' . $valueId;
        $requested[$key] = ['type_id' => $typeId, 'value_id' => $valueId,
            'retained' => $retained && ($requested[$key]['retained'] ?? true)];
    }

    public static function retainedAssignments(array $lines, array $previousLines): array
    {
        $byId = [];
        $byNumber = [];
        foreach ($previousLines as $index => $line) {
            if (isset($line['id'])) {
                $byId[(int) $line['id']] = $line;
            }
            $byNumber[(int) ($line['line_no'] ?? $index)] = $line;
        }
        $out = [];
        $used = [];
        foreach ($lines as $index => $line) {
            $previous = isset($line['id'])
                ? ($byId[(int) $line['id']] ?? null)
                : ($byNumber[(int) ($line['line_no'] ?? $index)] ?? null);
            if ($previous === null || !self::sameLedgerLine($line, $previous)) {
                continue;
            }
            $identity = isset($previous['id']) ? 'id:' . $previous['id'] : 'number:' . ($previous['line_no'] ?? $index);
            if (isset($used[$identity])) {
                continue;
            }
            $used[$identity] = true;
            foreach ($line['dimensions'] ?? [] as $typeId => $valueId) {
                if (isset($previous['dimensions'][$typeId]) && (int) $previous['dimensions'][$typeId] === (int) $valueId) {
                    $out[$index]['dimensions'][$typeId] = (int) $valueId;
                    $out[$index]['dimension_origins'][$typeId] = DimensionAssignmentOrigin::normalize($previous['dimension_origins'][$typeId] ?? []);
                }
            }
            foreach ($line['dimension_splits'] ?? [] as $typeId => $shares) {
                foreach ($shares as $valueId => $share) {
                    if (isset($previous['dimension_splits'][$typeId][$valueId])
                        && DimensionAssignmentRepository::share($previous['dimension_splits'][$typeId][$valueId]) === DimensionAssignmentRepository::share($share)) {
                        $out[$index]['dimension_splits'][$typeId][$valueId] = $share;
                        $out[$index]['dimension_split_origins'][$typeId][$valueId] = DimensionAssignmentOrigin::normalize($previous['dimension_split_origins'][$typeId][$valueId] ?? []);
                    }
                }
            }
        }
        return $out;
    }

    public static function canRetainEntryAssignments(array $header, array $previous): bool
    {
        return (int) $header['supplier_id'] === (int) $previous['supplier_id']
            && (int) $header['period_id'] === (int) $previous['period_id']
            && $header['entry_date'] === $previous['entry_date']
            && ($header['source_type'] ?? 'manual') === ($previous['source_type'] ?? 'manual')
            && (isset($header['source_id']) ? (int) $header['source_id'] : null) === (isset($previous['source_id']) ? (int) $previous['source_id'] : null)
            && !(($previous['posted_at'] ?? null) === null && ($header['posted_at'] ?? null) !== null);
    }

    public static function sameLedgerLine(array $a, array $b): bool
    {
        return \MyInvoice\Service\Accounting\JournalLineComparison::sameLedgerLine($a, $b);
    }
}
