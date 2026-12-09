<?php

declare(strict_types=1);

namespace MyInvoice\Service\Ai;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use PDO;

/**
 * Patří bankovní pohyb do účetnictví, které firma v MyÚčtu skutečně vede?
 *
 * Klasifikovat pohyb, který se účtovat nebude, je čistá ztráta: u firem bez rozjetého
 * účetnictví a u pohybů před začátkem účetnictví (staré výpisy importované kvůli párování)
 * šlo na snímku produkce 97 % volání LLM nad bankou mimo období. Návrhy pak visí ve frontě
 * a nikdo je neschválí.
 *
 * Firma účetnictví vede, když má dokončenou nebo právě běžící aktivaci, nebo už má aspoň
 * jeden zápis v deníku (převody z jiných systémů aktivaci nespouštějí, ale účtují). Začátek
 * účetnictví bere {@see AccountingPeriodRepository::knownAccountingStart()} — tentýž zdroj,
 * podle kterého zaúčtování hlídá `period_before_start`.
 *
 * Stejnou podmínku zrcadlí úklidová migrace 2413 (jednorázové SQL nad celou tabulkou).
 */
final class AiAccountingScope
{
    public const BEFORE_START = 'before_accounting_start';
    public const NOT_ACTIVE = 'accounting_not_active';

    /** @var array<int,array{active:bool,start:?string}> */
    private array $cache = [];

    public function __construct(
        private readonly Connection $db,
        private readonly AccountingPeriodRepository $periods,
    ) {}

    /** Kód důvodu, proč pohyb neklasifikovat, nebo null, když do účetnictví patří. */
    public function bankTransactionOutside(int $supplierId, ?string $postedAt): ?string
    {
        $state = $this->state($supplierId);
        if (!$state['active']) {
            return self::NOT_ACTIVE;
        }
        $date = $postedAt === null ? '' : substr($postedAt, 0, 10);
        if ($state['start'] !== null && $date !== '' && $date < $state['start']) {
            return self::BEFORE_START;
        }
        return null;
    }

    public function isAccountingActive(int $supplierId): bool
    {
        return $this->state($supplierId)['active'];
    }

    /** @return array{active:bool,start:?string} */
    private function state(int $supplierId): array
    {
        if (isset($this->cache[$supplierId])) {
            return $this->cache[$supplierId];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT s.accounting_activation_status IN ('completed','running') activated,
                    EXISTS (SELECT 1 FROM journal_entries je WHERE je.supplier_id = s.id) has_entries
               FROM supplier s WHERE s.id = ?"
        );
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $active = is_array($row) && ((int) $row['activated'] === 1 || (int) $row['has_entries'] === 1);
        return $this->cache[$supplierId] = [
            'active' => $active,
            'start' => $active ? $this->periods->knownAccountingStart($supplierId) : null,
        ];
    }
}
