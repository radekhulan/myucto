<?php

declare(strict_types=1);

namespace MyInvoice\Tests\Support;

use DI\Container;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Currency\CnbYearRateSource;
use Psr\Container\ContainerInterface;

/**
 * Test převodu s cizí měnou: příprava kurzů ČNB ({@see \MyInvoice\Service\Migration\Shared\MigrationExchangeRates})
 * dostane syntetický roční lístek místo sítě. Pod PHPUnitem je jinak zdroj offline a převod
 * s cizí měnou by bez kurzů skončil blokující chybou `fx_rates_missing`.
 *
 * Kurzy, které lístek doplnil, {@see purgeSyntheticCnbRates()} smaže (jen řádky se syntetickou
 * hodnotou, kurz vložený testem zůstane), ať další testy na stejné databázi nevidí cizí kurzy.
 */
trait SyntheticCnbRates
{
    private ?FakeCnbYearRateSource $syntheticCnb = null;

    protected function useSyntheticCnbRates(ContainerInterface $container, bool $fail = false): FakeCnbYearRateSource
    {
        assert($container instanceof Container);
        $source = $fail ? new FakeCnbYearRateSource(true) : ($this->syntheticCnb ??= new FakeCnbYearRateSource());
        $container->set(CnbYearRateSource::class, $source);
        return $source;
    }

    /** Nový kontejner se syntetickým lístkem ČNB (test, který si kontejner staví průběžně). */
    protected function syntheticContainer(): ContainerInterface
    {
        $container = \MyInvoice\Bootstrap::buildContainer();
        $this->useSyntheticCnbRates($container);
        return $container;
    }

    protected function purgeSyntheticCnbRates(Connection $db): void
    {
        if ($this->syntheticCnb === null || $this->syntheticCnb->supplied === []) {
            return;
        }
        $pdo = $db->pdo();
        $delete = $pdo->prepare('DELETE FROM exchange_rates WHERE rate_date = ? AND currency_code = ? AND rate = ?');
        foreach ($this->syntheticCnb->supplied as $date => $rates) {
            foreach ($rates as $code => $rate) {
                $delete->execute([$date, $code, $rate]);
            }
        }
        $this->syntheticCnb->supplied = [];
    }
}
