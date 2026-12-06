<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Anonymization;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Anonymization\NonprofitFundingCloneScrubber;
use MyInvoice\Service\Anonymization\Pseudonymizer;
use MyInvoice\Service\Anonymization\TextScrubber;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\J6SourceRules;
use PHPUnit\Framework\TestCase;

final class NonprofitFundingCloneScrubberTransformTest extends TestCase
{
    /** A6: verze pravidel čtečky v legacy snímku je kód, ne text: klon ji nemění, jinak by revize v klonu zastarala. */
    public function testLegacySnapshotKeepsSourceRulesVersion(): void
    {
        $class = new \ReflectionClass(NonprofitFundingCloneScrubber::class);
        $scrubber = $class->newInstanceWithoutConstructor();
        $class->getConstructor()->invoke($scrubber, $this->createStub(Connection::class),
            new TextScrubber(new Pseudonymizer('synthetic-funding-clone-rules')));
        $snapshot = [J6SourceRules::KEY => J6SourceRules::LATEST,
            'sources' => [['id' => 'line:5', 'description' => 'Synthetic donor clone-private@example.test']]];
        $out = $class->getMethod('transform')->invoke($scrubber, $snapshot);
        self::assertSame(J6SourceRules::LATEST, $out[J6SourceRules::KEY]);
        self::assertStringNotContainsString('clone-private@example.test', $out['sources'][0]['description'], 'Popis se anonymizuje.');
    }
}
