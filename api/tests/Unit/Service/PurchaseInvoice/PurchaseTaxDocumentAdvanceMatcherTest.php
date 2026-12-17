<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Service\PurchaseInvoice;

use MyInvoice\Service\PurchaseInvoice\PurchaseTaxDocumentAdvanceMatcher as M;
use PHPUnit\Framework\TestCase;

/**
 * Pravidlo vazby samostatného přijatého DDKP na zálohu ({@see M}). Data odpovídají převodu
 * z POHODY, kde DDKP nese zastaralé číslo zálohy v textu: záloha jiného dodavatele, záloha
 * placená po částech, stejné číslo dokladu dodavatele, nejednoznačné úhrady a opravné DDKP.
 */
final class PurchaseTaxDocumentAdvanceMatcherTest extends TestCase
{
    private const VENDOR = 10;
    private const OTHER_VENDOR = 20;
    private const CZK = 1;

    public function testStaleTextLinksByVendorAmountAndPaymentDate(): void
    {
        $result = (new M())->match(
            [self::td(101, 1210.0, '2026-04-23', 'DD-1', 'TEST-ZF20')],
            [
                self::advance(1, 1210.0, 'TEST-ZF22', 'ZF-22', [['2026-04-23', 1210.0]]),
                self::advance(2, 500.0, 'TEST-ZF20', 'ZF-20', [['2026-04-01', 500.0]], self::OTHER_VENDOR),
            ],
        );

        self::assertSame([['tax_document_id' => 101, 'advance_id' => 1, 'key' => M::KEY_PAYMENT]], $result['links'],
            'Text odkazuje na zálohu jiného dodavatele, rozhoduje úhrada zálohy téhož dodavatele.');
        self::assertSame([], $result['ambiguous']);
    }

    public function testAdvancePaidInTwoPartsGetsTaxDocumentForEachPayment(): void
    {
        $result = (new M())->match(
            [self::td(101, 1000.0, '2026-06-23', 'DD-1', 'TEST-X'), self::td(102, 210.0, '2026-06-29', 'DD-2', 'TEST-X')],
            [self::advance(1, 1210.0, 'TEST-ZF38', 'ZF-38', [['2026-06-23', 1000.0], ['2026-06-29', 210.0]])],
        );

        self::assertSame([
            ['tax_document_id' => 101, 'advance_id' => 1, 'key' => M::KEY_PAYMENT],
            ['tax_document_id' => 102, 'advance_id' => 1, 'key' => M::KEY_PAYMENT],
        ], $result['links']);
    }

    public function testSameVendorDocumentNumberWinsOverPayment(): void
    {
        $result = (new M())->match(
            [self::td(101, 1210.0, '2026-09-29', 'VEND-77', null)],
            [
                self::advance(1, 1210.0, 'TEST-ZF53', 'VEND-77', []),
                self::advance(2, 1210.0, 'TEST-ZF54', 'ZF-54', [['2026-09-29', 1210.0]]),
            ],
        );

        self::assertSame([['tax_document_id' => 101, 'advance_id' => 1, 'key' => M::KEY_VENDOR_NUMBER]], $result['links']);
    }

    public function testTextNumberWithMatchingPaymentAmountLinks(): void
    {
        $result = (new M())->match(
            [self::td(101, 400.0, '2026-03-12', 'DD-1', 'TEST-ZF1'), self::td(102, 600.0, '2026-08-01', 'DD-2', 'TEST-ZF1')],
            [self::advance(1, 1000.0, 'TEST-ZF1', 'ZF-1', [['2026-03-12', 400.0], ['', 600.0]])],
        );

        self::assertSame([
            ['tax_document_id' => 101, 'advance_id' => 1, 'key' => M::KEY_TEXT],
            ['tax_document_id' => 102, 'advance_id' => 1, 'key' => M::KEY_TEXT],
        ], $result['links'], 'Částka uhrazená mimo MyÚčto (bez data) stačí klíči z textu, ne klíči podle data úhrady.');
    }

    public function testTwoAdvancesPaidSameAmountSameDayAreAmbiguous(): void
    {
        $result = (new M())->match(
            [self::td(101, 605.0, '2026-03-20', 'DD-1', null)],
            [
                self::advance(1, 605.0, 'TEST-ZF7', 'ZF-7', [['2026-03-20', 605.0]]),
                self::advance(2, 605.0, 'TEST-ZF8', 'ZF-8', [['2026-03-19', 605.0]]),
            ],
        );

        self::assertSame([], $result['links']);
        self::assertSame([1, 2], $result['ambiguous'][0]['advance_ids'] ?? null);
    }

    public function testTwoTaxDocumentsForOnePaymentAreAmbiguous(): void
    {
        $result = (new M())->match(
            [self::td(101, 605.0, '2026-03-20', 'DD-1', null), self::td(102, 605.0, '2026-03-21', 'DD-2', null)],
            [self::advance(1, 1210.0, 'TEST-ZF7', 'ZF-7', [['2026-03-20', 605.0], ['2026-05-20', 605.0]])],
        );

        self::assertSame([], $result['links']);
        self::assertSame([101, 102], array_column($result['ambiguous'], 'tax_document_id'));
    }

    public function testTaxDocumentsOverAdvanceAmountAreAmbiguous(): void
    {
        $result = (new M())->match(
            [self::td(101, 1210.0, '2026-04-23', 'DD-1', null)],
            [self::advance(1, 1210.0, 'TEST-ZF1', 'ZF-1', [['2026-04-23', 1210.0]], covered: 1210.0)],
        );

        self::assertSame([], $result['links'], 'Záloha už má DDKP na celou částku; druhý DDKP by ji přečerpal.');
        self::assertSame([101], array_column($result['ambiguous'], 'tax_document_id'));
    }

    public function testPaymentOutsideWindowDoesNotLink(): void
    {
        $result = (new M())->match(
            [self::td(101, 1210.0, '2026-05-23', 'DD-1', null)],
            [self::advance(1, 1210.0, 'TEST-ZF1', 'ZF-1', [['2026-04-23', 1210.0]])],
        );

        self::assertSame([], $result['links']);
        self::assertSame([101], $result['unmatched']);
    }

    public function testNegativeTaxDocumentLinksOnlyBySameVendorNumber(): void
    {
        $result = (new M())->match(
            [
                self::td(101, -143.0, '2026-06-16', 'DD-9', 'TEST-ZF1'),
                self::td(102, -50.0, '2026-06-16', 'ZF-2', null),
            ],
            [
                self::advance(1, 1210.0, 'TEST-ZF1', 'ZF-1', [['2026-06-16', 143.0]], covered: 1210.0),
                self::advance(2, 500.0, 'TEST-ZF2', 'ZF-2', [], covered: 500.0),
            ],
        );

        self::assertSame([['tax_document_id' => 102, 'advance_id' => 2, 'key' => M::KEY_VENDOR_NUMBER]], $result['links']);
        self::assertSame([['tax_document_id' => 101, 'hint_advance_ids' => [1]]], $result['negative'],
            'Opravný DDKP s číslem zálohy jen v textu zůstává k ruční kontrole (text je jen nápověda).');
    }

    public function testOtherCurrencyIsNotCandidate(): void
    {
        $result = (new M())->match(
            [self::td(101, 1210.0, '2026-04-23', 'DD-1', null)],
            [self::advance(1, 1210.0, 'TEST-ZF1', 'ZF-1', [['2026-04-23', 1210.0]], currency: 2)],
        );

        self::assertSame([], $result['links']);
    }

    /** @return array<string,mixed> */
    private static function td(int $id, float $total, string $taxDate, ?string $vendorNumber, ?string $textAdvance): array
    {
        return ['id' => $id, 'vendor_id' => self::VENDOR, 'currency_id' => self::CZK, 'total' => $total, 'tax_date' => $taxDate,
            'vendor_invoice_number' => $vendorNumber, 'text_advance' => $textAdvance];
    }

    /**
     * @param list<array{string,float}> $payments
     * @return array<string,mixed>
     */
    private static function advance(int $id, float $total, string $number, string $vendorNumber, array $payments, int $vendor = self::VENDOR, float $covered = 0.0, int $currency = self::CZK): array
    {
        return ['id' => $id, 'vendor_id' => $vendor, 'currency_id' => $currency, 'number' => $number, 'vendor_invoice_number' => $vendorNumber,
            'total' => $total, 'covered' => $covered,
            'payments' => array_map(static fn (array $p): array => ['date' => $p[0], 'amount' => $p[1]], $payments)];
    }
}
