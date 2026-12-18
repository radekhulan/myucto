<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Absence;

/**
 * Nepřítomnost s náhradou mzdy nemá v okně žádnou publikovanou směnu.
 *
 * Náhrada se počítá z neodpracovaných směn, takže bez rozvrhu vyjde nula.
 * Výjimka nese vztah a měsíc, aby odpověď mohla poslat uživatele rovnou
 * do Docházky a směn, kde se směny rozvrhnou podle kalendáře.
 */
final class PayrollAbsenceShiftsMissingException extends \InvalidArgumentException
{
    public function __construct(
        public readonly int $employmentId,
        public readonly string $dateFrom,
        public readonly string $dateTo,
        public readonly bool $calendarMissing = false,
    ) {
        parent::__construct($calendarMissing
            ? "Ke dni {$dateFrom} chybí platný rovnoměrný pracovní kalendář i publikovaná směna. V Docházce a směnách doplňte skutečný rozvrh vztahu a schválení zopakujte."
            : "Pracovní vztah nemá v době {$dateFrom} až {$dateTo} žádnou publikovanou směnu. V Docházce a směnách zadejte skutečné směny nebo použijte „Rozvrhnout směny podle kalendáře“. Pokud kalendář chybí, založte ho podle sjednaného rozvrhu.");
    }

    public function period(): string
    {
        return substr($this->dateFrom, 0, 7);
    }
}
