<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Unit\Action\Accounting;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Service\Accounting\Dimension\DimensionException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Response;

/** Odmítnuté promítnutí dimenzí do deníku je v účetních akcích odpověď s kódem a přílohou, ne chyba serveru. */
final class DimensionPostingErrorTest extends TestCase
{
    public function testDimensionRefusalKeepsStatusCodeAndContext(): void
    {
        $action = new class {
            use AccountingActionSupport;

            public function map(\Throwable $e): ResponseInterface
            {
                return $this->mapPostingError(new Response(), $e);
            }
        };

        $response = $action->map(new DimensionException('cancelled_pair_mismatch', 'Zápisy nesedí. Zápis: #10', 409, ['violations' => [['line' => 1]]]));

        self::assertSame(409, $response->getStatusCode());
        $body = (string) $response->getBody();
        self::assertStringContainsString('cancelled_pair_mismatch', $body);
        self::assertStringContainsString('violations', $body);
    }
}
