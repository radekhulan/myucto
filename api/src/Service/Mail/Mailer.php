<?php

declare(strict_types=1);

namespace MyInvoice\Service\Mail;

use DateTimeImmutable;
use MyInvoice\Bootstrap;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\NamedLockName;
use MyInvoice\Repository\EmailProfileRepository;
use MyInvoice\Repository\EmailTemplateRepository;
use MyInvoice\Repository\SupplierEmailTemplateRepository;
use MyInvoice\Service\Branding\AccentColor;
use MyInvoice\Service\Mail\RateLimit\MailOutbox;
use MyInvoice\Service\Mail\RateLimit\MailRateLimitEventLog;
use MyInvoice\Service\Mail\RateLimit\MailRateLimiter;
use MyInvoice\Service\Mail\RateLimit\MailRecipientBatcher;
use MyInvoice\Service\Mail\RateLimit\MailSendCounter;
use MyInvoice\Service\SalesQuote\QuoteDeliveryRecorder;
use MyInvoice\Service\SalesQuote\QuoteMailer;
use MyInvoice\Service\Signing\Email\EmailSigningService;
use MyInvoice\Service\System\ManagedModeGuard;
use MyInvoice\Service\Auth\SecretEncryption;
use MyInvoice\Service\InstanceAdmin\InstanceSmtpRepository;
use MyInvoice\Service\InstanceAdmin\NeutralSmtpTestSender;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Mailer as SymfonyMailer;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\Smtp\Auth\CramMd5Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\LoginAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\PlainAuthenticator;
use Symfony\Component\Mailer\Transport\Smtp\Auth\XOAuth2Authenticator;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Crypto\DkimSigner;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Header\MailboxListHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\RawMessage;
use Twig\Environment;
use Twig\Extension\SandboxExtension;
use Twig\Loader\FilesystemLoader;
use Twig\Sandbox\SecurityPolicy;

/**
 * Wrapper nad Symfony Mailer + Twig pro renderování šablon.
 *
 * Použití:
 *   $mailer->sendTemplate('password_reset', 'cs', ['user@example.com'], ['name' => 'Jan Novák', 'resetLink' => '...']);
 *
 * Šablony jsou v api/templates/email/<code>.<lang>.{html,txt}.twig.
 */
final class Mailer
{
    private ?SymfonyMailer $mailer = null;
    private mixed $transport = null;
    /** @var array<string,TransportInterface> */
    private array $profileTransports = [];
    private ?Environment $twig = null;
    private ?array $supplierFooter = null;

    /** Brzda odchozí pošty (H-16) — staví se líně, viz {@see self::throttle()}. */
    private ?MailRateLimiter $throttle = null;
    private ?MailOutbox $outbox = null;
    /** Reentrance guard: vyprazdňování fronty volá zpátky sendTemplateDetailed(). */
    private bool $draining = false;
    private bool $instanceSmtpLoaded = false;
    private ?array $instanceSmtp = null;

    public function __construct(
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        private readonly Connection $db,
        private readonly EmailTemplateRepository $templates,
        private readonly ?EmailSigningService $emailSigning = null,
        private readonly ?EmailProfileRepository $emailProfiles = null,
        private readonly ?SentMailAppenderInterface $sentMailImap = null,
        ?MailRateLimiter $rateLimiter = null,
        private readonly ?InvoiceIsdocAttachments $invoiceIsdoc = null,
        private readonly ?\MyInvoice\Service\ActivityLogger $activity = null,
    ) {
        // ⚠️ Vědomě NENÍ promoted readonly property: PHP-DI optional class-param
        // nevyplní, takže by tu při ručním bindingu v Bootstrapu zůstal null a
        // brzda by TIŠE nedělala nic. Null tady proto neznamená „vypnuto", jen
        // „postav si výchozí" — viz throttle().
        $this->throttle = $rateLimiter;
    }

    /**
     * @param string[]      $to
     * @param array<string,mixed> $vars
     * @param string[]      $cc
     * @param string[]      $bcc
     * @param array<int,array{path?:string,content?:string,name:string,contentType:string,invoice_isdoc?:bool}> $attachments
     * @param ?int          $userId Přihlášený uživatel pro výběr user podpisového profilu.
     * @param array<string,mixed>|null $emailProfileOverride Explicitní profil pro test konfigurace.
     * @param ?int $templateSupplierId Firma z důvěryhodného dokladu/operace, nikdy z fallbacku pro branding.
     * @return string Krátký SMTP server response z poslední odpovědi (např.
     *               „250 2.0.0 Ok: queued as ABCDEF"). Plný transcript jde
     *               do log/myinvoice-*.log na úrovni info.
     */
    public function sendTemplate(
        string $code,
        string $locale,
        array $to,
        array $vars,
        ?string $subjectOverride = null,
        array $cc = [],
        array $bcc = [],
        array $attachments = [],
        ?int $userId = null,
        ?array $emailProfileOverride = null,
        ?int $templateSupplierId = null,
    ): string {
        try {
            return $this->sendTemplateDetailed(
                $code,
                $locale,
                $to,
                $vars,
                $subjectOverride,
                $cc,
                $bcc,
                $attachments,
                $userId,
                $emailProfileOverride,
                $templateSupplierId,
            )['smtp_response'];
        } catch (MailDeliveredArchiveException $e) {
            return $e->smtpResponse();
        }
    }

    /**
     * @param string[]      $to
     * @param array<string,mixed> $vars
     * @param string[]      $cc
     * @param string[]      $bcc
     * @param array<int,array{path?:string,content?:string,name:string,contentType:string,invoice_isdoc?:bool}> $attachments
     * @param ?int          $userId Přihlášený uživatel pro výběr user podpisového profilu.
     * @param array<string,mixed>|null $emailProfileOverride Explicitní profil pro test konfigurace.
     * @param ?int $templateSupplierId Firma z důvěryhodného dokladu/operace, nikdy z fallbacku pro branding.
     * @return array{
     *   smtp_response:string,
     *   imap_append:array{status:'skipped'|'saved'|'failed',folder:?string,error:?string}
     * }
     */
    public function sendTemplateDetailed(
        string $code,
        string $locale,
        array $to,
        array $vars,
        ?string $subjectOverride = null,
        array $cc = [],
        array $bcc = [],
        array $attachments = [],
        ?int $userId = null,
        ?array $emailProfileOverride = null,
        ?int $templateSupplierId = null,
        bool $keepOutboxRow = false,
    ): array {
        if ((bool) $this->config->get('demo.enabled', false)) {
            throw new DemoModeMailBlockedException('Demo režim neodesílá e-maily.');
        }
        // Prázdný jednorázový předmět (API/MCP posílá `""`) není předmět — jinak by
        // odešel e-mail s prázdnou hlavičkou Subject místo předmětu šablony či klienta.
        if ($subjectOverride !== null && trim($subjectOverride) === '') {
            $subjectOverride = null;
        }

        if ($this->invoiceIsdoc !== null) {
            $attachments = $this->invoiceIsdoc->forEmail($code, $vars, $attachments, $userId);
        }

        // ── H-16: brzda odchozí pošty ────────────────────────────────────────
        // Pořadí NENÍ libovolné: nejdřív dělení dávky, teprve pak brzda.
        // Limit hostingu počítá ZPRÁVY (SMTP transakce), takže kolik jich
        // z dávky vznikne musíme vědět dřív, než se ptáme, jestli se vejdou.
        $throttle = $this->throttle();
        $now = new DateTimeImmutable('now');

        $batches = MailRecipientBatcher::split($to, $cc, $bcc, $throttle->maxRecipientsPerMessage());
        if (count($batches) > 1) {
            // ⚠️ Nad 100 příjemců je odmítnutí TRVALÉ — fronta by zprávu jen
            // po hodině ztratila. Dělení proto musí proběhnout tady, ne až
            // v reakci na chybu.
            $this->logger->info('mail.batch_split', [
                'template'      => $code,
                'recipients'    => MailRecipientBatcher::envelopeSize($to, $cc, $bcc),
                'messages'      => count($batches),
                'max_per_message' => $throttle->maxRecipientsPerMessage(),
            ]);

            $last = null;
            $deferred = 0;
            foreach ($batches as $batch) {
                $result = $this->sendTemplateDetailed(
                    $code,
                    $locale,
                    $batch['to'],
                    $vars,
                    $subjectOverride,
                    $batch['cc'],
                    $batch['bcc'],
                    $attachments,
                    $userId,
                    $emailProfileOverride,
                    $templateSupplierId,
                    $keepOutboxRow,
                );
                if (($result['deferred'] ?? false) === true) {
                    $deferred++;
                }
                $last = $result;
            }

            return [
                'smtp_response' => (string) ($last['smtp_response'] ?? ''),
                'imap_append'   => $last['imap_append'] ?? ['status' => 'skipped', 'folder' => null, 'error' => null],
                'batches'       => count($batches),
                'deferred'      => $deferred > 0,
            ];
        }

        $envelopeSize = MailRecipientBatcher::envelopeSize($to, $cc, $bcc);

        // Odložené zprávy odcházejí při dalším průchodu cronu. Pod webem se
        // fronta nevyprazdňuje ZÁMĚRNĚ — uživatel by čekal na odeslání cizích
        // e-mailů uprostřed svého requestu.
        $this->drainDeferredIfCli($now);

        $decision = $throttle->decide($now);
        if ($decision->isDeferred()) {
            if ($keepOutboxRow) {
                return [
                    'smtp_response' => $decision->smtpResponse(),
                    'imap_append' => ['status' => 'skipped', 'folder' => null, 'error' => null],
                    'deferred' => true,
                    'retry_at' => $decision->retryAt ?? $now,
                ];
            }
            $queuedId = $this->outbox()->enqueue(
                $now,
                $decision->retryAt ?? $now,
                $code,
                $locale,
                $envelopeSize,
                $decision->window,
                [
                    'to'               => array_values($to),
                    'cc'               => array_values($cc),
                    'bcc'              => array_values($bcc),
                    'vars'             => $vars,
                    'subject_override' => $subjectOverride,
                    'attachments'      => $attachments,
                    'user_id'          => $userId,
                    'email_profile'    => $emailProfileOverride,
                    'template_supplier_id' => $templateSupplierId,
                ],
            );

            if ($queuedId !== null) {
                $this->logger->warning('mail.deferred', [
                    'template'   => $code,
                    'outbox_id'  => $queuedId,
                    'recipients' => $envelopeSize,
                    'retry_at'   => $decision->retryAt?->format('Y-m-d H:i:s'),
                ] + $decision->toArray());

                return [
                    'smtp_response' => $decision->smtpResponse(),
                    'imap_append'   => ['status' => 'skipped', 'folder' => null, 'error' => null],
                    'deferred'      => true,
                    'outbox_id'     => $queuedId,
                ];
            }

            // Fronta nepřijala zprávu (chybí tabulka, neserializovatelné
            // proměnné). Pošli ji rovnou — 451 od hostingu ji podrží ve
            // FRONTĚ, kdežto zahození by ji ztratilo.
            $this->logger->error('mail.defer_enqueue_failed_sending_anyway', [
                'template' => $code,
            ] + $decision->toArray());
        }

        $twig = $this->twig();

        $vars['locale'] = $locale;
        $managedSystemMail = (new ManagedModeGuard($this->config))->isManaged()
            && in_array($code, ['password_reset', 'user_invite', 'user_sso_invite', 'login_otp'], true);
        if ($managedSystemMail) {
            $vars['supplier'] = null;
        } elseif (!isset($vars['supplier'])) {
            $vars['supplier'] = $this->loadSupplierFooter();
        }
        // Pre-compute display dimensions pro logo (HTML width/height attributy
        // — email klienti respektují líp než CSS max-height, viz Outlook).
        if (is_array($vars['supplier'] ?? null)) {
            $vars['supplier'] = $this->addLogoDisplaySize($vars['supplier']);
        }

        // QR platba: generátor vrací `data:image/png;base64,…` URI. Gmail, Outlook
        // a další klienti ale blokují `data:` URI v `<img src>` (issue #51 — QR
        // se na faktuře v PDF/webu zobrazí, v emailu ne). Řešením je inline CID
        // attachment — stejně jako supplier logo. Dekódujeme bytes, přepíšeme var
        // na `cid:qr_payment` (šablony používají `<img src="{{ qr_data_uri }}">`)
        // a vlastní embed proběhne po vytvoření $email níže.
        $qrEmbed = null;
        if (!empty($vars['qr_data_uri']) && is_string($vars['qr_data_uri'])) {
            $qrEmbed = $this->decodeDataUri($vars['qr_data_uri']);
            if ($qrEmbed !== null) {
                $vars['qr_data_uri'] = 'cid:qr_payment';
            }
        }

        // Pokud je v DB override, vyrenderuj přímo ze stringu (vyšší priorita než file).
        $resolved = $this->templateResolver()->resolve($code, $locale, $templateSupplierId);
        $dbTpl = $resolved['source'] !== 'default' ? $resolved : null;

        if ($dbTpl !== null) {
            // DB šablona je editovatelná adminem — sandboxujeme proti SSTI
            $sandbox = $this->sandboxedTwig();
            // Předmět podle klienta (InvoiceEmailVarsBuilder, #277) přebíjí předmět
            // šablony; ustoupí jen explicitnímu předmětu pro jedno odeslání. Je to
            // hotový text, ne Twig — přes sandbox by se HTML-escapoval a složená
            // závorka v názvu klienta by šablonu rozbila.
            $clientSubject = is_string($vars['client_subject'] ?? null) && $vars['client_subject'] !== ''
                ? $vars['client_subject']
                : null;
            if ($subjectOverride === null && $clientSubject !== null) {
                $vars['subject'] = $clientSubject;
            } else {
                $subjectTemplate = $subjectOverride ?? $dbTpl['subject'];
                $vars['subject'] = $sandbox->createTemplate($subjectTemplate)->render($vars);
            }
            $html = $sandbox->createTemplate($dbTpl['body_html'])->render($vars);
            $text = $sandbox->createTemplate($dbTpl['body_text'])->render($vars);
        } else {
            $resolvedLocale = $resolved['resolved_locale'];
            $htmlTemplate = "{$code}.{$resolvedLocale}.html.twig";
            $textTemplate = "{$code}.{$resolvedLocale}.txt.twig";
            if (!$twig->getLoader()->exists($htmlTemplate)) {
                $htmlTemplate = "{$code}.cs.html.twig";
                $textTemplate = "{$code}.cs.txt.twig";
            }
            // Předmět z vars (faktura: předmět klienta nebo výchozí) má přednost před
            // jednorázovým předmětem stejně jako dřív. Změna by přepsala předmět
            // e-mailů API/MCP volajícím, kteří `subject_override` posílají už dnes.
            if (!isset($vars['subject'])) {
                $vars['subject'] = $subjectOverride ?? $this->defaultSubject($code, $locale);
            }
            $html = $twig->render($htmlTemplate, $vars);
            $text = $twig->render($textTemplate, $vars);
        }

        // From: per-supplier override (vars['supplier'].email + display_name) > globální cfg
        $globalFromEmail = (string) ($this->instanceSmtp()['from_email'] ?? $this->config->get('smtp.from_email'));
        $globalFromName  = (string) $this->config->get('smtp.from_name');
        $supplier = is_array($vars['supplier'] ?? null) ? $vars['supplier'] : null;
        // Ve frontě zůstává jen příznak ručního odeslání a ID uživatele. Oprávněný
        // profil i aktuální adresu načteme až při doručení, stejně jako firemní profil.
        $senderId = $code === 'invoice_send' && ($vars['invoice_sender_by_login'] ?? false) === true ? $userId : null;
        // Profil zvolený volajícím (API `email_profile_id`) jde frontou taky jen jako ID.
        $requestedProfileId = is_int($vars['requested_email_profile_id'] ?? null) ? $vars['requested_email_profile_id'] : null;
        $emailProfile = $managedSystemMail ? null : ($emailProfileOverride ?? $this->defaultEmailProfile($supplier, $senderId, $requestedProfileId));
        $fromName = $globalFromName;
        if ($supplier !== null) {
            $supName = (string) ($supplier['display_name'] ?? $supplier['company_name'] ?? '');
            if ($supName !== '') $fromName = $supName;
        }
        $fromEmail = $globalFromEmail;
        if ($emailProfile !== null) {
            $fromEmail = (string) $emailProfile['from_email'];
            $profileFromName = trim((string) ($emailProfile['from_name'] ?? ''));
            if ($profileFromName !== '') {
                $fromName = $profileFromName;
            }
        }

        $email = (new Email())
            ->from(new Address($fromEmail, $fromName))
            ->subject((string) $vars['subject'])
            ->html($html)
            ->text($text);
        $this->stampInstanceHeader($email);

        // Per-supplier branding logo jako CID inline image — je-li `email_branding_enabled`
        // a logo soubor existuje. Twig používá `cid:supplier_logo` jako image src.
        if ($supplier !== null
            && !empty($supplier['email_branding_enabled'])
            && !empty($supplier['logo_path'])
            && !empty($supplier['id'])
        ) {
            // SafeLogoPath: defense-in-depth proti LFI přes podstrčený logo_path
            // (security report @andrejtomci #2). Resolve vrátí null pokud cesta
            // neukazuje do storage/supplier-logos/sup-{id}.{png|svg|...}.
            $logoAbs = SafeLogoPath::resolve((string) $supplier['logo_path'], (int) $supplier['id']);
            if ($logoAbs !== null) {
                $email->embedFromPath($logoAbs, 'supplier_logo', 'image/png');
            }
        }

        // QR platba jako inline CID image (viz výše, issue #51).
        if ($qrEmbed !== null) {
            $email->embed($qrEmbed['bytes'], 'qr_payment', $qrEmbed['contentType']);
        }

        foreach ($to as $addr)  $email->addTo($addr);
        foreach ($cc as $addr)  $email->addCc($addr);
        foreach ($bcc as $addr) $email->addBcc($addr);

        // Reply-To: email profile controls its own fallback. Without profile:
        // supplier.email > cfg.smtp.reply_to_email.
        $replyEmail = '';
        $replyName  = '';
        if ($emailProfile !== null) {
            if (($emailProfile['reply_to_enabled'] ?? false)
                && !empty($emailProfile['reply_to_email'])
                && filter_var($emailProfile['reply_to_email'], FILTER_VALIDATE_EMAIL)
            ) {
                $replyEmail = (string) $emailProfile['reply_to_email'];
                $replyName = (string) ($emailProfile['reply_to_name'] ?? '');
            }
        } elseif ($supplier !== null
            && !empty($supplier['reply_to'])
            && filter_var($supplier['reply_to'], FILTER_VALIDATE_EMAIL)
        ) {
            $replyEmail = (string) $supplier['reply_to'];
            $replyName = (string) ($supplier['display_name'] ?? $supplier['company_name'] ?? '');
        } elseif ($supplier !== null && !empty($supplier['email']) && filter_var($supplier['email'], FILTER_VALIDATE_EMAIL)) {
            $replyEmail = (string) $supplier['email'];
            $replyName  = (string) ($supplier['display_name'] ?? $supplier['company_name'] ?? '');
        } else {
            $replyEmail = (string) $this->config->get('smtp.reply_to_email', '');
            $replyName  = (string) $this->config->get('smtp.reply_to_name', '');
        }
        if (!$managedSystemMail && $replyEmail !== '') {
            $email->replyTo(new Address($replyEmail, $replyName));
        }

        foreach ($attachments as $att) {
            if (array_key_exists('content', $att)) {
                $email->attach($att['content'], $att['name'], $att['contentType']);
            } else {
                $email->attachFromPath($att['path'], $att['name'], $att['contentType']);
            }
        }

        // POZOR (Bcc + DKIM/S/MIME): obálku (MAIL FROM + RCPT TO) musíme zachytit
        // z PŮVODNÍHO $email TEĎ, dokud má ještě Bcc hlavičku. Symfony `DkimSigner`
        // i finální send totiž obálku jinak odvozují z `getPreparedHeaders()`, které
        // Bcc záměrně odstraňují (RFC — Bcc nesmí být ve viditelných hlavičkách).
        // Bez explicitní obálky se Bcc příjemci tiše ztratí z RCPT TO (potvrzeno
        // logem hMailServeru: BCC self-kopie nikdy nedorazila). `Envelope::create`
        // čte To+Cc+Bcc z `getHeaders()` — sender+recipients snapshotneme eagerně do
        // konkrétní obálky, protože podpis níže $email nahradí novou instancí.
        $snapshot = Envelope::create($email);
        $envelope = new Envelope($snapshot->getSender(), $snapshot->getRecipients());

        if ($this->emailSigning !== null) {
            $email = $this->emailSigning->signIfEnabled(
                $email,
                $code,
                $supplier,
                $userId,
                $emailProfile !== null ? ($emailProfile['signing_profile_id'] ?? null) : null,
            );
        }

        // DKIM signer
        if ($this->config->get('smtp.dkim.enabled', false)) {
            $keyPath = (string) $this->config->get('smtp.dkim.private_key_path', '');
            $globalDkimDomain = (string) $this->config->get('smtp.dkim.domain');
            $globalDkimSelector = (string) $this->config->get('smtp.dkim.selector');

            $profileDkimDomain = $emailProfile !== null ? (string) ($emailProfile['dkim_domain'] ?? '') : '';
            $profileDkimSelector = $emailProfile !== null ? (string) ($emailProfile['dkim_selector'] ?? '') : '';
            $profileDkimEnabled = $emailProfile !== null
                && ($emailProfile['dkim_enabled'] ?? false)
                && $profileDkimDomain !== ''
                && $profileDkimSelector !== '';

            if ($profileDkimEnabled) {
                // Profil má vlastní DKIM identitu → použij ji.
                $dkimDomain = $profileDkimDomain;
                $dkimSelector = $profileDkimSelector;
                $dkimEnabled = true;
            } else {
                // Profil bez vlastního DKIM (nebo žádný profil) → globální DKIM, ale
                // jen když doména From odpovídá globální DKIM doméně (jinak by podpis
                // neseděl). Tím profil vytvořený jen kvůli custom From na STEJNÉ doméně
                // nepřijde o DKIM (jinak SPF/DMARC fail → spam/odmítnutí).
                $dkimDomain = $globalDkimDomain;
                $dkimSelector = $globalDkimSelector;
                $fromDomain = $this->fromDomain($email);
                $dkimEnabled = $dkimDomain !== '' && $dkimSelector !== ''
                    && ($emailProfile === null
                        || ($fromDomain !== null && strcasecmp($fromDomain, $dkimDomain) === 0));
            }

            if ($dkimEnabled && is_file($keyPath)) {
                $signer = new DkimSigner(
                    'file://' . $keyPath,
                    $dkimDomain,
                    $dkimSelector,
                    [],
                    (string) $this->config->get('smtp.dkim.passphrase', ''),
                );
                $email = $signer->sign($email);
            } elseif ($dkimEnabled) {
                $this->logger->warning('DKIM enabled, ale private key neexistuje: ' . $keyPath);
            }
        }

        // POZOR: high-level `Symfony\Component\Mailer\Mailer::send()` vrací void
        // (od 5.x). Pro získání SentMessage s debug transcriptem musíme volat
        // transport->send() napřímo. Stejný transport instance jako $this->mailer().
        $this->assertTransportConfigured($emailProfile, $supplier !== null && !$managedSystemMail);
        $transport = $this->transport($emailProfile);
        try {
            $sent = $this->deliver($transport, $email, $envelope);
        } finally {
            if (!$this->keepaliveEnabled($emailProfile) && method_exists($transport, 'stop')) {
                $transport->stop();
            }
        }
        // H-16: jedno odeslání = JEDEN zápis do počítadla, bez ohledu na to,
        // kolik adres nese obálka. Kdyby se počítali příjemci, brzdila by
        // jedna hromadná upomínka padesátkrát dřív, než je potřeba.
        $throttle->recordSent(
            $now,
            $envelopeSize,
            $code,
            $emailProfile !== null ? (string) ($emailProfile['code'] ?? '') : null,
        );

        $debug = $sent !== null ? $sent->getDebug() : '';
        $smtpResponse = $this->extractLastServerResponse($debug);
        $imapAppend = $this->sentMailImap !== null
            ? $this->sentMailImap->appendIfEnabled($emailProfile, $this->rawMessageForImap($sent, $email))
            : ['status' => 'skipped', 'folder' => null, 'error' => null];

        if ($imapAppend['status'] === 'failed') {
            $this->logger->warning('mail.imap_sent_append_failed', [
                'template' => $code,
                'email_profile' => $emailProfile !== null ? ($emailProfile['code'] ?? null) : null,
                'folder' => $imapAppend['folder'],
                'error' => $imapAppend['error'],
            ]);
        }

        $this->logger->info('mail.sent', [
            'template'      => $code,
            'locale'        => $locale,
            'email_profile' => $emailProfile !== null ? ($emailProfile['code'] ?? null) : null,
            'to'            => $to,
            'cc'            => $cc,
            'bcc'           => $bcc,
            'attachments'   => count($attachments),
            'smtp_response' => $smtpResponse,
            'imap_append_status' => $imapAppend['status'],
            'imap_append_folder' => $imapAppend['folder'],
            'imap_append_error' => $imapAppend['error'],
        ]);

        // Plný SMTP transcript obsahuje i `AUTH …` kredence (base64 = triviálně
        // reverzibilní heslo) → jen na DEBUG úrovni, ne v běžném info logu.
        if ($debug !== '') {
            $this->logger->debug('mail.smtp_transcript', ['template' => $code, 'smtp_debug' => $debug]);
        }

        if ($imapAppend['status'] === 'failed' && $this->imapFailurePolicy($emailProfile) === 'fail_send') {
            // E-mail UŽ byl doručen (transport->send() proběhl); selhalo jen uložení
            // kopie do IMAP. Logujeme error a vyhazujeme DEDIKOVANÝ typ výjimky, aby
            // caller/fronta odeslání NEretryoval (jinak by příjemce dostal e-mail 2×).
            $this->logger->error('mail.imap_sent_append_failed_fail_send', [
                'template'      => $code,
                'email_profile' => $emailProfile !== null ? ($emailProfile['code'] ?? null) : null,
                'folder'        => $imapAppend['folder'],
                'error'         => $imapAppend['error'],
            ]);
            throw new MailDeliveredArchiveException(
                'E-mail byl transportem přijat, ale uložení do IMAP složky selhalo: '
                . (string) ($imapAppend['error'] ?? 'neznámá chyba'),
                $smtpResponse,
                $imapAppend,
            );
        }

        return [
            'smtp_response' => $smtpResponse,
            'imap_append' => $imapAppend,
        ];
    }

    // ── H-16: brzda odchozí pošty ────────────────────────────────────────────

    /**
     * Brzda. Staví se líně z Configu a otevřeného spojení, aby nebyla potřeba
     * změna v ručním DI bindingu v Bootstrapu — a hlavně aby chybějící binding
     * nemohl brzdu tiše vypnout.
     */
    private function throttle(): MailRateLimiter
    {
        if ($this->throttle === null) {
            $pdo = $this->db->pdo();
            $this->throttle = new MailRateLimiter(
                $this->config,
                new MailSendCounter($pdo),
                $this->logger,
                new MailRateLimitEventLog(
                    $pdo,
                    $this->config,
                    // Upozornění správci jde MIMO brzdu a mimo šablony: kdyby
                    // šlo přes sendTemplate(), zablokovala by ho tatáž brzda,
                    // o které má informovat.
                    fn (string $to, string $subject, string $body): bool
                        => $this->sendPlainAlert($to, $subject, $body),
                ),
            );

            foreach ($this->throttle->configurationWarnings() as $warning) {
                $this->logger->warning('mail.rate_limit_config', ['warning' => $warning]);
            }
        }

        return $this->throttle;
    }

    private function outbox(): MailOutbox
    {
        return $this->outbox ??= new MailOutbox($this->db->pdo(), $this->logger);
    }

    /**
     * Kolik zpráv čeká ve frontě brzdy — pro diagnostiku a pro UI.
     */
    public function deferredCount(): int
    {
        return $this->outbox()->pendingCount();
    }

    /**
     * Pošli, na co už došla řada. Vrací počty, ne obsah.
     *
     * Volá se z CLI (cron) — každá další odeslaná zpráva se normálně započítá
     * do klouzavých oken, takže se fronta vyprazdňuje přesně tempem, které
     * limit dovolí, a nikdy se z ní nestane nová dávka přes limit.
     *
     * @return array{sent:int,deferred:int,failed:int}
     */
    public function flushDeferred(?DateTimeImmutable $now = null, ?int $max = null): array
    {
        $now ??= new DateTimeImmutable('now');
        $max ??= (int) $this->config->get('smtp.rate_limit.drain_batch', 25);

        $report = ['sent' => 0, 'deferred' => 0, 'failed' => 0];
        if ($this->draining) {
            return $report;
        }

        $this->draining = true;
        try {
            foreach ($this->outbox()->due($now, $max) as $item) {
                $status = match ($item['template']) {
                    QuoteMailer::TEMPLATE => $this->flushDeferredQuote($item, $now),
                    CompanyMessageEmailNotifications::TEMPLATE => $this->flushDeferredCompanyMessage($item, $now),
                    default => $this->flushDeferredItem($item, $now),
                };
                if ($status !== null) {
                    $report[$status]++;
                }
            }
        } finally {
            $this->draining = false;
        }

        return $report;
    }

    private function flushDeferredItem(array $item, DateTimeImmutable $now, bool $keepOutboxRow = false): string
    {
        $payload = $item['payload'];
        try {
            $result = $this->sendTemplateDetailed(
                $item['template'],
                $item['locale'],
                array_values((array) ($payload['to'] ?? [])),
                (array) ($payload['vars'] ?? []),
                isset($payload['subject_override']) ? (string) $payload['subject_override'] : null,
                array_values((array) ($payload['cc'] ?? [])),
                array_values((array) ($payload['bcc'] ?? [])),
                array_values((array) ($payload['attachments'] ?? [])),
                isset($payload['user_id']) ? (int) $payload['user_id'] : null,
                is_array($payload['email_profile'] ?? null) ? $payload['email_profile'] : null,
                isset($payload['template_supplier_id']) ? (int) $payload['template_supplier_id'] : null,
                $keepOutboxRow,
            );
        } catch (MailDeliveredArchiveException $e) {
            $result = ['smtp_response' => $e->smtpResponse(), 'imap_append' => $e->imapAppend()];
        } catch (\Throwable $e) {
            $this->outbox()->markRetry(
                $item['id'],
                $now->setTimestamp($now->getTimestamp()
                    + max(60, (int) $this->config->get('smtp.rate_limit.defer_retry_seconds', 900))),
                $e->getMessage(),
                $item['attempts'],
            );
            $this->logDeferredPaymentThanks($item, false, $e->getMessage());
            if ($item['attempts'] + 1 >= MailOutbox::MAX_ATTEMPTS) {
                $this->recordDeferredQuote($item, 'failed', ['error' => mb_substr($e->getMessage(), 0, 1000)]);
            }
            return 'failed';
        }

        if (($result['deferred'] ?? false) === true) {
            if ($keepOutboxRow) {
                $this->outbox()->postpone($item['id'], $result['retry_at']);
                return 'deferred';
            }
            $nextId = isset($result['outbox_id']) ? (int) $result['outbox_id'] : null;
            $this->outbox()->markRequeued($item['id'], $now, $nextId);
            $this->recordDeferredQuote($item, 'deferred', ['outbox_id' => $nextId]);
            return 'deferred';
        }

        $this->outbox()->markSent($item['id'], $now);
        $this->logDeferredPaymentThanks($item, true, (string) ($result['smtp_response'] ?? ''));
        $this->recordDeferredQuote($item, 'sent', $result);
        return 'sent';
    }

    private function flushDeferredCompanyMessage(array $item, DateTimeImmutable $now): ?string
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) return null;

        $name = NamedLockName::for($this->db, 'company_message_mail', $item['id']);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) return null;

        try {
            $query = $pdo->prepare("SELECT attempts FROM mail_outbox
                WHERE id = ? AND template = ? AND status = 'pending' AND not_before <= ?");
            $query->execute([$item['id'], CompanyMessageEmailNotifications::TEMPLATE, $now->format(MailSendCounter::SQL_FORMAT)]);
            $attempts = $query->fetchColumn();
            if ($attempts === false) return null;

            $payload = $item['payload'];
            $supplierId = (int) ($payload['supplier_id'] ?? 0);
            $topicId = (int) ($payload['topic_id'] ?? 0);
            $overdueOn = is_string($payload['overdue_on'] ?? null) ? $payload['overdue_on'] : null;
            $recipient = (new CompanyMessageEmailNotifications($this->db))->recipient(
                $supplierId, $topicId, (int) ($payload['message_id'] ?? 0), (int) ($payload['recipient_id'] ?? 0), $overdueOn,
            );
            if ($recipient === null) {
                $this->outbox()->cancelPending($item['id']);
                return null;
            }

            $baseUrl = rtrim((string) $this->config->get('app.url', ''), '/');
            if (!in_array(parse_url($baseUrl, PHP_URL_SCHEME), ['http', 'https'], true) || !parse_url($baseUrl, PHP_URL_HOST)) {
                $this->outbox()->markFailed($item['id'], 'Chybí platná adresa aplikace pro odkaz do zpráv.');
                return 'failed';
            }
            $expectsReply = (int) ($payload['expects_reply'] ?? 0) === 1;
            $locale = $recipient['locale'] === 'en' ? 'en' : 'cs';
            $deadline = $overdueOn === null ? false : DateTimeImmutable::createFromFormat('!Y-m-d', $overdueOn);
            $subject = match (true) {
                $deadline !== false => $locale === 'en' ? 'Reply overdue in MyÚčto' : 'Odpověď po termínu v MyÚčtu',
                $expectsReply => $locale === 'en' ? 'Your reply is requested in MyÚčto' : 'Čeká na vás odpověď v MyÚčtu',
                default => $locale === 'en' ? 'New message in MyÚčto' : 'Nová zpráva v MyÚčtu',
            };
            $item['attempts'] = (int) $attempts;
            $item['locale'] = $locale;
            $item['payload'] = [
                'to' => [$recipient['email']],
                'subject_override' => $subject,
                'vars' => [
                    'supplier' => [],
                    'company_name' => $recipient['company_name'],
                    'topic_title' => $recipient['title'],
                    'topic_url' => $baseUrl . '/documents/messages?topic=' . $topicId,
                    'expects_reply' => $expectsReply,
                    'overdue_on' => $deadline === false ? null : $deadline->format($locale === 'en' ? 'j M Y' : 'j. n. Y'),
                ],
            ];
            return $this->flushDeferredItem($item, $now, keepOutboxRow: true);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    private function flushDeferredQuote(array $item, DateTimeImmutable $now): ?string
    {
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            return null;
        }
        $attemptId = (int) ($item['payload']['vars']['quote_delivery_attempt_id'] ?? 0);
        $supplierId = (int) ($item['payload']['template_supplier_id'] ?? 0);
        if ($attemptId < 1 || $supplierId < 1) {
            $this->outbox()->markFailed($item['id'], 'Chybí identifikace odesílání nabídky.');
            return 'failed';
        }
        $name = NamedLockName::for($this->db, 'quote_mail_delivery', $attemptId);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) {
            return null;
        }
        try {
            $query = $pdo->prepare(
                "SELECT m.attempts, e.delivery_status
                   FROM mail_outbox m
                   LEFT JOIN sales_quote_events e ON e.supplier_id = ? AND e.id = ?
                  WHERE m.id = ? AND m.status = 'pending' AND m.not_before <= ?"
            );
            $query->execute([$supplierId, $attemptId, $item['id'], $now->format(MailSendCounter::SQL_FORMAT)]);
            $current = $query->fetch(\PDO::FETCH_ASSOC);
            if ($current === false) {
                return null;
            }
            if ($current['delivery_status'] === 'sent') {
                $this->outbox()->markSent($item['id'], $now);
                return null;
            }
            if (!in_array($current['delivery_status'], ['pending', 'deferred'], true)) {
                $this->outbox()->markFailed($item['id'], 'Pokus o odeslání nabídky už není aktivní.');
                return 'failed';
            }
            $item['attempts'] = (int) $current['attempts'];
            return $this->flushDeferredItem($item, $now);
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }
    }

    private function recordDeferredQuote(array $item, string $status, array $details): void
    {
        if ($item['template'] !== QuoteMailer::TEMPLATE) {
            return;
        }
        $supplierId = (int) $item['payload']['template_supplier_id'];
        $attemptId = (int) $item['payload']['vars']['quote_delivery_attempt_id'];
        try {
            (new QuoteDeliveryRecorder($this->db))->record($supplierId, $attemptId, $status, $details);
        } catch (\Throwable $e) {
            $this->logger->error('quote.mail_delivery_status_failed', [
                'supplier_id' => $supplierId, 'attempt_id' => $attemptId, 'status' => $status, 'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Poděkování za úhradu zbrzděné limitem se v aktivitě faktury objevilo jen jako
     * „ve frontě" — skutečné doručení nebo selhání z fronty se k faktuře dopisuje tady.
     *
     * @param array{template:string, payload:array<string,mixed>} $item
     */
    private function logDeferredPaymentThanks(array $item, bool $sent, ?string $detail): void
    {
        $invoiceId = (int) ($item['payload']['vars']['invoice']['id'] ?? 0);
        if ($this->activity === null || $item['template'] !== 'invoice_payment_thanks' || $invoiceId <= 0) {
            return;
        }
        $this->activity->log(
            $sent ? 'invoice.payment_thanks_sent' : 'invoice.payment_thanks_failed',
            isset($item['payload']['user_id']) ? (int) $item['payload']['user_id'] : null,
            'invoice',
            $invoiceId,
            [
                'varsymbol'  => $item['payload']['vars']['invoice']['varsymbol'] ?? null,
                'recipients' => array_values((array) ($item['payload']['to'] ?? [])),
                'deferred'   => true,
                $sent ? 'smtp_response' : 'reason' => $detail,
            ],
        );
    }

    private function drainDeferredIfCli(DateTimeImmutable $now): void
    {
        if ($this->draining || PHP_SAPI !== 'cli') {
            return;
        }
        if (!(bool) $this->config->get('smtp.rate_limit.drain_on_cli', true)) {
            return;
        }

        $report = $this->flushDeferred($now);
        if ($report['sent'] > 0 || $report['failed'] > 0) {
            $this->logger->info('mail.outbox_drained', $report);
        }

        // Počítadlo drží nejvýš denní okno, takže starší řádky jsou už jen
        // historie spotřeby kvóty. Úklid jede tady (jednou za běh cronu),
        // ne v každém requestu — a nikdy pod webem.
        (new MailSendCounter($this->db->pdo()))->prune(
            $now,
            max(1, (int) $this->config->get('smtp.rate_limit.log_retention_days', 3)),
        );
    }

    /**
     * Prostý textový e-mail mimo šablony a mimo brzdu — jen pro upozornění
     * správci instance na stav limitu. Odstup mezi upozorněními hlídá
     * {@see MailRateLimitEventLog}, takže tohle nemůže samo zahltit kvótu.
     */
    /**
     * Hlavička `X-MyUcto-Instance` — identifikace instance pro complaint smyčky (FBL).
     *
     * Proč: všechny spravované instance podepisuje jedna DKIM doména (`myucto.online`),
     * takže bez rozlišení vidí Seznam i Google stížnosti jako „od myucto.online" a
     * postihuje reputaci CELÉ flotily. S touhle hlavičkou umí antispam sáhnout jen na tu
     * instanci, které se stížnosti týkají. Hodnota je proto přesně hostname instance a nic
     * navíc — na straně FBL z ní regulárním výrazem vzniká id klienta (limit 128 znaků).
     *
     * ⚠️ JEN VE SPRAVOVANÉM PROVOZU. Self-hosted instalace posílá pod vlastní doménou a
     * vlastním DKIM klíčem; naše complaint smyčka se jí netýká, takže by hlavička neměla
     * jediného konzumenta a jen by cizí poště přidávala náš otisk. Bez nastaveného
     * `app.url` se nepřidá vůbec — vymyšlená hodnota je horší než žádná.
     */
    private function stampInstanceHeader(Email $email): void
    {
        if (!(new ManagedModeGuard($this->config))->isManaged()) {
            return;
        }
        $host = strtolower((string) (parse_url((string) $this->config->get('app.url', ''), PHP_URL_HOST) ?: ''));
        // Do hlavičky patří jen to, co projde beze změny přes SMTP i přes regulární výraz
        // na druhé straně — hostname tuhle podmínku splňuje, cokoli jiného je chyba
        // konfigurace a mlčky ji „opravit" ořezem by dalo nesmyslné id.
        if ($host === '' || preg_match('/^[a-z0-9.-]{1,128}$/', $host) !== 1) {
            return;
        }
        $email->getHeaders()->addTextHeader('X-MyUcto-Instance', $host);
    }

    private function sendPlainAlert(string $to, string $subject, string $body): bool
    {
        try {
            $from = (string) ($this->instanceSmtp()['from_email'] ?? $this->config->get('smtp.from_email', ''));
            if ($from === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
                return false;
            }

            $email = (new Email())
                ->from(new Address($from, (string) $this->config->get('smtp.from_name', 'MyÚčto.cz')))
                ->to($to)
                ->subject($subject)
                ->text($body);
            $this->stampInstanceHeader($email);

            $this->assertTransportConfigured(null, false);
            $transport = $this->transport(null);
            try {
                $this->deliver($transport, $email, Envelope::create($email));
            } finally {
                if (!$this->keepaliveEnabled(null) && method_exists($transport, 'stop')) {
                    $transport->stop();
                }
            }

            // Upozornění je taky zpráva a hosting ji do kvóty započítá —
            // musí ji tedy vidět i naše počítadlo, jinak se stavy rozejdou.
            $this->throttle?->recordSent(new DateTimeImmutable('now'), 1, 'rate_limit_alert', null);

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('mail.rate_limit_alert_failed', ['error' => $e->getMessage()]);

            return false;
        }
    }

    /**
     * @param array<string,mixed>|null $supplier
     * @return array<string,mixed>|null
     */
    private function defaultEmailProfile(?array $supplier, ?int $invoiceSenderId = null, ?int $requestedProfileId = null): ?array
    {
        if ($this->emailProfiles === null || $supplier === null || empty($supplier['id'])) {
            return null;
        }

        try {
            if ($requestedProfileId !== null) {
                $requested = $this->emailProfiles->activeProfile((int) $supplier['id'], $requestedProfileId, true);
                if ($requested !== null) return $requested;
            }
            if (!empty($supplier['email_profile_id'])) {
                $selected = $this->emailProfiles->findProfile(
                    (int) $supplier['id'],
                    (int) $supplier['email_profile_id'],
                    false,
                    true,
                );
                if ($selected !== null && !empty($selected['is_active'])) return $selected;
            }
            if ($invoiceSenderId !== null) {
                $personal = $this->emailProfiles->invoiceSenderProfile((int) $supplier['id'], $invoiceSenderId, true);
                if ($personal !== null) return $personal;
            }
            $default = $this->emailProfiles->defaultProfile((int) $supplier['id'], true);
            if ($default !== null) return $default;

            // #581: bez přiřazeného i výchozího profilu nejdřív profil s adresou odesílatele
            // dokladu, potom jediný aktivní profil firmy. Globální SMTP z konfigurace až
            // nakonec, aby doklad z API odešel stejně jako z rozhraní.
            return $this->emailProfiles->senderAddressProfile(
                (int) $supplier['id'],
                [
                    is_string($supplier['email'] ?? null) ? $supplier['email'] : null,
                    is_string($supplier['reply_to'] ?? null) ? $supplier['reply_to'] : null,
                ],
                true,
            ) ?? $this->emailProfiles->soleActiveProfile((int) $supplier['id'], true);
        } catch (\Throwable $e) {
            $this->logger->warning('mail.email_profile_lookup_failed', [
                'supplier_id' => (int) $supplier['id'],
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * #581: zpráva bez profilu s vlastním transportem jde přes globální SMTP. Když je
     * v konfiguraci prázdný host nebo ukázkový `smtp.example.com` (a instance nemá
     * schválený SMTP), srozumitelně odmítni místo pokusu o připojení k neexistujícímu
     * serveru. Skutečně nastavený globální SMTP se nemění.
     *
     * @param array<string,mixed>|null $emailProfile
     */
    private function assertTransportConfigured(?array $emailProfile, bool $companyMail): void
    {
        if ($this->usesProfileTransport($emailProfile) || $this->transport !== null || $this->instanceSmtp() !== null) {
            return;
        }
        $host = strtolower(trim((string) $this->config->get('smtp.host', '')));
        if ($host !== '' && $host !== 'smtp.example.com') {
            return;
        }

        throw new NoEmailProfileException(
            $companyMail && $emailProfile === null ? NoEmailProfileException::COMPANY_MESSAGE : NoEmailProfileException::GLOBAL_MESSAGE,
        );
    }

    /**
     * Vytáhne z SMTP transcriptu poslední řádek odpovědi serveru (`<<< 250 …`).
     * Používá se pro logování do activity_log payload — uživatel vidí, co
     * SMTP server poslední řekl, a pozná, jestli zpráva byla přijata
     * (`2xx`), odmítnuta (`5xx`) nebo dočasně failnula (`4xx`).
     */
    private function extractLastServerResponse(string $debug): string
    {
        if ($debug === '') return '';
        // Symfony Mailer 8.x prefixuje řádky timestampem `[YYYY-MM-DDTHH:MM:SS] < …`.
        // Server odpovědi používají `< ` (s mezerou) nebo `<<<` (starší verze).
        // Najdeme poslední match přes celý transcript.
        $lines = preg_split('/\r?\n/', $debug) ?: [];
        $last = '';
        foreach ($lines as $line) {
            // Strip timestamp prefix `[2026-05-07T11:43:39.349662+02:00] `
            $stripped = (string) preg_replace('/^\[[^\]]+\]\s*/', '', $line);
            $stripped = trim($stripped);
            if ($stripped === '') continue;
            if (str_starts_with($stripped, '< ') || str_starts_with($stripped, '<<<')) {
                $last = $stripped;
            }
        }
        $last = (string) preg_replace('/^(?:<<<\s*|<\s+)/', '', $last);
        return $last !== '' ? $last : '(no SMTP debug — possibly non-SMTP transport)';
    }

    private function mailer(): SymfonyMailer
    {
        if ($this->mailer === null) {
            $this->mailer = new SymfonyMailer($this->transport());
        }
        return $this->mailer;
    }

    /**
     * @param array<string,mixed>|null $emailProfile
     */
    private function transport(?array $emailProfile = null): TransportInterface
    {
        if ($this->usesProfileTransport($emailProfile)) {
            if ($this->keepaliveEnabled($emailProfile)) {
                $key = $this->profileTransportCacheKey($emailProfile);
                if (!isset($this->profileTransports[$key])) {
                    $this->profileTransports[$key] = $this->buildTransport($emailProfile);
                }

                return $this->profileTransports[$key];
            }

            return $this->buildTransport($emailProfile);
        }

        if ($this->transport === null) {
            $this->transport = $this->buildTransport();
        }
        return $this->transport;
    }

    /**
     * @param array<string,mixed>|null $emailProfile
     */
    private function usesProfileTransport(?array $emailProfile): bool
    {
        return $emailProfile !== null
            && in_array((string) ($emailProfile['transport_type'] ?? 'global'), ['smtp', 'sendmail'], true);
    }

    /**
     * @param array<string,mixed>|null $emailProfile
     */
    private function buildTransport(?array $emailProfile = null): TransportInterface
    {
        if ($emailProfile !== null && ($emailProfile['transport_type'] ?? 'global') === 'smtp') {
            return $this->smtpTransport(
                (string) ($emailProfile['smtp_host'] ?? ''),
                (int) ($emailProfile['smtp_port'] ?? 587),
                (bool) ($emailProfile['smtp_auth_enabled'] ?? false),
                (string) ($emailProfile['smtp_auth_type'] ?? 'PLAIN'),
                (string) ($emailProfile['smtp_username'] ?? ''),
                (string) ($emailProfile['smtp_password'] ?? ''),
                (string) ($emailProfile['smtp_encryption'] ?? 'tls'),
                (bool) ($emailProfile['smtp_verify_peer'] ?? true),
                (bool) ($emailProfile['smtp_verify_peer_name'] ?? true),
                (bool) ($emailProfile['smtp_allow_self_signed'] ?? false),
                isset($emailProfile['smtp_timeout']) ? (int) $emailProfile['smtp_timeout'] : 30,
            );
        }

        if ($emailProfile !== null && ($emailProfile['transport_type'] ?? 'global') === 'sendmail') {
            $command = trim((string) ($emailProfile['sendmail_command'] ?? ''));
            return Transport::fromDsn($this->sendmailDsn($command));
        }

        if (($instance = $this->instanceSmtp()) !== null) {
            return NeutralSmtpTestSender::transport([...$instance, 'local_domain' => $this->smtpLocalDomain()]);
        }

        // Bez profilu (nebo profil s transport_type='global'): použij PŮVODNÍ globální
        // transport přes Transport::fromDsn(buildDsn()); navíc se nastaví jen jméno pro EHLO.
        // Ruční EsmtpTransport (smtpTransport) se tak dotkne JEN profilů s vlastním SMTP;
        // instalace, které si SMTP v profilu vědomě nenastaví, mají zaručeně 0 regresí.
        $transport = Transport::fromDsn($this->buildDsn());
        SmtpGreeting::apply($transport, $this->smtpLocalDomain());

        return $transport;
    }

    /** Jediné místo, kde se zpráva předává transportu; chyba nese i odpověď serveru. */
    private function deliver(TransportInterface $transport, RawMessage $email, Envelope $envelope): ?SentMessage
    {
        try {
            return $transport->send($email, $envelope);
        } catch (TransportExceptionInterface $e) {
            throw SmtpGreeting::withServerReply($e);
        }
    }

    private function smtpLocalDomain(): ?string
    {
        return SmtpGreeting::domain($this->config);
    }

    /** Schválený transport je opt-in; staré instalace a konfigurace hostingu se nemění. */
    private function instanceSmtp(): ?array
    {
        if (!$this->instanceSmtpLoaded) {
            $this->instanceSmtp = (new InstanceSmtpRepository($this->db, $this->config,
                new SecretEncryption($this->config), new ManagedModeGuard($this->config)))->runtime();
            $this->instanceSmtpLoaded = true;
        }
        return $this->instanceSmtp;
    }

    /**
     * Původní globální SMTP DSN (shodné s chováním před zavedením odesílacích profilů).
     * Symfony `smtp://` schéma → plná negociace authenticatorů; STARTTLS auto dle portu.
     */
    private function buildDsn(): string
    {
        $host = (string) $this->config->get('smtp.host');
        $port = (int) $this->config->get('smtp.port', 25);
        $authEnabled = (bool) $this->config->get('smtp.auth_enabled', false);
        $user = (string) $this->config->get('smtp.user', '');
        $pass = (string) $this->config->get('smtp.pass', '');
        $encryption = (string) $this->config->get('smtp.encryption', '');
        $verifyPeer = (bool) $this->config->get('smtp.verify_peer', true);

        $userPart = '';
        if ($authEnabled && $user !== '') {
            $userPart = rawurlencode($user) . ':' . rawurlencode($pass) . '@';
        }

        $params = [];
        // encryption: ssl (port 465 implicit TLS), tls (STARTTLS), '' = plain
        if ($encryption === '') {
            // Plain — disable peer verify implicitly
            $verifyPeer = false;
        }
        if (!$verifyPeer) {
            $params[] = 'verify_peer=0';
        }

        $query = $params ? '?' . implode('&', $params) : '';

        return sprintf('smtp://%s%s:%d%s', $userPart, $host, $port, $query);
    }

    private function smtpTransport(
        string $host,
        int $port,
        bool $authEnabled,
        string $authType,
        string $user,
        string $pass,
        string $encryption,
        bool $verifyPeer,
        bool $verifyPeerName,
        bool $allowSelfSigned,
        int $timeout,
    ): EsmtpTransport {
        $tls = match ($encryption) {
            'ssl' => true,
            '', 'none' => false,
            default => null,
        };

        $transport = new EsmtpTransport(
            $host,
            $port,
            $tls,
            null,
            $this->logger,
            null,
            $authEnabled ? $this->smtpAuthenticators($authType) : [],
        );
        $transport->setAutoTls($encryption !== '' && $encryption !== 'none');
        $transport->setRequireTls($encryption === 'tls');
        SmtpGreeting::apply($transport, $this->smtpLocalDomain());

        if ($authEnabled && $user !== '') {
            $transport->setUsername($user);
            $transport->setPassword($pass);
        }

        $stream = $transport->getStream();
        if ($stream instanceof SocketStream) {
            $stream->setTimeout(max(1, min(300, $timeout)));
            $streamOptions = $stream->getStreamOptions();
            if ($encryption !== '' && $encryption !== 'none') {
                $streamOptions['ssl']['verify_peer'] = $verifyPeer;
                $streamOptions['ssl']['verify_peer_name'] = $verifyPeer && $verifyPeerName;
                $streamOptions['ssl']['allow_self_signed'] = $allowSelfSigned;
            }
            $stream->setStreamOptions($streamOptions);
        }

        return $transport;
    }

    /**
     * Konkrétní authenticator dle `auth_type`, nebo `null` = předej EsmtpTransportu
     * jeho plnou vestavěnou sadu (LOGIN/PLAIN/CRAM-MD5/XOAUTH2) s negociací dle
     * nabídky serveru. Prázdné/neznámé `auth_type` ⇒ null (zpětně kompatibilní).
     *
     * @return list<object>|null
     */
    private function smtpAuthenticators(string $authType): ?array
    {
        return match (strtoupper(trim($authType))) {
            'LOGIN' => [new LoginAuthenticator()],
            'PLAIN' => [new PlainAuthenticator()],
            'CRAM-MD5' => [new CramMd5Authenticator()],
            'XOAUTH2' => [new XOAuth2Authenticator()],
            default => null,
        };
    }

    /**
     * Doména z hlavičky From (první adresa), lowercase; null když chybí/neplatná.
     */
    private function fromDomain(Message $email): ?string
    {
        $from = $email instanceof Email ? $email->getFrom() : [];
        if ($from === []) {
            $header = $email->getHeaders()->get('From');
            if ($header instanceof MailboxListHeader) {
                $from = $header->getAddresses();
            }
        }
        if ($from === []) {
            return null;
        }
        $address = $from[0]->getAddress();
        $at = strrpos($address, '@');
        if ($at === false || $at === strlen($address) - 1) {
            return null;
        }
        $domain = strtolower(substr($address, $at + 1));
        return $domain !== '' ? $domain : null;
    }

    private function sendmailDsn(string $command): string
    {
        if ($command === '') {
            return 'sendmail://default';
        }

        return 'sendmail://default?command=' . rawurlencode($command);
    }

    /**
     * @param array<string,mixed>|null $emailProfile
     */
    private function keepaliveEnabled(?array $emailProfile): bool
    {
        if ($emailProfile !== null && ($emailProfile['transport_type'] ?? 'global') === 'smtp') {
            return (bool) ($emailProfile['smtp_keepalive'] ?? false);
        }

        return (bool) $this->config->get('smtp.keepalive', false);
    }

    /**
     * @param array<string,mixed>|null $emailProfile
     */
    private function imapFailurePolicy(?array $emailProfile): string
    {
        return $emailProfile !== null && ($emailProfile['imap_on_failure'] ?? 'log_only') === 'fail_send'
            ? 'fail_send'
            : 'log_only';
    }

    private function rawMessageForImap(?SentMessage $sent, RawMessage $email): string
    {
        return $sent !== null ? $sent->toString() : $email->toString();
    }

    /**
     * @param array<string,mixed> $emailProfile
     */
    private function profileTransportCacheKey(array $emailProfile): string
    {
        $identity = [
            'id' => $emailProfile['id'] ?? null,
            'transport_type' => $emailProfile['transport_type'] ?? 'global',
            'smtp_host' => $emailProfile['smtp_host'] ?? null,
            'smtp_port' => $emailProfile['smtp_port'] ?? null,
            'smtp_encryption' => $emailProfile['smtp_encryption'] ?? null,
            'smtp_auth_enabled' => $emailProfile['smtp_auth_enabled'] ?? null,
            'smtp_auth_type' => $emailProfile['smtp_auth_type'] ?? null,
            'smtp_username' => $emailProfile['smtp_username'] ?? null,
            'smtp_password' => $emailProfile['smtp_password'] ?? null,
            'smtp_verify_peer' => $emailProfile['smtp_verify_peer'] ?? null,
            'smtp_verify_peer_name' => $emailProfile['smtp_verify_peer_name'] ?? null,
            'smtp_allow_self_signed' => $emailProfile['smtp_allow_self_signed'] ?? null,
            'smtp_timeout' => $emailProfile['smtp_timeout'] ?? null,
        ];

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
    }

    private function twig(): Environment
    {
        if ($this->twig === null) {
            $loader = new FilesystemLoader(dirname(__DIR__, 3) . '/templates/email');
            $this->twig = new Environment($loader, [
                'autoescape' => 'html',
                'cache'      => false,
                'strict_variables' => false,
            ]);
        }
        return $this->twig;
    }

    private ?Environment $sandboxTwig = null;

    /**
     * Validuje user-editovanou šablonu proti sandbox policy (stejnou jakou
     * používá `sendTemplate` pro DB override). Vrací `null` pokud šablona
     * projde, jinak human-readable chybovou hlášku v češtině pro UI toast.
     *
     * Volá se z `EmailTemplateAction::put` před `$repo->save()` — zachytíme
     * neplatné tagy/filtry/syntax dřív, než user pošle email a uvidí ošklivý
     * runtime crash. Issue #25 follow-up.
     *
     * @return array{field:string,message:string}|null
     */
    public function validateUserTemplate(string $bodyHtml, string $bodyText, ?string $subject = null): ?array
    {
        $sandbox = $this->sandboxedTwig();
        foreach (['subject' => $subject ?? '', 'body_html' => $bodyHtml, 'body_text' => $bodyText] as $field => $body) {
            if ($body === '') continue;
            try {
                // Trial render s prázdnými vars stačí — SecurityNotAllowed* errors
                // sandbox hlásí už při kompilaci/první návštěvě AST node.
                // strict_variables=false → undefined refs neselžou.
                $sandbox->createTemplate($body)->render([]);
            } catch (\Twig\Sandbox\SecurityNotAllowedTagError $e) {
                return ['field' => $field, 'message' => sprintf(
                    'Tag „%s" není v šabloně povolený. Sandbox povoluje pouze: if/for/set/spaceless/extends/block/use.',
                    $e->getTagName()
                )];
            } catch (\Twig\Sandbox\SecurityNotAllowedFilterError $e) {
                return ['field' => $field, 'message' => sprintf(
                    'Filtr „|%s" není povolený. Povolené filtry: escape, default, date, number_format, replace, upper, lower, trim, length, first, last, join, split, nl2br, abs, round, format aj.',
                    $e->getFilterName()
                )];
            } catch (\Twig\Sandbox\SecurityNotAllowedFunctionError $e) {
                return ['field' => $field, 'message' => sprintf(
                    'Funkce „%s()" není povolená. Povolené: date(), min(), max().',
                    $e->getFunctionName()
                )];
            } catch (\Twig\Sandbox\SecurityNotAllowedMethodError $e) {
                return ['field' => $field, 'message' => 'Volání metod na objektech není povolené.'];
            } catch (\Twig\Sandbox\SecurityNotAllowedPropertyError $e) {
                return ['field' => $field, 'message' => 'Přístup k property není povolený — použij array notaci `{{ var.klic }}`.'];
            } catch (\Twig\Error\SyntaxError $e) {
                // Strip filename z message (je to interní `__string_template__…`).
                $msg = (string) preg_replace('/ in ".*?"/', '', $e->getRawMessage());
                return ['field' => $field, 'message' => sprintf('Chyba syntaxe (řádek %d): %s', $e->getTemplateLine(), $msg)];
            } catch (\Twig\Error\RuntimeError $e) {
                // Runtime chyby (undefined property atd.) ignorujeme — závisí na reálných
                // datech, které tady nemáme. Reálný render má všechny vars naplněné.
                continue;
            } catch (\Throwable $e) {
                return ['field' => $field, 'message' => 'Neočekávaná chyba při validaci šablony: ' . $e->getMessage()];
            }
        }
        return null;
    }

    /** Same sandbox as outgoing database templates, with synthetic values only. */
    public function previewUserTemplate(string $code, string $locale, array $template, array $validationVars = []): array
    {
        $vars = array_replace(EmailTemplatePreviewData::variables($locale), $validationVars);
        $sandbox = $this->sandboxedTwig();
        $subject = $sandbox->createTemplate($template['subject'])->render($vars);
        $vars['subject'] = $subject;
        return [
            'subject' => $subject,
            'body_html' => $sandbox->createTemplate($template['body_html'])->render($vars),
            'body_text' => $sandbox->createTemplate($template['body_text'])->render($vars),
        ];
    }

    /** Validate before persistence; required content must survive actual rendering. */
    public function validateSupplierTemplate(string $code, string $locale, array $template): ?array
    {
        foreach (['subject', 'body_html', 'body_text'] as $field) {
            if (!is_string($template[$field] ?? null) || trim($template[$field]) === '') {
                return ['field' => $field, 'message' => 'Vyplňte všechna pole šablony.'];
            }
            if (strlen($template[$field]) > 1048576) return ['field' => $field, 'message' => 'Šablona je příliš dlouhá.'];
        }
        if (mb_strlen($template['subject']) > 255 || preg_match('/[\r\n\x00]/', $template['subject'])) {
            return ['field' => 'subject', 'message' => 'Předmět je příliš dlouhý nebo obsahuje nepovolené znaky.'];
        }
        $error = $this->validateUserTemplate($template['body_html'], $template['body_text'], $template['subject']);
        if ($error !== null) return $error;
        $required = (new EmailTemplateCatalog($this->config))->requiredVariable($code);
        do {
            $sentinel = $required === 'code' ? (string) random_int(100000, 999999) : 'https://preview.example.test/validate/' . bin2hex(random_bytes(18));
        } while ($required === 'code' && $sentinel === EmailTemplatePreviewData::variables($locale)['code']);
        try {
            $rendered = $this->previewUserTemplate($code, $locale, $template, $required !== null ? [$required => $sentinel] : []);
        } catch (\Throwable $e) {
            return ['field' => 'body_html', 'message' => 'Šablonu nelze vykreslit: ' . $e->getMessage()];
        }
        if (trim($rendered['subject']) === '' || mb_strlen($rendered['subject']) > 255 || preg_match('/[\r\n\x00]/', $rendered['subject'])) {
            return ['field' => 'subject', 'message' => 'Vykreslený předmět je neplatný.'];
        }
        if ($required !== null) {
            $message = $required === 'message'
                ? 'Šablona musí obsahovat text zprávy z nabídky (message).'
                : 'Šablona musí zachovat funkční odkaz nebo kód: ' . $required;
            if (!$this->hasVisibleFunctionalValue($rendered['body_html'], $sentinel, !in_array($required, ['code', 'message'], true))) {
                return ['field' => 'body_html', 'message' => $message];
            }
            if (!str_contains($rendered['body_text'], $sentinel)) {
                return ['field' => 'body_text', 'message' => $message];
            }
        }
        return null;
    }

    private function hasVisibleFunctionalValue(string $html, string $value, bool $link): bool
    {
        $dom = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $dom->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($dom);
        foreach ($xpath->query($link ? '//a[@href]' : '//text()') as $node) {
            if ($link && $node->getAttribute('href') !== $value) continue;
            $visibleText = '';
            $textNodes = $link ? $xpath->query('.//text()', $node) : [$node];
            foreach ($textNodes as $textNode) {
                $visible = true;
                for ($ancestor = $textNode; $ancestor !== null; $ancestor = $ancestor->parentNode) {
                    if (!$ancestor instanceof \DOMElement) continue;
                    if (in_array(strtolower($ancestor->tagName), ['script', 'style', 'template', 'head', 'textarea'], true)
                        || $ancestor->hasAttribute('hidden')
                        || preg_match('/(?:^|;)\s*(?:display\s*:\s*none|visibility\s*:\s*(?:hidden|collapse)|opacity\s*:\s*0(?:\.0+)?|font-size\s*:\s*0(?:px|em|rem|%|pt)?)(?:\s*!important)?\s*(?:;|$)/i', $ancestor->getAttribute('style'))
                    ) { $visible = false; break; }
                }
                if ($visible) $visibleText .= $textNode->textContent;
            }
            if ($link ? trim($visibleText) !== '' : str_contains($visibleText, $value)) return true;
        }
        return false;
    }

    /**
     * Sandboxovaný Twig pro renderování DB šablon — chrání proti SSTI:
     * povoleny jen základní tagy, filtry a accessory na safe variables.
     * Bez funkcí (range, dump, attribute) a bez method calls mimo allow-list.
     */
    private function sandboxedTwig(): Environment
    {
        if ($this->sandboxTwig === null) {
            // `extends`/`block`/`use` musí být povoleny — uložená DB šablona dědí
            // z `_layout.html.twig` (viz EmailTemplateCatalog::defaults, který
            // vrátí celé tělo včetně `{% extends %}{% block content %}`).
            // Tyto tagy jsou čistě strukturální (nespouští PHP) a FilesystemLoader
            // je rooted v `templates/email/`, takže nelze přes ně načíst soubor mimo.
            // Issue #25 — bez `block` selže render po každé editaci šablony.
            $allowedTags = ['if', 'for', 'set', 'spaceless', 'extends', 'block', 'use'];
            $allowedFilters = [
                'escape', 'e', 'raw', 'default', 'date', 'number_format',
                'upper', 'lower', 'capitalize', 'title', 'trim', 'replace',
                'length', 'first', 'last', 'join', 'split', 'nl2br',
                'abs', 'round', 'format',
            ];
            $allowedFunctions = ['date', 'min', 'max'];
            $allowedMethods = []; // žádné method calls na objektech
            $allowedProperties = []; // všechny array klíče OK, jen property accesy zakázané
            $policy = new SecurityPolicy($allowedTags, $allowedFilters, $allowedMethods, $allowedProperties, $allowedFunctions);

            $loader = new FilesystemLoader(dirname(__DIR__, 3) . '/templates/email');
            $this->sandboxTwig = new Environment($loader, [
                'autoescape' => 'html',
                'cache'      => false,
                'strict_variables' => false,
            ]);
            $this->sandboxTwig->addExtension(new SandboxExtension($policy, true)); // sandboxed=true
        }
        return $this->sandboxTwig;
    }

    /**
     * Načte data pro patičku emailu — fallback pro non-invoice templates (password_reset apod).
     * Použije MIN(id) supplier — primární / „system default" branding.
     *
     * Pro invoice/reminder emaily caller (InvoiceEmailVarsBuilder) předává
     * `vars['supplier']` z konkrétní faktury (přes invoice.supplier_id) — Mailer pak nevolá tuto metodu.
     * Cached na instance lifetime.
     */
    private function loadSupplierFooter(): ?array
    {
        if ($this->supplierFooter !== null) {
            return $this->supplierFooter ?: null;
        }

        try {
            $stmt = $this->db->pdo()->prepare(
                'SELECT s.id, s.company_name, s.display_name, s.tagline, s.street, s.city, s.zip,
                        s.email, s.phone, s.web,
                        s.email_branding_enabled, s.email_accent_color, s.email_logo_show_name, s.logo_path,
                        bp.id AS branding_profile_id, bp.display_name AS bp_display_name,
                        bp.tagline AS bp_tagline, bp.email AS bp_email, bp.phone AS bp_phone,
                        bp.web AS bp_web, bp.email_footer AS bp_email_footer, bp.logo_path AS bp_logo_path,
                        bp.accent_color AS bp_accent_color, bp.branding_enabled AS bp_branding_enabled,
                        bp.email_logo_show_name AS bp_email_logo_show_name,
                        bp.email_profile_id AS bp_email_profile_id,
                        co.name_cs AS country
                   FROM supplier s
              LEFT JOIN branding_profiles bp ON s.branding_profiles_enabled = 1 AND bp.id = s.default_branding_profile_id AND bp.supplier_id = s.id AND bp.is_active = 1
              LEFT JOIN countries co ON co.id = s.country_id
                  WHERE s.id = (SELECT MIN(id) FROM supplier)'
            );
            $stmt->execute();
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row !== false) {
                foreach (['display_name', 'tagline', 'email', 'phone', 'web', 'email_footer', 'logo_path'] as $field) {
                    $profileKey = 'bp_' . $field;
                    if (array_key_exists($profileKey, $row) && $row[$profileKey] !== null && $row[$profileKey] !== '') {
                        $row[$field] = $row[$profileKey];
                    }
                }
                if (!empty($row['branding_profile_id'])) {
                    $row['email_branding_enabled'] = (bool) $row['bp_branding_enabled'];
                    $row['email_logo_show_name'] = (bool) $row['bp_email_logo_show_name'];
                    $row['email_accent_color'] = (string) ($row['bp_accent_color'] ?: '#3B2D83');
                    $row['email_profile_id'] = $row['bp_email_profile_id'] !== null ? (int) $row['bp_email_profile_id'] : null;
                }
                $row['email_branding_enabled'] = (bool) ($row['email_branding_enabled'] ?? false);
                $row['email_accent_color']     = (string) ($row['email_accent_color'] ?: '#3B2D83');
                $row['accent_soft']            = AccentColor::emailBackground(
                    (bool) $row['email_branding_enabled'],
                    $row['email_accent_color'],
                );
            }
            $this->supplierFooter = $row !== false ? $row : [];
            return $this->supplierFooter ?: null;
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to load supplier footer: ' . $e->getMessage());
            $this->supplierFooter = [];
            return null;
        }
    }

    /**
     * Spočítá display rozměry loga pro 48px display height (HTML width/height
     * atributy v `<img>` tagu — respektovány všemi email klienty na rozdíl
     * od CSS max-height, které Outlook a další ignorují).
     *
     * Doplní do $supplier klíče `logo_display_width`, `logo_display_height`.
     * Pokud logo neexistuje nebo branding je vypnutý, klíče zůstanou null.
     */
    private function addLogoDisplaySize(array $supplier): array
    {
        $supplier['logo_display_width']  = null;
        $supplier['logo_display_height'] = null;

        if (empty($supplier['email_branding_enabled']) || empty($supplier['logo_path']) || empty($supplier['id'])) {
            return $supplier;
        }
        // SafeLogoPath: viz security report @andrejtomci #2
        $abs = SafeLogoPath::resolve((string) $supplier['logo_path'], (int) $supplier['id']);
        if ($abs === null) return $supplier;

        $info = @getimagesize($abs);
        if ($info === false || (int) $info[1] === 0) return $supplier;

        $targetH = 48;
        $w = (int) $info[0];
        $h = (int) $info[1];
        $supplier['logo_display_height'] = $targetH;
        $supplier['logo_display_width']  = max(1, (int) round($w * $targetH / $h));
        return $supplier;
    }

    /**
     * Rozparsuje `data:<mime>;base64,<data>` URI na raw bytes + content type
     * pro inline CID embed. Vrací null pokud URI není base64 data URI nebo
     * dekódování selže (pak se var ponechá beze změny a `<img>` se nezobrazí —
     * stejné jako kdyby QR nebylo vygenerováno).
     *
     * @return array{bytes:string,contentType:string}|null
     */
    private function decodeDataUri(string $uri): ?array
    {
        if (!preg_match('#^data:([^;,]+);base64,(.+)$#s', $uri, $m)) {
            return null;
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || $bytes === '') {
            return null;
        }
        return ['bytes' => $bytes, 'contentType' => $m[1]];
    }

    public function templateResolver(): EmailTemplateResolver
    {
        return new EmailTemplateResolver($this->templates, new SupplierEmailTemplateRepository($this->db), new EmailTemplateCatalog($this->config));
    }

    private function defaultSubject(string $code, string $locale): string
    {
        return (new EmailTemplateCatalog($this->config))->fallbackSubject($code, $locale);
    }
}
