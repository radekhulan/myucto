<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mail;

use MyInvoice\Infrastructure\Config\Config;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\TransportInterface;

/**
 * Jméno, kterým se aplikace představí SMTP serveru (EHLO/HELO).
 *
 * Symfony Mailer bez nastavení posílá `[127.0.0.1]`. Některé servery takové spojení rovnou
 * ukončí, například `smtp-relay.gmail.com` odpoví `421-4.7.0 Try again later, closing
 * connection. (EHLO)`. Jméno se proto bere z domény v `app.url`, případně z `smtp.local_domain`.
 */
final class SmtpGreeting
{
    /** Koncovky jen pro vnitřní síť. Ve veřejném DNS nejsou, server by takové jméno mohl odmítnout. */
    private const INTERNAL_SUFFIXES = ['.local', '.localdomain', '.localhost', '.lan', '.home', '.internal', '.intranet', '.corp', '.home.arpa'];

    /**
     * Ruční `smtp.local_domain` má přednost (instalace na localhostu nebo ve vnitřní síti, server
     * s vlastními požadavky na jméno). Prázdná nebo neplatná hodnota se přeskočí.
     */
    public static function domain(Config $config): ?string
    {
        $explicit = rtrim(strtolower(trim((string) $config->get('smtp.local_domain', ''))), '.');

        return self::isHostname($explicit) ? $explicit : self::domainFromUrl((string) $config->get('app.url', ''));
    }

    private static function isHostname(string $host): bool
    {
        return str_contains($host, '.')
            && filter_var($host, FILTER_VALIDATE_IP) === false
            && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }

    /** Doména z `app.url`, nebo null, když adresa nemá veřejné doménové jméno (localhost, IP, vnitřní síť). */
    public static function domainFromUrl(string $appUrl): ?string
    {
        $host = rtrim(strtolower((string) (parse_url($appUrl, PHP_URL_HOST) ?: '')), '.');
        if ($host !== '' && preg_match('/[^\x00-\x7F]/', $host) === 1) {
            $host = function_exists('idn_to_ascii') ? (string) idn_to_ascii($host) : '';
        }
        if (!self::isHostname($host)) {
            return null;
        }
        foreach (self::INTERNAL_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) return null;
        }

        return $host;
    }

    /** Bez použitelné domény zůstává výchozí hodnota knihovny. */
    public static function apply(TransportInterface $transport, ?string $domain): void
    {
        if ($domain !== null && $transport instanceof SmtpTransport) {
            $transport->setLocalDomain($domain);
        }
    }

    /**
     * Doplní do hlášky původní odpověď serveru. Symfony při povinném TLS odmítnuté EHLO přebalí
     * do „TLS required but neither TLS or STARTTLS are in use.“ a skutečný důvod nechá jen
     * v předchozí výjimce. Přidává se jen zpráva transportu, ne text jiných výjimek.
     */
    public static function withServerReply(TransportExceptionInterface $e): TransportExceptionInterface
    {
        $reply = $e->getPrevious();
        if (!$reply instanceof TransportExceptionInterface
            || $reply->getMessage() === ''
            || str_contains($e->getMessage(), $reply->getMessage())
        ) {
            return $e;
        }
        $detailed = new TransportException($e->getMessage() . ' – ' . $reply->getMessage(), (int) $e->getCode(), $e);
        $detailed->appendDebug($e->getDebug());

        return $detailed;
    }
}
