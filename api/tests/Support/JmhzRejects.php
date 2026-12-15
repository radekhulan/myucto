<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSpecVersion;

/**
 * Označení testu, který dokazuje, že vykonávací kontrola katalogu ČSSZ
 * porušení odhalí („musí neprojít"). Jednotný způsob mapování testů na čísla
 * kontrol: generovaná pojistka JmhzControlRejectionCoverageTest z nich
 * skládá pokrytí a hlídá, že každá implementovaná nepropustná kontrola má
 * aspoň jeden takový test.
 *
 * Ročník 2026 kryje i sdílenou implementaci ročníku 2027. Kontrola, kterou
 * ročník 2027 vyhodnocuje vlastní implementací, potřebuje označení
 * s JmhzSpecVersion::V2027.
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class JmhzRejects
{
    /** @param list<int> $controlIds */
    public function __construct(
        public array $controlIds,
        public JmhzSpecVersion $version = JmhzSpecVersion::V2026,
    ) {}
}
