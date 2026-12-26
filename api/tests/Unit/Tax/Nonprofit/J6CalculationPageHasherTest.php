<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Tax\Nonprofit;

use MyInvoice\Service\Anonymization\Streaming\CanonicalJsonSpool;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationPageHasher;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use PHPUnit\Framework\TestCase;

final class J6CalculationPageHasherTest extends TestCase
{
    /** Rychlé čtení uznává přesně tytéž stránky jako proudové ověření a pozměněnou odmítne. */
    public function testReadVerificationAgreesWithTheStoredHash(): void
    {
        $hasher = new J6CalculationPageHasher(new CanonicalJsonSpool());
        $rows = [['id' => 'line:1', 'amount_cents' => -100, 'text' => "Žluťoučký \"kůň\" / \\ \n \u{1F600}", 'none' => null, 'yes' => true, 'empty' => [], 'share' => 1.5,
            'map' => ['ž' => 1, 'a' => ['z' => 2, 'b' => 3], '10' => 1, '9' => 2]]];
        $page = $hasher->page('result', 0, $rows);
        $stored = json_decode(NonprofitTaxRules::canonicalJson($page['payload']), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($page['descriptor']['chunk_hash'], NonprofitTaxRules::hash($stored), 'Rychlá cesta stačí, na pomalou se nečeká.');
        $hasher->verifyRead($stored, $page['descriptor']['chunk_hash']);
        $stored['rows'][0]['amount_cents'] = -101;
        $this->expectException(\UnexpectedValueException::class);
        $hasher->verifyRead($stored, $page['descriptor']['chunk_hash']);
    }
}
