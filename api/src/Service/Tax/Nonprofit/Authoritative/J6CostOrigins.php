<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

/** Co o původu nákladových řádků posouzení prokazují vazby v účetnictví. Výpočet se ptá jen na řádky, o kterých rozhoduje. */
interface J6CostOrigins
{
    /**
     * - `document`: skupina nákladu, tedy faktura se všemi opravami nebo zápis se svými storny; null = řádek není zaúčtovaný,
     * - `linked`: záporný řádek prokazatelně opravuje náklad své skupiny,
     * - `earlier`: vazba prokazuje, že opravuje jen náklad z jiného než posuzovaného období,
     * - `offset`: kompenzace společné alokace, která jen vyrovnává svůj rozdělený náklad.
     *
     * @param list<int> $lineIds
     * @return array<int,array{document:?string,linked:bool,earlier:bool,offset:bool}>
     */
    public function of(array $lineIds): array;

    /**
     * Náklady posuzovaného období, ke kterým navázaná oprava může patřit ({@see \MyInvoice\Service\Accounting\Funding\CostCorrections::documentCosts()}).
     *
     * @param list<int> $lineIds
     * @return array<int,list<int>> oprava => řádky nákladů
     */
    public function costs(array $lineIds): array;
}
