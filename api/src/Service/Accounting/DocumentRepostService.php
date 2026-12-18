<?php

declare(strict_types=1);

namespace MyInvoice\Service\Accounting;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Infrastructure\Database\TransactionFailure;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Repository\CashDocumentRepository;
use MyInvoice\Repository\CashRegisterRepository;
use MyInvoice\Repository\ChartOfAccountsRepository;
use MyInvoice\Repository\InternalDocumentRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Repository\JournalEntryRepository;
use MyInvoice\Repository\DimensionAssignmentRepository;
use MyInvoice\Service\Accounting\Bank\BankPostingService;
use MyInvoice\Service\Accounting\EntryForm\EntryFormService;
use MyInvoice\Service\Accounting\Pair\JournalPairInvariant;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Vat\FiledVatPeriodLookup;

/**
 * Přeúčtování zaúčtovaného dokladu — opravená kontace místo té, která v deníku už je.
 *
 * Vzniklo proto, že oprava chybné kontace se dosud musela poskládat z několika kroků
 * v účetním deníku (najdi zápis → smaž nebo stornuj → vrať se na doklad → zaúčtuj
 * znovu), a účetní přitom musela sama uhodnout, KTERÝ z těch dvou postupů období
 * dovolí. Špatná volba skončila chybou až v posledním kroku, kdy už byl původní zápis
 * pryč nebo stornovaný.
 *
 * Vlastní zápis dělá VÝHRADNĚ {@see PostingService} (podvojnost, otevřenost období,
 * zámek k datu, idempotence) a storno {@see PostingService::reverse()} — tahle služba
 * jen ROZHODUJE, který z těch dvou mechanismů se použije, a to rozhodnutí umí vrátit
 * dopředu jako {@see plan()}, aby ho uživatel viděl PŘED potvrzením:
 *
 *   - **otevřené a nezamčené období** → `replace`: existující zápis se přepíše na místě
 *     (postDocument → rewriteExisting: staré řádky se smažou, zapíšou se nové). Číslo
 *     zápisu i datum zůstávají, takže odkazy na doklad drží.
 *   - **zamčené datum, ale jen přesun mezi účty** téže třídy bez daňového dopadu
 *     ({@see TaxNeutralReclassification}) → taky `replace`. Zámek k datu chrání podané
 *     DPH a to se přesunem nákladu z 511 na 518 nemění. Uzavřené období (uzávěrka roku)
 *     tahle výjimka neotevírá.
 *   - **zamčené / uzavřené období, nebo už stornovaný zápis** → `reverse`: původní
 *     zápis se NEMAŽE, stornuje se protizápisem a opravená kontace jde novým zápisem.
 *     Obojí zůstává v deníku kvůli auditu (§35 ZoÚ).
 *   - **není kam zapsat** (dnešek je taky zamčený, období je uzavřené) → `blocked`:
 *     operace se odmítne s důvodem. Datum se nikdy neposouvá potichu.
 *
 * DPH se tím NEMĚNÍ: {@see \MyInvoice\Service\Report\VatLedgerService} evidenci
 * odvozuje z řádků dokladu, ne z deníku, takže přeúčtování kontace do ní nesahá
 * (a sahat nesmí — daňový režim se opravuje editací dokladu, ne kontace).
 */
final class DocumentRepostService
{
    public const STRATEGY_REPLACE = 'replace';
    public const STRATEGY_REVERSE = 'reverse';
    public const STRATEGY_BLOCKED = 'blocked';

    /** Zdroje, které přeúčtování umí. Mzdy schválně chybí — {@see PostingService::reverse()}. */
    public const SOURCES = ['invoice', 'purchase_invoice', 'bank', 'internal_document', 'cash'];
    public const IN_PLACE_SOURCES = ['internal_document', 'cash'];

    public function __construct(
        private readonly Connection $db,
        private readonly PostingService $posting,
        private readonly JournalEntryRepository $journal,
        private readonly AccountingPeriodRepository $periods,
        private readonly ChartOfAccountsRepository $accounts,
        private readonly ActivityLogger $activity,
        private readonly BankPostingService $bankPosting,
        private readonly EntryFormService $entryForms,
    ) {}

    /**
     * Co se s dokladem stane, kdyby se přeúčtoval teď. Čte, nezapisuje — dialog z toho
     * staví hlášku a předvyplní řádky.
     *
     * Bez `$lines` (náhled v dialogu) rozhodnutí nezná opravené řádky, proto u zamčeného
     * data vrací `tax_neutral_available`: pokud oprava bude jen přesunem mezi účty, zápis
     * se přepíše na místě. S řádky (potvrzení) už je rozhodnutí definitivní.
     *
     * @param 'invoice'|'purchase_invoice'|'bank'|'internal_document'|'cash' $sourceType
     * @param list<array{account_code:string, side:string, amount:float}>|null $lines opravené řádky
     *
     * @return array{entry_id:int, entry_date:string, document_no:?string, description:?string,
     *               period_status:?string, locked_until:?string, strategy:string,
     *               needs_reversal:bool, target_date:?string, date_shifted:bool,
     *               reason_code:?string, already_reversed:bool, tax_neutral_available:bool,
     *               tax_neutral_violation:?string,
     *               lines:list<array{account_code:?string, account_name:?string, side:string, amount:float}>}
     *
     * @throws PostingException doklad není zaúčtovaný
     */
    public function plan(int $supplierId, string $sourceType, int $docId, ?array $lines = null): array
    {
        if (in_array($sourceType, self::IN_PLACE_SOURCES, true)) {
            return $this->planInPlace($supplierId, $sourceType, $docId);
        }

        $groups = new DocumentPostingGroup($this->db);
        $members = $groups->active($supplierId, $sourceType, $docId, $this->db->pdo()->inTransaction());
        $entry = $members[0] ?? ($this->db->pdo()->inTransaction()
            ? $this->journal->findBySourceForUpdate($supplierId, $sourceType, $docId)
            : $this->journal->findBySource($supplierId, $sourceType, $docId));
        if ($entry === null) {
            throw new PostingException(
                'entry_not_found',
                'Doklad zatím není zaúčtovaný — přeúčtovat lze jen doklad, který v deníku zápis má.',
                409,
            );
        }

        $entryId = (int) $entry['id'];
        $entryDate = (string) $entry['entry_date'];
        $alreadyReversed = $entry['reversed_by'] !== null;
        $period = $this->periods->findById($supplierId, (int) $entry['period_id']);
        $periodStatus = $entry['period_status'] ?? ($period === null ? null : (string) $period['status']);
        $lockedUntil = $this->lockedUntil($supplierId);
        $violation = $lines === null ? null : $this->taxNeutralViolation($supplierId, $entryId, $entryDate, $lines);

        $plan = [
            'entry_id'              => $entryId,
            'entry_date'            => $entryDate,
            'document_no'           => $entry['document_no'] === null ? null : (string) $entry['document_no'],
            'description'           => $entry['description'] === null ? null : (string) $entry['description'],
            'period_status'         => $periodStatus,
            'locked_until'          => $lockedUntil,
            'already_reversed'      => $alreadyReversed,
            'tax_neutral_violation' => $violation,
            'lines'                 => $this->describeLines($supplierId, $entryId),
            'posting_entries'       => array_map(static fn (array $member): array => [
                'id' => (int) $member['id'], 'entry_date' => (string) $member['entry_date'],
                'row_version' => (int) $member['row_version'],
            ], $members),
        ];

        $today = date('Y-m-d');
        $todayPeriod = $this->db->pdo()->inTransaction()
            ? $this->periods->findForDateForUpdate($supplierId, $today)
            : $this->periods->findForDate($supplierId, $today);

        if (DocumentPostingGroup::hasOwnedEntries($members)) {
            $plan['lines'] = array_map(static fn (array $line): array => [
                'account_code' => $line['account_code'], 'account_name' => $line['account_name'],
                'side' => $line['side'], 'amount' => (float) $line['amount'],
                'is_red_storno' => (bool) $line['is_red_storno'],
            ], $groups->lines($supplierId, array_column($members, 'id'), $this->db->pdo()->inTransaction()));
            $shift = false;
            foreach ($members as $member) {
                $shift = $shift || $member['period_status'] !== 'open'
                    || self::locked((string) $member['entry_date'], $lockedUntil);
            }
            $blocked = $shift && (self::locked($today, $lockedUntil)
                || ($todayPeriod !== null && $todayPeriod['status'] !== 'open'));
            $plan['tax_neutral_violation'] = null;
            try {
                $proposed = $sourceType === 'invoice'
                    ? $this->posting->buildFromInvoice($supplierId, $docId)
                    : $this->posting->buildFromPurchaseInvoice($supplierId, $docId);
                $plan['suggested_lines'] = array_map(static fn (array $line): array => [
                    'account_code' => $line['account_code'], 'account_name' => null,
                    'side' => $line['side'], 'amount' => (float) $line['amount'],
                    'is_red_storno' => (bool) ($line['is_red_storno'] ?? false),
                ], $proposed);
            } catch (PostingException) {
                // Návrh z dokladu nejde sestavit (cizí měna bez kurzu, DDKP s RC…).
                // Náhled i přeúčtování ručními řádky musí projít s řádky skupiny.
            }
            return $plan + [
                'strategy' => $blocked ? self::STRATEGY_BLOCKED : self::STRATEGY_REVERSE,
                'needs_reversal' => true, 'target_date' => $blocked ? null : ($shift ? $today : $entryDate),
                'date_shifted' => $shift,
                'reason_code' => $blocked ? (self::locked($today, $lockedUntil) ? 'date_locked' : 'period_not_open') : 'posting_group',
                'tax_neutral_available' => false,
            ];
        }

        return $plan + self::decide(
            $alreadyReversed,
            $periodStatus,
            $entryDate,
            $lockedUntil,
            $todayPeriod === null ? null : (string) $todayPeriod['status'],
            $today,
            $lines === null ? null : $violation === null,
        );
    }

    /**
     * Náhled rozhodnutí pro KONKRÉTNÍ opravené řádky, jak je dialog právě má. Jde
     * touž cestou jako {@see repost()} (u banky přes bankovní invarianty), jen nic
     * nezapíše. Dialog podle něj ukáže, jestli se zápis přepíše na místě, nebo proč
     * je potřeba storno. Bez něj by se o tom rozhodovalo až po potvrzení.
     *
     * @param 'invoice'|'purchase_invoice'|'bank'|'internal_document'|'cash' $sourceType
     * @param list<array{account_code:string, side:string, amount:float}> $lines
     *
     * @return array<string,mixed> totéž co {@see plan()}
     */
    public function previewPlan(int $supplierId, string $sourceType, int $docId, array $lines): array
    {
        if ($sourceType === 'bank') {
            $lines = $this->bankPosting->prepareRepostLines($supplierId, $docId, $lines);
        }

        $plan = $this->plan($supplierId, $sourceType, $docId, $lines);
        if ($sourceType === 'cash' && $plan['strategy'] === self::STRATEGY_REPLACE) {
            $this->assertCashLines($plan['lines'], $this->posting->previewLines($supplierId, $lines, $plan['target_date']));
        }
        $targetDate = $plan['target_date'];
        if ($targetDate !== null && array_filter($lines, static fn (array $line): bool => isset($line['pair_no'])) !== []
            && !$this->entryForms->formAt($supplierId, $targetDate)->isSingle()
        ) {
            throw new PostingException(JournalPairInvariant::COMPOSITE_FORM, JournalPairInvariant::message(JournalPairInvariant::COMPOSITE_FORM));
        }
        return $plan;
    }

    private function planInPlace(int $supplierId, string $sourceType, int $docId): array
    {
        $currentRead = $this->db->pdo()->inTransaction();
        if ($sourceType === 'cash') {
            $cash = new CashDocumentRepository($this->db);
            $document = $currentRead ? $cash->lockForPost($supplierId, $docId) : $cash->find($supplierId, $docId);
        } else {
            $document = (new InternalDocumentRepository($this->db))->find($supplierId, $docId, $currentRead);
        }

        if ($document === null) {
            throw new PostingException('not_found', 'Doklad nebyl nalezen.', 404);
        }
        if ($document['journal_entry_id'] === null) {
            throw new PostingException('entry_not_found', 'Doklad nemá účetní zápis, který lze přeúčtovat.', 409);
        }
        $entryId = (int) $document['journal_entry_id'];
        $entry = $currentRead ? $this->journal->findForUpdate($entryId, $supplierId) : $this->journal->find($entryId, $supplierId);
        if ($entry === null || $entry['posted_at'] === null) {
            throw new PostingException('entry_not_found', 'Doklad nemá účetní zápis, který lze přeúčtovat.', 409);
        }

        $date = (string) $entry['entry_date'];
        $period = $currentRead
            ? $this->periods->findForUpdate((int) $entry['period_id'], $supplierId)
            : $this->periods->findById($supplierId, (int) $entry['period_id']);
        $lockedUntil = $this->lockedUntil($supplierId);
        $reversed = $document['status'] !== 'posted' || $entry['reversed_by'] !== null;
        $reason = match (true) {
            $reversed => 'entry_reversed',
            ($period['status'] ?? null) !== 'open' || in_array($entry['source_type'], ['opening', 'closing'], true) => 'period_not_open',
            self::locked($date, $lockedUntil) => 'date_locked',
            ($document['kind'] ?? null) === 'offset' || $entry['source_type'] === 'offset'
                || $this->belongsToOffset($supplierId, $entryId, $sourceType === 'internal_document' ? $docId : null) => 'repost_offset',
            $sourceType === 'cash' && $document['vat_mode'] === 'vat'
                && self::locked((string) ($document['tax_date'] ?? $document['issue_date']), $lockedUntil) => 'date_locked',
            $sourceType === 'cash' && $document['vat_mode'] === 'vat'
                && (new FiledVatPeriodLookup(new TaxSubmissionRepository($this->db)))->describe(
                    $supplierId, (string) ($document['tax_date'] ?? $document['issue_date']), includeOss: false, currentRead: $currentRead,
                ) !== null => 'repost_vat_filed',
            ($sourceType === 'cash' && ($entry['source_type'] !== 'cash' || $entry['source_id'] !== $docId))
                || ($sourceType === 'internal_document' && ($entry['source_type'] !== 'manual' || $entry['source_id'] !== null)) => 'repost_managed_entry',
            default => null,
        };

        $lines = $this->snapshotLines($supplierId, $date, $entry['lines']);
        if ($sourceType === 'cash') {
            $register = (new CashRegisterRepository($this->db))->find($supplierId, (int) $document['register_id']);
            $vat = $this->posting->vatPostingCodes($supplierId, $document['doc_type'] === 'in' ? 'output' : 'input');
            $protected = array_merge([$register['account_code'] ?? null, $vat['common']], array_values($vat['rates']));
            foreach ($lines as &$line) {
                $line['account_locked'] = self::cashAccountLocked($line['account_code'], $protected);
            }
            unset($line);
        }

        return [
            'entry_id' => $entryId,
            'entry_date' => $date,
            'document_no' => $entry['document_no'],
            'description' => $entry['description'],
            'period_status' => $period['status'] ?? null,
            'locked_until' => $lockedUntil,
            'already_reversed' => $reversed,
            'lines' => $lines,
            'posting_entries' => [['id' => $entryId, 'entry_date' => $date, 'row_version' => (int) $entry['row_version']]],
            'posting_form' => $this->entryForms->formAt($supplierId, $date, $currentRead)->value,
            'strategy' => $reason === null ? self::STRATEGY_REPLACE : self::STRATEGY_BLOCKED,
            'reason_code' => $reason,
            'needs_reversal' => false,
            'target_date' => $reason === null ? $date : null,
            'date_shifted' => false,
            'tax_neutral_available' => false,
            'tax_neutral_violation' => null,
        ];
    }

    private function belongsToOffset(int $supplierId, int $entryId, ?int $internalId): bool
    {
        $pdo = $this->db->pdo();
        $lock = $pdo->inTransaction() ? ' FOR UPDATE' : '';
        $offset = $pdo->prepare(
            "SELECT 1 FROM offset_agreements WHERE supplier_id = ? AND journal_entry_id = ? AND status = 'confirmed' LIMIT 1" . $lock
        );
        $offset->execute([$supplierId, $entryId]);
        if ($offset->fetchColumn() !== false) {
            return true;
        }
        if ($internalId === null) {
            return false;
        }
        $allocation = $pdo->prepare(
            'SELECT 1 FROM other_item_allocations WHERE supplier_id = ? AND internal_document_id = ? LIMIT 1' . $lock
        );
        $allocation->execute([$supplierId, $internalId]);
        return $allocation->fetchColumn() !== false;
    }

    private static function cashAccountLocked(?string $code, array $protected): bool
    {
        return $code === null || in_array($code, $protected, true) || in_array(substr($code, 0, 3), ['211', '343', '349'], true);
    }

    private function assertCashLines(array $old, array $new): void
    {
        $protected = array_column(array_filter($old, static fn (array $line): bool => $line['account_locked']), 'account_code');
        if (count($old) !== count($new)) {
            throw new PostingException('repost_cash_lines_fixed', 'Přeúčtováním pokladního dokladu nelze přidávat ani odebírat řádky.', 422);
        }
        foreach ($new as $i => $line) {
            $before = $old[$i];
            if ($before['side'] !== $line['side']
                || (bool) $before['is_red_storno'] !== (bool) ($line['is_red_storno'] ?? false)
                || JournalLineAmount::cents($before['amount']) !== JournalLineAmount::cents($line['amount'])) {
                throw new PostingException('repost_cash_lines_fixed', 'Přeúčtováním pokladního dokladu nelze měnit částky ani strany MD a Dal.', 422);
            }
            if ($before['account_code'] !== $line['account_code']
                && ($before['account_locked'] || self::cashAccountLocked($line['account_code'], $protected))) {
                throw new PostingException('repost_cash_account_fixed', 'Účet pokladny a účty DPH nelze přeúčtováním změnit.', 422);
            }
        }
    }

    private function snapshotLines(int $supplierId, string $date, array $lines): array
    {
        $currentRead = $this->db->pdo()->inTransaction();
        $accounts = $this->accounts->idToAccountMap($supplierId, $date, $currentRead);
        $assignments = new DimensionAssignmentRepository($this->db);
        $lineIds = array_column($lines, 'id');
        $dimensions = $assignments->lineDimensions($supplierId, $lineIds, $currentRead);
        $splits = $assignments->lineSplits($supplierId, $lineIds, $currentRead);
        return array_map(static function (array $line) use ($accounts, $dimensions, $splits): array {
            $account = $accounts[(int) $line['account_id']] ?? [];
            return $line + [
                'account_code' => $account['code'] ?? null,
                'account_name' => $account['name'] ?? null,
                'dimensions' => $dimensions[(int) $line['id']] ?? [],
                'dimension_splits' => $splits[(int) $line['id']] ?? [],
            ];
        }, $lines);
    }

    /**
     * ROZHODNUTÍ samo — čistá funkce nad stavem, bez DB.
     *
     * Je oddělené schválně, a to ze dvou důvodů. Za prvé je to jediné místo, kde se
     * rozhoduje „přepsat × stornovat × odmítnout"; schované uvnitř {@see plan()} by se
     * dalo okopírovat rychleji, než kdyby neexistovalo. Za druhé jde o pravidlo, které
     * se DÁ OVĚŘIT testem bez databáze — a bez testu je zelená u účetní vrstvy bezcenná.
     *
     * @param bool        $alreadyReversed    původní zápis už někdo stornoval
     * @param ?string     $periodStatus       stav období PŮVODNÍHO zápisu (null = období chybí)
     * @param ?string     $todayPeriodStatus  stav období pro dnešek (null = žádné, provisioner ho otevře)
     * @param ?bool       $taxNeutralLines    opravené řádky jsou jen přesun mezi účty bez daňového
     *                                        dopadu ({@see TaxNeutralReclassification}); null = řádky
     *                                        ještě nejsou známé (náhled)
     *
     * @return array{strategy:string, needs_reversal:bool, target_date:?string,
     *               date_shifted:bool, reason_code:?string, tax_neutral_available:bool}
     */
    public static function decide(
        bool $alreadyReversed,
        ?string $periodStatus,
        string $entryDate,
        ?string $lockedUntil,
        ?string $todayPeriodStatus,
        string $today,
        ?bool $taxNeutralLines = null,
    ): array {
        $entryDateLocked = self::locked($entryDate, $lockedUntil);

        // Zámek k datu je posunutý podaným DPH, ne uzávěrkou roku. Přesun mezi účty
        // téže třídy bez daňového dopadu podané přiznání nemění, takže se smí přepsat
        // na místě. Uzavřené období ani stornovaný zápis tahle výjimka neotevírá.
        $taxNeutralAvailable = !$alreadyReversed && $periodStatus === 'open' && $entryDateLocked;

        // Přepsat na místě lze jen zápis, který ještě nikdo nestornoval a jehož vlastní
        // datum je pořád „živé". Obě podmínky vynucuje i PostingService::rewriteExisting —
        // tady se jen ptáme dopředu, ať uživatel nedostane chybu až po potvrzení.
        if (!$alreadyReversed && $periodStatus === 'open' && (!$entryDateLocked || $taxNeutralLines === true)) {
            return [
                'strategy'              => self::STRATEGY_REPLACE,
                'needs_reversal'        => false,
                'target_date'           => $entryDate,
                'date_shifted'          => false,
                'reason_code'           => $entryDateLocked ? 'tax_neutral_rewrite' : null,
                'tax_neutral_available' => $taxNeutralAvailable,
            ];
        }

        $reasonCode = $alreadyReversed
            ? 'entry_reversed'
            : ($periodStatus !== 'open' ? 'period_not_open' : 'date_locked');

        // Datum opravy: pokud do původního data zapsat lze (typicky už stornovaný zápis
        // v otevřeném období), zůstává se na něm — storno i oprava pak sedí na tomtéž
        // účetním případu. Jinak se musí na nejbližší živé datum, a to se uživateli
        // MUSÍ říct; tiché přesunutí na dnešek je přesně ta věc, po které se rozdíl
        // hledá zpětně v deníku. Chybějící období není překážka: PostingService si ho
        // přes AccountingPeriodProvisioner otevře sám (a když nemůže, řekne to naostro).
        $entryDatePostable = !$entryDateLocked && ($periodStatus === null || $periodStatus === 'open');
        if ($entryDatePostable) {
            return [
                'strategy'              => self::STRATEGY_REVERSE,
                'needs_reversal'        => !$alreadyReversed,
                'target_date'           => $entryDate,
                'date_shifted'          => false,
                'reason_code'           => $reasonCode,
                'tax_neutral_available' => $taxNeutralAvailable,
            ];
        }

        $todayLocked = self::locked($today, $lockedUntil);
        if ($todayLocked || !($todayPeriodStatus === null || $todayPeriodStatus === 'open')) {
            return [
                'strategy'              => self::STRATEGY_BLOCKED,
                'needs_reversal'        => !$alreadyReversed,
                'target_date'           => null,
                'date_shifted'          => false,
                'reason_code'           => $todayLocked ? 'date_locked' : 'period_not_open',
                'tax_neutral_available' => $taxNeutralAvailable,
            ];
        }

        return [
            'strategy'              => self::STRATEGY_REVERSE,
            'needs_reversal'        => !$alreadyReversed,
            'target_date'           => $today,
            'date_shifted'          => $today !== $entryDate,
            'reason_code'           => $reasonCode,
            'tax_neutral_available' => $taxNeutralAvailable,
        ];
    }

    /**
     * Provede přeúčtování. Storno i nový zápis běží v JEDNÉ transakci — půlka operace
     * by nechala doklad buď dvakrát zaúčtovaný, nebo bez zápisu vůbec.
     *
     * U zdroje `bank` projdou řádky NAVÍC bankovními invarianty
     * ({@see BankPostingService::prepareRepostLines()}): pohyb na 221 musí sedět na
     * částku výpisu a bankovní noha jde na analytiku vlastního účtu. Bez toho by
     * obecné přeúčtování bylo dírou vedle ručního zaúčtování, kde tytéž kontroly
     * platí — a přesně takhle vzniká drift mezi dvěma cestami k témuž zápisu.
     *
     * Storno ani idempotence banky se tím nemění: zápis vzniká přes
     * {@see PostingService::postDocument()} se zdrojem ('bank', txId), takže platí týž
     * unikát nad AKTIVNÍM zápisem a `findBySource` (ORDER BY id DESC) vrátí i po
     * variantě `reverse` nový živý zápis — `unpost()` tedy stornuje ten správný.
     * Návrhy v `bank_posting_suggestions` se schválně NEPŘEPISUJÍ: ukazují na zápis,
     * který automatika opravdu vytvořila, a přeúčtování je ruční zásah účetní
     * ({@see PostingOriginService} ho z activity_logu pozná a provenienci přebije).
     *
     * @param 'invoice'|'purchase_invoice'|'bank'|'internal_document'|'cash' $sourceType
     * @param list<array{account_code:string, side:'debit'|'credit', amount:float}> $lines
     * @param array<string,mixed> $meta audit kontext (user_id, ip, user_agent) + description
     *
     * @return array{strategy:string, entry_id:int, reversal_entry_id:?int, entry_date:string,
     *               date_shifted:bool, items_synced:int}
     *
     * @throws PostingException nelze přeúčtovat (blocked / neodsouhlasený posun data)
     */
    public function repost(
        int $supplierId,
        string $sourceType,
        int $docId,
        array $lines,
        array $meta,
        bool $confirmDateShift = false,
        ?callable $saveDimensions = null,
    ): array {
        return TransactionFailure::retrying($this->db->pdo(),
            fn (): array => (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->transaction(
                fn (): array => $this->repostOnce($supplierId, $sourceType, $docId, $lines, $meta, $confirmDateShift, $saveDimensions),
            ),
        );
    }

    private function repostOnce(int $supplierId, string $sourceType, int $docId, array $lines, array $meta, bool $confirmDateShift, ?callable $saveDimensions): array
    {
        (new \MyInvoice\Service\Accounting\Dimension\DimensionPeriodGuard($this->db))->lockPeriods($supplierId);
        // Bankovní invarianty se ověřují UVNITŘ transakce a PŘED stornem: jinak by
        // vadné řádky shodily operaci až po zrušení původního zápisu.
        if ($sourceType === 'bank') {
            $lines = $this->bankPosting->prepareRepostLines($supplierId, $docId, $lines, true);
        }

        // Plán se počítá ZNOVU uvnitř transakce: mezi náhledem a potvrzením mohla
        // proběhnout uzávěrka nebo cizí storno a rozhodnutí by se rozešlo se stavem.
        $plan = $this->plan($supplierId, $sourceType, $docId, $lines);
        if (isset($meta['expected_posting_entries'])) {
            $key = static function (array $entries): array {
                $result = [];
                foreach ($entries as $member) $result[(int) $member['id']] = (int) $member['row_version'];
                ksort($result);
                return $result;
            };
            if ($key($meta['expected_posting_entries']) !== $key($plan['posting_entries'])) {
                throw new PostingException('version_conflict', 'Zaúčtování dokladu se mezitím změnilo. Obnovte náhled přeúčtování.', 409);
            }
        }

        if (in_array($sourceType, self::IN_PLACE_SOURCES, true)) {
            return $this->repostInPlace($supplierId, $sourceType, $docId, $lines, $meta, $plan, $saveDimensions);
        }

        if ($plan['strategy'] === self::STRATEGY_BLOCKED) {
            throw new PostingException(
                $plan['reason_code'] === 'date_locked' ? 'date_locked' : 'period_not_open',
                $plan['reason_code'] === 'date_locked'
                    ? 'Účetnictví je zamčené k ' . (string) $plan['locked_until']
                        . ' včetně dneška — opravu není kam zapsat. Posuň zámek v nastavení účetnictví (smí správce nebo role s právem posunout zámek).'
                    : 'Zápis je v období „' . (string) $plan['period_status']
                        . '" a pro dnešek není otevřené účetní období — opravu není kam zapsat.',
                409,
            );
        }
        // Hromadné přeúčtování v režimu „jen opravit zápis" nesmí po náhledu tiše přejít
        // na storno: rozhodnutí se počítá znovu tady pod zámkem, takže i kontrola musí.
        if (isset($meta['require_strategy']) && $plan['strategy'] !== $meta['require_strategy']) {
            throw new PostingException(
                'repost_strategy_changed',
                'Zápis už nejde opravit na místě (' . (string) ($plan['reason_code'] ?? $plan['strategy']) . ').',
                409,
                ['strategy' => $plan['strategy'], 'reason_code' => $plan['reason_code']],
            );
        }
        $bulkJobId = isset($meta['bulk_rebook_job_id']) ? (int) $meta['bulk_rebook_job_id'] : null;
        unset($meta['require_strategy'], $meta['bulk_rebook_job_id']);
        if ($plan['date_shifted'] && !$confirmDateShift) {
            $why = $plan['tax_neutral_available'] && $plan['tax_neutral_violation'] !== null
                ? ' Přepsat zápis na místě nejde, protože '
                    . TaxNeutralReclassification::describe((string) $plan['tax_neutral_violation']) . '.'
                : '';
            throw new PostingException(
                'repost_date_shift_confirmation_required',
                'Původní datum ' . $plan['entry_date'] . ' je uzavřené nebo zamčené, takže storno i oprava '
                    . 'padnou na ' . (string) $plan['target_date'] . '.' . $why . ' Potvrď posun data.',
                409,
                ['entry_date' => $plan['entry_date'], 'target_date' => $plan['target_date']],
            );
        }

        $targetDate = (string) $plan['target_date'];
        $reversalId = null;
        $reversalIds = [];
        if ($plan['reason_code'] === 'posting_group') {
            $reverseMeta = $meta;
            unset($reverseMeta['entry_date']);
            if ($plan['date_shifted']) $reverseMeta['entry_date'] = $targetDate;
            $reverseMeta['description'] = 'Storno skupiny před přeúčtováním dokladu';
            $reversals = $this->posting->reverseDocument($supplierId, $sourceType, $docId, $reverseMeta);
            $reversalIds = array_values($reversals);
            $reversalId = $reversals[(int) $plan['entry_id']] ?? null;
        } elseif ($plan['strategy'] === self::STRATEGY_REVERSE && $plan['needs_reversal']) {
            $reversalId = $this->posting->reverse($supplierId, (int) $plan['entry_id'], $meta + [
                'entry_date'  => $targetDate,
                'description' => 'Storno před přeúčtováním dokladu (zápis #' . $plan['entry_id'] . ')',
            ]);
            $reversalIds[] = $reversalId;
        }

        // Řádky z dialogu nenesou cizoměnovou stopu (321 v EUR apod.). Převezme se
        // z opravovaného zápisu, ať je oprava přepisem nebo stornem a novým zápisem.
        $postMeta = array_merge($meta, [
            'entry_date'              => $targetDate,
            'inherit_line_trace_from' => array_column($plan['posting_entries'], 'id') ?: [(int) $plan['entry_id']],
            'explicit_repost'        => true,
        ]);
        if ($plan['reason_code'] === 'tax_neutral_rewrite') {
            // PostingService podmínky ověří znovu sám, pod zámkem zápisu.
            $postMeta['tax_neutral_rewrite'] = true;
        }
        $traceIds = array_column($plan['posting_entries'], 'id') ?: [(int) $plan['entry_id']];
        $entryId = $this->posting->postDocument($supplierId, $sourceType, $docId,
            $this->withCurrentDimensions($supplierId, $sourceType, array_map('intval', $traceIds), $targetDate, $lines), $postMeta);
        // Přeúčtování stornem vytvoří nový zápis — poznámky případu jdou s ním.
        (new \MyInvoice\Repository\JournalEntryNoteRepository($this->db))
            ->copyToEntry((int) $plan['entry_id'], $entryId, $supplierId);

        $itemsSynced = 0;
        if ($sourceType === 'invoice' || $sourceType === 'purchase_invoice') {
            $itemsSynced = $this->syncItemAccounts($supplierId, $sourceType, $docId, $targetDate, $plan['lines'], $lines);
            if ($itemsSynced === 0) {
                $itemsSynced = $this->syncSettlementAccount($supplierId, $sourceType, $docId, $plan['lines'], $lines);
            }
        }

        $this->activity->log(
            'accounting.reposted',
            $meta['user_id'] ?? null,
            'journal_entry',
            $entryId,
            [
                'source_type'        => $sourceType,
                'source_id'          => $docId,
                'strategy'           => $plan['strategy'],
                'reason_code'        => $plan['reason_code'],
                'original_entry_id'  => $plan['entry_id'],
                'reversal_entry_id'  => $reversalId,
                'original_entry_ids' => array_column($plan['posting_entries'], 'id'),
                'reversal_entry_ids' => $reversalIds,
                'original_entry_date' => $plan['entry_date'],
                'entry_date'         => $targetDate,
                'before'             => $plan['lines'],
                'after'              => $lines,
                'items_synced'       => $itemsSynced,
            ] + ($bulkJobId !== null ? ['bulk_rebook_job_id' => $bulkJobId] : []),
            $meta['ip'] ?? null,
            $meta['user_agent'] ?? null,
            $supplierId,
        );

        return [
            'strategy'          => (string) $plan['strategy'],
            'entry_id'          => $entryId,
            'reversal_entry_id' => $reversalId,
            'reversal_entry_ids' => $reversalIds,
            'entry_date'        => $targetDate,
            'date_shifted'      => (bool) $plan['date_shifted'],
            'items_synced'      => $itemsSynced,
        ];
    }

    private function repostInPlace(int $supplierId, string $sourceType, int $docId, array $lines, array $meta, array $plan, ?callable $saveDimensions): array
    {
        if ($plan['strategy'] !== self::STRATEGY_REPLACE) {
            throw new PostingException('repost_requires_storno', 'Přeúčtování na místě není možné. Použijte akci Storno.', 409,
                ['reason_code' => $plan['reason_code'], 'locked_until' => $plan['locked_until']]);
        }

        $cash = $sourceType === 'cash';
        $entryId = (int) $plan['entry_id'];
        $version = $plan['posting_entries'][0]['row_version'];
        $before = $plan['lines'];
        if ($cash) {
            $this->assertCashLines($before, $lines);
            foreach ($lines as $i => &$line) {
                $line = array_intersect_key($line, array_flip(['account_code', 'side', 'amount', 'is_red_storno']))
                    + array_intersect_key($before[$i], array_flip(['pair_no', 'line_text', 'cost_center', 'project_id']));
            }
            unset($line);
            if ($saveDimensions !== null) {
                $saveDimensions();
            }
        } elseif (count($lines) > InternalDocumentService::MAX_LINES
            || array_any($lines, static fn (array $line): bool => $line['amount'] > InternalDocumentService::MAX_AMOUNT)) {
            throw new PostingException('validation_failed', 'Počet řádků nebo částka interního dokladu překračují povolený rozsah.');
        }

        if ($saveDimensions === null) {
            $lines = $this->withCurrentDimensions($supplierId, $sourceType, [$entryId], $plan['entry_date'], $lines);
        }
        $this->posting->postDocument($supplierId, $cash ? 'cash' : 'manual', $cash ? $docId : null, $lines, [
            'entry_date' => $plan['entry_date'],
            'expected_row_version' => $version,
            'inherit_line_trace_from' => [$entryId],
            'explicit_repost' => true,
            'user_id' => $meta['user_id'] ?? null,
            'ip' => $meta['ip'] ?? null,
            'user_agent' => $meta['user_agent'] ?? null,
        ], rewriteEntryId: $entryId);

        $after = $this->snapshotLines($supplierId, $plan['entry_date'], $this->journal->linesForEntry($entryId, $supplierId, true));
        if ($cash) {
            $protected = array_column(array_filter($before, static fn (array $line): bool => $line['account_locked']), 'account_code');
            if (self::cashLineTotals($before, $protected) !== self::cashLineTotals($after, $protected)) {
                throw new PostingException('repost_cash_account_fixed', 'Přeúčtování by změnilo částky nebo účty pokladny a DPH.', 422);
            }
        } else {
            $amount = 0;
            foreach ($after as $line) {
                if ($line['side'] === 'debit') $amount += JournalLineAmount::signedCents($line);
            }
            if (abs($amount) > JournalLineAmount::cents(InternalDocumentService::MAX_AMOUNT)) {
                throw new PostingException('validation_failed', 'Částka interního dokladu je mimo povolený rozsah.');
            }
            $documents = new InternalDocumentRepository($this->db);
            $documents->replaceLines($supplierId, $docId, $after);
            $documents->updatePostedAmount($supplierId, $docId, $amount / 100, $meta['user_id'] ?? null);
        }

        $this->activity->log('journal_entry.reposted', $meta['user_id'] ?? null, 'journal_entry', $entryId, [
            'source_type' => $sourceType,
            'source_id' => $docId,
            'strategy' => self::STRATEGY_REPLACE,
            'entry_date' => $plan['entry_date'],
            'row_version' => $version + 1,
            'before' => $before,
            'after' => $after,
        ], $meta['ip'] ?? null, $meta['user_agent'] ?? null, $supplierId);

        return [
            'strategy' => self::STRATEGY_REPLACE,
            'entry_id' => $entryId,
            'reversal_entry_id' => null,
            'reversal_entry_ids' => [],
            'entry_date' => $plan['entry_date'],
            'date_shifted' => false,
            'items_synced' => 0,
        ];
    }

    private static function cashLineTotals(array $lines, array $protected): array
    {
        $totals = [];
        foreach ($lines as $line) {
            $cents = JournalLineAmount::signedCents($line);
            $side = $line['side'] . ':' . (int) ($cents < 0);
            $totals[$side] = ($totals[$side] ?? 0) + $cents;
            $code = $line['account_code'];
            if (self::cashAccountLocked($code, $protected)) {
                $key = $side . ':' . $code;
                $totals[$key] = ($totals[$key] ?? 0) + $cents;
            }
        }
        ksort($totals);
        return $totals;
    }

    /**
     * Opravené řádky proti zápisu v deníku: NULL = jen přesun mezi účty bez daňového
     * dopadu, jinak kód důvodu z {@see TaxNeutralReclassification}. Kódy účtů se
     * překládají TÍMŽ přesměrem syntetiky na jedinou analytiku jako při zápisu, jinak
     * by „518" proti zapsanému „518.100" vypadalo jako změna účtu.
     *
     * @param list<array{account_code:string, side:string, amount:float}> $lines
     */
    private function taxNeutralViolation(int $supplierId, int $entryId, string $entryDate, array $lines): ?string
    {
        $codeMap = $this->accounts->codeToIdMap($supplierId);
        $after = [];
        foreach ($lines as $line) {
            $code = $this->posting->redirectedAccountCode($supplierId, (string) ($line['account_code'] ?? ''));
            if (!isset($codeMap[$code])) {
                return TaxNeutralReclassification::UNKNOWN_ACCOUNT;
            }
            $after[] = [
                'account_id' => $codeMap[$code]['id'],
                'side'       => (string) ($line['side'] ?? ''),
                'amount'     => (float) ($line['amount'] ?? 0),
                'is_red_storno' => (bool) ($line['is_red_storno'] ?? false),
            ];
        }

        return TaxNeutralReclassification::violation(
            $this->journal->linesForEntry($entryId, $supplierId, $this->db->pdo()->inTransaction()),
            $after,
            $this->accounts->idToAccountMap($supplierId),
            $this->posting->incomeTaxFiledForYear($supplierId, (int) substr($entryDate, 0, 4)),
        );
    }

    /**
     * Přenese přeúčtovaný účet výnosu (vydaná faktura) nebo nákladu (přijatá faktura)
     * i na položky dokladu.
     *
     * Zaúčtování faktury se staví z účtů položek ({@see PostingService::buildFromInvoice()},
     * {@see PostingService::buildFromPurchaseInvoice()}). Kdyby položka dál vedla na starý
     * účet, vrátila by ho do deníku každá další úprava dokladu nebo jeho znovuzaúčtování,
     * a detail faktury by ukazoval jiný účet než deník.
     *
     * Přenáší se jen jednoznačný případ: z zápisu zmizel právě jeden účet a stejná částka
     * přibyla na právě jednom jiném, a ten původní je účtem, na který podle dokladu míří
     * některá jeho položka (SSOT {@see PostingService::issuedItemRevenueAccounts()} a
     * {@see PostingService::purchaseItemExpenseAccounts()}, ne jen vyplněný sloupec: účet
     * z předkontace, produktu nebo pravidla by jinak zůstal beze změny). Rozdělení na víc
     * účtů se na položky rozpočítat nedá a zůstane na účetní.
     *
     * Po zápisu se účty položek spočítají znovu. Když tytéž položky nemíří na nový účet
     * (např. nedaňová analytika se odvozuje znovu), zápis do položek se vrátí: doklad
     * zůstane, jak byl, a deník nese přeúčtování jako dosud.
     *
     * @param 'invoice'|'purchase_invoice' $sourceType
     * @param list<array{account_code:?string, side:string, amount:float}> $before
     * @param list<array{account_code:string, side:string, amount:float}> $after
     */
    private function syncItemAccounts(int $supplierId, string $sourceType, int $docId, string $entryDate, array $before, array $after): int
    {
        $moved = $this->movedAccount($supplierId, $before, $after);
        if ($moved === null) {
            return 0;
        }
        [$from, $to] = $moved;

        $resolve = fn (): array => array_map(
            fn (string $code): string => $this->posting->redirectedAccountCode($supplierId, $code, $entryDate, true),
            $sourceType === 'invoice'
                ? $this->posting->issuedItemRevenueAccounts($supplierId, $docId, $entryDate, true)['accounts']
                : $this->posting->purchaseItemExpenseAccounts($supplierId, $docId, $entryDate, true),
        );
        try {
            $itemIds = array_map('intval', array_keys(array_filter($resolve(), static fn (string $c): bool => $c === $from)));
        } catch (PostingException) {
            return 0;
        }
        if ($itemIds === []) {
            return 0;
        }

        [$table, $fk, $column, $extra] = $sourceType === 'invoice'
            ? ['invoice_items', 'invoice_id', 'revenue_account_code', []]
            : ['purchase_invoice_items', 'purchase_invoice_id', 'expense_account_code', ['expense_rule_id', 'expense_classification_source']];
        $parent = $sourceType === 'invoice' ? 'invoices' : 'purchase_invoices';
        $in = implode(', ', array_fill(0, count($itemIds), '?'));
        $columns = implode(', ', array_map(static fn (string $c): string => 'it.' . $c, [$column, ...$extra]));
        $read = $this->db->pdo()->prepare(
            "SELECT it.id, {$columns} FROM {$table} it JOIN {$parent} d ON d.id = it.{$fk}
              WHERE d.id = ? AND d.supplier_id = ? AND it.id IN ({$in}) FOR UPDATE"
        );
        $read->execute([$docId, $supplierId, ...$itemIds]);
        $previous = $read->fetchAll(\PDO::FETCH_ASSOC);

        $set = implode(', ', ["it.{$column} = ?", ...array_map(static fn (string $c): string => "it.{$c} = NULL", $extra)]);
        $update = $this->db->pdo()->prepare(
            "UPDATE {$table} it JOIN {$parent} d ON d.id = it.{$fk}
                SET {$set}
              WHERE d.id = ? AND d.supplier_id = ? AND it.id IN ({$in})"
        );
        $update->execute([$to, $docId, $supplierId, ...$itemIds]);

        try {
            $now = $resolve();
            $consistent = array_filter($itemIds, static fn (int $id): bool => ($now[$id] ?? null) === $to) === $itemIds;
        } catch (PostingException) {
            $consistent = false;
        }
        if ($consistent) {
            return count($itemIds);
        }
        $restore = $this->db->pdo()->prepare(
            "UPDATE {$table} SET " . implode(', ', array_map(static fn (string $c): string => "{$c} = ?", [$column, ...$extra]))
            . " WHERE id = ? AND {$fk} = ?"
        );
        foreach ($previous as $row) {
            $restore->execute([...array_map(static fn (string $c): mixed => $row[$c], [$column, ...$extra]), (int) $row['id'], $docId]);
        }
        return 0;
    }

    /**
     * Přenese přeúčtovaný saldokontní účet (závazek přijaté, pohledávka vydané faktury)
     * do protiúčtu řádků dokladu ({@see SettlementAccountRebook::persist}), aby ho další
     * úprava nebo znovuzaúčtování dokladu nevrátily. Stejný jednoznačný případ jako
     * {@see syncItemAccounts()}: zmizel právě jeden účet, a to saldokontní účet dokladu.
     * Uhrazený doklad, doklad bez saldokonta a doklad se zálohou se nemění: uhrazený si
     * účet svého zápisu drží sám ({@see PartnerSettlementAccount::keptForPaidDocument}).
     *
     * @param 'invoice'|'purchase_invoice' $sourceType
     * @param list<array{account_code:?string, side:string, amount:float}> $before
     * @param list<array{account_code:string, side:string, amount:float}> $after
     */
    private function syncSettlementAccount(int $supplierId, string $sourceType, int $docId, array $before, array $after): int
    {
        $moved = $this->movedAccount($supplierId, $before, $after);
        if ($moved === null) {
            return 0;
        }
        [$from, $to] = $moved;
        $rebook = new SettlementAccountRebook($this->db, $this->posting);
        if ((new PartnerSettlementAccount($this->db))->hasPayment($supplierId, $sourceType, $docId)
            || $this->posting->documentCounterAccountBlocker($supplierId, $sourceType, $docId) !== null
            || !$rebook->wasSettlementAccount($supplierId, $sourceType, $before, $from)
        ) {
            return 0;
        }
        return $rebook->persist($supplierId, $sourceType, $docId, $to);
    }

    /**
     * Jednoznačná výměna účtu mezi řádky před a po: z deníku zmizel právě jeden účet a stejná
     * částka přibyla na právě jednom jiném (kódy po přesměrování syntetiky). Jinak null.
     *
     * @param list<array<string,mixed>> $before
     * @param list<array<string,mixed>> $after
     * @return array{0:string, 1:string}|null [z, na]
     */
    private function movedAccount(int $supplierId, array $before, array $after): ?array
    {
        $volume = [];
        foreach ([[$before, -1], [$after, 1]] as [$lines, $sign]) {
            foreach ($lines as $line) {
                if (($line['account_code'] ?? null) === null) {
                    continue;
                }
                $code = $this->posting->redirectedAccountCode($supplierId, (string) $line['account_code']);
                $volume[$code] = ($volume[$code] ?? 0) + $sign * JournalLineAmount::cents($line['amount'] ?? 0);
            }
        }
        $removed = array_keys(array_filter($volume, static fn (int $c): bool => $c < 0));
        $added = array_keys(array_filter($volume, static fn (int $c): bool => $c > 0));
        if (count($removed) !== 1 || count($added) !== 1) {
            return null;
        }
        [$from, $to] = [(string) $removed[0], (string) $added[0]];
        if ($volume[$from] + $volume[$to] !== 0) {
            return null;
        }
        foreach ($after as $line) {
            if ($this->posting->redirectedAccountCode($supplierId, (string) ($line['account_code'] ?? '')) === $from) {
                return null;
            }
        }
        return [$from, $to];
    }

    /** Zámek účetnictví k datu (§35 soft-close) — zamčené je datum <= locked_until. */
    private static function locked(string $date, ?string $lockedUntil): bool
    {
        return $lockedUntil !== null && $date <= $lockedUntil;
    }

    private function lockedUntil(int $supplierId): ?string
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT locked_until FROM accounting_supplier_settings WHERE supplier_id = ?'
            . ($this->db->pdo()->inTransaction() ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId]);
        $value = $stmt->fetchColumn();
        return $value === false || $value === null ? null : (string) $value;
    }

    /**
     * Přeúčtování přijaté faktury nebo zápisu ve formě single: řádek, který se shoduje s původním (účet, strana, částka,
     * červené storno), nese jeho stávající dimenze. Razítko dimenzí ho pak znovu nerozdělí
     * podle položek dokladu ({@see Dimension\DimensionStamper::assign()}), takže opakované
     * zaúčtování dá tytéž díly s původem dimenze. Řádek s rozpadem dimenze se vyhodnotí z dokladu.
     *
     * @param list<int> $entryIds původní zápisy dokladu
     * @param list<array<string,mixed>> $lines opravené řádky
     * @return list<array<string,mixed>>
     */
    private function withCurrentDimensions(int $supplierId, string $sourceType, array $entryIds, string $entryDate, array $lines): array
    {
        if ($entryIds === [] || (!in_array($sourceType, ['purchase_invoice', ...self::IN_PLACE_SOURCES], true) && !$this->entryForms->formAt($supplierId, $entryDate, true)->isSingle())) {
            return $lines;
        }
        $assignments = new DimensionAssignmentRepository($this->db);
        $dims = [];
        $origins = [];
        $splits = [];
        foreach ($entryIds as $entryId) {
            $dims += $assignments->entryLineDimensions($supplierId, $entryId, true);
            $origins += $assignments->entryLineOrigins($supplierId, $entryId, true);
            $splits += $assignments->entryLineSplits($supplierId, $entryId, true);
        }
        if ($dims === []) {
            return $lines;
        }
        $old = (new DocumentPostingGroup($this->db))->lines($supplierId, $entryIds, true);
        $siblings = [];
        foreach ($old as $o) {
            $key = $o['account_code'] . '|' . $o['side'];
            $siblings[$key] = ($siblings[$key] ?? 0) + 1;
        }
        $carry = function (int $i, array $o) use (&$lines, $dims, $origins, $splits, $siblings): void {
            $lineId = (int) $o['id'];
            if (isset($dims[$lineId]) && !isset($splits[$lineId])) {
                $lines[$i]['current_dimensions'] = $dims[$lineId];
                $lines[$i]['current_dimension_origins'] = $origins[$lineId] ?? [];
                $lines[$i]['split_siblings'] = $siblings[$o['account_code'] . '|' . $o['side']];
            }
        };
        $sameMovement = static fn (array $o, array $line): bool => (string) $o['side'] === (string) ($line['side'] ?? '')
            && (bool) $o['is_red_storno'] === (bool) ($line['is_red_storno'] ?? false)
            && JournalLineAmount::cents((string) $o['amount']) === JournalLineAmount::cents($line['amount'] ?? 0);
        // Nejdřív řádky beze změny (týž účet), pak řádek s přeúčtovaným účtem: dimenze
        // převezme, jen když mu zbyl jediný původní řádek se stejnou stranou a částkou.
        $unmatched = [];
        foreach ($lines as $i => $line) {
            $code = (string) ($line['account_code'] ?? '');
            $codes = [$code, $this->posting->redirectedAccountCode($supplierId, $code)];
            foreach ($old as $j => $o) {
                if (in_array((string) $o['account_code'], $codes, true) && $sameMovement($o, $line)) {
                    unset($old[$j]);
                    $carry($i, $o);
                    continue 2;
                }
            }
            $unmatched[] = $i;
        }
        foreach ($unmatched as $i) {
            $candidates = array_filter($old, static fn (array $o): bool => $sameMovement($o, $lines[$i]));
            if (count($candidates) === 1) {
                $j = array_key_first($candidates);
                $carry($i, $old[$j]);
                unset($old[$j]);
            }
        }
        return $lines;
    }

    /**
     * @return list<array{account_code:?string, account_name:?string, side:string, amount:float}>
     */
    private function describeLines(int $supplierId, int $entryId): array
    {
        $map = $this->accounts->idToAccountMap($supplierId);
        $out = [];
        foreach ($this->journal->linesForEntry($entryId, $supplierId, $this->db->pdo()->inTransaction()) as $line) {
            $acc = $map[(int) $line['account_id']] ?? null;
            $out[] = [
                'account_code' => isset($acc['code']) ? (string) $acc['code'] : null,
                'account_name' => isset($acc['name']) ? (string) $acc['name'] : null,
                'side'         => (string) $line['side'],
                'amount'       => (float) $line['amount'],
                'is_red_storno' => (bool) ($line['is_red_storno'] ?? false),
            ];
        }
        return $out;
    }
}
