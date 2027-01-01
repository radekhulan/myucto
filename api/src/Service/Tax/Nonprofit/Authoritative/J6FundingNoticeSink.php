<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

/** Příjemce podkladů pro upozornění náhledu na financování. Do stránek, otisků ani potvrzení nevstupují. */
interface J6FundingNoticeSink
{
    /** @param iterable<array{source_id:string, funding_source_id:string, account_code:string, amount_cents:int, max_cents:int}> $rows {@see J6FundingResolver::zeroOverlaps()} */
    public function noteZeroOverlaps(iterable $rows): void;

    /** @param iterable<array{source_id:string, account_code:string, amount_cents:int}> $rows {@see J6CostCorrectionGuard::besideCapital()} */
    public function noteCorrectionsBesideCapital(iterable $rows): void;
}
