<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

use DateTimeImmutable;
use DomainException;
use InvalidArgumentException;

final readonly class PayrollTaxpayerDeclarationRequest
{
    public const MAX_EMPLOYEES = 100;
    public const DISABILITY_OPTIONS = ['none', 'first_second', 'third'];

    /**
     * @param non-empty-list<int> $employeeIds
     * @param array{basic:bool,student:bool,disability:'none'|'first_second'|'third',ztp_p:bool,children:list<array{id:int,order:int}>} $claims
     */
    private function __construct(
        public array $employeeIds,
        public int $year,
        public int $monthFrom,
        public int $monthTo,
        public int $pattern,
        public string $from,
        public string $to,
        public array $claims,
        public bool $late = false,
    ) {}

    public static function parse(mixed $body, string $operation): self
    {
        if (!is_array($body) || array_is_list($body)) {
            throw new InvalidArgumentException('Tělo požadavku musí být objekt.');
        }
        $employeeIds = $body['employee_ids'] ?? null;
        if (!is_array($employeeIds) || !array_is_list($employeeIds) || $employeeIds === []
            || count($employeeIds) > self::MAX_EMPLOYEES
        ) {
            throw new InvalidArgumentException('Vyberte jednoho až sto zaměstnanců.');
        }
        $ids = [];
        foreach ($employeeIds as $id) {
            if (!is_int($id) || $id <= 0) {
                throw new InvalidArgumentException('Identifikátor zaměstnance musí být kladné celé číslo.');
            }
            $ids[$id] = $id;
        }
        $ids = array_values($ids);
        if ($operation === 'pdf' && count($ids) !== 1) {
            throw new InvalidArgumentException('Pro stažení jednoho PDF vyberte jednoho zaměstnance.');
        }

        $year = $body['year'] ?? null;
        if (!is_int($year)) {
            throw new InvalidArgumentException('Zdaňovací rok musí být celé číslo.');
        }
        try {
            $pattern = PayrollTaxpayerDeclarationPdf::patternForYear($year);
        } catch (DomainException) {
            throw new InvalidArgumentException('Pro zvolený zdaňovací rok není dostupný vzor prohlášení.');
        }
        $monthFrom = array_key_exists('month_from', $body) ? $body['month_from'] : 1;
        $monthTo = array_key_exists('month_to', $body) ? $body['month_to'] : 12;
        if (!is_int($monthFrom) || !is_int($monthTo) || $monthFrom < 1 || $monthTo > 12 || $monthFrom > $monthTo) {
            throw new InvalidArgumentException('Zadejte platné pořadí počátečního a koncového měsíce v rozmezí 1 až 12.');
        }
        $late = array_key_exists('late_declaration', $body) ? $body['late_declaration'] : false;
        if (!is_bool($late)) {
            throw new InvalidArgumentException('Příznak dodatečného prohlášení musí mít hodnotu ano nebo ne.');
        }
        $claims = self::parseClaims(
            array_key_exists('claims', $body) ? $body['claims'] : [],
            $operation !== 'zip' && count($ids) === 1 ? $ids[0] : null,
            $pattern,
        );

        return new self(
            $ids,
            $year,
            $monthFrom,
            $monthTo,
            $pattern,
            sprintf('%04d-%02d-01', $year, $monthFrom),
            (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $monthTo)))->format('Y-m-t'),
            $claims,
            $late,
        );
    }

    /** @return array{basic:bool,student:bool,disability:'none'|'first_second'|'third',ztp_p:bool,children:list<array{id:int,order:int}>} */
    private static function parseClaims(mixed $claims, ?int $employeeId, int $pattern): array
    {
        if (!is_array($claims) || !array_is_list($claims)) {
            throw new InvalidArgumentException('Volby nároků musí být seznam.');
        }
        if ($claims !== [] && ($employeeId === null || count($claims) !== 1)) {
            throw new InvalidArgumentException('Nároky lze vybrat jen pro jednotlivý dokument.');
        }
        $item = $claims[0] ?? [];
        if ($claims !== [] && (!is_array($item) || ($item['employee_id'] ?? null) !== $employeeId)) {
            throw new InvalidArgumentException('Volby nároků musí patřit vybranému zaměstnanci.');
        }
        $disability = array_key_exists('disability', $item) ? $item['disability'] : 'none';
        if (!in_array($disability, self::DISABILITY_OPTIONS, true)) {
            throw new InvalidArgumentException('Vyberte platnou slevu na invaliditu.');
        }
        $student = self::flag($item, 'student');
        if ($student && $pattern < 28) {
            throw new InvalidArgumentException('Sleva na studenta není v tomto vzoru dostupná.');
        }

        return [
            'basic' => self::flag($item, 'basic'),
            'student' => $student,
            'disability' => $disability,
            'ztp_p' => self::flag($item, 'ztp_p'),
            'children' => self::parseChildren(array_key_exists('children', $item) ? $item['children'] : []),
        ];
    }

    private static function flag(array $item, string $key): bool
    {
        $value = array_key_exists($key, $item) ? $item[$key] : false;
        if (!is_bool($value)) {
            throw new InvalidArgumentException('Příznak nároku musí mít hodnotu ano nebo ne.');
        }

        return $value;
    }

    /** @return list<array{id:int,order:int}> */
    private static function parseChildren(mixed $children): array
    {
        if (!is_array($children) || !array_is_list($children) || count($children) > PayrollTaxpayerDeclarationPdf::MAX_CHILDREN) {
            throw new InvalidArgumentException('Do prohlášení vyberte nejvýše pět dětí.');
        }
        $ids = [];
        $orders = [];
        foreach ($children as $child) {
            $id = is_array($child) ? ($child['id'] ?? null) : null;
            $order = is_array($child) ? ($child['order'] ?? null) : null;
            if (!is_int($id) || $id <= 0 || !is_int($order) || $order < 0 || $order > 3) {
                throw new InvalidArgumentException('U každého vybraného dítěte zadejte platné pořadí uplatnění.');
            }
            if (isset($ids[$id]) || (($order === 1 || $order === 2) && isset($orders[$order]))) {
                throw new InvalidArgumentException('Dítě ani první a druhé pořadí se nesmí opakovat.');
            }
            $ids[$id] = true;
            $orders[$order] = true;
        }
        if ($children !== [] && !isset($orders[1]) && !isset($orders[2]) && !isset($orders[3])) {
            throw new InvalidArgumentException('Pro vyplnění tabulky zvolte alespoň jedno uplatňované dítě.');
        }

        return $children;
    }
}
