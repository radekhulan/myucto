<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Match;

/**
 * Pozná platbu, kterou neposílá sám odběratel, ale platební brána nebo banka (výplata
 * plateb kartou, platební brány e-shopů). Takové platby chodí o stržený poplatek nižší
 * než faktura, kdežto o pár korun nižší platba od odběratele je nedoplatek, ne poplatek.
 * Proto se poplatek u jedné faktury nabízí jen u těchto protistran.
 */
final class PaymentGatewayCounterparty
{
    /** Hranice slova i pro česká písmena (`\b` bez UCP bere jen ASCII). */
    private const B = '(?<![\p{L}\p{N}])';
    private const E = '(?![\p{L}\p{N}])';

    private const GATEWAYS = 'gopay|comgate|the\s?pay|stripe|paypal|adyen|sumup|global\s+payments|gp\s?webpay|worldline|'
        . 'teya|banking\s+circle|pay\.nl|pay\.\s?n\.?v\.?|'
        . 'six\s+payment|shoptet\s+pay|twisto|skip\s?pay|barion|payu|klarna|mollie|braintree|nexi|platebn[ií]\s+br[aá]n[aay]?';

    /** Dopravci, kteří posílají vybrané dobírky souhrnně za víc faktur. */
    private const CARRIERS = 'ppl|dpd|gls|geis|z[aá]silkovna|packeta|[cč]esk[aá]\s+po[sš]ta|balikobot';

    /** Reference výplaty zpracovatele slepená s číslem obchodníka („…TEYA261130"). */
    private const REFERENCES = '\d{5,}teya\d{6}';

    private const BANKS = 'banka|bank|spořitelna|sporitelna|čsob|csob|raiffeisenbank|unicredit|moneta|fio';

    private const MESSAGE_ONLY = 'karetn[ií]\s+(?:transakce|termin[aá]l|platby)|v[yý]plata\s+(?:karet|plateb)|payout|settlement';

    public static function matches(?string $counterpartyName, ?string $message): bool
    {
        $name = trim((string) $counterpartyName);
        if ($name !== '' && preg_match(self::pattern(self::GATEWAYS . '|' . self::BANKS), $name) === 1) {
            return true;
        }
        $text = trim((string) $message);
        return $text !== '' && preg_match(self::pattern(self::GATEWAYS . '|' . self::MESSAGE_ONLY), $text) === 1;
    }

    /**
     * Souhrnná výplata prodejů: zpracovatel karet, brána nebo dopravce s dobírkami. Obecné
     * názvy bank sem nepatří, pod nimi chodí i běžný převod od klienta banky.
     */
    public static function isGateway(?string $counterpartyName, ?string $message): bool
    {
        $name = trim((string) $counterpartyName);
        if ($name !== '' && preg_match(self::pattern(self::GATEWAYS . '|' . self::CARRIERS), $name) === 1) {
            return true;
        }
        $text = trim((string) $message);
        return $text !== ''
            && preg_match(self::pattern(self::GATEWAYS . '|' . self::REFERENCES . '|' . self::MESSAGE_ONLY), $text) === 1;
    }

    private static function pattern(string $alternatives): string
    {
        return '/' . self::B . '(?:' . $alternatives . ')' . self::E . '/iu';
    }
}
