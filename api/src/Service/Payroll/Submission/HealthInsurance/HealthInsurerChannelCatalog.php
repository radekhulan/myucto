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
 * uživatelem potvrzovaná cesta. Příloha se volí podle účinnosti: společné XML
 * nebo vytěžitelné PDF, nikdy odhadem.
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
                isdsAttachmentRules: self::pdfUntilTransitionEndThenXml(),
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_PORTAL_DISPATCH_UNAVAILABLE,
                note: 'VZP zveřejňuje jednotné vydání tiskopisů 2026 '
                    . '(UNI 73.51 a UNI 76.51) i XDP šablonu pro hromadné '
                    . 'vyplnění z účetních systémů. Pro datovou schránku '
                    . 'MyÚčto do konce roku 2026 vyplní přímo připnutý úřední '
                    . 'tiskopis a jeho integritu ověří proti připnutému otisku; '
                    . 'od roku 2027 připraví HOZ podle XSD 4.0 a PPZ podle XSD 11.0.',
            ),
            new HealthInsurerChannel(
                insurerCode: '201',
                kind: HealthInsurerChannelKind::SharedPortal,
                portalUrl: 'https://portal.vozp.cz',
                isdsAttachmentRules: self::pdfUntilTransitionEndThenXml(),
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_PORTAL_GATEWAY_ON_REQUEST,
                note: 'VoZP umožňuje podání v Klientském portálu. Výchozí '
                    . 'datová schránka pro HOZ je ústředí VoZP (p3aaext), u PPZ pobočka Olomouc. '
                    . 'Před odesláním XML od roku 2027 ověřte formát u pojišťovny.',
            ),
            new HealthInsurerChannel(
                insurerCode: '205',
                kind: HealthInsurerChannelKind::SharedPortal,
                portalUrl: 'https://portal.cpzp.cz',
                isdsAttachmentRules: [self::xmlSince('2026-01-01')],
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_PORTAL_GATEWAY_ON_REQUEST,
                note: 'XML lze podat E-přepážkou nebo datovou schránkou. '
                    . 'Předmět datové zprávy má obsahovat PPPZ a zpráva nemá '
                    . 'obsahovat další přílohy.',
            ),
            new HealthInsurerChannel(
                insurerCode: '207',
                kind: HealthInsurerChannelKind::SharedPortal,
                portalUrl: 'https://portal.ozp.cz',
                isdsAttachmentRules: [self::xmlSince('2026-01-01')],
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_PORTAL_GATEWAY_ON_REQUEST,
                note: 'XML lze podat Portálem ZP nebo datovou schránkou OZP. '
                    . 'MyÚčto od roku 2027 připravuje HOZ ve verzi 4.0 a PPZ ve verzi 11.0 podle formulářů OZP.',
            ),
            new HealthInsurerChannel(
                insurerCode: '209',
                kind: HealthInsurerChannelKind::SharedPortal,
                portalUrl: 'https://portal.zpskoda.cz',
                isdsAttachmentRules: self::pdfUntilTransitionEndThenXml(),
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_SHARED_MESSAGE_UNCONFIRMED,
                note: 'ZPŠ uvádí Portál ZP a přijímání dosavadních příloh ve '
                    . 'formátu PDF do konce roku 2026. Před odesláním XML '
                    . 'datovou schránkou od roku 2027 ověřte formát u pojišťovny.',
            ),
            new HealthInsurerChannel(
                insurerCode: '211',
                kind: HealthInsurerChannelKind::OwnPortal,
                portalUrl: 'https://eforms.zpmvcr.cz',
                isdsAttachmentRules: [self::pdfSince('2026-01-01')],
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
                isdsAttachmentRules: [self::xmlSince('2026-01-01')],
                automatedDispatchDocumented: false,
                undocumentedReasonCode:
                    self::REASON_SHARED_MESSAGE_UNCONFIRMED,
                note: 'Přehled lze podat Portálem ZP, aplikací my213 nebo '
                    . 'datovou schránkou ve formátu XML.',
            ),
        ];

        $indexed = [];
        foreach ($channels as $channel) {
            $indexed[$channel->insurerCode] = $channel;
        }

        return $indexed;
    }

    /** @return array{from:string,to:null,format:HealthInsurerIsdsAttachmentFormat} */
    private static function xmlSince(string $from): array
    {
        return [
            'from' => $from,
            'to' => null,
            'format' => HealthInsurerIsdsAttachmentFormat::Xml,
        ];
    }

    /** @return array{from:string,to:null,format:HealthInsurerIsdsAttachmentFormat} */
    private static function pdfSince(string $from): array
    {
        return [
            'from' => $from,
            'to' => null,
            'format' => HealthInsurerIsdsAttachmentFormat::TextPdf,
        ];
    }

    /** @return array{from:string,to:string,format:HealthInsurerIsdsAttachmentFormat} */
    private static function pdfBetween(string $from, string $to): array
    {
        return [
            'from' => $from,
            'to' => $to,
            'format' => HealthInsurerIsdsAttachmentFormat::TextPdf,
        ];
    }

    /**
     * Dosavadní elektronické formáty (PDF s čitelnou textovou vrstvou) se
     * přijímají jen v přechodném období do 31. 12. 2026; potom zůstává jen
     * nový jednotný formát (ČPZP Změny 2026, oddíl Přechod na nové formáty).
     * Jednotnou datovou větou je XSD sedmi pojišťoven (autor VZP), takže od
     * 1. 1. 2027 se příloha přepne na společné XML. Bez navazujícího pravidla
     * by od ledna 2027 nešel vyrobit ani soubor pro ruční podání.
     *
     * @return list<array{from:string,to:?string,format:HealthInsurerIsdsAttachmentFormat}>
     */
    private static function pdfUntilTransitionEndThenXml(): array
    {
        return [
            self::pdfBetween('2026-01-01', self::LEGACY_FORMAT_TRANSITION_END),
            self::xmlSince('2027-01-01'),
        ];
    }

}
