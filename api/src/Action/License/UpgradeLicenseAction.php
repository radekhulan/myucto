<?php

declare(strict_types=1);

namespace MyInvoice\Action\License;

use MyInvoice\Http\Json;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\License\LicenseService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * POST /api/license/upgrade {users} — in-place navýšení počtu uživatelů. Server
 * strhne poměrný doplatek z uložené karty a ihned navýší místa; lokálně se vynutí
 * obnova tokenu s vyšším limitem (admin only).
 */
final class UpgradeLicenseAction
{
    /**
     * Předplatné placené fakturou nemá uloženou kartu. Licenční server změnu
     * nestrhne, ale založí jednorázovou platbu kartou a pošle na ni `pay_url`.
     * Sdílí ji všechny placené změny licence (místa, úložiště, tarif, Mzdy).
     */
    public const CARD_PAYMENT_REQUIRED_MESSAGE = 'Předplatné nemá uloženou platební kartu, změnu proto '
        . 'zaplatíte kartou na platební stránce. Otevřete odkaz k platbě.';
    public const UPGRADE_IN_PROGRESS_MESSAGE = 'Předchozí změna licence se ještě zpracovává. Zkuste to prosím za chvíli.';
    public const PREVIOUS_PAYMENT_OPEN_MESSAGE = 'Máte otevřenou platbu za jinou změnu předplatného. '
        . 'Dokončete ji, nebo ji na platební stránce zrušte a cenu si nechte spočítat znovu.';
    public const QUOTE_CHANGED_MESSAGE = 'Cena se mezitím změnila. Nechte si prosím spočítat aktuální cenu znovu.';

    private const ERROR_MESSAGES = [
        'invalid_key'           => 'Aktivní licence nenalezena. Nejprve aktivujte licenční klíč.',
        'not_upgradable'        => 'Tuto licenci nelze navýšit.',
        'not_an_upgrade'        => 'Zadaný počet uživatelů není navýšením oproti aktuálnímu předplatnému.',
        'subscription_inactive' => 'Předplatné není aktivní. Zkontrolujte platbu na myucto.cz.',
        'no_parent_payment'     => 'Navýšení je možné jen u předplatného s uloženou kartou.',
        'charge_failed'         => 'Platbu se nepodařilo strhnout z uložené karty. Doplatek zaplatíte '
            . 'jinou kartou přes odkaz níže. Poslali jsme ho i e-mailem.',
        'recurrence_daily_limit' => 'GoPay dosáhl denního limitu automatických plateb. Doplatek zaplaťte jednorázově kartou. Pro příští obnovu použijeme dosud uloženou kartu.',
        'charge_pending'        => 'Platba se zpracovává. Nekupujte prosím znovu — jakmile ji brána potvrdí, změna se projeví sama.',
        'upgrade_in_progress'   => self::UPGRADE_IN_PROGRESS_MESSAGE,
        'previous_payment_open' => self::PREVIOUS_PAYMENT_OPEN_MESSAGE,
        'quote_changed'         => self::QUOTE_CHANGED_MESSAGE,
        'card_payment_required' => self::CARD_PAYMENT_REQUIRED_MESSAGE,
        'instance_required'     => 'U hostovaného provozu je pro navýšení nutné ověření této instalace.',
        'not_bound'             => 'Tato instalace není k licenci aktivně přiřazená.',
        'server_unreachable'    => 'Licenční server je nedostupný. Zkuste to prosím za chvíli.',
        'upgrade_failed'        => 'Navýšení se nezdařilo. Zkuste to prosím znovu.',
    ];

    public static function message(string $error): string
    {
        return self::ERROR_MESSAGES[$error] ?? self::ERROR_MESSAGES['upgrade_failed'];
    }

    public function __construct(
        private readonly LicenseService $license,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::isSuperadmin($request)) {
            return Json::error($response, 'forbidden', 'Pouze admin.', 403);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $users = (int) ($body['users'] ?? 0);
        $quoteToken = trim((string) ($body['quote_token'] ?? ''));
        if ($users < 1) {
            return Json::error($response, 'validation_failed', 'Zadejte cílový počet uživatelů.', 400);
        }
        if ($quoteToken === '') {
            return Json::error($response, 'quote_required', 'Nejdříve si nechte spočítat aktuální cenu.', 400);
        }

        $result = $this->license->upgrade($users, $quoteToken);
        if (($result['ok'] ?? false) !== true) {
            $error = (string) ($result['error'] ?? 'upgrade_failed');
            $message = self::message($error);
            $status = $error === 'server_unreachable' ? 503 : 422;
            // ⚠️ `pay_url` musí projít až na obrazovku: po neprojité kartě je to
            // jediná nabídka, která dává smysl — opakovat totéž nepomůže.
            $extra = isset($result['pay_url']) ? ['pay_url' => (string) $result['pay_url']] : [];
            if (isset($result['pay_url'], $result['order_id'])) {
                $extra['order_id'] = (string) $result['order_id'];
            }
            return Json::error($response, $error, $message, $status, $extra);
        }

        return Json::ok($response, [
            'new_users'      => $result['new_users'] ?? $users,
            'amount_charged' => $result['amount_charged'] ?? null,
            'scheduled'      => (bool) ($result['scheduled'] ?? false),
            'effective_at'   => $result['effective_at'] ?? null,
            'pending'        => (bool) ($result['pending'] ?? false),
            'order_id'       => isset($result['order_id']) ? (string) $result['order_id'] : null,
            'state'          => $result['state']->toArray($this->license->buyUrl()),
        ]);
    }
}
