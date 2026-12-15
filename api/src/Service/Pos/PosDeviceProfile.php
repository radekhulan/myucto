<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pos;

enum PosDeviceProfile: string
{
    case Standard = 'standard';
    case Quick = 'quick';
    case Retail = 'retail';
    case Gastro = 'gastro';
    case Kitchen = 'kitchen';
}
