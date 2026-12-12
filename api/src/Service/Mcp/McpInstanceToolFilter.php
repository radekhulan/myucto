<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mcp;

use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Payroll\PayrollInstanceAvailability;
use MyInvoice\Service\Stock\StockInstanceAvailability;

/**
 * Nástroje MCP modulů, které instalace nevystavuje (Sklad, Mzdy, typicky MyEET).
 *
 * Nástroj vypadne, když aspoň jedna jeho API operace (manifest `tool-routes.generated.json`)
 * vede na cestu modulu, kterou {@see \MyInvoice\Middleware\StockInstanceMiddleware}
 * nebo {@see \MyInvoice\Middleware\PayrollInstanceMiddleware} odmítne 404. Rozhodují
 * stejné predikáty cest, takže nabídka nemůže nabídnout nástroj, který vždy skončí 404.
 */
final class McpInstanceToolFilter
{
    /** @var list<string>|null */
    private ?array $unavailable = null;

    public function __construct(
        private readonly Config $config,
        private readonly string $manifestPath = __DIR__ . '/../../../../MCP/src/tool-routes.generated.json',
    ) {}

    /** @return list<string> jména nástrojů, které instalace nenabízí */
    public function unavailable(): array
    {
        if ($this->unavailable !== null) return $this->unavailable;
        $stock = StockInstanceAvailability::allows($this->config);
        $payroll = PayrollInstanceAvailability::allows($this->config);
        if ($stock && $payroll) return $this->unavailable = [];
        $json = @file_get_contents($this->manifestPath);
        $manifest = is_string($json) ? json_decode($json, true, 32) : null;
        if (!is_array($manifest)) return $this->unavailable = [];
        $names = [];
        foreach ($manifest as $name => $contract) {
            if (!is_string($name) || !is_array($contract['api'] ?? null)) continue;
            foreach ($contract['api'] as $operation) {
                $path = is_array($operation) && is_string($operation[1] ?? null)
                    ? (string) preg_replace('/\{[a-z_]+\}/', '1', $operation[1]) : '';
                if ((!$stock && StockInstanceAvailability::isModulePath($path))
                    || (!$payroll && PayrollInstanceAvailability::isModulePath($path))) {
                    $names[] = $name;
                    continue 2;
                }
            }
        }
        return $this->unavailable = $names;
    }

    public function allows(string $name): bool
    {
        return !in_array($name, $this->unavailable(), true);
    }

    /**
     * Zúží nabídku nástrojů. NULL (bez omezení) se změní na výčet ze všech nástrojů
     * jen tehdy, když nějaký nástroj vypadl.
     *
     * @param list<string>|null $allowed
     * @param list<string> $all
     * @return list<string>|null
     */
    public function restrict(?array $allowed, array $all): ?array
    {
        $unavailable = $this->unavailable();
        if ($unavailable === []) return $allowed;
        return array_values(array_diff($allowed ?? $all, $unavailable));
    }
}
