<?php

declare(strict_types=1);

namespace MyInvoice\Service\Intrastat;

/**
 * Rozhodnutí, zda pohyb s partnerem v dané zemi patří do Intrastatu. Sdílí ho výkaz
 * (IntrastatService) i sledování prahu (IntrastatThresholdService), aby obě strany
 * počítaly stejné pohyby. Severní Irsko (XI) se pro zboží vykazuje jako stát EU.
 */
final class IntrastatCountryScope
{
    public const REPORTABLE = 'reportable';
    public const MISSING = 'missing';
    public const OUT_OF_SCOPE = 'out_of_scope';

    /** @var array<string,true> */
    private readonly array $eu;
    private readonly string $ownCountry;

    /** @param list<string> $euCountryCodes */
    public function __construct(string $ownCountry, array $euCountryCodes)
    {
        $eu = array_fill_keys(array_map('strtoupper', $euCountryCodes), true);
        $eu['XI'] = true;
        $this->eu = $eu;
        $this->ownCountry = strtoupper($ownCountry);
    }

    public function classify(string $partnerCountry): string
    {
        $country = strtoupper(trim($partnerCountry));
        if ($country === '') {
            return self::MISSING;
        }
        return $country !== $this->ownCountry && isset($this->eu[$country]) ? self::REPORTABLE : self::OUT_OF_SCOPE;
    }
}
