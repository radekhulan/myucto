<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payment;

use MyInvoice\Service\Ares\CrpDphClient;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Vat\VatStatusService;

final class VatRegistryAccountCheck
{
    public function __construct(private readonly CrpDphClient $registry) {}

    public static function dicDigits(?string $dic): ?string
    {
        $dic = strtoupper((string) preg_replace('/\s+/', '', (string) $dic));
        return preg_match('/^(?:CZ)?(\d{8,10})$/D', $dic, $match) === 1 ? $match[1] : null;
    }

    public function check(?string $dic, array $payee): array
    {
        $digits = self::dicDigits($dic);
        if ($digits === null) {
            return ['account_verified' => 'na', 'found' => false, 'unreliable' => null, 'accounts' => [],
                'dic' => null, 'office_code' => null, 'checked_at' => null];
        }

        $result = $this->registry->lookup($digits);
        $available = ($result['source'] ?? 'error') !== 'error';

        return [
            'account_verified' => self::status($result, $payee),
            'found' => $available && $result['found'],
            'unreliable' => $available ? $result['unreliable'] : null,
            'accounts' => array_column($result['accounts'], 'display'),
            'dic' => 'CZ' . $digits,
            'office_code' => $available ? ($result['fu_code'] ?: null) : null,
            'checked_at' => $available ? $result['checked_at'] : null,
        ];
    }

    public function checkInvoice(array $invoice): array
    {
        $check = $this->check($invoice['vendor_dic'] ?? null, self::invoicePayee($invoice));
        if ($check['checked_at'] === null) {
            $check['account_verified'] = $invoice['payment_registry_check']['status'] ?? $check['account_verified'];
        }
        return $check;
    }

    public static function requiresConfirmation(string $status): bool
    {
        return in_array($status, ['not_listed', 'unreliable'], true);
    }

    /**
     * Ručí příjemce za daň dodavatele (§ 109 ZDPH) a může ji zaplatit zvláštním způsobem
     * (§ 109a)? Jen když byl k DUZP přijatého plnění sám plátcem. Neplátce ani
     * identifikovaná osoba neručí, potvrzení rizika ani dělenou úhradu proto nedostanou.
     *
     * @param array<string,mixed> $invoice
     */
    public static function recipientLiable(\PDO $pdo, int $supplierId, array $invoice): bool
    {
        $date = self::liabilityDate($invoice);
        return $date === null || VatStatusService::payerAt($pdo, $supplierId, $date);
    }

    /** Rozhodné datum ručení: DUZP přijatého plnění, jinak datum vystavení. @param array<string,mixed> $invoice */
    public static function liabilityDate(array $invoice): ?string
    {
        $date = (string) (($invoice['tax_date'] ?? null) ?: ($invoice['issue_date'] ?? ''));
        return $date === '' ? null : $date;
    }

    public static function status(array $result, array $payee): string
    {
        if (($result['source'] ?? 'error') === 'error' || empty($result['found'])) {
            return 'na';
        }
        if ($result['unreliable'] === true) {
            return 'unreliable';
        }
        if (!self::hasAccount($payee)) {
            return 'na';
        }
        return self::accountMatches($payee, $result['accounts']) ? 'verified' : 'not_listed';
    }

    public static function hasAccount(array $payee): bool
    {
        return (trim((string) ($payee['account_number'] ?? '')) !== '' && trim((string) ($payee['bank_code'] ?? '')) !== '')
            || trim((string) ($payee['iban'] ?? '')) !== '';
    }

    public static function invoicePayee(array $invoice): array
    {
        return [
            'account_number' => $invoice['payment_account_number'] ?? null,
            'bank_code' => $invoice['payment_bank_code'] ?? null,
            'iban' => $invoice['payment_iban'] ?? null,
        ];
    }

    public static function accountMatches(array $payee, array $accounts): bool
    {
        $iban = self::compact((string) ($payee['iban'] ?? ''));
        $number = explode('/', self::compact((string) ($payee['account_number'] ?? '')), 2)[0];
        $bank = trim((string) ($payee['bank_code'] ?? ''));
        $domestic = $number !== '' && $bank !== '' ? $number . '/' . $bank : '';
        $ibanMatched = $iban === '';
        $domesticMatched = $domestic === '';

        foreach ($accounts as $account) {
            $publishedIban = self::compact((string) ($account['iban'] ?? ''));
            $publishedDomestic = (string) ($account['number'] ?? '') !== '' && (string) ($account['bank_code'] ?? '') !== ''
                ? (($account['prefix'] ?? '') !== '' ? $account['prefix'] . '-' : '') . $account['number'] . '/' . $account['bank_code']
                : '';
            $ibanMatched = $ibanMatched || ($publishedIban !== '' && $iban === $publishedIban)
                || ($publishedDomestic !== '' && self::domesticMatchesIban($publishedDomestic, $iban));
            $domesticMatched = $domesticMatched || ($publishedDomestic !== '' && self::domesticMatches($domestic, $publishedDomestic))
                || ($publishedIban !== '' && self::domesticMatchesIban($domestic, $publishedIban));
        }

        return ($domestic !== '' || $iban !== '') && $domesticMatched && $ibanMatched;
    }

    private static function domesticMatches(string $first, string $second): bool
    {
        return $first !== '' && substr($first, -5) === substr($second, -5)
            && AccountNumberNormalizer::equalsCzech($first, $second);
    }

    private static function domesticMatchesIban(string $domestic, string $iban): bool
    {
        return $domestic !== '' && AccountNumberNormalizer::czechIbanAccountPart($iban) !== null
            && substr($domestic, -4) === substr($iban, 4, 4)
            && AccountNumberNormalizer::equalsCzech($domestic, $iban);
    }

    private static function compact(string $value): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $value));
    }
}
