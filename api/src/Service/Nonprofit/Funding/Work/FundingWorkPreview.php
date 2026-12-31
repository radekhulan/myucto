<?php
declare(strict_types=1);
namespace MyInvoice\Service\Nonprofit\Funding\Work;

/** Výsledek náhledu: provede se skutečné uložení a tahle výjimka jeho transakci vrátí zpět, takže náhled nemůže říct nic jiného. */
final class FundingWorkPreview extends \RuntimeException
{
    /** @param array<string,mixed> $result */
    public function __construct(public readonly array $result)
    {
        parent::__construct('Náhled zdroje se neukládá.');
    }
}
