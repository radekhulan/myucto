<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Reports;

/**
 * Sestavu nelze postavit (neexistující období/účet, chybějící verze mapování
 * výkazu…). Nese strojový kód + HTTP status, aby ji navazující Action přeložila
 * na Json::error bez ztráty kontextu (stejný vzor jako Accounting\PostingException).
 */
final class ReportException extends \RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $httpStatus = 422,
        /** @var array<string,mixed> kontext pro log (bez dat pro klienta) */
        public readonly array $context = [],
    ) {
        parent::__construct($message);
    }

    public function turnoverDetails(): array
    {
        if ($this->errorCode !== 'net_turnover_membership_conflict') return [];
        $result = array_intersect_key($this->context, array_flip(['difference', 'mapping_fiscal_year', 'mapping_period_id']));
        foreach ($this->context['accounts'] ?? [] as $account) {
            $result['accounts'][] = array_intersect_key($account, array_flip([
                'account_code', 'name', 'issues', 'nature_amount', 'purpose_amount',
            ]));
        }
        return $result;
    }
}
