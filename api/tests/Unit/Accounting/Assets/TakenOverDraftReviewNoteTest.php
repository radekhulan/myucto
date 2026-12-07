<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Accounting\Assets;

use MyInvoice\Service\Accounting\Assets\TakenOverDraftActivation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Poznámka převodu „ke kontrole" v popisu převzaté karty: po potvrzeném zařazení se odstraní,
 * vlastní text účetní v popisu zůstane.
 */
final class TakenOverDraftReviewNoteTest extends TestCase
{
    /** @return iterable<string,array{0:?string,1:list<string>,2:?string}> */
    public static function descriptions(): iterable
    {
        yield 'POHODA, celý popis' => [
            'Převod z POHODY - ke kontrole: pohyb majetku druhu 1 (9 000,00 Kč) převod nepřebírá; majetkový účet se z počátečních stavů nepodařilo určit.',
            ['Převod z POHODY - ke kontrole: pohyb majetku druhu 1 (9 000,00 Kč) převod nepřebírá; majetkový účet se z počátečních stavů nepodařilo určit.'],
            null,
        ];
        yield 'POHODA s poznámkou účetní' => [
            "Převod z POHODY - ke kontrole: ověřte zůstatek.\nPoznámka účetní.",
            ['Převod z POHODY - ke kontrole: ověřte zůstatek.'],
            'Poznámka účetní.',
        ];
        yield 'Money S3' => [
            'Převod z Money S3 (karta č. 12) - ke kontrole: chybí plán.',
            ['Převod z Money S3 (karta č. 12) - ke kontrole: chybí plán.'],
            null,
        ];
        yield 'Stereo NX na konci věty' => [
            'Převzato ze Stereo NX. Výrobní číslo: A1. Ke kontrole: ve Stereo chybí datum zařazení.',
            ['Ke kontrole: ve Stereo chybí datum zařazení.'],
            'Převzato ze Stereo NX. Výrobní číslo: A1.',
        ];
        yield 'bez poznámky' => ['Linka v hale 2.', [], 'Linka v hale 2.'];
        yield 'prázdný popis' => [null, [], null];
    }

    /** @param list<string> $notes */
    #[DataProvider('descriptions')]
    public function testReviewNoteIsFoundAndRemoved(?string $description, array $notes, ?string $without): void
    {
        self::assertSame($notes, TakenOverDraftActivation::reviewNotes($description));
        self::assertSame($without, TakenOverDraftActivation::withoutReviewNote($description));
    }
}
