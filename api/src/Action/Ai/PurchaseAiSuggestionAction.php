<?php

declare(strict_types=1);

namespace MyInvoice\Action\Ai;

use MyInvoice\Http\Json;
use MyInvoice\Middleware\SupplierScopeMiddleware;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Ai\AiProviderHttpClient;
use MyInvoice\Service\Ai\AiSuggestionService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * „Zeptat se AI na kontaci" u přijaté faktury — protějšek {@see BankAiSuggestionAction}
 * pro doklady.
 *
 *   POST /api/purchase-invoices/{id}/ai-suggest   { query }
 *   GET  /api/purchase-ai-suggestion-availability
 *
 * Klasifikace přijatých faktur běžela dosud jen na pozadí přes frontu: účetní stojící
 * nad konkrétním dokladem se nemohla zeptat a doplnit souvislost, kterou z faktury není
 * vidět („nájem serverovny", „školení, ne cestovné"). Právě tahle souvislost přitom
 * rozhoduje o nákladovém účtu.
 *
 * Vrací se JEN nákladový účet (MD). Protistrana je u přijaté faktury dána závazkem
 * vůči dodavateli, ne odhadem modelu — nechat AI určovat i tu by znamenalo pustit ji
 * k rozhodnutí, které z dokladu jednoznačně plyne.
 */
final class PurchaseAiSuggestionAction
{
    /** Důvody, proč automatický návrh (bez dotazu) nevznikl a editor nemá co hlásit. */
    private const AUTO_QUIET = [
        'ai_disabled', 'dpa_not_confirmed', 'residency_conflict', 'source_muted', 'daily_limit',
        'previously_rejected', 'low_confidence', 'not_draft', 'items_decided', 'vendor_history',
    ];

    public function __construct(
        private readonly AiSuggestionService $service,
        private readonly AiProviderHttpClient $provider,
    ) {}

    public function availability(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::allows($request, 'accounting', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Nemáte oprávnění účtovat.', 403);
        }
        $supplierId = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);

        return Json::ok($response, [
            'available' => $this->service->scopeEnabled($supplierId, 'purchase_invoices')
                && $this->provider->isClassificationAvailable($supplierId),
        ]);
    }

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'accounting', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Nemáte oprávnění účtovat.', 403);
        }
        $query = trim((string) (((array) ($request->getParsedBody() ?? []))['query'] ?? ''));
        if ($query !== '' && (mb_strlen($query) < 3 || mb_strlen($query) > 500)) {
            return Json::error($response, 'validation_failed', 'Dotaz musí mít 3 až 500 znaků.', 422);
        }

        $supplierId = (int) $request->getAttribute(SupplierScopeMiddleware::ATTR_CURRENT_ID, 0);
        // Bez dotazu jde o návrh pro editor konceptu: čekající návrh, jinak deterministika,
        // KNN a teprve potom model. Když návrh není potřeba nebo není k dispozici, není to
        // chyba editoru, odpověď nese jen důvod.
        $result = $this->service->suggestPurchaseNow($supplierId, (int) $args['id'], $query === '' ? null : $query);
        if (($result['ok'] ?? false) !== true) {
            $error = (string) ($result['error'] ?? 'ai_unavailable');
            [$code, $detail] = array_pad(explode(':', $error, 2), 2, '');
            if ($query === '' && in_array($code, self::AUTO_QUIET, true)) {
                return Json::ok($response, ['suggestion_id' => null, 'reason' => $code]);
            }
            $status = match (true) {
                $code === 'not_found' => 404,
                in_array($code, ['invalid_accounts', 'low_confidence'], true) => 422,
                in_array($code, ['ai_disabled', 'dpa_not_confirmed', 'source_muted', 'residency_conflict', 'daily_limit',
                    'stale_document', 'not_draft', 'previously_rejected'], true) => 409,
                default => 502,
            };
            $message = match ($code) {
                'invalid_accounts' => 'AI navrhlo účet, který v účtové osnově nelze použít.',
                'low_confidence' => 'AI si návrhem není dost jisté.',
                default => 'AI návrh teď není dostupný.',
            };

            return Json::error($response, $code, $message, $status, $detail !== '' ? ['detail' => $detail] : []);
        }

        $item = (array) ($result['suggestion'] ?? []);
        $payload = is_array($item['payload'] ?? null) ? $item['payload'] : [];

        return Json::ok($response, [
            'suggestion_id'      => (int) ($item['id'] ?? 0),
            'debit_account_code' => (string) ($payload['debit_account_code'] ?? ''),
            'reasoning'          => (string) ($item['reasoning'] ?? ''),
            'confidence'         => (float) ($item['confidence'] ?? 0),
            'raw_confidence'     => isset($item['raw_confidence']) ? (float) $item['raw_confidence'] : null,
            'confidence_band'    => $item['confidence_band'] ?? null,
            'source'             => (string) ($item['source'] ?? ''),
        ]);
    }
}
