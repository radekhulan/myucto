<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard;
use MyInvoice\Service\Tax\Nonprofit\GiftElectionReadMemo;
use MyInvoice\Service\Tax\Nonprofit\NonprofitGiftElectionGuard;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use PDO;
use Psr\Clock\ClockInterface;

/**
 * Výběr řádku přijetí na fond (`facts.receipt.line_id`) v editoru rozhodnutí konceptu J6: zúčtování z fondu
 * a úbytek fondu. Které řádky deníku server přijme, rozhoduje strážce volby daru
 * ({@see NonprofitGiftElectionGuard::receiptCandidates()}) kontrolami potvrzení. Tady se najde řádek podkladu
 * ve snímku konceptu (bez průchodu snímkem, {@see J6DraftElectionRows::rowsByLine()}; zastaralý koncept odmítne předem
 * jako náhled, {@see J6DraftSourceStaleness::assertCurrent()}, nejvýš jednou za načtení nabídky), řádky konceptu téhož přijetí
 * (jeho rozhodnutí a ostatní čerpání, zařazené pravidly výpočtu) a kandidáti se doplní o údaje řádku, zápisu a období.
 */
final readonly class J6ReceiptCandidates
{
    /**
     * Jak dlouho (s) platí ověření podkladů pro další požadavky nabídky téhož řádku editoru (další stránky kurzorem, nové
     * načtení po změně titulu či faktů tokenem `source_check`). Otisk podkladů období stojí jako náhled (u 10 000 řádků
     * ~1,6 s, u 100 000 ~16 s). Lhůta se počítá od ověření, ne od posledního požadavku. Změnu deníku v ní nabídka nevidí
     * (může nabídnout přijetí se zůstatkem podle snímku, když se změnila částka řádku); ohlásí ji náhled a potvrzení, které
     * ověřují vždy. Řádek s rozhodnutím (editoru i jiného čerpání téhož přijetí), který podle dnešního deníku ve snímku
     * chybí, ověří podklady znovu, aby zastaralý koncept nedal 404 ani tiše nevynechal čerpání. Čerpání, které v lhůtě
     * z deníku zmizí úplně (smazaný zápis, debet přeúčtovaný mimo účet fondu), nabídka nehledá a do lhůty ho nevidí
     * stejně jako změnu částky.
     */
    public const SOURCE_CHECK_TTL = 120;
    /**
     * Nejvýš tolik řádků ověřeně mimo snímek nese ověření. Delší seznam se zahodí a další požadavek s chybějícím řádkem
     * ověří znovu (vědomý limit: tolik rozhodnutí k řádkům mimo snímek u jednoho přijetí přes aplikaci nevznikne). Strop drží
     * šifrovaný kurzor i token v query pod 8192 znaky i pro id řádků do PHP_INT_MAX (J6HttpCursor, IIS maxQueryString).
     */
    public const SOURCE_CHECK_ABSENT_MAX = 150;

    public function __construct(
        private Connection $db,
        private J6AssessmentDraftQueryService $queries,
        private J6SourceFilterScan $scan,
        private J6SourcePageContext $context,
        private NonprofitGiftElectionGuard $guard,
        private DimensionPeriodGuard $periods,
        private J6DraftSourceStaleness $staleness,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array{title?: ?string, facts?: array<string,mixed>} $decision rozhodnutí řádku podkladu z editoru
     * @param bool $journalContext doklad, popis a protistrana zápisu (jen přihlášená relace, ne token)
     * @param ?array{absent: list<int>, at: int} $check ověření podkladů z téhož otevření (kurzor či token serveru): kdy proběhlo
     *        a které řádky s rozhodnutím ve snímku ověřeně nejsou; null = ověřit teď
     * @return array{rows: list<array<string,mixed>>, next: ?int, check: array{absent: list<int>, at: int}, now: int}
     */
    public function page(J6DraftContext $draft, string $sourceId, array $decision, int $after, int $limit, bool $journalContext = true, ?array $check = null): array
    {
        // Jeden konzistentní snímek čtení (REPEATABLE READ) bez zamykání: strážce čte historii bez zámku,
        // potvrzování a odvolávání tak nabídku neblokuje a nabídka je neblokuje.
        // Chyba pole rozhodnutí se týká řádku editoru: nese jeho `source_id` jako chyby náhledu a potvrzení.
        return NonprofitTaxAssessmentException::atSource($sourceId, fn (): array => $this->periods->transaction(
            fn (): array => $this->read($draft, $sourceId, $decision, $after, $limit, $journalContext, $check)));
    }

    /**
     * @param ?array{absent: list<int>, at: int} $check
     * @return array{rows: list<array<string,mixed>>, next: ?int, check: array{absent: list<int>, at: int}, now: int}
     */
    private function read(J6DraftContext $context, string $sourceId, array $decision, int $after, int $limit, bool $journalContext, ?array $check): array
    {
        if (preg_match('/^line:([1-9][0-9]{0,18})$/D', $sourceId, $match) !== 1) throw new \InvalidArgumentException('Source id is invalid.');
        $line = (int) $match[1];
        $draft = $this->queries->get($context->supplierId, $context->periodId, $context->draftId, $context->actor);
        $manifest = $draft['source_manifest_id'] ?? null;
        if (!is_int($manifest) || $manifest <= 0) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_source_not_captured', 'Koncept nemá neměnný stránkovaný zdroj.', 409);
        }
        // Kandidáti se počítají z řádků snímku, strážce čte dnešní deník: zastaralý koncept (jakákoli změna podkladů období,
        // i se stejným datem a zápisem řádku) odmítne nabídka stejně jako náhled. Řádek, který pak podle rozsahu chybí, ve
        // snímku není. Další stránky téhož načtení převezmou ověření první stránky, dokud platí.
        $now = $this->clock->now()->getTimestamp();
        $checkedAt = $check['at'] ?? null;
        $verified = $checkedAt === null || $checkedAt > $now || $now - $checkedAt > self::SOURCE_CHECK_TTL;
        $absent = $verified ? [] : ($check['absent'] ?? []);
        if ($verified) {
            $this->staleness->assertCurrent($draft);
            $checkedAt = $now;
        }
        $header = is_array($draft['header'] ?? null) ? $draft['header'] : [];
        // Řádky konceptu a chunky snímku jednou za požadavek, i když strážce chce řádky konceptu po dávkách kandidátů.
        $memo = new GiftElectionReadMemo();
        $page = $memo->run(function () use ($memo, $context, $manifest, $line, $header, $decision, $after, $limit, $draft, $verified, $now, &$checkedAt, &$absent): array {
            // Převzaté ověření: řádek editoru i řádky konceptu téhož přijetí, které ve snímku chybí, mohou znamenat změnu deníku
            // od ověření, proto se podklady ověří znovu. Řádky, které chyběly už nad ověřenými podklady (rozhodnutí k řádku mimo
            // snímek, např. nezaúčtovaný zápis), ověření nese jako `absent`: v lhůtě nové ověření nespustí, jen řádek nový.
            $fresh = $verified;
            $recheck = function (array $missing) use ($draft, $now, &$fresh, &$checkedAt, &$absent): void {
                if (!$fresh && array_diff($missing, $absent) !== []) {
                    $this->staleness->assertCurrent($draft);
                    $fresh = true;
                    $checkedAt = $now;
                }
                $absent = array_values(array_unique([...$absent, ...$missing]));
                sort($absent);
            };
            $rows = new J6DraftElectionRows($this->db, $this->scan, $memo, $context, $manifest,
                fn (int $ordinal): array => $this->queries->sourcePage($context, $ordinal), J6DraftRestorePlanner::posture($header), $line, $recheck);
            $source = $rows->rowsByLine([$line])[$line]['row']
                ?? throw new NonprofitTaxAssessmentException('nonprofit_tax_source_not_found', 'Řádek podkladu v konceptu není.', 404);
            // Postavení jako při potvrzení (u ruční metody `documented`), ne doložený druh organizace.
            return $this->guard->receiptCandidates($context->supplierId, $context->periodId, $source, $decision,
                NonprofitGiftElectionGuard::electionProfile($header), $after, $limit, $rows->forOrigins(...));
        });
        $check = ['absent' => count($absent) <= self::SOURCE_CHECK_ABSENT_MAX ? $absent : [], 'at' => $checkedAt];
        if ($page['rows'] === []) return ['rows' => [], 'next' => $page['next'], 'check' => $check, 'now' => $now];
        $ids = array_keys($page['rows']);
        // Údaje řádku po LEFT JOIN: kandidát přijatý strážcem se nevynechá ani bez kontextu zápisu.
        $stmt = $this->db->pdo()->prepare('SELECT l.id, l.account_id, a.account_code, a.name AS account_name, l.signed_amount,
                e.entry_date, e.period_id, p.fiscal_year
            FROM journal_entry_lines l
            LEFT JOIN journal_entries e ON e.supplier_id=l.supplier_id AND e.id=l.entry_id
            LEFT JOIN chart_of_accounts a ON a.supplier_id=l.supplier_id AND a.id=l.account_id
            LEFT JOIN accounting_periods p ON p.supplier_id=e.supplier_id AND p.id=e.period_id
            WHERE l.supplier_id=? AND l.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
        $stmt->execute([$context->supplierId, ...$ids]);
        $details = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        $entries = !$journalContext ? [] : $this->context->forLines($context->supplierId, array_map(static fn (int $id): string => 'line:' . $id, $ids));
        return ['rows' => self::rows($page['rows'], $details, $entries), 'next' => $page['next'], 'check' => $check, 'now' => $now];
    }

    /**
     * Řádky nabídky: každý kandidát strážce právě jednou, chybějící údaje řádku nebo zápisu jako null.
     *
     * @param array<int,array<string,mixed>> $candidates kandidáti strážce podle id řádku (vzestupně)
     * @param array<int|string,array<string,mixed>> $details údaje řádku deníku podle id
     * @param array<string,array<string,mixed>> $entries kontext zápisu podle `line:<id>` ({@see J6SourcePageContext::forLines()})
     * @return list<array<string,mixed>>
     */
    public static function rows(array $candidates, array $details, array $entries): array
    {
        $rows = [];
        foreach ($candidates as $id => $candidate) {
            $line = $details[$id] ?? [];
            $entry = $entries['line:' . $id] ?? [];
            $rows[] = ['id' => 'line:' . $id, 'line_id' => $id,
                'date' => isset($line['entry_date']) ? (string) $line['entry_date'] : ($entry['date'] ?? null),
                'entry_id' => $entry['entry_id'] ?? null,
                'document_no' => $entry['document_no'] ?? null, 'description' => $entry['description'] ?? null, 'partner' => $entry['partner'] ?? null,
                'account_id' => isset($line['account_id']) ? (int) $line['account_id'] : null,
                'account_code' => isset($line['account_code']) ? (string) $line['account_code'] : null,
                'account_name' => isset($line['account_name']) ? (string) $line['account_name'] : null,
                'amount_cents' => isset($line['signed_amount']) ? (int) bcmul((string) $line['signed_amount'], '100', 0) : null,
                'period_id' => isset($line['period_id']) ? (int) $line['period_id'] : null,
                'fiscal_year' => isset($line['fiscal_year']) ? (int) $line['fiscal_year'] : null,
                'confirmed' => $candidate['confirmed'], 'decided_in_draft' => $candidate['decided_in_draft'],
                'needs_treatment_evidence' => $candidate['needs_treatment_evidence'],
                'receipt_title' => $candidate['receipt_title'], 'receipt_claim_exemption' => $candidate['receipt_claim_exemption'],
                'from_profit' => $candidate['from_profit'], 'remaining_cents' => $candidate['remaining_cents']];
        }
        return $rows;
    }
}
