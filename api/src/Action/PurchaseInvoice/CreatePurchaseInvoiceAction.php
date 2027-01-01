<?php

declare(strict_types=1);

namespace MyInvoice\Action\PurchaseInvoice;

use MyInvoice\Service\NumberSeries\NumberSeriesException;
use MyInvoice\Service\NumberSeries\NumberSeriesSelection;
use MyInvoice\Infrastructure\Database\DbErrorLogger;
use MyInvoice\Action\Invoice\HandlesVarsymbolDuplicate;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Http\GuardsDocumentLock;
use MyInvoice\Http\IsoDate;
use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Http\TenantReferenceGuard;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Repository\PurchaseInvoiceSubmissionRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Document\DocumentClone;
use MyInvoice\Service\Ares\CrpDphClient;
use MyInvoice\Service\Currency\CnbRateDeviationChecker;
use MyInvoice\Service\Invoice\PurchaseInvoiceCalculator;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDeduction;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceDraw;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinkException;
use MyInvoice\Service\PurchaseInvoice\PurchaseAdvanceLinks;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionCompletionService;
use MyInvoice\Service\PurchaseInvoice\PurchaseInvoiceSubmissionException;
use MyInvoice\Service\PurchaseInvoice\VendorNumberDuplicates;
use MyInvoice\Service\Validation\PurchaseInvoiceValidation;
use MyInvoice\Support\AdvanceTaxDocumentText;
use MyInvoice\Support\ExchangeRateDate;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * POST /api/purchase-invoices
 *
 * Vytvoří draft přijaté faktury + insertne items + přepočte sumy.
 * Vendor musí existovat a patřit aktuálnímu tenantovi.
 */
final class CreatePurchaseInvoiceAction
{
    use HandlesVarsymbolDuplicate;
    use GuardsDocumentLock;

    public function __construct(
        private readonly PurchaseInvoiceRepository $repo,
        private readonly ClientRepository $clients,
        private readonly PurchaseInvoiceCalculator $calc,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        private readonly DocumentLockService $locks,
        private readonly CrpDphClient $crpdph,
        private readonly Connection $db,
        private readonly CnbRateDeviationChecker $rateChecker,
        private readonly TenantReferenceGuard $tenantRefs,
        private readonly PurchaseInvoiceSubmissionRepository $submissions,
        private readonly PurchaseInvoiceSubmissionCompletionService $submissionCompletion,
        private readonly NumberSeriesSelection $numberSeries,
        private readonly TransitionPurchaseInvoiceStatusAction $transition,
    ) {}

    public function __invoke(Request $request, Response $response): Response
    {
        $supplierId = SupplierGuard::currentId($request);
        if ($supplierId === 0) {
            return Json::error($response, 'no_supplier', 'Chybí supplier kontext.', 400);
        }

        $body = (array) ($request->getParsedBody() ?? []);
        unset($body['effective_cost_date']);
        try {
            $sourceId = DocumentClone::sourceId($body);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        }
        if ($sourceId !== null) {
            if (!RequestAuthorization::allows($request, 'purchase_invoices.create', AccessLevel::WRITE)
                || !RequestAuthorization::allows($request, 'purchase_invoices', AccessLevel::READ)) {
                return Json::error($response, 'forbidden', 'Pro tuto akci nemáte oprávnění.', 403);
            }
            if ($this->repo->find($sourceId, $supplierId) === null) {
                return Json::error($response, 'not_found', 'Přijatá faktura nenalezena.', 404);
            }
            $body['status'] = 'draft';
            foreach (['submission_id', 'parent_purchase_invoice_id', 'advance_purchase_invoice_id', 'advance_purchase_invoice_ids',
                'advance_paid_amount', 'advance_overpayment', 'paid_amount_invoice_ccy', 'paid_amount_payment_ccy',
                'payment_currency_id', 'payment_exchange_rate', 'exchange_diff_base', 'receive_with_payment', 'vendor_snapshot'] as $field) {
                unset($body[$field]);
            }
        }
        if (IsoDate::isBlank($body['received_at'] ?? null)) {
            unset($body['received_at'], $body['received_at_source']);
        }
        // Doklad vzniká vždy jako koncept. `status: received` z těla se provede až po
        // založení stejným přechodem jako tlačítko Přijmout ({@see TransitionPurchaseInvoiceStatusAction}):
        // schvalování, interní číslo, automatické zaúčtování i pokladní doklad. Dřív se
        // stav zapsal rovnou a přechod se obešel. Strukturované importy volají repozitář přímo.
        $requestedStatus = isset($body['status']) && $body['status'] !== '' ? (string) $body['status'] : null;
        unset($body['status']);
        if ($requestedStatus !== null && !in_array($requestedStatus, ['draft', 'received'], true)) {
            return Json::error($response, 'validation_failed',
                'Doklad jde založit jen jako koncept (`draft`) nebo přijatý (`received`); zaúčtování, úhrada a storno jsou samostatné přechody.',
                400, ['fields' => ['status' => 'Povolené hodnoty: draft, received.']]);
        }
        $submissionId = max(0, (int) ($body['submission_id'] ?? 0));
        if ($submissionId > 0) {
            if (RequestAuthorization::isClientType($request)
                || !RequestAuthorization::allows($request, 'documents.inbox', AccessLevel::WRITE)) {
                return Json::error(
                    $response,
                    'forbidden',
                    'Podání může na přijatou fakturu převést pouze účetní.',
                    403,
                );
            }
            $submission = $this->submissions->find($submissionId, $supplierId);
            if ($submission === null) {
                return Json::error($response, 'submission_not_found', 'Příchozí podání nebylo nalezeno.', 404);
            }
            if ((string) $submission['status'] !== 'submitted') {
                return Json::error($response, 'invalid_submission_status', 'Podání už nelze ručně zpracovat.', 409);
            }
        }

        // Bez `currency_id` dřív spadl INSERT na cizím klíči (500). Stejně jako vydaná faktura
        // se doplní výchozí měna partnera, jinak firmy; firma bez měny dostane validační chybu.
        if (!array_key_exists('currency_id', $body) || $body['currency_id'] === null || $body['currency_id'] === '') {
            $defaultCurrencyId = $this->repo->defaultCurrencyId($supplierId, (int) ($body['vendor_id'] ?? 0));
            if ($defaultCurrencyId <= 0) {
                return Json::error($response, 'validation_failed', 'Validace selhala', 400,
                    ['fields' => ['currency_id' => ['Měna dokladu je povinná, firma nemá výchozí měnu.']]]);
            }
            $body['currency_id'] = $defaultCurrencyId;
        }

        $errors = PurchaseInvoiceValidation::invoice($body, $this->repo->vatRateMap());
        if (!empty($errors)) {
            return Json::error($response, 'validation_failed', 'Validace selhala', 400, ['fields' => $errors]);
        }

        // BOLA guard (security report 2026-08, R2 #5 / sweep F5) — vendor_id se váže hned
        // níž vlastní kontrolou (potřebuje i řádek klienta kvůli markAsVendor/DIČ), zbylé
        // tři FK z těla se dosud zapisovaly nevázané. PurchaseInvoiceValidation kontroluje
        // jen `> 0`.
        $badRefs = $this->tenantRefs->violations(
            $supplierId,
            $body,
            ['expense_category_id', 'currency_id', 'payment_currency_id', 'cash_register_id', 'project_id'],
        );
        if ($badRefs !== []) {
            return Json::error($response, 'invalid_reference', TenantReferenceGuard::message($badRefs), 400);
        }

        // Vendor musí existovat a patřit tenantovi (anti-cross-tenant injection)
        $vendor = $this->clients->find((int) $body['vendor_id']);
        if (!SupplierGuard::owns($request, $vendor)) {
            return Json::error($response, 'vendor_not_found', 'Dodavatel neexistuje.', 400);
        }


        // Dodavatel neplátce DPH → odpočet nelze uplatnit. Když volající vat_deduction
        // explicitně neposlal, vynutíme 'none' (bezpečný default); když zvolil jinak,
        // respektujeme to (vědomý override v editoru), ale níže přidáme varování.
        // Plátcovství bereme ze snapshotu k datu plnění (`vendor_is_vat_payer` z těla, migrace
        // 0133) — ne z živého flagu klienta, aby historická faktura zůstala daňově správně
        // i když dodavatel dnes plátce už není. Fallback na živý flag jen když snapshot chybí.
        $vendorIsPayer = array_key_exists('vendor_is_vat_payer', $body)
            ? (bool) $body['vendor_is_vat_payer']
            : (isset($vendor['is_vat_payer']) ? (bool) $vendor['is_vat_payer'] : true);
        $vendorNonPayer = !$vendorIsPayer;
        if (!array_key_exists('vat_deduction', $body)) {
            $body['vat_deduction'] = PurchaseInvoiceValidation::defaultVatDeduction($vendorIsPayer, $body);
        }

        // Nespolehlivý plátce (CRPDPH, §109 ZDPH ručení za DPH) — audit 2026-07,
        // nález "Nespolehlivý plátce a zveřejněný účet se kontroluje až v platebním
        // příkazu, ne při pořízení FP". Dosud kontrolováno jen ve flow platebních
        // příkazů (PaymentOrderService); doplněno i sem, ať to uvidí i firmy platící
        // mimo modul příkazů. CrpDphClient má 24h cache a je fail-safe (síťová chyba
        // / nenakonfigurovaný endpoint → tiché 'error', žádná výjimka, uložení neblokuje).
        $vendorUnreliablePayer = false;
        $vendorDicDigits = preg_replace('/\D/', '', (string) ($vendor['dic'] ?? '')) ?? '';
        if (preg_match('/^\d{8,10}$/', $vendorDicDigits) === 1) {
            $crpResult = $this->crpdph->lookup($vendorDicDigits);
            $vendorUnreliablePayer = ($crpResult['unreliable'] ?? null) === true;
        }

        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);

        // H1: datum nového dokladu nesmí spadat do uzavřeného období (client 403, účetní 409).
        $refDate = DocumentLockService::purchaseRefDate($body);
        if ($refDate !== null) {
            $lock = $this->locks->forDate($supplierId, $refDate);
            if ($deny = $this->denyIfLocked($request, $response, $lock, 'purchase_invoice', null)) {
                return $deny;
            }
        }

        // Klasifikaci DPH tady ZÁMĚRNĚ nedoplňujeme. Rozhoduje jediný country-aware SSOT
        // {@see PurchaseInvoiceRepository::defaultClassificationCode()} při ukládání řádků,
        // který zná zemi dodavatele, plátcovství tenanta i povahu plnění; hlavičku z řádků
        // převezme syncHeaderClassificationFromItems() po uložení. Dřív tu předsazený
        // VatClassificationDefaulter kód dosadil dřív, než se SSOT vůbec dostal ke slovu.

        // C6 (§ 73/1/a): ruční zadání data přijetí ve formuláři je vědomý úkon účetní
        // (i default dnešek z UI), ne slepý otisk importu → 'manual'. VatLedgerService pak
        // smí uplatnit odpočet dle skutečného držení dokladu. Importy zůstávají 'import'.
        // NEPRÁZDNÁ hodnota (issue #9): `received_at: null/""` znamená „nevím, kdy dorazil",
        // ne vědomé zadání — repo takový doklad stejně dopadne datem vystavení, takže by
        // příznak 'manual' jen předstíral informaci, kterou nikdo nezadal.
        if (isset($body['received_at'])) {
            $body['received_at_source'] = 'manual';
        }

        // Forma úhrady (migrace 1128): přišla-li z formuláře, je to vědomá volba účetní →
        // zdroj vždy 'manual', nikdy ne to, co poslal klient. Bez toho by šlo přes API
        // podstrčit slabý zdroj a nechat si hodnotu přepsat AI extrakcí.
        if (array_key_exists('payment_method', $body)) {
            $body['payment_method_source'] = 'manual';
        }

        // Vazba dobropisu na opravovanou fakturu (migrace 1096) — validace tenanta/druhu/self.
        if (array_key_exists('parent_purchase_invoice_id', $body)) {
            $body['parent_purchase_invoice_id'] = self::sanitizeParentLink(
                $this->db, $body['parent_purchase_invoice_id'] ?? null,
                (string) ($body['document_kind'] ?? 'invoice'), $supplierId, 0,
                (int) ($body['vendor_id'] ?? 0),
            );
        }

        // Řada z číselníku: volba z hlavičky, jinak výchozí řada uživatele. Doklad
        // založený rovnou jako přijatý dostane číslo už v createDraft().
        try {
            $series = $this->numberSeries->fromBody($supplierId, $body, 'purchase');
        } catch (NumberSeriesException $e) {
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        }
        $body['number_series_id'] = $series === false
            ? $this->numberSeries->userDefaultFor($supplierId, 'purchase', 0, $userId)
            : $series;

        $pdo = $this->db->pdo();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) $pdo->beginTransaction();
        try {
            if ($submissionId > 0 && !$this->submissions->claimForManual($submissionId, $supplierId)) {
                throw new PurchaseInvoiceSubmissionException(
                    'submission_state_changed',
                    'Stav podání se mezitím změnil.',
                    409,
                );
            }
            if (VendorNumberDuplicates::allowed($body) && !empty($body['issue_date'])) {
                $body['vendor_number_seq'] = VendorNumberDuplicates::nextSeq(
                    $pdo,
                    $supplierId,
                    (int) $vendor['id'],
                    (string) ($body['vendor_invoice_number'] ?? ''),
                    (string) $body['issue_date'],
                );
            } else {
                unset($body['vendor_number_seq']);
            }
            // Obě kolize níž (interní číslo, doklad dodavatele) končí jako 409 —
            // uživatelská situace, ne chyba serveru. V logu proto nemají svítit
            // jako ERROR; jiný index ani cizí klíč se tím neztiší.
            $id = DbErrorLogger::expectingDuplicates(
                ['uq_pi_vendor_invoice', 'uq_pi_supplier_varsymbol'],
                fn (): int => $this->repo->createDraft($body, $userId, $supplierId),
            );
            // ZÁMĚRNĚ bezpodmínečně, na rozdíl od PUT ({@see \MyInvoice\Service\Invoice\DocumentItemsPayload}):
            // založení nemá co smazat a vzniká `draft`, kde je doklad bez řádků pracovní
            // stav — týž výklad, jaký import používá pro přijaté faktury. Ostatně u přijaté
            // faktury se hlavička často pořizuje z PDF dřív než řádky.
            $this->repo->replaceItems($id, (array) ($body['items'] ?? []));
            // Volba „uhradit hotově z pokladny" (migrace 1327). Na draftu se jen ULOŽÍ —
            // koncept ještě není závazek, pokladní doklad z něj vyrobí až přechod na
            // 'received' ({@see TransitionPurchaseInvoiceStatusAction}).
            if (array_key_exists('cash_register_id', $body)) {
                $this->repo->setCashRegisterId(
                    $id,
                    $supplierId,
                    ($body['cash_register_id'] ?? null) !== null ? (int) $body['cash_register_id'] : null,
                );
            }
            if (array_key_exists('vat_overrides', $body)) {
                $this->repo->setVatOverrides($id, $supplierId, is_array($body['vat_overrides']) ? $body['vat_overrides'] : null);
            }
            $this->calc->recompute($id);
            // Hlavičková klasifikace se přebírá z řádků (SSOT je defaultClassificationCode()).
            // Až PO recompute — volba dominantního kódu váží podle total_with_vat, které
            // kalkulátor dopočítává.
            $this->repo->syncHeaderClassificationFromItems($id, $supplierId);
            // Vyúčtování s přeplatkem: příznak musí platit dřív, než kontrola odpočtů záloh
            // ({@see PurchaseAdvanceLinks::sync()}) posoudí odpočty nad částku faktury.
            if (array_key_exists('advance_overpayment', $body)) {
                $this->repo->setAdvanceOverpayment($id, $supplierId, filter_var($body['advance_overpayment'], FILTER_VALIDATE_BOOLEAN));
            }
            // Záloha vybraná už v editoru nového dokladu: vazba vzniká v téže transakci,
            // aby přijetí dokladu níž zaúčtovalo konečnou fakturu i s vyúčtováním zálohy.
            // Víc záloh (`advance_purchase_invoice_ids`): první jde do hlavičky, další se přidají
            // a faktura přejde na vazbu řádky čerpání ({@see PurchaseAdvanceLinks}).
            $advancesToLink = self::advanceIdsFromBody($body);
            $links = new PurchaseAdvanceLinks($this->db);
            try {
                $draws = new PurchaseAdvanceDraw($this->db);
                foreach ($advancesToLink as $i => $advanceToLink) {
                    // Zálohu vyúčtovávanou i jinou fakturou čerpá tahle ze zbytku řádkem čerpání.
                    if ($i === 0 && !$draws->isShared($supplierId, $advanceToLink, $id)) {
                        $this->repo->linkAdvance($id, $advanceToLink, $supplierId);
                    } else {
                        $links->append($supplierId, $id, $advanceToLink, $userId > 0 ? $userId : null);
                    }
                }
            } catch (PurchaseAdvanceLinkException $e) {
                throw new PurchaseInvoiceSubmissionException($e->errorCode, $e->getMessage(), $e->status);
            } catch (\RuntimeException $e) {
                throw new PurchaseInvoiceSubmissionException('link_failed', $e->getMessage(), 409);
            }
            (new PurchaseAdvanceDeduction($this->db))->clearHeaderAdvanceWhenDeducted($supplierId, $id);
            try {
                $links->sync($supplierId, $id);
            } catch (PurchaseAdvanceLinkException $e) {
                throw new PurchaseInvoiceSubmissionException($e->errorCode, $e->getMessage(), $e->status);
            }
            // Zaokrouhlení dokladu jako v PUT ({@see UpdatePurchaseInvoiceAction}), až po přepočtu.
            if (array_key_exists('rounding', $body) && is_numeric($body['rounding'])) {
                $this->repo->setRounding($id, $supplierId, (float) $body['rounding']);
            }
            $this->repo->replaceVatAllocations(
                $id,
                $supplierId,
                is_array($body['vat_allocations'] ?? null) ? $body['vat_allocations'] : [],
            );
            if ($submissionId > 0) {
                $this->submissionCompletion->complete(
                    $submissionId,
                    $supplierId,
                    $id,
                    $userId,
                    'manual',
                );
            }
            $this->clients->markAsVendor((int) $vendor['id'], $supplierId);
            if ($sourceId !== null) {
                $this->logger->log('purchase_invoice.cloned', $userId, 'purchase_invoice', $id, ['source_id' => $sourceId],
                    $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'), $supplierId);
            }
            if ($ownTransaction) $pdo->commit();
        } catch (PurchaseInvoiceSubmissionException $e) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            return Json::error($response, $e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (\InvalidArgumentException $e) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            $code = str_contains($e->getMessage(), 'alokac') ? 'invalid_vat_allocations' : 'integrity_violation';
            return Json::error($response, $code, $e->getMessage(), 400);
        } catch (\PDOException $e) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            // Ruční interní číslo koliduje s existujícím (uq_pi_supplier_varsymbol) → 409.
            if ($dupMsg = self::varsymbolDuplicateMessage($e, $body['varsymbol'] ?? null)) {
                return Json::error($response, 'varsymbol_duplicate', $dupMsg, 409);
            }
            // Přesný duplikát PF: stejný dodavatel + číslo dokladu + datum (uq_pi_vendor_invoice) → 409.
            if ($dupMsg = self::vendorInvoiceDuplicateMessage($e, $body['vendor_invoice_number'] ?? null)) {
                // Shoda jen se stornovaným dokladem: hláška to řekne a nabídne vrácení ze storna.
                $dup = VendorNumberDuplicates::describe(VendorNumberDuplicates::existing(
                    $this->db->pdo(), $supplierId, (int) $vendor['id'],
                    (string) ($body['vendor_invoice_number'] ?? ''), (string) ($body['issue_date'] ?? ''),
                ), $body['vendor_invoice_number'] ?? null);
                return Json::error($response, 'vendor_invoice_duplicate', $dup['message'] ?? $dupMsg, 409,
                    ['can_confirm' => true] + $dup['details']);
            }
            throw $e;
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $ip = $this->ipMatcher->clientIpFromRequest($request->getServerParams());
        $this->logger->log('purchase_invoice.created', $userId, 'purchase_invoice', $id, [
            'vendor_id'    => $body['vendor_id'],
            'document_kind' => $body['document_kind'] ?? 'invoice',
            'submission_id' => $submissionId > 0 ? $submissionId : null,
        ], $ip, $request->getHeaderLine('User-Agent'));
        if ($submissionId > 0) {
            $this->logger->log(
                'purchase_invoice_submission.processed',
                $userId,
                'purchase_invoice_submission',
                $submissionId,
                ['purchase_invoice_id' => $id, 'source' => 'manual'],
                $ip,
                $request->getHeaderLine('User-Agent'),
                $supplierId,
            );
        }
        $preview = $request->getAttribute(\MyInvoice\Action\Accounting\DraftPostingPreviewAction::ATTR) === true;
        // AI návrh se nepočítá ve frontě: doklad se zpravidla přijme dřív, než by job doběhl.
        // Editor konceptu si návrh vyžádá synchronně (POST /ai/purchase-invoices/{id}/suggest).

        $transition = null;
        if ($requestedStatus === 'received' && !$preview) {
            $transition = $this->receiveCreated($request, $id);
        }

        if (!$preview) {
            $this->repo->refreshPaymentRegistryCheck($id, $supplierId);
        }
        $invoice = $this->repo->find($id, $supplierId);
        if ($transition !== null && is_array($invoice)) {
            $invoice['status_transition'] = $transition['status_transition'];
            foreach (['posting', '_cash_settlement'] as $key) {
                if (isset($transition[$key])) {
                    $invoice[$key] = $transition[$key];
                }
            }
        }
        // Non-blocking varování (např. dobropis s kladným součtem — viz issue #35).
        $warnings = PurchaseInvoiceValidation::warnings($invoice ?? []);
        // Neplátce + přesto uplatněn odpočet → upozorni (uživatel vědomě přepsal).
        // VÝJIMKA reverse charge (zahraniční služba/zboží): dodavatel je z pohledu české
        // DPH neplátce ZE SVÉ PODSTATY (nefakturuje českou DPH), ale příjemce si daň
        // samovyměří a smí ji odečíst (§ 72/73) — varování by tu bylo false positive.
        if ($vendorNonPayer && !PurchaseInvoiceValidation::isReverseCharge($invoice) && ($invoice['vat_deduction'] ?? 'full') !== 'none') {
            $warnings[] = 'vendor_non_payer_deduction';
        }
        if ($vendorUnreliablePayer) {
            $warnings[] = 'vendor_unreliable_payer';
        }
        // Tentýž doklad dodavatele už může být v evidenci s jiným datem vystavení — unikátní
        // index ho nechytí, editor proto jen upozorní a nabídne proklik na existující doklad.
        $likelyDuplicates = VendorNumberDuplicates::likelyForInvoice($this->db->pdo(), $id, $supplierId);
        if ($likelyDuplicates !== []) {
            $warnings[] = 'vendor_invoice_likely_duplicate';
            $invoice['_warning_meta']['vendor_invoice_likely_duplicate'] = ['matches' => $likelyDuplicates];
        }
        // Finální faktura na zálohu s DDKP bez odpočtu zálohy → dvojí odpočet DPH (viz helper).
        if (is_array($invoice) && self::finalRisksDoubleVatDeduction($this->db, $invoice, $supplierId)) {
            $warnings[] = 'advance_has_tax_document';
        }
        // Účtenka, která vypadá jako doklad k přijaté záloze → nejspíš má být DDKP/záloha.
        if (is_array($invoice)
            && self::receiptLooksLikePrepayment($this->db, $invoice['id'] ?? null, (string) ($invoice['document_kind'] ?? ''))) {
            $warnings[] = 'receipt_looks_like_prepayment';
        }
        // §C/K4: účetní kurz na dokladu odchýlen od denního ČNB kurzu k rozhodnému dni.
        // NEBLOKUJE (§24/7 pevný kurz je legitimní); §73/6 se netýká — kontroluje se JEN
        // účetní přepočet z hlavičky, korunová částka DPH z dokladu zůstává nedotčená.
        // Rozhodný den ze SSOT (ExchangeRateDate), ne `effective_cost_date` — to je
        // GREATEST(DUZP, vystavení) pro uznání nákladu (migrace 1010) a u dokladu s DUZP
        // dřív než vystavení by se ČNB ptalo na jiný den → falešná odchylka.
        if (is_array($invoice)) {
            $dev = $this->rateChecker->deviationWarning(
                $supplierId,
                (string) ($invoice['currency'] ?? ''),
                ExchangeRateDate::forPurchase($invoice),
                ($invoice['exchange_rate'] ?? null) !== null ? (float) $invoice['exchange_rate'] : null,
            );
            if ($dev !== null) {
                $warnings[] = 'exchange_rate_cnb_deviation';
                $invoice['_warning_meta']['exchange_rate_cnb_deviation'] = $dev;
            }
        }
        if (!empty($warnings)) {
            $invoice['_warnings'] = $warnings;
        }
        return Json::ok($response, $invoice, 201);
    }

    /**
     * Přijetí právě založeného konceptu tou samou akcí, jakou volá tlačítko Přijmout.
     * Koncept je v tu chvíli úplný a uložený; když přechod neprojde (schválení, kolize
     * čísla, zámek), zůstane konceptem a odpověď to řekne v `status_transition`.
     *
     * @return array{status_transition: array<string,mixed>, posting?: mixed, _cash_settlement?: mixed}
     */
    private function receiveCreated(Request $request, int $id): array
    {
        $response = ($this->transition)(
            $request->withParsedBody(['target' => 'received'])->withQueryParams([]),
            new \Slim\Psr7\Response(),
            ['id' => (string) $id],
        );
        $response->getBody()->rewind();
        $body = (array) json_decode((string) $response->getBody(), true);
        if ($response->getStatusCode() >= 300) {
            return ['status_transition' => [
                'requested' => 'received',
                'result'    => 'failed',
                'error'     => $body['error'] ?? ['code' => 'transition_failed', 'message' => 'Doklad se nepodařilo přijmout.'],
            ]];
        }
        $out = ['status_transition' => [
            'requested' => 'received',
            'result'    => !empty($body['approval_requested']) ? 'approval_requested' : (string) ($body['status'] ?? 'received'),
        ]];
        foreach (['posting', '_cash_settlement'] as $key) {
            if (isset($body[$key])) {
                $out[$key] = $body[$key];
            }
        }

        return $out;
    }

    /**
     * Vazba dokladu na rodičovský doklad přes parent_purchase_invoice_id (přetíženo dle
     * document_kind, jako parent_invoice_id na vydané straně). Vrací platné ID rodiče, nebo NULL:
     *   • dobropis (credit_note, migrace 1096) → opravovaná běžná faktura (document_kind='invoice'),
     *   • DDKP (tax_document, migrace 1138)   → poskytnutá záloha (document_kind='advance').
     * Rodič musí patřit témuž tenantovi i dodavateli, mít správný druh a nesmí to být tentýž
     * doklad. Dobropis cizího dodavatele by na saldokontu opravoval závazek jiného partnera
     * a zápočet i kontrola uzávěrky by ho párovaly s jeho fakturou. Jiný druh vazbu vyčistí.
     * Neplatnou vazbu tiše zahazuje na NULL — je to nepovinné vodítko, nesmí blokovat uložení.
     */
    public static function sanitizeParentLink(Connection $db, mixed $raw, string $documentKind, int $supplierId, int $selfId, ?int $vendorId = null): ?int
    {
        $requiredParentKind = match ($documentKind) {
            'credit_note'  => 'invoice',
            'tax_document' => 'advance',
            default        => null,
        };
        if ($requiredParentKind === null) {
            return null;
        }
        $parentId = (int) ($raw ?? 0);
        if ($parentId <= 0 || $parentId === $selfId) {
            return null;
        }
        $stmt = $db->pdo()->prepare(
            "SELECT vendor_id FROM purchase_invoices
              WHERE id = ? AND supplier_id = ? AND document_kind = ? LIMIT 1"
        );
        $stmt->execute([$parentId, $supplierId, $requiredParentKind]);
        $parentVendor = $stmt->fetchColumn();
        if ($parentVendor === false) {
            return null;
        }
        if ($vendorId !== null && $vendorId > 0 && (int) $parentVendor !== $vendorId) {
            return null;
        }
        return $parentId;
    }

    /**
     * Zálohy k propojení z těla POST: `advance_purchase_invoice_ids` (víc záloh), jinak
     * `advance_purchase_invoice_id`. Kladná id bez duplicit v pořadí z formuláře.
     *
     * @param array<string,mixed> $body
     * @return list<int>
     */
    private static function advanceIdsFromBody(array $body): array
    {
        $raw = is_array($body['advance_purchase_invoice_ids'] ?? null)
            ? $body['advance_purchase_invoice_ids']
            : [$body['advance_purchase_invoice_id'] ?? 0];
        $ids = [];
        foreach ($raw as $value) {
            $id = is_numeric($value) ? (int) $value : 0;
            if ($id > 0 && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
        return $ids;
    }

    /**
     * Varování `advance_has_tax_document`: konečná faktura navázaná na zálohu s DDKP, která
     * zálohu neodečítá odpočtovým řádkem ({@see PurchaseAdvanceDeduction}). DPH ze zálohy už
     * uplatnil DDKP, faktura s daní v plné výši by ji v evidenci DPH a KH uplatnila podruhé.
     * Deník takovou fakturu nezaúčtuje (advance_settlement_ambiguous), evidenci DPH to ale
     * nezastaví. Táž podmínka hlídá staré doklady v Měsíční kontrole
     * ({@see PurchaseAdvanceDeduction::finalsMissingDeduction()}).
     *
     * @param array<string,mixed> $invoice
     */
    public static function finalRisksDoubleVatDeduction(Connection $db, array $invoice, int $supplierId): bool
    {
        if ((string) ($invoice['document_kind'] ?? 'invoice') !== 'invoice' || (int) ($invoice['id'] ?? 0) <= 0) {
            return false;
        }
        if ((string) ($invoice['vat_deduction'] ?? 'full') === 'none') {
            return false;
        }
        return (new PurchaseAdvanceDeduction($db))->finalMissingDeduction($supplierId, (int) $invoice['id']);
    }

    /**
     * Má navázaná záloha aspoň jeden DDKP (daňový doklad k platbě), nebo je sama
     * samostatným DDKP? DPH ze zálohy je pak už uplatněná (343/314 na DDKP).
     */
    public static function advanceHasActiveTaxDocument(Connection $db, mixed $advanceId, int $supplierId): bool
    {
        $advId = (int) ($advanceId ?? 0);
        if ($advId <= 0) {
            return false;
        }
        // Daň už je uplatněná ve dvou případech: k záloze existuje DDKP — NEBO je „zálohou"
        // sám samostatný daňový doklad k platbě, který odpočet uplatňuje přímo. Bez té druhé
        // větve by uživatel u konečné faktury varování nedostal a nárokoval by DPH podruhé,
        // přestože ji z dokladu o platbě už uplatnil.
        $stmt = $db->pdo()->prepare(
            "SELECT 1 FROM purchase_invoices
              WHERE supplier_id = ?
                AND status <> 'cancelled'
                AND document_kind = 'tax_document'
                AND (
                      parent_purchase_invoice_id = ?
                   OR (id = ? AND parent_purchase_invoice_id IS NULL)
                )
              LIMIT 1"
        );
        $stmt->execute([$supplierId, $advId, $advId]);
        return $stmt->fetchColumn() !== false;
    }

    /**
     * Heuristika `receipt_looks_like_prepayment`: účtenka (receipt), jejíž položky vypadají
     * jako daňový doklad k PŘIJATÉ PLATBĚ / ZÁLOZE (§28). Taková věc není paragon — patří jako
     * DDKP (tax_document) nebo záloha (advance); jako receipt zaúčtuje předčasný náklad 518, který
     * se pak zdvojí s konečnou fakturou. Měkké upozornění (neblokuje). Vrací true při shodě.
     */
    public static function receiptLooksLikePrepayment(Connection $db, mixed $invoiceId, string $documentKind): bool
    {
        $id = (int) ($invoiceId ?? 0);
        if ($documentKind !== 'receipt' || $id <= 0) {
            return false;
        }
        // Rozhoduje sdílený SSOT ({@see AdvanceTaxDocumentText}), ne LIKE v SQL: dřív tu
        // stálo mimo jiné `%daňový doklad k%`, což chytalo i „Daňový doklad k objednávce"
        // — a hlavně to bylo citlivé na diakritiku i velikost písmen. Popisy tahá do PHP
        // jeden dotaz (účtenka má jednotky řádků).
        $stmt = $db->pdo()->prepare(
            'SELECT description FROM purchase_invoice_items WHERE purchase_invoice_id = ? LIMIT 200'
        );
        $stmt->execute([$id]);
        return AdvanceTaxDocumentText::anyIndicatesAdvanceTaxDocument(
            $stmt->fetchAll(\PDO::FETCH_COLUMN)
        );
    }

}
