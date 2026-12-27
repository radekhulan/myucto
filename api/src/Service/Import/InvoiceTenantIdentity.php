<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Support\CompanyIdNormalizer;

final readonly class InvoiceTenantIdentity
{
    private const BUYER = '(?:odb[ěe]rate[lľ]|kupuj[íi]c[íi]|bill\h+to|buyer)';
    private const SELLER = '(?:dodavate[lľ]|prod[áa]vaj[íi]c[íi]|supplier|seller)';

    public const SWAP_WARNING = 'Import prohodil dodavatele a odběratele podle údajů aktivní firmy. Zkontrolujte strany i směr dokladu podle originálu.';

    private function __construct(public ?string $ic, private ?string $dic, private ?string $name) {}

    public static function load(Connection $db, int $supplierId): self
    {
        $stmt = $db->pdo()->prepare('SELECT ic, dic, company_name FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];

        return self::fromCompany($row['ic'] ?? null, $row['dic'] ?? null, $row['company_name'] ?? null);
    }

    public static function fromCompany(?string $ic, ?string $dic, ?string $name): self
    {
        return new self(
            CompanyIdNormalizer::ic($ic),
            CompanyIdNormalizer::dic($dic),
            CompanyIdNormalizer::nameKey($name),
        );
    }

    public function conflictingIdentifiers(?string $ic, ?string $dic): bool
    {
        return ($ic !== null && $this->ic !== null && CompanyIdNormalizer::ic($ic) !== $this->ic)
            || $this->matchesDic(['dic' => $dic]) === false;
    }

    public function matches(array $party): bool
    {
        $ic = CompanyIdNormalizer::ic((string) ($party['ic'] ?? ''));
        if ($ic !== null && $this->ic !== null) {
            return $ic === $this->ic;
        }

        return $this->matchesDic($party) ?? $this->matchesName($party) ?? false;
    }

    public function conflictsWithHeader(string $text, string $role): bool
    {
        $text = mb_substr($text, 0, 6000);
        $vendor = $role === LlmGatewayInterface::TENANT_ROLE_VENDOR;
        $expected = $vendor ? self::SELLER : self::BUYER;
        $opposite = $vendor ? self::BUYER : self::SELLER;
        $number = '\b\h*+:?\h*+i[čc]o?\h*+:?\h*+(\d{8})\b';
        if ($this->ic !== null && preg_match_all('/\b' . $expected . $number . '/iu', $text, $ids)) {
            return array_diff($ids[1], [$this->ic]) !== [];
        }
        if ($this->ic !== null && preg_match_all('/\b' . $opposite . $number . '/iu', $text, $ids)
            && in_array($this->ic, $ids[1], true)) {
            return true;
        }

        $pattern = '/^\h*' . $expected . '\b\h*+:?\h*+(?:\(\d+\)\h*)?(?:\R\h*)?([^\r\n\t:]{3,160})$/imu';
        if ($this->name !== null && preg_match_all($pattern, $text, $names)) {
            foreach ($names[1] as $name) {
                if (CompanyIdNormalizer::hasLegalForm($name) && CompanyIdNormalizer::nameKey($name) !== $this->name) {
                    return true;
                }
            }
        }
        return false;
    }

    public function warning(array $party, string $role, string $text): ?string
    {
        $dic = $this->matchesDic($party);
        $label = $role === LlmGatewayInterface::TENANT_ROLE_VENDOR ? 'dodavatele' : 'odběratele';
        if ($this->conflictsWithHeader($text, $role)) {
            return "Údaje {$label} v textu PDF neodpovídají aktivní firmě. Zkontrolujte strany dokladu podle originálu.";
        }
        if ($dic === false) {
            return "DIČ {$label} na dokladu se liší od DIČ aktivní firmy. Zkontrolujte doklad podle originálu.";
        }
        $ic = CompanyIdNormalizer::ic((string) ($party['ic'] ?? ''));
        if ($dic === null && ($ic === null || $this->ic === null) && $this->matchesName($party) === false) {
            return "Název {$label} na dokladu se liší od názvu aktivní firmy. Zkontrolujte, komu doklad patří.";
        }
        return null;
    }

    private function matchesDic(array $party): ?bool
    {
        $dic = CompanyIdNormalizer::dic((string) ($party['dic'] ?? ''));
        if ($dic === null || $this->dic === null) {
            return null;
        }
        if (ctype_digit($dic) && str_starts_with($this->dic, 'CZ')) {
            $dic = 'CZ' . $dic;
        }
        return $dic === $this->dic;
    }

    private function matchesName(array $party): ?bool
    {
        $name = CompanyIdNormalizer::nameKey((string) ($party['company_name'] ?? ''));
        return $name === null || $this->name === null ? null : $name === $this->name;
    }
}
