<?php

declare(strict_types=1);

namespace MyInvoice\Action\Nonprofit;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\Nonprofit\Membership\MembershipRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Client\ClientFieldLimits;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Mail\Mailer;
use MyInvoice\Service\Mail\RecipientResolver;
use MyInvoice\Service\Nonprofit\Membership\MembershipAutoReminderService;
use MyInvoice\Service\Nonprofit\Membership\MembershipErasureService;
use MyInvoice\Service\Nonprofit\Membership\MembershipException;
use MyInvoice\Service\Nonprofit\Membership\MembershipListFilter;
use MyInvoice\Service\Nonprofit\Membership\MembershipReminderService;
use MyInvoice\Service\Qr\QrPaymentGenerator;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Kontakt a upomínky člena spolku: úprava e-mailu a telefonu z detailu člena (zapisuje se na kontakt)
 * a upomínky neuhrazených členských předpisů (náhled a odeslání). Jen z přihlášené relace.
 */
final class MembershipReminderAction
{
    use AccountingActionSupport;

    public function __construct(
        private readonly Connection $db,
        private readonly Mailer $mailer,
        private readonly RecipientResolver $recipients,
        private readonly QrPaymentGenerator $qr,
        private readonly ActivityLogger $activity,
        private readonly IpMatcher $ipMatcher,
    ) {}

    /**
     * E-mail a telefon člena se ukládají na jeho kontakt (clients). Právo zápisu kontaktů v adresáři
     * a čtení členské evidence; vymazaný člen kontakt nemá.
     */
    public function updateContact(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) return Json::sessionRequired($response, 'Úprava kontaktu člena vyžaduje přihlášenou relaci.');
        if (!$this->requirePermission($request, $response, 'clients', AccessLevel::WRITE, $error)) return $error;
        if (!$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $error)) return $error;
        $supplier = $this->currentSupplierId($request);
        $body = $request->getParsedBody();
        if (!is_array($body) || $body === [] || array_diff(array_keys($body), ['main_email', 'phone']) !== []) {
            return Json::error($response, 'nonprofit_membership_invalid', 'Kontakt člena přijímá jen e-mail a telefon.', 422);
        }
        $fields = [];
        foreach ($body as $field => $value) {
            if ($value !== null && !is_string($value)) return Json::error($response, 'nonprofit_membership_invalid', 'Kontakt člena přijímá jen e-mail a telefon.', 422);
            $fields[$field] = $value === null || trim($value) === '' ? null : trim($value);
        }
        $errors = [];
        if (isset($fields['main_email']) && (mb_strlen($fields['main_email']) > ClientFieldLimits::MAX_LENGTHS['main_email'] || filter_var($fields['main_email'], FILTER_VALIDATE_EMAIL) === false)) {
            $errors['main_email'][] = 'Hlavní email musí být platný';
        }
        if (isset($fields['phone']) && mb_strlen($fields['phone']) > ClientFieldLimits::MAX_LENGTHS['phone']) {
            $errors['phone'][] = 'Text je příliš dlouhý (nejvýše ' . ClientFieldLimits::MAX_LENGTHS['phone'] . ' znaků)';
        }
        if ($errors !== []) return Json::error($response, 'validation_failed', 'Validace selhala', 400, ['fields' => $errors]);
        $member = (new MembershipRepository($this->db))->member($supplier, (int) $args['id']);
        if ($member === null) return Json::error($response, 'nonprofit_membership_member_not_found', 'Člen nebyl nalezen v této organizaci.', 404);
        if (MembershipErasureService::isErasedMember($member)) {
            return Json::error($response, 'nonprofit_membership_member_erased', 'Vymazaný člen nemá kontaktní údaje.', 409);
        }
        $set = implode(',', array_map(static fn (string $field): string => "{$field}=?", array_keys($fields)));
        $this->db->pdo()->prepare("UPDATE clients SET {$set} WHERE supplier_id=? AND id=?")
            ->execute([...array_values($fields), $supplier, $member['client_id']]);
        $this->activity->log('client.updated', $this->userId($request), 'client', $member['client_id'],
            ['fields' => array_keys($fields), 'source' => 'nonprofit_member', 'member_id' => $member['id']],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), $supplier);
        $contact = (new MembershipRepository($this->db))->contactName($supplier, $member['client_id']);
        return Json::ok($response, ['member_id' => $member['id'], 'client_id' => $member['client_id'], 'main_email' => $contact['main_email'], 'phone' => $contact['phone']]);
    }

    /** Náhled upomínek: `member_ids` (detail, výběr) nebo `filters` seznamu (hromadně). Čtení členské evidence. */
    public function preview(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::error($response, 'token_endpoint_forbidden', 'API token má přístup pouze k veřejnému API (/api/v1). Tento endpoint je dostupný jen z webového rozhraní.', 403);
        }
        if (!$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $error)) return $error;
        return $this->run($response, function () use ($request): array {
            $body = $request->getParsedBody();
            if (!is_array($body) || array_diff(array_keys($body), ['member_ids', 'filters']) !== [] || (isset($body['member_ids']) === isset($body['filters']))) {
                throw new MembershipException('nonprofit_membership_reminder_invalid', 'Náhled upomínek přijímá buď výběr členů, nebo filtr seznamu.');
            }
            if (isset($body['filters']) && !is_array($body['filters'])) throw new MembershipException('nonprofit_membership_reminder_invalid', 'Neplatný filtr seznamu.');
            $filter = MembershipListFilter::parse(isset($body['filters']) ? array_intersect_key($body['filters'], array_flip(['search', 'year', 'title_key'])) : []);
            $memberIds = isset($body['member_ids']) ? (is_array($body['member_ids']) ? $body['member_ids'] : throw new MembershipException('nonprofit_membership_reminder_invalid', 'Neplatný výběr členů.')) : null;
            return $this->service()->preview($this->currentSupplierId($request), $memberIds, $filter);
        });
    }

    /** Odeslání upomínek vybraným členům. Stejné právo jako zápis členské evidence. */
    public function send(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) return Json::sessionRequired($response, 'Odeslání upomínek vyžaduje přihlášenou relaci.');
        if (!$this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $error)) return $error;
        return $this->run($response, function () use ($request): array {
            $body = $request->getParsedBody();
            if (!is_array($body) || array_keys($body) !== ['member_ids'] || !is_array($body['member_ids'])) {
                throw new MembershipException('nonprofit_membership_reminder_invalid', 'Odeslání upomínek vyžaduje výběr členů.');
            }
            $actor = $this->userId($request) ?? throw new MembershipException('nonprofit_membership_actor_required', 'Odeslání upomínek vyžaduje autora.', 403);
            // Každý člen = jedno odeslání e-mailu; 500 členů by výchozí limit 30 s nestihlo.
            @set_time_limit(600);
            return $this->service()->send($this->currentSupplierId($request), $body['member_ids'], $actor,
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'));
        });
    }

    /** Nastavení automatických upomínek firmy (čtení členské evidence). */
    public function settings(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) return Json::sessionRequired($response, 'Nastavení upomínek vyžaduje přihlášenou relaci.');
        if (!$this->requirePermission($request, $response, 'accounting', AccessLevel::READ, $error)) return $error;
        return $this->run($response, fn (): array => $this->autoService()->settings($this->currentSupplierId($request)));
    }

    /** Uložení nastavení automatických upomínek. Stejné právo jako ruční odeslání. */
    public function saveSettings(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::actsAsSession($request)) return Json::sessionRequired($response, 'Nastavení upomínek vyžaduje přihlášenou relaci.');
        if (!$this->requirePermission($request, $response, 'accounting.journal.post', AccessLevel::WRITE, $error)) return $error;
        return $this->run($response, function () use ($request): array {
            $actor = $this->userId($request) ?? throw new MembershipException('nonprofit_membership_actor_required', 'Uložení nastavení vyžaduje autora.', 403);
            return $this->autoService()->saveSettings($this->currentSupplierId($request), $request->getParsedBody(), $actor,
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'));
        });
    }

    private function autoService(): MembershipAutoReminderService
    {
        return new MembershipAutoReminderService($this->db, $this->service(), $this->activity);
    }

    private function run(Response $response, callable $work): Response
    {
        try {
            return Json::ok($response, $work());
        } catch (MembershipException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus, $e->details);
        }
    }

    private function service(): MembershipReminderService
    {
        return new MembershipReminderService($this->db, $this->mailer, $this->recipients, $this->qr, $this->activity);
    }
}
