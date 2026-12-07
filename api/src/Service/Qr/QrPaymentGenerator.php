<?php

declare(strict_types=1);

namespace MyInvoice\Service\Qr;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\Payment\CzechBankAccountValidator;
use MyInvoice\Service\Payment\IbanValidator;
use Psr\Log\LoggerInterface;
use Rikudou\CzQrPayment\QrPayment as CzQrPayment;
use Rikudou\Iban\Iban\CzechIbanAdapter;
use SepaQr\SepaQrData;

/**
 * Generuje QR kód pro platbu:
 *   CZK → SPAYD format (Rikudou\CzQrPayment, čte každá česká bankovní app)
 *   EUR / non-CZK → SEPA EPC (smhg/sepa-qr-data)
 *
 * Vrací data URI (base64-encoded PNG) vhodný jako `<img src="...">` v HTML/PDF.
 */
final class QrPaymentGenerator
{
    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @param array $bank   bank_snapshot z faktury
     *                      pro CZK: ['account_number','bank_code','iban']
     *                      pro EUR: ['iban','bic']
     * @param string $supplierName   pro SEPA QR
     * @return string|null  data URI nebo null pokud nelze vygenerovat
     */
    /**
     * Zpráva pro příjemce v QR platbě vydané faktury podle jazyka dokladu.
     * Anglická faktura odchází zahraničnímu odběrateli — do jeho bankovní aplikace
     * nemá přijít česká „Faktura …", ale „Invoice …". Ostatní jazyky (cs) beze změny.
     */
    public static function invoiceMessage(string $varsymbol, ?string $language): string
    {
        $label = $language === 'en' ? 'Invoice' : 'Faktura';

        return $varsymbol !== '' ? $label . ' ' . $varsymbol : $label;
    }

    public function generate(
        string $currency,
        float $amount,
        string $varsymbol,
        array $bank,
        string $supplierName = '',
        ?\DateTimeImmutable $dueDate = null,
        ?string $message = null,
        bool $includeDueDate = false,
    ): ?string {
        if ($amount <= 0) {
            return null;
        }
        if ($currency === 'CZK' && $includeDueDate && $dueDate === null) {
            $this->logger->warning('QR due date omitted because it is missing or invalid.', [
                'currency' => $currency,
                'varsymbol' => $varsymbol,
            ]);
        }

        try {
            $payload = $this->buildPayload(
                $currency,
                $amount,
                $varsymbol,
                $bank,
                $supplierName,
                $dueDate,
                $message,
                $includeDueDate,
            );
        } catch (\Throwable $e) {
            $this->logger->warning('QR generation failed: ' . $e->getMessage(), [
                'currency' => $currency,
                'varsymbol' => $varsymbol,
            ]);
            return null;
        }

        if ($payload === null) {
            return null;
        }

        return self::png($payload, 2, true);
    }

    /** QR Platba ze zmrazeného tuzemského příkazu. Symboly i zpráva patří konkrétní transakci. */
    public static function domesticOrderItemPng(array $item, string $paymentDate): string
    {
        $amount = $item['amount'];
        if (is_float($amount) || is_int($amount)) {
            $amount = number_format($amount, 2, '.', '');
        }
        if ($item['currency'] !== 'CZK' || !preg_match('/^[0-9]{1,7}\.[0-9]{2}$/D', $amount) || (float) $amount <= 0) {
            throw new \DomainException('QR Platba podporuje částky v Kč do 9 999 999,99.');
        }
        // Dávka určuje přesnou částku a datum. Výchozí opakování neúspěšné platby
        // z fakturačního generátoru (X-PER) do platebního příkazu nepatří.
        $fields = [
            'SPD', '1.0',
            'ACC:' . self::domesticOrderIban($item),
            'AM:' . $amount,
            'CC:' . $item['currency'],
            'DT:' . (new \DateTimeImmutable($paymentDate))->format('Ymd'),
        ];
        foreach (['variable_symbol' => 'X-VS', 'constant_symbol' => 'X-KS', 'specific_symbol' => 'X-SS'] as $field => $tag) {
            if ($item[$field] === null) {
                continue;
            }
            if (!preg_match('/^[0-9]{1,10}$/D', $item[$field])) {
                throw new \DomainException('Platební symbol nelze zapsat do QR Platby.');
            }
            $fields[] = $tag . ':' . $item[$field];
        }
        $message = trim((string) ($item['message'] ?? $item['description'] ?? ''));
        if ($message !== '') {
            $fields[] = 'MSG:' . rawurlencode(mb_substr($message, 0, 60, 'UTF-8'));
        }
        return self::png(implode('*', $fields), 4, false);
    }

    private static function domesticOrderIban(array $item): string
    {
        $validator = new IbanValidator();
        $iban = $validator->normalize((string) ($item['iban'] ?? ''));
        if ($iban !== '' && (!preg_match('/^CZ[0-9]{22}$/D', $iban) || !$validator->isValid($iban))) {
            throw new \DomainException('QR Platba vyžaduje platný český IBAN příjemce.');
        }
        if (empty($item['account_number']) && $iban !== '') {
            return $iban;
        }
        $bank = (new CzechBankAccountValidator())->parse($item['account_number'] . '/' . $item['bank_code']);
        $nationalIban = (new CzechIbanAdapter($bank['account_number'], $bank['bank_code']))->asString();
        if ($iban !== '' && $iban !== $nationalIban) {
            throw new \DomainException('IBAN příjemce neodpovídá tuzemskému účtu příkazu.');
        }
        return $nationalIban;
    }

    private static function png(string $payload, int $quietZone, bool $base64): string
    {
        // PNG s pevnou velikostí — mPDF lépe handluje než SVG (SVG bez explicit size se nafukuje)
        $options = new QROptions([
            'outputInterface' => QRGdImagePNG::class,
            'eccLevel'        => EccLevel::M,
            'scale'           => 8,
            'outputBase64'    => $base64,
            'quietzoneSize'   => $quietZone,
        ]);
        return (new QRCode($options))->render($payload);
    }

    /**
     * Sestaví testovatelný platební descriptor před převodem na PNG.
     * Datum je opt-in a bez platné hodnoty se nikdy nenahrazuje dneškem.
     *
     * @param array<string,mixed> $bank
     */
    public function buildPayload(
        string $currency,
        float $amount,
        string $varsymbol,
        array $bank,
        string $supplierName = '',
        ?\DateTimeImmutable $dueDate = null,
        ?string $message = null,
        bool $includeDueDate = false,
    ): ?string {
        if ($amount <= 0) return null;

        return $currency === 'CZK'
            ? $this->buildCzk($amount, $varsymbol, $bank, $dueDate, $message, $includeDueDate)
            : $this->buildSepa($amount, $varsymbol, $bank, $supplierName, $message);
    }

    private function buildCzk(
        float $amount,
        string $varsymbol,
        array $bank,
        ?\DateTimeImmutable $dueDate = null,
        ?string $message = null,
        bool $includeDueDate = false,
    ): ?string {
        $accountNumber = (string) ($bank['account_number'] ?? '');
        $bankCode      = (string) ($bank['bank_code'] ?? '');
        $iban          = trim(str_replace(' ', '', (string) ($bank['iban'] ?? '')));

        // Preferuj explicitní účet+kód; když máme jen IBAN (typicky přijatá faktura
        // s jen IBANem), použij IBAN přímo. Účet+kód skládá český IBAN, proto jen
        // s českým kódem banky; u zahraničního (sort code) rozhoduje IBAN.
        if ($accountNumber !== '' && $bankCode !== ''
            && \MyInvoice\Service\Bank\AccountNumberNormalizer::canonicalBankCode($bankCode) !== null) {
            $payment = new CzQrPayment(new CzechIbanAdapter($accountNumber, $bankCode));
        } elseif ($iban !== '') {
            $payment = new CzQrPayment(new \Rikudou\Iban\Iban\IBAN($iban));
        } else {
            return null;
        }

        // VS pro SPAYD musí být jen číslice (max 10) — `varsymbol` může nést číslo
        // dokladu s pomlčkou/lomítkem (např. „2026-00001"), které banka odmítne.
        // Komentář naopak necháváme s původním číslem dokladu (čitelnější pro plátce).
        $vs = VariableSymbolNormalizer::forPayment($varsymbol);

        $payment->setAmount($amount)
            ->setCurrency('CZK')
            ->setConstantSymbol((string) $this->config->get('qr.czk_constant_symbol', '0308'))
            ->setComment($message ?? ('Faktura ' . $varsymbol));
        if ($includeDueDate && $dueDate !== null) {
            $payment->setDueDate($dueDate);
        }
        if ($vs !== '') {
            $payment->setVariableSymbol($vs);
        }

        return $payment->getQrString();
    }

    private function buildSepa(
        float $amount,
        string $varsymbol,
        array $bank,
        string $name,
        ?string $message = null,
    ): string {
        $iban = trim(str_replace(' ', '', (string) ($bank['iban'] ?? '')));
        if ($iban === '') {
            throw new \RuntimeException('IBAN je povinný pro SEPA QR');
        }

        $remittance = $message ?? ($varsymbol !== '' ? 'Faktura ' . $varsymbol : 'Faktura');

        return (string) (new SepaQrData())
            ->setName($name !== '' ? $name : 'MyUcto.cz')
            ->setIban($iban)
            ->setRemittanceText($remittance)
            ->setAmount($amount);
    }
}
