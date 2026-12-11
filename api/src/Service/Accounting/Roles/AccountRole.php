<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting\Roles;

/**
 * Role účtu: místo, kde aplikace sama vybírá účet podle pevného kódu analytiky ze
 * šablony osnovy MyÚčta (PHM 501.100, DPH výstup 343.200, sociální pojištění 336.100 …).
 *
 * Firma převedená z jiného programu může pod stejným číslem vést něco jiného, proto
 * role nese i vzory názvu, podle kterých se posoudí, zda účet roli odpovídá
 * ({@see AccountRoleMeaning}). Seznam všech rolí je {@see AccountRoleRegistry}.
 */
final class AccountRole
{
    /** Nastavení účetnictví (`accounting_supplier_settings.<sloupec>`), NULL = role vypnutá. */
    public const KIND_SETTING = 'setting';
    /** Předkontace: firemní `posting_rules` přebíjí globální šablonu, ta konstantu v kódu. */
    public const KIND_RULE = 'rule';
    /** Předkontace mezd (`payroll_employer_settings.<sloupec>`), bez nastavení výchozí účet. */
    public const KIND_PAYROLL = 'payroll';

    /**
     * @param list<array{key:string,side:string,without_rate_rules?:bool}> $uses u předkontace
     *        klíč a strana, na které role účet nese; `without_rate_rules` = cesta platí jen
     *        u firmy bez předkontací DPH po sazbách (zálohové daňové doklady)
     * @param string|null $require vzor, který název účtu role MUSÍ obsahovat
     * @param string|null $own vzor vlastního významu (chrání před $conflict)
     * @param string|null $conflict vzor opačného významu (zdravotní u sociálního …)
     * @param (\Closure(string):bool)|null $requires místo vzoru `require` sdílený rozpoznávač
     *        (PHM: {@see \MyInvoice\Service\Logbook\Fuel\FuelKeywords}, ať kniha jízd a role
     *        účtu nerozhodnou o tomtéž textu opačně)
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $defaultCode,
        public readonly string $kind,
        public readonly string $where,
        public readonly ?string $setting = null,
        public readonly array $uses = [],
        public readonly ?string $require = null,
        public readonly ?string $own = null,
        public readonly ?string $conflict = null,
        public readonly ?\Closure $requires = null,
    ) {}

    public function synthetic(): string
    {
        return substr($this->defaultCode, 0, 3);
    }

    /** Vstupní, nebo výstupní DPH u rolí, které mají předkontace po sazbách. */
    public function vatDirection(): ?string
    {
        return match ($this->key) {
            AccountRoleRegistry::VAT_INPUT => 'input',
            AccountRoleRegistry::VAT_OUTPUT => 'output',
            default => null,
        };
    }
}
