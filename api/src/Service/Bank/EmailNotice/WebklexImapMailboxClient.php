<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\EmailNotice;

use Illuminate\Support\Collection;
use MyInvoice\Service\Mail\Imap\ImapAuthentication;
use MyInvoice\Service\Mail\Imap\ImapAuthSettings;
use MyInvoice\Support\PdfBytes;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\IMAP;
use Webklex\PHPIMAP\Query\WhereQuery;

final class WebklexImapMailboxClient implements ImapMailboxClientInterface
{
    private const BATCH_BYTES = 8 * 1024 * 1024;
    public const MAX_MESSAGE_BYTES = 32 * 1024 * 1024;

    public function __construct(
        private readonly EmailNoticeTextNormalizer $normalizer,
        private readonly ?\Closure $clientFactory = null,
        private readonly ?ImapAuthentication $authentication = null,
    ) {}

    /** @return iterable<BankEmailNoticeMessage|ImapMessageReadFailure> */
    public function latest(array $settings, int $limit): iterable
    {
        $stage = 'configuration';
        try {
            $client = $this->client($settings);
            $stage = 'connect';
            $client->connect();
            try {
                $stage = 'select_folder';
                $folder = $this->folder($client, $settings);
                $uidValidity = $this->uidValidity($client, $folder);
                $stage = 'read_messages';
                $query = $folder->query()->whereAll()->leaveUnread()->fetchOrderAsc();
                $uids = array_map('intval', array_reverse(array_slice($query->search()->all(), -max(1, $limit))));
                if ($uids === []) {
                    return;
                }
                $sizes = $client->getConnection()->sizes($uids, IMAP::ST_UID)->validatedData();

                $batch = [];
                $bytes = 0;
                foreach ($uids as $uid) {
                    $size = (int) ($sizes[$uid] ?? 0);
                    $failure = match (true) {
                        $size <= 0 => "IMAP server nevrátil velikost zprávy (UID {$uid}).",
                        $size > self::MAX_MESSAGE_BYTES => sprintf(
                            'Zpráva UID %d má %.1F MB a překračuje limit %d MB, zpracujte ji ručně.',
                            $uid,
                            $size / 1024 / 1024,
                            intdiv(self::MAX_MESSAGE_BYTES, 1024 * 1024),
                        ),
                        default => null,
                    };
                    if ($batch !== [] && ($failure !== null || $bytes + $size > self::BATCH_BYTES)) {
                        yield from $this->fetchBatch($query, $batch, $settings);
                        $batch = [];
                        $bytes = 0;
                    }
                    if ($failure !== null) {
                        yield $size > self::MAX_MESSAGE_BYTES
                            ? $this->oversizedFailure($folder, $uid, $failure, $uidValidity, $size)
                            : new ImapMessageReadFailure($uid, $failure);
                        continue;
                    }
                    $batch[] = $uid;
                    $bytes += $size;
                }
                if ($batch !== []) {
                    yield from $this->fetchBatch($query, $batch, $settings);
                }
            } finally {
                $client->disconnect();
            }
        } catch (\Throwable $e) {
            if (($settings['auth_mode'] ?? null) === ImapAuthSettings::MICROSOFT) {
                throw new \RuntimeException($this->failureMessage($settings, $e, $stage, 'scan'));
            }
            throw $e;
        }
    }

    /**
     * @param list<int> $uids
     * @param array<string,mixed> $settings
     * @return iterable<BankEmailNoticeMessage>
     */
    private function fetchBatch(WhereQuery $query, array $uids, array $settings): iterable
    {
        try {
            $messages = $query->curate_messages(new Collection($uids));
            foreach ($messages as $message) {
                yield $this->toNoticeMessage($message, $settings);
            }
        } finally {
            unset($message, $messages);
            gc_collect_cycles();
        }
    }

    /**
     * UIDVALIDITY vybrané složky. Bez ní by si skener nemohl bezpečně zapamatovat
     * přeskočenou zprávu podle UID: po přestavbě schránky patří stejné UID jiné zprávě.
     */
    private function uidValidity(\Webklex\PHPIMAP\Client $client, \Webklex\PHPIMAP\Folder $folder): ?int
    {
        $path = (string) ($folder->path ?? '');
        if ($path === '') {
            return null;
        }
        $value = (int) ($client->openFolder($path, true)['uidvalidity'] ?? 0);
        return $value > 0 ? $value : null;
    }

    /**
     * Příliš velká zpráva se nestahuje, načte se jen její hlavička (Message-ID,
     * odesílatel, předmět, datum), aby ji uživatel v poště našel.
     */
    private function oversizedFailure(\Webklex\PHPIMAP\Folder $folder, int $uid, string $reason, ?int $uidValidity, int $size): ImapMessageReadFailure
    {
        $messageId = $date = $sender = $subject = null;
        try {
            $header = $folder->query()->leaveUnread()->fetchBody(false)->getMessageByUid($uid);
            $messageId = trim((string) $header->getMessageId()) ?: null;
            $date = $this->messageDate($header);
            $sender = MimeHeaderDecoder::decode((string) $header->getFrom()) ?: null;
            $subject = MimeHeaderDecoder::decode((string) $header->getSubject()) ?: null;
        } catch (\Throwable) {
            // Bez hlavičky si skener zprávu zapamatuje jen podle UID a UIDVALIDITY.
        } finally {
            unset($header);
        }
        return new ImapMessageReadFailure($uid, $reason, true, $uidValidity, $size, $messageId, $date, $sender, $subject);
    }

    /**
     * @param array<string,mixed> $settings
     */
    private function toNoticeMessage(object $message, array $settings): BankEmailNoticeMessage
    {
        $html = (string) $message->getHTMLBody();
        $text = (string) $message->getTextBody();
        $rawBody = method_exists($message, 'getRawBody') ? (string) $message->getRawBody() : ($html !== '' ? $html : $text);
        $body = $text !== '' ? $text : ($html !== '' ? $html : $rawBody);

        return new BankEmailNoticeMessage(
            uid: (int) $message->getUid() ?: null,
            messageId: trim((string) $message->getMessageId()) ?: null,
            date: $this->messageDate($message),
            sender: MimeHeaderDecoder::decode((string) $message->getFrom()),
            subject: MimeHeaderDecoder::decode((string) $message->getSubject()),
            text: $this->normalizer->normalize($body),
            raw: $rawBody,
            authResults: $this->authenticationResults($message),
            allowForwarded: (bool) ($settings['allow_forwarded'] ?? false),
            forwardedFrom: trim((string) ($settings['forwarded_from'] ?? '')),
            attachments: (empty($settings['ingest_pdf_invoices']) && empty($settings['ingest_pdf_statements']))
                ? []
                : $this->attachments($message, !empty($settings['managed_invoice_intake'])),
            previewText: $text,
            previewHtml: trim($text) === '' ? $html : null,
        );
    }

    /**
     * PDF přílohy zprávy. Volá se jen u účtů se zapnutým načítáním PDF faktur.
     *
     * Rozhoduje magic `%PDF`, ne přípona ani MIME typ — obojí si určuje odesílatel.
     *
     * Velikostní pravidlo (20 MiB) se tu ZÁMĚRNĚ neuplatňuje — příliš velkou
     * přílohu má zamítnout a ZALOGOVAT {@see EmailPdfInvoiceIngestor}, aby po ní
     * zůstala stopa.
     *
     * @return list<EmailAttachment>
     */
    private function attachments(object $message, bool $managedIntake): array
    {
        try {
            if (!method_exists($message, 'getAttachments')) {
                return [];
            }
            $out = [];
            foreach ($message->getAttachments() as $attachment) {
                $name = trim(MimeHeaderDecoder::decode((string) $attachment->getName()));
                if ($name === '') {
                    $ext = trim((string) $attachment->getExtension());
                    $name = 'priloha' . ($ext !== '' ? '.' . $ext : '');
                }
                $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $raw = (string) $attachment->getContent();
                $content = PdfBytes::normalize($raw);
                if (!str_starts_with($content, '%PDF')) {
                    if (!$managedIntake || $raw === '' || !in_array($extension, ['isdoc', 'xml', 'isdocx', 'jpg', 'jpeg', 'png'], true)) {
                        continue;
                    }
                    $content = $raw;
                }
                $out[] = new EmailAttachment(
                    filename: $name,
                    mimeType: strtolower(trim((string) $attachment->getMimeType())),
                    content: $content,
                );
            }
            return $out;
        } catch (\Throwable) {
            // Nečitelná příloha nesmí shodit zpracování samotného avíza.
            return [];
        }
    }

    public function test(array $settings): array
    {
        $stage = 'configuration';
        try {
            $client = $this->client($settings);
            $stage = 'connect';
            $client->connect();
            try {
                $stage = 'list_folders';
                $folders = [];
                foreach ($client->getFolders(false) as $folder) {
                    $folders[] = (string) $folder->path;
                }
            } finally {
                $client->disconnect();
            }
            if (($settings['auth_mode'] ?? null) === ImapAuthSettings::MICROSOFT) {
                $this->authentication?->reportProbeSuccess(ImapAuthSettings::INCOMING, 'list_folders', $settings, count($folders));
            }
            return ['ok' => true, 'message' => 'IMAP připojení je funkční.', 'folders' => $folders];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $this->failureMessage($settings, $e, $stage, 'list_folders')];
        }
    }

    public function postProcess(array $settings, BankEmailNoticeMessage $message, string $kind, bool $noticeImported = false): ?string
    {
        $action = (string) ($settings[$kind . '_action'] ?? 'none');
        $markSeen = $noticeImported && !empty($settings['mark_seen_after_import']);
        if ($action === 'none' && !$markSeen) {
            return null;
        }
        if ($message->uid === null) {
            return 'Zprávu nelze upravit: chybí IMAP UID.';
        }

        $stage = 'configuration';
        try {
            $client = $this->client($settings);
            $stage = 'connect';
            $client->connect();
            try {
                $stage = 'select_folder';
                $folder = $this->folder($client, $settings);
                $stage = 'read_messages';
                $imapMessage = $folder->query()->leaveUnread()->fetchBody(false)->getMessageByUid($message->uid);
                $stage = 'update_message';
                // Příznak zapisujeme před případným přesunem, který mění složku a UID.
                if ($markSeen || ($action === 'mark_seen' && $kind === 'success')) {
                    if (!$imapMessage->setFlag('Seen') || !$imapMessage->hasFlag('seen')) {
                        throw new \RuntimeException('IMAP server nepotvrdil označení zprávy jako přečtené.');
                    }
                }
                if ($action === 'add_flag') {
                    $flag = (string) ($settings[$kind . '_flag'] ?? '');
                    if ($flag !== '') {
                        $imapMessage->setFlag($flag);
                    }
                } elseif ($action === 'move') {
                    $target = (string) ($settings[$kind . '_move_folder'] ?? '');
                    if ($target !== '') {
                        $imapMessage->move($target);
                    }
                }
            } finally {
                $client->disconnect();
            }
            return null;
        } catch (\Throwable $e) {
            return $this->failureMessage($settings, $e, $stage, 'postprocess');
        }
    }

    /**
     * @param array<string,mixed> $settings
     */
    private function client(array $settings): \Webklex\PHPIMAP\Client
    {
        $auth = [];
        if (($settings['auth_mode'] ?? null) === ImapAuthSettings::MICROSOFT) {
            $auth = ($this->authentication ?? throw new \LogicException('IMAP OAuth není nakonfigurován.'))
                ->options($settings, ImapAuthSettings::INCOMING);
        }
        if ($this->clientFactory !== null) {
            return ($this->clientFactory)($auth + $settings);
        }
        if (!class_exists(ClientManager::class)) {
            throw new \RuntimeException('Knihovna webklex/php-imap není nainstalovaná.');
        }
        $manager = new ClientManager([
            'default' => 'default',
            'accounts' => [],
            'options' => [
                'fetch' => IMAP::FT_PEEK,
                'sequence' => IMAP::ST_UID,
                'fetch_body' => true,
                'fetch_flags' => true,
                'message_key' => 'uid',
                'fetch_order' => 'desc',
                'rfc822' => true,
                'soft_fail' => true,
                'debug' => false,
            ],
        ]);
        return $manager->make($auth + [
            'host' => (string) ($settings['host'] ?? ''),
            'port' => (int) ($settings['port'] ?? 993),
            'protocol' => 'imap',
            'encryption' => ($settings['encryption'] ?? 'ssl') === 'none' ? false : (string) ($settings['encryption'] ?? 'ssl'),
            'validate_cert' => (bool) ($settings['validate_cert'] ?? true),
            'username' => (string) ($settings['username'] ?? ''),
            'password' => (string) ($settings['password'] ?? ''),
            'authentication' => null,
            'rfc' => 'RFC822',
            'timeout' => 30,
            'extensions' => [],
        ]);
    }

    /** @param array<string,mixed> $settings */
    private function failureMessage(array $settings, \Throwable $error, string $stage, string $operation): string
    {
        if (($settings['auth_mode'] ?? null) !== ImapAuthSettings::MICROSOFT) {
            return $error->getMessage();
        }

        return $this->authentication?->reportFailure($error, $stage, ImapAuthSettings::INCOMING, $operation, $settings)
            ?? 'Microsoft 365: služba OAuth není nakonfigurována. [imap_configuration_invalid]';
    }

    /**
     * @param array<string,mixed> $settings
     */
    private function folder(\Webklex\PHPIMAP\Client $client, array $settings): \Webklex\PHPIMAP\Folder
    {
        $path = trim((string) ($settings['folder'] ?? 'INBOX')) ?: 'INBOX';
        $folder = $client->getFolderByPath($path, false, true);
        if ($folder !== null) {
            return $folder;
        }

        $available = [];
        foreach ($client->getFolders(false, null, true) as $candidate) {
            $available[] = (string) $candidate->path;
            if ((string) $candidate->full_name === $path || (string) $candidate->name === $path) {
                return $candidate;
            }
        }

        throw new \RuntimeException(
            'IMAP složka nebyla nalezena: ' . $path
            . ($available !== [] ? '. Dostupné složky: ' . implode(', ', $available) : '.')
        );
    }

    /**
     * Vytáhne hodnoty hlaviček Authentication-Results z raw hlaviček zprávy.
     * Pořadí v raw = shora dolů = nejnovější hop (přijímací server) první.
     *
     * @return list<string>
     */
    private function authenticationResults(object $message): array
    {
        try {
            $header = method_exists($message, 'getHeader') ? $message->getHeader() : null;
            $raw = is_object($header) && isset($header->raw) ? (string) $header->raw : '';
        } catch (\Throwable) {
            $raw = '';
        }
        if (trim($raw) === '') {
            return [];
        }
        // Hlavička může být zalomená na víc řádků (pokračování začíná mezerou/tabem).
        if (preg_match_all('/^Authentication-Results:[ \t]*(.*(?:\r?\n[ \t]+.*)*)/mi', $raw, $m) < 1) {
            return [];
        }
        $out = [];
        foreach ($m[1] as $value) {
            $value = trim((string) preg_replace('/\s+/', ' ', $value));
            if ($value !== '') {
                $out[] = $value;
            }
        }
        return $out;
    }

    /**
     * Datum zprávy TAK, JAK PŘIŠLO v hlavičce `Date:`, včetně offsetu odesílatele.
     *
     * ⚠️ Zóna se tu ZÁMĚRNĚ nepřevádí: {@see BankEmailNoticeMessage::fallbackHash()}
     * hashuje `format('c')` a podle toho hashe se poznávají už zpracovaná avíza bez
     * `Message-ID`. Převod zóny by změnil offset v renderu, tím i hash — a první běh
     * po nasazení by všechna taková avíza naimportoval a spároval znovu.
     *
     * Kalendářní den se z toho odvozuje až v parserech přes
     * {@see BankEmailNoticeMessage::dateInAppTimezone()}.
     */
    private function messageDate(object $message): ?\DateTimeImmutable
    {
        try {
            $date = $message->getDate();
            if (is_object($date) && method_exists($date, 'toDate')) {
                $dt = $date->toDate();
                if ($dt instanceof \DateTimeInterface) {
                    return \DateTimeImmutable::createFromInterface($dt);
                }
            }
            $text = trim((string) $date);
            return $text !== '' ? new \DateTimeImmutable($text) : null;
        } catch (\Throwable) {
            return null;
        }
    }

}
