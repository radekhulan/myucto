<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\HealthInsurance;

use MyInvoice\Repository\Submission\SubmissionRecipientRepository;
use MyInvoice\Service\Submission\Channel\SubmissionChannelException;

/**
 * Kanál podání po jednotlivých zdravotních pojišťovnách.
 *
 * Datová věta je od 1. 1. 2026 společná, její skutečné přijetí ale není u
 * všech sedmi pojišťoven stejné: zákon
 * (§ 25 odst. 7 zákona č. 592/1992 Sb., § 10c zákona č. 48/1997 Sb.) nechává
 * formát i způsob zaručené identity na pojišťovně. Pět pojišťoven stojí pod
 * Portálem ZP, VZP a ZP MV ČR mají vlastní cestu.
 *
 * **Katalog je fail-closed pro přímé portálové API.** ISDS je samostatná,
 * uživatelem potvrzovaná cesta. Každá pojišťovna má podle dne přípravy výchozí
 * přílohu a výčet dalších, které její pokyny nevylučují; firma volí jen z nich.
 * Kde pokyny další přílohy zakazují nebo připouštějí jediný formát (205, 207,
 * 211), volba není.
 *
 * Co katalog naopak umožňuje: vyrobit soubor a nechat ho účetní odeslat
 * doloženou cestou — datovou schránkou nebo ručním nahráním do portálu.
 */
final class HealthInsurerChannelCatalog
{
    public const REASON_PORTAL_DISPATCH_UNAVAILABLE =
        'zp_portal_dispatch_unavailable';
    public const REASON_PORTAL_GATEWAY_ON_REQUEST =
        'zp_portal_gateway_description_on_request';
    public const REASON_SHARED_MESSAGE_UNCONFIRMED =
        'zp_shared_data_message_acceptance_unconfirmed';

    /** Poslední den přechodného období pro dosavadní elektronické formáty. */
    private const LEGACY_FORMAT_TRANSITION_END = '2026-12-31';
    private const VOZP_HOZ_RECIPIENT_CODE = 'zp_vozp_hoz_201';
    private const VOZP_LEGACY_HOZ_BOX = 'uhff5yj';
    public const VOZP_RECIPIENT_CHANGED = 'health_submission_recipient_changed';

    private const RECIPIENT_CODES = [
        '111' => 'zp_vzp_111',
        '201' => 'zp_vozp_201',
        '205' => 'zp_cpzp_205',
        '207' => 'zp_ozp_207',
        '209' => 'zp_zpskoda_209',
        '211' => 'zp_zpmvcr_211',
        '213' => 'zp_rbp_213',
    ];

    /** @var array<string,HealthInsurerChannel>|null */
    private static ?array $channels = null;

    /** @return array<string,HealthInsurerChannel> */
    public function channels(): array
    {
        return self::$channels ??= self::build();
    }

    public function forInsurer(string $insurerCode): HealthInsurerChannel
    {
        $channel = $this->channels()[$insurerCode] ?? null;
        if ($channel === null) {
            throw new HealthNotificationException(
                'zp_insurer_code_unknown',
                'Kód zdravotní pojišťovny není v jednotné datové větě.',
            );
        }

        return $channel;
    }

    public function recipientCodeFor(string $insurerCode): string
    {
        $this->forInsurer($insurerCode);

        return self::RECIPIENT_CODES[$insurerCode];
    }

    /** @return array<string,mixed>|null */
    public function findRecipient(
        SubmissionRecipientRepository $recipients,
        int $supplierId,
        string $insurerCode,
        bool $bulkNotification,
    ): ?array {
        $code = $this->recipientCodeFor($insurerCode);
        if ($insurerCode === '201' && $bulkNotification) {
            $dedicated = $recipients->findByCode($supplierId, self::VOZP_HOZ_RECIPIENT_CODE);
            if ($dedicated !== null) {
                return $dedicated;
            }
            $general = $recipients->findByCode($supplierId, $code);
            if ($general !== null && (!$general['is_active']
                || strtolower(trim((string) $general['isds_box_id'])) !== self::VOZP_LEGACY_HOZ_BOX)
            ) {
                return $general;
            }

            return $recipients->findVisibleByCode($supplierId, self::VOZP_HOZ_RECIPIENT_CODE);
        }

        return $recipients->findVisibleByCode($supplierId, $code);
    }

    public function assertVozpBulkRecipientCurrent(
        SubmissionRecipientRepository $recipients,
        int $supplierId,
        ?string $queuedBoxId,
    ): void {
        $recipient = $this->findRecipient($recipients, $supplierId, '201', true);
        $boxId = strtolower(trim((string) ($recipient['isds_box_id'] ?? '')));
        if (($recipient['is_active'] ?? false) && $boxId !== '' && $boxId === strtolower(trim((string) $queuedBoxId))) {
            return;
        }

        throw new SubmissionChannelException(
            self::VOZP_RECIPIENT_CHANGED,
            'Příjemce HOZ VoZP se změnil. Zkontrolujte schránku v číselníku příjemců, zrušte dosud čekající zprávu a zařaďte podání do fronty znovu.',
            409,
        );
    }

    /**
     * Smí aplikace podání odeslat sama? Nikdy — a vždy s důvodem, který
     * pojmenuje, co přesně chybí.
     */
    public function assertDispatchable(string $insurerCode): never
    {
        $channel = $this->forInsurer($insurerCode);

        throw new HealthNotificationException(
            $channel->undocumentedReasonCode,
            sprintf(
                'Přímé odeslání do portálu pojišťovny %s aplikace nenabízí. %s',
                $channel->insurerCode,
                $channel->note,
            ),
        );
    }

    /** @return array<string,HealthInsurerChannel> */
    private static function build(): array
    {
        $channels = [
            new HealthInsurerChannel(
                insurerCode: '111',
                kind: HealthInsurerChannelKind::OwnPortal,
                portalUrl: 'https://point.vzp.cz',
                isdsAttachmentRules: self::pdfIn2026Then(HealthInsurerIsdsAttachmentFormat::TextPdf, [HealthInsurerIsdsAttachmentFormat::TextPdfAndXml]),
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_PORTAL_DISPATCH_UNAVAILABLE,
                note: 'VZP pro datovou schránku doporučuje přehled i oznámení v PDF. '
                    . 'Nové XML (HOZ 4.0, PPZ 11.0) přijímá od roku 2027 ve VZP Pointu, '
                    . 'kam soubor nahrajete ručně. K PDF ho lze do zprávy přiložit.',
            ),
            new HealthInsurerChannel(
                insurerCode: '201',
                kind: HealthInsurerChannelKind::SharedPortal,
                portalUrl: 'https://portal.vozp.cz',
                isdsAttachmentRules: self::pdfIn2026Then(HealthInsurerIsdsAttachmentFormat::TextPdfAndXml, [HealthInsurerIsdsAttachmentFormat::TextPdf, HealthInsurerIsdsAttachmentFormat::Xml]),
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_PORTAL_GATEWAY_ON_REQUEST,
                note: 'VoZP přijímá datovou schránkou PDF i XML a závazný formát pro rok 2027 '
                    . 'nezveřejnila, proto MyÚčto posílá obojí. Schránka pro HOZ je '
                    . 'ústředí VoZP (p3aaext), pro PPZ pobočka Olomouc.',
            ),
            new HealthInsurerChannel(
                insurerCode: '205',
                kind: HealthInsurerChannelKind::SharedPortal,
                portalUrl: 'https://portal.cpzp.cz',
                isdsAttachmentRules: [self::rule('2026-01-01', null, HealthInsurerIsdsAttachmentFormat::Xml)],
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_PORTAL_GATEWAY_ON_REQUEST,
                note: 'XML lze podat E-přepážkou nebo datovou schránkou. '
                    . 'Předmět datové zprávy má obsahovat PPPZ a zpráva nesmí '
                    . 'obsahovat další přílohy.',
            ),
            new HealthInsurerChannel(
                insurerCode: '207',
                kind: HealthInsurerChannelKind::SharedPortal,
                portalUrl: 'https://portal.ozp.cz',
                isdsAttachmentRules: [self::rule('2026-01-01', null, HealthInsurerIsdsAttachmentFormat::Xml)],
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_PORTAL_GATEWAY_ON_REQUEST,
                note: 'OZP za elektronické podání považuje jen XML. Lze ho podat Portálem ZP nebo datovou schránkou. '
                    . 'MyÚčto od roku 2027 připravuje HOZ ve verzi 4.0 a PPZ ve verzi 11.0 podle formulářů OZP.',
            ),
            new HealthInsurerChannel(
                insurerCode: '209',
                kind: HealthInsurerChannelKind::SharedPortal,
                portalUrl: 'https://portal.zpskoda.cz',
                isdsAttachmentRules: self::pdfIn2026Then(HealthInsurerIsdsAttachmentFormat::TextPdfAndXml, [HealthInsurerIsdsAttachmentFormat::TextPdf, HealthInsurerIsdsAttachmentFormat::Xml]),
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_SHARED_MESSAGE_UNCONFIRMED,
                note: 'ZPŠ uvádí pro datovou schránku PDF, dosavadní formáty ale výslovně '
                    . 'zaručuje jen do konce roku 2026. MyÚčto proto od roku 2027 posílá PDF i XML.',
            ),
            new HealthInsurerChannel(
                insurerCode: '211',
                kind: HealthInsurerChannelKind::OwnPortal,
                portalUrl: 'https://eforms.zpmvcr.cz',
                isdsAttachmentRules: [self::rule('2026-01-01', null, HealthInsurerIsdsAttachmentFormat::TextPdf)],
                automatedDispatchDocumented: false,
                undocumentedReasonCode: self::REASON_PORTAL_DISPATCH_UNAVAILABLE,
                note: 'ZP MV přijímá přes datovou schránku strojově čitelné '
                    . 'PDF i po spuštění nového XML/B2B rozhraní. MyÚčto '
                    . 'proto ISDS automaticky na XML nepřepíná; B2B zůstává '
                    . 'samostatný kanál.',
            ),
            new HealthInsurerChannel(
                insurerCode: '213',
                kind: HealthInsurerChannelKind::SharedPortal,
                portalUrl: 'https://portal.rbp-zp.cz',
                isdsAttachmentRules: [self::rule('2026-01-01', null, HealthInsurerIsdsAttachmentFormat::Xml, [HealthInsurerIsdsAttachmentFormat::TextPdf, HealthInsurerIsdsAttachmentFormat::TextPdfAndXml])],
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_SHARED_MESSAGE_UNCONFIRMED,
                note: 'RBP přijímá datovou schránkou nebo aplikací my213 XML '
                    . 'i strojově čitelné PDF.',
            ),
        ];

        $indexed = [];
        foreach ($channels as $channel) {
            $indexed[$channel->insurerCode] = $channel;
        }

        return $indexed;
    }

    /**
     * @param list<HealthInsurerIsdsAttachmentFormat> $alternatives
     * @return array{from:string,to:?string,format:HealthInsurerIsdsAttachmentFormat,options:list<HealthInsurerIsdsAttachmentFormat>}
     */
    private static function rule(
        string $from,
        ?string $to,
        HealthInsurerIsdsAttachmentFormat $format,
        array $alternatives = [],
    ): array {
        return [
            'from' => $from,
            'to' => $to,
            'format' => $format,
            'options' => [$format, ...$alternatives],
        ];
    }

    /**
     * Do konce roku 2026 PDF s textovou vrstvou, protože nová datová věta se
     * přijímá až od 1. 1. 2027. Potom výchozí formát podle pojišťovny a další,
     * které její pokyny nevylučují.
     *
     * @param list<HealthInsurerIsdsAttachmentFormat> $alternatives
     * @return list<array{from:string,to:?string,format:HealthInsurerIsdsAttachmentFormat,options:list<HealthInsurerIsdsAttachmentFormat>}>
     */
    private static function pdfIn2026Then(
        HealthInsurerIsdsAttachmentFormat $format,
        array $alternatives,
    ): array {
        return [
            self::rule('2026-01-01', self::LEGACY_FORMAT_TRANSITION_END, HealthInsurerIsdsAttachmentFormat::TextPdf),
            self::rule('2027-01-01', null, $format, $alternatives),
        ];
    }
}
