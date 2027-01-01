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

    /**
     * Posouzení bez financování, ve kterém modul fondů krátí náklad: oprava téhož nákladu mimo fondy by nechala uznatelnou i část, kterou modul
     * fondů zaplatil. Odmítne se oprava kráceného nákladu a oprava bez vazby v jeho činnosti, je-li náklad uznatelný jen zčásti nebo je činnost
     * v ročním testu. U plně uznatelného nákladu mimo test rozdíl v základu dává jen čerpání nad náklad po opravě, proto se jen upozorní. Oprava,
     * která prokazatelně patří jinému nákladu, a kompenzace společné alokace se vynechají. Řešením je fond nákladů, pak platí
     * {@see J6FundingResolver::prepare()} jako u každého financování.
     *
     * @param list<array<string,mixed>> $costs náklady, které čerpání po odečtení storen krátí, v podobě před krácením
     * @return list<array{source_id:string,account_code:string,amount_cents:int}> řádky k upozornění
     */
    public function besideCapital(array $costs): array
    {
        if ($costs === []) return [];
        $known = $this->origins?->of(array_map(static fn (array $cost): int => self::line($cost['id']), $costs)) ?? [];
        $activities = $documents = [];
        foreach ($costs as $cost) {
            $activity = (string) $cost['activity_kind_id'];
            $strict = ($cost['classification']['regime'] ?? null) === 'pending' || ($cost['deductible_cents'] !== 0 && $cost['deductible_cents'] !== $cost['amount_cents']);
            $activities[$activity] = ($activities[$activity] ?? false) || $strict;
            $document = $known[self::line($cost['id'])]['document'] ?? null;
            if ($document !== null) $documents[$activity][$document] = ($documents[$activity][$document] ?? false) || $strict;
        }
        $rows = [];
        foreach ($this->store->stream("SELECT s.source_id,s.activity_kind_id,s.amount_cents,COALESCE(JSON_VALUE(s.row_json,'$.account_code'),'') AS account_code
                FROM {sources} s WHERE s.current_row=1 AND s.kind='expense' AND s.amount_cents<0", [], 'source_id') as $row) {
            if (isset($activities[$row['activity_kind_id']])) $rows[self::line($row['source_id'])] = $row;
        }
        $origins = $rows === [] ? [] : $this->origins?->of(array_keys($rows)) ?? [];
        $out = [];
        foreach ($rows as $line => $row) {
            $origin = $origins[$line] ?? null;
            $strict = $activities[$row['activity_kind_id']];
            if ($origin !== null && $origin['linked']) {
                $strict = $origin['offset'] ? null : $documents[$row['activity_kind_id']][$origin['document']] ?? null;
                if ($strict === null) continue;
            }
            if ($strict) throw NonprofitTaxAssessmentException::correctionBesideCapital((string) $row['source_id']);
            $out[] = ['source_id' => (string) $row['source_id'], 'account_code' => (string) $row['account_code'], 'amount_cents' => (int) $row['amount_cents']];
        }

        return $out;
    }

    private static function line(string $sourceId): int
    {
        return (int) substr($sourceId, strlen('line:'));
    }
}
