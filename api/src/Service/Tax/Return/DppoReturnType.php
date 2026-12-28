<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\TaxReturnRepository;

/**
 * Typ přiznání k DPPO (položka 04, `typ_dapdpp`). Jediná hodnota pro XML, výběr struktury
 * ({@see EpoFormPeriods::dppoFormCode()}), název souboru, upozornění i sestavu.
 *
 * Pokyny k položce 04 (DPPDP9 i DPPD10): A za zdaňovací období, L za období předcházející změně
 * zdaňovacího období, M za období počínající dnem vzniku poplatníka bez ohledu na jeho délku,
 * B při vstupu do likvidace (část období před ním), C v průběhu likvidace.
 * Ostatní typy (likvidační zůstatek, insolvence, přeměny) aplikace nesestavuje.
 *
 * Volba uživatele má přednost. Bez ní se L a B poznají podle navazujících účetních období, C podle dne
 * vstupu do likvidace a M se použije jen tehdy, když první účetní období v aplikaci
 * začíná dnem vzniku firmy podle ARES. Jinak zůstane A; nejde-li vznik ověřit, `needs_choice`.
 */
final class DppoReturnType
{
    public const REGULAR = 'A';
    public const PERIOD_CHANGE = 'L';
    public const FOUNDATION = 'M';
    public const LIQUIDATION_ENTRY = 'B';
    public const LIQUIDATION = 'C';
    /** @var list<string> */
    public const CHOICES = [self::REGULAR, self::FOUNDATION, self::PERIOD_CHANGE, self::LIQUIDATION_ENTRY, self::LIQUIDATION];

    public const DIFFERS = 'Podané přiznání má jiný typ přiznání (položka 04) než přiznání v aplikaci. Ověřte pole Typ přiznání v úpravách přiznání. Podané přiznání / aplikace: ';

    public function __construct(private readonly Connection $db) {}

    /**
     * @param array<string,mixed>|null $period účetní období (starts_on, ends_on)
     * @param array<string,mixed> $inputs uložené vstupy přiznání
     * @param array<string,mixed> $regular vstupy řádného přiznání téhož roku, u opravného a dodatečného
     * @return array{code:string,source:string,first_period:bool,founded_on:?string,needs_choice:bool}
     */
    public function resolve(int $supplierId, ?array $period, array $inputs, array $regular = []): array
    {
        $startsOn = substr((string) ($period['starts_on'] ?? ''), 0, 10);
        $first = $startsOn !== '' && !(new AccountingPeriodRepository($this->db))->existsBefore($supplierId, $startsOn);
        $founded = $this->foundedOn($supplierId) ?? self::date($inputs['founded_on'] ?? null) ?? self::date($regular['founded_on'] ?? null);
        $state = static fn (string $code, string $source, bool $ask = false): array => [
            'code' => $code, 'source' => $source, 'first_period' => $first, 'founded_on' => $founded, 'needs_choice' => $ask,
        ];
        foreach ([$inputs, $regular] as $stored) {
            if (in_array($stored['return_type'] ?? null, self::CHOICES, true)) {
                return $state($stored['return_type'], 'input');
            }
        }
        $byPeriods = $period === null ? null : $this->byPeriods($supplierId, $period);
        if ($byPeriods !== null) {
            return $state($byPeriods, 'periods');
        }
        if (!$first) {
            return $state(self::REGULAR, 'default');
        }
        if ($founded !== null) {
            return $founded === $startsOn ? $state(self::FOUNDATION, 'founded') : $state(self::REGULAR, 'default');
        }
        // Celý kalendářní rok s počátečními stavy je převzaté účetnictví, ne nová firma.
        $takenOver = str_ends_with($startsOn, '-01-01') && $this->hasOpeningEntry($supplierId, $startsOn, (string) $period['ends_on']);

        return $state(self::REGULAR, 'default', !$takenOver);
    }

    /** Typ, který plyne z navazujících účetních období a z likvidace, jinak null. */
    private function byPeriods(int $supplierId, array $period): ?string
    {
        $year = (int) ($period['fiscal_year'] ?? 0);
        $startsOn = substr((string) ($period['starts_on'] ?? ''), 0, 10);
        if ($year === 0 || $startsOn === '') {
            return null;
        }
        $calendar = (new AccountingPeriodRepository($this->db))->fiscalCalendar($supplierId);
        if ($calendar->isPeriodChange($year)) {
            return self::PERIOD_CHANGE;
        }
        if ($calendar->isBeforeSplit($year)) {
            return self::LIQUIDATION_ENTRY;
        }
        $enteredOn = $this->liquidationEnteredOn($supplierId);

        return $calendar->isAfterSplit($year) || ($enteredOn !== null && $startsOn >= $enteredOn) ? self::LIQUIDATION : null;
    }

    /** Den vstupu do likvidace podle nastavení firmy. */
    private function liquidationEnteredOn(int $supplierId): ?string
    {
        $stmt = $this->db->pdo()->prepare("SELECT tax_entity_status_date FROM supplier WHERE id = ? AND tax_entity_status = 'liquidation'");
        $stmt->execute([$supplierId]);

        return self::date($stmt->fetchColumn());
    }

    /** Upozornění na jiný typ v podaném přiznání, null při shodě nebo když ho podání neuvádí. */
    public static function difference(string $filed, string $own): ?string
    {
        return $filed === '' || $filed === $own ? null : self::DIFFERS . $filed . ' / ' . $own;
    }

    /** Typ řádného přiznání za období podle uložených vstupů. */
    public function forPeriod(int $supplierId, array $period): string
    {
        $row = (new TaxReturnRepository($this->db))->find($supplierId, (int) $period['fiscal_year'], 'po');

        return $this->resolve($supplierId, $period, (array) ($row['inputs'] ?? []))['code'];
    }

    /** Den vzniku firmy podle posledního dotazu do ARES; stáří nevadí, den vzniku se nemění. */
    public function foundedOn(int $supplierId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT JSON_VALUE(a.payload, '$.data.date_active')
               FROM supplier s JOIN ares_cache a ON a.ic = s.ic
              WHERE s.id = ?"
        );
        $stmt->execute([$supplierId]);

        return self::date($stmt->fetchColumn());
    }

    private function hasOpeningEntry(int $supplierId, string $startsOn, string $endsOn): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT 1 FROM journal_entries
              WHERE supplier_id = ? AND entry_date BETWEEN ? AND ? AND source_type = 'opening' AND posted_at IS NOT NULL
              LIMIT 1"
        );
        $stmt->execute([$supplierId, $startsOn, $endsOn]);

        return $stmt->fetchColumn() !== false;
    }

    private static function date(mixed $value): ?string
    {
        $date = is_string($value) ? substr(trim($value), 0, 10) : '';

        return IsoDate::isValid($date) ? $date : null;
    }
}
