<?php

declare(strict_types=1);

namespace MyInvoice\Service\Nonprofit\Funding;

use MyInvoice\Repository\JournalDocumentShares;
use MyInvoice\Service\Accounting\Reports\JournalDocumentListService;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkService;

/**
 * Soupiska dokladů zdroje financování (#356): z průběžného čerpání i z potvrzeného zdroje (J6).
 * Dodá jen díly (zápis, účet a částka vazby) a hlavičku zdroje; doklady z nich skládá
 * {@see JournalDocumentListService::buildFromShares()}, stejně jako soupisku z Deníku.
 *
 * Potvrzená použití čte jen přes {@see FundingService::read()}, vlastní dotaz na J6 nemá.
 */
final class FundingDocumentListService
{
    public const MAX_LINKS = 20000;

    private const NOT_CURRENT = 'assessment_not_current';

    private const KIND_LABELS = ['operating_grant' => 'provozní dotace', 'investment_grant' => 'investiční dotace', 'gift' => 'dar'];

    /** Důvody vazby ke kontrole; znění odpovídá `nonprofitFunding.work.reason_*` v aplikaci. */
    private const REASONS = [
        'removed'         => 'Řádek deníku byl po přiřazení odstraněn (přeúčtování nebo odúčtování)',
        'reversed'        => 'Zápis je stornovaný',
        'line_changed'    => 'Řádek deníku se změnil (částka, účet, datum nebo zápis)',
        'not_posted'      => 'Zápis už není zaúčtovaný',
        'other_period'    => 'Řádek je v jiném účetním období',
        'amount'          => 'Řádek nemá kladnou částku',
        'not_cost'        => 'Řádek už není způsobilý náklad (účet nebo druh zápisu)',
        'date'            => 'Datum je mimo období způsobilosti zdroje',
        'account'         => 'Účet nepatří mezi způsobilé účty zdroje',
        'activity'        => 'Druh činnosti neodpovídá zdroji',
        'overallocated'   => 'Zdroje dohromady nesou víc, než je částka řádku',
        'credit_note'     => 'K faktuře byl zaúčtován dobropis',
        // Zdroj s náklady z dimenzí.
        'exception_stale'         => 'Doklad už žádný náklad nenese, ruční částka zdroje čeká na zrušení',
        'exception_account'       => 'Účet s ruční částkou nepatří mezi způsobilé účty zdroje; upravte nastavení zdroje, nebo ruční částku zrušte',
        'counted_twice'           => 'Zápis dokladu se našel dvakrát, částka zdroje proto není spolehlivá',
        'overclaimed'             => 'Zdroje dohromady nárokují víc, než je čistá částka dokladu',
        'group_unreadable'        => 'Vazby oprav dokladu nejde přečíst, částka se nepočítá',
        'later_correction'        => 'Doklad má opravu v pozdějším období, která není vypořádaná',
        'unlinked_correction'     => 'Snížení nákladů bez vazby na původní doklad',
        'correction_without_value' => 'Dobropis nebo oprava bez dimenze, zdroj ji nenese',
        'transferred'             => 'Částku snižuje záporný účet téhož dokladu',
        'moved_from_other_period' => 'Náklad přesunutý společnou alokací z jiného období',
        'credit_included'         => 'Dobropis je už odečtený v částce své faktury',
        'later_settled'           => 'Oprava z dalšího období, částku faktury snižuje její vypořádání',
        self::NOT_CURRENT => 'Posouzení tohoto použití už není aktuální',
    ];

    public function __construct(
        private readonly FundingWorkService $work,
        private readonly FundingService $confirmed,
        private readonly JournalDocumentListService $documents,
    ) {}

    /**
     * Pracovní podklad z průběžného čerpání: vazby v pořádku a vazby ke kontrole se sčítají zvlášť.
     *
     * @return array<string,mixed> tvar {@see JournalDocumentListService::buildFromShares()}
     * @throws ReportException 422 too_many_rows
     */
    public function work(int $supplierId, int $periodId, int $sourceId, ?string $preparedBy = null, int $maxDocuments = JournalDocumentListService::MAX_DOCUMENTS): array
    {
        $data = $this->work->costLinks($supplierId, $periodId, $sourceId, self::MAX_LINKS);
        $source = $data['source'];
        $totals = $data['totals'];
        $cancelled = $source['status'] === 'cancelled';
        return $this->build($supplierId, $data['links'], [
            'title'           => $source['title'],
            'kind'            => self::KIND_LABELS[$source['kind']] ?? $source['kind'],
            'purpose'         => null,
            'provider'        => $source['provider_label'],
            'provider_ic'     => null,
            'contract'        => $source['contract_ref'],
            'evidence'        => null,
            'period_from'     => $data['period']['starts_on'],
            'period_to'       => $data['period']['ends_on'],
            'valid_from'      => $source['valid_from'],
            'valid_to'        => $source['valid_to'],
            'budget'          => round($totals['budget_cents'] / 100, 2),
            'drawdown'        => round($totals['allocated_cents'] / 100, 2),
            'remaining'       => round($totals['remaining_cents'] / 100, 2),
            'not_current'     => null,
            'basis'           => 'Pracovní evidence průběžného čerpání, nejde o potvrzené posouzení',
            'status'          => $cancelled ? 'zdroj je zrušený' : ($totals['review_cents'] > 0 || ($totals['dimension']['blocked'] ?? false) ? 'některé vazby vyžadují kontrolu' : (($totals['dimension']['final'] ?? true) ? 'vazby v pořádku' : 'výsledek není konečný, některé doklady čekají na vypořádání opravy')),
            'separate_review' => true,
            'cancelled'       => $cancelled,
        ], $preparedBy, $maxDocuments);
    }

    /**
     * Podklad z potvrzeného zdroje. Neaktuální použití zůstává v částce k doložení, aby součet
     * odpovídal přehledu zdroje, doklad nese důvod a hlavička součet neaktuálních použití.
     *
     * @return array<string,mixed> tvar {@see JournalDocumentListService::buildFromShares()}
     * @throws ReportException 404 nonprofit_funding_source_not_found, 422 too_many_rows
     */
    public function confirmed(int $supplierId, string $sourceKey, ?string $preparedBy = null, int $maxDocuments = JournalDocumentListService::MAX_DOCUMENTS): array
    {
        $source = null;
        foreach ($this->confirmed->read($supplierId)['sources'] as $row) {
            if ((string) $row['source_key'] === $sourceKey) $source = $row;
        }
        if ($source === null) {
            throw new ReportException('nonprofit_funding_source_not_found', 'Zdroj nebyl nalezen.', 404);
        }
        $links = [];
        $notCurrent = 0;
        foreach ($source['uses'] as $use) {
            // Původ zápisu z posouzení: po odúčtování podle něj doklad zůstane rozpoznaný.
            $origin = $use['cost']['origin'] ?? [];
            if (!$use['current']) $notCurrent += $use['amount_cents'];
            $links[] = ['entry_id' => (int) ($use['cost']['entry_id'] ?? 0),
                'line_id' => isset($use['cost']['line_id']) ? (int) $use['cost']['line_id'] : null, 'account_id' => $use['cost']['account_id'] ?? null,
                'source_type' => $origin['type'] ?? null, 'source_id' => isset($origin['id']) ? (int) $origin['id'] : null,
                'date' => (string) $use['cost']['date'], 'amount_cents' => $use['amount_cents'], 'review' => false, 'reason' => $use['current'] ? null : self::NOT_CURRENT,
                'entry_label' => '#' . (int) ($use['cost']['entry_id'] ?? 0)];
        }
        $policy = $source['revision']['policy'];
        $provider = $source['revision']['basis']['provider'];
        return $this->build($supplierId, $links, [
            'title'           => $policy['title'],
            'kind'            => self::KIND_LABELS[$policy['kind']] ?? $policy['kind'],
            'purpose'         => $policy['purpose'],
            'provider'        => $provider['company_name'] ?: trim(($provider['first_name'] ?? '') . ' ' . ($provider['last_name'] ?? '')),
            'provider_ic'     => $provider['ic'] ?? null,
            'contract'        => null,
            'evidence'        => $policy['evidence'],
            'period_from'     => null,
            'period_to'       => null,
            'valid_from'      => $policy['valid_from'],
            'valid_to'        => $policy['valid_to'],
            'budget'          => round($source['budget_cents'] / 100, 2),
            'drawdown'        => round($source['drawdown_cents'] / 100, 2),
            'remaining'       => round($source['budget_remaining_cents'] / 100, 2),
            'not_current'     => round($notCurrent / 100, 2),
            'basis'           => 'Potvrzené posouzení (J6)',
            'status'          => $source['source_current'] ? 'zdroj ověřen' : 'zdroj vyžaduje kontrolu, podklady nebo posouzení se změnily',
            'separate_review' => false,
            'cancelled'       => false,
        ], $preparedBy, $maxDocuments);
    }

    /**
     * @param list<array<string,mixed>> $links
     * @param array<string,mixed> $funding
     * @return array<string,mixed>
     */
    private function build(int $supplierId, array $links, array $funding, ?string $preparedBy, int $maxDocuments = JournalDocumentListService::MAX_DOCUMENTS): array
    {
        if (count($links) > self::MAX_LINKS) {
            throw new ReportException('too_many_rows', 'Zdroj má pro jednu soupisku příliš mnoho přiřazených nákladů. Limit: ' . self::MAX_LINKS, 422);
        }
        return $this->documents->buildFromShares($supplierId, JournalDocumentShares::of($links), $funding, self::REASONS, $preparedBy, $maxDocuments);
    }
}
