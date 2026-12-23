<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\ClientRepository;
use MyInvoice\Repository\ImportJobRepository;
use MyInvoice\Infrastructure\Config\Config;
use MyInvoice\Repository\InvoiceRepository;
use MyInvoice\Repository\PurchaseInvoiceRepository;
use MyInvoice\Service\Accounting\DocumentLockService;
use MyInvoice\Service\Vat\FiledVatPeriodLookup;
use MyInvoice\Service\Bank\AccountNumberNormalizer;
use MyInvoice\Service\Bank\VariableSymbolNormalizer;
use MyInvoice\Service\Currency\ExchangeRateApplier;
use MyInvoice\Service\Invoice\InvoiceCalculator;
use MyInvoice\Service\Invoice\IssuedInvoiceOriginalPdfStore;
use MyInvoice\Service\Invoice\PurchaseInvoiceCalculator;
use MyInvoice\Service\Invoice\SnapshotBuilder;
use MyInvoice\Service\Invoice\TimeBilling;
use MyInvoice\Service\License\CommercialFeatureAccess;
use MyInvoice\Service\Oss\OssItemPlanner;
use MyInvoice\Service\SalesQuote\QuoteWorkflow;
use MyInvoice\Service\Stats\StatsRecomputer;
use Psr\Log\LoggerInterface;
use MyInvoice\Support\ColumnText;

/**
 * iDoklad import orchestrátor.
 *
 * Volaný background workerem (api/bin/import-worker.php). Stahuje:
 *   1. Contacts          → clients (dedup přes idoklad_id)
 *   2. IssuedInvoices    → invoices (dedup přes idoklad_id) — vč. dobropisů (InvoiceType=3)
 *   3. ReceivedInvoices  → purchase_invoices (dedup přes idoklad_id)
 *
 * Pro každý záznam:
 *   - Check existence (supplier_id, idoklad_id) → skip pokud existuje
 *   - Insert nový + nastavit idoklad_id
 *   - Update progress každých 10 items + appendLog
 *
 * Cancellation: každých 10 items check cancel_requested → graceful exit.
 *
 * Date parsing fallback: ReceivedInvoices.DateOfIssue je často NULL, pak
 * DateOfAccountingEvent (per fork bug fix `Fix ReceivedInvoices date parsing`).
 */
final class IdokladImportService
{
    private const PROGRESS_FLUSH_EVERY = 10;
    /** Šířky `external_bank_account_mappings.name` a `.account_number`/`.iban` (db/schema.snapshot.json). */
    private const BANK_ACCOUNT_NAME_LENGTH = 100;
    private const BANK_ACCOUNT_IDENTIFIER_LENGTH = 50;

    public function __construct(
        private readonly Connection $db,
        private readonly IdokladClient $idoklad,
        private readonly ImportJobRepository $jobs,
        private readonly ClientRepository $clients,
        private readonly InvoiceRepository $invoices,
        private readonly PurchaseInvoiceRepository $purchaseRepo,
        private readonly InvoiceCalculator $invCalc,
        private readonly PurchaseInvoiceCalculator $purCalc,
        private readonly Config $config,
        private readonly LoggerInterface $logger,
        private readonly PurchaseInvoiceCnbApplier $cnbApplier,
        private readonly SnapshotBuilder $snapshots,
        private readonly ImageToPdfConverter $imageToPdf,
        private readonly IdokladBankTransactionImporter $bankTransactions,
        private readonly ExchangeRateApplier $exchangeRateApplier,
        private readonly OssItemPlanner $planner,
        private readonly StatsRecomputer $stats,
        private readonly ImportedSubjectLinker $subjectLinker,
        private readonly IssuedInvoiceOriginalPdfStore $originalPdfs,
        private readonly QuoteWorkflow $quotes,
        private readonly CommercialFeatureAccess $commercial,
        private readonly DocumentLockService $documentLocks,
        private readonly FiledVatPeriodLookup $filedPeriods,
    ) {}

    /** Počet dokladů, které se v běhu nepodařilo převzít; s nenulovým se neposouvá hranice synchronizace. */
    private int $failures = 0;

    /** @var array<int,string>|null iDoklad PaymentOptionId => název a kód způsobu úhrady */
    private ?array $paymentOptions = null;

    /**
     * Varování k OSS / párování sazby za PRÁVĚ ZPRACOVÁVANÝ doklad. Sbírá se do vlastnosti,
     * protože `createIssuedFromIdoklad()` job ID nezná — volající je vysype do logu jobu
     * hned po dokladu, takže se u hlášky pozná, ke které faktuře patří.
     *
     * @var list<string>
     */
    private array $ossWarnings = [];

    /**
     * Klienti dotčení nově založenými vydanými fakturami/dobropisy tohoto běhu
     * ({@see importIssued()}, {@see importIssuedCorrections()}) — cache seznamu klientů
     * (`client_revenue_cache`) se přepočte dávkově, jednou za celý běh (viz `run()`),
     * ne po každém dokladu.
     *
     * @var array<int,true>
     */
    private array $touchedClientIds = [];

    /**
     * ID klienta poslední úspěšně založené vydané faktury/dobropisu — `createIssuedFromIdoklad()`
     * a inline vytváření v `importIssuedCorrections()` nemají snadný přístup k volajícímu
     * cyklu, takže si klienta předávají tudy (viz `$touchedClientIds` výše).
     */
    private ?int $lastCreatedClientId = null;

    /**
     * #238: přenes měnový kurz na čerstvě importovaný VYSTAVENÝ doklad (faktura/dobropis).
     * iDoklad vrací `ExchangeRate` (+ `ExchangeRateAmount`) — má přednost. Když chybí,
     * dopočti z ČNB k DUZP (ensureRate plní jen non-CZK doklad s NULL kurzem, nikdy
     * nepřepíše). Bez toho by VatLedgerService použil náhradní kurz 1.0 (cizí měna jako CZK).
     */
    private function applyIssuedExchangeRate(int $invoiceId, array $i, int $supplierId): void
    {
        $currencyCode = strtoupper($this->idokladCurrencyCode($i, $supplierId));
        $rate = self::idokladExchangeRate($i);
        if ($currencyCode !== 'CZK' && $rate !== null && $rate > 0.0) {
            $date = (string) ($i['DateOfTaxing'] ?? $i['DateOfIssue'] ?? '');
            $this->invoices->setExchangeRate($invoiceId, $rate, $date !== '' ? $date : null);
        } else {
            $this->exchangeRateApplier->ensureRate($invoiceId);
        }
    }

    /**
     * Spustí job. Volá worker, ne přímo UI (UI vytvoří job a vrátí, worker pak picknul).
     *
     * @param array<string,mixed> $params  z import_jobs.params:
     *   - include_clients: bool (default true)
     *   - include_issued: bool (default true)
     *   - include_received: bool (default true)
     *   - include_bank_accounts: bool (default true)
     *   - include_bank_transactions: bool (default false)
     *   - include_receipts: bool (default true) — přijaté účtenky/paragony
     *   - include_proformas: bool (default false) — vydané zálohové faktury
     *   - include_sales_receipts: bool (default false) — prodejky
     *   - include_quotes: bool (default false) — cenové nabídky (jen s komerčním modulem)
     *   - dry_run: bool (default false)
     */
    public function run(int $jobId): void
    {
        // Reload job uvnitř transakce — race-safe markRunning
        $job = $this->loadJob($jobId);
        if (!$this->jobs->markRunning($jobId)) {
            // Někdo jiný už picknul nebo byl cancelled
            return;
        }
        try {
            $params = $job['params'] ?? [];
            $supplierId = (int) $job['supplier_id'];
            $userId = (int) $job['created_by'];
            $dryRun = !empty($params['dry_run']);
            $startedAt = $this->db->pdo()->query('SELECT NOW()')->fetchColumn();
            $complete = array_all(['include_clients', 'include_issued', 'include_received', 'include_receipts'],
                static fn(string $key): bool => (bool) ($params[$key] ?? true));

            $incremental = !empty($params['incremental']);
            $downloadAttachments = !empty($params['download_attachments']);
            $bookmarkSince = $incremental ? $this->loadBookmark($supplierId) : null;

            $this->failures = 0;
            $this->paymentOptions = null;
            $this->documentLocks->reset();

            $msg = 'Import zahájen' . ($dryRun ? ' (dry-run)' : '');
            if ($incremental && $bookmarkSince !== null) $msg .= ', incremental od ' . $bookmarkSince;
            if ($downloadAttachments) $msg .= ', s přílohami';
            $this->jobs->appendLog($jobId, $msg . '.');

            if (!empty($params['include_bank_accounts']) || ($params['include_bank_accounts'] ?? null) === null) {
                $this->importBankAccounts($jobId, $supplierId, $dryRun);
                $this->checkCancel($jobId);
            }

            if (!empty($params['include_clients']) || ($params['include_clients'] ?? null) === null) {
                $this->importClients($jobId, $supplierId, $userId, $dryRun, $bookmarkSince);
                $this->checkCancel($jobId);
            }
            if (!empty($params['include_issued']) || ($params['include_issued'] ?? null) === null) {
                $this->importIssued($jobId, $supplierId, $userId, $dryRun, $bookmarkSince, $downloadAttachments);
                $this->checkCancel($jobId);
                $this->importIssuedCorrections($jobId, $supplierId, $userId, $dryRun, $bookmarkSince, $downloadAttachments);
                $this->checkCancel($jobId);
                // Cache seznamu klientů je jen cache — selhání přepočtu nesmí shodit
                // dokončený import, jen se zaloguje do úlohy (jinak by cache tiše
                // zůstala stará).
                if ($this->touchedClientIds !== []) {
                    try {
                        $this->stats->recomputeMany(array_keys($this->touchedClientIds));
                    } catch (\Throwable $e) {
                        $this->jobs->appendLog($jobId, 'Přepočet cache klientů selhal: ' . $e->getMessage());
                    }
                    $this->touchedClientIds = [];
                }
            }
            foreach (['proforma' => 'include_proformas', 'receipt' => 'include_sales_receipts'] as $kind => $option) {
                if (($params[$option] ?? false) === true) {
                    $this->importProformasOrReceipts($kind, $jobId, $supplierId, $userId, $dryRun, $downloadAttachments);
                    $this->checkCancel($jobId);
                }
            }
            if (($params['include_quotes'] ?? false) === true) {
                $this->importSalesQuotes($jobId, $supplierId, $userId, $dryRun);
                $this->checkCancel($jobId);
            }
            if (!empty($params['include_received']) || ($params['include_received'] ?? null) === null) {
                $this->importReceived($jobId, $supplierId, $userId, $dryRun, $bookmarkSince, $downloadAttachments);
                $this->checkCancel($jobId);
            }
            if (!empty($params['include_receipts']) || ($params['include_receipts'] ?? null) === null) {
                $this->importReceipts($jobId, $supplierId, $userId, $dryRun, $bookmarkSince, $downloadAttachments);
            }
            if (!empty($params['include_bank_transactions'])) {
                $this->checkCancel($jobId);
                $this->jobs->appendLog($jobId, 'Synchronizuji bankovní pohyby z iDokladu…');
                $bank = $this->bankTransactions->import($supplierId, $dryRun, $incremental);
                $this->jobs->appendLog($jobId, sprintf(
                    'Bankovní pohyby: vytvořeno %d, spárováno %d, vazeb na doklad %d, přeskočeno %d, bez mapování účtu %d.%s',
                    $bank['created'], $bank['matched'], $bank['document_links'], $bank['skipped'], $bank['unmapped'], $dryRun ? ' (dry-run)' : ''
                ));
            }

            // Mark completed + bookmark
            $this->jobs->appendLog($jobId, 'Import dokončen.');
            $this->jobs->markCompleted($jobId);
            // Hranici přírůstkového importu posouvá jen ostrý běh bez chyb: po náhledu
            // nebo nepřevzatém dokladu by ho příští běh už nestáhl.
            if ($complete && !$dryRun && $this->failures === 0) {
                $this->db->pdo()->prepare(
                    'UPDATE supplier SET idoklad_last_imported_at = ?
                      WHERE id = ? AND (idoklad_last_imported_at IS NULL OR idoklad_last_imported_at < ?)'
                )->execute([$startedAt, $supplierId, $startedAt]);
            }
        } catch (CancelledException $e) {
            $this->jobs->appendLog($jobId, 'Import zrušen uživatelem.');
            $this->jobs->markCancelled($jobId);
        } catch (\Throwable $e) {
            $this->logger->error('iDoklad import failed', ['job_id' => $jobId, 'error' => $e->getMessage()]);
            $this->jobs->appendLog($jobId, 'FAIL: ' . $e->getMessage());
            $this->jobs->markFailed($jobId, $e->getMessage());
        }
    }

    private function loadJob(int $jobId): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT * FROM import_jobs WHERE id = ?');
        $stmt->execute([$jobId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new \RuntimeException("Import job #{$jobId} nenalezen.");
        }
        if (!empty($row['params'])) {
            $row['params'] = json_decode((string) $row['params'], true);
        }
        return $row;
    }

    private function checkCancel(int $jobId): void
    {
        if ($this->jobs->isCancelRequested($jobId)) {
            throw new CancelledException();
        }
    }

    private function importBankAccounts(int $jobId, int $supplierId, bool $dryRun): void
    {
        $this->jobs->appendLog($jobId, 'Synchronizuji bankovní účty z iDokladu…');
        $pdo = $this->db->pdo();
        $upsert = $pdo->prepare(
            "INSERT INTO external_bank_account_mappings
                (supplier_id, provider, external_account_id, currency_id, external_currency_id,
                 external_bank_id, account_number, iban, name, is_default, sync_status, synced_at)
             VALUES (?, 'idoklad', ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE
                currency_id = VALUES(currency_id), external_currency_id = VALUES(external_currency_id),
                external_bank_id = VALUES(external_bank_id), account_number = VALUES(account_number),
                iban = VALUES(iban), name = VALUES(name), is_default = VALUES(is_default),
                sync_status = VALUES(sync_status), synced_at = NOW()"
        );

        $matched = 0; $unmatched = 0; $ambiguous = 0;
        foreach ($this->idoklad->getAll($supplierId, 'BankAccounts') as $external) {
            $externalId = (int) ($external['Id'] ?? 0);
            if ($externalId <= 0) continue;
            $code = $this->idokladCurrencyCode($external, $supplierId);
            $stmt = $pdo->prepare(
                'SELECT id, account_number, bank_code, iban FROM currencies
                  WHERE supplier_id = ? AND code = ? AND is_active = 1 ORDER BY id'
            );
            $stmt->execute([$supplierId, strtoupper($code)]);
            $selection = self::matchExternalBankAccount($external, $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: []);
            if ($selection['status'] === 'matched') $matched++;
            elseif ($selection['status'] === 'ambiguous') $ambiguous++;
            else $unmatched++;
            if ($dryRun) continue;
            $upsert->execute([
                $supplierId, (string) $externalId, $selection['currency_id'],
                (string) ($external['CurrencyId'] ?? ''), (string) ($external['BankId'] ?? ''),
                ...array_values(self::bankAccountMappingTexts($external)),
                !empty($external['IsDefault']) ? 1 : 0, $selection['status'],
            ]);
        }
        $this->jobs->appendLog($jobId, "Bankovní účty: spárováno {$matched}, bez shody {$unmatched}, nejednoznačné {$ambiguous}." . ($dryRun ? ' (dry-run)' : ''));
    }

    /**
     * @param array<string,mixed> $external
     * @param list<array<string,mixed>> $candidates
     * @return array{currency_id:?int,status:'matched'|'unmatched'|'ambiguous'}
     */
    public static function matchExternalBankAccount(array $external, array $candidates): array
    {
        $number = trim((string) ($external['AccountNumber'] ?? ''));
        $iban = trim((string) ($external['Iban'] ?? ''));
        $externalBank = AccountNumberNormalizer::czechIbanBankCode($iban) ?? '';
        $matches = [];
        foreach ($candidates as $candidate) {
            $candidateIban = self::nullableString($candidate['iban'] ?? null);
            $numberMatches = $number !== ''
                && AccountNumberNormalizer::matchesAny($number, $candidate['account_number'] ?? null, $candidateIban);
            $ibanMatches = $iban !== '' && $candidateIban !== null
                && strtoupper(preg_replace('/\s+/', '', $iban) ?? '') === strtoupper(preg_replace('/\s+/', '', $candidateIban) ?? '');
            if (!$numberMatches && !$ibanMatches) continue;
            $candidateBank = trim((string) ($candidate['bank_code'] ?? ''));
            if ($candidateBank === '' && $candidateIban !== null) {
                $candidateBank = AccountNumberNormalizer::czechIbanBankCode($candidateIban) ?? '';
            }
            if ($externalBank !== '' && $candidateBank !== '' && $externalBank !== $candidateBank) continue;
            $matches[] = (int) $candidate['id'];
        }
        if (count($matches) === 1) return ['currency_id' => $matches[0], 'status' => 'matched'];
        if (count($matches) > 1) return ['currency_id' => null, 'status' => 'ambiguous'];
        return ['currency_id' => null, 'status' => 'unmatched'];
    }

    /**
     * Texty účtu z iDokladu pro `external_bank_account_mappings`. Název účtu je volný text
     * uživatele iDokladu a zkrátí se na šířku sloupce. Číslo účtu a IBAN se nezkracují:
     * delší než sloupec není platný účet a uloží se bez něj (párování na účet firmy
     * běží nad původními hodnotami v {@see matchExternalBankAccount()}).
     *
     * @param array<string,mixed> $external
     * @return array{account_number:?string,iban:?string,name:?string}
     */
    public static function bankAccountMappingTexts(array $external): array
    {
        $identifier = static function (mixed $value): ?string {
            $value = self::nullableString(is_scalar($value) ? $value : null);
            return $value !== null && mb_strlen($value) <= self::BANK_ACCOUNT_IDENTIFIER_LENGTH ? $value : null;
        };
        $name = $external['Name'] ?? null;
        return [
            'account_number' => $identifier($external['AccountNumber'] ?? null),
            'iban'           => $identifier($external['Iban'] ?? null),
            'name'           => ColumnText::fit(is_scalar($name) ? (string) $name : null, self::BANK_ACCOUNT_NAME_LENGTH),
        ];
    }

    private static function nullableString(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        return $value === '' ? null : $value;
    }

    /**
     * Import Contacts → clients. Dedup přes (supplier_id, idoklad_id).
     */
    private function importClients(int $jobId, int $supplierId, int $userId, bool $dryRun, ?string $bookmarkSince = null): void
    {
        $this->jobs->updateProgress($jobId, ['current_step' => 'Importing contacts…', 'processed' => 0]);
        $this->jobs->appendLog($jobId, 'Stahuji kontakty z iDoklad' . ($bookmarkSince ? " (>{$bookmarkSince})" : '') . '…');

        // Incremental sync: iDoklad v3 filtr ve tvaru `column~operator~value` (#197).
        $query = self::incrementalFilter($bookmarkSince);

        $created = 0; $linked = 0; $skipped = 0; $processed = 0;
        foreach ($this->idoklad->getAll($supplierId, 'Contacts', $query) as $contact) {
            $processed++;
            if ($processed % self::PROGRESS_FLUSH_EVERY === 0) {
                $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped]);
                $this->checkCancel($jobId);
            }

            $idokladId = (int) ($contact['Id'] ?? 0);
            if ($idokladId === 0) continue;

            // Dedup
            $stmt = $this->db->pdo()->prepare(
                'SELECT id FROM clients WHERE supplier_id = ? AND idoklad_id = ? LIMIT 1'
            );
            $stmt->execute([$supplierId, $idokladId]);
            if ($stmt->fetchColumn() !== false) {
                $skipped++;
                continue;
            }

            if ($dryRun) {
                $created++;
                continue;
            }

            // Create — map iDoklad Contact → clients schema
            try {
                $linkedId = $this->subjectLinker->linkExisting(
                    $supplierId, 'idoklad_id', $idokladId,
                    (string) ($contact['IdentificationNumber'] ?? ''), (string) ($contact['VatIdentificationNumber'] ?? ''),
                    true, false,
                );
                if ($linkedId !== null) { $linked++; continue; }

                $clientId = $this->createClientFromIdoklad($contact, $supplierId);
                $this->db->pdo()->prepare(
                    'UPDATE clients SET idoklad_id = ? WHERE id = ?'
                )->execute([$idokladId, $clientId]);
                $created++;
            } catch (\Throwable $e) {
                $this->failures++;
                $this->jobs->appendLog($jobId, "Kontakt {$idokladId}: " . $e->getMessage());
            }
        }
        $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped]);
        $this->jobs->appendLog($jobId, "Kontakty: vytvořeno {$created}, napojeno na existující kartu {$linked}, přeskočeno {$skipped} (z {$processed}).");
    }

    /**
     * Map iDoklad Contact → clients row + create.
     */
    private function createClientFromIdoklad(array $c, int $supplierId): int
    {
        $countryIso2 = $this->idokladCountryIso2($c, $supplierId);
        // iDoklad JSON pole je `Firstname` (malé n), ne `FirstName`. Fallback na obojí.
        $personName = trim((string) ($c['Firstname'] ?? $c['FirstName'] ?? '') . ' ' . (string) ($c['Surname'] ?? ''));
        $data = [
            'company_name' => (string) ($c['CompanyName'] ?? '') ?: ($personName ?: 'iDoklad import'),
            'ic'           => (string) ($c['IdentificationNumber'] ?? '') ?: null,
            'dic'          => (string) ($c['VatIdentificationNumber'] ?? '') ?: null,
            'street'       => (string) ($c['Street'] ?? '—'),
            'city'         => (string) ($c['City'] ?? '—'),
            'zip'          => (string) ($c['PostalCode'] ?? '00000'),
            'country_iso2' => $countryIso2,
            'main_email'   => (string) ($c['Email'] ?? '') ?: null,
            'phone'        => (string) ($c['Phone'] ?? '') ?: null,
            'language'     => 'cs',
            'is_customer'  => true,
            'is_vendor'    => false,
        ];
        return $this->clients->create($data, $supplierId);
    }

    /**
     * Import IssuedInvoices → invoices. Mapping: header + items; status='draft',
     * ledaže iDoklad doklad eviduje jako zaplacený (PaymentStatus 1/3) → 'paid'
     * s paid_at = DateOfPayment (#121, viz ImportedPaymentStateMapper).
     * Dobropisy (CreditNotes) jsou separátní endpoint a dělají se ve fázi 3.
     *
     * Note: faktury z iDoklad nemají project_id (oni nemají koncept projektů jako my)
     * — project_id = NULL. Uživatel může později ručně přiřadit.
     */
    private function importIssued(int $jobId, int $supplierId, int $userId, bool $dryRun, ?string $bookmarkSince = null, bool $downloadAttachments = false): void
    {
        $this->jobs->updateProgress($jobId, ['current_step' => 'Importing issued invoices…', 'processed' => 0]);
        $this->jobs->appendLog($jobId, 'Stahuji vydané faktury z iDoklad…');

        // Pre-flight číselníku sazeb členských států. Bez něj nepotvrdí invariant proti
        // úniku cizí daně tuzemskou sazbu u ŽÁDNÉHO řádku, takže by se odmítla i běžná
        // česká faktura českému odběrateli — a to na každém dokladu zvlášť. Jedna věta
        // před prvním stažením je jediný užitečný výstup.
        $codebookProblem = $this->planner->codebookProblem($supplierId, 'Import vydaných faktur se nespustil.');
        if ($codebookProblem !== null) {
            $this->jobs->appendLog($jobId, $codebookProblem);
            throw new \RuntimeException($codebookProblem);
        }

        $query = self::incrementalFilter($bookmarkSince);

        $created = 0; $skipped = 0; $failed = 0; $processed = 0; $outcomes = [];
        foreach ($this->idoklad->getAll($supplierId, 'IssuedInvoices', $query) as $idoklad) {
            $processed++;
            if ($processed % self::PROGRESS_FLUSH_EVERY === 0) {
                $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped, 'failed_count' => $failed]);
                $this->checkCancel($jobId);
            }

            $idokladId = (int) ($idoklad['Id'] ?? 0);
            if ($idokladId === 0) continue;

            // Dedup
            $stmt = $this->db->pdo()->prepare(
                'SELECT id FROM invoices WHERE supplier_id = ? AND idoklad_id = ? LIMIT 1'
            );
            $stmt->execute([$supplierId, $idokladId]);
            if ($stmt->fetchColumn() !== false) { $skipped++; continue; }

            $type = $this->mapIssuedDocumentType((int) ($idoklad['DocumentType'] ?? 0));
            [$outcome, $reason] = $this->plannedOutcome($idoklad, 'invoice', $type, $supplierId);
            if ($dryRun) { $created++; $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1; continue; }

            try {
                $invoiceId = $this->storeIssued($idoklad, $supplierId, $userId, 'invoice', $idokladId, $outcome);
                if ($downloadAttachments) {
                    // Zdroj PDF podle endpointu, ze kterého doklad přišel, ne podle druhu u nás.
                    $this->archiveIssuedPdf($jobId, $supplierId, $invoiceId, $idokladId, $idoklad, 'invoice');
                }
                $created++;
                $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
                if ($reason !== null) {
                    $this->jobs->appendLog($jobId, "Vydaná #{$idokladId}: ponechána jako koncept, {$reason}.");
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->failures++;
                $this->jobs->appendLog($jobId, "Vydaná #{$idokladId}: " . $e->getMessage());
            }
            // I úspěšný doklad může mít co říct (nejednoznačné místo plnění, sazba mimo
            // platnost) — bez logu by o tom uživatel nevěděl, protože sync nemá report.
            foreach ($this->ossWarnings as $warning) {
                $this->jobs->appendLog($jobId, "Vydaná #{$idokladId}: " . $warning);
            }
            $this->ossWarnings = [];
        }
        $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped, 'failed_count' => $failed]);
        $this->jobs->appendLog($jobId, "Vydané faktury: vytvořeno {$created}, přeskočeno {$skipped}, chyby {$failed} (z {$processed})."
            . self::outcomeSummary($outcomes, $dryRun));
    }

    /**
     * Import zálohových faktur (ProformaInvoices) a prodejek (SalesReceipts) z iDokladu.
     * Oba typy sdílí smyčku; liší se endpoint, posun ID ({@see self::PROFORMA_ID_OFFSET}) a druh dokladu.
     *
     * @param 'proforma'|'receipt' $kind
     */
    private function importProformasOrReceipts(string $kind, int $jobId, int $supplierId, int $userId, bool $dryRun, bool $downloadAttachments): void
    {
        $isProforma = $kind === 'proforma';
        $endpoint = $isProforma ? 'ProformaInvoices' : 'SalesReceipts';
        $offset = $isProforma ? self::PROFORMA_ID_OFFSET : self::RECEIPT_ID_OFFSET;
        $label = $isProforma ? 'Proforma' : 'Prodejka';
        $this->jobs->updateProgress($jobId, ['current_step' => $isProforma ? 'Importing proforma invoices…' : 'Importing sales receipts…', 'processed' => 0]);
        $this->jobs->appendLog($jobId, 'Stahuji ' . ($isProforma ? 'zálohové faktury (proformy)' : 'prodejky') . ' z iDoklad…');

        // Vždy se stahuje všechno (bez hranice přírůstkové synchronizace): tu mohl posunout
        // import, který tyto druhy ještě nepřebíral. Duplicity vyřadí kontrola `idoklad_id`.
        $created = 0; $skipped = 0; $failed = 0; $processed = 0; $outcomes = [];
        foreach ($this->idoklad->getAll($supplierId, $endpoint) as $idoklad) {
            $processed++;
            if ($processed % self::PROGRESS_FLUSH_EVERY === 0) {
                $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped, 'failed_count' => $failed]);
                $this->checkCancel($jobId);
            }

            $idokladId = (int) ($idoklad['Id'] ?? 0);
            if ($idokladId === 0) continue;
            $storedId = $offset + $idokladId;

            $stmt = $this->db->pdo()->prepare('SELECT id FROM invoices WHERE supplier_id = ? AND idoklad_id = ? LIMIT 1');
            $stmt->execute([$supplierId, $storedId]);
            if ($stmt->fetchColumn() !== false) { $skipped++; continue; }

            $type = $isProforma ? 'proforma' : 'invoice';
            [$outcome, $reason] = $this->plannedOutcome($idoklad, $kind, $type, $supplierId);
            if ($dryRun) { $created++; $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1; continue; }

            try {
                $invoiceId = $this->storeIssued($idoklad, $supplierId, $userId, $kind, $storedId, $outcome);
                if ($downloadAttachments) {
                    $this->archiveIssuedPdf($jobId, $supplierId, $invoiceId, $idokladId, $idoklad, $kind === 'receipt' ? 'receipt' : $type);
                }
                $created++;
                $outcomes[$outcome] = ($outcomes[$outcome] ?? 0) + 1;
                if ($reason !== null) {
                    $this->jobs->appendLog($jobId, "{$label} #{$idokladId}: ponechána jako koncept, {$reason}.");
                }
            } catch (\Throwable $e) {
                // Hranici synchronizace tento krok nepoužívá (stahuje vždy vše), tak ji chyba nedrží.
                $failed++;
                $this->jobs->appendLog($jobId, "{$label} #{$idokladId}: " . $e->getMessage());
            }
            foreach ($this->ossWarnings as $warning) {
                $this->jobs->appendLog($jobId, "{$label} #{$idokladId}: " . $warning);
            }
            $this->ossWarnings = [];
        }
        $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped, 'failed_count' => $failed]);
        if ($this->touchedClientIds !== []) {
            try {
                $this->stats->recomputeMany(array_keys($this->touchedClientIds));
            } catch (\Throwable $e) {
                $this->jobs->appendLog($jobId, 'Přepočet cache klientů selhal: ' . $e->getMessage());
            }
            $this->touchedClientIds = [];
        }
        $this->jobs->appendLog($jobId, ($isProforma ? 'Proformy' : 'Prodejky') . ": vytvořeno {$created}, přeskočeno {$skipped}, chyby {$failed} (z {$processed})."
            . self::outcomeSummary($outcomes, $dryRun));
    }

    /**
     * Doklad, jeho platební stav a případná částečná úhrada vzniknou naráz: přerušený
     * import nenechá poloviční doklad, který by další běh podle `idoklad_id` přeskočil.
     *
     * @param array<string,mixed>          $idoklad
     * @param 'invoice'|'proforma'|'receipt' $kind
     */
    private function storeIssued(array $idoklad, int $supplierId, int $userId, string $kind, int $storedId, string $outcome): int
    {
        $pdo = $this->db->pdo();
        $pdo->beginTransaction();
        try {
            $invoiceId = $this->createIssuedFromIdoklad($idoklad, $supplierId, $userId, $kind, $outcome);
            $pdo->prepare('UPDATE invoices SET idoklad_id = ? WHERE id = ?')->execute([$storedId, $invoiceId]);
            $this->invCalc->recompute($invoiceId);
            ImportedPaidInvoicePayment::record($pdo, $invoiceId);
            if ($outcome === 'partial') {
                ImportedPaidInvoicePayment::recordPartial(
                    $pdo,
                    $invoiceId,
                    (float) $idoklad['Prices']['TotalPaid'],
                    ImportedPaymentStateMapper::normalizeDate($idoklad['DateOfPayment'] ?? null),
                );
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        if ($this->lastCreatedClientId !== null) {
            $this->touchedClientIds[$this->lastCreatedClientId] = true;
        }
        return $invoiceId;
    }

    /**
     * Číslo dokladu je u nás jedinečné napříč druhy, v iDokladu má každá řada vlastní.
     * Proforma nebo prodejka s obsazeným číslem dostane příponu; platební VS zůstane
     * původní, aby se platba dál spárovala.
     *
     * @param array<string,mixed>  $payload
     * @param 'proforma'|'receipt' $kind
     * @return array<string,mixed>
     */
    private function avoidNumberCollision(array $payload, string $kind, int $supplierId): array
    {
        $number = (string) $payload['varsymbol'];
        $stmt = $this->db->pdo()->prepare('SELECT 1 FROM invoices WHERE supplier_id = ? AND varsymbol = ? LIMIT 1');
        $stmt->execute([$supplierId, $number]);
        if ($stmt->fetchColumn() === false) {
            return $payload;
        }
        $suffix = $kind === 'proforma' ? '-ZAL' : '-PD';
        $payload['varsymbol'] = substr($number, 0, 20 - strlen($suffix)) . $suffix;
        $payload['payment_variable_symbol'] ??= VariableSymbolNormalizer::digits($number) ?: null;
        return $payload;
    }

    /**
     * Jak doklad skončí. Náhled i ostrý import vycházejí ze stejného rozhodnutí.
     *
     * @param array<string,mixed>            $doc
     * @param 'invoice'|'proforma'|'receipt' $kind
     * @return array{0: 'paid'|'partial'|'issued'|'draft', 1: ?string} stav a důvod ponechaného konceptu
     */
    private function plannedOutcome(array $doc, string $kind, string $invoiceType, int $supplierId): array
    {
        $status = (int) ($doc['PaymentStatus'] ?? 0);
        $paid = ImportedPaymentStateMapper::fromIdoklad($doc) !== null;
        if ($kind === 'invoice' && $paid) {
            return ['paid', null];
        }
        // Neuhrazený dobropis zůstává konceptem.
        if ($invoiceType === 'credit_note') {
            return ['draft', null];
        }
        if ($invoiceType !== 'proforma') {
            $date = substr((string) ($doc['DateOfTaxing'] ?? $doc['DateOfIssue'] ?? date('Y-m-d')), 0, 10);
            $lock = $this->documentLocks->forDate($supplierId, $date);
            if ($lock->dateLocked || $lock->inClosedPeriod || $lock->inClosingPeriod) {
                return ['draft', 'patří do uzavřeného nebo uzamčeného období'];
            }
            $filed = $this->filedPeriods->describe($supplierId, $date);
            if ($filed !== null) {
                return ['draft', 'období má podané ' . $filed];
            }
        }
        if ($kind === 'receipt' || $paid) {
            return ['paid', null];
        }
        if ($status === 2) {
            return (float) ($doc['Prices']['TotalPaid'] ?? 0) > 0.0
                ? ['partial', null]
                : ['draft', 'je částečně uhrazená a iDoklad nevrátil uhrazenou částku'];
        }
        return ['issued', null];
    }

    /** @param array<string,int> $outcomes */
    private static function outcomeSummary(array $outcomes, bool $dryRun): string
    {
        if ($outcomes === []) return '';
        return sprintf(
            $dryRun
                ? ' Náhled: rovnou se vystaví %d (z toho částečně uhrazených %d), jako zaplacené %d, koncept %d.'
                : ' Vystaveno %d (z toho částečně uhrazených %d), zaplacených %d, konceptů %d.',
            ($outcomes['issued'] ?? 0) + ($outcomes['partial'] ?? 0),
            $outcomes['partial'] ?? 0,
            $outcomes['paid'] ?? 0,
            $outcomes['draft'] ?? 0,
        );
    }

    /**
     * Způsob úhrady prodejky z jejích plateb a číselníku `PaymentOptions` účtu. Nejde-li
     * určit (nebo jich je víc), je `other`.
     *
     * @param array<string,mixed> $receipt
     * @return 'card'|'cash'|'bank_transfer'|'other'
     */
    private function receiptPaymentMethod(array $receipt, int $supplierId): string
    {
        $methods = [];
        foreach ($receipt['Payments'] ?? [] as $payment) {
            $option = $payment['PaymentOption'] ?? null;
            $label = is_array($option) ? ($option['Code'] ?? '') . ' ' . ($option['Name'] ?? '') : '';
            if (trim($label) === '') {
                $label = $this->paymentOptionLabels($supplierId)[(int) ($payment['PaymentOptionId'] ?? 0)] ?? '';
            }
            $methods[self::paymentMethodFromLabel($label)] = true;
        }
        return count($methods) === 1 ? array_key_first($methods) : 'other';
    }

    /** @return 'card'|'cash'|'bank_transfer'|'other' */
    public static function paymentMethodFromLabel(string $label): string
    {
        $label = mb_strtolower($label);
        return match (true) {
            str_contains($label, 'kart') || str_contains($label, 'card') => 'card',
            str_contains($label, 'hotov') || str_contains($label, 'cash') => 'cash',
            str_contains($label, 'převod') || str_contains($label, 'bank') => 'bank_transfer',
            default => 'other',
        };
    }

    /** @return array<int,string> */
    private function paymentOptionLabels(int $supplierId): array
    {
        if ($this->paymentOptions === null) {
            $options = [];
            foreach ($this->idoklad->getAll($supplierId, 'PaymentOptions') as $option) {
                $options[(int) ($option['Id'] ?? 0)] = ($option['Code'] ?? '') . ' ' . ($option['Name'] ?? '');
            }
            // Až po úplném stažení: nedotažený číselník by dalším prodejkám tiše dal `other`.
            $this->paymentOptions = $options;
        }
        return $this->paymentOptions;
    }

    /**
     * Import cenových nabídek (SalesOrders) → `sales_quotes`. Nabídky jsou součást komerčního
     * modulu (route `/api/sales-quotes` je za licencí), takže bez něj se krok přeskočí stejně
     * jako přístup přes API.
     *
     * Klient se páruje přes aktuální kontakt iDokladu (`PartnerId`), ne podle historické
     * adresy na nabídce (ta bývá jiná). Zachová se původní číslo, datum vystavení i částky.
     * Stahuje se vždy všechno, duplicity vyřadí kontrola `idoklad_id`.
     */
    private function importSalesQuotes(int $jobId, int $supplierId, int $userId, bool $dryRun): void
    {
        $this->jobs->updateProgress($jobId, ['current_step' => 'Importing quotes…', 'processed' => 0]);
        if (!$this->commercial->isAvailable()) {
            $this->jobs->appendLog($jobId, 'Cenové nabídky: přeskočeno (vyžadují komerční modul).');
            return;
        }
        $this->jobs->appendLog($jobId, 'Stahuji cenové nabídky z iDoklad…');

        $created = 0; $skipped = 0; $failed = 0; $processed = 0; $statuses = [];
        foreach ($this->idoklad->getAll($supplierId, 'SalesOrders') as $order) {
            $processed++;
            if ($processed % self::PROGRESS_FLUSH_EVERY === 0) {
                $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped, 'failed_count' => $failed]);
                $this->checkCancel($jobId);
            }
            $idokladId = (int) ($order['Id'] ?? 0);
            if ($idokladId === 0) continue;

            $stmt = $this->db->pdo()->prepare('SELECT id FROM sales_quotes WHERE supplier_id = ? AND idoklad_id = ? LIMIT 1');
            $stmt->execute([$supplierId, $idokladId]);
            if ($stmt->fetchColumn() !== false) { $skipped++; continue; }
            [$status, $uncertain] = self::idokladQuoteStatus($order);
            try {
                if ($dryRun) {
                    self::quoteTotals($order);
                } else {
                    $this->createQuoteFromIdoklad($order, $supplierId, $userId);
                }
                $created++;
                $statuses[$status] = ($statuses[$status] ?? 0) + 1;
                if ($uncertain) {
                    $this->jobs->appendLog($jobId, 'Nabídka ' . self::idokladDocNumber($order)
                        . ': převzata jako odeslaná, ověřte, jestli ji odběratel přijal nebo zamítl.');
                }
            } catch (\Throwable $e) {
                $failed++;
                $this->jobs->appendLog($jobId, "Nabídka #{$idokladId} (" . self::idokladDocNumber($order) . '): ' . $e->getMessage());
            }
        }
        $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped, 'failed_count' => $failed]);
        $result = $dryRun ? 'k ověření' : 'vytvořeno';
        $this->jobs->appendLog($jobId, "Cenové nabídky: {$result} {$created}, přeskočeno {$skipped}, chyby {$failed} (z {$processed})."
            . sprintf(
                ' %s: koncept %d, odeslané %d, přijaté %d, zamítnuté %d.',
                $dryRun ? 'Náhled stavů' : 'Stavy',
                $statuses['draft'] ?? 0,
                $statuses['sent'] ?? 0,
                $statuses['accepted'] ?? 0,
                $statuses['declined'] ?? 0,
            ));
    }

    /**
     * Stav nabídky podle `SalesOrders.State` (0 vytvořená, 1 nabídnutá, 2 objednaná,
     * 3 vyfakturovaná, 4 zamítnutá, 5 prošlá; SalesOrderState v iDoklad SDK) a
     * `PurchaserSentStatus`. Prošlá je u nás odeslaná nabídka po platnosti.
     *
     * @param array<string,mixed> $order
     * @return array{0:'draft'|'sent'|'accepted'|'declined', 1:bool} stav a zda je třeba ověřit reakci odběratele
     */
    public static function idokladQuoteStatus(array $order): array
    {
        $sent = (int) ($order['PurchaserSentStatus'] ?? 0) === 1;
        return match ((int) ($order['State'] ?? 0)) {
            2, 3    => ['accepted', false],
            4       => ['declined', false],
            1, 5    => ['sent', true],
            default => $sent ? ['sent', true] : ['draft', false],
        };
    }

    private static function quoteTotals(array $order): array
    {
        if (empty($order['Items']) || !is_array($order['Items'])) {
            throw new \RuntimeException('Nabídka nemá žádné položky.');
        }
        $net = $gross = 0.0;
        foreach ($order['Items'] as $idx => $line) {
            $prices = $line['Prices'] ?? [];
            if (!is_numeric($line['Amount'] ?? null) || (float) $line['Amount'] <= 0
                || !is_numeric($line['VatRate'] ?? null) || !is_numeric($prices['TotalWithoutVat'] ?? null)
                || !is_numeric($prices['TotalWithVat'] ?? null)) {
                throw new \RuntimeException(sprintf('Řádek %d: nelze ověřit množství, cenu nebo DPH.', (int) $idx + 1));
            }
            $base = (float) $prices['TotalWithoutVat'];
            $total = (float) $prices['TotalWithVat'];
            $vat = round($base * (float) $line['VatRate'] / 100, 2);
            if (abs($total - $base - $vat) > 0.010001
                || (isset($prices['TotalVat']) && (!is_numeric($prices['TotalVat']) || abs($total - $base - (float) $prices['TotalVat']) > 0.010001))) {
                throw new \RuntimeException(sprintf('Řádek %d: částka nesouhlasí s DPH v iDokladu.', (int) $idx + 1));
            }
            $net += $base;
            $gross += $total;
        }
        foreach (['TotalWithoutVat' => $net, 'TotalWithVat' => $gross, 'TotalVat' => $gross - $net] as $key => $sum) {
            $source = $order['Prices'][$key] ?? null;
            if ($source !== null && (!is_numeric($source) || abs((float) $source - $sum) > 0.010001)) {
                throw new \RuntimeException('Součet položek nesouhlasí s částkou nabídky v iDokladu.');
            }
        }
        return ['without_vat' => round($net, 2), 'with_vat' => round($gross, 2)];
    }

    /** @param array<string,mixed> $order payload SalesOrders z iDokladu */
    private function createQuoteFromIdoklad(array $order, int $supplierId, int $userId): int
    {
        $partnerId = (int) ($order['PartnerId'] ?? 0);
        $clientId = $this->resolveClientByIdoklad($partnerId, $supplierId);
        if ($clientId === null) {
            throw new \RuntimeException("Klient s iDoklad ID {$partnerId} nenalezen — nejdřív naimportuj kontakty.");
        }
        $number = self::idokladDocNumber($order);
        $issueDate = substr((string) ($order['DateOfIssue'] ?? ''), 0, 10) ?: date('Y-m-d');
        $validUntil = substr((string) ($order['DateOfExpiration'] ?? ''), 0, 10) ?: $issueDate;

        $totals = self::quoteTotals($order);
        $items = [];
        foreach ($order['Items'] as $idx => $line) {
            $rate = (float) $line['VatRate'];
            $qty = (float) $line['Amount'];
            $prices = $line['Prices'];
            $items[] = [
                'kind'             => 'product',
                'description'      => mb_substr(trim((string) ($line['Name'] ?? $line['Description'] ?? '')) ?: 'Položka', 0, 500),
                'unit'             => ImportedItemUnit::fit($line['Unit'] ?? 'ks', ''),
                'quantity'         => $qty,
                // Ceny z iDokladu jsou po slevě, viz idokladLineNetUnitPrice().
                'unit_price'       => round((float) $prices['TotalWithoutVat'] / $qty, 6),
                'discount_percent' => 0,
                'vat_rate'         => $rate,
                // Sazbu 0 % (doklad neplátce) číselník mít nemusí, stačí procento.
                'vat_rate_id'      => $rate > 0.0 ? $this->requireVatRateId($supplierId, $rate, $issueDate, (int) $idx) : null,
            ];
        }

        $text = 'Převzato z iDokladu. Původní číslo nabídky: **' . $number . '**.';
        foreach (['Note', 'ItemsTextPrefix', 'ItemsTextSuffix'] as $key) {
            if (trim((string) ($order[$key] ?? '')) !== '') {
                $text .= "\n\n" . trim((string) $order[$key]);
            }
        }
        $first = trim((string) ($order['Description'] ?? '')) ?: (string) ($items[0]['description'] ?? '');
        $title = mb_substr($number . ' | ' . $first, 0, 190);

        return $this->quotes->create($supplierId, $userId, [
            'title'              => $title,
            'client_id'          => $clientId,
            'project_id'         => null,
            'currency_id'        => $this->resolveIssuedCurrencyId($order, $supplierId),
            'language'           => 'cs',
            'prices_include_vat' => false,
            'valid_until'        => $validUntil,
            'sections'           => [[
                'title' => 'Rozsah a cena', 'kind' => 'required', 'markdown' => $text, 'items' => $items,
            ]],
        ], [
            'number'     => $number,
            'idoklad_id' => (int) $order['Id'],
            'created_at' => $issueDate . ' 12:00:00',
            'status'     => self::idokladQuoteStatus($order)[0],
            'invoiced_in_idoklad' => (int) ($order['State'] ?? 0) === 3,
            'totals'     => $totals,
        ]);
    }

    /**
     * Anonymní karta pro prodejky bez zákazníka (hotovostní prodej). Rozpoznává se podle
     * pevného `idoklad_id`, aby nevznikla podruhé.
     */
    private const CASH_SALES_CLIENT_IDOKLAD_ID = 999999999990;

    /**
     * Posun `idoklad_id` proforem a prodejek: jejich ID se v iDokladu kryje s ID faktur
     * a narazilo by na unikátní klíč `(supplier_id, idoklad_id)`.
     */
    public const PROFORMA_ID_OFFSET = 1000000000000;
    private const RECEIPT_ID_OFFSET  = 2000000000000;

    private function cashSalesClientId(int $supplierId): int
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM clients WHERE supplier_id = ? AND idoklad_id = ? LIMIT 1');
        $stmt->execute([$supplierId, self::CASH_SALES_CLIENT_IDOKLAD_ID]);
        $id = $stmt->fetchColumn();
        if ($id !== false) return (int) $id;

        $clientId = $this->clients->create([
            'company_name' => 'Prodej v hotovosti',
            'ic' => null, 'dic' => null,
            'street' => '—', 'city' => '—', 'zip' => '00000',
            'country_iso2' => 'CZ',
            'main_email' => null, 'phone' => null,
            'language' => 'cs',
            'is_customer' => true, 'is_vendor' => false,
        ], $supplierId);
        $this->db->pdo()->prepare('UPDATE clients SET idoklad_id = ? WHERE id = ?')
            ->execute([self::CASH_SALES_CLIENT_IDOKLAD_ID, $clientId]);
        return $clientId;
    }

    /**
     * Vytvoří jednu vydanou fakturu z iDoklad payloadu.
     *
     * @param 'invoice'|'proforma'|'receipt' $kind proformy (ProformaInvoices) a prodejky
     *        (SalesReceipts) nemají `DocumentType`, druh určuje endpoint
     */
    private function createIssuedFromIdoklad(array $i, int $supplierId, int $userId, string $kind, string $outcome): int
    {
        // Resolve client by PartnerId → idoklad_id v clients
        $partnerId = (int) ($i['PartnerId'] ?? 0);
        $clientId = $this->resolveClientByIdoklad($partnerId, $supplierId);
        if ($clientId === null && $kind === 'receipt' && $partnerId === 0) {
            // Prodejka bez zákazníka patří anonymní kartě „Prodej v hotovosti“.
            $clientId = $this->cashSalesClientId($supplierId);
        }
        if ($clientId === null) {
            throw new \RuntimeException("Klient s iDoklad ID {$partnerId} nenalezen — nejdřív naimportuj kontakty.");
        }
        $this->lastCreatedClientId = $clientId;

        $invoiceType = $kind === 'proforma'
            ? 'proforma'
            : ($kind === 'receipt' ? 'invoice' : $this->mapIssuedDocumentType((int) ($i['DocumentType'] ?? 0)));

        $payload = [
            'invoice_type'     => $invoiceType,
            'client_id'        => $clientId,
            'issue_date'       => (string) ($i['DateOfIssue'] ?? date('Y-m-d')),
            'tax_date'         => $invoiceType === 'proforma' ? null : (string) ($i['DateOfTaxing'] ?? $i['DateOfIssue'] ?? date('Y-m-d')),
            'due_date'         => (string) ($i['DateOfMaturity'] ?? $i['DateOfIssue'] ?? date('Y-m-d')),
            'currency_id'      => $this->resolveIssuedCurrencyId($i, $supplierId),
            'reverse_charge'   => false,
            'language'         => 'cs',
            // varsymbol = číslo dokladu (unikátní per dodavatel), NE platební VariableSymbol (#196).
            'varsymbol'        => $this->sanitizeVarsymbol(self::idokladDocNumber($i)),
            // Platební VS z iDokladu, liší-li se od čísla dokladu (#249).
            'payment_variable_symbol' => self::idokladPaymentVariableSymbol($i),
            'payment_method'   => $kind === 'receipt' ? $this->receiptPaymentMethod($i, $supplierId) : 'bank_transfer',
        ];

        if ($kind !== 'invoice') {
            $payload = $this->avoidNumberCollision($payload, $kind, $supplierId);
        }

        $lines = [];
        foreach (($i['Items'] ?? []) as $idx => $line) {
            $rate = (float) ($line['VatRate'] ?? 0);
            $lines[] = [
                'description'            => (string) ($line['Name'] ?? $line['Description'] ?? ''),
                'quantity'               => (float) ($line['Amount'] ?? 1),
                'duration_minutes'       => TimeBilling::inferDurationMinutes(
                    $line['Amount'] ?? 1,
                    $line['Unit'] ?? 'ks',
                ),
                'unit'                   => ImportedItemUnit::fit($line['Unit'] ?? 'ks', ''),
                'unit_price_without_vat' => self::idokladLineNetUnitPrice($i, $line, (int) $idx, $rate),
                'vat_rate'               => $rate,
                'order_index'            => $idx,
            ];
        }

        // Sazba i OSS jdou přes SDÍLENÝ plánovač: iDoklad si dřív pároval sazbu vlastním
        // „nejbližší procento" napříč celou tabulkou (bez země, bez platnosti k datu,
        // bez is_reverse_charge) a o OSS nevěděl vůbec nic, takže polský doklad
        // z iDokladu skončil v českém přiznání. Plánuje se JEŠTĚ PŘED createDraft() —
        // odmítnutý řádek pak nenechá v DB doklad bez položek se spáleným číslem.
        $items = $this->planner->planIssuedItems(
            $supplierId,
            $clientId,
            (string) ($payload['tax_date'] ?? '') ?: (string) $payload['issue_date'],
            false,
            $lines,
            $this->ossWarnings,
        );

        $invoiceId = $this->invoices->createDraft($payload, $userId);

        if (!empty($items)) {
            $this->invoices->replaceItems($invoiceId, $items);
        }

        // #238: kurz z iDokladu (ExchangeRate) → jinak ČNB fallback k DUZP.
        $this->applyIssuedExchangeRate($invoiceId, $i, $supplierId);

        // #121: promítni platební stav z iDokladu (PaymentStatus 1=Paid / 3=Overpaid)
        // — zaplacené historické doklady nesmí zůstat viset jako nezaplacené pohledávky.
        // Prodejka je zaplacená k datu vystavení. Neuhrazený nebo částečně uhrazený doklad
        // se vystaví pod původním číslem z iDokladu bez upomínek ($issueUnpaid); koncept
        // zůstane, kde to určil plannedOutcome().
        $paymentState = match (true) {
            $outcome !== 'paid' => null,
            $kind === 'receipt' => ['status' => 'paid', 'paid_at' => ImportedPaymentStateMapper::normalizeDate($i['DateOfIssue'] ?? null)],
            default             => ImportedPaymentStateMapper::fromIdoklad($i),
        };
        $this->applyIssuedPaymentState(
            $invoiceId,
            $clientId,
            (int) $payload['currency_id'],
            $supplierId,
            $paymentState,
            (string) ($payload['tax_date'] ?? '') ?: (string) $payload['issue_date'],
            (string) $payload['issue_date'],
            (string) ($payload['tax_date'] ?? '') ?: (string) $payload['issue_date'],
            $outcome === 'issued' || $outcome === 'partial',
        );
        return $invoiceId;
    }

    /**
     * Aplikuje namapovaný platební stav na čerstvě importovanou vydanou fakturu
     * (issue #121). Jen pro doklady ve stavu 'draft' (guard v WHERE). Doklad opouští
     * 'draft', proto dostává snapshoty (client/supplier/bank) stejně jako file import
     * (InvoiceImportService) a IssueInvoiceAction; sent_at = issue_date 12:00 (stejná
     * aproximace jako file import).
     *
     * @param ?array{status:string, paid_at:?string} $state  null = ponechat draft, s $issueUnpaid vystavit
     * @param bool $issueUnpaid neuhrazený doklad ($state === null) vystavit (`issued`) bez automatických upomínek
     */
    private function applyIssuedPaymentState(int $invoiceId, int $clientId, int $currencyId, int $supplierId, ?array $state, string $fallbackPaidAt, string $issueDate, string $documentDate, bool $issueUnpaid = false): void
    {
        if ($state === null && $issueUnpaid) {
            $snapshots = $this->snapshots->build($clientId, $currencyId, $supplierId, null, $documentDate);
            $this->db->pdo()->prepare(
                "UPDATE invoices SET status = 'issued', auto_send_reminders = 0,
                        client_snapshot = ?, supplier_snapshot = ?, bank_snapshot = ?
                  WHERE id = ? AND status = 'draft'"
            )->execute([
                json_encode($snapshots['client'],   JSON_UNESCAPED_UNICODE),
                json_encode($snapshots['supplier'], JSON_UNESCAPED_UNICODE),
                $snapshots['bank'] !== null ? json_encode($snapshots['bank'], JSON_UNESCAPED_UNICODE) : null,
                $invoiceId,
            ]);
            return;
        }
        if ($state === null || $state['status'] !== 'paid') return;

        // Plátcovství DPH firmy k rozhodnému datu importovaného dokladu (tax ?? issue).
        $snapshots = $this->snapshots->build($clientId, $currencyId, $supplierId, null, $documentDate);
        $this->db->pdo()->prepare(
            "UPDATE invoices SET status = 'paid', paid_at = ?, sent_at = ?,
                    client_snapshot = ?, supplier_snapshot = ?, bank_snapshot = ?
              WHERE id = ? AND status = 'draft'"
        )->execute([
            $state['paid_at'] ?? $fallbackPaidAt,
            $issueDate . ' 12:00:00',
            json_encode($snapshots['client'],   JSON_UNESCAPED_UNICODE),
            json_encode($snapshots['supplier'], JSON_UNESCAPED_UNICODE),
            $snapshots['bank'] !== null ? json_encode($snapshots['bank'], JSON_UNESCAPED_UNICODE) : null,
            $invoiceId,
        ]);
    }

    /** @var array<int,true> přijaté doklady, které v tomto běhu převzaly stav uhrazeno ze zdroje */
    private array $paidPurchaseIds = [];

    /** Krytí úhrady převzaté ze zdroje, až po přepočtu částek ({@see ImportedPaidPurchase::cover()}). */
    private function coverPaidPurchase(int $purchaseId, int $supplierId): void
    {
        if (isset($this->paidPurchaseIds[$purchaseId])) {
            ImportedPaidPurchase::cover($this->db->pdo(), $purchaseId, $supplierId);
            unset($this->paidPurchaseIds[$purchaseId]);
        }
    }

    /**
     * Aplikuje 'paid' na čerstvě importovanou přijatou fakturu (issue #121).
     * Guard na status='draft' — createReceivedFromIdoklad může přes dedup guard
     * vrátit existující (už zpracovaný) doklad, ten nepřepisujeme.
     */
    private function applyPurchasePaymentState(int $purchaseId, int $supplierId, ?array $state, string $fallbackPaidAt): void
    {
        if ($state === null || $state['status'] !== 'paid') return;
        if (ImportedPaidPurchase::mark($this->db->pdo(), $purchaseId, $supplierId, $state['paid_at'] ?? $fallbackPaidAt)) {
            $this->paidPurchaseIds[$purchaseId] = true;
        }
    }

    /**
     * Import ReceivedInvoices → purchase_invoices.
     *
     * Per fork bug fix: DateOfIssue často NULL pro přijaté, fallback DateOfAccountingEvent.
     */
    private function importReceived(int $jobId, int $supplierId, int $userId, bool $dryRun, ?string $bookmarkSince = null, bool $downloadAttachments = false): void
    {
        $this->jobs->updateProgress($jobId, ['current_step' => 'Importing received invoices…', 'processed' => 0]);
        $this->jobs->appendLog($jobId, 'Stahuji přijaté faktury z iDoklad…');

        $query = self::incrementalFilter($bookmarkSince);

        $created = 0; $skipped = 0; $failed = 0; $processed = 0;
        foreach ($this->idoklad->getAll($supplierId, 'ReceivedInvoices', $query) as $idoklad) {
            $processed++;
            if ($processed % self::PROGRESS_FLUSH_EVERY === 0) {
                $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped, 'failed_count' => $failed]);
                $this->checkCancel($jobId);
            }

            $idokladId = (int) ($idoklad['Id'] ?? 0);
            if ($idokladId === 0) continue;

            $stmt = $this->db->pdo()->prepare(
                'SELECT id FROM purchase_invoices WHERE supplier_id = ? AND idoklad_id = ? LIMIT 1'
            );
            $stmt->execute([$supplierId, $idokladId]);
            if ($stmt->fetchColumn() !== false) { $skipped++; continue; }

            if ($dryRun) { $created++; continue; }

            try {
                $purchaseId = $this->createReceivedFromIdoklad($idoklad, $supplierId, $userId);
                $this->db->pdo()->prepare(
                    'UPDATE purchase_invoices SET idoklad_id = ? WHERE id = ?'
                )->execute([$idokladId, $purchaseId]);
                $this->purCalc->recompute($purchaseId);
                $this->coverPaidPurchase($purchaseId, $supplierId);
                if ($downloadAttachments) {
                    $this->archiveReceivedPdf($supplierId, $purchaseId, $idokladId);
                }
                $created++;
            } catch (\Throwable $e) {
                $failed++;
                $this->failures++;
                $this->jobs->appendLog($jobId, "Přijatá #{$idokladId}: " . $e->getMessage());
            }
        }
        $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped, 'failed_count' => $failed]);
        $this->jobs->appendLog($jobId, "Přijaté faktury: vytvořeno {$created}, přeskočeno {$skipped}, chyby {$failed} (z {$processed}).");
    }

    /**
     * Vytvoří jednu přijatou fakturu z iDoklad payloadu.
     */
    private function createReceivedFromIdoklad(array $i, int $supplierId, int $userId): int
    {
        // Resolve vendor by PartnerId → idoklad_id v clients (with is_vendor flag)
        $partnerId = (int) ($i['PartnerId'] ?? 0);
        $vendorId = $this->resolveClientByIdoklad($partnerId, $supplierId);
        if ($vendorId === null) {
            throw new \RuntimeException("Dodavatel s iDoklad ID {$partnerId} nenalezen — nejdřív naimportuj kontakty.");
        }
        // Promote na vendor (might be already-imported customer)
        $this->clients->markAsVendor($vendorId);

        // Date fallback: DateOfIssue → DateOfAccountingEvent → today (per fork bug fix)
        $issueDate = (string) ($i['DateOfIssue'] ?? $i['DateOfAccountingEvent'] ?? '') ?: date('Y-m-d');
        $taxDate   = (string) ($i['DateOfTaxing'] ?? $issueDate);
        $dueDate   = (string) ($i['DateOfMaturity'] ?? $issueDate);

        $items = [];
        foreach (($i['Items'] ?? []) as $idx => $line) {
            $rate = (float) ($line['VatRate'] ?? 0);
            $vatRateId = $this->requireVatRateId($supplierId, $rate, $taxDate, (int) $idx);
            $qty = (float) ($line['Amount'] ?? 1);
            $unitPrice = self::idokladLineNetUnitPrice($i, $line, (int) $idx, $rate);
            $durationMinutes = TimeBilling::inferDurationMinutes($qty, $line['Unit'] ?? 'ks');
            $items[] = [
                'description'            => (string) ($line['Name'] ?? $line['Description'] ?? ''),
                'quantity'               => $qty,
                'duration_minutes'       => $durationMinutes,
                'unit'                   => ImportedItemUnit::fit($line['Unit'] ?? 'ks', ''),
                'unit_price_without_vat' => $unitPrice,
                'vat_rate_id'            => $vatRateId,
                'order_index'            => $idx,
            ];
        }

        // Auto-detect reverse charge: vendor non-CZ + všechny items vat_rate=0
        // (typicky přijatá faktura z EU s reverse charge). Stejná heuristika jako AI extractor.
        $reverseCharge = $this->inferReverseChargeFromItems($vendorId, $items);

        $currencyCode = $this->idokladCurrencyCode($i, $supplierId);

        // Datum přijetí z dokladu, ne ze dne pullu (migrace 1848) — sdílené pravidlo
        // všech importních kanálů, {@see ImportedReceivedDatePolicy}.
        $receivedAt = ImportedReceivedDatePolicy::resolve(
            ImportedReceivedDatePolicy::modeForSupplier($this->db, $supplierId),
            $issueDate,
            $taxDate,
        );

        $payload = [
            'vendor_id'             => $vendorId,
            // U přijatých je `DocumentNumber` interní číslo iDokladu; číslo dodavatele je
            // `ReceivedDocumentNumber`. Preferuj to dodavatelovo (fallback na DocumentNumber).
            'vendor_invoice_number' => $this->sanitizeVendorNumber((string) ($i['ReceivedDocumentNumber'] ?? $i['DocumentNumber'] ?? '')),
            'document_kind'         => 'invoice',
            'issue_date'            => $issueDate,
            'tax_date'              => $taxDate,
            'due_date'              => $dueDate,
            'received_at'           => $receivedAt['date'],
            // C6 (§ 73/1/a): received_at zůstává i po migraci 1848 jen údajem z dokladu,
            // ne vědomým zadáním účetní → 'import', aby VatLedgerService neposunul odpočet.
            'received_at_source'    => 'import',
            'currency_id'           => $this->resolveCurrencyId($currencyCode, $supplierId, isActive: false),
            'exchange_rate'         => self::idokladExchangeRate($i),
            // Kurz přinesl cizí systém, není odvozený z data (migrace 1303) → automatické
            // přenačtení po změně DUZP ho nepřepíše. ('idoklad' zůstává jen pro historii —
            // nikdy se nezapsal a chová se stejně jako 'import'.)
            'exchange_rate_source'  => 'import',
            'reverse_charge'        => $reverseCharge,
            'language'              => 'cs',
            'items'                 => $items,
        ];

        // Dedup guard — re-import stejné faktury (typicky při opakovaném pullu z iDokladu)
        // by jinak hodil SQL 23000 duplicate key. Vrátíme existující ID.
        $existingId = $this->purchaseRepo->findIdByVendorInvoice(
            $supplierId, $vendorId,
            (string) $payload['vendor_invoice_number'],
            (string) $payload['issue_date'],
        );
        if ($existingId !== null) {
            return $existingId;
        }

        $id = $this->purchaseRepo->createDraft($payload, $userId, $supplierId);
        if (!empty($items)) {
            $this->purchaseRepo->replaceItems($id, $items);
        }
        // Stav dokladu zrcadlí iDoklad, takže jen varování o možné duplicitě s jiným datem.
        $this->purchaseRepo->flagLikelyVendorDuplicate($id, $supplierId);
        // Auto-ČNB kurz pro non-CZK fakturu pokud iDoklad neobsahoval explicitní kurz
        $this->cnbApplier->applyIfMissing(
            $id,
            $supplierId,
            $currencyCode,
            (string) ($payload['tax_date'] ?? $payload['issue_date'] ?? ''),
            $payload['exchange_rate'] ?? null,
        );

        // Seed override rekapitulace DPH dle dokladu (§ 73). iDoklad nevrací globální
        // rekapitulaci, ale per-řádek autoritativní Prices (TotalWithoutVat/TotalVat),
        // takže ji poskládáme agregací po sazbě. Chybí-li u některého řádku, neseeduje se.
        $docByRate = self::idokladVatRecap($i['Items'] ?? []);
        if ($docByRate !== []) {
            $this->purCalc->recompute($id);
            $warning = (new PurchaseVatRecapSeeder($this->purchaseRepo, $this->purCalc))->seed(
                $id,
                $supplierId,
                $docByRate,
                $currencyCode,
                false,
            );
            if ($warning !== null) {
                try {
                    $this->purchaseRepo->appendExtractionWarning($id, $supplierId, $warning);
                } catch (\Throwable) {
                    // Varování je „nice to have".
                }
            }
        }

        // #121: iDoklad eviduje doklad jako zaplacený → promítni (jen na čerstvě
        // vytvořený doklad; dedup-vrácený existující doklad výše se nemění).
        $this->applyPurchasePaymentState(
            $id,
            $supplierId,
            ImportedPaymentStateMapper::fromIdoklad($i),
            $taxDate ?: $issueDate,
        );

        $this->purchaseRepo->refreshPaymentRegistryCheck($id, $supplierId);
        return $id;
    }

    /**
     * Import ReceivedReceipts (přijaté účtenky / paragony) → purchase_invoices (document_kind='receipt').
     *
     * iDoklad endpoint GET /v3/ReceivedReceipts používá stejný paginated envelope jako
     * ReceivedInvoices, takže řídicí smyčka je shodná s importReceived(). Liší se mapování:
     * účtenky nemají splatnost ani DUZP a Partner může být null (hotovostní nákup) — viz
     * createReceiptFromIdoklad().
     */
    private function importReceipts(int $jobId, int $supplierId, int $userId, bool $dryRun, ?string $bookmarkSince = null, bool $downloadAttachments = false): void
    {
        $this->jobs->updateProgress($jobId, ['current_step' => 'Importing received receipts…', 'processed' => 0]);
        $this->jobs->appendLog($jobId, 'Stahuji přijaté účtenky z iDoklad…');

        $query = self::incrementalFilter($bookmarkSince);

        $created = 0; $skipped = 0; $failed = 0; $processed = 0;
        foreach ($this->idoklad->getAll($supplierId, 'ReceivedReceipts', $query) as $idoklad) {
            $processed++;
            if ($processed % self::PROGRESS_FLUSH_EVERY === 0) {
                $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped, 'failed_count' => $failed]);
                $this->checkCancel($jobId);
            }

            $idokladId = (int) ($idoklad['Id'] ?? 0);
            if ($idokladId === 0) continue;

            $stmt = $this->db->pdo()->prepare(
                'SELECT id FROM purchase_invoices WHERE supplier_id = ? AND idoklad_id = ? LIMIT 1'
            );
            $stmt->execute([$supplierId, $idokladId]);
            if ($stmt->fetchColumn() !== false) { $skipped++; continue; }

            if ($dryRun) { $created++; continue; }

            try {
                $purchaseId = $this->createReceiptFromIdoklad($idoklad, $supplierId, $userId);
                if ($purchaseId === null) { $skipped++; continue; } // hotovostní účtenka bez Partnera
                $this->db->pdo()->prepare(
                    'UPDATE purchase_invoices SET idoklad_id = ? WHERE id = ?'
                )->execute([$idokladId, $purchaseId]);
                $this->purCalc->recompute($purchaseId);
                $this->coverPaidPurchase($purchaseId, $supplierId);
                if ($downloadAttachments) {
                    $this->archiveReceivedPdf($supplierId, $purchaseId, $idokladId, 'ReceivedReceipt');
                }
                $created++;
            } catch (\Throwable $e) {
                $failed++;
                $this->failures++;
                $this->jobs->appendLog($jobId, "Účtenka #{$idokladId}: " . $e->getMessage());
            }
        }
        $this->jobs->updateProgress($jobId, ['processed' => $processed, 'created_count' => $created, 'skipped_count' => $skipped, 'failed_count' => $failed]);
        $this->jobs->appendLog($jobId, "Přijaté účtenky: vytvořeno {$created}, přeskočeno {$skipped}, chyby {$failed} (z {$processed}).");
    }

    /**
     * Vytvoří jednu přijatou účtenku z iDoklad payloadu jako purchase_invoice s document_kind='receipt'.
     *
     * Rozdíly oproti createReceivedFromIdoklad():
     *   • Partner je vnořený a MŮŽE být null (hotovostní nákup bez kontaktu) → doklad se naváže
     *     na sběrného systémového dodavatele „Hotovostní nákup (účtenka)" (náklad se neztratí)
     *     a importuje se bez nároku na odpočet DPH (viz níže).
     *   • Účtenka nemá splatnost (DateOfMaturity) ani DUZP (DateOfTaxing) → vše z DateOfIssue.
     *   • Číslo dokladu dodavatele je ExternalDocumentNumber (ne ReceivedDocumentNumber); často chybí.
     *   • iDoklad u účtenek nevrací hlavičkovou slevu (DiscountType/DiscountPercentage).
     */
    private function createReceiptFromIdoklad(array $i, int $supplierId, int $userId): ?int
    {
        $hdr = self::idokladReceiptHeader($i, date('Y-m-d'));

        // Hotovostní účtenka bez kontaktu (Partner == null) — dodavatele neznáme. Místo zahození
        // nákladu ji navážeme na sběrného systémového vendora a odpočet DPH necháme neuplatněný
        // (nemůžeme ověřit dodavatele ani jeho plátcovství — bezpečný default pro plátce; neplátce
        // to neřeší). Uživatel může po doplnění dodavatele odpočet povolit.
        $unknownVendor = ($hdr['partner_id'] === 0);
        if ($unknownVendor) {
            $vendorId = $this->clients->findOrCreateCashReceiptVendor($supplierId);
        } else {
            $vendorId = $this->resolveClientByIdoklad($hdr['partner_id'], $supplierId);
            if ($vendorId === null) {
                throw new \RuntimeException("Dodavatel s iDoklad ID {$hdr['partner_id']} nenalezen — nejdřív naimportuj kontakty.");
            }
            $this->clients->markAsVendor($vendorId);
        }

        // Číslo dokladu — createDraft ho vyžaduje neprázdné; hotovostní účtenka ho nemusí mít.
        // Fallback na stabilní iDoklad Id, aby dedup (vendor+číslo+datum) i re-import fungovaly.
        $vendorNumber = $this->sanitizeVendorNumber($hdr['vendor_invoice_number']);
        if ($vendorNumber === '') {
            $vendorNumber = 'UCT-' . (int) ($i['Id'] ?? 0);
        }

        $issueDate = $hdr['issue_date'];
        $taxDate   = $hdr['tax_date'];
        $dueDate   = $hdr['due_date'];

        // Položky — stejný tvar jako ReceivedInvoices (Amount/Name/Unit/VatRate + per-řádek Prices).
        // idokladNetUnitPrice() řeší i PriceType=WithVat (účtenky bývají ceny s DPH).
        $items = [];
        foreach (($i['Items'] ?? []) as $idx => $line) {
            $rate = (float) ($line['VatRate'] ?? 0);
            $vatRateId = $this->requireVatRateId($supplierId, $rate, $taxDate, (int) $idx);
            $items[] = [
                'description'            => (string) ($line['Name'] ?? $line['Description'] ?? ''),
                'quantity'               => (float) ($line['Amount'] ?? 1),
                'duration_minutes'       => TimeBilling::inferDurationMinutes(
                    $line['Amount'] ?? 1,
                    $line['Unit'] ?? 'ks',
                ),
                'unit'                   => ImportedItemUnit::fit($line['Unit'] ?? 'ks', ''),
                'unit_price_without_vat' => self::idokladNetUnitPrice($line, $rate),
                'vat_rate_id'            => $vatRateId,
                'order_index'            => $idx,
            ];
        }

        $reverseCharge = $this->inferReverseChargeFromItems($vendorId, $items);
        $currencyCode  = $this->idokladCurrencyCode($i, $supplierId);

        // Datum přijetí z dokladu, ne ze dne pullu (migrace 1848).
        $receivedAt = ImportedReceivedDatePolicy::resolve(
            ImportedReceivedDatePolicy::modeForSupplier($this->db, $supplierId),
            $issueDate,
            $taxDate,
        );

        $payload = [
            'vendor_id'             => $vendorId,
            'vendor_invoice_number' => $vendorNumber,
            'document_kind'         => 'receipt',
            'issue_date'            => $issueDate,
            'tax_date'              => $taxDate,
            'due_date'              => $dueDate,
            'received_at'           => $receivedAt['date'],
            // C6 (§ 73/1/a): received_at zůstává i po migraci 1848 jen údajem z dokladu,
            // ne vědomým zadáním účetní → 'import', aby VatLedgerService neposunul odpočet.
            'received_at_source'    => 'import',
            'currency_id'           => $this->resolveCurrencyId($currencyCode, $supplierId, isActive: false),
            'exchange_rate'         => self::idokladExchangeRate($i),
            // Kurz přinesl cizí systém, není odvozený z data (migrace 1303).
            'exchange_rate_source'  => 'import',
            'reverse_charge'        => $reverseCharge,
            // Neznámý dodavatel (hotovostní účtenka) → bez nároku na odpočet DPH. Import jde přes
            // createDraft(), který NEuplatňuje auto-none z CreatePurchaseInvoiceAction, proto explicitně.
            'vat_deduction'         => $unknownVendor ? 'none' : 'full',
            'language'              => 'cs',
            'items'                 => $items,
        ];

        // Dedup guard — re-import stejné účtenky (typicky při opakovaném pullu) by jinak hodil
        // SQL 23000 duplicate key. Vrátíme existující ID.
        $existingId = $this->purchaseRepo->findIdByVendorInvoice(
            $supplierId, $vendorId,
            (string) $payload['vendor_invoice_number'],
            (string) $payload['issue_date'],
        );
        if ($existingId !== null) {
            return $existingId;
        }

        $id = $this->purchaseRepo->createDraft($payload, $userId, $supplierId);
        if (!empty($items)) {
            $this->purchaseRepo->replaceItems($id, $items);
        }
        $this->purchaseRepo->flagLikelyVendorDuplicate($id, $supplierId);
        $this->cnbApplier->applyIfMissing(
            $id,
            $supplierId,
            $currencyCode,
            (string) ($payload['tax_date'] ?? $payload['issue_date'] ?? ''),
            $payload['exchange_rate'] ?? null,
        );

        // Seed override rekapitulace DPH z per-řádek Prices (stejně jako createReceivedFromIdoklad).
        // Účtenka nemá hlavičkovou slevu, takže recap seedujeme bezpodmínečně, je-li kompletní.
        $docByRate = self::idokladVatRecap($i['Items'] ?? []);
        if ($docByRate !== []) {
            $this->purCalc->recompute($id);
            $warning = (new PurchaseVatRecapSeeder($this->purchaseRepo, $this->purCalc))->seed(
                $id,
                $supplierId,
                $docByRate,
                $currencyCode,
                false,
            );
            if ($warning !== null) {
                try {
                    $this->purchaseRepo->appendExtractionWarning($id, $supplierId, $warning);
                } catch (\Throwable) {
                    // Varování je „nice to have".
                }
            }
        }

        // Hotovostní účtenka bez identifikace dodavatele — upozorni na revizi (odpočet je záměrně
        // neuplatněný; uživatel po doplnění dodavatele může nárok povolit).
        if ($unknownVendor) {
            try {
                $this->purchaseRepo->appendExtractionWarning(
                    $id,
                    $supplierId,
                    'Účtenka bez identifikace dodavatele (hotovostní nákup) — pro uplatnění odpočtu DPH doplňte dodavatele a povolte odpočet.',
                );
            } catch (\Throwable) {
                // Varování je „nice to have".
            }
        }

        // Účtenka/paragon je hrazená na místě → import rovnou jako zaplacená (paid_at = datum
        // vystavení). ReceivedReceipts payload obvykle PaymentStatus nenese (ověřeno živě: null),
        // takže fromIdoklad() vrátí null; přesto když by iDoklad stav úhrady vrátil, respektuj ho.
        $paymentState = ImportedPaymentStateMapper::fromIdoklad($i)
            ?? ['status' => 'paid', 'paid_at' => $issueDate];
        $this->applyPurchasePaymentState($id, $supplierId, $paymentState, $issueDate);

        $this->purchaseRepo->refreshPaymentRegistryCheck($id, $supplierId);
        return $id;
    }

    /**
     * Receipt-specifické mapování hlavičky (čistá funkce, bez DB — proto unit-testovatelná).
     *
     * Účtenky se od přijatých faktur liší: Partner je vnořený a může být null (hotovostní
     * nákup), chybí splatnost (DateOfMaturity) i DUZP (DateOfTaxing) → issue/tax/due odvodíme
     * shodně z DateOfIssue; číslo dokladu dodavatele je ExternalDocumentNumber (fallback
     * DocumentNumber) — účtenka ho nemusí mít vůbec, prázdné je u document_kind='receipt' OK.
     *
     * @param array<string,mixed> $i      iDoklad ReceivedReceipt payload
     * @param string              $today  fallback datum (Y-m-d), když DateOfIssue chybí
     * @return array{partner_id:int, vendor_invoice_number:string, issue_date:string, tax_date:string, due_date:string}
     */
    public static function idokladReceiptHeader(array $i, string $today): array
    {
        $partnerId = (int) ($i['Partner']['Id'] ?? $i['PartnerId'] ?? 0);
        $issueDate = (string) ($i['DateOfIssue'] ?? '') ?: $today;

        return [
            'partner_id'            => $partnerId,
            'vendor_invoice_number' => (string) ($i['ExternalDocumentNumber'] ?? $i['DocumentNumber'] ?? ''),
            'issue_date'            => $issueDate,
            'tax_date'              => $issueDate,
            'due_date'              => $issueDate,
        ];
    }

    /**
     * Poskládá rekapitulaci DPH po sazbách z iDoklad řádkových Prices (autoritativní
     * hodnoty z iDokladu). Vrací rateKey => kladné `{base, vat}`. Když některý řádek
     * Prices nemá, vrátí prázdné pole (neseedujeme z neúplných dat).
     *
     * @param array<int,array<string,mixed>> $lines
     * @return array<string,array{base:float,vat:float}>
     */
    private static function idokladVatRecap(array $lines): array
    {
        $out = [];
        foreach ($lines as $line) {
            $rate = (float) ($line['VatRate'] ?? 0);
            if ($rate <= 0.0) {
                continue; // 0 % / osvobozeno → neseedujeme
            }
            $prices = $line['Prices'] ?? null;
            if (!is_array($prices) || !isset($prices['TotalWithoutVat'], $prices['TotalVat'])) {
                return []; // chybí autoritativní data → neseedovat
            }
            $key = number_format($rate, 2, '.', '');
            if (!isset($out[$key])) {
                $out[$key] = ['base' => 0.0, 'vat' => 0.0];
            }
            $out[$key]['base'] += abs((float) $prices['TotalWithoutVat']);
            $out[$key]['vat']  += abs((float) $prices['TotalVat']);
        }
        return $out;
    }

    // ── Helpers ───────────────────────────────────────────────────────

    private function resolveClientByIdoklad(int $partnerId, int $supplierId): ?int
    {
        if ($partnerId === 0) return null;
        $stmt = $this->db->pdo()->prepare(
            'SELECT id FROM clients WHERE supplier_id = ? AND idoklad_id = ? LIMIT 1'
        );
        $stmt->execute([$supplierId, $partnerId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * Lookup or auto-create currency. Pro vydané faktury (issued) je třeba is_active=1
     * (musíme mít bankovní účet); pro přijaté stačí is_active=0 (jen pro nákupní cyklus).
     */
    private function resolveCurrencyId(string $code, int $supplierId, bool $isActive): int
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
             VALUES (?, ?, ?, ?, ?, ?, 2, ?, 0)'
        )->execute([$supplierId, $code, $code, $code, $code, $code, $isActive ? 1 : 0]);
        return (int) $pdo->lastInsertId();
    }

    /**
     * Účet vydané faktury podle historických údajů `MyAddress` z iDokladu.
     *
     * Jedna měna může mít v MyInvoice více bankovních účtů. Samotný CurrencyId
     * proto nestačí: nejprve hledáme přesnou dvojici číslo účtu + kód banky
     * uloženou na konkrétní faktuře. Výchozí účet měny je pouze fallback pro
     * doklady bez bankovních údajů nebo bez jednoznačné lokální shody.
     *
     * @param array<string,mixed> $doc
     */
    private function resolveIssuedCurrencyId(array $doc, int $supplierId): int
    {
        $code = $this->idokladCurrencyCode($doc, $supplierId);
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, account_number, bank_code, iban FROM currencies
              WHERE supplier_id = ? AND code = ? AND is_active = 1
              ORDER BY is_default DESC, id ASC'
        );
        $stmt->execute([$supplierId, strtoupper(trim($code)) ?: 'CZK']);
        $accounts = $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];

        $matchedId = self::matchIssuedBankAccount($doc, $accounts);
        if ($matchedId !== null) {
            return $matchedId;
        }

        $address = is_array($doc['MyAddress'] ?? null) ? $doc['MyAddress'] : [];
        if (trim((string) ($address['AccountNumber'] ?? '')) !== '') {
            $this->logger->warning('iDoklad issued invoice bank account was not matched uniquely; using currency default', [
                'supplier_id' => $supplierId,
                'idoklad_id'  => (int) ($doc['Id'] ?? 0),
                'bank_code'   => trim((string) ($address['BankCode'] ?? '')) ?: null,
                'currency'    => strtoupper(trim($code)) ?: 'CZK',
            ]);
        }

        return $this->resolveCurrencyId($code, $supplierId, isActive: true);
    }

    /**
     * @param array<string,mixed> $doc
     * @param list<array{id:mixed,account_number:mixed,bank_code:mixed,iban?:mixed}> $accounts
     */
    public static function matchIssuedBankAccount(array $doc, array $accounts): ?int
    {
        $address = is_array($doc['MyAddress'] ?? null) ? $doc['MyAddress'] : [];
        $accountNumber = trim((string) ($address['AccountNumber'] ?? ''));
        $bankCode = preg_replace('/\D/', '', (string) ($address['BankCode'] ?? '')) ?? '';
        if ($accountNumber === '') {
            return null;
        }

        $matches = [];
        foreach ($accounts as $account) {
            $iban = isset($account['iban']) && is_string($account['iban']) ? $account['iban'] : null;
            if (!AccountNumberNormalizer::matchesAny($accountNumber, $account['account_number'] ?? null, $iban)) {
                continue;
            }

            $candidateBank = preg_replace('/\D/', '', (string) ($account['bank_code'] ?? '')) ?? '';
            if ($candidateBank === '' && $iban !== null) {
                $candidateBank = AccountNumberNormalizer::czechIbanBankCode($iban) ?? '';
            }
            if ($bankCode !== '' && $candidateBank !== $bankCode) {
                continue;
            }
            $matches[] = (int) $account['id'];
        }

        return count($matches) === 1 ? $matches[0] : null;
    }

    /**
     * ISO kód měny dokladu. iDoklad list endpointy vrací jen `CurrencyId` (int) — přeložíme
     * přes /Currencies mapu. Fallback na legacy nested `Currency.Code` / `CurrencyCode`, pak CZK.
     */
    private function idokladCurrencyCode(array $doc, int $supplierId): string
    {
        $cid = (int) ($doc['CurrencyId'] ?? 0);
        if ($cid > 0) {
            $map = $this->idoklad->currencyCodeMap($supplierId);
            if (isset($map[$cid])) return $map[$cid];
        }
        $code = strtoupper(trim((string) ($doc['Currency']['Code'] ?? $doc['CurrencyCode'] ?? '')));
        if ($code === '' && $cid === 0) return 'CZK';
        if (!preg_match('/^[A-Z]{3}$/D', $code)) throw new \RuntimeException("Nelze určit měnu dokladu (CurrencyId {$cid}).");
        return $code;
    }

    /**
     * Kurz dokladu přepočtený na „kolik CZK za 1 jednotku měny".
     *
     * iDoklad drží kurz jako `ExchangeRate` na `ExchangeRateAmount` jednotek (u měn jako
     * HUF/JPY je Amount=100). Náš model očekává kurz na 1 jednotku → dělíme. Bez toho byl
     * kurz u těchto měn 100× špatně (viz #80 audit).
     */
    public static function idokladExchangeRate(array $doc): ?float
    {
        if (!isset($doc['ExchangeRate'])) return null;
        $rate = (float) $doc['ExchangeRate'];
        $amount = (float) ($doc['ExchangeRateAmount'] ?? 1);
        if ($amount > 0.0 && $amount !== 1.0) {
            $rate /= $amount;
        }
        return $rate;
    }

    /**
     * ISO2 země kontaktu. iDoklad list endpoint vrací jen `CountryId` (int) — přeložíme
     * přes /Countries mapu. Fallback na legacy nested `Country.Code`, pak CZ.
     */
    private function idokladCountryIso2(array $contact, int $supplierId): string
    {
        $cid = (int) ($contact['CountryId'] ?? 0);
        if ($cid > 0) {
            $map = $this->idoklad->countryCodeMap($supplierId);
            if (isset($map[$cid])) return $map[$cid];
        }
        return strtoupper((string) ($contact['Country']['Code'] ?? 'CZ')) ?: 'CZ';
    }

    /**
     * @return array<int, float>  id → rate_percent
     */
    private function loadVatRateMap(): array
    {
        // vat_rates nemá is_active — platnost se řídí valid_from/valid_to (k dnešku).
        $rows = $this->db->pdo()->query(
            'SELECT id, rate_percent FROM vat_rates
              WHERE (valid_from IS NULL OR valid_from <= CURDATE())
                AND (valid_to   IS NULL OR valid_to   >= CURDATE())'
        )->fetchAll(\PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) {
            $map[(int) $r['id']] = (float) $r['rate_percent'];
        }
        return $map;
    }

    /**
     * Sazba řádku PŘIJATÉHO dokladu — nebo tvrdá chyba dokladu.
     *
     * Fallback na tuzemských 21 % tu být NESMÍ, i když bez `vat_rate_id` řádek poruší FK:
     * z německých 19 % udělal českou základní sazbu a cizí daň se dostala na ř. 41 + KH B.3
     * jako nárok na odpočet. {@see \MyInvoice\Service\Vat\VatRateMatch} to zakazuje
     * výslovně („tichý fallback na jinou sazbu je zakázaný") a VYDANÁ strana se tak chová
     * odjakživa ({@see OssItemPlanner::planIssuedItems()}). Nenamapovaný doklad se v importu
     * zaznamená jako chybný i s hláškou resolveru, ať uživatel ví, kterou sazbu doplnit.
     */
    private function requireVatRateId(int $supplierId, float $ratePercent, string $onDate, int $index): int
    {
        $match = $this->planner->resolveDomesticRate($supplierId, $ratePercent, $onDate);
        if (!$match->found()) {
            throw new \RuntimeException(sprintf('Položka č. %d: %s', $index + 1, $match->message));
        }
        return (int) $match->id;
    }

    /**
     * Má doklad slevu na celý doklad (DiscountType=OnDocument=3)?
     *
     * Ceny po slevě (`Items[].Prices.TotalWithoutVat` / `TotalWithVat`) ji už obsahují,
     * zadaná jednotková cena ne. Hlavičková sleva se proto nikdy nepřenáší zvlášť.
     *
     * @param array<string,mixed> $doc payload dokladu z iDokladu
     */
    public static function idokladHasDocumentDiscount(array $doc): bool
    {
        return (int) ($doc['DiscountType'] ?? 0) === 3 && (float) ($doc['DiscountPercentage'] ?? 0) > 0.0;
    }

    /**
     * Netto jednotková cena řádku pro import dokladu. U slevy na celý doklad přijímá jen
     * cenu, která slevu prokazatelně obsahuje; z jednotkové ceny ji spolehlivě určit nejde,
     * a tak doklad skončí chybou konkrétního řádku místo tichého převzetí plné ceny.
     *
     * @param array<string,mixed> $doc
     * @param array<string,mixed> $line
     */
    public static function idokladLineNetUnitPrice(array $doc, array $line, int $index, float $vatRate): float
    {
        $prices = is_array($line['Prices'] ?? null) ? $line['Prices'] : [];
        if (self::idokladHasDocumentDiscount($doc)
            && ((float) ($line['Amount'] ?? 1) == 0.0 || !is_numeric($prices['TotalWithoutVat'] ?? null) && !is_numeric($prices['TotalWithVat'] ?? null))
        ) {
            throw new \RuntimeException(sprintf(
                'Řádek %d „%s": doklad má slevu na celý doklad, ale iDoklad nevrátil cenu řádku po slevě. '
                . 'Zadejte doklad ručně.',
                $index + 1,
                (string) ($line['Name'] ?? $line['Description'] ?? ''),
            ));
        }
        return self::idokladNetUnitPrice($line, $vatRate);
    }

    /**
     * Netto jednotková cena (bez DPH, po případné položkové slevě) z iDoklad v3 položky.
     *
     * iDoklad v3 GET model NEMÁ top-level `UnitPrice` — zadaná cena je vnořená v
     * `Prices.UnitPrice` a je v `PriceType` dokladu (WithVat=0 je DEFAULT!). Autoritativní
     * netto je `Prices.TotalWithoutVat` (už po položkové slevě), takže ho vydělíme
     * množstvím. Bez toho se `$line['UnitPrice']` vždy vyhodnotilo jako 0 → všechny
     * importované faktury (vydané i přijaté) měly 0 Kč (viz #80).
     *
     * Fallback (kdyby `Prices` chyběl): `Prices.UnitPrice` / legacy top-level `UnitPrice`
     * převedený dle PriceType na netto a po položkové slevě.
     */
    public static function idokladNetUnitPrice(array $line, float $vatRate): float
    {
        $prices = is_array($line['Prices'] ?? null) ? $line['Prices'] : [];
        $qty = (float) ($line['Amount'] ?? 1);

        if (is_numeric($prices['TotalWithoutVat'] ?? null) && $qty != 0.0) {
            return round((float) $prices['TotalWithoutVat'] / $qty, 4);
        }

        // Celkem s DPH je stejně jako základ po slevách.
        if (is_numeric($prices['TotalWithVat'] ?? null) && $qty != 0.0) {
            return round((float) $prices['TotalWithVat'] / (1 + max(0.0, $vatRate) / 100.0) / $qty, 4);
        }

        $unitPrice = (float) ($prices['UnitPrice'] ?? $line['UnitPrice'] ?? 0);
        // PriceType: 0 = WithVat (iDoklad default), 1 = WithoutVat, 2 = OnlyBase
        if ((int) ($line['PriceType'] ?? 0) === 0 && $vatRate > 0.0) {
            $unitPrice /= (1 + $vatRate / 100.0);
        }
        $itemDiscount = (float) ($line['DiscountPercentage'] ?? 0);
        if ($itemDiscount > 0) {
            $unitPrice *= (1 - $itemDiscount / 100.0);
        }
        return round($unitPrice, 4);
    }

    /**
     * Heuristika reverse charge (přenesená daňová povinnost):
     *   - vendor je v non-CZ zemi (EU/třetí země)
     *   - všechny items mají vat_rate = 0
     *
     * Stejná logika jako AiPdfExtractor::inferReverseCharge — duplikováno bez společného
     * helperu (kvůli rozdílným tvarům items + vat_rate_id mapy).
     */
    private function inferReverseChargeFromItems(int $vendorId, array $items): bool
    {
        if (empty($items)) return false;
        $vatRates = $this->loadVatRateMap();
        foreach ($items as $it) {
            $rateId = (int) ($it['vat_rate_id'] ?? 0);
            $ratePercent = $vatRates[$rateId] ?? null;
            if ($ratePercent !== null && (float) $ratePercent > 0.0) return false;
        }
        try {
            $stmt = $this->db->pdo()->prepare(
                'SELECT co.iso2 FROM clients c JOIN countries co ON co.id = c.country_id WHERE c.id = ?'
            );
            $stmt->execute([$vendorId]);
            $iso2 = (string) $stmt->fetchColumn();
            return $iso2 !== '' && $iso2 !== 'CZ';
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * iDoklad DocumentType pro vydané faktury:
     *   0 = Regular invoice
     *   1 = Proforma invoice
     *   2 = Tax document for advance payment
     *   3 = Final invoice (po proforma)
     *   5 = Credit note (= IssuedInvoiceCorrection separátní endpoint)
     */
    private function mapIssuedDocumentType(int $docType): string
    {
        return match ($docType) {
            1       => 'proforma',
            5       => 'credit_note',
            default => 'invoice',
        };
    }

    /**
     * Sanitize varsymbol pro DB column (varchar 20, [A-Za-z0-9_-]).
     */
    private function sanitizeVarsymbol(string $vs): string
    {
        $vs = preg_replace('/[^A-Za-z0-9_-]/', '', $vs) ?? '';
        if ($vs === '') return 'IDOKLAD-' . substr((string) random_int(1000, 9999), 0, 4);
        return substr($vs, 0, 20);
    }

    private function sanitizeVendorNumber(string $vn): string
    {
        return ImportedVendorNumber::sanitize($vn, 'IDOKLAD-import');
    }

    /**
     * Import CreditNotes (dobropisy k vystaveným fakturám).
     * Mají CreditedInvoiceId odkazující na původní fakturu (idoklad_id),
     * což mapujeme na invoices.parent_invoice_id (po lookup do clients/invoices
     * podle naší db-side idoklad_id).
     */
    private function importIssuedCorrections(int $jobId, int $supplierId, int $userId, bool $dryRun, ?string $bookmarkSince = null, bool $downloadAttachments = false): void
    {
        $this->jobs->updateProgress($jobId, ['current_step' => 'Importing credit notes…']);
        $this->jobs->appendLog($jobId, 'Stahuji dobropisy z iDoklad…');

        // Týž pre-flight jako u vydaných faktur — dobropis prochází derivací stejně.
        $codebookProblem = $this->planner->codebookProblem($supplierId, 'Import dobropisů se nespustil.');
        if ($codebookProblem !== null) {
            $this->jobs->appendLog($jobId, $codebookProblem);
            throw new \RuntimeException($codebookProblem);
        }

        $query = self::incrementalFilter($bookmarkSince);
        $created = 0; $skipped = 0; $failed = 0;

        foreach ($this->idoklad->getAll($supplierId, 'CreditNotes', $query) as $i) {
            $idokladId = (int) ($i['Id'] ?? 0);
            if ($idokladId === 0) continue;

            $pdo = $this->db->pdo();
            // Dedup — dobropisy jsou v `invoices` tabulce s invoice_type='credit_note'
            $stmt = $this->db->pdo()->prepare(
                'SELECT id FROM invoices WHERE supplier_id = ? AND idoklad_id = ? LIMIT 1'
            );
            $stmt->execute([$supplierId, $idokladId]);
            $existingId = $stmt->fetchColumn();
            if ($existingId !== false) {
                $skipped++;
                if (!$dryRun) {
                    try {
                        $pdo->beginTransaction();
                        $finished = $this->finishInterruptedCreditNote($jobId, $supplierId, (int) $existingId, $i);
                        $pdo->commit();
                        if ($finished && $downloadAttachments) {
                            $this->archiveIssuedPdf($jobId, $supplierId, (int) $existingId, $idokladId, $i, 'credit_note');
                        }
                    } catch (\Throwable $e) {
                        if ($pdo->inTransaction()) {
                            $pdo->rollBack();
                        }
                        $failed++;
                        $this->failures++;
                        $this->jobs->appendLog($jobId, "Dobropis #{$idokladId}: " . $e->getMessage());
                    }
                }
                continue;
            }

            if ($dryRun) { $created++; continue; }

            try {
                // Create as invoice_type='credit_note' + parent reference
                $partnerId = (int) ($i['PartnerId'] ?? 0);
                $clientId = $this->resolveClientByIdoklad($partnerId, $supplierId);
                if ($clientId === null) {
                    throw new \RuntimeException("Klient #{$partnerId} nenalezen — naimportuj nejdřív kontakty.");
                }
                $this->touchedClientIds[$clientId] = true;

                // Resolve parent invoice (iDoklad CreditNotes nese odkaz v CreditedInvoiceId)
                $parentIdokladId = (int) ($i['CreditedInvoiceId'] ?? 0);
                $parentInvoiceId = null;
                if ($parentIdokladId > 0) {
                    $s = $this->db->pdo()->prepare(
                        "SELECT id FROM invoices WHERE supplier_id = ? AND idoklad_id = ? AND client_id = ? AND invoice_type = 'invoice' LIMIT 1"
                    );
                    $s->execute([$supplierId, $parentIdokladId, $clientId]);
                    $pid = $s->fetchColumn();
                    $parentInvoiceId = $pid !== false ? (int) $pid : null;
                }

                $payload = [
                    'invoice_type'      => 'credit_note',
                    'parent_invoice_id' => $parentInvoiceId,
                    'client_id'         => $clientId,
                    'issue_date'        => (string) ($i['DateOfIssue'] ?? date('Y-m-d')),
                    'tax_date'          => (string) ($i['DateOfTaxing'] ?? $i['DateOfIssue'] ?? date('Y-m-d')),
                    'due_date'          => (string) ($i['DateOfMaturity'] ?? $i['DateOfIssue'] ?? date('Y-m-d')),
                    'currency_id'       => $this->resolveIssuedCurrencyId($i, $supplierId),
                    'reverse_charge'    => false,
                    'language'          => 'cs',
                    // varsymbol = číslo dokladu (unikátní per dodavatel), NE platební VariableSymbol (#196).
                    'varsymbol'         => $this->sanitizeVarsymbol(self::idokladDocNumber($i)),
                    'payment_variable_symbol' => self::idokladPaymentVariableSymbol($i),
                    'payment_method'    => 'bank_transfer',
                ];
                $lines = [];
                foreach (($i['Items'] ?? []) as $idx => $line) {
                    $rate = (float) ($line['VatRate'] ?? 0);
                    $lines[] = [
                        'description'            => (string) ($line['Name'] ?? $line['Description'] ?? ''),
                        'quantity'               => (float) ($line['Amount'] ?? 1),
                        'duration_minutes'       => TimeBilling::inferDurationMinutes(
                            $line['Amount'] ?? 1,
                            $line['Unit'] ?? 'ks',
                        ),
                        'unit'                   => ImportedItemUnit::fit($line['Unit'] ?? 'ks', ''),
                        'unit_price_without_vat' => self::idokladLineNetUnitPrice($i, $line, (int) $idx, $rate),
                        'vat_rate'               => $rate,
                        'order_index'            => $idx,
                    ];
                }
                // Dobropis prochází derivací stejně jako faktura — oprava plnění
                // vykázaného v OSS se do OSS podání musí vrátit taky, jinak by šla
                // do tuzemského přiznání a snížila českou daň místo polské.
                $items = $this->planner->planIssuedItems(
                    $supplierId,
                    $clientId,
                    (string) ($payload['tax_date'] ?? '') ?: (string) $payload['issue_date'],
                    false,
                    $lines,
                    $this->ossWarnings,
                );

                $pdo->beginTransaction();
                $invoiceId = $this->invoices->createDraft($payload, $userId);
                $this->db->pdo()->prepare(
                    'UPDATE invoices SET idoklad_id = ? WHERE id = ?'
                )->execute([$idokladId, $invoiceId]);

                if (!empty($items)) {
                    $this->invoices->replaceItems($invoiceId, $items);
                }
                // `oss_original_period` se ZÁMĚRNĚ nedoplňuje — iDoklad neříká, do kterého
                // OSS období patřil původní doklad, a odhad „předchozí kvartál" by opravu
                // vykázal do cizího období. Řádek to hlásí varováním.
                foreach ($items as $item) {
                    if ((int) ($item['oss_applicable'] ?? 0) === 1) {
                        $this->ossWarnings[] = 'OSS řádek na dobropisu vyžaduje doplnění PŮVODNÍHO OSS období '
                            . '(RRRRQn) — import ho nedoplňuje a bez něj se oprava vykáže do běžného období';
                        break;
                    }
                }
                // #238: kurz z iDokladu (ExchangeRate) → jinak ČNB fallback k DUZP.
                $this->applyIssuedExchangeRate($invoiceId, $i, $supplierId);
                // #121: vyrovnaný/uhrazený dobropis nesmí zůstat draft
                $this->applyIssuedPaymentState(
                    $invoiceId,
                    $clientId,
                    (int) $payload['currency_id'],
                    $supplierId,
                    ImportedPaymentStateMapper::fromIdoklad($i),
                    (string) ($payload['tax_date'] ?? '') ?: (string) $payload['issue_date'],
                    (string) $payload['issue_date'],
                    (string) ($payload['tax_date'] ?? '') ?: (string) $payload['issue_date'],
                );
                $this->invCalc->recompute($invoiceId);
                $pdo->commit();
                if ($downloadAttachments) {
                    $this->archiveIssuedPdf($jobId, $supplierId, $invoiceId, $idokladId, $i, 'credit_note');
                }
                $created++;
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                $failed++;
                $this->failures++;
                $this->jobs->appendLog($jobId, "Dobropis #{$idokladId}: " . $e->getMessage());
            }
            foreach ($this->ossWarnings as $warning) {
                $this->jobs->appendLog($jobId, "Dobropis #{$idokladId}: " . $warning);
            }
            $this->ossWarnings = [];
        }
        $this->jobs->updateProgress($jobId, ['created_count' => $created, 'skipped_count' => $skipped, 'failed_count' => $failed]);
        $this->jobs->appendLog($jobId, "Dobropisy: vytvořeno {$created}, přeskočeno {$skipped}, chyby {$failed}.");
    }

    /**
     * Dokončí koncept dobropisu, jehož dřívější import spadl za založením dokladu
     * (chybějící argument applyIssuedPaymentState()). Další běh ho podle `idoklad_id`
     * přeskočí, takže by zůstal konceptem navždy.
     *
     * Jako přerušený se bere jen koncept, u kterého je ta chyba zapsaná v logu dřívější
     * úlohy: z úspěšného importu se pozdější změny ze zdroje nepřebírají. Obsah se nepřepisuje.
     * Liší-li se koncept od zdroje (ruční úprava, dvojí sleva z dřívější verze), zůstane
     * beze změny a do logu se zapíše, co s ním.
     *
     * @param array<string,mixed> $i payload dobropisu z iDokladu
     */
    private function finishInterruptedCreditNote(int $jobId, int $supplierId, int $invoiceId, array $i): bool
    {
        $idokladId = (int) ($i['Id'] ?? 0);
        $stmt = $this->db->pdo()->prepare(
            "SELECT i.client_id, i.currency_id, c.code, i.issue_date, i.tax_date, i.due_date, i.varsymbol, i.payment_variable_symbol
               FROM invoices i JOIN currencies c ON c.id = i.currency_id AND c.supplier_id = i.supplier_id
              WHERE i.id = ? AND i.supplier_id = ? AND i.invoice_type = 'credit_note' AND i.status = 'draft' AND i.idoklad_id = ? FOR UPDATE"
        );
        $stmt->execute([$invoiceId, $supplierId, $idokladId]);
        $draft = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($draft === false) return false;

        $log = $this->db->pdo()->prepare(
            "SELECT 1 FROM import_jobs
              WHERE supplier_id = ? AND source = 'idoklad' AND id <> ? AND INSTR(log_text, ?) > 0 LIMIT 1"
        );
        $log->execute([$supplierId, $jobId, "Dobropis #{$idokladId}: Too few arguments"]);
        if ($log->fetchColumn() === false) return false;

        $items = $this->db->pdo()->prepare(
            'SELECT ii.description, ii.unit, ii.quantity, ii.unit_price_without_vat, COALESCE(v.rate_percent, ii.vat_rate_snapshot) AS rate
               FROM invoice_items ii LEFT JOIN vat_rates v ON v.id = ii.vat_rate_id
              WHERE ii.invoice_id = ? ORDER BY ii.order_index, ii.id FOR UPDATE'
        );
        $items->execute([$invoiceId]);
        if ((int) $draft['client_id'] !== $this->resolveClientByIdoklad((int) ($i['PartnerId'] ?? 0), $supplierId)
            || $draft['code'] !== $this->idokladCurrencyCode($i, $supplierId)
            || $draft['varsymbol'] !== $this->sanitizeVarsymbol(self::idokladDocNumber($i))
            || $draft['payment_variable_symbol'] !== self::idokladPaymentVariableSymbol($i)
            || !self::creditNoteDraftMatchesSource($draft, $items->fetchAll(\PDO::FETCH_ASSOC), $i)) {
            $this->jobs->appendLog($jobId, "Dobropis #{$idokladId}: koncept z přerušeného importu se liší od iDokladu, "
                . 'ponechán beze změny. Zkontrolujte ho; po smazání konceptu ho úplný import převezme znovu.');
            return false;
        }

        $taxDate = (string) $draft['tax_date'] ?: (string) $draft['issue_date'];
        $this->applyIssuedPaymentState(
            $invoiceId,
            (int) $draft['client_id'],
            (int) $draft['currency_id'],
            $supplierId,
            ImportedPaymentStateMapper::fromIdoklad($i),
            $taxDate,
            (string) $draft['issue_date'],
            $taxDate,
        );
        $this->invCalc->recompute($invoiceId);
        $this->touchedClientIds[(int) $draft['client_id']] = true;
        $this->jobs->appendLog($jobId, "Dobropis #{$idokladId}: dokončen koncept z dřívějšího přerušeného importu.");
        return true;
    }

    /**
     * @param array<string,mixed>       $draft
     * @param list<array<string,mixed>> $items řádky konceptu v pořadí
     * @param array<string,mixed>       $source payload z iDokladu
     */
    private static function creditNoteDraftMatchesSource(array $draft, array $items, array $source): bool
    {
        $lines = array_values($source['Items'] ?? []);
        $day = static fn (mixed $v): string => substr((string) $v, 0, 10);
        if ($lines === [] || count($items) !== count($lines)
            || $day($draft['issue_date']) !== $day($source['DateOfIssue'] ?? '')
            || $day($draft['tax_date']) !== $day($source['DateOfTaxing'] ?? $source['DateOfIssue'] ?? '')
            || $day($draft['due_date']) !== $day($source['DateOfMaturity'] ?? $source['DateOfIssue'] ?? '')
        ) {
            return false;
        }
        foreach ($lines as $idx => $line) {
            $price = self::idokladLineNetUnitPrice($source, $line, $idx, (float) ($line['VatRate'] ?? 0));
            if ($items[$idx]['description'] !== (string) ($line['Name'] ?? $line['Description'] ?? '')
                || $items[$idx]['unit'] !== ImportedItemUnit::fit($line['Unit'] ?? 'ks', '')
                || abs((float) $items[$idx]['rate'] - (float) ($line['VatRate'] ?? 0)) > 0.0001
                || abs((float) $items[$idx]['quantity'] - (float) ($line['Amount'] ?? 1)) > 0.0005
                || abs((float) $items[$idx]['unit_price_without_vat'] - $price) > 0.005
            ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Stáhne rendered PDF od iDoklad a uloží ho jako originál vydané faktury
     * (imported_pdf_*, odděleně od našeho renderu pdf_path) stejnou cestou jako ruční
     * nahrání ({@see IssuedInvoiceOriginalPdfStore}).
     */
    private function archiveIssuedPdf(int $jobId, int $supplierId, int $invoiceId, int $idokladId, array $idoklad, string $type): void
    {
        // Zdroj PDF určuje druh dokladu. ID různých druhů se v iDokladu kryjí, takže bez
        // jistého zdroje by se mohl přiložit doklad jiného odběratele.
        $resource = ['invoice' => 'IssuedInvoices', 'proforma' => 'ProformaInvoices', 'receipt' => 'SalesReceipts'][$type] ?? null;
        if ($resource === null) {
            $this->jobs->appendLog($jobId, "Doklad iDoklad #{$idokladId}: PDF dobropisu se nepřikládá, zdroj nelze jednoznačně určit.");
            return;
        }
        $pdf = $this->idoklad->downloadIssuedPdf($supplierId, $idokladId, $resource);
        if ($pdf === null) return;

        $name = ($idoklad['DocumentNumber'] ?? 'invoice') . '.pdf';
        if ($this->originalPdfs->store($invoiceId, $supplierId, $pdf, (string) $name) === null) {
            $this->logger->warning('iDoklad: originál vydané faktury se nepodařilo uložit, přeskočeno', [
                'supplier_id' => $supplierId,
                'invoice_id' => $invoiceId,
            ]);
        }
    }

    /**
     * Stáhne první archivovatelnou přílohu dokladu (typically jedna od dodavatele).
     *
     * $documentType = iDoklad Attachments scope: 'ReceivedInvoice' pro přijaté faktury,
     * 'ReceivedReceipt' pro účtenky (SDK enum 5 / 11) — přílohy žijí v odděleném scope
     * per typ dokladu, dotaz se špatným scope vrací 404/nic.
     *
     * Fotka (JPG/PNG… z telefonu — u účtenek běžný případ) se konvertuje na PDF stejnou
     * cestou jako ruční upload (ImageToPdfConverter, issue #75), vč. přejmenování na .pdf.
     */
    private function archiveReceivedPdf(int $supplierId, int $purchaseInvoiceId, int $idokladInvoiceId, string $documentType = 'ReceivedInvoice'): void
    {
        $attachments = $this->idoklad->listReceivedAttachments($supplierId, $idokladInvoiceId, $documentType);
        $picked = self::pickArchivableAttachment($attachments);
        if ($picked === null) return;
        [$pdf, $name] = $picked;

        if (!str_starts_with($pdf, '%PDF')) {
            $mime = $this->imageToPdf->detectImageMime($pdf);
            if ($mime === null) {
                return; // ani PDF, ani podporovaný obrázek — nearchivujeme
            }
            try {
                $pdf = $this->imageToPdf->convert($pdf, $mime);
            } catch (\Throwable $e) {
                $this->logger->info('iDoklad attachment image→PDF conversion failed', ['purchase_invoice_id' => $purchaseInvoiceId, 'error' => $e->getMessage()]);
                return;
            }
            $name = (string) preg_replace('/\.[^.]+$/', '', $name) . '.pdf';
        }

        $archiveRoot = (string) $this->config->get('purchase_invoice.archive_storage', '');
        if ($archiveRoot === '') {
            $uploads = (string) $this->config->get('storage.uploads_dir', '');
            $archiveRoot = $uploads !== '' ? dirname($uploads) . '/purchase-invoices'
                : \MyInvoice\Infrastructure\Config\RuntimePaths::storage('purchase-invoices');
        }
        $sha = hash('sha256', $pdf);
        $size = strlen($pdf);
        // Hash-shard layout (supplier-{id}/{2}/{16}.pdf) — sdílené s PurchaseInvoicePdfArchiver.
        $diskPath = \MyInvoice\Service\Import\PurchaseInvoicePdfArchiver::ensureShardPath($archiveRoot, $supplierId, $sha);
        if (!is_file($diskPath)) {
            @file_put_contents($diskPath, $pdf);
        }
        $relPath = \MyInvoice\Service\Import\PurchaseInvoicePdfArchiver::shardedRelPath($supplierId, $sha);
        $this->purchaseRepo->setPdfMetadata($purchaseInvoiceId, $supplierId, $relPath, $sha, $size, $name);
    }

    /**
     * Vybere z iDoklad příloh první archivovatelnou: preferuje PDF (podle přípony
     * `.pdf` NEBO magic `%PDF` — název může chybět), jinak první přílohu
     * s dekódovatelnými bajty (typicky fotka; o konverzi/odmítnutí rozhodne caller).
     *
     * Čistá funkce (bez IO) — viz IdokladAttachmentPickTest.
     *
     * @param list<array<string,mixed>> $attachments  [{FileName, FileBytes(base64)}, …]
     * @return array{0:string,1:string}|null  [raw bajty, jméno souboru] nebo null
     */
    public static function pickArchivableAttachment(array $attachments): ?array
    {
        $fallback = null;
        foreach ($attachments as $a) {
            $bytes = $a['FileBytes'] ?? null;
            if ($bytes === null || $bytes === '') continue;
            $raw = base64_decode((string) $bytes, true);
            if ($raw === false || $raw === '') continue;
            $name = (string) ($a['FileName'] ?? '');
            if (str_ends_with(strtolower($name), '.pdf') || str_starts_with($raw, '%PDF')) {
                return [$raw, $name !== '' ? $name : 'invoice.pdf'];
            }
            $fallback ??= [$raw, $name !== '' ? $name : 'attachment'];
        }
        return $fallback;
    }

    /**
     * Sestaví query pro incremental sync „od posledního importu".
     *
     * iDoklad v3 vyžaduje filtr ve tvaru `column~operator~value` (separátor `~`),
     * takže „změněno od data" je `DateLastChange~gte~YYYY-MM-DD`. Dřívější tvar
     * `DateLastChange>=…` API odmítalo s HTTP 400 „Incorrect filter format" a celý
     * incremental import (počínaje kontakty) spadl (#197).
     *
     * @return array<string,string>
     */
    public static function incrementalFilter(?string $since): array
    {
        return $since !== null ? ['filter' => "DateLastChange~gte~{$since}"] : [];
    }

    /**
     * Vybere hodnotu pro `varsymbol` importované vydané faktury / dobropisu.
     *
     * V našem modelu je `varsymbol` číslo dokladu s UNIQUE (supplier_id, varsymbol),
     * takže musí odpovídat unikátnímu číslu dokladu z iDokladu (`DocumentNumber`),
     * NE platebnímu `VariableSymbol` — ten se u paušálů/trvalých plateb opakuje a
     * kolidoval na `uq_inv_supplier_varsymbol` (#196). VariableSymbol drží jen jako
     * fallback pro případ, že by DocumentNumber chybělo.
     *
     * @param array<string,mixed> $i iDoklad doklad (v3 GET model)
     */
    public static function idokladDocNumber(array $i): string
    {
        $doc = trim((string) ($i['DocumentNumber'] ?? ''));
        if ($doc !== '') return $doc;
        return trim((string) ($i['VariableSymbol'] ?? ''));
    }

    /**
     * Platební VS importované vydané faktury (#249): iDokladový `VariableSymbol`, pokud
     * se liší od čísla dokladu. Shodný VS nebo nečíselný/delší než 10 znaků vrací null —
     * platební VS se pak odvodí z čísla dokladu, jako u ručně vystavených faktur.
     *
     * @param array<string,mixed> $i iDoklad doklad (v3 GET model)
     */
    public static function idokladPaymentVariableSymbol(array $i): ?string
    {
        $vs = trim((string) ($i['VariableSymbol'] ?? ''));
        if (!preg_match('/^\d{1,10}$/', $vs)) {
            return null;
        }
        return $vs === VariableSymbolNormalizer::forPayment(self::idokladDocNumber($i)) ? null : $vs;
    }

    /**
     * Bookmark — vrátí ISO date posledního úspěšného importu pro tento tenant.
     * Použito jako filter DateLastChange~gte~… pro incremental sync.
     */
    private function loadBookmark(int $supplierId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT idoklad_last_imported_at FROM supplier WHERE id = ?'
        );
        $stmt->execute([$supplierId]);
        $val = $stmt->fetchColumn();
        if ($val === false || $val === null) return null;
        // ISO 8601 → iDoklad chce YYYY-MM-DD
        return substr((string) $val, 0, 10);
    }
}

/**
 * Marker exception pro graceful cancel — worker break loop a markCancelled.
 */
final class CancelledException extends \RuntimeException {}
