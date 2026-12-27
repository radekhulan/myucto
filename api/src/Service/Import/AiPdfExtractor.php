<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Service\Invoice\InvoiceItemKind;
use MyInvoice\Bootstrap;
use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\Accrual\AccrualPeriodDetector;
use MyInvoice\Service\Accounting\Expense\ExpenseKindClassifier;
use MyInvoice\Service\Accounting\Expense\ExpenseKindSuggestion;
use MyInvoice\Service\Invoice\PurchaseInvoiceCalculator;
use MyInvoice\Service\Invoice\UnitPricePrecision;
use MyInvoice\Service\PurchaseInvoice\VendorNumberDuplicates;
use MyInvoice\Service\Report\KontrolniHlaseniBuilder;
use MyInvoice\Service\Tax\Vat\EuAcquisitionTaxDate;
use MyInvoice\Service\Vat\CounterpartyDic;
use MyInvoice\Support\AdvanceTaxDocumentText;
use MyInvoice\Support\CompanyIdNormalizer;
use MyInvoice\Support\PaymentMethods;
use MyInvoice\Support\PdfBytes;
use MyInvoice\Support\PublicAuthorityFeeText;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Wrapper kolem AnthropicClient — extrakuje data z PDF a vytvoří purchase_invoice draft.
 *
 * Pipeline:
 *   1. AnthropicClient.extractInvoice() → JSON s vendor/customer/items
 *   2. Validate strukturu (povinná pole, sanity checks proti hallucinations)
 *   3. Cross-tenant guard (customer.ic vs tenant.ic)
 *   4. ClientResolver.resolveVendor() pro vendor (ARES enrich pokud IČO)
 *   5. Mapper na purchase_invoice draft
 *
 * Tato třída je pro PHASE 2c MVP. V další iteraci:
 *   - ISDOC priorita (pokud PDF má ISDOC embed, použij IsdocParser; AI jen fallback)
 *   - Confidence scoring (AI vrátí confidence per pole; uložit pro review UI)
 *   - Cost tracking per request (input/output tokens)
 */
final class AiPdfExtractor
{
    /** Příznak v datech extrakce: datum vystavení na dokladu chybělo a bylo doplněno. */
    public const ISSUE_DATE_FALLBACK = '_issue_date_fallback';
    /** Upozornění z doplnění výstupu AI ({@see AiExtractedDocumentCompletion}) pro koncept. */
    public const COMPLETION_WARNINGS = '_completion_warnings';

    private readonly LoggerInterface $logger;

    public function __construct(
        private readonly Connection $db,
        private readonly LlmGatewayInterface $anthropic,
        private readonly ClientResolver $clientResolver,
        private readonly PurchaseInvoiceRepository $repo,
        private readonly PurchaseInvoiceCalculator $calc,
        private readonly InvoiceExtractionRouter $router,
        private readonly IsdocToPurchaseInvoiceMapper $isdocMapper,
        private readonly Config $config,
        private readonly \MyInvoice\Service\Currency\CnbExchangeRateClient $cnb,
        private readonly ImageToPdfConverter $imageToPdf,
        private readonly \MyInvoice\Repository\TaxConstantsRepository $taxConstants,
        private readonly PurchaseInvoicePdfArchiver $pdfArchiver,
        // §DM: deterministická vrstva klasifikace druhu výdaje. Pure (bez DB), pravidla
        // tenanta se sem záměrně netahají — automatické zapíše po uložení dokladu
        // $expenseAutoClassifier, ostatní nabídne editor (endpoint expense-suggestions).
        private readonly ExpenseKindClassifier $expenseClassifier,
        // Jen kvůli párování sazby (`resolveDomesticRate`) — přijatá strana OSS nemá.
        private readonly \MyInvoice\Service\Oss\OssItemPlanner $planner,
        // Uložení vytěžení zdrojového PDF pro kontrolu dokladů proti přílohám. Nullable
        // jen kvůli unit testům čistých helperů, které import nespouštějí.
        private readonly ?\MyInvoice\Service\Document\AttachmentCheck\ImportedPdfExtractionRecorder $extractionRecorder,
        // Účtenka zaplacená kartou: po založení dokladu ho spáruje s pohybem karty
        // a zaúčtuje vypořádání. Nullable jen kvůli unit testům čistých helperů.
        private readonly ?\MyInvoice\Service\Accounting\Card\CardPaymentAutomation $cardAutomation,
        // Pravidlo nákladů v režimu „Použít automaticky" se na řádek zapíše hned po importu,
        // ne až při zaúčtování. Nullable jen kvůli unit testům čistých helperů.
        private readonly ?\MyInvoice\Service\Accounting\Expense\ExpenseAutoClassifier $expenseAutoClassifier,
        private readonly PdfTotalExtractor $pdfText,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Schopnosti aktivního providera pro daného tenanta (whitelist modelů atd.) —
     * proxy na bránu, aby caller (AiExtractPdfAction) mohl validovat `?model=` override
     * proti povolenému whitelistu bez znalosti konkrétního providera.
     */
    public function capabilities(int $supplierId): LlmProviderCapabilities
    {
        return $this->anthropic->capabilities($supplierId);
    }

    /**
     * Extract + create draft purchase_invoice.
     *
     * @param bool $requireReview Klientská cesta vyžaduje kontrolu i u uhrazené účtenky;
     *        nepovolí přímou úhradu ani kartovou automatiku. ISDOC větve vždy tvoří koncept.
     * @param bool $allowModelUpgrade false zakáže retry dražším modelem; klient zůstává u výchozího modelu firmy.
     * @param bool $withoutItems Jednorázová volba při nahrání: AI vytěžený doklad se uloží bez
     *        rozpisu položek, jen s jedním řádkem na sazbu DPH ({@see summaryLinesByRate}).
     *        Strukturovaný ISDOC se zakládá vždy z vlastních položek.
     * @param string|null $uploadedOn Den nahrání ve formátu YYYY-MM-DD, pokud je známý z podatelny.
     *
     * @return array{ok:bool, purchase_invoice_id?:int, vendor_id?:int, source:string,
     *               error?:string, ai_data?:array<string,mixed>, model?:string,
     *               usage?:array<string,int>}
     */
    public function extractAndCreate(int $supplierId, int $userId, string $pdfBytes, ?string $modelOverride = null, ?string $originalFilename = null, ?string $importBatchId = null, bool $requireReview = false, bool $allowModelUpgrade = true, bool $withoutItems = false, ?string $uploadedOn = null, ?string $pdfIdentityHash = null): array
    {
        $uploadedOn = $uploadedOn !== null && IsoDate::isValid($uploadedOn) ? $uploadedOn : date('Y-m-d');
        // Hlavička PDF posunutá o prázdný řádek / BOM (dompdf za PHP skriptem s mezerou)
        // — oprav na vstupu, ať ISDOC, AI klienti i archivace dostanou PDF od `%PDF-`.
        // ZIP může mít nekomprimované PDF hned na začátku; normalizace by usekla
        // obálku ISDOCX a znemožnila načtení strukturovaného dokladu.
        if (!IsdocxExtractor::isZip($pdfBytes)) {
            $pdfBytes = PdfBytes::normalize($pdfBytes);
        }
        // ISDOC-first rozhodnutí (F7 §3.9) — sdílený router (stejný jako inbox scanner).
        // Detekuje isdocx balíček, embedded ISDOC v PDF, a rozhoduje o AI fallbacku
        // s OPRAVENOU sémantikou: validní ISDOC ⇒ AI se NIKDY nevolá; přítomný ISDOC
        // který selhal parse ⇒ zaloguj a přesto fallback na AI (nikdy nebrickovat).
        $decision = $this->router->decide($pdfBytes);

        // ISDOCX balíček (ZIP s vnitřním .isdoc + čitelným PDF) nahraný napřímo →
        // deterministický import přes ISDOC parser (0 AI cost), PDF z balíčku archivujeme.
        if ($decision->source === 'isdocx') {
            if (!$decision->useLlm) {
                // $pdfBytes = ORIGINÁLNÍ .isdocx (předáme dál k archivaci as-is).
                return $this->createFromIsdocx(
                    (array) $decision->isdocxPackage, (array) $decision->parsed,
                    $supplierId, $userId, $originalFilename, $pdfBytes, $importBatchId,
                );
            }
            // Vnitřní ISDOC selhal parse → fallback na AI nad čitelným vnitřním PDF
            // (nikdy nebrickovat). Bez vnitřního PDF nemáme co poslat AI → chyba.
            $innerPdf = $decision->isdocxPackage['pdf'] ?? null;
            if ($innerPdf === null) {
                return [
                    'ok'     => false,
                    'error'  => 'ISDOCX: vnitřní ISDOC se nepodařilo načíst: ' . ($decision->parseError ?? 'neznámá chyba'),
                    'source' => 'isdocx_invalid',
                ];
            }
            $pdfBytes = $innerPdf;
            $decision = null; // dále už jen AI cesta nad vnitřním PDF
        }

        // Obrázek (fotka z telefonu, issue #75) → normalizuj na PDF; downstream
        // (ISDOC, AI, archivace, preview) pak pracuje výhradně s PDF.
        if (!str_starts_with($pdfBytes, '%PDF')) {
            $imgMime = $this->imageToPdf->detectImageMime($pdfBytes);
            if ($imgMime !== null) {
                try {
                    $pdfBytes = $this->imageToPdf->convert($pdfBytes, $imgMime);
                    // Obsah je teď PDF → sjednoť i příponu názvu (jinak by se
                    // „uctenka.jpg" stahla jako .jpg, ač je uvnitř PDF).
                    if ($originalFilename !== null && $originalFilename !== '') {
                        $originalFilename = preg_replace('/\.[^.\\/]+$/', '', $originalFilename) . '.pdf';
                    }
                } catch (\Throwable $e) {
                    return ['ok' => false, 'error' => $e->getMessage(), 'source' => 'image_convert_failed'];
                }
            }
        }

        // Dedup check — pokud PDF se stejným SHA-256 už existuje u tenanta, vrať existing.
        $sha256 = $pdfIdentityHash ?? hash('sha256', $pdfBytes);
        $existingId = $this->repo->findIdByPdfHash($supplierId, $sha256, activeOnly: true);
        if ($existingId !== null) {
            return [
                'ok'                  => true,
                'purchase_invoice_id' => $existingId,
                'source'              => 'duplicate',
                'duplicate'           => true,
                'message'             => 'PDF je již importován jako faktura #' . $existingId,
            ];
        }

        // ISDOC priorita — pokud PDF/A-3 obsahuje embedded ISDOC a parse uspěl, použij
        // parser (přesnější, zdarma). Rozhodnutí + parse vlastní router (§3.9). Genuine
        // parse failure už router zalogoval a signalizuje useLlm=true → spadneme do AI.
        if ($decision !== null && $decision->source === 'isdoc_embedded' && !$decision->useLlm) {
            try {
                $r = $this->isdocMapper->map(((array) $decision->parsed)['invoices'][0], $supplierId, $userId, 'draft');
                // Attach PDF k vytvořené přijaté faktuře
                $this->attachPdf((int) $r['purchase_invoice_id'], $supplierId, $pdfBytes, $originalFilename);
                // Zdrojový artefakt = vytažený ISDOC XML (embedded v PDF/A-3) — issue #175.
                $srcName = ($originalFilename !== null && $originalFilename !== '')
                    ? preg_replace('/\.[^.\\/]+$/', '.isdoc', $originalFilename)
                    : 'source.isdoc';
                $this->pdfArchiver->archiveSourceBytes(
                    (int) $r['purchase_invoice_id'], $supplierId, (string) $decision->isdocXml, $srcName, 'isdoc',
                );
                $this->tagImportBatch((int) $r['purchase_invoice_id'], $supplierId, $importBatchId);
                return [
                    'ok'                  => true,
                    'purchase_invoice_id' => $r['purchase_invoice_id'],
                    'vendor_id'           => $r['vendor_id'],
                    'source'              => 'isdoc_embedded',
                ];
            } catch (\Throwable $e) {
                // Validní ISDOC, ale mapování selhalo — typicky wrong-tenant (ISDOC patří
                // jinému plátci) nebo chybějící IČO dodavatele; IsdocToPurchaseInvoiceMapper
                // vyhazuje InvalidArgumentException. §3.9: validní ISDOC ⇒ AI se NIKDY nevolá,
                // takže vracíme STRUKTUROVANOU chybu (ne bublinu do HTTP 500) — stejně jako
                // isdocx cesta (isdocx_map_failed). Bez pokusu o AI fallback.
                $this->logger->warning('ISDOC embedded: mapování selhalo', [
                    'supplier_id' => $supplierId,
                    'error'       => $e->getMessage(),
                ]);
                return [
                    'ok'     => false,
                    'error'  => $e->getMessage(),
                    'source' => 'isdoc_map_failed',
                ];
            }
        }

        // AI extraction fallback
        $extracted = $this->anthropic->extractInvoice($supplierId, $pdfBytes, $modelOverride);
        if (!$extracted['ok']) {
            $notConfigured = ($extracted['code'] ?? $extracted['error'] ?? null) === 'provider_not_configured';
            return [
                'ok'     => false,
                'error'  => $extracted['error'] ?? 'AI extrakce selhala',
                'source' => $notConfigured ? 'ai_not_configured' : 'ai_failed',
            ];
        }

        // Auto-upgrade na silnější model když Haiku vrátil slabý výsledek (vendor=tenant
        // nebo katastrofální items mismatch). Sonnet 4.6 čte komplexní PDF (autoservisy,
        // multi-column layouts) výrazně lépe za cenu ~4× vyšší. Pokud uživatel už má
        // Sonnet/Opus jako default, retry nemá smysl (už by ho použil).
        // Auto-upgrade řídí provider (§3.3 hoist): strongerModel() vrátí silnější model
        // pro daného tenanta (Anthropic: haiku → sonnet-4-6) nebo null = žádný upgrade.
        // Extrakci retry provedeme JEN když je návrat non-null; jinak chování identické.
        $modelUsed = (string) ($extracted['model'] ?? '');
        $strongerModel = $allowModelUpgrade ? $this->anthropic->strongerModel($supplierId, $modelUsed) : null;
        $tenant = InvoiceTenantIdentity::load($this->db, $supplierId);
        $tenantIc = $tenant->ic;
        if ($strongerModel !== null) {
            $weakness = $this->detectWeakExtraction($extracted['data'], $tenantIc);
            if ($weakness !== null) {
                $this->logger->info('AI extractor: slabý výsledek, retry silnějším modelem', [
                    'supplier_id'    => $supplierId,
                    'reason'         => $weakness,
                    'weak_model'     => $modelUsed,
                    'stronger_model' => $strongerModel,
                ]);
                $upgrade = $this->anthropic->extractInvoice($supplierId, $pdfBytes, $strongerModel);
                if ($upgrade['ok']) {
                    $extracted = $upgrade;
                }
            }
        }
        $documentText = $this->pdfText->extractText($pdfBytes);
        $yearCheck = AiPurchaseDocumentYear::check(
            $extracted['data'],
            $uploadedOn,
            static fn (): ?string => $documentText,
            $originalFilename,
            $this->accountingStart($supplierId),
        );
        $data = self::withIssueDateFallback($yearCheck['data'], date('Y-m-d'));
        if (isset($data['purchase_order_reference']) || isset($data['purchase_contract_reference'])) {
            if (!InvoiceExtractionPrompt::procurementEnabled($this->db, $supplierId)) {
                unset($data['purchase_order_reference'], $data['purchase_contract_reference']);
            }
        }
        $data = (new AiExtractedDataClipper($this->db))->clipPurchase($data);
        // Chybějící měnu, popis, cenu nebo položky raději doplníme s upozorněním na konceptu,
        // než abychom doklad odmítli celý ({@see AiExtractedDocumentCompletion}).
        if (is_array($data['vendor'] ?? null) && (!empty($data['vendor']['company_name']) || !empty($data['vendor']['ic']))) {
            $completed = (new AiExtractedDocumentCompletion($this->db))->complete($supplierId, $data);
            $data = $completed['data'];
            $data[self::COMPLETION_WARNINGS] = $completed['warnings'];
        }

        $validationError = $this->validateAiData($data);
        if ($validationError !== null) {
            $this->logger->warning('AI extractor: výstup neprošel validací', [
                'supplier_id' => $supplierId,
                'provider'    => $extracted['provider'] ?? null,
                'model'       => $extracted['model'] ?? null,
                'reason'      => $validationError,
                'fields'      => array_keys($data),
            ]);
            return [
                'ok'      => false,
                'error'   => 'AI extrakce neprošla validací: ' . $validationError,
                'ai_data' => $data,
                'source'  => 'ai_invalid',
                'model'   => $extracted['model'] ?? null,
                'usage'   => $extracted['usage'] ?? null,
            ];
        }

        // Sazba uvedená kódem prodejce (Makro) → dopočet z podílu daně k základu.
        // Musí proběhnout dřív, než rekapitulaci začne číst kdokoli další.
        $recapDate = (string) ($data['tax_date'] ?? '') ?: (string) ($data['issue_date'] ?? date('Y-m-d'));
        $data = self::repairedRateCodes($data, function (float $percent) use ($supplierId, $recapDate): ?float {
            $match = $this->planner->resolveDomesticRate($supplierId, $percent, $recapDate);

            return $match->found() ? $match->ratePercent : null;
        }, $this->logger);

        // Cross-tenant guard — customer.ic musí matchovat tenant.
        // Swap detection: AI občas zamění vendor↔customer (tenanta dá jako vendora).
        // Imports jsou vždy purchase faktury (tenant je vždy customer/odběratel),
        // takže pokud vendor.ic == tenant.ic, je to swap → prohodit zpět.
        $customerIc = $this->normalizeIc((string) ($data['customer']['ic'] ?? ''));
        $vendorIc   = $this->normalizeIc((string) ($data['vendor']['ic'] ?? ''));

        if ($tenantIc !== null && $vendorIc === $tenantIc) {
            if ($customerIc !== null && $customerIc !== $tenantIc) {
                // AI swap detected: tenant je v vendor pozici, customer má jiné (validní) IČ
                // → prohodit zpět (původní chování).
                $this->logger->info('AI extractor: detected vendor↔customer swap (tenant in vendor slot), swapping back', [
                    'vendor_ic'   => $vendorIc,
                    'customer_ic' => $customerIc,
                    'tenant_ic'   => $tenantIc,
                    'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
                ]);
                $tmp = $data['vendor'] ?? [];
                $data['vendor']   = $data['customer'] ?? [];
                $data['customer'] = $tmp;
                $data[self::COMPLETION_WARNINGS][] = InvoiceTenantIdentity::SWAP_WARNING;
                $requireReview = true;
                // Re-normalize po prohození pro guard níže
                $customerIc = $this->normalizeIc((string) ($data['customer']['ic'] ?? ''));
            } else {
                // vendor.ic == tenant.ic A customer chybí (nebo má taky tenant IČ) — AI
                // očividně mis-přečetla hlavičku PDF (typicky autoservisy / poskytovatelé
                // s vlastní hlavičkou kde vlastní firma je nahoře a odběratel níže).
                // Bez customer s jiným IČ nemáme jak swap-back udělat → abortujeme,
                // aby se faktura nezačala jako "vlastní firma fakturuje sama sobě".
                $this->logger->warning('AI extractor: vendor IC matches tenant IC and no usable customer to swap — rejecting', [
                    'vendor_ic'   => $vendorIc,
                    'customer_ic' => $customerIc,
                    'tenant_ic'   => $tenantIc,
                    'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
                ]);
                return [
                    'ok'      => false,
                    'error'   => 'AI špatně rozpoznala dodavatele — IČO dodavatele se shoduje s IČO vašeho tenanta. '
                              . 'Pravděpodobně AI zaměnila hlavičku PDF (váš název je na faktuře jako odběratel). '
                              . 'Zkuste fakturu nahrát znovu, nebo zadejte ručně.',
                    'ai_data' => $data,
                    'source'  => 'vendor_is_tenant',
                ];
            }
        }

        if ($tenantIc !== null && $customerIc !== null && $customerIc !== $tenantIc) {
            return [
                'ok'      => false,
                'error'   => "Faktura adresovaná jinému plátci (customer IČO: {$customerIc}, tenant: {$tenantIc}).",
                'ai_data' => $data,
                'source'  => 'wrong_tenant',
            ];
        }

        $identityWarning = $tenant->warning((array) ($data['customer'] ?? []), LlmGatewayInterface::TENANT_ROLE_BUYER, (string) $documentText);
        if ($identityWarning !== null) {
            $data[self::COMPLETION_WARNINGS][] = $identityWarning;
            $requireReview = true;
        }

        // Resolve vendor (s ARES enrich + create pokud nový)
        // Víc DIČ dodavatele na dokladu (DE… i CZ…): u tuzemského plnění rozhoduje české DIČ
        // pro kartu i snapshot dokladu, ať se plnění v KH vykáže pod správným DIČ.
        $vendorData = VendorVatIdSelection::vendor($data);
        if (empty($vendorData['ic']) && empty($vendorData['company_name'])) {
            return ['ok' => false, 'error' => 'AI nevrátila vendor data', 'ai_data' => $data, 'source' => 'no_vendor'];
        }
        $resolved = $this->clientResolver->resolveVendor($vendorData, $supplierId);
        $vendorDocumentDic = CounterpartyDic::isCzech($vendorData['dic'] ?? null) && str_starts_with((string) CompanyIdNormalizer::dic((string) ($vendorData['dic'] ?? '')), 'CZ')
            ? CompanyIdNormalizer::dic((string) $vendorData['dic'])
            : null;

        // Vytěžení tak, jak ho model z PDF přečetl (po opravě prohozených stran a sazeb
        // uvedených kódem), ještě před doplněním náhradního čísla dokladu — ukládá se ke
        // kontrole proti příloze, takže drží též sazby, se kterými doklad opravdu vznikl.
        $extractedData = $data;

        // Číslo dokladu chybí (typicky účtenka/paragon bez čísla) → doplň unikátní
        // fallback z PDF hashe. Musí být unikátní per (vendor, datum), jinak by dvě
        // účtenky od stejného vendora ve stejný den kolidovaly na uq_pi_vendor_invoice
        // (nebo by je dedup sloučil). Hash je per-doklad unikátní; re-import téhož
        // souboru chytne dřív pdf_hash dedup výše.
        if (empty($data['vendor_invoice_number'])) {
            $data['vendor_invoice_number'] = 'BEZ-CISLA-' . substr($sha256, 0, 8);
        }
        $data['vendor_document_dic'] = $vendorDocumentDic;

        // Create purchase invoice draft
        try {
            $existed = false;
            $invoiceId = $this->createDraft($data, $supplierId, $userId, $resolved['id'], $resolved['is_vat_payer'] ?? null, $existed, $requireReview, $withoutItems);
            // Stejná faktura v jiném PDF (jiný hash, stejný dodavatel + číslo + datum) —
            // existující doklad se nesmí měnit: žádné nové PDF ani automatika navíc.
            if ($existed) {
                // Stejné číslo i datum, ale jiné částky = nejspíš opravená verze, kterou
                // dodavatel poslal znovu. Tichá duplicita by opravu zahodila; doklad proto
                // zůstane k rozhodnutí účetní s odkazem na původní fakturu.
                $changed = $this->changedAgainstExisting($supplierId, $invoiceId, $data);
                if ($changed !== null) {
                    return [
                        'ok'                  => false,
                        'source'              => 'changed_duplicate',
                        'conflict_invoice_id' => $invoiceId,
                        'error'               => $changed,
                        'ai_data'             => $data,
                    ];
                }
                return [
                    'ok'                  => true,
                    'purchase_invoice_id' => $invoiceId,
                    'source'              => 'duplicate',
                    'duplicate'           => true,
                    'message'             => 'Faktura je již v systému jako faktura #' . $invoiceId,
                ];
            }
            if ($yearCheck['warning'] !== null) {
                $this->repo->appendExtractionWarning($invoiceId, $supplierId, $yearCheck['warning']);
            }
            // Karta dodavatele nalezená podle DIČ bez IČO, nebo s IČO doplněným z dokladu.
            foreach ($resolved['warnings'] ?? [] as $vendorWarning) {
                $this->repo->appendExtractionWarning($invoiceId, $supplierId, $vendorWarning);
            }
            // Attach PDF — uložit do archive a updatnout pdf_path/hash/size na faktuře
            $this->attachPdf($invoiceId, $supplierId, $pdfBytes, $originalFilename, $pdfIdentityHash);
            $this->tagImportBatch($invoiceId, $supplierId, $importBatchId);
            // Koncept čeká na kontrolu; doklad, který import rovnou uzavřel (účtenka
            // „uhrazeno kartou"), se hned spáruje s pohybem karty a vypořádá.
            // Klient nejprve provede stejnou kontrolu a přijetí jako při ručním zadání.
            if (!$requireReview) {
                $this->cardAutomation?->afterPurchaseReady($supplierId, $invoiceId, $userId > 0 ? $userId : null);
            }
            $this->extractionRecorder?->record(
                $supplierId,
                $invoiceId,
                $sha256,
                $extractedData,
                isset($extracted['provider']) ? (string) $extracted['provider'] : null,
                isset($extracted['model']) ? (string) $extracted['model'] : null,
            );
            return [
                'ok'                  => true,
                'purchase_invoice_id' => $invoiceId,
                'vendor_id'           => $resolved['id'],
                'vendor_name'         => (string) ($resolved['company_name'] ?? ($data['vendor']['company_name'] ?? '')),
                'document_kind'       => self::resolveDocumentKind($data),
                'total_with_vat'      => isset($data['total_with_vat']) ? (float) $data['total_with_vat'] : null,
                'currency'            => (string) ($data['currency'] ?? ''),
                'source'              => 'ai',
                'model'               => $extracted['model'] ?? null,
                'usage'               => $extracted['usage'] ?? null,
                // Provenance badge (F7 §3.7) — router doplňuje provider/region do
                // extrakčního návratu; protáhneme je do response i activity_logu.
                'provider'            => $extracted['provider'] ?? null,
                'region'              => $extracted['region'] ?? null,
                'ai_data'             => $data,
            ];
        } catch (\Throwable $e) {
            return [
                'ok'      => false,
                'error'   => 'Vytvoření draft selhalo: ' . $e->getMessage(),
                'ai_data' => $data,
                'source'  => 'create_failed',
            ];
        }
    }

    /**
     * Vytvoří draft přijaté faktury z rozbaleného ISDOCX balíčku. Vnitřní ISDOC
     * parsujeme stejně jako embedded ISDOC (deterministicky, bez AI), čitelné PDF
     * z balíčku archivujeme pro náhled. Dedup běží na vnitřním PDF (totožné jako
     * kdyby přišel samotný .pdf / ISDOC.PDF); balíček bez PDF se nededupuje hashem.
     *
     * @param array{isdoc:string, isdoc_name:string, pdf:?string, pdf_name:?string} $pkg
     * @param array{supplier_ic:?string, invoices:list<array<string,mixed>>} $parsed vyřešený ISDOC
     *        (router už naparsoval; validní faktura je garantována — viz {@see InvoiceExtractionRouter})
     * @return array{ok:bool, purchase_invoice_id?:int, vendor_id?:int, source:string, error?:string, duplicate?:bool, message?:string}
     */
    private function createFromIsdocx(array $pkg, array $parsed, int $supplierId, int $userId, ?string $originalFilename, ?string $isdocxBytes = null, ?string $importBatchId = null): array
    {
        $innerPdf = $pkg['pdf'];

        // Dedup na vnitřním PDF (stejný klíč jako u běžného PDF importu).
        if ($innerPdf !== null) {
            $existingId = $this->repo->findIdByPdfHash($supplierId, hash('sha256', $innerPdf), activeOnly: true);
            if ($existingId !== null) {
                return [
                    'ok'                  => true,
                    'purchase_invoice_id' => $existingId,
                    'source'              => 'duplicate',
                    'duplicate'           => true,
                    'message'             => 'ISDOCX je již importován jako faktura #' . $existingId,
                ];
            }
        }

        try {
            $r = $this->isdocMapper->map($parsed['invoices'][0], $supplierId, $userId, 'draft');
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => 'ISDOCX → faktura selhala: ' . $e->getMessage(), 'source' => 'isdocx_map_failed'];
        }

        if ($innerPdf !== null) {
            $pdfName = $pkg['pdf_name']
                ?? ($originalFilename !== null && $originalFilename !== ''
                    ? preg_replace('/\.isdocx?$/i', '.pdf', $originalFilename)
                    : null)
                ?: 'isdocx-imported.pdf';
            $this->attachPdf((int) $r['purchase_invoice_id'], $supplierId, $innerPdf, $pdfName);
        }

        // Zdrojový artefakt = ORIGINÁLNÍ .isdocx as-is (NEROZBALENÉ — zachová podpis ZIP
        // obálky). Write-once přes source_* (issue #175).
        if ($isdocxBytes !== null && $isdocxBytes !== '') {
            $this->pdfArchiver->archiveSourceBytes(
                (int) $r['purchase_invoice_id'], $supplierId, $isdocxBytes,
                $originalFilename ?: 'source.isdocx', 'isdocx',
            );
        }

        $this->tagImportBatch((int) $r['purchase_invoice_id'], $supplierId, $importBatchId);
        return [
            'ok'                  => true,
            'purchase_invoice_id' => (int) $r['purchase_invoice_id'],
            'vendor_id'           => $r['vendor_id'] ?? null,
            'source'              => 'isdocx',
        ];
    }

    /**
     * Označí právě vytvořený doklad identifikátorem importní dávky (#232), pokud byl
     * předán. Selhání je „nice to have" — doklad je už správně vytvořený.
     */
    private function tagImportBatch(int $invoiceId, int $supplierId, ?string $importBatchId): void
    {
        if ($importBatchId === null || $importBatchId === '') {
            return;
        }
        try {
            $this->repo->setImportBatchId($invoiceId, $supplierId, $importBatchId);
        } catch (\Throwable) {
            // ignore — dávkové označení není kritické
        }
    }

    /**
     * Doklad bez data vystavení (paragon, který datum netiskne, nečitelná fotka nebo
     * formulář s kolonkami jen Den odeslání faktury, DUZP a splatnost) by jinak celou
     * extrakci shodil na validaci. Doplní se nejdřívější datum, které AI z dokladu
     * přečetla (DUZP, datum dodání, splatnost), a když není žádné, den importu; koncept
     * pak nese varování ({@see self::ISSUE_DATE_FALLBACK}) a datum zkontroluje účetní.
     * Datum rozhoduje o období DPH, proto nejde mlčky.
     *
     * @param array<string,mixed> $data
     * @return array<string,mixed>
     */
    public static function withIssueDateFallback(array $data, string $today): array
    {
        // AI umí vrátit i neexistující den (31. 9.): regex ho propustil a zápis pak
        // spadl na chybě databáze. Takové datum se bere jako nenalezené.
        $valid = static fn (mixed $v): bool => is_string($v) && IsoDate::isValid($v);
        foreach (['tax_date', 'due_date', 'delivery_date'] as $key) {
            if (isset($data[$key]) && !$valid($data[$key])) {
                $data[$key] = null;
            }
        }
        if ($valid($data['issue_date'] ?? null)) {
            return $data;
        }
        $found = array_values(array_filter(
            [$data['tax_date'] ?? null, $data['delivery_date'] ?? null, $data['due_date'] ?? null],
            $valid,
        ));
        sort($found);
        $data['issue_date'] = $found !== [] ? (string) $found[0] : $today;
        $data[self::ISSUE_DATE_FALLBACK] = true;

        return $data;
    }

    /** Odkud se vzalo náhradní datum vystavení ({@see withIssueDateFallback()}), pro varování na konceptu. */
    public static function issueDateFallbackSource(array $data): string
    {
        $issue = (string) ($data['issue_date'] ?? '');
        foreach (['tax_date' => 'DUZP z dokladu', 'delivery_date' => 'datum dodání z dokladu', 'due_date' => 'splatnost z dokladu'] as $key => $label) {
            if ($issue !== '' && ($data[$key] ?? null) === $issue) {
                return $label;
            }
        }
        return 'den importu';
    }

    /**
     * Liší se nově přečtená faktura od už evidované se stejným dodavatelem, číslem
     * a datem? Porovnávají se částky celkem a bez DPH v měně dokladu (absolutně,
     * dobropis může AI vrátit kladně); rozdíl do 1 jednotky měny je zaokrouhlení.
     * Vrací hlášku pro účetní, nebo null, když jde o skutečnou duplicitu.
     *
     * @param array<string,mixed> $data výstup AI
     */
    private function changedAgainstExisting(int $supplierId, int $invoiceId, array $data): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT vendor_invoice_number, total_with_vat, total_without_vat, status
               FROM purchase_invoices WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([$invoiceId, $supplierId]);
        $existing = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($existing === false) {
            return null;
        }
        $differs = static function (mixed $new, mixed $old): bool {
            return is_numeric($new) && is_numeric($old) && abs(abs((float) $new) - abs((float) $old)) > 1.0;
        };
        if (!$differs($data['total_with_vat'] ?? null, $existing['total_with_vat'])
            && !$differs($data['total_without_vat'] ?? null, $existing['total_without_vat'])) {
            return null;
        }
        $money = static fn (mixed $v): string => number_format(abs((float) $v), 2, ',', ' ');
        $next = in_array((string) $existing['status'], ['draft'], true)
            ? 'Koncept můžete nahradit opravenou verzí, nebo tento doklad smazat.'
            : 'Původní doklad už je přijatý, rozdíl řešte opravným dokladem, nebo tento doklad smažte.';
        return sprintf(
            'Faktura %s se stejným datem už je v systému (doklad #%d), ale má jiné částky: celkem %s místo %s. '
                . 'Jde nejspíš o opravenou verzi. %s',
            (string) $existing['vendor_invoice_number'],
            $invoiceId,
            $money($data['total_with_vat'] ?? $data['total_without_vat'] ?? 0),
            $money($existing['total_with_vat']),
            $next,
        );
    }

    /**
     * Validation — anti-hallucination check.
     */
    private function validateAiData(array $data): ?string
    {
        if (!isset($data['vendor']) || !is_array($data['vendor'])) {
            return 'chybí vendor objekt';
        }
        if (empty($data['vendor']['company_name']) && empty($data['vendor']['ic'])) {
            // Typicky prázdná zadní strana oboustranného skenu: AI dodavatele nenašla,
            // protože na stránce není. Opakování stejného vstupu nepomůže.
            return 'na dokladu není čitelný dodavatel (název ani IČO). Může jít o prázdnou nebo nečitelnou stránku: '
                . 'zkontrolujte náhled, údaje doplňte ručně, nebo doklad smažte';
        }
        // vendor_invoice_number ZÁMĚRNĚ nevyžadujeme — účtenky/paragony nemusí mít
        // číslo dokladu. Chybějící číslo doplníme fallbackem z PDF hashe v createDraft.
        if (empty($data['issue_date']) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $data['issue_date'])) {
            return 'invalid issue_date (musí být YYYY-MM-DD)';
        }
        $currency = strtoupper((string) ($data['currency'] ?? ''));
        if ($currency === '' || !preg_match('/^[A-Z]{3}$/', $currency)) {
            return 'invalid currency (musí být ISO 4217, např. CZK)';
        }
        if (!isset($data['items']) || !is_array($data['items']) || empty($data['items'])) {
            return 'chybí items (alespoň jedna položka)';
        }
        foreach ($data['items'] as $i => $item) {
            if (empty($item['description'])) return "item[{$i}] chybí description";
            if (!isset($item['quantity'])) return "item[{$i}] chybí quantity";
            if (!isset($item['unit_price_without_vat'])) return "item[{$i}] chybí unit_price_without_vat";
        }
        return null;
    }

    private function createDraft(array $data, int $supplierId, int $userId, int $vendorId, ?bool $vendorIsVatPayer = null, bool &$existed = false, bool $requireReview = false, bool $withoutItems = false): int
    {
        $existed = false;
        $textRows = [];
        $amountPosition = 0;
        foreach ($data['items'] as $line) {
            if (InvoiceItemKind::isText($line)) {
                $textRows[] = [$amountPosition, (string) $line['description']];
            } else {
                $amountPosition++;
            }
        }
        $data['items'] = InvoiceItemKind::amountLines($data['items']);
        // Datum, ke kterému se páruje sazba — DUZP s fallbackem na vystavení, tedy
        // stejná definice „rozhodného data", jakou používá zbytek importní vrstvy.
        $rateDate = (string) ($data['tax_date'] ?? '') ?: (string) ($data['issue_date'] ?? date('Y-m-d'));
        $defaultVatRateId = $this->matchVatRateId($supplierId, 0.0, $rateDate);
        /** @var list<float> $unmappedRates sazby z dokladu, které český číselník nezná */
        $unmappedRates = [];


        // Sanity guard na prohozené datumy z AI extrakce (issue ↔ due). AI občas
        // zamění „Datum vystavení" a „Datum splatnosti"; na běžné faktuře ale splatnost
        // NIKDY nepředchází vystavení (platební lhůta = vystavení + N dní) → prohodit zpět.
        $dateSwap = self::fixSwappedIssueDueDates($data);
        if ($dateSwap !== null) {
            $this->logger->info('AI extractor: detekováno prohození datumů vystavení↔splatnost, opraveno', [
                'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
                'issue_before'          => $data['issue_date'] ?? null,
                'due_before'            => $data['due_date'] ?? null,
                'issue_after'           => $dateSwap['issue_date'],
                'due_after'             => $dateSwap['due_date'],
            ]);
            $data['issue_date'] = $dateSwap['issue_date'];
            $data['due_date']   = $dateSwap['due_date'];
        }

        $aiKind = $this->normalizeDocumentKind((string) ($data['document_kind'] ?? 'invoice'));
        $documentKind = self::resolveDocumentKind($data);
        if ($documentKind !== $aiKind) {
            $this->logger->info(
                'AI extractor: document_kind=tax_document bez jediné stopy po záloze/platbě, přeřazeno na invoice',
                [
                    'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
                    'ai_document_kind'      => $aiKind,
                ]
            );
        }

        // Fallback detekce dobropisu — AI občas vrátí document_kind='invoice', ale items mají
        // záporné quantity/unit_price (PDF byl dobropis). Trust the amounts: záporné částky
        // = dobropis, override AI klasifikace.
        if ($documentKind === 'invoice') {
            $negativeCount = 0;
            $positiveCount = 0;
            foreach ($data['items'] ?? [] as $line) {
                $q = (float) ($line['quantity'] ?? 0);
                $p = (float) ($line['unit_price_without_vat'] ?? 0);
                $sample = $q !== 0.0 ? $q : $p;
                if ($sample < 0) $negativeCount++;
                elseif ($sample > 0) $positiveCount++;
            }
            if ($negativeCount > 0 && $negativeCount >= $positiveCount) {
                $this->logger->info('AI extractor: detected credit_note from negative line items, overriding AI document_kind=invoice', [
                    'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
                    'negative_items' => $negativeCount,
                    'positive_items' => $positiveCount,
                ]);
                $documentKind = 'credit_note';
            }
        }

        // Dobropis: položky musí mít záporné quantity (stejný pattern jako CancelInvoiceAction).
        // AI vrací kladné absolutní hodnoty (per prompt); sign aplikujeme tady podle document_kind.
        // Běžná faktura ('invoice'): AI sign respektujeme — slevy/rabaty mají záporné částky
        // (např. "Roční sleva 10%" s unit_price=-643.50), bez abs() jinak by se sleva
        // přičetla místo odečetla.
        $isCredit = $documentKind === 'credit_note';

        // Účtenky/paragony (a hlavně fotky účtenek) uvádějí ceny VČETNĚ DPH a cena
        // bez DPH na dokladu vůbec není; totéž doklad od neplátce. AI to signalizuje
        // `unit_prices_include_vat`; u document_kind=receipt to bereme jako default
        // (true), když AI flag nevrátí. Cenu NEpřepočítáváme ručně — uložíme ji TAK
        // JAK JE (s DPH) a fakturu označíme `prices_include_vat=1`. DPH pak spočítá
        // kalkulátor koeficientem shora (§37 ZDPH) → celek sedí na haléř.
        $pricesIncludeVat = self::resolvePricesIncludeVat($data, $documentKind);
        $matchedRecapItems = $pricesIncludeVat ? null : self::recapMatchedItems($data, $isCredit);

        // §DM „AI import" — návrh druhu nákladu per řádek. Počítá se TEĎ, z původních
        // (nesloučených) řádků: níž je collapse může nahradit jediným součtovým řádkem,
        // na kterém už povahu jednotlivých plnění nikdo nezjistí.
        //
        // Rok pořízení rozhoduje o limitu §26/2 ZDP (mění se), takže bereme datum plnění
        // dokladu, ne dnešek — doklad se běžně importuje zpětně.
        $acqDate = (string) ($data['tax_date'] ?? $data['issue_date'] ?? '');
        $assetLimit = $this->fixedAssetLimit($acqDate !== '' ? (int) substr($acqDate, 0, 4) : (int) date('Y'));
        // Cena za kus je v měně dokladu; práh §26/2 ZDP je v Kč. U cizoměnového dokladu proto
        // přepočteme cenu na CZK kurzem ČNB k DUZP (shodně s applyCnbRate), jinak by EUR/USD
        // položka porovnala cizoměnovou cenu s korunovým limitem a majetek se překlopil špatně.
        $kindFxRate = $this->classificationFxRate($data);
        $vendorNameForKind = self::str($data['vendor']['company_name'] ?? null);
        /** @var list<ExpenseKindSuggestion|null> $kindProposals index řádku => návrh (nebo null) */
        $kindProposals = [];

        $items = [];
        // Nulové řádky (předplatné rozepsané na „50 GB reserved … $0.00") do dokladu
        // nepatří — nemají vliv na základ ani DPH, jen zahlcují hlášení o druhu nákladu.
        // Doklad, který má nulové úplně všechny řádky, necháme beze změny.
        $lines = $matchedRecapItems ?? array_values($data['items']);
        $dropZeroLines = array_filter($lines, static fn ($l): bool => !self::isZeroAmountLine($l)) !== [];
        // $idx je pozice v $items (→ order_index, $kindProposals), ne v AI poli — po
        // vyřazení nulových řádků se jinak rozejdou.
        foreach ($lines as $line) {
            $idx = count($items);
            $rate = (float) ($line['vat_rate'] ?? 0);
            $qtyAi = (float) ($line['quantity'] ?? 0);
            $priceAi = (float) ($line['unit_price_without_vat'] ?? 0);
            // Doklad s explicitní řádkovou částkou bez DPH (sloupec „Částka"/„Celkem bez
            // DPH"/„Základ") — typicky autoservisy, kde „Cena" NENÍ jednotková cena
            // k násobení množstvím a qty×cena nesedí na řádkovou částku. Vezmeme částku
            // jako pravdu (1 ks × částka), aby se zachovala itemizace a součet řádků sedl
            // na základ z rekapitulace (jinak by se doklad sloučil na jediný řádek).
            // JEN v režimu zdola — v režimu shora je cena brutto a sloupec bez DPH neplatí.
            if (!$pricesIncludeVat) {
                [$qtyAi, $priceAi] = self::reconcileLineAmount(
                    $qtyAi,
                    $priceAi,
                    $line['line_total_without_vat'] ?? null,
                );
            }
            if ($isCredit) {
                // Dobropis: AI vrací kladné absolutní hodnoty, sign aplikujeme.
                $qty = -1.0 * abs($qtyAi);
                $price = abs($priceAi);
            } else {
                // Běžná faktura: trust AI sign (slevy mají záporné quantity nebo price).
                $qty = $qtyAi;
                $price = $priceAi;
            }
            if ($dropZeroLines && round($qty * $price, 2) === 0.0) {
                continue;
            }
            // Deterministická vrstva má PŘEDNOST, AI je až fallback — rozhoduje o tom
            // AiExpenseKindProposal::resolve(), ať je vrstvení na jednom místě (§DM).
            $priceCzk = $price * $kindFxRate; // cena za kus v Kč pro práh §26/2 (§26/2 je o vstupní ceně jedné věci)
            $kindProposals[$idx] = AiExpenseKindProposal::resolve(
                $this->expenseClassifier->classify(
                    (string) $line['description'],
                    $vendorNameForKind,
                    $vendorId,
                    $priceCzk,
                    $assetLimit,
                ),
                is_array($line) ? $line : [],
                $priceCzk,
                $assetLimit,
            );

            // Sazba, kterou český číselník nezná (typicky DE 19 %), propadá na nulovou —
            // bez `vat_rate_id` by řádek porušil FK. Nula je ale ZÁSTUPNÁ hodnota, ne údaj
            // z dokladu: nesmí spustit heuristiku reverse charge (jinak se z faktury s cizí
            // daní stane samovyměření, audit VAT klasifikací C-4) a uživatel se o ní musí
            // dozvědět. Původní vytěženou sazbu si proto pamatujeme zvlášť.
            $matchedRateId = $this->matchVatRateId($supplierId, $rate, $rateDate);
            if ($matchedRateId === null && $rate > 0.0) {
                $unmappedRates[] = $rate;
            }

            // Období plnění (časové rozlišení 381): hodnota z modelu, jinak rozpoznání z popisu.
            $accrual = AccrualPeriodDetector::resolveForItem(
                $line['accrual_from'] ?? null,
                $line['accrual_to'] ?? null,
                (string) $line['description'],
            );

            $items[] = [
                'description'            => (string) $line['description'],
                'quantity'               => $qty,
                'unit'                   => (string) ($line['unit'] ?? 'ks'),
                'unit_price_without_vat' => $price,
                'vat_rate_id'            => $matchedRateId ?? $defaultVatRateId,
                'order_index'            => $idx,
                'accrual_from'           => $accrual['from'] ?? null,
                'accrual_to'             => $accrual['to'] ?? null,
                'seller_item_code'       => $line['seller_item_code'] ?? null,
                'item_ean'               => $line['item_ean'] ?? null,
                'intrastat_cn8_code'     => $line['intrastat_cn8_code'] ?? null,
                'intrastat_country_of_origin' => $line['intrastat_country_of_origin'] ?? null,
                // vat_classification_code tady nesetujeme — PurchaseInvoiceRepository::replaceItems()
                // auto-derive based on rate + RC + vendor country (lookup z DB). Výjimka:
                // reverse charge doklady dostanou explicitní kód níže (issue #116).
            ];
        }

        // Dodavatel NEPLÁTCE DPH → NENÍ nárok na odpočet.
        // Známé neplátcovství zakazuje odpočet, nikoli vyčíslenou částku závazku.
        // Sazby bez doložené daně vynulujeme a níže vynutíme vat_deduction='none'.
        $invoiceVendorIsVatPayer = self::resolveVendorVatPayer($vendorIsVatPayer, (array) ($data['vendor'] ?? []))
            ?? $this->liveVendorVatPayer($vendorId);
        $vendorNonPayer = $invoiceVendorIsVatPayer === false;
        $preserveDocumentVat = $vendorNonPayer && self::hasExplicitDocumentVat($data);
        if ($vendorNonPayer && !$preserveDocumentVat) {
            $zeroRateId = $this->matchVatRateId($supplierId, 0.0, $rateDate) ?? $defaultVatRateId;
            foreach ($items as &$it) {
                $it['vat_rate_id'] = $zeroRateId;
            }
            unset($it);
        }

        // Doklad s KONZISTENTNÍ jednosazbovou rekapitulací DPH → eviduj VERBATIM
        // (§ 73 odst. 6 / § 30 / § 100 ZDPH). Per-řádková „cena bez DPH" u účtenek
        // (PHM) je často reálně brutto — základ proto NEPŘEPOČÍTÁVÁME z řádků, vezmeme
        // ho z rekapitulace; DPH připne seedVatOverridesFromDocument a celek pak přesně
        // sedí (žádné umělé zaokrouhlení, žádné chybné +DPH navrch). Neplátce vynecháme
        // (na dokladu žádná DPH, řeší se výš), dobropisy taky (znaménka).
        // Když AI mylně označila brutto řádkové ceny jako bez DPH (e-shopy se sloupcem
        // „Cena celkem s DPH"), záleží na počtu řádků:
        //   - VÍCEŘÁDKOVÝ doklad → řádky ZACHOVÁME a přepneme do režimu „ceny s DPH"
        //     (DPH shora koeficientem § 37; přesnou rekapitulaci § 73 připne seeder).
        //     Sloučení na 1 základový řádek by zbytečně zahodilo itemizaci (issue: pneu
        //     faktura NejlevnejsiPNEU.cz — 3 položky se kolabovaly na 1).
        //   - JEDNOŘÁDKOVÝ doklad → authoritativeRecapBaseLine ho nahradí 1 ks × základ
        //     z rekapitulace (čistší než 1 brutto řádek + koeficientové dorovnání).
        $grossLinesPricesInclVat = false;
        // Sledujeme, jestli řádky nahradil jediný součtový řádek — per-položkový druh výdaje
        // tím ztrácí smysl (viz AiExpenseKindProposal::mergeForCollapsedLine()).
        $itemsCollapsed = false;

        // Issue #8: bez jednotkových cen ponecháme rozpad jen při shodě explicitních
        // řádkových částek s rekapitulací. Jinak použijeme jeden řádek na sazbu,
        // `1 ks × základ daně`, a chybějící spolehlivý rozpad oznámíme u konceptu.
        $recapOnlyRates = ($vendorNonPayer && !$preserveDocumentVat) || $matchedRecapItems !== null
            ? null
            : self::recapOnlyRates($data, $isCredit);
        $recapOnlyWarning = null;
        if ($recapOnlyRates !== null) {
            $recapItems = [];
            foreach ($recapOnlyRates as $i => $r) {
                $recapItems[] = [
                    'description'            => self::recapLineDescription($r['rate'], $data),
                    'quantity'               => 1.0,
                    'unit'                   => 'ks',
                    'unit_price_without_vat' => round($r['base'], 2),
                    'vat_rate_id'            => $this->matchVatRateId($supplierId, $r['rate'], $rateDate) ?? $defaultVatRateId,
                    'order_index'            => $i,
                ];
            }
            $this->logger->info('AI extractor: doklad bez jednotkových cen → založeno ze souhrnné daňové rekapitulace', [
                'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
                'lines_before'          => count($items),
                'recap_rates'           => array_column($recapOnlyRates, 'rate'),
            ]);
            $items = $recapItems;
            $itemsCollapsed = true;
            // Základ je základ; přesnou daň dle dokladu připne seedVatOverridesFromDocument.
            $pricesIncludeVat = false;
            // Načtení bez položek si vyžádal uživatel, rozpis ručně doplňovat nemá.
            $recapOnlyWarning = $withoutItems ? null : 'Doklad neuvádí jednotkové ceny — položky nebyly vytěženy. '
                . 'Doklad je založený ze souhrnné daňové rekapitulace (jeden řádek na sazbu DPH), '
                . 'takže základ daně i daň odpovídají dokladu. Zkontrolujte a případně rozepište položky ručně.';
        } elseif ($withoutItems) {
            // Načtení bez položek: řádky téže sazby se sečtou do jednoho. Částky řádků se
            // nemění, takže základ, daň i celkem vyjdou stejně jako s rozpisem; přesnou
            // rekapitulaci dokladu pak dorovnají kroky níž a seeder DPH.
            $summary = self::summaryLinesByRate($items, $isCredit);
            if (count($summary) < count($items)) {
                $this->logger->info('AI extractor: načtení bez položek → jeden řádek na sazbu DPH', [
                    'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
                    'lines_before'          => count($items),
                    'lines_after'           => count($summary),
                ]);
                $items = $summary;
                $itemsCollapsed = true;
            }
        }

        if ((!$vendorNonPayer || $preserveDocumentVat) && $recapOnlyRates === null && $matchedRecapItems === null) {
            // Platí i pro doklad s cenami s DPH už od vytěžení (účtenka): bez toho by
            // authoritativeRecapBaseLine porovnal brutto řádky s netto základem a všechny
            // položky nahradil jedním řádkem s popisem první z nich.
            if (count($items) > 1 && self::linesAreGrossSingleRate($items, $data, $isCredit)) {
                $this->logger->info('AI extractor: víceřádkové brutto ceny dle rekapitulace → režim ceny s DPH, řádky zachovány', [
                    'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
                    'lines'                 => count($items),
                    'recap_base'            => $data['total_without_vat'] ?? null,
                    'recap_total'           => $data['total_with_vat'] ?? null,
                ]);
                $pricesIncludeVat = true;
                $grossLinesPricesInclVat = true;
            } else {
                $authoritative = self::authoritativeRecapBaseLine($items, $data, $isCredit);
                if ($authoritative !== null) {
                    $this->logger->info('AI extractor: konzistentní rekapitulace DPH → evidováno verbatim (§73, brutto/netto drift řádků)', [
                        'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
                        'lines_before'          => count($items),
                        'recap_base'            => $data['total_without_vat'] ?? null,
                        'recap_total'           => $data['total_with_vat'] ?? null,
                    ]);
                    $items = $authoritative;
                    $itemsCollapsed = true;
                    // Základ je základ; DPH připne override → žádná „shora" math z brutto.
                    $pricesIncludeVat = false;
                }
            }
        }

        // Haléřový rounding drift u jednosazbového dokladu (typicky čerpačka: cena/litr
        // gross→net × množství neround-tripuje na základ z REKAPITULACE) → sluč na 1 řádek
        // 1 ks × základ daně z rekapitulace. Tím základ/daň/celkem sedí na doklad bez
        // umělého „zaokrouhlení". V režimu shora (prices_include_vat) netřeba — celek sedí.
        if (!$pricesIncludeVat && $recapOnlyRates === null && $matchedRecapItems === null) {
            $collapsed = self::collapseToSummaryBaseLine($items, $data, $isCredit);
            if ($collapsed !== null) {
                $this->logger->info('AI extractor: sloučeno na 1 řádek dle rekapitulace DPH (haléřový drift)', [
                    'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
                    'lines_before'          => count($items),
                    'summary_base'          => $data['total_without_vat'] ?? null,
                ]);
                $items = $collapsed;
                $itemsCollapsed = true;
            }
        }

        // Návrhy druhu výdaje srovnáme s FINÁLNÍMI řádky. Po sloučení drží jediný řádek
        // součet věcně různých plnění, takže se návrh udrží jen při shodě všech původních
        // řádků; jinak zůstane doklad neurčený (= 518, dnešní chování).
        if ($itemsCollapsed) {
            // Sloučení na JEDINÝ řádek umí návrh podržet (mergeForCollapsedLine ho vydá jen
            // při shodě všech původních řádků). Rozpad po sazbách (issue #8) ne — jedna sazba
            // může nést věcně různá plnění a přiřadit sloučený návrh k řádku 1 by lhalo.
            $merged = count($items) === 1
                ? AiExpenseKindProposal::mergeForCollapsedLine($kindProposals)
                : null;
            $this->logger->info('AI extractor: řádky sloučeny → druh výdaje ' . ($merged !== null ? 'sjednocen' : 'zahozen'), [
                'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
                'proposals_before'      => count($kindProposals),
                'merged_kind'           => $merged?->kind->value,
            ]);
            $kindProposals = $merged !== null ? [0 => $merged] : [];
        }
        // Návrh NEZAPISUJEME na řádek — §DM „Návrh se ukáže v editoru, uživatel potvrdí,
        // neúčtovat naslepo". Uživateli ho doručí varování dokladu (níž).
        $kindProposals = array_filter($kindProposals, static fn (?ExpenseKindSuggestion $p): bool => $p !== null);

        // Reverse charge auto-detect: vendor je v EU/3.zemi A všechny řádky mají vat_rate=0
        // → typicky přenesená daňová povinnost (Čech přijímá službu/zboží ze zahraničí).
        // AI tuto info neextrahuje explicitně, takže detekujeme heuristikou.
        $reverseCharge = $this->inferReverseCharge($vendorId, $items, $unmappedRates);
        if ($reverseCharge) {
            $this->logger->info('AI extractor: detected reverse_charge (non-CZ vendor + all items vat_rate=0)', [
                'vendor_id' => $vendorId,
                'vendor_invoice_number' => $data['vendor_invoice_number'] ?? null,
            ]);
        }

        // Issue #116 — RC doklad přebíral 0% sazbu z cizího dokladu a auto-klasifikace
        // dala '24' (služba): VatLedgerService pak samovyměřil 0 a pořízení zboží minulo
        // ř. 3/43 i KH A.2. Nastavíme tuzemskou sazbu 21 % + explicitní klasifikaci dle
        // povahy plnění (AI pole supply_nature): zboží z EU → '23', služba → '24',
        // zboží ze 3. země → '25'. Totály dokladu zůstávají netto (InvoiceMath u RC daň
        // na řádcích nuluje), samovyměření dopočítá až VatLedgerService z rate snapshotu.
        // U pořízení zboží z JČS navíc dopočítáme zákonné DUZP dle § 25 — zahraniční
        // doklad nese jen datum dodání, ale povinnost přiznat daň vzniká k 15. dni
        // následujícího měsíce (nebo dřívějšímu vystavení); na DUZP visí zařazení do
        // období (issue #117) i ČNB kurz (mutace $data['tax_date'] PŘED $payload
        // a applyCnbRate je záměrná).
        $rcClassification = null;
        $rcWarning = null;
        // Reverse charge má PŘEDNOST před „neplátce" gate (issue: zahraniční SaaS jako
        // bez nároku na odpočet): u osoby neusazené v tuzemsku přizná daň příjemce
        // samovyměřením a SOUČASNĚ má nárok na odpočet (ř.43) — to, že dodavatel není
        // český plátce, je DŮVOD reverse charge, ne důvod k vyřazení z DPH. (Tuzemský
        // neplátce sem nespadá: inferReverseCharge je u CZ dodavatele false.)
        if ($reverseCharge) {
            $nature = strtolower(trim((string) ($data['supply_nature'] ?? '')));
            // Přednost prefixu DIČ před zemí sídla jen u SLUŽEB (§ 9 odst. 1 se řídí
            // registrací k DPH). U zboží rozhoduje fyzický pohyb — pořízení z JČS (§ 16)
            // vs. dovoz (§ 20/§ 23) — o kterém registrace dodavatele nevypovídá nic.
            $country = $this->vendorCountryInfo($vendorId, preferVatIdCountry: !in_array($nature, ['goods', 'mixed'], true));
            $rcClassification = self::reverseChargeClassification($nature, $country['is_eu']);
            // Základní sazba pro rok dokladu z číselníku daňových konstant (ne natvrdo 21).
            $rcDate = (string) ($data['tax_date'] ?? $data['issue_date'] ?? '');
            $rcYear = $rcDate !== '' ? (int) substr($rcDate, 0, 4) : (int) date('Y');
            $rcRate = $this->taxConstants->vatRateStandard($rcYear);
            $rcRateId = $this->matchVatRateId($supplierId, $rcRate, $rateDate);
            foreach ($items as &$it) {
                if ($rcRateId !== null) {
                    $it['vat_rate_id'] = $rcRateId;
                }
                $it['vat_classification_code'] = $rcClassification;
            }
            unset($it);

            $duzpNote = '';
            if (in_array($rcClassification, EuAcquisitionTaxDate::GOODS_ACQUISITION_CODES, true)) {
                // Datum dodání má od migrace 1785 vlastní sloupec. Dokud ho neměl,
                // sloužilo k tomu vytěžené `tax_date` (které se hned přepsalo dopočteným
                // DUZP) — fallback zůstává kvůli odpovědím bez `delivery_date`.
                $delivery = self::firstNonEmptyDate([$data['delivery_date'] ?? null, $data['tax_date'] ?? null]);
                $duzp = self::euAcquisitionTaxDate($delivery, (string) $data['issue_date']);
                if ($delivery !== null) {
                    $data['delivery_date'] = $delivery;
                }
                if ($duzp !== null) {
                    $data['tax_date'] = $duzp;
                }
                if ($duzp !== null && $duzp !== $delivery) {
                    $duzpNote = ' DUZP stanoveno dle § 25 ZDPH na ' . $duzp
                        . ' (15. den měsíce následujícího po dodání, příp. dřívější datum'
                        . ' vystavení dokladu); ČNB kurz se váže k tomuto datu.';
                } elseif ($duzp === null) {
                    // „Raději prázdný atribut a varování než odhadnutá hodnota."
                    $duzpNote = ' Datum dodání se z dokladu nepodařilo vytěžit, DUZP proto'
                        . ' NEBYLO dopočteno dle § 25 ZDPH — doplňte datum dodání a DUZP ověřte.';
                }
            }

            $rcLabels = [
                '23'  => 'pořízení zboží z EU — ř. 3 + ř. 43, KH A.2',
                '24'  => 'přijetí služby ze 3. země — ř. 12 + ř. 43',
                '24e' => 'přijetí služby z EU — ř. 5 + ř. 43',
                '25'  => 'dovoz zboží ze 3. země — ř. 7 + ř. 43',
            ];
            // Rozejde-li se země sídla se státem, který dodavateli přidělil DIČ, nesmí to
            // zůstat jen v logu: doklad kvůli tomu mění řádek přiznání i větu v KH A.2
            // a platnost registrace umí ověřit (VIES) jen uživatel.
            $vatIdCountryNote = '';
            if ($country['iso2'] !== $country['address_iso2']) {
                $vatIdCountryNote = sprintf(
                    ' Dodavatel má adresu mimo EU (%s), ale DIČ registrace k DPH v členském státě %s'
                    . ' — plnění proto jde na ř. 5 a do KH A.2 pod státem %s, ne na ř. 12 jako'
                    . ' plnění ze 3. země. Ověřte, že jde o platnou registraci k DPH.',
                    $country['address_iso2'] !== '' ? $country['address_iso2'] : 'země neuvedena',
                    $country['iso2'],
                    $country['iso2'],
                );
            }

            $rcWarning = 'Reverse charge (' . $rcLabels[$rcClassification] . '): položkám byla'
                . sprintf(' nastavena tuzemská sazba DPH %g %% a klasifikace ', $rcRate) . $rcClassification
                . ' — daň se samovyměří až v DPH výkazech, částka k úhradě zůstává bez DPH.'
                . $duzpNote
                . $vatIdCountryNote
                . ' Zkontrolujte povahu plnění (zboží = kód 23/25, služba = kód 24/24e).';
            $this->logger->info('AI extractor: reverse charge defaults applied', [
                'vendor_id' => $vendorId,
                'classification' => $rcClassification,
                'supply_nature' => $nature !== '' ? $nature : null,
                'tax_date' => $data['tax_date'] ?? null,
            ]);
        }

        // Náhradní datum vystavení (dnešek) není údaj z dokladu, DUZP se z něj neodvozuje.
        if (!in_array($rcClassification, EuAcquisitionTaxDate::GOODS_ACQUISITION_CODES, true)
            && ($data[self::ISSUE_DATE_FALLBACK] ?? false) !== true
        ) {
            $data['tax_date'] = ImportedTaxDatePolicy::resolve(
                $data['tax_date'] ?? null,
                $data['delivery_date'] ?? null,
                $data['issue_date'] ?? null,
                $documentKind,
            );
        }

        // Platební účet dodavatele pro „Zaplatit pomocí QR" — z AI pole `payment`.
        // Volný řetězec (účet i IBAN) rozparsujeme na strukturu. Repository nastaví
        // source/checked_at jen pokud je účet skutečně použitelný.
        $aiPayment = is_array($data['payment'] ?? null) ? $data['payment'] : [];
        $bankParser = new \MyInvoice\Service\Payment\BankAccountParser();
        $fromAccount = $bankParser->parse((string) ($aiPayment['bank_account'] ?? ''));
        $fromIban = $bankParser->parse((string) ($aiPayment['iban'] ?? ''));
        $aiVs = $aiPayment['variable_symbol'] ?? ($data['varsymbol'] ?? null);
        [$aiAccount, $exampleAccountDropped] = AiPromptExampleAccount::scrub([
            'account_number' => $fromAccount['account_number'] ?? null,
            'bank_code'      => $fromAccount['bank_code'] ?? null,
            'iban'           => $fromAccount['iban'] ?? ($fromIban['iban'] ?? null),
            'bic'            => null,
        ]);
        if ($aiAccount['iban'] === null && isset($fromIban['iban']) && !AiPromptExampleAccount::isExampleIban($fromIban['iban'])) {
            $aiAccount['iban'] = $fromIban['iban'];
        }
        $foreignVendorCzechAccountWarning = $this->foreignVendorCzechAccountWarning($vendorId, $aiAccount);

        // Snapshot plátcovství dodavatele na dokladu (migrace 0133) — explicitně.
        // Snapshot odpovídá stavu použitému pro rozhodnutí o odpočtu výše.
        // Datum přijetí se přebírá Z DOKLADU, ne ze dne vytěžení (migrace 1848) — sdílené
        // pravidlo všech importních kanálů, viz {@see ImportedReceivedDatePolicy}. Firma si
        // může den importu vrátit přepínačem `supplier.purchase_import_received_at`.
        // `issue_date` je v tomhle bodě už ověřené (viz validace výš), takže `fell_back`
        // je tu čistě defenzivní pojistka.
        $receivedAt = ImportedReceivedDatePolicy::resolve(
            ImportedReceivedDatePolicy::modeForSupplier($this->db, $supplierId),
            $data['issue_date'] ?? null,
            $data['tax_date'] ?? null,
        );

        if (!$withoutItems) {
            foreach (array_reverse($textRows) as [$position, $text]) {
                $index = min($position, count($items));
                array_splice($items, $index, 0, [InvoiceItemKind::normalize([
                    'item_kind' => InvoiceItemKind::TEXT, 'description' => $text,
                ]) + ['vat_rate_id' => $defaultVatRateId]]);
                $shifted = [];
                foreach ($kindProposals as $key => $proposal) {
                    $shifted[$key < $index ? $key : $key + 1] = $proposal;
                }
                $kindProposals = $shifted;
            }
            foreach ($items as $index => &$item) {
                $item['order_index'] = $index;
            }
            unset($item);
        }
        $expenseKindWarning = AiExpenseKindProposal::warningText($kindProposals, $items);
        $payload = [
            'vendor_id'             => $vendorId,
            'vendor_is_vat_payer'   => $invoiceVendorIsVatPayer,
            'vendor_document_dic'   => $data['vendor_document_dic'] ?? null,
            'vendor_invoice_number' => $this->sanitizeVendorNumber((string) $data['vendor_invoice_number']),
            'payment'               => [
                'account_number'  => $aiAccount['account_number'],
                'bank_code'       => $aiAccount['bank_code'],
                'iban'            => $aiAccount['iban'],
                'bic'             => null,
                'variable_symbol' => ($aiVs !== null && $aiVs !== '') ? (string) $aiVs : null,
                'source'          => 'ai',
            ],
            'document_kind'         => $documentKind,
            // Vazba dobropisu na opravovanou fakturu (migrace 1096, task #7): AI vrací číslo
            // opravované faktury v `corrected_invoice_number` (odděleně od vlastního čísla
            // dobropisu ve `vendor_invoice_number`). Navážeme JEN když je kandidát JEDINÝ —
            // stejná opatrnost jako jednorázové předvyplnění v migraci; víc shod = dohad.
            'parent_purchase_invoice_id' => $this->resolveCorrectedInvoiceParent(
                $isCredit,
                $data['corrected_invoice_number'] ?? null,
                $supplierId,
                $vendorId,
            ),
            'issue_date'            => (string) $data['issue_date'],
            'tax_date'              => isset($data['tax_date']) && $data['tax_date'] ? (string) $data['tax_date'] : null,
            // Datum dodání (migrace 1785) je vstup § 25, ne DUZP — ukládá se zvlášť,
            // aby šel dopočet zpětně ověřit a nemusel se dohadovat z `tax_date`.
            'delivery_date'         => self::firstNonEmptyDate([$data['delivery_date'] ?? null]),
            'due_date'              => (string) ($data['due_date'] ?? $data['issue_date']),
            'received_at'           => $receivedAt['date'],
            // C6 (§ 73/1/a): received_at zůstává i po migraci 1848 jen ÚDAJEM Z DOKLADU,
            // ne vědomým zadáním účetní → 'import', aby VatLedgerService neposunul odpočet.
            'received_at_source'    => 'import',
            'currency_id'           => $this->resolveCurrencyId((string) $data['currency'], $supplierId),
            'exchange_rate'         => null,
            // Kurz nese doklad dodavatele, ne odvození z data (migrace 1303) → automatické
            // přenačtení po změně DUZP ho nepřepíše.
            'exchange_rate_source'  => 'import',
            'reverse_charge'        => $reverseCharge,
            // Explicitní klasifikace RC dokladu (issue #116) — hlavička jako default,
            // řádky mají tentýž kód nastavený výše.
            'vat_classification_code' => $rcClassification,
            'prices_include_vat'    => $pricesIncludeVat,
            // Reverse charge → nárok na odpočet náleží příjemci ('full'); samovyměřená
            // daň (ř.3–13) a zrcadlový odpočet (ř.43) se vyruší. Tuzemský neplátce →
            // bez nároku ('none', VatLedgerService řádky s 'none' vyloučí z přiznání
            // i KH). U RC tedy 'none' nikdy — to byl důvod, proč zahraniční SaaS
            // padaly z přiznání úplně. Uživatel může v editoru vědomě přepsat.
            'vat_deduction'         => $reverseCharge ? 'full' : ($vendorNonPayer ? 'none' : 'full'),
            // Rounding nastavíme až PO recompute z items, ne z AI hodnoty
            // (AI dělá DPH math sama a občas se splete o ±1 haléř — viz user report
            // Vodafone faktury 1025255728, kde AI vrátila total_with_vat=1502,03
            // místo přepočtu 1241,34×1,21=1502,02, takže rounding vyšel -0,03
            // místo -0,02 a "K úhradě" pak ukazovalo 1501,99 místo 1502,00).
            'rounding'              => 0,
            'language'              => 'cs',
            'items'                 => $items,
        ];
        // Dedup guard — jiné PDF stejné faktury (různý hash, stejné číslo+datum+vendor)
        // by hodilo SQL 23000 duplicate key. Skipnout a vrátit existující ID.
        // Stornovaný doklad neblokuje: nový vznikne s dalším pořadím čísla dodavatele.
        $existingId = $this->repo->findIdByVendorInvoice(
            $supplierId, $vendorId,
            (string) $payload['vendor_invoice_number'],
            (string) $payload['issue_date'],
            activeOnly: true,
        );
        if ($existingId !== null) {
            $existed = true;
            return $existingId;
        }
        $payload['vendor_number_seq'] = $this->repo->importDuplicateSeq(
            $supplierId, $vendorId, (string) $payload['vendor_invoice_number'], (string) $payload['issue_date'],
        );
        $id = $this->repo->createDraft($payload, $userId, $supplierId);
        $orderReference = self::procurementReference($data['purchase_order_reference'] ?? null);
        $contractReference = self::procurementReference($data['purchase_contract_reference'] ?? null);
        if ($orderReference !== null || $contractReference !== null) {
            $this->db->pdo()->prepare(
                'UPDATE purchase_invoices SET procurement_order_reference = ?, procurement_contract_reference = ?
                  WHERE supplier_id = ? AND id = ?'
            )->execute([$orderReference, $contractReference, $supplierId, $id]);
        }
        // Tentýž doklad už může být v evidenci s jinak přečteným datem vystavení (např.
        // převzatý z jiného systému). Neblokuje, ale doklad zůstane konceptem s varováním.
        $likelyDuplicates = VendorNumberDuplicates::likelyForInvoice($this->db->pdo(), $id, $supplierId);
        // párování platby kartou. Čte se přes týž SSOT jako u skenů; ruční hodnotu nepřepíše.
        $cardLast4 = \MyInvoice\Service\Document\ScanAttach\ScanExtractionNormalizer::cardLast4($data['card_last4'] ?? null);
        if ($cardLast4 !== null) {
            $this->db->pdo()->prepare(
                'UPDATE purchase_invoices SET card_last4 = ? WHERE id = ? AND supplier_id = ? AND card_last4 IS NULL'
            )->execute([$cardLast4, $id, $supplierId]);
        }
        $this->repo->replaceItems($id, $items);
        $this->calc->recompute($id);
        // Naseeduj ruční rekapitulaci DPH dle dokladu (§ 73) — uloží základ/DPH dle
        // dokladu dodavatele. Varování (rozdíl > tolerance) zapíšeme až na konci, ať
        // ho pozdější setExtractionWarning() (mismatch / neplátce) nepřepíše.
        // Seed rekapitulace běží v režimu ZDOLA, a navíc v režimu SHORA, do kterého jsme
        // přepnuli kvůli víceřádkovým brutto cenám ($grossLinesPricesInclVat) — tam DPH
        // sice sedí koeficientem, ale doklad může DPH zaokrouhlit o haléř jinak (§ 73),
        // takže rekapitulaci dokladu připneme i tady (i u víceřádkové účtenky, jejíž brutto
        // řádky sedí na jednosazbovou rekapitulaci). Ostatní účtenky s cenami s DPH seed
        // nepotřebují (celek sedí koeficientem) → ty se neseedují.
        $vatRecapWarning = null;
        if (!$pricesIncludeVat || $grossLinesPricesInclVat) {
            $vatRecapWarning = $this->seedVatOverridesFromDocument($id, $supplierId, $data, $isCredit);
        }
        // Rounding počítáme AŽ TADY (po recompute) — vůči přesnému total z items,
        // ne vůči AI's hodnotě (AI dělá DPH math sama a občas se splete o haléř).
        // Preferujeme PDF rounded (`total_with_vat_rounded`), fallback na AI's
        // `total_with_vat` (mnoho AI extracts vrátí "K úhradě" jako total_with_vat
        // bez explicitního total_with_vat_rounded).
        $this->applyRoundingFromPdfTotal($id, $supplierId, $data, $isCredit);
        // Pro non-CZK currency: auto-apply ČNB kurz k tax_date (nebo issue_date).
        $this->applyCnbRate($id, $supplierId, $data, $reverseCharge);
        // „NEPLAŤTE, JIŽ UHRAZENO" / „PAID": vytěžený doklad zůstává KONCEPT, aby šel po
        // importu volně upravit (uhrazená faktura editor zamyká). Údaj se uloží do podkladů
        // ke kontrole a úhradu nabídne kontrolní okno. Výjimka je účtenka zaplacená kartou
        // při zapnutém kartovém vypořádání — ta se dál hned uhradí, spáruje s pohybem karty
        // a zaúčtuje (plná automatizace plateb kartou).
        $paidPerDocument = false;
        if (!empty($data['already_paid'])) {
            // Schvalování manažerem střediska (F6): s ním se účtenka hned neuhradí —
            // skok draft → paid by schválení obešel. Zůstane konceptem a ke schválení
            // ji pošle přijetí po kontrole vytěžení.
            if (!$requireReview && $likelyDuplicates === [] && $this->isCardSettledReceipt($supplierId, $data)
                && !\MyInvoice\Service\PurchaseInvoice\Approval\FlowPaymentGuard::managed($this->db, $supplierId)
                && (new \MyInvoice\Service\PurchaseInvoice\Approval\PurchaseApprovalRequirements($this->db))->approvalTypes($supplierId) === []) {
                $this->markAlreadyPaid($id, $supplierId);
            } else {
                $paidPerDocument = true;
            }
        }
        // Forma úhrady z dokladu (migrace 1128) — hlavně INKASO: takovou fakturu nesmíme
        // nabídnout do platebního příkazu, jinak zaplatíme podruhé.
        $this->applyPaymentMethod($id, $supplierId, $data);
        // Sanity check: rozdíl mezi součtem řádků a AI-vráceným totalem >2 % → varování.
        // Typicky odhalí faktury kde AI sečetla subtotaly jako další items
        // (např. faktura autoservisu, kde se subtotaly zdvojují).
        $this->maybeFlagTotalsMismatch($id, $supplierId, $data, $items, $pricesIncludeVat);
        // Dodavatel neplátce → vysvětlující varování (má přednost před mismatch hláškou).
        // U reverse charge se NEuvádí: dodavatel je sice neplátce české DPH, ale příjemce
        // si daň samovyměří a odpočet ('full') NÁLEŽÍ — hláška „odpočet zakázán" by byla
        // zavádějící (a věcně nesprávná, viz vat_deduction výše).
        if ($vendorNonPayer && !$reverseCharge) {
            try {
                $this->repo->setExtractionWarning(
                    $id,
                    $supplierId,
                    'Dodavatel je neplátce DPH - odpočet daně byl automaticky zakázán '
                        . '(z dokladu od neplátce nelze uplatnit nárok na odpočet DPH). '
                        . ($preserveDocumentVat
                            ? 'DPH vyčíslená na dokladu byla zachována v částce závazku bez nároku na odpočet. Zkontrolujte doklad a plátcovství dodavatele.'
                            : 'Sazby byly nastaveny na 0 %. V editoru lze vědomě přepsat.'),
                );
            } catch (\Throwable) {
                // Varování je „nice to have" — faktura už je vytvořená správně.
            }
        }
        // Finální faktura odkazující na zálohu ("zaplaceno zálohou č. X") → zkus najít
        // shodnou přijatou zálohu a NAVRHNI propojení (uživatel potvrdí v detailu).
        // Týká se i DDKP (daňový doklad k přijaté platbě, document_kind='tax_document'):
        // ten se rovněž váže na poskytnutou zálohu přes advance_reference, takže sdílí
        // stejný návrhový mechanismus (advance_link_suggested_id). Vyloučená je jen
        // samotná záloha ('advance'), která se na nic nenavazuje.
        if ($documentKind !== 'advance') {
            $this->maybeSuggestAdvanceLink($id, $supplierId, $vendorId, $data);
        }
        // Doplněné datum (doklad žádné nenesl) je NÁHRADA, ne údaj z dokladu. Uživatel to
        // musí vidět (žluté upozornění), ne se to dozvědět až v knize DPH. Append až po
        // setExtractionWarning() zápisech výš, které by hlášku přepsaly.
        foreach ((array) ($data[self::COMPLETION_WARNINGS] ?? []) as $warning) {
            $this->repo->appendExtractionWarning($id, $supplierId, (string) $warning);
        }
        if (($data[self::ISSUE_DATE_FALLBACK] ?? false) === true) {
            $this->repo->appendExtractionWarning($id, $supplierId, sprintf(
                'Na dokladu jsme nenašli datum vystavení, nastavili jsme %s (%s). '
                . 'Zkontrolujte datum vystavení i DUZP podle originálu, rozhodují o období DPH.',
                (new \DateTimeImmutable((string) $data['issue_date']))->format('j. n. Y'),
                self::issueDateFallbackSource($data),
            ));
        }
        if ($receivedAt['fell_back']) {
            $this->repo->appendExtractionWarning($id, $supplierId, ImportedReceivedDatePolicy::fallbackWarning());
        }
        // Varování z rekapitulace DPH (seed) přidáme až teď — po mismatch/neplátce
        // zápisech, které používají setExtractionWarning() (overwrite); append ho
        // tak nepřepíšou a uživatel vidí obě hlášky.
        if ($vatRecapWarning !== null && $vatRecapWarning !== '') {
            try {
                $this->repo->appendExtractionWarning($id, $supplierId, $vatRecapWarning);
            } catch (\Throwable) {
                // Varování je „nice to have" — faktura už je vytvořená správně.
            }
        }
        // Sazba, kterou český číselník nezná — řádek dostal zástupnou nulu, takže doklad
        // bez zásahu uživatele NEDORAZÍ do přiznání ani KH (mapper řádek bez kódu skipne).
        // Musí to být vidět v editoru, ne jen v logu: cizí daň se odpočíst nedá a účetní
        // rozhodne, jestli je to náklad včetně daně, nebo chybně vytěžená sazba.
        if ($unmappedRates !== []) {
            $rateList = implode(', ', array_map(
                static fn (float $r): string => rtrim(rtrim(number_format($r, 2, ',', ' '), '0'), ',') . ' %',
                array_values(array_unique($unmappedRates)),
            ));
            try {
                $this->repo->appendExtractionWarning($id, $supplierId, sprintf(
                    'Doklad obsahuje sazbu DPH, kterou český číselník nezná (%s). Řádky dostaly '
                    . 'nulovou sazbu a doklad bez klasifikace nevstoupí do přiznání ani do '
                    . 'kontrolního hlášení. Zkontrolujte sazby — cizí daň nelze uplatnit '
                    . 'jako odpočet, náklad se účtuje včetně ní.',
                    $rateList,
                ));
            } catch (\Throwable) {
                // Varování je „nice to have" — faktura už je vytvořená správně.
            }
        }
        // Info o automatice u reverse charge (sazba 21 %, klasifikace, DUZP § 25) —
        // append až po setExtractionWarning() zápisech, aby ho nepřepsaly (issue #116).
        if ($rcWarning !== null) {
            try {
                $this->repo->appendExtractionWarning($id, $supplierId, $rcWarning);
            } catch (\Throwable) {
                // Varování je „nice to have" — faktura už je vytvořená správně.
            }
        }
        foreach ([$exampleAccountDropped ? AiPromptExampleAccount::WARNING : null, $foreignVendorCzechAccountWarning] as $accountWarning) {
            if ($accountWarning === null) {
                continue;
            }
            try {
                $this->repo->appendExtractionWarning($id, $supplierId, $accountWarning);
            } catch (\Throwable) {
                // Varování je „nice to have" — faktura už je vytvořená správně.
            }
        }
        // Issue #8 — doklad založený ze souhrnné rekapitulace (bez jednotkových cen na dokladu).
        // Append ze stejného důvodu jako výš: uživatel to musí vidět v editoru konceptu, ne v logu.
        if ($recapOnlyWarning !== null) {
            try {
                $this->repo->appendExtractionWarning($id, $supplierId, $recapOnlyWarning);
            } catch (\Throwable) {
                // Varování je „nice to have" — faktura už je vytvořená správně.
            }
        }
        if ($likelyDuplicates !== []) {
            try {
                $this->repo->flagLikelyVendorDuplicate($id, $supplierId, $likelyDuplicates);
            } catch (\Throwable) {
                // Varování je „nice to have" — faktura už je vytvořená správně.
            }
        }
        // §DM „AI import": návrhy druhu nákladu. Append (ne set) ze stejného důvodu jako výš —
        // ostatní hlášky ho nesmí přepsat. Doklad je bez nich uložený správně (neurčeno = 518).
        $review = [];
        if ($paidPerDocument) {
            try {
                $this->repo->appendExtractionWarning($id, $supplierId, self::PAID_PER_DOCUMENT_WARNING);
                $review['paid_per_document'] = true;
            } catch (\Throwable) {
                // Varování je „nice to have" — faktura už je vytvořená správně.
            }
        }
        if ($expenseKindWarning !== null) {
            try {
                $this->repo->appendExtractionWarning($id, $supplierId, $expenseKindWarning);
                $review['expense_kinds'] = AiExpenseKindProposal::reviewPayload($kindProposals);
            } catch (\Throwable) {
                // Varování je „nice to have" — faktura už je vytvořená správně.
            }
        }
        if ($review !== []) {
            try {
                $this->repo->setExtractionReview($id, $supplierId, $review);
            } catch (\Throwable) {
            }
        }
        // Pravidlo firmy je vědomé rozhodnutí účetní, takže automatické pravidlo se na řádek
        // zapíše rovnou (návrh AI pro řádek tím odpadne). Pravidlo „Jen navrhovat", katalog
        // i AI zůstávají návrhem ke kontrole.
        if ($this->expenseAutoClassifier !== null) {
            try {
                if ($this->expenseAutoClassifier->applyToInvoice($supplierId, $id, [], $userId, null, true) !== []) {
                    (new \MyInvoice\Service\PurchaseInvoice\ExtractionReviewSync($this->db))->afterItemsChanged($supplierId, $id);
                }
            } catch (\Throwable $e) {
                $this->logger->warning('AI import: automatické pravidlo nákladů selhalo', ['purchase_invoice_id' => $id, 'error' => $e->getMessage()]);
            }
        }
        $this->repo->refreshPaymentRegistryCheck($id, $supplierId);
        return $id;
    }

    private static function procurementReference(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $value = trim($value);
        return $value !== '' && mb_strlen($value) <= 120 ? $value : null;
    }

    /**
     * Pokud AI vrátila `advance_reference` (odkaz na zálohu/proformu), zkus najít
     * shodnou nespárovanou zálohu téhož dodavatele a uložit NÁVRH propojení
     * (advance_link_suggested_id). Vazbu NEAPLIKUJE — potvrzuje ji uživatel.
     */
    private function maybeSuggestAdvanceLink(int $invoiceId, int $supplierId, int $vendorId, array $data): void
    {
        $ref = trim((string) ($data['advance_reference'] ?? ''));
        if ($ref === '') return;
        $advanceId = $this->repo->findAdvanceByReference($supplierId, $vendorId, $ref);
        if ($advanceId !== null && $advanceId !== $invoiceId) {
            $this->repo->suggestAdvanceLink($invoiceId, $advanceId, $supplierId);
        }
    }

    /**
     * Spočítá `Σ(qty × unit_price)` z items a porovná s AI `total_without_vat`.
     * Pokud |rozdíl| / total > 2 %, zapíše textový popis do `extraction_warning`,
     * aby UI mohlo uživatele upozornit "AI extrakce mohla započítat mezisoučty
     * jako další položky — zkontroluj data před zaúčtováním."
     */
    /**
     * Rozhodne, zda jsou ceny řádků z AI extrakce VČETNĚ DPH (brutto) → faktura
     * dostane `prices_include_vat=1` a DPH se počítá shora koeficientem.
     *
     * Pravidlo: AI signalizuje `unit_prices_include_vat` (bool). Když flag chybí,
     * default odvodíme z typu dokladu — účtenky/paragony (`receipt`) ceny s DPH
     * uvádějí typicky a cenu bez DPH na dokladu nemají; ostatní doklady default false.
     */
    private static function resolvePricesIncludeVat(array $data, string $documentKind): bool
    {
        if (array_key_exists('unit_prices_include_vat', $data)) {
            return !empty($data['unit_prices_include_vat']);
        }
        return $documentKind === 'receipt';
    }

    /**
     * Detekuje a opraví prohozená data vystavení↔splatnost z AI extrakce. AI občas
     * zamění popisky „Datum vystavení" (issue_date) a „Datum splatnosti" (due_date).
     * Na běžné faktuře je ale splatnost platební lhůtou = vystavení + N dní, takže
     * `due_date` nikdy nepředchází `issue_date`. Pokud tedy due_date < issue_date,
     * jde téměř jistě o záměnu → vrátíme prohozenou dvojici. DUZP (tax_date) se NETÝKÁ.
     *
     * Vrací `['issue_date' => …, 'due_date' => …]` s prohozenými hodnotami, nebo null
     * když není co opravovat (chybí jedno z dat, nejsou validní ISO, nebo už sedí pořadí).
     *
     * @param array<string,mixed> $data
     * @return array{issue_date:string, due_date:string}|null
     */
    public static function fixSwappedIssueDueDates(array $data): ?array
    {
        $issue = (string) ($data['issue_date'] ?? '');
        $due   = (string) ($data['due_date'] ?? '');
        $iso = static fn (string $d): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
        if (!$iso($issue) || !$iso($due)) {
            return null; // bez dvou validních dat není co bezpečně prohazovat
        }
        if ($due >= $issue) {
            return null; // pořadí sedí (ISO datum lze porovnat lexikograficky)
        }
        return ['issue_date' => $due, 'due_date' => $issue];
    }

    /**
     * Dodavatel je neplátce DPH (→ žádný nárok na odpočet)?
     * Výsledek z registru má přednost před signálem z dokladu.
     *
     * @param array<string,mixed> $vendorData
     */
    public static function isVendorNonPayer(?bool $resolvedIsVatPayer, array $vendorData): bool
    {
        return self::resolveVendorVatPayer($resolvedIsVatPayer, $vendorData) === false;
    }

    public static function resolveVendorVatPayer(?bool $resolvedIsVatPayer, array $vendorData): ?bool
    {
        return $resolvedIsVatPayer
            ?? (isset($vendorData['is_vat_payer']) ? (bool) $vendorData['is_vat_payer'] : null);
    }

    public static function hasExplicitDocumentVat(array $data): bool
    {
        if (!isset($data['total_without_vat'], $data['total_with_vat'])) {
            return false;
        }
        $base = abs((float) $data['total_without_vat']);
        $gross = abs((float) $data['total_with_vat']);
        if ($base <= 0.0 || $gross <= $base) {
            return false;
        }
        $tolerance = PurchaseVatRecapSeeder::toleranceFor((string) ($data['currency'] ?? 'CZK'));
        $recapBase = 0.0;
        $recapVat = 0.0;
        foreach ((array) ($data['vat_recap'] ?? []) as $row) {
            if (!is_array($row) || !isset($row['base'], $row['vat'], $row['rate'])) {
                continue;
            }
            if (abs((float) $row['vat']) > 0.0 && (float) $row['rate'] <= 0.0) {
                return false;
            }
            $recapBase += abs((float) $row['base']);
            $recapVat += abs((float) $row['vat']);
        }
        if ($recapVat > 0.0 && abs($recapBase - $base) <= $tolerance && abs($recapBase + $recapVat - $gross) <= $tolerance) {
            return true;
        }
        if (!empty($data['unit_prices_include_vat'])) {
            return false;
        }
        $lineBase = 0.0;
        $lineVat = 0.0;
        foreach ((array) ($data['items'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $amount = isset($row['line_total_without_vat'])
                ? (float) $row['line_total_without_vat']
                : round((float) ($row['quantity'] ?? 0) * (float) ($row['unit_price_without_vat'] ?? 0), 2);
            $lineBase += $amount;
            $lineVat += round($amount * (float) ($row['vat_rate'] ?? 0) / 100, 2);
        }
        return abs($lineVat) > 0.0
            && abs(abs($lineBase) - $base) <= $tolerance
            && abs(abs($lineVat) - ($gross - $base)) <= $tolerance;
    }

    /**
     * Když má doklad JEDINOU sazbu DPH a součet řádků (qty×cena po zaokrouhlení) se o haléře
     * rozchází se základem daně z REKAPITULACE dokladu (`total_without_vat` z AI), nahradí
     * řádky jediným řádkem `1 ks × stated_base`. Tím základ/daň/celkem přesně odpovídají
     * rekapitulaci dokladu a odpadne haléřové „zaokrouhlení" z per-řádkového driftu —
     * typicky čerpačka, kde AI přepočítá cenu/litr z brutto na netto a qty×netto
     * neround-tripuje (34,29 × 33,71 = 1 155,92 vs rekapitulace 1 155,94).
     *
     * Slučuje se jen JEDEN řádek (cena/litr × množství). Víc řádků se neslučuje nikdy: drift
     * tam bývá v dokladu samém (e-shop uvádí součet řádků 192,05 a celkem 192,08) a sloučení
     * by všechny položky nahradilo jedinou s popisem první z nich. Řádky zůstanou a haléře
     * dorovná zaokrouhlení ({@see applyRoundingFromPdfTotal}).
     *
     * Vrací nové `$items` (1 řádek) nebo `null` (neslučovat — víc řádků, víc sazeb, dobropis,
     * chybějící/0 základ, přesná shoda, nebo příliš velký rozdíl = jiný problém).
     *
     * @param list<array{description?:string, quantity:float|int, unit?:string, unit_price_without_vat:float|int, vat_rate_id:int, order_index?:int}> $items
     * @param array<string,mixed> $data
     * @return list<array{description:string, quantity:float, unit:string, unit_price_without_vat:float, vat_rate_id:int, order_index:int}>|null
     */
    public static function collapseToSummaryBaseLine(array $items, array $data, bool $isCredit): ?array
    {
        if ($isCredit || count($items) !== 1) {
            return null; // dobropisy neslučujeme (znaménka), víc řádků ani prázdné taky ne
        }
        // Jen jedna sazba DPH (jinak by jeden řádek nešel namapovat na rekapitulaci).
        $rateIds = array_values(array_unique(array_map(static fn ($i) => (int) $i['vat_rate_id'], $items)));
        if (count($rateIds) !== 1) {
            return null;
        }
        $aiBase = isset($data['total_without_vat']) ? (float) $data['total_without_vat'] : null;
        if ($aiBase === null || $aiBase <= 0.0) {
            return null; // bez rekapitulačního základu nemáme co dosadit
        }
        $sumBase = 0.0;
        foreach ($items as $it) {
            $sumBase += round((float) $it['quantity'] * (float) $it['unit_price_without_vat'], 2);
        }
        $diff = abs(round($sumBase, 2) - round($aiBase, 2));
        // Slučujeme jen haléřový drift: > 0 a do ~1 Kč. Větší rozdíl = jiný problém
        // (chybné řádky) → řeší maybeFlagTotalsMismatch, řádky ponecháme.
        if ($diff <= 0.0 || $diff > 1.0) {
            return null;
        }
        return [[
            'description'            => (string) ($items[0]['description'] ?? ''),
            'quantity'               => 1.0,
            'unit'                   => 'ks',
            'unit_price_without_vat' => round($aiBase, 2),
            'vat_rate_id'            => (int) $items[0]['vat_rate_id'],
            'order_index'            => 0,
        ]];
    }

    /**
     * Opraví sazbu v rekapitulaci, kterou doklad uvádí KÓDEM místo procenta.
     *
     * Velkoobchodní účtenky (ověřeno na Makru) tisknou rekapitulaci takhle:
     *
     *   23= 12,0   3 663,21   439,59
     *    6= 21,0   1 757,00   368,97
     *
     * `23` a `6` jsou interní kódy sazeb prodejce, procento stojí až za rovnítkem.
     * Model opíše první číslo ve sloupci „sazba", takže do `vat_recap` dorazí 23 % a 6 %
     * — sazby, které v tuzemsku neexistují. Každý čtenář rekapitulace takový řádek
     * zahodí a doklad se založí z položek; u účtenky s cenami BEZ daně tím zmizí celá
     * daň a zůstane doklad s nulovým DPH (ověřeno: 6 228,77 Kč se naimportovalo jako
     * 5 420,21 Kč). Na modelu to nezávisí — Haiku i Sonnet čtou čísla správně a shodně
     * sáhnou po kódu, takže retry na silnější model to neřeší.
     *
     * Rekapitulace ale sazbu nese DVAKRÁT: jako popisek a jako podíl daně k základu.
     * Když popisek neodpovídá žádné platné tuzemské sazbě, vezme se podíl — a použije
     * se JEN tehdy, když sedne na sazbu z číselníku. Jinak řádek zůstane, jak přišel:
     * cizí sazba (německých 19 %) i nesmyslný podíl mají propadnout do kontroly, ne se
     * tady zahladit odhadem.
     *
     * Týž kód ale stojí i u POLOŽEK — sloupec sazby na řádku je tátáž tabulka. Sama
     * oprava rekapitulace proto doklad z Makra ještě nespasí: {@see recapOnlyRates}
     * se ho nechytí (účtenka jednotkové ceny UVÁDÍ), {@see singleRateConsistentRecap}
     * taky ne (dvě sazby), řádky spadnou přes {@see matchVatRateId} na zástupnou nulu —
     * a {@see PurchaseVatRecapSeeder::computedRecap()} nad samou nulou vrátí prázdno,
     * takže ani seeder nemá co s rekapitulací spárovat a daň na dokladu zůstane nula.
     * Dopočtený převod kód→procento se proto propisuje i do `items`, a to jen pro kódy,
     * které se právě prokázaly v rekapitulaci — ne odhadem podle čísla na řádku.
     *
     * @param array<string,mixed> $data
     * @param callable(float):?float $resolveRate procento z číselníku, nebo null když sazba neexistuje
     * @return array<string,mixed>
     */
    public static function repairedRateCodes(array $data, callable $resolveRate, ?LoggerInterface $logger = null): array
    {
        if (!isset($data['vat_recap']) || !is_array($data['vat_recap'])) {
            return $data;
        }
        /** @var array<string,float|null> $byCode kód ze sloupce „sazba" => procento z číselníku (null = kód vyšel dvakrát jinak) */
        $byCode = [];
        foreach ($data['vat_recap'] as $i => $row) {
            if (!is_array($row) || !isset($row['rate'], $row['base'], $row['vat'])) {
                continue;
            }
            $rate = abs((float) $row['rate']);
            $base = abs((float) $row['base']);
            $vat  = abs((float) $row['vat']);
            // Bez daně nebo bez základu není z čeho podíl počítat; osvobozený řádek
            // (0 %) je navíc legitimní a opravovat se nemá.
            if ($rate <= 0.0 || $base <= 0.0 || $vat <= 0.0) {
                continue;
            }
            if ($resolveRate($rate) !== null) {
                continue; // sazba existuje → doklad ji uvádí procentem, nic neřešíme
            }
            $derived = $resolveRate(round($vat / $base * 100, 2));
            if ($derived === null) {
                continue;
            }
            $data['vat_recap'][$i]['rate'] = $derived;
            $key = number_format($rate, 2, '.', '');
            if (!array_key_exists($key, $byCode)) {
                $byCode[$key] = $derived;
            } elseif ($byCode[$key] !== $derived) {
                $byCode[$key] = null; // týž kód u dvou různých sazeb — na řádky ho použít nelze
            }
            $logger?->info('AI extractor: sazba v rekapitulaci byla kód, dopočtena z podílu', [
                'stated_rate'   => $rate,
                'resolved_rate' => $derived,
                'base'          => $base,
                'vat'           => $vat,
            ]);
        }
        if ($byCode === [] || !isset($data['items']) || !is_array($data['items'])) {
            return $data;
        }
        // Klíč v mapě je z definice sazba, kterou číselník NEZNÁ (jinak by se řádek
        // rekapitulace vůbec neopravoval), takže platnou sazbu na položce nemá čím trefit.
        foreach ($data['items'] as $i => $line) {
            if (!is_array($line) || !isset($line['vat_rate'])) {
                continue;
            }
            $rate = abs((float) $line['vat_rate']);
            if ($rate <= 0.0) {
                continue;
            }
            $mapped = $byCode[number_format($rate, 2, '.', '')] ?? null;
            if ($mapped === null) {
                continue;
            }
            $data['items'][$i]['vat_rate'] = $mapped;
            $logger?->info('AI extractor: sazba položky byla kód, převedena dle rekapitulace', [
                'stated_rate'   => $rate,
                'resolved_rate' => $mapped,
                'item_index'    => $i,
            ]);
        }

        return $data;
    }

    /**
     * Doklad s JEDNOSAZBOVOU rekapitulací DPH, která je VNITŘNĚ KONZISTENTNÍ se
     * základem i celkem na dokladu, je podle § 73 odst. 6 / § 30 / § 100 ZDPH
     * AUTORITATIVNÍ — eviduje se tak, jak je, nepřepočítává se z jednotkových cen.
     *
     * Vrací `['rate'=>, 'base'=>, 'vat'=>]` (kladné hodnoty z dokladu) nebo null,
     * když rekapitulace chybí, je vícesazbová, nulová, nebo NESEDÍ na uvedený
     * základ/celkem (pak jí nedůvěřujeme → standardní tok + kontrolní varování).
     *
     * @param array<string,mixed> $data
     * @return array{rate:float,base:float,vat:float}|null
     */
    public static function singleRateConsistentRecap(array $data): ?array
    {
        if (!isset($data['vat_recap']) || !is_array($data['vat_recap'])) {
            return null;
        }
        $rates = [];
        foreach ($data['vat_recap'] as $r) {
            if (!is_array($r) || !isset($r['rate'], $r['base'], $r['vat'])) {
                continue;
            }
            $rate = abs((float) $r['rate']);
            if ($rate <= 0.0) {
                continue; // 0 % / osvobozeno tímto pinem neřešíme
            }
            $base = abs((float) $r['base']);
            $vat  = abs((float) $r['vat']);
            if ($base <= 0.0 && $vat <= 0.0) {
                continue; // prázdný řádek rekapitulace (AI často vrátí šablonu 12 %/21 % i s nulami)
            }
            $rates[] = ['rate' => $rate, 'base' => $base, 'vat' => $vat];
        }
        if (count($rates) !== 1) {
            return null; // jen jednosazbové; vícesazbové řeší PurchaseVatRecapSeeder
        }
        $recap = $rates[0];
        if ($recap['base'] <= 0.0) {
            return null;
        }
        $tol = PurchaseVatRecapSeeder::toleranceFor((string) ($data['currency'] ?? 'CZK'));
        // Konzistence se součty na dokladu (pokud je doklad uvádí).
        $statedBase    = isset($data['total_without_vat']) ? abs((float) $data['total_without_vat']) : null;
        $statedWithVat = isset($data['total_with_vat']) ? abs((float) $data['total_with_vat']) : null;
        if ($statedBase !== null && abs($recap['base'] - $statedBase) > $tol) {
            return null; // rekapitulační základ nesedí na uvedený základ → nedůvěřuj
        }
        if ($statedWithVat !== null && abs(($recap['base'] + $recap['vat']) - $statedWithVat) > $tol) {
            return null; // základ + DPH nesedí na celkem → rekapitulace není konzistentní
        }
        return $recap;
    }

    /**
     * Když má doklad konzistentní jednosazbovou rekapitulaci DPH a součet řádků se
     * od jejího základu VÝRAZNĚ liší (typicky účtenka za PHM, kde „cena/litr" je
     * reálně brutto, i když AI tvrdí `unit_price_without_vat`: 74,81 l × 35,90 =
     * 2 685,68 ≈ CELKEM s DPH, ne základ 2 219,59), nahradí řádky jediným řádkem
     * `1 ks × základ z rekapitulace`. Per-řádkový dopočet by jinak přidal DPH navrch
     * (→ 3 249,67) nebo umělé zaokrouhlení. DPH pak připne {@see seedVatOverridesFromDocument}.
     *
     * Na rozdíl od {@see collapseToSummaryBaseLine} (haléřový drift do 1 Kč) řeší
     * VELKÝ rozdíl — ale jen pod ochranou konzistentní rekapitulace (jinak null,
     * ať se „úplně mimo" řádky vyřeší standardním mismatch varováním).
     *
     * Vrací nové `$items` (1 řádek) nebo null (neslučovat).
     *
     * @param list<array{description?:string, quantity:float|int, unit?:string, unit_price_without_vat:float|int, vat_rate_id:int, order_index?:int}> $items
     * @param array<string,mixed> $data
     * @return list<array{description:string, quantity:float, unit:string, unit_price_without_vat:float, vat_rate_id:int, order_index:int}>|null
     */
    /**
     * Sjednotí množství a jednotkovou cenu řádku, když doklad uvádí explicitní řádkovou
     * částku BEZ DPH (`line_total_without_vat` — sloupec „Částka"/„Celkem bez DPH"/„Základ")
     * a součin `qty × unit_price` jí neodpovídá. Typicky autoservisy (NC Auto / BMW), kde
     * „Cena" není jednotková cena k násobení množstvím (AW 8,29 × 1 980 ≠ částka 1 980).
     * V takovém případě vezmeme řádkovou částku jako pravdu → `1 ks × částka`; jinak řádek
     * ponecháme beze změny (qty × cena už sedí, nebo doklad částku neuvádí).
     *
     * Záporná částka (sleva/storno řádek u běžné faktury) se zachová se znaménkem.
     *
     * Snapujeme při JAKÉMKOLI nesouladu (po zaokrouhlení na 2 des. místa), ne až nad
     * tolerancí — řádková částka na dokladu je autoritativní a i haléřový per-řádkový
     * drift by jinak rozhodil součet řádků vůči základu z rekapitulace a spustil
     * sloučení na jediný řádek ({@see collapseToSummaryBaseLine}). U korektní faktury,
     * kde qty×cena přesně sedí na řádkovou částku, k žádné změně nedojde.
     *
     * @return array{0: float, 1: float} [quantity, unit_price_without_vat]
     */
    public static function reconcileLineAmount(float $qty, float $unitPrice, mixed $lineTotal): array
    {
        if (!is_numeric($lineTotal)) {
            return [$qty, $unitPrice];
        }
        $lineTotal = (float) $lineTotal;
        if ($lineTotal === 0.0) {
            return [$qty, $unitPrice]; // 0 částka → nic spolehlivého k dosazení
        }
        if (round($qty * $unitPrice, 2) !== round($lineTotal, 2)) {
            // Doklad vytiskl jednotkovou cenu zaokrouhlenou na haléře (víčka 0,01 EUR
            // místo 0,0108 × 250 000 ks). Přesná cena z řádkové částky se od vytištěné
            // liší méně než o půl haléře → množství zůstane a dosadí se přesná cena.
            if ($qty != 0.0) {
                $exact = UnitPricePrecision::normalize($lineTotal / $qty);
                if (abs($exact - $unitPrice) < 0.005 && round($qty * $exact, 2) === round($lineTotal, 2)) {
                    return [$qty, $exact];
                }
            }
            return [1.0, $lineTotal];
        }
        return [$qty, $unitPrice];
    }

    /** Řádek AI extrakce s nulovou částkou (qty × cena i případná řádková částka). */
    public static function isZeroAmountLine(mixed $line): bool
    {
        if (!is_array($line)) {
            return true;
        }
        $lineTotal = $line['line_total_without_vat'] ?? null;
        if (is_numeric($lineTotal) && round((float) $lineTotal, 2) !== 0.0) {
            return false;
        }
        return round((float) ($line['quantity'] ?? 0) * (float) ($line['unit_price_without_vat'] ?? 0), 2) === 0.0;
    }

    /**
     * Rozpozná doklad, jehož řádkové ceny jsou ve skutečnosti BRUTTO (včetně DPH),
     * i když je AI extrakce označila jako ceny bez DPH (`unit_prices_include_vat=false`).
     * Tell-tale: existuje konzistentní jednosazbová rekapitulace DPH a součet řádků
     * (Σ qty × cena) se shoduje s CELKEM s DPH (= základ + daň z rekapitulace), NE
     * se základem. Typicky e-shopy se sloupcem „Cena celkem s DPH" (pneu, drogerie…),
     * kde je „Jed. cena" také brutto.
     *
     * Pokud vrátí true, je správné řádky PONECHAT a fakturu vést v režimu „ceny s DPH"
     * (DPH shora koeficientem, § 37 ZDPH; přesnou rekapitulaci § 73 připne seeder) —
     * na rozdíl od {@see authoritativeRecapBaseLine}, který slučuje na jediný základový
     * řádek a zahodil by itemizaci. Volá se proto jen pro VÍCEŘÁDKOVÉ doklady; jednořádkový
     * sloučí authoritativeRecapBaseLine (čistší než 1 brutto řádek + dorovnání).
     *
     * @param list<array{quantity:float|int, unit_price_without_vat:float|int, vat_rate_id:int}> $items
     * @param array<string,mixed> $data
     */
    public static function linesAreGrossSingleRate(array $items, array $data, bool $isCredit): bool
    {
        if ($isCredit || count($items) === 0) {
            return false;
        }
        $recap = self::singleRateConsistentRecap($data);
        if ($recap === null) {
            return false;
        }
        $sumLines = 0.0;
        foreach ($items as $it) {
            $sumLines += round((float) $it['quantity'] * (float) $it['unit_price_without_vat'], 2);
        }
        $sumLines = round($sumLines, 2);
        $tol   = PurchaseVatRecapSeeder::toleranceFor((string) ($data['currency'] ?? 'CZK'));
        $gross = round($recap['base'] + $recap['vat'], 2);
        // Řádky odpovídají CELKEM s DPH (brutto) a NE základu (jinak jsou už netto → nech být).
        return abs($sumLines - $gross) <= $tol && abs($sumLines - round($recap['base'], 2)) > $tol;
    }

    /**
     * Issue #8 — doklad BEZ jednotkových cen se zakládá ze souhrnné daňové rekapitulace.
     * Vrací sazby z `vat_recap` (kladné, jedna položka na sazbu), ze kterých volající
     * složí řádky `1 ks × základ daně`; nebo null, když se tahle cesta nemá použít.
     *
     * Spouští se ZÁMĚRNĚ jen na EXPLICITNÍ signál z dokladu (`unit_prices_stated === false`,
     * viz {@see InvoiceExtractionPrompt}) — chybějící/`true`/`null` hodnota nechává dnešní
     * tok beze změny, aby doklady s normálními položkami nepřišly o rozpad na položky.
     * Rekonstrukce položek je tu horší volba než jejich absence: jednotková cena, kterou
     * doklad neuvádí, vzniká dělením částky množstvím a u dokladu s předslevovými
     * i poslevovými sloupci vyjde ze špatných čísel.
     *
     * Duplicitní řádek téže sazby (doklad má „21 %" i „Celkem 21 %") se ignoruje —
     * platí PRVNÍ výskyt, sčítat by znamenalo započítat základ dvakrát.
     *
     * @param array<string,mixed> $data
     * @return list<array{rate:float,base:float,vat:float}>|null
     */
    public static function recapOnlyRates(array $data, bool $isCredit): ?array
    {
        if ($isCredit) {
            return null; // dobropisy neslučujeme (znaménka)
        }
        if (!array_key_exists('unit_prices_stated', $data) || $data['unit_prices_stated'] !== false) {
            return null; // doklad jednotkové ceny uvádí (nebo to AI neposoudila) → dnešní tok
        }
        if (!isset($data['vat_recap']) || !is_array($data['vat_recap'])) {
            return null;
        }
        $byRate = [];
        foreach ($data['vat_recap'] as $r) {
            if (!is_array($r) || !isset($r['rate'], $r['base'], $r['vat'])) {
                continue;
            }
            $rate = abs((float) $r['rate']);
            $base = abs((float) $r['base']);
            if ($rate <= 0.0 || $base <= 0.0) {
                continue; // 0 % / osvobozeno / prázdný řádek šablony
            }
            $key = number_format($rate, 2, '.', '');
            if (isset($byRate[$key])) {
                continue;
            }
            $byRate[$key] = ['rate' => $rate, 'base' => $base, 'vat' => abs((float) $r['vat'])];
        }
        if ($byRate === []) {
            return null; // bez rekapitulace není z čeho doklad složit → dnešní tok
        }
        return array_values($byRate);
    }

    public static function recapMatchedItems(array $data, bool $isCredit): ?array
    {
        $rates = self::recapOnlyRates($data, $isCredit);
        if ($rates === null || empty($data['items']) || !empty($data['unit_prices_include_vat'])
            || !isset($data['total_without_vat'], $data['total_with_vat'])) {
            return null;
        }
        $byRate = [];
        foreach ($rates as $rate) {
            $byRate[number_format($rate['rate'], 2, '.', '')] = $rate;
        }
        foreach ($data['vat_recap'] as $row) {
            if (is_array($row) && isset($row['rate'], $row['base'], $row['vat'])
                && (float) $row['rate'] === 0.0 && (float) $row['base'] > 0.0) {
                $byRate['0.00'] ??= ['rate' => 0.0, 'base' => (float) $row['base'], 'vat' => (float) $row['vat']];
            }
        }
        $tolerance = PurchaseVatRecapSeeder::toleranceFor((string) ($data['currency'] ?? 'CZK'));
        $recapBase = array_sum(array_column($byRate, 'base'));
        $recapVat = array_sum(array_column($byRate, 'vat'));
        if (abs($recapBase - (float) $data['total_without_vat']) > $tolerance
            || abs($recapBase + $recapVat - (float) $data['total_with_vat']) > $tolerance) {
            return null;
        }
        $lineTotals = [];
        $items = [];
        foreach ($data['items'] as $line) {
            if (!is_array($line) || !isset($line['line_total_without_vat'], $line['vat_rate'])
                || !is_numeric($line['line_total_without_vat']) || !is_numeric($line['vat_rate'])) {
                return null;
            }
            $amount = (float) $line['line_total_without_vat'];
            if ($amount === 0.0) {
                continue;
            }
            $rate = (float) $line['vat_rate'];
            $key = number_format($rate, 2, '.', '');
            if (!isset($byRate[$key])) {
                return null;
            }
            $lineTotals[$key]['base'] = ($lineTotals[$key]['base'] ?? 0.0) + $amount;
            $lineTotals[$key]['vat'] = ($lineTotals[$key]['vat'] ?? 0.0) + round($amount * $rate / 100, 2);
            $items[] = array_replace($line, ['quantity' => 1.0, 'unit' => 'ks', 'unit_price_without_vat' => $amount]);
        }
        foreach ($byRate as $key => $recap) {
            if (!isset($lineTotals[$key])
                || abs($lineTotals[$key]['base'] - $recap['base']) > $tolerance
                || abs($lineTotals[$key]['vat'] - $recap['vat']) > $tolerance) {
                return null;
            }
        }
        return $items !== [] ? $items : null;
    }

    /**
     * Popis řádku odvozeného z rekapitulace. Za obecný text ještě připojíme názvy
     * původních plnění dané sazby — částky z nich nebereme (proto se doklad zakládá
     * z rekapitulace), ale TEXT je jediné, co o povaze plnění zbylo. Bez něj by
     * doklad přišel o rozpoznání PHM v knize jízd ({@see \MyInvoice\Service\Logbook\Fuel\SummaryFuelParser})
     * i o auto-klasifikaci nákladu podle popisu.
     *
     * @param array<string,mixed> $data
     */
    private static function recapLineDescription(float $rate, array $data): string
    {
        $base = sprintf('Plnění dle daňové rekapitulace dokladu — sazba DPH %g %%', $rate);

        $names = [];
        foreach ((array) ($data['items'] ?? []) as $line) {
            if (!is_array($line)) {
                continue;
            }
            if (abs((float) ($line['vat_rate'] ?? -1)) !== $rate) {
                continue;
            }
            $desc = trim((string) ($line['description'] ?? ''));
            if ($desc !== '' && !in_array($desc, $names, true)) {
                $names[] = $desc;
            }
        }
        if ($names === []) {
            return $base;
        }
        return $base . ' (' . self::joinedNames($names) . ')';
    }

    /** @param list<string> $names */
    private static function joinedNames(array $names): string
    {
        $joined = implode(', ', $names);
        if (mb_strlen($joined) > 300) {
            $joined = mb_substr($joined, 0, 297) . '…';
        }
        return $joined;
    }

    /**
     * Načtení dokladu bez položek (jednorázová volba při nahrání k vytěžení): řádky téže
     * sazby DPH sečte do jednoho řádku `1 ks × součet`. Součet bere řádkové částky
     * zaokrouhlené na haléře stejně jako výpočet dokladu, takže základ, daň i celkem
     * zůstávají jako u rozpisu. Popis drží názvy sloučených plnění, podle nich se dál
     * rozpoznává PHM i druh nákladu.
     *
     * Odpočet zdaněné zálohy (záporný řádek se sazbou, viz {@see InvoiceExtractionPrompt})
     * zůstává samostatným řádkem, jako bez volby. Sleva se do řádku své sazby započte.
     * Skupina, která se sečte na nulu, odpadne, pokud nějaká nenulová zbude.
     *
     * @param list<array<string,mixed>> $items řádky po převodu z AI (s `vat_rate_id`)
     * @return list<array<string,mixed>>
     */
    public static function summaryLinesByRate(array $items, bool $isCredit): array
    {
        /** @var array<string, list<array<string,mixed>>> $groups */
        $groups = [];
        foreach (array_values($items) as $i => $item) {
            $amount = round((float) ($item['quantity'] ?? 0) * (float) ($item['unit_price_without_vat'] ?? 0), 2);
            $key = !$isCredit && $amount < 0.0 && self::isAdvanceDeductionText((string) ($item['description'] ?? ''))
                ? 'advance-' . $i
                : 'rate-' . (int) ($item['vat_rate_id'] ?? 0);
            $groups[$key][] = $item;
        }

        $lines = [];
        foreach ($groups as $group) {
            if (count($group) === 1) {
                $lines[] = $group[0];
                continue;
            }
            $sum = 0.0;
            $names = [];
            foreach ($group as $item) {
                $sum += round((float) ($item['quantity'] ?? 0) * (float) ($item['unit_price_without_vat'] ?? 0), 2);
                $desc = trim((string) ($item['description'] ?? ''));
                if ($desc !== '' && !in_array($desc, $names, true)) {
                    $names[] = $desc;
                }
            }
            $sum = round($sum, 2);
            $accrualFrom = array_unique(array_map(static fn (array $it): ?string => $it['accrual_from'] ?? null, $group));
            $accrualTo = array_unique(array_map(static fn (array $it): ?string => $it['accrual_to'] ?? null, $group));
            $lines[] = [
                'description'            => self::joinedNames($names),
                'quantity'               => $isCredit ? -1.0 : 1.0,
                'unit'                   => 'ks',
                'unit_price_without_vat' => $isCredit ? -$sum : $sum,
                'vat_rate_id'            => $group[0]['vat_rate_id'] ?? null,
                'order_index'            => 0,
                // Období plnění přežije jen tehdy, když ho sdílejí všechny sloučené řádky.
                'accrual_from'           => count($accrualFrom) === 1 ? reset($accrualFrom) : null,
                'accrual_to'             => count($accrualTo) === 1 ? reset($accrualTo) : null,
                'seller_item_code'       => null,
                'item_ean'               => null,
                'intrastat_cn8_code'     => null,
                'intrastat_country_of_origin' => null,
            ];
        }

        $nonZero = array_values(array_filter(
            $lines,
            static fn (array $l): bool => round((float) $l['quantity'] * (float) $l['unit_price_without_vat'], 2) !== 0.0,
        ));
        $lines = $nonZero !== [] ? $nonZero : $lines;
        foreach ($lines as $idx => &$line) {
            $line['order_index'] = $idx;
        }
        unset($line);
        return $lines;
    }

    /** Text řádku odpočtu zálohy (záloha, proforma, daňový doklad k platbě). */
    private static function isAdvanceDeductionText(string $text): bool
    {
        return preg_match('/z[aá]loh|proform|advance|prepayment|da[nň]ov\S* doklad k (p[rř]ijat\S* )?platb/iu', $text) === 1;
    }

    public static function authoritativeRecapBaseLine(array $items, array $data, bool $isCredit): ?array
    {
        if ($isCredit || count($items) === 0) {
            return null; // dobropisy neslučujeme (znaménka), prázdné nic
        }
        $recap = self::singleRateConsistentRecap($data);
        if ($recap === null) {
            return null;
        }
        // Jen když se řádky od rekapitulačního základu opravdu liší (jinak ponech
        // detailní řádky — haléřový drift dořeší collapseToSummaryBaseLine / seeder).
        $sumLineBase = 0.0;
        foreach ($items as $it) {
            $sumLineBase += round((float) $it['quantity'] * (float) $it['unit_price_without_vat'], 2);
        }
        $tol = PurchaseVatRecapSeeder::toleranceFor((string) ($data['currency'] ?? 'CZK'));
        if (abs(round($sumLineBase, 2) - round($recap['base'], 2)) <= $tol) {
            return null;
        }
        return [[
            'description'            => (string) ($items[0]['description'] ?? ''),
            'quantity'               => 1.0,
            'unit'                   => 'ks',
            'unit_price_without_vat' => round($recap['base'], 2),
            'vat_rate_id'            => (int) $items[0]['vat_rate_id'],
            'order_index'            => 0,
        ]];
    }

    private function maybeFlagTotalsMismatch(int $invoiceId, int $supplierId, array $data, array $items, bool $pricesIncludeVat = false): void
    {
        // AI JSON může pole vynechat / nastavit null. Po `??` máme float|null.
        // Sanity check porovnává součet řádků (qty × cena) s odpovídajícím AI totalem:
        //  - režim ZDOLA (default): ceny řádků jsou bez DPH → reference = total_without_vat.
        //  - režim SHORA (účtenky): ceny řádků jsou S DPH → reference = total_with_vat.
        // Žádný přepočet `total_with_vat / 1.21` (u multi-rate by dělal false positive).
        // Pokud AI příslušný total nevrátí, kontrolu přeskočíme.
        $rawTotal = $pricesIncludeVat
            ? ($data['total_with_vat'] ?? null)
            : ($data['total_without_vat'] ?? null);
        if ($rawTotal === null) return;
        $aiTotal = abs((float) $rawTotal);
        // Pro logging/diagnostiku si zapamatujeme i protější total (pokud existuje).
        $aiTotalWithVat = isset($data['total_with_vat']) ? abs((float) $data['total_with_vat']) : null;

        // Signed sum — respektuje znaménka u slev (qty nebo unit_price může být záporný)
        // i u dobropisů (kde extractor aplikoval `qty *= -1`). Pak abs() pro porovnání
        // s AI totalem, který je vždy kladný (per prompt).
        $signedSum = 0.0;
        foreach ($items as $it) {
            $signedSum += (float) ($it['quantity'] ?? 0) * (float) ($it['unit_price_without_vat'] ?? 0);
        }
        $itemsSum = round(abs($signedSum), 2);

        $reference = $aiTotal;
        if ($reference <= 0.0) return;

        $diff = abs($itemsSum - $reference);
        $relativeDiff = $diff / $reference;
        if ($relativeDiff <= 0.02) return; // pod 2 % = OK (zaokrouhlení, DPH rounding)

        // Heuristika: pokud items_sum > reference, AI nejspíš započítala subtotaly
        // jako další položky (typický pattern NC Auto), nebo má řádek se slevou
        // špatné znaménko. Pokud items_sum < reference, AI naopak nějaké položky
        // vynechala (vzácnější — chybějící strana 2 atd).
        $direction = $itemsSum > $reference ? 'vyšší než' : 'nižší než';

        $warning = sprintf(
            'Možná chyba AI extrakce: součet řádků bez DPH (%s) je %s AI-vrácený celkový základ daně bez DPH (%s) — rozdíl %.1f %%. '
                . 'Typická příčina: AI započítala mezisoučtové řádky ("Celkem", "Subtotal") jako další položky, '
                . 'nebo některý řádek (např. sleva) má špatné znaménko. '
                . 'Zkontroluj prosím řádky proti PDF před zaúčtováním.',
            number_format($itemsSum, 2, ',', ' '),
            $direction,
            number_format($reference, 2, ',', ' '),
            $relativeDiff * 100.0,
        );
        try {
            $this->repo->setExtractionWarning($invoiceId, $supplierId, $warning);
            $this->logger->warning('AI extractor: totals mismatch flagged', [
                'invoice_id' => $invoiceId,
                'items_sum' => $itemsSum,
                'ai_total_without_vat' => $aiTotal,
                'ai_total_with_vat' => $aiTotalWithVat,
                'relative_diff' => $relativeDiff,
            ]);
        } catch (\Throwable) {
            // Silent — extrakce už proběhla úspěšně, varování je jen "nice to have".
        }

        // Placeholder fallback pouze pro KATASTROFÁLNÍ mismatch (>50 %).
        // Práh úmyslně vysoký — drobné chyby (sleva se špatným znaménkem ~22 %)
        // nechceme zaměnit, uživateli stačí otočit znaménko v jednom řádku.
        //
        // Strategie: zachováme popisy řádků z AI extraktu (jsou typicky správně,
        // jen qty/ceny jsou špatně), jen vynulujeme jejich qty a unit_price. Přidáme
        // jako první řádek "KOREKCE" s AI totalem z "K úhradě" (které AI typicky čte
        // správně). Uživatel pak vidí seznam položek z PDF jako referenci, doplní
        // qty/ceny postupně a až součet sedí, smaže korekční řádek.
        if ($relativeDiff > 0.5 && $reference > 0.0 && !empty($items)) {
            try {
                $firstVatRateId = (int) ($items[0]['vat_rate_id'] ?? 0);
                $defaultVatRateId = $firstVatRateId > 0 ? $firstVatRateId : null;

                $placeholderItems = [];
                // Korekční řádek na začátku — drží správný total z "K úhradě"
                $placeholderItems[] = [
                    'description'            => 'KOREKCE: AI špatně přečetla položky. Doplňte qty/cenu k řádkům níže a tento řádek pak smažte.',
                    'quantity'               => 1.0,
                    'unit'                   => 'ks',
                    'unit_price_without_vat' => $reference,
                    'vat_rate_id'            => $defaultVatRateId,
                    'order_index'            => 0,
                ];
                // Zachováme AI popisy s vynulovanou qty/cenou — uživatel je vyplní
                foreach ($items as $idx => $aiItem) {
                    $desc = trim((string) ($aiItem['description'] ?? ''));
                    if ($desc === '') continue;
                    $placeholderItems[] = [
                        'description'            => $desc,
                        'item_kind'              => InvoiceItemKind::isText($aiItem) ? InvoiceItemKind::TEXT : InvoiceItemKind::STANDARD,
                        'quantity'               => 0.0,
                        'unit'                   => (string) ($aiItem['unit'] ?? 'ks'),
                        'unit_price_without_vat' => 0.0,
                        'vat_rate_id'            => (int) ($aiItem['vat_rate_id'] ?? 0) > 0
                            ? (int) $aiItem['vat_rate_id']
                            : $defaultVatRateId,
                        'order_index'            => $idx + 1,
                    ];
                }
                $this->repo->replaceItems($invoiceId, $placeholderItems);
                $this->calc->recompute($invoiceId);
                $this->logger->info('AI extractor: items nahrazeny korekcí + vynulovanými AI popisy kvůli katastrofálnímu mismatch', [
                    'invoice_id' => $invoiceId,
                    'relative_diff' => $relativeDiff,
                    'preserved_descriptions' => count($placeholderItems) - 1,
                ]);
            } catch (\Throwable $e) {
                $this->logger->warning('AI extractor: placeholder fallback selhal', [
                    'invoice_id' => $invoiceId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Transition draft → paid pokud AI detekovala 'already paid' indikátor v PDF.
     *
     * Skok rovnou z draftu do `paid` (přeskakuje 'received'/'booked') — faktura už je
     * historicky uzavřená, intermediate stavy nemají smysl. Selhání logujeme (ne silently),
     * aby debugování bylo viditelné.
     */
    /**
     * Zapíše formu úhrady vyčtenou AI (`payment.method`, migrace 1128).
     *
     * Klíčové pravidlo: zapisuje se se zdrojem 'ai', takže repository ji NEPUSTÍ přes
     * hodnotu nastavenou ručně ('manual') — účetní má vždycky poslední slovo. Když AI
     * formu na dokladu nenašla, vrací null a my nezapisujeme NIC (doklad si nechá default
     * nebo předvolbu dodavatele) — hádat formu úhrady je horší než ji neznat.
     *
     * @param array<string,mixed> $data
     */
    private function applyPaymentMethod(int $id, int $supplierId, array $data): void
    {
        $payment = is_array($data['payment'] ?? null) ? $data['payment'] : [];
        $method = PaymentMethods::normalizeNullable($payment['method'] ?? null);
        if ($method === null) {
            return;
        }
        // Nízká jistota = doklad formu nejspíš neuvádí a model ji dovodil (typicky
        // z bankovního spojení, což je přesně ta chyba, před kterou prompt varuje).
        // Radši nechat default a nechat účetní rozhodnout, než tiše přepnout na inkaso.
        $confidence = $payment['method_confidence'] ?? null;
        if (is_numeric($confidence) && (float) $confidence < 0.7) {
            return;
        }
        try {
            $this->repo->setPaymentMethod($id, $supplierId, $method, 'ai');
        } catch (\Throwable $e) {
            // Forma úhrady je „nice to have" — faktura je jinak naimportovaná správně.
            $this->logger->error('AI extractor: zápis payment_method selhal', [
                'purchase_invoice_id' => $id,
                'method'              => $method,
                'error'               => $e->getMessage(),
            ]);
        }
    }

    /** Sekce hlášení u dokladu, který je podle PDF uhrazený, ale zůstal konceptem. */
    public const PAID_PER_DOCUMENT_WARNING = 'Podle dokladu je faktura už uhrazená. Import ji nechal jako koncept, '
        . 'abyste ji mohli upravit; po kontrole ji označte jako uhrazenou.';

    /**
     * Účtenka zaplacená kartou, kterou si hned převezme kartové vypořádání: firma ho má
     * zapnuté a doklad nese kartu (forma úhrady s dostatečnou jistotou nebo koncovka karty).
     *
     * @param array<string,mixed> $data
     */
    private function isCardSettledReceipt(int $supplierId, array $data): bool
    {
        if ($this->cardAutomation === null || !$this->cardAutomation->enabledFor($supplierId)) {
            return false;
        }
        $payment = is_array($data['payment'] ?? null) ? $data['payment'] : [];
        $confidence = $payment['method_confidence'] ?? null;
        $byMethod = PaymentMethods::normalizeNullable($payment['method'] ?? null) === 'card'
            && !(is_numeric($confidence) && (float) $confidence < 0.7);
        $byCard = preg_match('/\d{4}\s*$/', (string) ($data['card_last4'] ?? '')) === 1;
        return $byMethod || $byCard;
    }

    private function markAlreadyPaid(int $id, int $supplierId): void
    {
        try {
            // Při přechodu z draft musí faktura získat varsymbol (interní číslo dokladu) —
            // ručně se to děje v TransitionPurchaseInvoiceStatusAction přes ensureVarsymbol().
            // Tady přímým UPDATE varsymbol nevygenerujeme, takže zavoláme repo metodu napřed.
            $this->repo->ensureVarsymbol($id, $supplierId);
            // Draft → paid přímý update (skip 'received' intermediate — faktura už existuje
            // v hotové stavu). UPDATE jen pokud aktuálně draft.
            $stmt = $this->db->pdo()->prepare(
                "UPDATE purchase_invoices SET status = 'paid', paid_at = COALESCE(paid_at, CURDATE())
                  WHERE id = ? AND supplier_id = ? AND status = 'draft'"
            );
            $stmt->execute([$id, $supplierId]);
            if ($stmt->rowCount() === 0) {
                $this->logger->warning('AI extractor: already_paid marking — UPDATE neaktualizoval žádný řádek (status už není draft?)', [
                    'invoice_id' => $id,
                    'supplier_id' => $supplierId,
                ]);
            } else {
                $this->logger->info('AI extractor: faktura označena jako paid podle PDF indikátoru', [
                    'invoice_id' => $id,
                ]);
            }
        } catch (\Throwable $e) {
            // Logujeme (ne silently) — pokud markAlreadyPaid selže, faktura zůstane jako
            // draft a uživatel ručně označí jako uhrazenou. To je správné fallback,
            // ale chceme vědět proč to selhalo (varsymbol konflikt, DB constraint atd).
            $this->logger->error('AI extractor: markAlreadyPaid selhal — faktura zůstane jako draft', [
                'invoice_id' => $id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Kurz pro non-CZK přijatou fakturu: kurz uvedený na tuzemském dokladu s DPH, jinak ČNB.
     *
     * Tuzemský plátce uvádí na dokladu v cizí měně daň v Kč a kurz, kterým ji přepočetl
     * (§ 4/8 a § 29/1/l ZDPH), a odpočet se uplatní ve výši daně z dokladu (§ 73/5).
     * Převzetím jeho kurzu sedí daň v Kč na haléř. U přenesení daňové povinnosti si daň
     * přepočítává odběratel sám, proto tam zůstává ČNB. ČNB bere DUZP, fallback vystavení;
     * CnbExchangeRateClient sám ustoupí na předchozí pracovní den.
     */
    private function applyCnbRate(int $id, int $supplierId, array $data, bool $reverseCharge = false): void
    {
        $currency = strtoupper((string) ($data['currency'] ?? 'CZK'));
        if ($currency === 'CZK' || $currency === '') return;
        $dateStr = (string) ($data['tax_date'] ?? $data['issue_date'] ?? '');
        if ($dateStr === '') return;
        try {
            $issueDate = new \DateTimeImmutable($dateStr);
        } catch (\Throwable) {
            return;
        }
        try {
            $result = $this->cnb->getRate($currency, $issueDate);
        } catch (\Throwable) {
            $result = null; // ČNB timeout / network — kurz z dokladu i tak platí
        }
        $cnbRate = is_array($result) && isset($result['rate']) ? (float) $result['rate'] : null;
        $documentRate = self::documentExchangeRate($data, $reverseCharge, $cnbRate);
        if ($documentRate === null && $cnbRate === null) return;
        try {
            $this->repo->setExchangeRate(
                $id,
                $documentRate ?? $cnbRate,
                $documentRate !== null ? $issueDate->format('Y-m-d') : (string) ($result['rate_date'] ?? $dateStr),
                $documentRate !== null ? 'import' : 'cnb',
                $supplierId,
            );
        } catch (\Throwable) {
            // Pokud setExchangeRate selže (race condition / schema mismatch), silent.
        }
    }

    /** Odchylka kurzu z dokladu od ČNB, nad kterou ho považujeme za chybně vyčtený. */
    public const DOCUMENT_RATE_MAX_DEVIATION = 0.10;

    /**
     * Kurz uvedený na dokladu, pokud se smí převzít: cizí měna, doklad s DPH bez přenesení
     * daňové povinnosti a kladný kurz nejvýš 10 % od ČNB (bez ČNB jen kladný). Jinak null.
     */
    public static function documentExchangeRate(array $data, bool $reverseCharge, ?float $cnbRate): ?float
    {
        $currency = strtoupper((string) ($data['currency'] ?? 'CZK'));
        if ($currency === 'CZK' || $currency === '' || $reverseCharge) {
            return null;
        }
        $raw = $data['exchange_rate'] ?? null;
        if (!is_int($raw) && !is_float($raw) && !(is_string($raw) && is_numeric($raw))) {
            return null;
        }
        $rate = round((float) $raw, 8);
        if ($rate <= 0.0 || !self::hasExplicitDocumentVat($data)) {
            return null;
        }
        if ($cnbRate !== null && $cnbRate > 0.0 && abs($rate - $cnbRate) / $cnbRate > self::DOCUMENT_RATE_MAX_DEVIATION) {
            return null;
        }
        return $rate;
    }

    /**
     * Detekce "slabého" výsledku AI extrakce, který by mohl benefitovat z retry
     * na silnější model. Vrací důvod (string) pokud je výsledek slabý, jinak null.
     *
     * Kritéria:
     *   1. `vendor.ic == tenant.ic` a `customer` chybí/nepoužitelný → AI zamíchala
     *      vendor↔customer a nemáme jak udělat swap-back.
     *   2. Σ items vs AI total_without_vat se liší o >50 % → AI buď halucinovala
     *      items, započítala subtotaly, nebo nečte sloupce správně. Sonnet
     *      typicky čte multi-column PDF mnohem přesněji.
     */
    private function detectWeakExtraction(array $data, ?string $tenantIc): ?string
    {
        // Check 1: vendor=tenant bez použitelného customer
        $vendorIc = $this->normalizeIc((string) ($data['vendor']['ic'] ?? ''));
        $customerIc = $this->normalizeIc((string) ($data['customer']['ic'] ?? ''));
        if ($tenantIc !== null && $vendorIc === $tenantIc) {
            if ($customerIc === null || $customerIc === $tenantIc) {
                return 'vendor_is_tenant_no_swap_target';
            }
        }

        // Check 2: items sum vs AI total — katastrofální mismatch.
        // Porovnáváme jen bez DPH proti bez DPH. Pokud AI nevrátila total_without_vat,
        // weak-detekci přeskočíme (radši falsy negative než false-positive auto-upgrade
        // u multi-rate faktur, kde by `total_with_vat / 1.21` byla nesmyslná).
        $aiTotal = isset($data['total_without_vat']) ? abs((float) $data['total_without_vat']) : 0.0;
        if ($aiTotal > 0.0 && !empty($data['items']) && is_array($data['items'])) {
            $signedSum = 0.0;
            foreach ($data['items'] as $it) {
                $signedSum += (float) ($it['quantity'] ?? 0) * (float) ($it['unit_price_without_vat'] ?? 0);
            }
            $itemsSum = abs(round($signedSum, 2));
            if ($itemsSum > 0.0) {
                $relativeDiff = abs($itemsSum - $aiTotal) / $aiTotal;
                if ($relativeDiff > 0.5) {
                    return 'catastrophic_items_mismatch';
                }
            }
        }

        return null;
    }

    private function accountingStart(int $supplierId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT COALESCE(s.accounting_starts_on, (
                SELECT MIN(ap.starts_on) FROM accounting_periods ap WHERE ap.supplier_id = s.id
            )) FROM supplier s WHERE s.id = ?'
        );
        $stmt->execute([$supplierId]);
        $start = $stmt->fetchColumn();
        return is_string($start) && IsoDate::isValid($start) ? $start : null;
    }

    /**
     * Limit §26/2 ZDP pro rok POŘÍZENÍ (default 80 000). Shodný zdroj i fallback jako
     * {@see \MyInvoice\Service\Accounting\Expense\ExpenseClassificationService} — limit se
     * mění, takže natvrdo nikde.
     */
    private function fixedAssetLimit(int $year): float
    {
        try {
            return (float) ($this->taxConstants->forYear($year)['fixed_asset_limit'] ?? 80000.0);
        } catch (\Throwable) {
            // Chybějící číselník nesmí shodit import — druh výdaje je jen návrh.
            return 80000.0;
        }
    }

    /**
     * Kurz pro přepočet ceny za kus na CZK při návrhu druhu nákladu (§26/2 ZDP). Práh majetku
     * je v korunách, doklad může být v cizí měně. Kurz bereme z ČNB k DUZP (fallback vystavení),
     * shodně s {@see applyCnbRate}. CZK doklad, chybějící datum nebo výpadek ČNB ⇒ 1,0 —
     * konzervativně: návrh je jen k potvrzení a v editoru se přepočte přesným kurzem dokladu.
     */
    private function classificationFxRate(array $data): float
    {
        $currency = strtoupper((string) ($data['currency'] ?? 'CZK'));
        if ($currency === 'CZK' || $currency === '') {
            return 1.0;
        }
        $dateStr = (string) ($data['tax_date'] ?? $data['issue_date'] ?? '');
        if ($dateStr === '') {
            return 1.0;
        }
        try {
            $result = $this->cnb->getRate($currency, new \DateTimeImmutable($dateStr));
        } catch (\Throwable) {
            return 1.0; // ČNB timeout / neplatné datum — návrh nesmí shodit import
        }
        $rate = is_array($result) && isset($result['rate']) ? (float) $result['rate'] : 0.0;
        return $rate > 0 ? $rate : 1.0;
    }

    private static function str(mixed $v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $s = trim($v);
        return $s === '' ? null : $s;
    }

    /**
     * Zero-pad na 8 míst (kanonický tvar IČO) — {@see \MyInvoice\Support\CompanyIdNormalizer}.
     * Bez toho AI extrakce u IČO začínajícího nulou vrátí jen 7 číslic a cross-tenant
     * guard níže legitimní doklad mylně odmítne (BUG 2, vendor bugreport 2026-08-06).
     */
    private function normalizeIc(string $ic): ?string
    {
        return \MyInvoice\Support\CompanyIdNormalizer::ic($ic);
    }

    private function resolveCurrencyId(string $code, int $supplierId): int
    {
        $code = strtoupper(trim($code)) ?: 'CZK';
        $pdo = $this->db->pdo();
        $stmt = $pdo->prepare(
            'SELECT id FROM currencies WHERE supplier_id = ? AND code = ? ORDER BY is_default DESC, id ASC LIMIT 1'
        );
        $stmt->execute([$supplierId, $code]);
        $id = $stmt->fetchColumn();
        if ($id !== false) return (int) $id;
        $pdo->prepare(
            'INSERT INTO currencies (supplier_id, code, label, symbol, name_cs, name_en, decimals, is_active, is_default)
             VALUES (?, ?, ?, ?, ?, ?, 2, 0, 0)'
        )->execute([$supplierId, $code, $code, $code, $code, $code]);
        return (int) $pdo->lastInsertId();
    }

    private function loadVatRateMap(): array
    {
        // vat_rates používá valid_from/valid_to (NULL = stále platné), ne is_active.
        // Pro AI mapování stačí aktuálně platné sazby (k dnešnímu datu).
        $today = date('Y-m-d');
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, rate_percent FROM vat_rates
              WHERE (valid_from IS NULL OR valid_from <= ?)
                AND (valid_to   IS NULL OR valid_to   >= ?)'
        );
        $stmt->execute([$today, $today]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) $map[(int) $r['id']] = (float) $r['rate_percent'];
        return $map;
    }

    /**
     * Napárování sazby přes SDÍLENÝ {@see \MyInvoice\Service\Vat\VatRateResolver}.
     *
     * Vlastní hledání „první shodné procento v mapě" tu bylo do sjednocení. Nefiltrovalo
     * na zemi ani na `is_reverse_charge`, takže nula mohla trefit reverse-charge sazbu
     * (CZ-0 i CZ-RC mají 0,00 a rozlišilo je jen pořadí řádků v tabulce) — a to je na
     * PŘIJATÉ straně přímo nárok na odpočet. Sazby se navíc načítaly k DNEŠKU, takže
     * doklad z roku 2022 se sazbou 15 % nenašel nic a spadl na náhradní nulu; resolver
     * má na to krok 2 (shoda mimo platnost) a procento se stejně snapshotuje na řádek.
     *
     * OSS se tu ZÁMĚRNĚ neřeší: je to režim pro plnění, které POSKYTUJEME, kdežto tenhle
     * extraktor zakládá PŘIJATOU fakturu. Prodejní stranu obsluhuje
     * {@see AiIssuedInvoiceExtractor}, a ta derivací prochází.
     */
    private function matchVatRateId(int $supplierId, float $rate, string $onDate): ?int
    {
        return $this->planner->resolveDomesticRate($supplierId, $rate, $onDate)->id;
    }

    /**
     * Naseeduje ruční rekapitulaci DPH (§ 73 ZDPH) z AI dat přes sdílený
     * {@see PurchaseVatRecapSeeder} (stejná logika jako ISDOC/Pohoda/iDoklad import).
     *
     * Zdroj cílové rekapitulace: explicitní AI `vat_recap` (po sazbách); fallback na
     * celkové součty řeší seeder u jednosazbového dokladu. Vrací varovný text (rozdíl
     * dokladu vs dopočtu nad tolerancí), který volající zapíše až po ostatních
     * varováních (aby se nepřepsal). Override + recompute provede seeder sám.
     */
    private function seedVatOverridesFromDocument(int $id, int $supplierId, array $data, bool $isCredit): ?string
    {
        $docByRate = [];
        if (isset($data['vat_recap']) && is_array($data['vat_recap'])) {
            foreach ($data['vat_recap'] as $r) {
                if (!is_array($r) || !isset($r['rate'], $r['base'], $r['vat'])) {
                    continue;
                }
                $rate = abs((float) $r['rate']);
                if ($rate <= 0.0) {
                    continue;
                }
                $docByRate[number_format($rate, 2, '.', '')] = [
                    'base' => abs((float) $r['base']),
                    'vat'  => abs((float) $r['vat']),
                ];
            }
        }

        return (new PurchaseVatRecapSeeder($this->repo, $this->calc, $this->logger))->seed(
            $id,
            $supplierId,
            $docByRate,
            (string) ($data['currency'] ?? 'CZK'),
            $isCredit,
            isset($data['total_without_vat']) ? abs((float) $data['total_without_vat']) : null,
            isset($data['total_with_vat']) ? abs((float) $data['total_with_vat']) : null,
        );
    }

    /**
     * Rounding kalkulace POST recompute. Porovná hodnotu z PDF "K úhradě"
     * s přesným součtem z items (= total_with_vat po `InvoiceMath::compute`).
     * Rozdíl < 1 Kč uloží jako rounding offset.
     *
     * Priorita zdroje "K úhradě":
     *   1) `data.total_with_vat_rounded` — explicitní pole, AI ho vyplní pokud
     *      PDF má dvě hodnoty (sum items vs. K úhradě jiná čísla)
     *   2) `data.total_with_vat` — fallback, mnoho AI extracts vrátí "K úhradě"
     *      jako total_with_vat bez explicitního rounded pole
     *
     * Důležité: NEpoužíváme AI hodnotu jako referenci pro recompute, jen jako
     * PDF zobrazenou částku. Reference je VŽDY přepočtený items total z DB
     * (po `recompute`) — AI dělá DPH math sama a občas se splete o haléř,
     * referenční musí být deterministický kalkulátor (`InvoiceMath`).
     */
    private function applyRoundingFromPdfTotal(int $id, int $supplierId, array $data, bool $isCredit): void
    {
        $pdfTotal = null;
        if (isset($data['total_with_vat_rounded']) && $data['total_with_vat_rounded'] !== null) {
            $pdfTotal = (float) $data['total_with_vat_rounded'];
        } elseif (isset($data['total_with_vat']) && $data['total_with_vat'] !== null) {
            $pdfTotal = (float) $data['total_with_vat'];
        }
        if ($pdfTotal === null || $pdfTotal === 0.0) return;
        $pdfTotal = abs($pdfTotal);

        $current = $this->repo->find($id, $supplierId);
        if ($current === null) return;
        $exactTotal = (float) abs((float) ($current['total_with_vat'] ?? 0));
        if ($exactTotal === 0.0) return;

        $diff = round($pdfTotal - $exactTotal, 2);
        if (self::totalGapIsRounding($diff)) {
            try {
                $this->repo->setRounding($id, $supplierId, $isCredit ? -1.0 * $diff : $diff);
            } catch (\Throwable $e) {
                $this->logger->warning('AI extractor: applyRoundingFromPdfTotal — setRounding selhalo', [
                    'invoice_id' => $id,
                    'error' => $e->getMessage(),
                ]);
            }

            return;
        }
        if ($diff === 0.0) {
            return;
        }
        // Rozdíl větší než haléřové zaokrouhlení: doklad uvádí k úhradě jinou částku,
        // než dávají jeho řádky, a přes `setRounding` se sem nevejde. Dřív se v téhle
        // větvi nestalo NIC, takže částka tiše zmizela.
        //
        // Typická příčina je řádek MIMO daňovou rekapitulaci — spropitné, vratná záloha,
        // poplatek. Rekapitulace je pro nás autorita (a správně: viz prompt), takže se
        // z ní sestaví totály a nedaněný řádek za ní propadne. Zachycený případ: doklad
        // k úhradě 5 096,57 Kč, rekapitulace 4 532,64 + 543,93 = 5 076,57 a mimo ni
        // „Spropitné kurýrovi 20,00" → doklad se naimportoval o 20 Kč kratší a nesedl
        // na platbu.
        //
        // `maybeFlagTotalsMismatch()` to nechytí: hlídá odchylku nad 2 % a tohle je
        // 0,4 %. Dohadovat chybějící řádek by znamenalo vymýšlet si položku, takže se
        // jen zapíše varování s čísly a uživatel doklad doplní. Připojuje se (append), protože
        // před touto metodou už může být zapsané varování o náhradním datu přijetí.
        try {
            $this->repo->appendExtractionWarning($id, $supplierId, self::totalGapWarning(
                $pdfTotal,
                $exactTotal,
                $diff,
                (string) ($current['currency'] ?? $data['currency'] ?? 'CZK'),
            ));
        } catch (\Throwable $e) {
            // Varování je „nice to have" — doklad už je založený.
            $this->logger->warning('AI extractor: applyRoundingFromPdfTotal — varování nešlo zapsat', [
                'invoice_id' => $id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Vejde se rozdíl mezi částkou na dokladu a součtem řádků do zaokrouhlení?
     *
     * Hranice je korunová: haléře řeší § 36 ZDPH jako zaokrouhlení, cokoli většího je
     * věcný rozdíl, který se má prošetřit, ne schovat do `rounding`.
     */
    public static function totalGapIsRounding(float $diff): bool
    {
        return abs($diff) > 0.0 && abs($diff) < 1.0;
    }

    /** Text varování o rozdílu mezi částkou k úhradě na dokladu a součtem řádků. */
    public static function totalGapWarning(float $pdfTotal, float $exactTotal, float $diff, string $currency): string
    {
        $fmt = static fn (float $v): string => number_format($v, 2, ',', ' ');

        return sprintf(
            'Doklad uvádí k úhradě %s %s, ale jeho řádky dávají %s %s (rozdíl %s %s). '
                . 'Zkontrolujte, jestli doklad nemá řádek mimo daňovou rekapitulaci '
                . '(spropitné, vratná záloha, poplatek, doprava). Takový řádek se do položek '
                . 'nedostane a doklad pak nesedne na platbu.',
            $fmt($pdfTotal),
            $currency,
            $fmt($exactTotal),
            $currency,
            $fmt(abs($diff)),
            $currency,
        );
    }

    /**
     * Heuristika reverse charge: vendor je v jiné zemi než CZ a všechny řádky
     * mají vat_rate=0 → přenesená daňová povinnost.
     *
     * Vrátí false pokud:
     *   - vendor je CZ
     *   - jakýkoli item má vat_rate > 0 (tuzemská faktura s DPH)
     *   - country lookup selže (bezpečný default)
     */
    private function inferReverseCharge(int $vendorId, array $items, array $unmappedRates = []): bool
    {
        if (empty($items)) return false;
        // Sazba, kterou se nepodařilo namapovat (DE 19 %), skončila na řádku jako zástupná
        // NULA. Kdyby o reverse charge rozhodovala ta, vypadal by doklad s vyčíslenou
        // německou daní jako plnění bez daně → samovyměření na ř. 5/12 + KH A.2 a odpočet
        // ř. 43 z daně, kterou už zaplatil dodavatel (audit VAT klasifikací, C-4).
        // Testuje se JEN nenamapovaná sazba: nulu dosazenou kvůli neplátci
        // (isVendorNonPayer výš) heuristika brát smí — tam je bezdaňový doklad realita.
        foreach ($unmappedRates as $rate) {
            if ((float) $rate > 0.0) return false;
        }
        // Poplatek orgánu veřejné moci (soudní, správní, kolek, evropský platební rozkaz)
        // NENÍ zdanitelné plnění: orgán při výkonu veřejné správy není osobou povinnou
        // k dani (§ 5 odst. 4 ZDPH), takže se § 9 odst. 1 neuplatní ani u zahraničního
        // soudu či úřadu. Bez téhle brzdy heuristika sepne (cizí země + nulové sazby),
        // blok volajícího přepíše sazby na 21 % a doklad se samovyměří na ř. 5/12 + KH A.2
        // — daň z plnění, které vůbec není předmětem daně (audit VAT klasifikací, H-7).
        if (PublicAuthorityFeeText::anyIndicatesPublicAuthorityFee(
            array_map(static fn ($it) => (string) ($it['description'] ?? ''), $items)
        )) {
            return false;
        }
        // Pokud kterýkoli item má vat_rate > 0 → není to RC.
        // loadVatRateMap vrací [id => rate_percent] (float).
        $vatRates = $this->loadVatRateMap();
        foreach ($items as $it) {
            $rateId = (int) ($it['vat_rate_id'] ?? 0);
            $ratePercent = $vatRates[$rateId] ?? null;
            if ($ratePercent !== null && (float) $ratePercent > 0.0) return false;
        }
        $country = $this->vendorCountryInfo($vendorId);
        return $country['iso2'] !== '' && $country['iso2'] !== 'CZ';
    }

    /**
     * Zahraniční dodavatel s českým účtem z AI. Může to být pravda (česká pobočka, účet
     * u české banky), ale častěji jde o účet opsaný odjinud, proto jen upozorníme.
     *
     * @param array<string,mixed> $account
     */
    private function foreignVendorCzechAccountWarning(int $vendorId, array $account): ?string
    {
        $number = trim((string) ($account['account_number'] ?? ''));
        $iban = strtoupper(trim((string) ($account['iban'] ?? '')));
        $czechNational = $number !== '' && trim((string) ($account['bank_code'] ?? '')) !== '';
        if (!$czechNational && !str_starts_with($iban, 'CZ')) {
            return null;
        }
        $iso2 = $this->vendorCountryInfo($vendorId)['iso2'];
        if ($iso2 === '' || $iso2 === 'CZ') {
            return null;
        }
        return sprintf(
            'Dodavatel je ze zahraničí (%s), ale AI u něj vytěžila český bankovní účet. '
            . 'Ověřte účet podle originálu dokladu, než podle něj zaplatíte.',
            $iso2,
        );
    }

    /** Aktuální clients.is_vat_payer dodavatele (null = nezjištěno). */
    private function liveVendorVatPayer(int $vendorId): ?bool
    {
        $stmt = $this->db->pdo()->prepare('SELECT is_vat_payer FROM clients WHERE id = ?');
        $stmt->execute([$vendorId]);
        $v = $stmt->fetchColumn();
        return $v === false || $v === null ? null : (bool) $v;
    }

    /**
     * Země dodavatele (iso2 + EU členství) — rozhoduje klasifikaci RC dokladu
     * (pořízení z JČS vs. dovoz ze 3. země). Při selhání lookupu bezpečný default
     * (prázdné iso2 → chová se jako CZ, žádná RC automatika).
     *
     * `$preferVatIdCountry` zapíná přednost prefixu DIČ před zemí sídla a smí ho zapnout
     * JEN větev SLUŽEB: podle § 9 odst. 1 je rozhodná registrace k DPH uvedená na
     * dokladu, takže mimoevropská firma fakturující přes registraci v JČS (adresa mimo
     * EU, DIČ `IE…`) patří na ř. 5 (kód 24e), ne na ř. 12 jako plnění ze 3. země.
     *
     * U ZBOŽÍ se přepínač NEZAPÍNÁ: pořízení z JČS (§ 16) a dovoz (§ 20/§ 23) se liší
     * fyzickým pohybem zboží, o kterém prefix DIČ neříká nic. Navíc klasifikace `23`
     * u volajícího přepisuje `tax_date` dopočteným DUZP dle § 25 a na to datum se váže
     * ČNB kurz — chybné překlopení by posunulo i zdaňovací období a kurz.
     *
     * {@see inferReverseCharge} volá bez přepínače záměrně: potřebuje jen test
     * `iso2 !== 'CZ'`, na který registrace v jiném členském státě nemá vliv.
     *
     * `address_iso2` nese zemi sídla i po překlopení — volající podle rozdílu upozorní
     * uživatele na dokladu.
     *
     * @return array{iso2:string, is_eu:bool, address_iso2:string}
     */
    private function vendorCountryInfo(int $vendorId, bool $preferVatIdCountry = false): array
    {
        try {
            $stmt = $this->db->pdo()->prepare(
                'SELECT co.iso2, COALESCE(co.is_eu, 0) AS is_eu, c.dic
                   FROM clients c JOIN countries co ON co.id = c.country_id
                  WHERE c.id = ?'
            );
            $stmt->execute([$vendorId]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($row !== false && $row !== null) {
                $iso2 = strtoupper((string) $row['iso2']);
                $isEu = (bool) $row['is_eu'];
                if ($preferVatIdCountry && !$isEu) {
                    $candidate = self::vatIdCountryCandidate((string) ($row['dic'] ?? ''));
                    // Prefix `CZ` se záměrně neuplatní: přepis na tuzemsko by vypnul
                    // i samotnou detekci reverse charge, což je mimo rozsah téhle úvahy.
                    if ($candidate !== null && $candidate !== 'CZ') {
                        $this->logger->info('AI extractor: země pro RC klasifikaci z prefixu DIČ (přednost před adresou)', [
                            'vendor_id'    => $vendorId,
                            'address_iso2' => $iso2,
                            'vat_iso2'     => $candidate,
                        ]);
                        return ['iso2' => $candidate, 'is_eu' => true, 'address_iso2' => $iso2];
                    }
                }

                return ['iso2' => $iso2, 'is_eu' => $isEu, 'address_iso2' => $iso2];
            }
        } catch (\Throwable) {
            // fall through na bezpečný default
        }
        return ['iso2' => '', 'is_eu' => false, 'address_iso2' => ''];
    }

    /**
     * ISO2 kód členského státu, který dodavateli přidělil DIČ, nebo null když prefix
     * není kódem členského státu (`EU…` non-Union OSS, `GB…` po Brexitu) anebo hodnota
     * vůbec nevypadá jako DIČ.
     *
     * Pravidlo ani tabulku členských států tu NEDUPLIKUJEME — obojí drží
     * {@see KontrolniHlaseniBuilder::euVatIdPrefix}, odkud je bere i VetaA2 kontrolního
     * hlášení („kód státu, který přidělil DIČ registrace k DPH“). Zařazení dokladu
     * do přiznání a jeho věta ve výkazu se tak nemůžou rozejít.
     *
     * `XI` (Severní Irsko) se ZÁMĚRNĚ neuplatní: Protokol o Irsku/Severním Irsku drží
     * NI v režimu EU jen pro ZBOŽÍ, pro služby je třetí zemí — a tahle metoda rozhoduje
     * právě o službách. Řecko se překládá z DPH kódu `EL` na ISO `GR`, protože volající
     * pracuje s `countries.iso2`.
     */
    public static function vatIdCountryCandidate(string $dic): ?string
    {
        $prefix = KontrolniHlaseniBuilder::euVatIdPrefix($dic);
        if ($prefix === '' || $prefix === 'XI') {
            return null;
        }

        return $prefix === 'EL' ? 'GR' : $prefix;
    }

    /**
     * Zákonné DUZP pořízení zboží z JČS dle § 25 odst. 1 ZDPH.
     *
     * Pravidlo samo žije v {@see \MyInvoice\Service\Tax\Vat\EuAcquisitionTaxDate} —
     * dokud bylo schované tady, uměla ho jedině AI cesta (nález M-7). Tahle metoda
     * zůstává jako fasáda pro volající uvnitř extraktoru a pro jeho testy.
     *
     * @param ?string $deliveryDate datum dodání/převzetí (z dokladu), YYYY-MM-DD
     * @param string  $issueDate    datum vystavení dokladu, YYYY-MM-DD
     * @return ?string DUZP (YYYY-MM-DD), nebo null když datum dodání chybí/nelze parsovat
     */
    public static function euAcquisitionTaxDate(?string $deliveryDate, string $issueDate): ?string
    {
        return EuAcquisitionTaxDate::for($deliveryDate, $issueDate);
    }

    /**
     * Klasifikace RC dokladu podle povahy plnění (AI pole supply_nature) a země dodavatele.
     *
     * Služba: EU → 24e (ř. 5), 3. země → 24 (ř. 12). Zboží: EU → 23 (ř. 3), 3. země → 25
     * (ř. 7). Smíšené plnění z EU je pořízení zboží: vedlejší náklady jako doprava jsou
     * součástí základu daně zboží (§ 36 odst. 3 ZDPH) a sdílí jeho režim včetně DUZP
     * dle § 25. U 3. země zůstává smíšené plnění službou — dovoz zboží (§ 23) se řídí
     * propuštěním celním úřadem a samovyměření z faktury ho nevystihne.
     */
    public static function reverseChargeClassification(string $supplyNature, bool $vendorIsEu): string
    {
        if ($vendorIsEu) {
            return in_array($supplyNature, ['goods', 'mixed'], true) ? '23' : '24e';
        }
        return $supplyNature === 'goods' ? '25' : '24';
    }

    /**
     * První hodnota ve tvaru YYYY-MM-DD, jinak null.
     *
     * @param list<mixed> $candidates
     */
    private static function firstNonEmptyDate(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            $value = is_string($candidate) ? trim($candidate) : '';
            if ($value !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Druh dokladu z AI odpovědi PO kontrole, že DDKP je opravdu DDKP.
     *
     * Model klasifikuje `tax_document` (daňový doklad k přijaté platbě, § 28 ZDPH)
     * i u úplně obyčejné faktury, protože ta má v hlavičce „Daňový doklad" — a to je
     * běžný nadpis faktury operátora, energetiky i e-shopu, ne doklad k záloze
     * ({@see \MyInvoice\Support\AdvanceTaxDocumentText}). Takový doklad by se pak
     * zaúčtoval jako 343/314, vypadl by z nákladů, ze závazků i z příkazu k úhradě.
     *
     * DDKP se pozná podle STOPY PO ZÁLOZE: odkaz na zálohovou fakturu
     * (`advance_reference` — prompt ho u DDKP vyžaduje) nebo text položek / povahy
     * plnění mluvící o přijaté či provedené platbě nebo o záloze. Když není ani jedno,
     * jde o běžnou fakturu.
     *
     * @param array<string,mixed> $data
     */
    private static function resolveDocumentKind(array $data): string
    {
        $kind = self::normalizeDocumentKindValue((string) ($data['document_kind'] ?? 'invoice'));
        if ($kind !== 'tax_document' || self::hasAdvanceEvidence($data)) {
            return $kind;
        }
        return 'invoice';
    }

    /**
     * Má doklad aspoň jednu stopu po záloze / přijaté platbě?
     *
     * @param array<string,mixed> $data
     */
    private static function hasAdvanceEvidence(array $data): bool
    {
        if (trim((string) ($data['advance_reference'] ?? '')) !== '') {
            return true;
        }
        $texts = [(string) ($data['supply_nature'] ?? '')];
        foreach ((array) ($data['items'] ?? []) as $line) {
            if (is_array($line)) {
                $texts[] = (string) ($line['description'] ?? '');
            }
        }
        return AdvanceTaxDocumentText::anyIndicatesAdvanceTaxDocument($texts);
    }

    /** Instanční obal nad {@see normalizeDocumentKindValue()} pro volání z metod objektu. */
    private function normalizeDocumentKind(string $kind): string
    {
        return self::normalizeDocumentKindValue($kind);
    }

    /**
     * Normalizuje document_kind z AI odpovědi na povolený enum
     * (whitelist matchující ENUM v `purchase_invoices.document_kind`).
     */
    private static function normalizeDocumentKindValue(string $kind): string
    {
        $k = strtolower(trim($kind));
        return in_array($k, ['invoice', 'credit_note', 'advance', 'receipt', 'tax_document'], true)
            ? $k
            : 'invoice';
    }

    private function sanitizeVendorNumber(string $vn): string
    {
        return ImportedVendorNumber::sanitize($vn, 'AI-import');
    }

    /**
     * Dohledá opravovanou fakturu dobropisu z AI pole `corrected_invoice_number`.
     * Vrací id JEN u dobropisu s neprázdným číslem a JEDINÝM kandidátem (běžná faktura
     * téhož dodavatele s tímtéž číslem) — jinak null. Opatrnost dle migrace 1096: víc
     * shod = dohad, ten do vazby nepatří; uživatel ji může doplnit ručně v editoru.
     */
    private function resolveCorrectedInvoiceParent(bool $isCredit, mixed $correctedNumber, int $supplierId, int $vendorId): ?int
    {
        if (!$isCredit || !is_scalar($correctedNumber)) {
            return null;
        }
        $number = trim((string) $correctedNumber);
        if ($number === '') {
            return null;
        }
        $parentId = $this->repo->findUniqueInvoiceIdByVendorNumber($supplierId, $vendorId, $number);
        if ($parentId !== null) {
            $this->logger->info('AI extractor: dobropis navázán na opravovanou fakturu dle corrected_invoice_number', [
                'corrected_invoice_number' => $number,
                'parent_purchase_invoice_id' => $parentId,
                'vendor_id' => $vendorId,
            ]);
        }
        return $parentId;
    }

    /**
     * Attach originální PDF bytes k vytvořené přijaté faktuře (uloží do archive,
     * setne pdf_path/hash/size na faktuře). Silent fail — pokud archive není
     * dostupný, faktura zůstane bez PDF (lze nahrát ručně později). Sdílená
     * archivace přes {@see PurchaseInvoicePdfArchiver} (stejně jako dávkový import
     * a inbox scan).
     */
    private function attachPdf(int $invoiceId, int $supplierId, string $pdfBytes, ?string $originalFilename, ?string $hashKey = null): void
    {
        $this->pdfArchiver->archiveBytes($invoiceId, $supplierId, $pdfBytes, $originalFilename ?: 'ai-imported.pdf', $hashKey);
    }
}
