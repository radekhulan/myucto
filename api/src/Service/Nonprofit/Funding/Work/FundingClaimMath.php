<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

/** Uznatelná dotace zdroje bez databáze (#403). Vše v haléřích. */
final class FundingClaimMath
{
    /**
     * Uznatelná dotace = nejnižší z přiznané částky, podílu na nákladech akce a nákladů hrazených ze zdroje. Podíl se počítá
     * přesným zlomkem a zaokrouhluje dolů na haléře. `decided_by` vypisuje všechny částky, které výsledek určily.
     *
     * @return array{cents:int,share_cents:?int,decided_by:list<string>}
     */
    public static function eligible(int $budget, ?string $percent, ?int $actionBudget, int $action, int $claimed): array
    {
        $action = max(0, $action);
        $share = match (true) {
            $percent !== null => (int) bcdiv(bcmul((string) $action, $percent, 4), '100', 0),
            $actionBudget !== null => (int) bcdiv(bcmul((string) $budget, (string) $action, 0), (string) $actionBudget, 0),
            default => null,
        };
        $limits = array_filter(['granted' => $budget, 'share' => $share, 'funded' => max(0, $claimed)], static fn(?int $cents): bool => $cents !== null);
        $cents = min($limits);
        return ['cents' => $cents, 'share_cents' => $share, 'decided_by' => array_keys($limits, $cents, true)];
    }

    /** Uznatelná částka zdroje závisí na nákladech akce. @param array<string,mixed> $source */
    public static function needsAction(array $source): bool
    {
        return $source['max_share_percent'] !== null || $source['action_budget_cents'] !== null;
    }
}
