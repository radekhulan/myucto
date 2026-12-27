<?php

declare(strict_types=1);

namespace MyInvoice\Action\Accounting;

use Psr\Http\Message\ResponseInterface;

final class AiAssistantProposalWriteFailure extends \RuntimeException
{
    public function __construct(public readonly ResponseInterface $response)
    {
        parent::__construct('Účetní operace návrhu AI selhala.');
    }
}
