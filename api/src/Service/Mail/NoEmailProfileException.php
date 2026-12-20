<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mail;

/**
 * Pro e-mail se nenašel žádný odesílací profil a globální SMTP z konfigurace
 * není nastavené (prázdný host nebo ukázkový `smtp.example.com`), #581.
 *
 * Bez téhle pojistky by se Mailer pokusil připojit k ukázkovému serveru a uživatel
 * by místo příčiny (chybí výchozí nebo přiřazený profil) viděl chybu DNS.
 */
final class NoEmailProfileException extends \RuntimeException
{
    public const CODE = 'no_email_profile';

    public const COMPANY_MESSAGE = 'Firma nemá pro tento e-mail odesílací profil a globální SMTP server není nastavený. '
        . 'V Nastavení → Odesílací profily označte profil jako výchozí, nebo ho přiřaďte brandingovému profilu dokladu.';

    public const GLOBAL_MESSAGE = 'Globální SMTP server není nastavený (smtp.host v konfiguraci). '
        . 'Nastavte SMTP v konfiguraci instance, nebo použijte odesílací profil s vlastním SMTP.';
}
