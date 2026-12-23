<?php

declare(strict_types=1);

namespace MyInvoice\Action\Bank;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Accounting\PostingException;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\PurchaseInvoice\PurchasePaidStatusRestore;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Ruční zadání původní částky pohybu v cizí měně (PUT /api/bank-transactions/{id}/original-amount).
 *
 * Karta z korunového účtu za dolarovou službu: kolik dolarů odešlo, uvádí banka jen
 * někde a jen někdy (API, text výpisu). Když ji import nerozpozná, doplní ji účetní
 * z výpisu ručně. Částka určuje, kolik z cizoměnového dokladu platba uhradila
 * ({@see \MyInvoice\Support\Sql\PurchaseSettledExpr::bankAmountSql()}), a zaúčtování
 * korunové platby po částech ({@see BankPostingService}); bez ní se koruny jen přepočtou
 * kurzem dokladu.
 *
 * Spárovaný pohyb po změně znovu zpracuje stejný engine jako import: čekající nebo
 * zablokovaný návrh se zaúčtuje, živý zápis se přepíše. Doklad, který tím zcela
 * uhradil, se označí jako uhrazený ({@see PurchasePaidStatusRestore}).
 */
final class BankTransactionOriginalAmountAction
{
    public function __construct(
        private readonly Connection $db,
        private readonly BankPostingService $posting,
        private readonly PurchasePaidStatusRestore $paidStatus,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly JournalEntryRepository $journal,
    ) {}

    public function __invoke(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'bank.match', AccessLevel::WRITE) || RequestAuthorization::isClientType($request)) {
            return Json::error($response, 'forbidden', 'Chybí oprávnění pro úpravu bankovních pohybů.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $txId = (int) ($args['id'] ?? 0);
        $body = (array) ($request->getParsedBody() ?? []);
        if (array_diff(array_keys($body), ['amount', 'currency']) !== []) {
            return Json::error($response, 'validation_error', 'Původní částku zadejte v polích amount a currency.', 422);
        }

        $currency = strtoupper(trim((string) ($body['currency'] ?? '')));
        $rawAmount = $body['amount'] ?? null;
        $clear = $currency === '' && ($rawAmount === null || $rawAmount === '');
        $amount = null;
        if (!$clear) {
            if (preg_match('/^[A-Z]{3}$/D', $currency) !== 1) {
                return Json::error($response, 'validation_error', 'Zadejte třípísmenný kód měny (např. USD).', 422);
            }
            $amount = self::amount($rawAmount);
            if ($amount === null) {
                return Json::error($response, 'validation_error', 'Částka musí být kladné číslo s nejvýše dvěma desetinnými místy.', 422);
            }
        }

        $pdo = $this->db->pdo();
        $purchaseIds = [];
        $own = !$pdo->inTransaction();
        if ($own) {
            $pdo->beginTransaction();
        }
        try {
            $tx = $this->posting->lockTransaction($supplierId, $txId);
            if ($tx === null) {
                if ($own) {
                    $pdo->rollBack();
                }
                return Json::error($response, 'not_found', 'Transakce nenalezena.', 404);
            }
            if (RequestAuthorization::isRestrictedBearer($request)
                && ($tx['matched_invoice_id'] !== null || !empty($tx['has_explicit_allocation'])
                    || $this->journal->findActiveBySourceForUpdate($supplierId, 'bank', $txId) !== null)
            ) {
                if ($own) {
                    $pdo->rollBack();
                }
                return Json::error($response, 'token_write_forbidden', 'Úprava spárovaného nebo zaúčtovaného pohybu může změnit účetní zápis. Použijte aplikaci nebo token s plným zápisem.', 403);
            }
            $accountCurrency = strtoupper((string) ($tx['currency'] ?: ($tx['statement_currency'] ?? 'CZK')));
            if (!$clear && $currency === $accountCurrency) {
                if ($own) {
                    $pdo->rollBack();
                }
                return Json::error($response, 'validation_error', 'Měna se shoduje s měnou účtu, původní částku v cizí měně netřeba zadávat.', 422);
            }
            $signed = $amount === null ? null : ((float) $tx['amount'] < 0 ? -$amount : $amount);
            $purchaseIds = $this->purchaseInvoiceIds($supplierId, $txId);
            if ($purchaseIds !== [] && $accountCurrency !== 'CZK' && (float) $tx['amount'] < 0
                && ($tx['original_currency'] === 'CZK' || $currency === 'CZK')
                && ($tx['original_currency'] !== $currency || (float) $tx['original_amount'] !== $signed)
                && $this->journal->findActiveBySourceForUpdate($supplierId, 'bank', $txId) !== null
            ) {
                if ($own) {
                    $pdo->rollBack();
                }
                return Json::error($response, 'already_posted', 'Změna původní částky by změnila krytí dokladu. Nejdříve zkontrolujte a stornujte zaúčtování pohybu.', 409);
            }
            $pdo->prepare('UPDATE bank_transactions SET original_amount = ?, original_currency = ? WHERE id = ?')
                ->execute([$signed, $clear ? null : $currency, $txId]);
            $this->logger->log('bank.tx_original_amount', $this->userId($request), 'bank_transaction', $txId, [
                'previous_amount' => $tx['original_amount'] !== null ? (float) $tx['original_amount'] : null,
                'previous_currency' => $tx['original_currency'],
                'amount' => $signed,
                'currency' => $clear ? null : $currency,
            ], $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), $supplierId);

            if ($purchaseIds !== []) {
                $this->paidStatus->afterRefundRemoved($supplierId, $purchaseIds);
            }
            if ($own) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $posting = null;
        if ($purchaseIds !== [] || $tx['matched_invoice_id'] !== null) {
            try {
                $posting = $this->posting->handleTransaction($txId, $this->userId($request));
            } catch (PostingException $e) {
                $posting = ['action' => 'skipped', 'reason' => $e->errorCode, 'message' => $e->getMessage()];
            }
        }

        return Json::ok($response, [
            'original_amount' => $signed,
            'original_currency' => $clear ? null : $currency,
            'posting' => $posting,
        ]);
    }

    /** @return list<int> */
    private function purchaseInvoiceIds(int $supplierId, int $txId): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT DISTINCT purchase_invoice_id FROM payment_matches
              WHERE supplier_id = ? AND bank_transaction_id = ? AND purchase_invoice_id IS NOT NULL'
        );
        $stmt->execute([$supplierId, $txId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    private static function amount(mixed $raw): ?float
    {
        if (is_int($raw) || is_float($raw)) {
            $raw = number_format((float) $raw, 2, '.', '');
        }
        if (!is_string($raw)) {
            return null;
        }
        $raw = str_replace([' ', "\u{00A0}", ','], ['', '', '.'], trim($raw));
        if (preg_match('/^\d{1,11}(?:\.\d{1,2})?$/D', $raw) !== 1) {
            return null;
        }
        $value = round((float) $raw, 2);
        return $value >= 0.01 ? $value : null;
    }

    private function userId(Request $request): ?int
    {
        $id = (int) (((array) $request->getAttribute(AuthMiddleware::ATTR_USER, []))['id'] ?? 0);
        return $id > 0 ? $id : null;
    }
}
