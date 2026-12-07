<?php

declare(strict_types=1);

namespace MyInvoice\Action\Settings;

use MyInvoice\Bootstrap;
use MyInvoice\Http\Json;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DownloadMicrosoft365ImapSetupAction
{
    private const FILENAME = 'MyUcto-Microsoft365-IMAP-Setup.ps1';

    public function __invoke(Request $request, Response $response): Response
    {
        $path = Bootstrap::rootDir() . '/tools/scripts/' . self::FILENAME;
        $script = @file_get_contents($path);
        if ($script === false) {
            return Json::error($response, 'not_found', 'Skript pro nastavení Microsoft 365 není dostupný.', 404);
        }

        $response->getBody()->write($script);

        return $response
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Disposition', 'attachment; filename="' . self::FILENAME . '"')
            ->withHeader('Cache-Control', 'no-cache');
    }
}
