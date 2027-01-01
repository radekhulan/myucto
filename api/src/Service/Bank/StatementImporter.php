<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\BankStatementOwnershipResolver;
use MyInvoice\Repository\SupplierBankAccountRepository;
use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Payroll\Payment\PayrollPaymentSettlementRecognizer;
use PDO;
use Psr\Log\LoggerInterface;

/**
 * Persist naparsovaného výpisu do DB (GPC nebo bank-specifický PDF parser — obojí
 * vrací stejný tvar `['header'=>..., 'transactions'=>...]`). Dedupe podle file_hash.
 */
final class StatementImporter
{
    /** Podíl už evidovaných pohybů PDF, od kterého je založení výpisu jisté zdvojení. */
    private const PDF_OVERLAP_REJECT_RATIO = 0.8;

    public function __construct(
        private readonly Connection $db,
        private readonly GpcParser $parser,
        private readonly StatementMatcher $matcher,
        // Cross-source dedup GPC ← e-mailové avízo: převezme párování (i manuální/split)
        // z už spárované avízo-transakce místo dvojího párování téže platby.
        private readonly EmailNoticeReconciler $reconciler,
        // Automatizace (mini-epic): po (re)match/importu zkusí zaúčtovat transakci.
        // Nullable — best-effort hook, fakturační tenant / tax_evidence = no-op.
        private readonly ?BankPostingService $bankPosting = null,
        private readonly ?SupplierBankAccountRepository $ownAccounts = null,
        // Mzdové odvody: výpis je zdroj pravdy, takže tady vzniká SKUTEČNÁ úhrada
        // a provizorní signál z avíza se uzavírá. Nullable — instalace bez mezd.
        private readonly ?PayrollPaymentSettlementRecognizer $payrollSettlements = null,
        private readonly ?LoggerInterface $logger = null,
        // Pravidla pohybů v daňové evidenci (issue #140) — ignorovat / zařadit v peněžním
        // deníku. Nullable a mimo daňovou evidenci no-op.
        private readonly ?\MyInvoice\Service\TaxEvidence\TaxEvidenceBankRules $taxEvidenceRules = null,
        // Návrhy úhrad jednotek SVJ do fronty k potvrzení. Firma bez profilu SVJ
        // skončí po jediném čtení profilu; nic se neúčtuje ani nepotvrzuje.
        private readonly ?\MyInvoice\Service\Property\Payments\BankProposalService $propertyProposals = null,
    ) {}

    /**
     * @param ?int $currencyId Cílový měnový účet (currencies.id). Když je zadán, jeho
     *   měna + kód banky jsou AUTORITATIVNÍ a přebijí lookup podle čísla účtu. Nutné
     *   u víceměnových účtů se sdíleným číslem (Raiffeisenbank: CZK/EUR/USD = jedno
     *   číslo), kde GPC hlavička měnu nenese a z čísla účtu ji nelze odvodit (#167).
     *   Volající (BankStatementAction) ověřuje příslušnost k supplierovi i shodu
     *   čísla účtu; tady už jen načteme code/bank_code. NULL = dnešní chování
     *   (lookup podle account_number — folder scan, jednoznačný účet).
     *
     * @return array{statement_id:int, transactions:int, matched:int, duplicate:bool,
     *               parsed_transactions:int, skipped_duplicates:int, skipped_migrated?:int, superseded_notices:int,
     *               warnings:list<array{code:string,message:string,parsed?:int,inserted?:int,skipped?:int,since?:string,until?:string}>}
     */
    public function import(string $content, string $fileName, ?int $userId, ?int $currencyId = null, array $reconciliationConfirmations = [], ?array $parsed = null, ?array $ignoreDecision = null): array
    {
        // Volající, který výpis už rozparsoval kvůli hlavičce, ho předá - soubor se
        // nečte podruhé.
        $parsed = $this->withRegisteredAccountFormat($parsed ?? $this->parser->parse($content));
        $account = $currencyId !== null ? $this->loadCurrencyById($currencyId) : $this->lookupAccount($parsed['header']['account_number']);
        $owner = $currencyId !== null ? $account : $this->lookupRegisteredOwner($parsed['header']['account_number']);
        if (!empty($account['id']) && !empty($owner['supplier_id']) && $owner['supplier_id'] === $account['supplier_id']) {
            return $this->importScoped($parsed, $content, $fileName, $userId, (int) $account['id'], (int) $account['supplier_id'], 'gpc', false, $reconciliationConfirmations, $ignoreDecision);
        }
        return $this->persist($parsed, $content, $fileName, $userId, $currencyId, 'gpc');
    }

    /**
     * GPC z banky, která čísla účtů píše ve „vnitřním formátu" (KB, MONETA: tytéž
     * číslice v jiném pořadí), převede na ediční tvar. Rozhoduje registr vlastních
     * účtů: převádí se jen tehdy, když číslo účtu z hlavičky v něm není a jeho ediční
     * podoba ano. Bez převodu by výpis nešel přiřadit účtu firmy a protiúčty by
     * nesouhlasily s pohyby z jiných zdrojů, takže by se tytéž platby založily znovu.
     *
     * @param array{header:array<string,mixed>,transactions:list<array<string,mixed>>} $parsed
     * @return array{header:array<string,mixed>,transactions:list<array<string,mixed>>}
     */
    public function withRegisteredAccountFormat(array $parsed): array
    {
        $raw = trim((string) ($parsed['header']['account_number'] ?? ''));
        $edition = GpcParser::internalToEdition($raw);
        if ($edition === null || $edition === $raw
            || $this->registeredAccounts($raw) !== [] || $this->registeredAccounts($edition) === []) {
            return $parsed;
        }
        return GpcParser::withEditionAccounts($parsed);
    }

    public function importConnected(string $content, string $fileName, ?int $userId, int $currencyId, int $supplierId, array $reconciliationConfirmations = []): array
    {
        return $this->importConnectedParsed($this->parser->parse($content), $content, $fileName, $userId, $currencyId, $supplierId, 'gpc', $reconciliationConfirmations);
    }

    public function importConnectedParsed(array $parsed, string $content, string $fileName, ?int $userId, int $currencyId, int $supplierId, string $source = 'bank_api', array $reconciliationConfirmations = []): array
    {
        return $this->importScoped($parsed, $content, $fileName, $userId, $currencyId, $supplierId, $source, true, $reconciliationConfirmations);
    }

    private function importScoped(array $parsed, string $content, string $fileName, ?int $userId, int $currencyId, int $supplierId, string $source, bool $requireActive, array $reconciliationConfirmations = [], ?array $ignoreDecision = null): array
    {
        $pdo = $this->db->pdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return $this->importScopedLocked($parsed, $content, $fileName, $userId, $currencyId, $supplierId, $source, $requireActive, $reconciliationConfirmations, $ignoreDecision);
        }
        $name = \MyInvoice\Infrastructure\Database\NamedLockName::for($this->db, 'bank-import', (string) $supplierId);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 30)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) throw new \RuntimeException('Probíhá jiný import bankovních pohybů této firmy. Opakujte načtení později.');
        try {
            return $this->importScopedLocked($parsed, $content, $fileName, $userId, $currencyId, $supplierId, $source, $requireActive, $reconciliationConfirmations, $ignoreDecision);
        } finally {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$name]);
        }
    }

    private function importScopedLocked(array $parsed, string $content, string $fileName, ?int $userId, int $currencyId, int $supplierId, string $source, bool $requireActive, array $reconciliationConfirmations = [], ?array $ignoreDecision = null): array
    {
        if (!in_array($source, ['gpc', 'bank_api', 'pdf'], true)) {
            throw new \InvalidArgumentException('Unsupported connected statement source.');
        }
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) {
            throw new \LogicException('Connected import requires its own transaction.');
        }
        // Příznak profilu SVJ se čte v tomtéž dotazu na účet, aby import firmy bez SVJ
        // neměl kvůli návrhům úhrad jednotek ani jeden dotaz navíc.
        $propertyFlag = $this->propertyProposals === null ? '' : ', ' . \MyInvoice\Service\Property\Payments\BankProposalService::profileFlagSql('currencies.supplier_id') . ' AS property_profile';
        $accountQuery = $pdo->prepare('SELECT account_number, iban, code, bank_code' . $propertyFlag . ' FROM currencies WHERE id = ? AND supplier_id = ?' . ($requireActive ? ' AND is_active = 1' : ''));
        $accountQuery->execute([$currencyId, $supplierId]);
        $account = $accountQuery->fetch(PDO::FETCH_ASSOC);
        if (!$account || !AccountNumberNormalizer::matchesAny(
            (string) $parsed['header']['account_number'], $account['account_number'], $account['iban'],
        )) {
            throw new \InvalidArgumentException('Bankovní výpis neodpovídá připojenému účtu firmy.');
        }
        $pdo->beginTransaction();
        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
                $lock = $pdo->prepare('SELECT id FROM currencies WHERE supplier_id = ? ORDER BY id FOR UPDATE');
                $lock->execute([$supplierId]);
                $lock->fetchAll(PDO::FETCH_COLUMN);
            }
            $accountQuery->execute([$currencyId, $supplierId]);
            if ($accountQuery->fetch(PDO::FETCH_ASSOC) !== $account) {
                throw new \InvalidArgumentException('Nastavení účtu se během importu změnilo. Opakujte načtení.');
            }
            if ($source === 'bank_api' && trim((string) $account['account_number']) !== '') {
                $parsed['header']['account_number'] = trim((string) $account['account_number']);
            }
            $touched = new StatementImportTransactions();
            $result = $this->persist($parsed, $content, $fileName, $userId, $currencyId, $source, true, $touched, $reconciliationConfirmations, $supplierId, $ignoreDecision, $requireActive);
            $scope = $pdo->prepare("SELECT id FROM bank_statements WHERE id = ? AND supplier_id = ? AND source = ? AND currency = ? AND COALESCE(bank_code, '') = ?");
            $scope->execute([$result['statement_id'], $supplierId, $source, $account['code'], $account['bank_code'] ?? '']);
            if ($scope->fetchColumn() === false) {
                throw new \InvalidArgumentException('Výpis nelze přiřadit připojenému účtu firmy.');
            }
            $affectedStatements = [$result['statement_id']];
            $transactionScope = $pdo->prepare('SELECT bs.id, bs.supplier_id FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id WHERE bt.id = ?');
            foreach ($touched->all() as $txId) {
                $transactionScope->execute([$txId]);
                $owner = $transactionScope->fetch(PDO::FETCH_ASSOC);
                if (!$owner || (int) $owner['supplier_id'] !== $supplierId) {
                    throw new \InvalidArgumentException('Pohyb nelze přiřadit připojenému účtu firmy.');
                }
                $affectedStatements[] = (int) $owner['id'];
            }
            $monthly = new BankApiMonthlyStatements($pdo);
            // PDF za období se do měsíčního výpisu neskládá (BankApiMonthlyStatements::PROJECTABLE),
            // zůstává samostatným dokladem i na účtu, který jinak skládá.
            if ($source === 'bank_api'
                || ($parsed['header']['period_kind'] ?? 'period') === 'day'
                || $source !== 'pdf' && $monthly->aggregatesMonthly($supplierId, (string) $parsed['header']['account_number'], (string) ($account['bank_code'] ?? ''), (string) $account['code'])) {
                $months = $monthly->projectAccount(
                    $supplierId, (string) $parsed['header']['account_number'], (string) ($account['bank_code'] ?? ''), (string) $account['code'], $userId,
                );
                $result['evidence_statement_id'] = $result['statement_id'];
                $result['statement_ids'] = $monthly->monthIds((int) $result['statement_id'], $supplierId);
                $result['statement_id'] = $result['statement_ids'][array_key_last($result['statement_ids'])];
                foreach ($months as $ids) array_push($affectedStatements, ...$ids);
                array_push($affectedStatements, ...$result['statement_ids']);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }

        $result['superseded_notices'] = 0;
        $failure = $this->processSafely($touched->toProcess(), (int) ($result['evidence_statement_id'] ?? $result['statement_id']), function () use ($pdo, $touched, $userId, &$result): void {
            $pendingIds = [];
            $state = $pdo->prepare('SELECT match_status FROM bank_transactions WHERE id = ?');
            foreach ($touched->toProcess() as $txId) {
                $state->execute([$txId]);
                $matchStatus = $state->fetchColumn();
                if ($matchStatus === 'unmatched') {
                    $pendingIds[] = $txId;
                } else {
                    if ($matchStatus === 'auto_exact') $this->matcher->match($txId);
                    $this->bankPosting?->handleTransaction($txId, $userId);
                }
            }
            $result['superseded_notices'] = $this->processTransactions($pendingIds, $userId)['superseded'];
        });
        $result = $this->withProcessingOutcome($result, $failure);
        $update = $pdo->prepare('UPDATE bank_statements SET matched_count = ? WHERE id = ?');
        foreach (array_unique($affectedStatements) as $statementId) {
            $matched = (int) $pdo->query("SELECT COUNT(*) FROM bank_transactions bt WHERE " . StatementTransactionScope::sql((int) $statementId) . " AND bt.match_status IN ('auto_exact', 'auto_partial', 'manual')")->fetchColumn();
            $update->execute([$matched, $statementId]);
            if ($statementId === $result['statement_id']) $result['matched'] = $matched;
        }
        $result['matched'] = (int) $pdo->query(
            "SELECT COUNT(*) FROM bank_transactions bt WHERE " . StatementTransactionScope::sql((int) ($result['evidence_statement_id'] ?? $result['statement_id']))
            . " AND bt.match_status IN ('auto_exact', 'auto_partial', 'manual')"
        )->fetchColumn();
        try {
            $this->payrollSettlements?->recognizeForSupplier($supplierId, $userId);
        } catch (\Throwable) {
        }
        if ((int) ($account['property_profile'] ?? 0) === 1) {
            $this->proposePropertyPayments($supplierId, $touched->toProcess());
        }
        // Až po párování: pravidla berou jen pohyby, které nenašly doklad.
        try {
            $this->taxEvidenceRules?->apply($supplierId, null, $userId);
        } catch (\Throwable $e) {
            $this->logger?->warning('Pravidla pohybů daňové evidence selhala: ' . $e->getMessage());
        }
        return $result;
    }

    /**
     * Persist výpis naparsovaný bank-specifickým PDF parserem (Creditas a další —
     * viz {@see \MyInvoice\Service\Bank\Pdf\BankStatementPdfParserRegistry}). Stejná
     * dedupe/matcher/reconciler logika jako {@see import()}, ale zdrojové bajty jsou
     * PDF (uloží se do pdf_content, ne file_content — žádný GPC ekvivalent neexistuje).
     *
     * @param array{header:array,transactions:list<array>} $parsed
     */
    public function importParsedPdf(array $parsed, string $pdfBytes, string $fileName, ?int $userId, ?int $currencyId = null, ?int $supplierId = null, ?array $ignoreDecision = null): array
    {
        [$parsed, $dateWarnings] = $this->alignPdfBookingDates($parsed, $currencyId, $supplierId, $userId);
        $alreadyRecorded = $this->statementAlreadyCoveringPdf($parsed, $currencyId, $supplierId);
        if ($alreadyRecorded !== null) {
            return [
                'statement_id' => $alreadyRecorded,
                'transactions' => 0,
                'matched' => 0,
                'duplicate' => true,
                'ignored_transferred' => 0,
                'parsed_transactions' => count($parsed['transactions']),
                'skipped_duplicates' => count($parsed['transactions']),
                'warnings' => $dateWarnings,
            ];
        }
        // Denní výpis („výpis při pohybu") se v přehledu nezobrazuje samostatně —
        // skládá se do měsíčního výpisu účtu stejně jako pohyby ze strojového feedu.
        // Projekci umí jen scoped cesta (zámek + transakce), a ta potřebuje jednoznačný
        // měnový účet firmy; bez něj se výpis uloží postaru, jako samostatný doklad.
        // Potvrzený přenos ignorování také potřebuje atomické uložení pod zámkem účtu.
        if ($ignoreDecision !== null || ($parsed['header']['period_kind'] ?? 'period') === 'day') {
            $account = $currencyId !== null ? $this->loadCurrencyById($currencyId) : $this->lookupAccount($parsed['header']['account_number']);
            $owner = $currencyId !== null ? $account : $this->lookupRegisteredOwner($parsed['header']['account_number']);
            if (!empty($account['id']) && !empty($owner['supplier_id']) && $owner['supplier_id'] === $account['supplier_id']) {
                return $this->importScoped($parsed, $pdfBytes, $fileName, $userId, (int) $account['id'], (int) $account['supplier_id'], 'pdf', false, [], $ignoreDecision);
            }
        }
        return $this->persist($parsed, $pdfBytes, $fileName, $userId, $currencyId, 'pdf', false, null, [], $supplierId);
    }

    /**
     * Opraví data a doplní popisy pohybů z API podle PDF výpisu. Pohyb, jehož datum opravit
     * nejde (uzavřené období), dostane ve vráceném výpisu datum z evidence, aby ho import
     * poznal a nezaložil podruhé.
     *
     * @param array{header:array,transactions:list<array>} $parsed
     * @return array{0:array{header:array,transactions:list<array>},1:list<array{code:string,message:string}>}
     */
    public function alignPdfBookingDates(array $parsed, ?int $currencyId, ?int $supplierId, ?int $userId): array
    {
        $accountNumber = (string) ($parsed['header']['account_number'] ?? '');
        $account = $currencyId !== null ? $this->loadCurrencyById($currencyId) : $this->lookupAccount($accountNumber);
        $owner = $supplierId ?? (int) ($account['supplier_id'] ?? 0);
        $pdo = $this->db->pdo();
        if ($parsed['transactions'] === [] || $owner <= 0 || $accountNumber === '' || empty($account['code']) || $pdo->inTransaction()
            || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') {
            return [$parsed, []];
        }
        $name = \MyInvoice\Infrastructure\Database\NamedLockName::for($this->db, 'bank-import', (string) $owner);
        $lock = $pdo->prepare('SELECT GET_LOCK(?, 30)');
        $lock->execute([$name]);
        if ((int) $lock->fetchColumn() !== 1) throw new \RuntimeException('Probíhá jiný import bankovních pohybů této firmy. Opakujte načtení později.');
        try {
            $pdo->beginTransaction();
            $alignment = (new BookingDateAligner($pdo, $this->bankPosting))->align(
                $parsed['transactions'], $owner, $accountNumber, (string) ($account['bank_code'] ?? ''), (string) $account['code'], 'pdf', $userId,
            );
            foreach ($alignment['held'] as $index => $held) {
                $parsed['transactions'][$index]['posted_at'] = $held['from'];
            }
            (new StatementDetailFill($pdo))->fillByDateAndAmount($parsed['transactions'], $owner, $accountNumber);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$name]);
        }

        return [$parsed, self::bookingDateWarnings($alignment)];
    }

    /** @return list<array{code:string,message:string,items:list<array<string,mixed>>,reason?:string}> */
    private static function bookingDateWarnings(array $alignment): array
    {
        $describe = static fn (array $change): string => number_format($change['amount'], 2, ',', ' ') . ' ' . ($change['currency'] === 'CZK' ? 'Kč' : $change['currency']);
        $day = static fn (string $date): string => date('j. n. Y', (int) strtotime($date));
        $item = static fn (array $change): array => array_intersect_key($change, array_flip(['amount', 'currency', 'from', 'to']));
        $warnings = [];
        if ($alignment['moved'] !== []) {
            $warnings[] = ['code' => 'booking_dates_corrected', 'message' => 'Datum pohybu opraveno podle banky, včetně zápisu v deníku: '
                . implode('; ', array_map(static fn (array $c): string => $describe($c) . ' z ' . $day($c['from']) . ' na ' . $day($c['to']), $alignment['moved'])) . '.',
                'items' => array_map($item, $alignment['moved'])];
        }
        foreach ($alignment['held'] as $change) {
            $warnings[] = ['code' => 'booking_date_held', 'message' => sprintf(
                'Pohyb %s banka zaúčtovala k %s, v evidenci zůstává k %s. %s',
                $describe($change), $day($change['to']), $day($change['from']), $change['reason'],
            ), 'items' => [$item($change)], 'reason' => $change['reason']];
        }

        return $warnings;
    }

    /**
     * Má účet pohyby z tohoto PDF už v evidenci? Otisk pohybu tu nepomůže: PDF, GPC i feed
     * nesou různou referenci i popis, takže znovu vygenerované PDF téhož měsíce založilo
     * všechny pohyby podruhé a automat je znovu zaúčtoval. Porovnává se proto datum a částka.
     *
     * Vrací výpis, kde se pohyby zobrazují. Překryv z větší části se odmítne, doplnit jen
     * chybějící pohyby z PDF neumíme a založit všechny by zdvojilo ty existující.
     * Denní výpisy mají vlastní skládání do měsíce a tudy nejdou.
     *
     * @param array{header:array,transactions:list<array>} $parsed
     */
    private function statementAlreadyCoveringPdf(array $parsed, ?int $currencyId, ?int $supplierId): ?int
    {
        $transactions = $parsed['transactions'];
        if ($transactions === [] || ($parsed['header']['period_kind'] ?? 'period') === 'day') {
            return null;
        }
        $accountNumber = (string) ($parsed['header']['account_number'] ?? '');
        $owner = $supplierId ?? (int) (($currencyId !== null
            ? $this->loadCurrencyById($currencyId)
            : $this->lookupRegisteredOwner($accountNumber))['supplier_id'] ?? 0);
        if ($owner <= 0 || $accountNumber === '') {
            return null;
        }
        $dates = array_column($transactions, 'posted_at');
        $query = $this->db->pdo()->prepare(
            "SELECT bt.id, bt.posted_at, bt.amount, bs.account_number
               FROM bank_statements bs
               JOIN bank_transactions bt ON bt.statement_id = bs.id
              WHERE bs.supplier_id = ? AND bs.source IN ('gpc', 'bank_api', 'pdf', 'import')
                AND bt.source = 'statement' AND bt.posted_at BETWEEN ? AND ?"
        );
        $query->execute([$owner, min($dates), max($dates)]);
        $pool = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (AccountNumberNormalizer::equals($accountNumber, (string) $row['account_number'])) {
                $pool[$row['posted_at'] . '|' . number_format((float) $row['amount'], 2, '.', '')][] = (int) $row['id'];
            }
        }
        $firstId = null;
        $covered = 0;
        foreach ($transactions as $tx) {
            $key = $tx['posted_at'] . '|' . number_format((float) $tx['amount'], 2, '.', '');
            if (($pool[$key] ?? []) !== []) {
                $firstId ??= $pool[$key][0];
                array_shift($pool[$key]);
                $covered++;
            }
        }
        if ($covered < count($transactions)) {
            if ($covered / count($transactions) >= self::PDF_OVERLAP_REJECT_RATIO) {
                throw new \InvalidArgumentException(sprintf(
                    'Výpis se překrývá s pohyby, které už v evidenci jsou (%d z %d). Nic se nezaložilo, chybějící pohyby prověřte ve výpisu účtu.',
                    $covered,
                    count($transactions),
                ));
            }
            return null;
        }
        $month = $this->db->pdo()->prepare(
            'SELECT m.statement_id FROM bank_transaction_imports bti
               JOIN bank_api_months m ON m.statement_id = bti.statement_id
              WHERE bti.bank_transaction_id = ? LIMIT 1'
        );
        $month->execute([$firstId]);
        $statement = $month->fetchColumn();
        if ($statement === false) {
            $own = $this->db->pdo()->prepare('SELECT statement_id FROM bank_transactions WHERE id = ?');
            $own->execute([$firstId]);
            $statement = $own->fetchColumn();
        }
        return (int) $statement;
    }

    /**
     * @param array{header:array,transactions:list<array>} $parsed
     * @param string $rawBytes Originální bajty souboru — hashují se pro dedup a ukládají
     *   se buď do file_content (source='gpc') nebo pdf_content (source='pdf').
     */
    /**
     * Pohyb, který už evidence má (opakované stažení, GPC a pak API téhož účtu), dostane
     * původní částku v cizí měně z nového zdroje, pokud ji dosud nemá. Nic nepřepisuje.
     *
     * @param array<string,mixed> $tx
     */
    private function fillOriginal(\PDOStatement $fill, int $transactionId, array $tx): void
    {
        if (!isset($tx['original_amount'], $tx['original_currency'])) {
            return;
        }
        $fill->execute([$tx['original_amount'], $tx['original_currency'], $transactionId]);
    }

    private function persist(array $parsed, string $rawBytes, string $fileName, ?int $userId, ?int $currencyId, string $source, bool $deferProcessing = false, ?StatementImportTransactions $touched = null, array $reconciliationConfirmations = [], ?int $supplierId = null, ?array $ignoreDecision = null, bool $connectedFeed = false): array
    {
        $touched ??= new StatementImportTransactions();
        $hash = hash('sha256', $rawBytes);
        $pdo = $this->db->pdo();

        if (!empty($parsed['header']['reconstructed'])) {
            throw new \InvalidArgumentException('GPC vytvořené MyÚčtem je export pro jiný systém, nikoli bankou potvrzený výpis. Nahrajte originální výpis banky.');
        }
        $h = $parsed['header'];
        $explicitAccount = $currencyId !== null;
        $account = $explicitAccount
            ? $this->loadCurrencyById($currencyId)
            : $this->lookupAccount($h['account_number']);
        $registeredOwner = $this->lookupRegisteredOwner($h['account_number']);
        $statementSupplierId = $supplierId ?? ($explicitAccount
            ? (isset($account['supplier_id']) && (int) $account['supplier_id'] > 0
                ? (int) $account['supplier_id']
                : null)
            : ($registeredOwner['supplier_id'] ?? null));

        if ($statementSupplierId !== null && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $this->claimLegacyStatements($pdo, $statementSupplierId, (string) $h['account_number']);
        }

        $exists = $pdo->prepare('SELECT id FROM bank_statements WHERE (supplier_id = ? OR (supplier_id IS NULL AND ? IS NULL)) AND file_hash = ?');
        $exists->execute([$statementSupplierId, $statementSupplierId, $hash]);
        $existingId = $exists->fetchColumn();
        if ($existingId !== false) {
            if ($deferProcessing) {
                $query = $pdo->prepare('SELECT bt.id FROM bank_transactions bt WHERE ' . StatementTransactionScope::sql((int) $existingId) . ' ORDER BY bt.id');
                $query->execute();
                foreach ($query->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $touched->linked((int) $id);
                }
            }
            return [
                'statement_id' => (int) $existingId,
                'transactions' => 0,
                'matched' => 0,
                'duplicate' => true,
                'ignored_transferred' => 0,
                'parsed_transactions' => count($parsed['transactions']),
                'skipped_duplicates' => 0,
                'warnings' => [],
            ];
        }

        // GPC header (074) NEMÁ pole pro měnu — máme to jen v 075 transakcích
        // (pozice 118-122, ISO 4217 numeric). Odvodíme měnu výpisu v pořadí:
        //   1) Lookup do currencies podle account_number/IBAN — GPC výpis je vždy
        //      z JEDNOHO účtu (= jedna měna), takže měna registrovaného účtu je
        //      AUTORITATIVNÍ. Per-tx pole nelze upřednostnit: Fio ho dle své
        //      specifikace plní KONSTANTNĚ "0203" (CZK) i u EUR účtu (#109 —
        //      EUR výpis se pak zobrazil v Kč a kvůli currency guardu v matcheru
        //      se nikdy nespároval).
        //   2) Fallback (účet neregistrovaný): dominantní non-null currency
        //      z 075 transakcí (CREDITAS/KB plní reálný kód; původní Creditas
        //      bug report — EUR výpis s 00978 se zobrazoval jako CZK, protože
        //      bank_statements.currency zůstával NULL).
        //   3) Bez 1 i 2: NULL (UI fallback CZK).
        // Účet z currencies (autoritativní měna + kód banky). GPC header kód banky
        // nenese (na rozdíl od e-mailových avíz) → doplníme ho z konfigurovaného účtu,
        // ať jsou data normalizovaná napříč zdroji (jinak GPC výpis bank_code = NULL).
        // Explicitně zvolený měnový účet (#167) je autoritativní; jinak lookup podle čísla.
        $accountCurrency = $account['code'] ?? null;
        $accountBankCode = $account['bank_code'] ?? $registeredOwner['bank_code'] ?? null;
        // Výpis nese jen český kód banky (CHAR(4)). Zahraniční kód účtu (sort code)
        // by zápis výpisu shodil a s kódem banky z výpisu by se stejně nikdy neshodoval.
        if ($accountBankCode !== null && AccountNumberNormalizer::canonicalBankCode((string) $accountBankCode) === null) {
            $accountBankCode = null;
        }
        $statementCurrency = $accountCurrency
            ?? $this->detectStatementCurrency($parsed['transactions']);

        $identities = $this->transactionIdentities($parsed['transactions'], (string) $h['account_number'], $accountBankCode, $accountCurrency, $statementCurrency, $statementSupplierId);

        $alignment = $deferProcessing && $statementSupplierId !== null && AuthoritativeTransactionReconciler::coversSource($source)
            ? (new BookingDateAligner($pdo, $this->bankPosting))->align(
                $parsed['transactions'], $statementSupplierId, (string) $h['account_number'],
                (string) $accountBankCode, (string) $statementCurrency, $source, $userId,
            ) : ['matches' => [], 'moved' => [], 'held' => []];
        $crossSourceReconciled = $deferProcessing && $statementSupplierId !== null && AuthoritativeTransactionReconciler::coversSource($source);
        $crossSource = $crossSourceReconciled
            ? (new AuthoritativeTransactionReconciler($pdo))->candidates(
                $parsed['transactions'], $statementSupplierId, (string) $h['account_number'],
                (string) $accountBankCode, (string) $statementCurrency, $source,
                $reconciliationConfirmations, array_column($identities, 'fingerprint'),
                array_column($identities, 'candidates'), $alignment['matches'],
            ) : [];

        // Evidované pohyby a převzaté otisky pro všechny kandidáty souboru se načtou
        // předem po dávkách, ne dotazem na každý řádek a kandidáta. Co tahle smyčka sama
        // založí nebo propojí, se do map doplňuje, takže pozdější řádky souboru to vidí
        // stejně, jako by se ptaly databáze.
        $allCandidates = array_values(array_unique(array_merge(...array_map(
            static fn (array $identity): array => $identity['candidates'],
            array_values($identities),
        ) ?: [[]])));
        $storedIds = $this->storedFingerprints($pdo, $allCandidates, $statementSupplierId);
        $aliasMap = $deferProcessing ? $this->aliasFingerprints($pdo, $allCandidates, $statementSupplierId) : [];

        $transfer = new IgnoreNoticeTransfer($this->db);
        $selectedIgnores = [];
        if ($ignoreDecision !== null && $account !== null && $statementSupplierId !== null) {
            $excluded = array_keys($crossSource);
            foreach ($identities as $index => $identity) {
                foreach ($identity['candidates'] as $candidate) {
                    if (isset($storedIds[$candidate]) || !empty($aliasMap[$candidate])) {
                        $excluded[] = $index;
                        break;
                    }
                }
            }
            $selectedIgnores = $transfer->select($parsed['transactions'], $account, $hash, $ignoreDecision, $excluded);
        }
        $ignoredTransferred = 0;

        if ($statementSupplierId !== null) {
            $this->ownAccounts?->registerSeen(
                $statementSupplierId,
                (string) $h['account_number'],
                $accountBankCode,
                $statementCurrency,
                isset($account['id']) ? (int) $account['id'] : null,
            );
        }

        // GPC: raw bajty jdou do file_content (zpětně stažitelný originál). PDF: do
        // pdf_content (existující sloupce z migrace 0052 — „Stáhnout PDF" tak funguje
        // bez jakékoli FE změny i pro tyto výpisy; file_content zůstává NULL, protože
        // žádný GPC ekvivalent neexistuje).
        $fileContent   = in_array($source, ['gpc', 'bank_api'], true) ? $rawBytes : null;
        $pdfContent    = $source === 'pdf' ? $rawBytes : null;
        $pdfName       = $source === 'pdf' ? $fileName : null;
        $pdfHash       = $source === 'pdf' ? $hash : null;
        $pdfSize       = $source === 'pdf' ? strlen($rawBytes) : null;
        $pdfUploadedAt = $source === 'pdf' ? date('Y-m-d H:i:s') : null;

        $pdo->prepare(
            'INSERT INTO bank_statements
                 (source, period_kind, file_name, file_hash, file_content, pdf_content, pdf_name, pdf_hash, pdf_size_bytes, pdf_uploaded_at,
                  supplier_id, account_number, bank_code, currency,
                  statement_number, statement_date,
                  prev_balance, curr_balance, credit_total, debit_total, transaction_count, imported_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $source, ($h['period_kind'] ?? 'period') === 'day' ? 'day' : 'period',
            $fileName, $hash, $fileContent, $pdfContent, $pdfName, $pdfHash, $pdfSize, $pdfUploadedAt,
            $statementSupplierId, $h['account_number'], $accountBankCode, $statementCurrency,
            $h['statement_number'], $h['statement_date'],
            $h['prev_balance'], $h['curr_balance'], $h['credit_total'], $h['debit_total'],
            count($parsed['transactions']), $userId,
        ]);
        $statementId = (int) $pdo->lastInsertId();

        $insertTx = $pdo->prepare(
            'INSERT INTO bank_transactions
                 (statement_id, posted_at, amount, currency, original_amount, original_currency, variable_symbol, constant_symbol, specific_symbol,
                  counterparty_account, counterparty_bank, counterparty_name, card_last4, description, bank_ref, import_fingerprint, portable_fingerprint,
                  processing_pending_at, end_to_end_reference)
             VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
        );
        $pendingSince = StatementProcessingState::pendingSince();
        $findDuplicateTx = $pdo->prepare(
            'SELECT bt.id FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
             WHERE bt.import_fingerprint = ? AND (bs.supplier_id = ? OR (bs.supplier_id IS NULL AND ? IS NULL)) LIMIT 1'
        );
        $linkImport = $deferProcessing ? $pdo->prepare(
            'INSERT INTO bank_transaction_imports (statement_id, bank_transaction_id, import_fingerprint, supplier_id, original_statement_id)
             SELECT ?, ?, ?, bs.supplier_id, bs.id FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id WHERE bt.id = ?'
        ) : null;
        // Jen tam, kde se stažení skládají do měsíčního výpisu: samostatně zobrazený výpis
        // musí obsahovat všechny své pohyby, i ty z dřívějšího stažení.
        $ownFingerprint = $connectedFeed && $linkImport !== null && $statementSupplierId !== null
            && (new BankApiMonthlyStatements($pdo))->aggregatesMonthly(
                $statementSupplierId, (string) $h['account_number'], (string) ($accountBankCode ?? ''), (string) ($account['code'] ?? ''),
            )
            ? $pdo->prepare('SELECT import_fingerprint FROM bank_transactions WHERE id = ?')
            : null;

        // Pohyby GPC a napojené banky párovač porovnal s převzatými jednotlivě a nejistou
        // shodu předloží k potvrzení; hranice převzetí platí pro výpis v PDF.
        $migrated = $crossSourceReconciled ? null : $this->migratedRange($pdo, $statementSupplierId, (string) $h['account_number'], $accountBankCode, $statementCurrency);
        $migratedUntil = $migrated['until'] ?? null;

        $matched = 0;
        $inserted = 0;
        $skipped = 0;
        $skippedMigrated = 0;
        $ignoredIds = [];
        // Původní částku v cizí měně, kterou banka uvádí jen v textu (GPC, Fio), doplní
        // jednotné rozpoznání; u pohybu, který už evidence má, ji jen doplní, nepřepíše.
        $fillOriginal = $pdo->prepare(
            'UPDATE bank_transactions SET original_amount = ?, original_currency = ?
              WHERE id = ? AND original_amount IS NULL'
        );
        $details = new StatementDetailFill($pdo);
        foreach ($parsed['transactions'] as $index => $tx) {
            if (!isset($tx['original_amount'])) {
                $tx += OriginalAmountText::fromDescription(
                    isset($tx['description']) ? (string) $tx['description'] : null,
                    $identities[$index]['currency'] ?? null,
                    (float) $tx['amount'],
                ) ?? [];
            }
            $postedOn = substr((string) $tx['posted_at'], 0, 10);
            if ($migrated !== null && $postedOn >= $migrated['since'] && $postedOn <= $migrated['until']) {
                $skippedMigrated++;
                continue;
            }
            ['currency' => $txCurrency, 'fingerprint' => $fingerprint, 'portable_fingerprint' => $portableFingerprint, 'candidates' => $candidates] = $identities[$index];
            $alreadyStored = false;
            $duplicateId = $crossSource[$index] ?? false;
            if ($duplicateId === false && $deferProcessing) {
                $aliasIds = [];
                foreach ($candidates as $candidate) {
                    foreach ($aliasMap[$candidate] ?? [] as $aliasId => $_) {
                        $aliasIds[$aliasId] = true;
                    }
                }
                if (count($aliasIds) > 1) throw new StatementReconciliationException();
                if ($aliasIds !== []) $duplicateId = (int) array_key_first($aliasIds);
            }
            if ($duplicateId !== false) {
                $this->fillOriginal($fillOriginal, (int) $duplicateId, $tx);
                $details->fill((int) $duplicateId, $tx);
                $touched->linked((int) $duplicateId);
                if (!$this->isRepeatedDownload($ownFingerprint, $aliasMap, (int) $duplicateId, $fingerprint)) {
                    $this->linkImport($linkImport, $aliasMap, $statementId, (int) $duplicateId, $fingerprint);
                }
                $skipped++;
                continue;
            }
            foreach ($candidates as $candidate) {
                $duplicateId = $storedIds[$candidate] ?? false;
                if ($duplicateId !== false) {
                    $this->fillOriginal($fillOriginal, (int) $duplicateId, $tx);
                    $details->fill((int) $duplicateId, $tx);
                    $touched->linked((int) $duplicateId);
                    $alreadyStored = true;
                    break;
                }
            }
            if ($alreadyStored && !$this->isRepeatedDownload($ownFingerprint, $aliasMap, (int) $duplicateId, $fingerprint)) {
                $this->linkImport($linkImport, $aliasMap, $statementId, (int) $duplicateId, $fingerprint);
            }
            if ($alreadyStored) {
                $skipped++;
                continue;
            }
            try {
                $insertTx->execute([
                    $statementId, $tx['posted_at'], $tx['amount'], $txCurrency,
                    $tx['original_amount'] ?? null, $tx['original_currency'] ?? null,
                    $tx['variable_symbol'], $tx['constant_symbol'], $tx['specific_symbol'],
                    $tx['counterparty_account'], $tx['counterparty_bank'], $tx['counterparty_name'],
                    \MyInvoice\Service\Bank\Card\CardNumberMask::forParsedTransaction($tx, $accountBankCode, $source),
                    $tx['description'], $tx['bank_ref'], $fingerprint, $portableFingerprint,
                    $pendingSince, $tx['end_to_end_reference'] ?? null,
                ]);
            } catch (\PDOException $e) {
                if (($e->errorInfo[0] ?? null) === '23000'
                    && str_contains($e->getMessage(), 'uq_bt_import_fingerprint')) {
                    $findDuplicateTx->execute([$fingerprint, $statementSupplierId, $statementSupplierId]);
                    $concurrentId = $findDuplicateTx->fetchColumn();
                    if ($concurrentId === false) throw $e;
                    $storedIds[$fingerprint] = (int) $concurrentId;
                    $touched->linked((int) $concurrentId);
                    $skipped++;
                    continue;
                }
                throw $e;
            }
            $txId = (int) $pdo->lastInsertId();
            $storedIds[$fingerprint] = $txId;
            $touched->inserted($txId);
            $inserted++;

            if (isset($selectedIgnores[$index])) {
                $transfer->apply($txId, $selectedIgnores[$index], $statementSupplierId, $userId);
                $ignoredTransferred++;
                $ignoredIds[$txId] = true;
            }
        }

        $processed = ['matched' => 0, 'superseded' => 0];
        $failure = null;
        if (!$deferProcessing) {
            $failure = $this->processSafely($touched->toProcess(), $statementId, function () use (&$processed, $touched, $ignoredIds, $userId): void {
                $processed = $this->processTransactions(array_values(array_filter(
                    $touched->toProcess(),
                    static fn (int $id): bool => !isset($ignoredIds[$id]),
                )), $userId);
            });
        }
        $matched = $processed['matched'];

        $pdo->prepare('UPDATE bank_statements SET matched_count = ?, transaction_count = ? WHERE id = ?')
            ->execute([$matched, $inserted, $statementId]);

        if (!$deferProcessing && $statementSupplierId !== null && $inserted > 0) {
            try {
                $this->payrollSettlements?->recognizeForSupplier($statementSupplierId, $userId);
            } catch (\Throwable) {
                // Rozpoznání mzdových úhrad je nadstavba — nesmí shodit import výpisu.
            }
            $this->proposePropertyPayments($statementSupplierId, $touched->toProcess());
        }

        // Rozdíl „řádků v souboru" × „založených pohybů" se nesmí ztratit v tichu: přesně
        // tohle skrývalo tichou ztrátu dat, protože jediný způsob, jak si toho všimnout,
        // bylo ručně přepočítat 075 řádky proti databázi.
        $parsedCount = count($parsed['transactions']);
        $warnings = self::bookingDateWarnings($alignment);
        if ($skipped > 0) {
            $warnings[] = [
                'code'     => 'transactions_skipped_as_duplicate',
                'message'  => sprintf(
                    'Soubor obsahuje %d pohybů, založeno %d. %d pohybů se shoduje s už evidovanými (překrývající se výpis) a nebylo založeno.',
                    $parsedCount,
                    $inserted,
                    $skipped,
                ),
                'parsed'   => $parsedCount,
                'inserted' => $inserted,
                'skipped'  => $skipped,
            ];
        }
        if ($skippedMigrated > 0) {
            $warnings[] = [
                'code'     => 'transactions_skipped_as_migrated',
                'message'  => sprintf(
                    'Účet má pohyby od %s do %s převzaté převodem z jiného programu. %d pohybů výpisu z tohoto období se nezaložilo, v evidenci už jsou; pohyb z prvního nebo posledního dne, který převod nepřevzal, doplňte ručně.',
                    date('j. n. Y', (int) strtotime((string) $migrated['since'])),
                    date('j. n. Y', (int) strtotime((string) $migratedUntil)),
                    $skippedMigrated,
                ),
                'parsed'   => $parsedCount,
                'inserted' => $inserted,
                'skipped'  => $skippedMigrated,
                'since'    => $migrated['since'],
                'until'    => $migratedUntil,
            ];
        }
        if ($statementSupplierId !== null && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $rebased = (new ImportedStatementRebase($this->db))->rebase($statementSupplierId, $statementId);
            if ($rebased !== null) {
                $unit = $statementCurrency !== null && $statementCurrency !== 'CZK' ? (string) $statementCurrency : 'Kč';
                $warnings[] = [
                    'code'       => match ($rebased['status']) {
                        'held' => 'imported_balances_rebase_held',
                        'mixed_sources' => 'imported_balances_rebase_mixed',
                        default => 'imported_balances_rebased',
                    },
                    'message'    => match ($rebased['status']) {
                        'held' => sprintf(
                            'Stav účtu podle výpisu banky se liší od převzatých výpisů o %s %s. Tak velký posun stavů %d převzatých výpisů se bez potvrzení neprovede: zkontrolujte počáteční stav účtu v převodu (měnu účtu, výpisy jiného účtu se stejným číslem). Posun potvrdí správce příkazem rebase-imported-statements.php.',
                            number_format($rebased['shift'], 2, ',', ' '), $unit, $rebased['statements'],
                        ),
                        'mixed_sources' => sprintf(
                            'Převzaté výpisy s číslem tohoto účtu pocházejí z různých účtů původního programu (%s), jejich stavy se podle výpisu banky neposunuly. Rozdíl %s %s zkontrolujte.',
                            implode(', ', $rebased['sources'] ?? []), number_format($rebased['shift'], 2, ',', ' '), $unit,
                        ),
                        default => sprintf(
                            'Stavy %d převzatých výpisů účtu se podle výpisu banky posunuly o %s %s, počáteční stav účtu vychází %s %s. Deník se nemění.',
                            $rebased['statements'],
                            number_format($rebased['shift'], 2, ',', ' '), $unit,
                            number_format($rebased['opening'], 2, ',', ' '), $unit,
                        ),
                    },
                    'shift'      => $rebased['shift'],
                    'statements' => $rebased['statements'],
                    'opening'    => $rebased['opening'],
                    'currency'   => $statementCurrency ?? 'CZK',
                ] + (isset($rebased['sources']) ? ['sources' => $rebased['sources']] : []);
            }
        }

        $result = [
            'statement_id'        => $statementId,
            'transactions'        => $inserted,
            'matched'             => $matched,
            'duplicate'           => false,
            'ignored_transferred'  => $ignoredTransferred,
            'parsed_transactions' => $parsedCount,
            'skipped_duplicates'  => $skipped,
            'skipped_migrated'    => $skippedMigrated,
            'superseded_notices'  => $processed['superseded'],
            'warnings'            => $warnings,
        ];
        return $deferProcessing ? $result : $this->withProcessingOutcome($result, $failure);
    }

    /**
     * Období převzetí účtu: od prvního převzatého pohybu do data posledního výpisu, který na
     * účet převzal převod z jiného programu (výpisy se zdrojem `import`, zapisuje je
     * {@see \MyInvoice\Service\Migration\Shared\BankStatementImportWriter}). Takový pohyb má
     * otisk převodu, ne banky, takže ho deduplikace podle otisku u výpisu z banky nepozná
     * a pohyb by se v evidenci (a v peněžním deníku) zdvojil. Účet se páruje stejně jako
     * výpisy s účty firmy ({@see \MyInvoice\Repository\CashJournalRepository::matchingStatementIds()}):
     * číslo účtu přes {@see AccountNumberNormalizer}, rozdílný kód banky shodu vylučuje.
     * Měnové účty se stejným číslem (#167) mají každý svoje převzetí, rozhoduje i měna.
     * Výpis bez převzatých pohybů (jen počáteční stav) období nevymezuje, nic nezdvojí.
     *
     * Na rozdíl od {@see \MyInvoice\Repository\BankConnectionRepository::takenOverThrough()}
     * (jen konec převzetí pro začátek automatického stažení) potřebuje výpis v PDF i začátek:
     * starší výpis, než převod převzal, nese pohyby, které v evidenci nejsou.
     *
     * @return array{since:string,until:string}|null
     */
    private function migratedRange(PDO $pdo, ?int $supplierId, string $accountNumber, ?string $bankCode, ?string $currency): ?array
    {
        if ($supplierId === null || AccountNumberNormalizer::normalize($accountNumber) === '') {
            return null;
        }
        $currency = trim((string) $currency);
        $stmt = $pdo->prepare(
            "SELECT bs.account_number, bs.bank_code, MIN(bt.posted_at) AS since, MAX(bs.statement_date) AS until
               FROM bank_statements bs
               JOIN bank_transactions bt ON bt.statement_id = bs.id
              WHERE bs.supplier_id = ? AND bs.source = 'import' AND bs.account_number IS NOT NULL AND bs.account_number <> ''"
            . ($currency !== '' ? ' AND bs.currency = ?' : '') . '
              GROUP BY bs.account_number, bs.bank_code'
        );
        $stmt->execute($currency !== '' ? [$supplierId, $currency] : [$supplierId]);
        $range = null;
        $bankCode = trim((string) $bankCode);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $migratedBank = trim((string) ($row['bank_code'] ?? ''));
            if ($bankCode !== '' && $migratedBank !== '' && $migratedBank !== $bankCode) {
                continue;
            }
            if ($row['since'] !== null && $row['until'] !== null && AccountNumberNormalizer::matchesAny($accountNumber, (string) $row['account_number'])) {
                $since = substr((string) $row['since'], 0, 10);
                $until = substr((string) $row['until'], 0, 10);
                $range = [
                    'since' => $range === null ? $since : min($range['since'], $since),
                    'until' => $range === null ? $until : max($range['until'], $until),
                ];
            }
        }
        return $range;
    }

    /**
     * Zpracování založených pohybů po jejich uložení. Selhání import nezahodí: pohyby
     * v evidenci zůstávají, dostanou chybu ({@see StatementProcessingState}) a výpis
     * upozorní na „Přepárovat výpis". Opakované nahrání souboru by je už nezpracovalo.
     *
     * @param list<int> $transactionIds
     * @param callable():void $work
     * @return ?\Throwable Selhání zpracování, nebo null.
     */
    private function processSafely(array $transactionIds, int $statementId, callable $work): ?\Throwable
    {
        $pdo = $this->db->pdo();
        try {
            $work();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            try {
                StatementProcessingState::fail($pdo, $transactionIds, $e);
            } catch (\Throwable) {
                throw $e;
            }
            $this->logger?->error('Bank statement processing failed after import', [
                'statement_id' => $statementId,
                'transactions' => count($transactionIds),
                'exception' => $e,
            ]);
            return $e;
        }
        StatementProcessingState::complete($pdo, $transactionIds);
        return null;
    }

    /**
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function withProcessingOutcome(array $result, ?\Throwable $failure): array
    {
        $result['processing_failed'] = $failure !== null;
        if ($failure !== null) {
            $result['warnings'][] = [
                'code'    => 'processing_failed',
                'message' => 'Výpis je uložený, ale párování a zaúčtování jeho pohybů se nepodařilo dokončit. Otevřete výpis a použijte „Přepárovat výpis".',
                'error'   => mb_substr($failure->getMessage(), 0, 500, 'UTF-8'),
            ];
        }
        return $result;
    }

    /**
     * Pohyby firmy (výpisu bez firmy) evidované pod některým z otisků. Otisk je
     * v `bank_transactions` jedinečný, na otisk tedy nejvýš jeden pohyb.
     *
     * @param list<string> $fingerprints
     * @return array<string,int> otisk => id pohybu
     */
    private function storedFingerprints(PDO $pdo, array $fingerprints, ?int $supplierId): array
    {
        $out = [];
        foreach (array_chunk($fingerprints, 500) as $chunk) {
            $stmt = $pdo->prepare(
                'SELECT bt.import_fingerprint, bt.id FROM bank_transactions bt JOIN bank_statements bs ON bs.id = bt.statement_id
                  WHERE bt.import_fingerprint IN (' . implode(',', array_fill(0, count($chunk), '?')) . ')
                    AND (bs.supplier_id = ? OR (bs.supplier_id IS NULL AND ? IS NULL))'
            );
            $stmt->execute([...$chunk, $supplierId, $supplierId]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$fingerprint, $id]) {
                $out[(string) $fingerprint] ??= (int) $id;
            }
        }
        return $out;
    }

    /**
     * Pohyby, na které dřívější importy firmy otisk už převedly (`bank_transaction_imports`).
     *
     * @param list<string> $fingerprints
     * @return array<string,array<int,true>> otisk => id pohybů
     */
    private function aliasFingerprints(PDO $pdo, array $fingerprints, ?int $supplierId): array
    {
        $out = [];
        foreach (array_chunk($fingerprints, 500) as $chunk) {
            $stmt = $pdo->prepare(
                'SELECT bti.import_fingerprint, bti.bank_transaction_id FROM bank_transaction_imports bti
                   JOIN bank_statements bs ON bs.id = bti.statement_id
                  WHERE bti.import_fingerprint IN (' . implode(',', array_fill(0, count($chunk), '?')) . ') AND bs.supplier_id = ?'
            );
            $stmt->execute([...$chunk, $supplierId]);
            foreach ($stmt->fetchAll(PDO::FETCH_NUM) as [$fingerprint, $id]) {
                $out[(string) $fingerprint][(int) $id] = true;
            }
        }
        return $out;
    }

    /**
     * Stáhla automatická synchronizace pohyb znovu? Stahuje okno s překryvem
     * (`BankConnectionService::OVERLAP_DAYS`), takže skoro každý pohyb dostane několikrát.
     * Když pohyb tenhle otisk už nese nebo ho má převedený, vazba nic nového nedokládá:
     * stažení je skrytý podklad měsíčního výpisu a ten pohyb už obsahuje. Vazba by se
     * jen opakovala u každého stažení (na jedné instanci 600 tis. řádků za týden).
     * Pohyb poznaný jen přes jiného kandidáta otisku vazbu dostane, ta převede hlavní otisk.
     *
     * @param array<string,array<int,true>> $aliasMap
     */
    private function isRepeatedDownload(?\PDOStatement $ownFingerprint, array $aliasMap, int $transactionId, string $fingerprint): bool
    {
        if ($ownFingerprint === null) {
            return false;
        }
        if (isset($aliasMap[$fingerprint][$transactionId])) {
            return true;
        }
        $ownFingerprint->execute([$transactionId]);

        return (string) $ownFingerprint->fetchColumn() === $fingerprint;
    }

    /** @param array<string,array<int,true>> $aliasMap MĚNÍ SE */
    private function linkImport(?\PDOStatement $linkImport, array &$aliasMap, int $statementId, int $transactionId, string $fingerprint): void
    {
        if ($linkImport === null) {
            return;
        }
        $linkImport->execute([$statementId, $transactionId, $fingerprint, $transactionId]);
        if ($linkImport->rowCount() > 0) {
            $aliasMap[$fingerprint][$transactionId] = true;
        }
    }

    /**
     * Návrhy úhrad jednotek SVJ po spárování. Nadstavba importu: chyba návrhu výpis
     * neshodí, pohyby zůstanou k ručnímu párování.
     *
     * @param list<int> $transactionIds
     */
    private function proposePropertyPayments(?int $supplierId, array $transactionIds): void
    {
        if ($this->propertyProposals === null) return;
        try {
            $this->propertyProposals->afterImport($supplierId, $transactionIds);
        } catch (\Throwable $e) {
            $this->logger?->warning('Návrhy úhrad jednotek SVJ selhaly: ' . $e->getMessage());
        }
    }

    /** @return array{matched:int,superseded:int} */
    private function processTransactions(array $transactionIds, ?int $userId): array
    {
        if ($transactionIds === []) return ['matched' => 0, 'superseded' => 0];
        $matched = 0;
        $superseded = 0;
        $matchIds = [];
        foreach ($transactionIds as $txId) {
            $takeover = $this->reconciler->takeOverFromEmailNotice($txId);
            if ($takeover !== null) {
                $matched++;
                if ($takeover['match_status'] === 'auto_exact') $this->matcher->match($txId);
                $this->bankPosting?->handleTransaction($txId, $userId);
                continue;
            }
            // Nespárované avízo se nemá s čím párovat, takže ho převzetí výš minulo —
            // bez tohohle kroku by tentýž karetní výdaj / poplatek zůstal v evidenci
            // dvakrát (#76). Nic se nepřepojuje, avízo se jen označí za nahrazené.
            if ($this->reconciler->supersedeUnmatchedEmailNotice($txId) !== null) $superseded++;
            $matchIds[] = $txId;
        }
        foreach ($this->matcher->matchBatch($matchIds) as $txId => $result) {
            if (in_array($result['status'], ['auto_exact', 'auto_partial'], true) || !empty($result['other_item_id'])) {
                $matched++;
            }
            $this->bankPosting?->handleTransaction((int) $txId, $userId, !empty($result['requires_review']));
        }
        return ['matched' => $matched, 'superseded' => $superseded];
    }

    private function transactionIdentities(array $transactions, string $accountNumber, ?string $accountBankCode, ?string $accountCurrency, ?string $statementCurrency, ?int $supplierId): array
    {
        // Bankovní reference je identitou pohybu jen tehdy, když je v souboru JEDINEČNÁ.
        // Některé banky do pole čísla dokladu píšou konstantu nebo denní pořadí — kdyby
        // se taková hodnota vzala jako identita, splynuly by v otisku dva různé pohyby.
        $referenceCounts = [];
        foreach ($transactions as $tx) {
            $ref = trim((string) ($tx['bank_ref'] ?? ''));
            if ($ref !== '') {
                $referenceCounts[$ref] = ($referenceCounts[$ref] ?? 0) + 1;
            }
        }
        /** @var array<string,int> $identitySeen Pořadí pohybu se shodným náhradním otiskem V RÁMCI souboru. */
        $identitySeen = [];

        $result = [];
        foreach ($transactions as $index => $tx) {
            // Měna registrovaného účtu přebíjí i per-tx pole (#109): výpis je
            // jednoměnový a Fio do 075 píše konstantně CZK i u EUR účtu — per-tx
            // hodnota by rozbila currency guard v matcheru. Per-tx kód se použije
            // jen jako fallback, když účet není registrovaný (CREDITAS/KB ho
            // plní reálně) — aby se EUR transakce neztratila.
            $txCurrency = $accountCurrency ?? $tx['currency'] ?? $statementCurrency;

            // Pořadí pohybu se shodným náhradním otiskem v souboru: tři legitimní platby
            // téže částky, dne a VS dostanou pořadí 0, 1, 2 a přestanou splývat. Pořadí 0
            // otisk NEMĚNÍ, takže překrývající se výpisy dedup dál drží (týž pohyb je
            // v obou souborech pod stejným pořadím) a historické otisky zůstávají platné.
            $identityKey = implode("\x1f", $this->fallbackIdentity($tx, 0));
            $ordinal = $identitySeen[$identityKey] ?? 0;
            $identitySeen[$identityKey] = $ordinal + 1;

            $reference = trim((string) ($tx['bank_ref'] ?? ''));
            $useReference = $reference !== '' && ($referenceCounts[$reference] ?? 0) === 1;
            $identity = $useReference
                ? ['bank_ref', $reference]
                : $this->fallbackIdentity($tx, $ordinal);
            $legacyFingerprint = $this->transactionFingerprint(
                $accountNumber,
                $accountBankCode,
                $txCurrency,
                $tx,
                $identity,
            );
            $fingerprint = $supplierId === null
                ? $legacyFingerprint
                : hash('sha256', 'supplier:' . $supplierId . ':' . $legacyFingerprint);

            // Zpětná kompatibilita: pohyby naimportované DŘÍV (kdy GPC bank_ref neplnil)
            // nesou otisk z náhradní identity bez pořadí. Bez tohohle kandidáta by je
            // překrývající se výpis po upgradu založil ZNOVU — z opravy tiché ztráty dat
            // by se stalo tiché zdvojení. Legacy otisk platí jen pro PRVNÍ výskyt identity
            // v souboru, aby druhá legitimní platba dál prošla.
            $candidates = [$fingerprint];
            if ($fingerprint !== $legacyFingerprint) {
                $candidates[] = $legacyFingerprint;
            }
            if ($ordinal === 0) {
                $legacy = $this->transactionFingerprint(
                    $accountNumber,
                    $accountBankCode,
                    $txCurrency,
                    $tx,
                    $this->fallbackIdentity($tx, 0),
                );
                if ($supplierId !== null) {
                    $scopedLegacy = hash('sha256', 'supplier:' . $supplierId . ':' . $legacy);
                    if (!in_array($scopedLegacy, $candidates, true)) {
                        $candidates[] = $scopedLegacy;
                    }
                }
                if (!in_array($legacy, $candidates, true)) {
                    $candidates[] = $legacy;
                }
            }
            $result[$index] = ['currency' => $txCurrency, 'fingerprint' => $fingerprint, 'portable_fingerprint' => $legacyFingerprint, 'candidates' => $candidates];
        }
        return $result;
    }

    private function claimLegacyStatements(PDO $pdo, int $supplierId, string $accountNumber): void
    {
        $normalized = AccountNumberNormalizer::normalize($accountNumber);
        if ($normalized === '') return;

        $owned = BankStatementOwnershipResolver::sql('bs');
        $candidates = $pdo->prepare(
            'SELECT bs.id, bs.account_number FROM bank_statements bs
              WHERE bs.supplier_id IS NULL
                AND ' . $owned . '
              ORDER BY bs.id' . ($pdo->inTransaction() ? ' FOR UPDATE' : '')
        );
        $candidates->execute(BankStatementOwnershipResolver::params($supplierId));
        $claim = $pdo->prepare(
            'UPDATE bank_statements bs SET bs.supplier_id = ?
              WHERE bs.id = ? AND bs.supplier_id IS NULL AND ' . $owned
        );
        foreach ($candidates->fetchAll(PDO::FETCH_ASSOC) as $legacy) {
            if (AccountNumberNormalizer::normalize((string) $legacy['account_number']) !== $normalized) continue;
            try {
                $claim->execute([$supplierId, (int) $legacy['id'], ...BankStatementOwnershipResolver::params($supplierId)]);
            } catch (\PDOException $e) {
                if (($e->errorInfo[0] ?? null) !== '23000'
                    || (!str_contains($e->getMessage(), 'uq_bs_supplier_hash')
                        && !str_contains($e->getMessage(), 'uq_bs_scope_hash'))) {
                    throw $e;
                }
            }
        }
    }

    /**
     * Náhradní identita pohybu, když banka nepošle použitelné ID pohybu. Sama o sobě
     * NENÍ jedinečná — dvě legitimní platby téže částky, dne, VS a popisu (opakované
     * mikroplatby, poplatky, karetní pohyby bez protiúčtu) mají identickou. Proto
     * dostane pořadí výskytu v rámci souboru; pořadí 0 se do otisku nepromítá, aby
     * zůstal shodný s otisky vyrobenými před touto opravou.
     *
     * @param array<string,mixed> $tx
     * @return list<string>
     */
    private function fallbackIdentity(array $tx, int $ordinal): array
    {
        $identity = [
            'fallback',
            trim((string) ($tx['variable_symbol'] ?? '')),
            trim((string) ($tx['constant_symbol'] ?? '')),
            trim((string) ($tx['specific_symbol'] ?? '')),
            AccountNumberNormalizer::normalize((string) ($tx['counterparty_account'] ?? '')),
            trim((string) ($tx['counterparty_bank'] ?? '')),
            mb_strtoupper(trim((string) ($tx['counterparty_name'] ?? '')), 'UTF-8'),
            mb_strtoupper(trim((string) ($tx['description'] ?? '')), 'UTF-8'),
        ];
        if ($ordinal > 0) {
            $identity[] = '#' . $ordinal;
        }
        return $identity;
    }

    /**
     * Stabilní identita pohybu napříč překrývajícími se výpisy. Bankovní reference
     * je nejsilnější klíč; bez ní použijeme celý konzervativní otisk pohybu doplněný
     * o pořadí v souboru, aby dvě legitimní platby stejné částky a dne nesplynuly.
     *
     * @param array<string,mixed> $tx
     * @param list<string> $identity Identita pohybu — {@see fallbackIdentity()} nebo `['bank_ref', …]`.
     */
    private function transactionFingerprint(
        string $accountNumber,
        ?string $bankCode,
        ?string $currency,
        array $tx,
        array $identity,
    ): string {
        $account = AccountNumberNormalizer::normalize($accountNumber);
        return hash('sha256', json_encode([
            'v' => 1,
            'account' => $account,
            'bank' => $bankCode,
            'currency' => strtoupper((string) $currency),
            'date' => (string) ($tx['posted_at'] ?? ''),
            'amount' => number_format((float) ($tx['amount'] ?? 0), 2, '.', ''),
            'identity' => $identity,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Dominantní currency z transakcí — vrátí ten kód, který se vyskytuje
     * nejčastěji (po vyřazení NULL). NULL pokud ani jedna transakce currency
     * nemá. Multi-currency výpisy jsou v praxi vzácné; když je víc kódů,
     * statement.currency dostane majoritní.
     *
     * @param list<array{currency?:?string}> $transactions
     */
    private function detectStatementCurrency(array $transactions): ?string
    {
        $counts = [];
        foreach ($transactions as $tx) {
            $c = $tx['currency'] ?? null;
            if (is_string($c) && $c !== '') {
                $counts[$c] = ($counts[$c] ?? 0) + 1;
            }
        }
        if ($counts === []) return null;
        arsort($counts);
        return (string) array_key_first($counts);
    }

    /**
     * Lookup currency podle account_number v `currencies` tabulce. Pro případy,
     * kdy banka nevyplňuje 075.currency (= per-tx detection selže) — vezmeme
     * měnu jednoznačnou napříč nalezenými currencies řádky se stejným číslem
     * účtu. Vlastník výpisu se určuje odděleně přes sjednocený registr
     * currencies + supplier_bank_accounts.
     *
     * AccountNumberNormalizer::equals normalizuje leading zeros / dashes pro
     * porovnání (např. `0000000123456789` z GPC vs `123456789` z UI inputu).
     * Porovnává se i domácí část IBANu (#109) — cizoměnové účty bývají
     * evidované jen IBANem a bez toho EUR výpis spadl na CZK fallback.
     *
     * @return array{id:?int,supplier_id:?int,code:?string,bank_code:?string}|null
     */
    private function lookupAccount(string $accountNumber): ?array
    {
        if ($accountNumber === '') return null;
        $stmt = $this->db->pdo()->query(
            'SELECT id, supplier_id, account_number, iban, code, bank_code FROM currencies
              WHERE account_number IS NOT NULL OR iban IS NOT NULL'
        );
        if ($stmt === false) return null;
        $matches = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $iban = isset($row['iban']) && is_string($row['iban']) ? $row['iban'] : null;
            if (AccountNumberNormalizer::matchesAny($accountNumber, $row['account_number'] ?? null, $iban)) {
                $matches[] = $row;
            }
        }
        if ($matches === []) return null;
        $supplierIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['supplier_id'], $matches)));
        $codes = array_values(array_unique(array_map(static fn (array $r): string => (string) $r['code'], $matches)));
        $bankCodes = array_values(array_unique(array_filter(array_map(
            static fn (array $r): string => trim((string) ($r['bank_code'] ?? '')),
            $matches,
        ))));
        $first = $matches[0];
        return [
            'id'          => count($matches) === 1 ? (int) $first['id'] : null,
            'supplier_id' => count($supplierIds) === 1 ? $supplierIds[0] : null,
            'code'        => count($codes) === 1 ? $codes[0] : null,
            'bank_code'   => count($bankCodes) === 1 ? $bankCodes[0] : null,
        ];
    }

    /**
     * Měna + kód banky podle konkrétního currencies.id — pro víceměnové účty se
     * sdíleným číslem (#167), kde lookup podle account_number nestačí (vrátil by
     * první z N měnových variant). Příslušnost k supplierovi a shodu čísla účtu
     * ověřuje caller (BankStatementAction); tady už jen načteme řádek.
     *
     * @return array{id:int,supplier_id:int,code:string,bank_code:?string}|null
     */
    private function loadCurrencyById(int $currencyId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT id, supplier_id, account_number, iban, code, bank_code FROM currencies WHERE id = ?');
        $stmt->execute([$currencyId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) return null;
        return [
            'id'        => (int) $row['id'],
            'account_number' => $row['account_number'],
            'iban' => $row['iban'],
            'supplier_id' => (int) $row['supplier_id'],
            'code'      => (string) $row['code'],
            'bank_code' => isset($row['bank_code']) && (string) $row['bank_code'] !== '' ? (string) $row['bank_code'] : null,
        ];
    }

    /**
     * Automatický import smí přiřadit tenant jen při právě jednom vlastníkovi
     * napříč oběma registry vlastních účtů. Konflikt mezi registry je stejně
     * nejednoznačný jako dvě shody uvnitř jednoho registru.
     *
     * @return array{supplier_id:?int,bank_code:?string}|null
     */
    private function lookupRegisteredOwner(string $accountNumber): ?array
    {
        if ($accountNumber === '') {
            return null;
        }
        $matches = $this->registeredAccounts($accountNumber);
        $supplierIds = array_values(array_unique(array_filter(
            array_map(static fn (array $row): int => (int) $row['supplier_id'], $matches),
            static fn (int $supplierId): bool => $supplierId > 0,
        )));
        $bankCodes = array_values(array_unique(array_filter(array_map(
            static fn (array $row): string => trim((string) ($row['bank_code'] ?? '')),
            $matches,
        ))));
        return [
            'supplier_id' => count($supplierIds) === 1 ? $supplierIds[0] : null,
            'bank_code' => count($bankCodes) === 1 ? $bankCodes[0] : null,
        ];
    }

    /**
     * Záznamy obou registrů vlastních účtů (currencies + supplier_bank_accounts),
     * kterým číslo účtu odpovídá.
     *
     * @return list<array{supplier_id:mixed,account_number:mixed,iban:mixed,bank_code:mixed}>
     */
    private function registeredAccounts(string $accountNumber): array
    {
        if ($accountNumber === '') {
            return [];
        }
        $stmt = $this->db->pdo()->query(
            'SELECT supplier_id, account_number, iban, bank_code
               FROM currencies
              WHERE account_number IS NOT NULL OR iban IS NOT NULL
              UNION ALL
             SELECT supplier_id, account_number, iban, bank_code
               FROM supplier_bank_accounts
              WHERE is_active = 1'
        );
        if ($stmt === false) {
            return [];
        }
        $matches = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (AccountNumberNormalizer::matchesAny($accountNumber, $row['account_number'] ?? null, $row['iban'] ?? null)) {
                $matches[] = $row;
            }
        }
        return $matches;
    }
}
