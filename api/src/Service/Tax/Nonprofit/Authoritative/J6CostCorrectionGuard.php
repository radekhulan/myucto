<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;

/**
 * Pravidla pro opravy nákladů, na které se čerpá, v novém posouzení (náhled i potvrzení). Jen odmítají zadání, výsledek nemění;
 * přepočet uloženého posouzení je nepoužije, mohlo vzniknout dřív, než platila.
 */
final readonly class J6CostCorrectionGuard
{
    /** @param ?J6CostOrigins $origins null = o původu oprav není nic prokázané */
    public function __construct(private J6WorkingStore $store, private ?J6CostOrigins $origins) {}

    /**
     * Oprava, která podle vazby snižuje jen náklad jiného období, nesmí být ve fondu, na který se čerpá: snížila by čistou částku letošního
     * nákladu, ke kterému nepatří, a s ní i to, co z něj jde zaplatit. Patří do fondu jen z oprav. Čerpá se vazbou nebo modulem fondů, bez ohledu
     * na režim zdroje. Volá se po {@see J6FundingResolver::prepare()}.
     */
    public function assertNoEarlierCorrections(): void
    {
        $lines = [];
        foreach ($this->store->stream("SELECT s.source_id FROM {resolved_pool_members} m JOIN {sources} s ON s.source_id=m.member_id AND s.current_row=1
                WHERE m.pool_kind='expense' AND s.amount_cents<0 AND m.anchor IN (SELECT e.cost_anchor FROM {funding_link_eval} e
                    UNION SELECT c.anchor FROM (" . J6FundingResolver::capitalDrawnSql() . ") k JOIN {resolved_pool_members} c ON c.pool_kind='expense' AND c.member_id=k.cost_id
                        WHERE k.drawn_cents<>0)", [], 'source_id') as $row) {
            $lines[self::line($row['source_id'])] = (string) $row['source_id'];
        }
        if ($lines === [] || $this->origins === null) return;
        foreach ($this->origins->of(array_keys($lines)) as $line => $origin) {
            if ($origin['earlier']) throw NonprofitTaxAssessmentException::earlierCorrectionInFundedPool($lines[$line]);
        }
    }

    private static function line(string $sourceId): int
    {
        return (int) substr($sourceId, strlen('line:'));
    }
}
