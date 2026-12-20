<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

interface IntrastatDataSource
{
    /** @return array{vat_id:?string,country_iso2:string}|null */
    public function declarant(int $supplierId): ?array;

    /** @return list<string> */
    public function euCountryCodes(): array;

    /** @return list<array<string,mixed>> */
    public function movementRows(int $supplierId, string $from, string $toExclusive, string $direction): array;

    /**
     * Součty hodnot pohybů za měsíc, kód KN8 a stát partnera ze stejného zdroje jako {@see movementRows()}.
     * `incomplete_count` = řádky, u nichž nelze určit hodnotu v Kč (do `value_czk` nevstupují).
     *
     * @return list<array{month:int,cn8_code:?string,partner_country:string,line_count:int,incomplete_count:int,value_czk:int}>
     */
    public function monthlyTotals(int $supplierId, string $from, string $toExclusive, string $direction): array;
}
