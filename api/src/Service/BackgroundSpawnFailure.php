<?php

declare(strict_types=1);

namespace MyInvoice\Service;

use MyInvoice\Http\Json;
use Psr\Http\Message\ResponseInterface as Response;

/**
 * Proč se úloha na pozadí nespustila, srozumitelně pro správce.
 *
 * `code` je stabilní kód chyby API, `message` pevná česká hláška (přeložitelná
 * přes ErrorCatalog, bez cest a proměnných), `diag` technický detail do logu.
 */
final readonly class BackgroundSpawnFailure
{
    public const CODE_DISABLED = ProcessSpawnSupport::CODE;
    public const CODE_NO_PHP_CLI = 'no_php_cli';
    public const CODE_FAILED = 'spawn_failed';

    public const MESSAGE_NO_PHP_CLI_POSIX = 'PHP CLI binárka nenalezena. Nainstalujte prosím PHP CLI ve verzi aspoň '
        . PhpCliLocator::MIN_VERSION . ' a ověřte, že ho webový proces smí spustit; detail je v logu instalace.';
    public const MESSAGE_NO_PHP_CLI_WINDOWS = 'PHP CLI binárka nenalezena. Nastavte prosím cestu k php.exe; detail je v logu instalace.';
    public const MESSAGE_FAILED = 'Úlohu se nepodařilo spustit na pozadí. Detail je v logu instalace.';

    public function __construct(
        public string $code,
        public string $message,
        public string $diag = '',
    ) {}

    public static function processSpawnDisabled(): self
    {
        return new self(self::CODE_DISABLED, ProcessSpawnSupport::message(), ProcessSpawnSupport::diag());
    }

    public static function phpCliNotFound(string $diag = ''): self
    {
        $message = ProcessSpawnSupport::osFamily() === 'Windows'
            ? self::MESSAGE_NO_PHP_CLI_WINDOWS
            : self::MESSAGE_NO_PHP_CLI_POSIX;

        return new self(self::CODE_NO_PHP_CLI, $message, $diag);
    }

    public static function spawnFailed(string $diag = ''): self
    {
        return new self(self::CODE_FAILED, self::MESSAGE_FAILED, $diag);
    }

    /**
     * Důvod, proč nejde spustit CLI php, nebo null, když použitelné CLI existuje.
     * Zakázané spouštění procesů má přednost: bez něj se CLI ani nedá ověřit.
     */
    public static function forCliUnavailable(): ?self
    {
        if (ProcessSpawnSupport::isDisabled()) {
            return self::processSpawnDisabled();
        }

        return PhpCliLocator::resolve() === null
            ? self::phpCliNotFound('php cli not found (PHP_BINARY=' . PHP_BINARY . ')')
            : null;
    }

    /** Chyba API se stejným kódem a hláškou, jakou dostane job. */
    public function respond(Response $response, int $status = 500): Response
    {
        return Json::error($response, $this->code, $this->message, $status);
    }

    /** @return array{code:string, message:string} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'message' => $this->message];
    }
}
