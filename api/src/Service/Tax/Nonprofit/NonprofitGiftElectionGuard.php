<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\NonprofitTaxAssessmentRepository;
use MyInvoice\Service\Accounting\AccountRoleResolver;
use PDO;

/**
 * Volba osvobození daru (`claim_exemption`) je po potvrzení posouzení nevratná: daň
 * z daru se jednou rozhodnutou volbou řídí i v dalších letech. Platí pro každé potvrzení
 * posouzení bez ohledu na cestu (původní posouzení s řádky v JSON i stránkované J6),
 * proto je kontrola tady a volají ji obě. Dřív žila jako privátní metoda původní služby
 * a stránkované potvrzení ji obcházelo (#399).
 *
 * Dar se páruje podle původního řádku deníku (`origin.line_id`), takže rozdělený dar je
 * jeden dar: všechny jeho části musí mít stejný právní titul i volbu. Dar přijatý na fond
 * je jeden dar s řádkem přijetí: zúčtování z fondu (`facts.receipt.line_id`) se páruje s přijetím,
 * takže volbu nese rozhodnutí v období přijetí a čerpání ji jen přebírají.
 */
final readonly class NonprofitGiftElectionGuard
{
    public function __construct(
        private NonprofitTaxAssessmentRepository $assessments,
        private J6FundingProjection $funding,
        private Connection $db,
    ) {}

    /**
     * @param iterable<array{origin:int, title:string, claim_exemption:mixed}> $current řádky
     *        potvrzované revize
     * @param ?int $currentId id potvrzované revize, pokud už je uložená v historii
     *
     * @throws NonprofitTaxAssessmentException nonprofit_tax_gift_election_locked
     */
    public function assert(int $supplierId, iterable $current, ?int $currentId = null): void
    {
        $elections = [];
        $receipts = [];
        $assets = [];
        $releaseAssets = [];
        // Čerpání podle období: platí poslední potvrzená revize, potvrzované období nahrazuje revize právě potvrzovaná.
        $drawn = [];
        $currentPeriod = null;
        foreach ($this->assessments->confirmedHistory($supplierId, true) as $revision) {
            if ($currentId !== null && (int) $revision['id'] === $currentId) $currentPeriod = (int) $revision['period_id'];
            if ($revision['status'] !== 'confirmed' || ($currentId !== null && (int) $revision['id'] === $currentId)) continue;
            $period = (int) $revision['period_id'];
            $drawn[$period] = [];
            foreach ($this->rowsOf($revision) as $row) {
                if ($row['release']) $drawn[$period][$row['origin']] = ($drawn[$period][$row['origin']] ?? 0) + $row['amount'];
                if ($row['receipt']) $receipts[$row['origin']] = $row['title'];
                if ($row['receipt'] && $row['asset'] !== null) $assets[$row['origin']] = $row['asset'];
                // Potvrzené čerpání drží účelové určení i proti pozdější změně rozhodnutí roku přijetí.
                if ($row['release'] && $row['asset'] !== null) $releaseAssets[$row['origin']][] = $row['asset'];
                if ($row['title'] !== 'gift') continue;
                if (isset($elections[$row['origin']]) && $elections[$row['origin']] !== $row['claim_exemption']) self::locked();
                $elections[$row['origin']] = $row['claim_exemption'];
            }
        }
        $gifts = [];
        $others = [];
        $releases = [];
        $currentDrawn = [];
        foreach ($current as $row) {
            $origin = $row['origin'];
            if (($row['release'] ?? false) === true) $currentDrawn[$origin] = ($currentDrawn[$origin] ?? 0) + (int) ($row['amount'] ?? 0);
            if (($row['receipt'] ?? false) === true) {
                $receipts[$origin] = $row['title'];
                if (($row['asset'] ?? null) !== null) $assets[$origin] = $row['asset'];
            }
            if (($row['release'] ?? false) === true && ($row['asset'] ?? null) !== null) $releaseAssets[$origin][] = $row['asset'];
            // Čerpání pod jiným titulem (fond, který nevznikl z daru) se nedokládá; s darem ho nesrovná gifts/others níže.
            if (($row['release'] ?? false) === true && $row['title'] === 'gift') {
                $releases[$origin] = ($releases[$origin] ?? true) && ($row['documented'] ?? false) === true;
            }
            if (isset($elections[$origin]) && ($row['title'] !== 'gift' || $row['claim_exemption'] !== $elections[$origin])) self::locked();
            if ($row['title'] !== 'gift') {
                $others[$origin] = true;
                continue;
            }
            if (isset($gifts[$origin]) && $gifts[$origin] !== $row['claim_exemption']) self::inconsistent();
            $gifts[$origin] = $row['claim_exemption'];
        }
        if (array_intersect_key($gifts, $others) !== []) self::inconsistent();
        // Čerpání přebírá i účelové určení přijetí: dar na majetek se v roce přijetí nepřičetl, zdaní se při čerpání.
        foreach ($releaseAssets as $origin => $values) {
            if (count(array_unique($values)) > 1 || (isset($assets[$origin]) && $assets[$origin] !== $values[0])) self::locked();
        }
        if ($currentDrawn === []) return;
        unset($drawn[$currentPeriod]);
        foreach ($drawn as $origins) {
            foreach (array_intersect_key($origins, $currentDrawn) as $origin => $amount) $currentDrawn[$origin] += $amount;
        }
        $this->assertReceipts($supplierId, $releases, $receipts, $currentDrawn);
    }

    /**
     * Zúčtování z fondu musí odkazovat na skutečné přijetí na fond (kredit účtu fondů) a to musí mít
     * rozhodnutí o daru v posouzení svého období. Přijetí z období bez posouzení (např. před nasazením J6)
     * vyžaduje doložení, jak se s darem v roce přijetí naložilo (`treatment_evidence`).
     * Čerpání všech období z jednoho přijetí nesmí přesáhnout jeho částku; stornované přijetí čerpat nelze.
     *
     * @param array<int,bool> $releases řádek přijetí => všechna čerpání titulem dar ho doložila
     * @param array<int,string> $receipts řádek přijetí => titul jeho rozhodnutí
     * @param array<int,int> $drawn řádek přijetí => čerpání všech období v haléřích
     */
    private function assertReceipts(int $supplierId, array $releases, array $receipts, array $drawn): void
    {
        $ids = array_keys($drawn);
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $this->db->pdo()->prepare("SELECT l.id, e.entry_date, e.reversed_by IS NOT NULL OR pr.entry_id IS NOT NULL AS reversed, a.account_code, l.side, l.signed_amount
            FROM journal_entry_lines l
            JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            LEFT JOIN journal_pair_reversals pr ON pr.supplier_id=l.supplier_id AND pr.entry_id=l.entry_id AND pr.pair_no=l.pair_no
            JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            WHERE l.supplier_id=? AND l.id IN ({$marks}) AND e.posted_at IS NOT NULL ORDER BY l.id");
        $stmt->execute([$supplierId, ...$ids]);
        $lines = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        $roles = AccountRoleResolver::fromConnection($this->db);
        foreach ($drawn as $line => $amount) {
            $receipt = $lines[$line] ?? null;
            if ($receipt === null || $receipt['side'] !== 'credit'
                || !str_starts_with($receipt['account_code'], $roles->forDate($supplierId, $receipt['entry_date'])->account('result.funds'))) {
                NonprofitTaxRules::invalid('Odkaz na přijetí daru musí být kreditní řádek fondu.');
            }
            $available = !(bool) $receipt['reversed'] ? (int) bcmul(ltrim((string) $receipt['signed_amount'], '-'), '100', 0) : 0;
            if ($amount > $available) {
                NonprofitTaxRules::invalid($available === 0 ? 'Stornované přijetí na fond nelze čerpat.'
                    : 'Zúčtování z fondu přesahuje částku přijetí, na které odkazuje.');
            }
            if (!isset($releases[$line])) continue;
            $documented = $releases[$line];
            if (isset($receipts[$line]) && $receipts[$line] !== 'gift') self::inconsistent();
            if (!isset($receipts[$line]) && !$documented) {
                NonprofitTaxRules::invalid('Přijetí daru nemá potvrzené posouzení svého období. Potvrďte nejdřív posouzení období přijetí, nebo doložte, jak se s darem v roce přijetí naložilo.');
            }
        }
    }

    /**
     * Řádky uložené revize (původní i stránkované) v jednotném tvaru.
     *
     * @param array<string,mixed> $revision
     * @return \Generator<array{origin:int, title:string, claim_exemption:mixed}>
     */
    public function rowsOf(array $revision): \Generator
    {
        // Stránkovaná revize nemá řádky v JSON; přečte je stejná projekce jako financování.
        foreach ($this->funding->resultPages($revision) as $rows) {
            foreach ($rows as $row) {
                // Řádek bez původu (starší revize, ne dar) se s žádným darem nepáruje.
                $receipt = $row['decision']['facts']['receipt'] ?? null;
                $receiptLine = is_array($receipt) && is_int($receipt['line_id'] ?? null) ? $receipt['line_id'] : null;
                // Čerpání modulu fondů zná svůj řádek přijetí i pod jiným titulem než dar: s darem ho pak nelze obejít.
                $release = $row['fund_release'] ?? null;
                if ($receiptLine === null && is_array($release) && ($release['mode'] ?? null) === 'capital') $receiptLine = (int) $release['receipt_line_id'];
                $origin = $receiptLine ?? (int) ($row['origin']['line_id'] ?? 0);
                if ($origin === 0) continue;
                $isReceipt = ($row['kind'] ?? null) === 'receipt';
                $method = $row['classification']['method'] ?? null;
                $asset = $row['decision']['facts']['asset_purpose'] ?? null;
                yield [
                    'origin' => $origin,
                    'title' => (string) ($row['decision']['title'] ?? ''),
                    'claim_exemption' => $row['decision']['facts']['claim_exemption'] ?? null,
                    'receipt' => $isReceipt,
                    'release' => $receiptLine !== null,
                    // Účelové určení na hmotný majetek: u přijetí podle konečného zacházení (i ruční metody), u čerpání z fakt.
                    'asset' => $isReceipt ? ($method === 'deferred' ? true : ($method === 'unbooked_addition' ? false : null))
                        : ($receiptLine !== null && is_bool($asset) ? $asset : null),
                    'documented' => is_array($receipt) && is_string($receipt['treatment_evidence'] ?? null)
                        && trim($receipt['treatment_evidence']) !== '',
                    'amount' => (int) ($row['amount_cents'] ?? 0),
                ];
            }
        }
    }

    private static function locked(): never
    {
        throw new NonprofitTaxAssessmentException('nonprofit_tax_gift_election_locked', 'Potvrzenou volbu osvobození daru nelze zpětně změnit.', 409);
    }

    private static function inconsistent(): never
    {
        NonprofitTaxRules::invalid('Části téhož daru musí mít shodnou volbu osvobození a právní titul.');
    }
}
