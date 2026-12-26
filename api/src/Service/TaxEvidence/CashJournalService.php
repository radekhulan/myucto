<?php

declare(strict_types=1);

namespace MyInvoice\Service\TaxEvidence;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\CashJournalRepository;
use MyInvoice\Repository\TaxProfileRepository;
use MyInvoice\Repository\TaxConstantsRepository;
use MyInvoice\Service\Currency\CnbExchangeRateClient;
use MyInvoice\Service\Vat\VatStatusService;

/**
 * Peněžní deník daňové evidence (Epic DE, A2) — kasová báze §7b / §23 ZDP.
 *
 * Orchestruje {@see CashJournalRepository} (READ-ONLY UNION tří noh + dedup + tenant
 * scoping banky přes account-number, R4), aplikuje daňový klasifikátor (§5 spec),
 * dopočítá běžný zůstatek (opening + SQL window running_delta + změny stavů) a totály per §7b kbelík.
 *
 * Klasifikátor je čistá funkce nad řádkem unionu:
 *  - R7  DPH rozpad per-movement: u plátce základ = amount × (bez_dph / s_dph), zbytek → nedaňový.
 *  - R8  daňový výdaj jen když purchase_invoices.tax_deductible=1 AND document_kind<>'advance'.
 *  - R9  osvobozené příjmy (invoices.income_tax_exempt=1) → samostatný bucket, mimo základ.
 *  - R10 nezařazený PŘÍCHOZÍ bankovní pohyb → 'nezarazeno' (mimo totály) + blokující varování,
 *        NIKDY tiše 'nedaňový' (podhodnotil by základ daně).
 *  - R11 proforma/tax_document: inkaso počítáno jednou (dedup v repu); dobropis (peníze ven na
 *        credit_note) snižuje daňový příjem přes fyzickou nohu se znaménkem směru.
 *
 * Reconciliation checks{} (R5) je VYSVĚTLENÁ VARIANCE proti TaxProfileRepository::annualIncome,
 * ne rovnostní assert — panel jen vyčíslí a rozepíše rozdíl, nikdy nevyhazuje výjimku.
 */
final class CashJournalService
{
    /**
     * Kolik chybějících kurzových dnů se smí dotáhnout z ČNB v jednom sestavení deníku.
     * Jeden den = jeden HTTP dotaz (~60 ms) a zaplní VŠECHNY měny toho dne, takže deset
     * je pod tři sekundy i při studeném startu. Zbytek dotáhne další otevření deníku
     * nebo jednorázově `api/bin/backfill-cnb-rates.php` — na to seznam varování odkazuje.
     */
    private const RATE_FETCH_LIMIT = 10;

    public function __construct(
        private readonly CashJournalRepository $repo,
        private readonly TaxProfileRepository $taxProfiles,
        private readonly Connection $db,
        private readonly TaxConstantsRepository $constants,
        private readonly TaxExpenseAllocationCalculator $taxExpenses,
        private readonly VatStatusService $vatStatus,
        private readonly CnbExchangeRateClient $cnb,
    ) {}

    /**
     * Postaví deník za rozsah [from, to].
     *
     * @param array{year?:int, limit?:int, offset?:int} $opts
     * @return array<string,mixed> {from, to, opening_balance, closing_balance, rows[], totals{}, checks{}, warnings[]}
     */
    public function build(int $supplierId, string $from, string $to, array $opts = []): array
    {
        $isVatPayer = $this->isVatPayerAt($supplierId, $to);
        $year = isset($opts['year']) ? (int) $opts['year'] : (int) substr($from, 0, 4);
        $taxConstants = $this->constants->forYear($year);

        // #28: chybějící kurz dotáhneme JEŠTĚ PŘED dotazem na pohyby, ať je řádek
        // rovnou oceněný správně a ne jen nouzově sousedním dnem.
        $balances = $this->repo->balancePlan($supplierId, $from, $to);
        $rateWarnings = $this->ensureExchangeRates($supplierId, $to, $balances);
        $this->repo->loadHistory($supplierId, $from, $isVatPayer, $balances);
        $opening = round(array_sum($balances->opening()), 2);
        $raw = $this->repo->movements($supplierId, $from, $to, $isVatPayer); // vše v rozsahu (totály se počítají nad celkem)
        $batch = $this->batch($supplierId, $raw);

        $totals = [
            'prijem_danovy'     => 0.0,
            'prijem_osvobozeny' => 0.0,
            'prijem_nedanovy'   => 0.0,
            'vydaj_danovy'      => 0.0,
            'vydaj_nedanovy'    => 0.0,
            'prevody'           => 0.0,
            'private'           => 0.0,
            'nezarazeno'        => 0.0,
            'net'               => 0.0,
        ];
        // R5 vysvětlení variance
        $variance = [
            'partial_payment_income'      => 0.0, // inkaso z faktur, které ještě nejsou status='paid'
            'cash_sale_income'            => 0.0, // hotovostní prodej bez faktury (cash purpose='sale')
            'virtual_leg_income'          => 0.0, // noha C (manual/mark_paid/legacy) — timing vůči YEAR(paid_at)
            'offset_correction_income'    => 0.0, // noha O — oprava dřívějších úhrad ke dni zápočtu dobropisu
        ];

        $rows = [];
        $instrumentMoves = [];
        $warnings = $rateWarnings;
        $missingFxWarnings = [];
        $bucketKeyMap = [
            'income_taxable'   => 'prijem_danovy',
            'income_exempt'    => 'prijem_osvobozeny',
            'income_nontax'    => 'prijem_nedanovy',
            'expense_taxable'  => 'vydaj_danovy',
            'expense_nontax'   => 'vydaj_nedanovy',
            'transfer'         => 'prevody',
            'private'          => 'private',
        ];

        foreach ($raw as $r) {
            $movementVatPayer = $this->isVatPayerAt($supplierId, (string) $r['movement_date']);
            $c = $this->classify($r, $movementVatPayer, $taxConstants, $supplierId, $year, $batch);
            foreach ($c['fx_missing_movements'] ?? [] as $missing) {
                $missingFxWarnings[$missing['source_type'] . ':' . $missing['source_id']] = $this->missingFxWarning($missing);
            }
            if ($r['source_type'] === 'credit_note_offset' && $c['alloc'] === []) {
                continue; // zápočet nic nepřerozdělil
            }

            foreach ($c['alloc'] as $bucket => $amt) {
                if (isset($bucketKeyMap[$bucket])) {
                    $totals[$bucketKeyMap[$bucket]] = round($totals[$bucketKeyMap[$bucket]] + $amt, 2);
                }
            }
            if ($c['unclassified'] && !isset($c['payroll_allocated'])) {
                $totals['nezarazeno'] = round($totals['nezarazeno'] + $r['amount'], 2);
                $warnings[] = [
                    'source_type' => (string) $r['source_type'],
                    'source_id'   => (int) $r['source_id'],
                    'date'        => (string) $r['movement_date'],
                    'direction'   => (string) $r['direction'],
                    'amount'      => (float) $r['amount'],
                    'blocking'    => $c['blocking'],
                    'message'     => $r['source_type'] === 'gopay'
                        ? ($c['blocking']
                            ? 'Platba GoPay bez spárované úhrady faktury — dořešte ji v modulu GoPay (chybí v daňovém příjmu).'
                            : 'Vratka GoPay bez spárovaného dobropisu — dořešte ji v modulu GoPay.')
                        : ($c['blocking']
                            ? 'Nezařazený příchozí bankovní pohyb — zařaďte jej (mimo daňový základ, riziko podhodnocení příjmu).'
                            : 'Nezařazený bankovní pohyb — zařaďte jej pro správný daňový základ.'),
                ];
            }

            // #164: navázané úhrady nesedí na bankovní pohyb. Řádek nese skutečnou částku
            // pohybu a daňové složky jsou přepočtené na ni, nesoulad ale musí účetní vidět:
            // převis znamená duplicitní nebo chybné párování (blokuje, dokud se neopraví),
            // nerozdělený zbytek je část pohybu bez dokladu a jde do „nezařazeno".
            $unallocated = (float) ($c['unallocated'] ?? 0.0);
            if ($unallocated != 0.0) {
                $totals['nezarazeno'] = round($totals['nezarazeno'] + $unallocated, 2);
            }
            if (($c['payroll_manual_override'] ?? false) === true) {
                $warnings[] = [
                    'type'        => 'payroll_manual_override',
                    'source_type' => (string) $r['source_type'],
                    'source_id'   => (int) $r['source_id'],
                    'date'        => (string) $r['movement_date'],
                    'direction'   => (string) $r['direction'],
                    'amount'      => (float) $r['amount'],
                    'blocking'    => false,
                    'message'     => 'Ruční zařazení pohybu se liší od daňového zařazení podle mzdové úhrady.',
                ];
            }
            if (($c['payroll_return_override'] ?? false) === true) {
                $warnings[] = [
                    'type'        => 'payroll_return_override',
                    'source_type' => (string) $r['source_type'],
                    'source_id'   => (int) $r['source_id'],
                    'date'        => (string) $r['movement_date'],
                    'direction'   => (string) $r['direction'],
                    'amount'      => (float) $r['amount'],
                    'blocking'    => true,
                    'message'     => 'Původní mzdová platba byla zařazena ručně. Ověřte její daňové zařazení a v peněžním deníku zařaďte ručně také vratku.',
                ];
            }
            if (($c['payroll_mismatch'] ?? false) === true) {
                $warnings[] = [
                    'type'        => 'payroll_payment_allocation',
                    'source_type' => (string) $r['source_type'],
                    'source_id'   => (int) $r['source_id'],
                    'date'        => (string) $r['movement_date'],
                    'direction'   => (string) $r['direction'],
                    'amount'      => $unallocated > 0.0 ? $unallocated : (float) $r['amount'],
                    'blocking'    => true,
                    'message'     => sprintf(
                        'Mzdový pohyb %s ze dne %s (%s Kč) je spárovaný ve výši %s Kč. Daňové zařazení má %s Kč. '
                        . 'Zkontrolujte párování v agendě Mzdy → Platby nebo zařaďte pohyb ručně v peněžním deníku.',
                        (string) $r['doc_no'],
                        (string) $r['movement_date'],
                        number_format((float) $r['amount'], 2, ',', ' '),
                        number_format((float) $c['payroll_allocated'], 2, ',', ' '),
                        number_format(abs((float) $c['base']), 2, ',', ' '),
                    ),
                ];
            }
            if (($c['allocation_issue'] ?? null) !== null) {
                $over = $c['allocation_issue'] === 'over';
                $warnings[] = [
                    'type'        => $over ? 'bank_allocation_exceeds_movement' : 'bank_allocation_below_movement',
                    'source_type' => 'bank',
                    'source_id'   => (int) $r['source_id'],
                    'date'        => (string) $r['movement_date'],
                    'direction'   => (string) $r['direction'],
                    'amount'      => $over ? (float) $r['amount'] : $unallocated,
                    'blocking'    => $over,
                    'message'     => $over
                        ? sprintf(
                            'Navázané úhrady bankovního pohybu ze dne %s převyšují jeho částku %s Kč. '
                                . 'Pohyb je nejspíš spárovaný vícekrát. V deníku je jen skutečná částka, '
                                . 'opravte párování.',
                            (string) $r['movement_date'],
                            number_format((float) $r['amount'], 2, ',', ' '),
                        )
                        : sprintf(
                            'Bankovní pohyb ze dne %s je navázaný na doklady jen částečně, %s Kč '
                                . 'zůstává nezařazeno. Dopárujte zbytek pohybu.',
                            (string) $r['movement_date'],
                            number_format($unallocated, 2, ',', ' '),
                        ),
                ];
            }

            // #28: cizoměnový pohyb, který se neměl čím ocenit. Po dotažení kurzů z ČNB
            // (ensureExchangeRates) i po nouzovém ocenění nejbližším pozdějším kurzem
            // sem spadne jen pohyb v měně, o které v `exchange_rates` NENÍ ANI JEDEN
            // řádek a doklad nemá vlastní kurz — typicky exotická měna mimo lístek ČNB.
            // Dřív kvůli takovému dokladu spadlo sestavení celého deníku na 500; teď
            // projde s nulou a účetní dostane adresné blokující varování.
            if (($r['fx_rate_missing'] ?? false) === true) {
                $missingFxWarnings[$r['source_type'] . ':' . $r['source_id']] = $this->missingFxWarning($r);
            }

            // R5: sub-agregace pro vysvětlení variance (jen daňový příjem)
            $taxableIncome = $c['alloc']['income_taxable'] ?? 0.0;
            if ($r['source_type'] === 'credit_note_offset') {
                $variance['offset_correction_income'] = round($variance['offset_correction_income'] + $taxableIncome, 2);
            }
            if ($taxableIncome > 0) {
                if (($r['inv_status'] ?? null) !== null && $r['inv_status'] !== 'paid') {
                    $variance['partial_payment_income'] = round($variance['partial_payment_income'] + $taxableIncome, 2);
                }
                if ($r['source_type'] === 'cash' && ($r['cash_purpose'] ?? null) === 'sale') {
                    $variance['cash_sale_income'] = round($variance['cash_sale_income'] + $taxableIncome, 2);
                }
                if ($r['source_type'] === 'invoice_payment') {
                    $variance['virtual_leg_income'] = round($variance['virtual_leg_income'] + $taxableIncome, 2);
                }
            }

            $signed = $r['direction'] === 'in' ? (float) $r['amount'] : -(float) $r['amount'];
            $balances->movement($r, $signed);
            $running = round($opening + (float) ($r['running_delta'] ?? 0.0) + $balances->adjustment(), 2);
            $rows[] = [
                'source_type'         => (string) $r['source_type'],
                'source_id'           => (int) $r['source_id'],
                'invoice_id'          => $r['invoice_id'] !== null ? (int) $r['invoice_id'] : null,
                'purchase_invoice_id' => $r['purchase_invoice_id'] !== null ? (int) $r['purchase_invoice_id'] : null,
                'date'                => (string) $r['movement_date'],
                'doc_no'              => (string) $r['doc_no'],
                // Číslo dokladu dodavatele (přijatá faktura); `doc_no` nese naše interní číslo.
                'vendor_doc_no'       => (string) ($r['vendor_doc_no'] ?? ''),
                'partner'             => (string) $r['partner'],
                'description'         => (string) $r['description'],
                'direction'           => (string) $r['direction'],
                'income'              => $r['direction'] === 'in' ? (float) $r['amount'] : null,
                'expense'             => $r['direction'] === 'out' ? (float) $r['amount'] : null,
                'running_balance'     => $running,
                'bucket'              => $c['bucket'],
                'base'                => $c['base'],
                'vat'                 => $c['vat'],
                'unclassified'        => $c['unclassified'],
                'blocking'            => $c['blocking'],
                'fx_rate_missing'     => ($r['fx_rate_missing'] ?? false) === true || ($c['fx_rate_missing'] ?? false) === true,
                'instrument'          => (string) ($r['instrument'] ?? 'virtual'),
                'gopay_clearing_id'   => $r['gopay_clearing_id'] ?? null,
            ];
            $instrument = (string) ($r['instrument'] ?? 'virtual');
            $instrumentMoves[$instrument] = round(($instrumentMoves[$instrument] ?? 0.0) + $signed, 2);
        }

        // H2: bankovní úhrady mimo spárované výpisy (změna účtu / currencies.account_number)
        // → celá bankovní historie by jinak tiše zmizela ze základu daně. Blokující varování.
        $orphanBank = $this->repo->orphanedBankPaymentCount($supplierId);
        if ($orphanBank > 0) {
            $warnings[] = [
                'type'        => 'orphan_bank_payments',
                'source_type' => 'bank',
                'source_id'   => 0,
                'date'        => $to,
                'direction'   => 'in',
                'amount'      => 0.0,
                'count'       => $orphanBank,
                'blocking'    => true,
                'message'     => $orphanBank . ' bankovních úhrad není v žádném spárovaném výpisu '
                    . '(zkontrolujte čísla účtů v Nastavení — jinak chybí v daňovém základu).',
            ];
        }

        $totals['net'] = round($totals['prijem_danovy'] - $totals['vydaj_danovy'], 2);
        $balances->advanceTo($to);
        $closing = round($opening + $this->sumSigned($raw) + $balances->adjustment(), 2);

        return [
            'from'            => $from,
            'to'              => $to,
            'year'            => $year,
            'is_vat_payer'    => $isVatPayer,
            'opening_balance' => $opening,
            'closing_balance' => $closing,
            'balance_adjustment' => $balances->adjustment(),
            'balance_changes' => $balances->changes(),
            'balances'        => $this->instrumentBalances($balances, $instrumentMoves),
            'rows'            => $rows,
            'totals'          => $totals,
            'checks'          => $this->reconciliation($supplierId, $year, $isVatPayer, $totals, $variance),
            'warnings'        => array_merge($warnings, array_values($missingFxWarnings)),
        ];
    }

    private function missingFxWarning(array $r): array
    {
        $doc = trim((string) $r['doc_no']);
        $partner = trim((string) $r['partner']);
        return [
            'type'        => 'fx_rate_missing',
            'source_type' => (string) $r['source_type'],
            'source_id'   => (int) $r['source_id'],
            'date'        => (string) $r['movement_date'],
            'direction'   => (string) $r['direction'],
            'amount'      => 0.0,
            'blocking'    => true,
            'message'     => sprintf(
                'Cizoměnový pohyb %s ze dne %s%s se nepodařilo ocenit - pro jeho měnu '
                    . 'není znám žádný kurz. Zadejte kurz přímo na dokladu, jinak pohyb '
                    . 'nevstupuje do daňového základu.',
                $doc !== '' ? '„' . $doc . '"' : '#' . (int) $r['source_id'],
                (string) $r['movement_date'],
                $partner !== '' ? ' (' . $partner . ')' : '',
            ),
        ];
    }

    /**
     * #28: dotáhne z ČNB kurzy pro dny, ke kterým deník nemá čím ocenit cizoměnový
     * pohyb, a vrátí varování o tom, co ani potom ocenit přesně nejde.
     *
     * Proč za běhu a ne jen cronem: `cron-cnb-rates` drží historii souvislou OD SVÉHO
     * ZAVEDENÍ dál, ale nepokryje pohyb starší, než kam sahá kurzová historie instalace
     * — a přesně ten shazoval deník u čerstvého tenanta, který zaeviduje loňské doklady.
     * Doplnění je jednorázové: kurz se uloží do sdílené `exchange_rates`, takže druhé
     * otevření deníku už síť nepotřebuje. V demu klient síť nepoužívá vůbec.
     *
     * Deník se kvůli téhle pomocné akci NIKDY nesmí zastavit — nedostupná ČNB znamená
     * jen nouzové ocenění sousedním dnem a varování, ne chybu. Proto `catch (\Throwable)`.
     *
     * @return list<array<string,mixed>> varování do `warnings[]`
     */
    private function ensureExchangeRates(int $supplierId, string $to, CashJournalBalances $balances): array
    {
        $gaps = $this->repo->unpricedCurrencyDays($supplierId, $to, self::RATE_FETCH_LIMIT + 1, $balances);
        if ($gaps === []) {
            return [];
        }

        // Ptáme se JEN na měny, o kterých už nějaký kurz známe (`forward_date`) — tedy
        // takové, které ČNB prokazatelně vyhlašuje. Bez téhle podmínky by exotická měna
        // mimo kurzovní lístek (a takovou nedoplní ani ČNB) posílala osm marných HTTP
        // dotazů při KAŽDÉM otevření deníku, navždy. Neznámou měnu tak neoceníme, ale to
        // je stav, který se stejně řeší kurzem na dokladu.
        // Datum mimo rozsah, za který ČNB kurzy vyhlašuje (od roku 1991 do dneška),
        // se ptát nemá smysl — budoucí kurz ještě neexistuje a starší nikdy nebyl.
        $today = date('Y-m-d');
        $fetchable = array_values(array_filter(
            $gaps,
            static fn (array $g): bool => $g['forward_date'] !== null
                && $g['date'] <= $today
                && $g['date'] >= '1991-01-01',
        ));
        $backlog = count($gaps) > self::RATE_FETCH_LIMIT;
        foreach (array_slice($fetchable, 0, self::RATE_FETCH_LIMIT) as $gap) {
            try {
                $this->cnb->getRate($gap['currency'], new \DateTimeImmutable($gap['date']));
            } catch (\Throwable) {
                // Síť ani ČNB nejsou spolehlivé; zbytek si poradí nouzovým oceněním.
            }
        }

        // Bez pokusu o dotažení se nemohlo nic změnit — druhý dotaz by jen opsal ten první.
        $remaining = $fetchable === []
            ? array_slice($gaps, 0, self::RATE_FETCH_LIMIT)
            : $this->repo->unpricedCurrencyDays($supplierId, $to, self::RATE_FETCH_LIMIT, $balances);

        $warnings = [];
        foreach ($remaining as $gap) {
            // Bez jediného známého kurzu měny se pohyb ocenit nedá vůbec — to hlásí
            // adresněji per-řádkové varování `fx_rate_missing` (zná i číslo dokladu).
            if ($gap['forward_date'] === null) {
                continue;
            }
            $warnings[] = [
                'type'        => 'fx_rate_approximate',
                'source_type' => 'exchange_rate',
                'source_id'   => 0,
                'date'        => $gap['date'],
                'direction'   => 'in',
                'amount'      => 0.0,
                'blocking'    => false,
                'message'     => sprintf(
                    'Ke dni %s není znám kurz %s — pohyby toho dne jsou oceněny nejbližším '
                        . 'pozdějším kurzem ze dne %s. Kurz se pokusíme dotáhnout z ČNB při '
                        . 'dalším otevření deníku.',
                    $gap['date'],
                    $gap['currency'],
                    $gap['forward_date'],
                ),
            ];
        }

        if ($backlog) {
            $warnings[] = [
                'type'        => 'fx_rate_backlog',
                'source_type' => 'exchange_rate',
                'source_id'   => 0,
                'date'        => $to,
                'direction'   => 'in',
                'amount'      => 0.0,
                'blocking'    => false,
                'message'     => 'Kurzová historie má víc mezer, než se stihne doplnit najednou — '
                    . 'doplňuje se po částech při každém otevření deníku. Rychlejší je '
                    . 'jednorázové doplnění příkazem `php api/bin/backfill-cnb-rates.php --apply`.',
            ];
        }

        return $warnings;
    }

    /**
     * Měsíční kasové ZDANITELNÉ příjmy [1..12] => CZK — kasový protějšek
     * {@see \MyInvoice\Repository\TaxProfileRepository::monthlyIncome()} pro daňovou evidenci.
     * Slouží k projekci běžícího roku (odhad daně a pojistného) i ke sledování limitů
     * paušálního režimu; u plátce DPH je to částka BEZ DPH (prorata už proběhla v classify()).
     *
     * Osvobozené příjmy (§ 4 ZDP, bucket income_exempt) sem ZÁMĚRNĚ nepatří — ani do jedné
     * z těch dvou rolí (#52):
     *  - do základu daně a vyměřovacích základů pojistného osvobozený příjem nevstupuje,
     *  - do rozhodných příjmů pro pásmo paušálního režimu taky ne: rozhodnými příjmy jsou
     *    podle § 2a odst. 5 ZDP „příjmy ze samostatné činnosti do výše …" a § 7a odst. 1
     *    písm. b) bod 1 uvádí příjmy od daně osvobozené jako kategorii, kterou poplatník smí
     *    mít VEDLE rozhodných příjmů — tedy mimo ně.
     * Dřív (pod názvem monthlyIncomeForFlatTax) se oba kbelíky sčítaly, takže osvobozená
     * faktura nafoukla projekci i teploměr limitu 2 M.
     *
     * @return array<int,float>
     */
    public function monthlyTaxableIncome(int $supplierId, int $year): array
    {
        $from = sprintf('%04d-01-01', $year);
        $to = sprintf('%04d-12-31', $year);
        $isVatPayer = $this->isVatPayerAt($supplierId, $to);
        $taxConstants = $this->constants->forYear($year);
        $monthly = array_fill(1, 12, 0.0);

        $raw = $this->repo->movements($supplierId, $from, $to, $isVatPayer);
        $batch = $this->batch($supplierId, $raw);
        foreach ($raw as $row) {
            $classified = $this->classify(
                $row,
                $this->isVatPayerAt($supplierId, (string) $row['movement_date']),
                $taxConstants,
                $supplierId,
                $year,
                $batch,
            );
            $income = (float) ($classified['alloc']['income_taxable'] ?? 0);
            if ($income == 0.0) {
                continue;
            }
            $month = (int) substr((string) $row['movement_date'], 5, 2);
            if ($month >= 1 && $month <= 12) {
                $monthly[$month] = round($monthly[$month] + $income, 2);
            }
        }

        return $monthly;
    }

    /**
     * Pohyby deníku v rozsahu jednoho kalendářního roku s rozpadem do kbelíků, bez
     * dotahování kurzů a bez totálů. Podklad pro analytiku po dimenzích v daňové
     * evidenci ({@see CashJournalDimensionService}); kbelíky jsou tytéž jako v deníku.
     *
     * @return list<array{row:array<string,mixed>, alloc:array<string,float>}>
     */
    public function classifiedMovements(int $supplierId, string $from, string $to): array
    {
        $year = (int) substr($from, 0, 4);
        $isVatPayer = $this->isVatPayerAt($supplierId, $to);
        $taxConstants = $this->constants->forYear($year);
        $out = [];
        $raw = $this->repo->movements($supplierId, $from, $to, $isVatPayer);
        $batch = $this->batch($supplierId, $raw);
        foreach ($raw as $row) {
            $classified = $this->classify(
                $row,
                $this->isVatPayerAt($supplierId, (string) $row['movement_date']),
                $taxConstants,
                $supplierId,
                $year,
                $batch,
            );
            if ($row['source_type'] === 'credit_note_offset' && $classified['alloc'] === []) {
                continue;
            }
            if (($classified['fx_rate_missing'] ?? false) === true) $row['fx_rate_missing'] = true;
            $out[] = ['row' => $row, 'alloc' => $classified['alloc']];
        }
        return $out;
    }

    /**
     * Podklady sdílené řádky jednoho sestavení deníku, načtené dávkou místo dotazu pro každý
     * řádek: zápočty přijatých faktur (kalkulačka je filtruje k datu úhrady) a podklady
     * opravných řádků zápočtů. Platí jen pro tohle sestavení, nikde se nedrží.
     *
     * @param list<array<string,mixed>> $raw
     * @return array{purchase_offsets: array<int, list<array<string,mixed>>>, corrections: array<int, array<string,mixed>>}
     */
    private function batch(int $supplierId, array $raw): array
    {
        $corrections = [];
        $invoiceIds = [];
        $bankIds = [];
        $legacyCashIds = [];
        $loanPaymentIds = [];
        $payrollSources = ['bank' => [], 'cash' => []];
        $years = [];
        $ruleYears = [];
        foreach ($raw as $r) {
            if (isset($payrollSources[$r['source_type']])) {
                $payrollSources[$r['source_type']][] = (int) $r['source_id'];
            }
            if ($r['source_type'] === 'credit_note_offset') {
                $corrections[] = (int) $r['source_id'];
            }
            if (($r['purchase_invoice_id'] ?? null) !== null) $invoiceIds[(int) $r['purchase_invoice_id']] = true;
            if ($r['source_type'] === 'bank' && ($r['bank_class'] ?? '') === 'expense') $bankIds[] = (int) $r['source_id'];
            if ($r['source_type'] === 'cash' && ($r['cash_purpose'] ?? '') === 'invoice_payment'
                && ($r['invoice_id'] ?? null) !== null && ($r['inv_overpaid'] ?? null) === null) $legacyCashIds[] = (int) $r['source_id'];
            if ($r['source_type'] === 'bank' && ($r['other_item_kind'] ?? null) === 'payable:loan'
                && !$this->isOtherItemPrincipal($r, (float) $r['amount'])) $loanPaymentIds[] = (int) $r['source_id'];
            if (isset($r['movement_date'])) $years[(int) substr((string) $r['movement_date'], 0, 4)] = true;
            if (!empty($r['override_from_rule'])) {
                $ruleYears[(int) substr((string) $r['movement_date'], 0, 4)] = true;
            }
        }
        $corrections = $this->repo->creditNoteOffsetCorrections($supplierId, $corrections);
        foreach ($corrections as $correction) {
            if ($correction['doc_type'] !== 'purchase_invoice') continue;
            $invoiceIds[$correction['invoice_id']] = true;
            foreach ($correction['payments'] as $payment) $years[(int) substr($payment['date'], 0, 4)] = true;
        }
        foreach ($this->taxExpenses->bankPurchaseInvoiceIds($supplierId, $bankIds) as $id) $invoiceIds[$id] = true;
        $offsets = $this->taxExpenses->purchaseOffsets($supplierId, array_keys($invoiceIds));
        foreach ($offsets as $notes) foreach ($notes as $note) $invoiceIds[(int) $note['id']] = true;
        $limits = [];
        foreach (array_keys($years) as $year) $limits[$year] = (float) ($this->constants->forYear($year)['fixed_asset_limit'] ?? 80000);
        return [
            'purchase_offsets' => $offsets,
            'corrections' => $corrections,
            'purchase_inputs' => $this->taxExpenses->purchaseInputs($supplierId, array_keys($invoiceIds), array_keys($years)),
            'fixed_asset_limits' => $limits,
            'final_years' => $this->repo->finalTaxEvidenceYears($supplierId, array_keys($ruleYears)),
            'payroll_amounts' => $this->repo->payrollMatchedAmounts($supplierId, $payrollSources['bank'], $payrollSources['cash']),
            'legacy_cash_overpayments' => $this->repo->legacyCashOverpayments($supplierId, $legacyCashIds),
            'loan_payments' => $this->repo->otherItemPaymentComponents($supplierId, $loanPaymentIds),
        ];
    }

    // ── klasifikátor §5 ──────────────────────────────────────────────────────

    /**
     * Zařadí jeden řádek unionu do §7b/§23 kbelíků. Vrací:
     *  alloc: [bucketKey => signedAmount], bucket: primární label, base/vat: daňový split
     *  (pro zobrazení), unclassified/blocking: R10.
     *
     * @param array<string,mixed> $r
     * @param array{purchase_offsets?: array<int, list<array<string,mixed>>>, corrections?: array<int, array<string,mixed>>} $batch
     *        podklady načtené dávkou ({@see batch()}); bez nich se dotazuje pro každý řádek
     * @return array{alloc:array<string,float>, bucket:string, base:float, vat:float, unclassified:bool, blocking:bool}
     */
    private function classify(
        array $r,
        bool $isVatPayer,
        array $taxConstants,
        int $supplierId,
        int $year,
        array $batch = [],
    ): array
    {
        if ($r['source_type'] === 'cash' && isset($batch['legacy_cash_overpayments'][(int) $r['source_id']])) {
            $r['inv_overpaid'] = $batch['legacy_cash_overpayments'][(int) $r['source_id']];
        }
        $amount    = (float) $r['amount'];
        $direction = (string) $r['direction'];
        $source    = (string) $r['source_type'];

        // GoPay: výplata vyúčtování na bankovní účet je převod mezi vlastními prostředky.
        // Příjem vznikl už inkasem platby přes GoPay (úhrada faktury), takže bankovní pohyb
        // spárovaný s vyúčtováním nesmí tvořit příjem znovu — ani ručním zařazením.
        // Párování výplaty ho zároveň zařadí jako převod stejnou cestou jako ruční zařazení
        // a pravidla bankovních pohybů (GoPayService::matchPayout), tady jde o pojistku.
        if ($source === 'bank' && ($r['gopay_clearing_id'] ?? null) !== null) {
            return $this->wholeToBucket('transfer', $amount, $direction);
        }
        if ($source === 'gopay') {
            return $this->goPayAlloc($amount, $direction, $r, $isVatPayer);
        }
        if ($source === 'credit_note_offset') {
            return $this->offsetCorrectionAlloc($r, $supplierId, $batch);
        }

        $payroll = $batch['payroll_amounts'][$source][(int) $r['source_id']] ?? null;
        $payrollAllocation = null;
        if ($payroll !== null || ($source === 'cash' && ($r['cash_purpose'] ?? null) === 'payroll')) {
            $nativeAmount = $source === 'bank' ? (float) $r['bank_native_amount'] : $amount;
            $payrollAllocation = $this->payrollExpenseAlloc(
                $amount, $direction, $nativeAmount, $payroll ?? ['matched' => 0.0, 'taxable' => 0.0],
            );
        }
        $override = $r['override_bucket'] ?? null;
        $overrideFromRule = (bool) ($r['override_from_rule'] ?? false)
            && !isset($batch['final_years'][(int) substr((string) $r['movement_date'], 0, 4)]);
        if ($override !== null && $override !== '' && !($overrideFromRule && $payroll !== null)) {
            $classified = $payroll !== null && $direction === 'in' && in_array($override, ['expense_taxable', 'expense_nontax'], true)
                ? $this->single($override, -$amount, $override, $override === 'expense_taxable' ? -$amount : 0.0)
                : $this->wholeToBucket((string) $override, $amount, $direction, $r, $isVatPayer,
                    $supplierId, $year, $batch['purchase_inputs'] ?? null);
            if ($payroll !== null && !(bool) ($r['override_from_rule'] ?? false) && $payrollAllocation['alloc'] !== []) {
                $classified['payroll_manual_override'] = $classified['alloc'] !== $payrollAllocation['alloc'];
            }
            return $classified;
        }
        if ($payrollAllocation !== null) {
            return $payrollAllocation;
        }

        // 1) Hotovost — self-klasifikace přes purpose.
        if ($source === 'cash') {
            $purpose = (string) ($r['cash_purpose'] ?? 'other');
            switch ($purpose) {
                case 'sale':
                    return $this->cashVatAlloc($amount, $r, true, $isVatPayer, $supplierId, $year);
                case 'purchase':
                    return $this->cashVatAlloc($amount, $r, false, $isVatPayer, $supplierId, $year);
                case 'invoice_payment':
                    return $this->incomeAlloc($amount, $direction, $r, $isVatPayer);
                case 'purchase_payment':
                    return $this->expenseAlloc($amount, $direction, $r, $isVatPayer, $taxConstants, $supplierId, $year, $batch);
                case 'transfer':
                    return $this->wholeToBucket('transfer', $amount, $direction);
                default: // 'other' — uživatelem zvolený nestandardní účel → nedaňový
                    return $direction === 'in'
                        ? $this->single('income_nontax', $amount, 'income_nontax')
                        : $this->single('expense_nontax', $amount, 'expense_nontax');
            }
        }

        // 1b) Banka — AGREGOVANÝ příjem/výdaj (repo předpočítal CZK base per bank_transaction_id;
        //     jeden pohyb = jeden řádek i u sloučené úhrady N faktur/PF, #89). base/vat/exempt
        //     hotové v CZK — klasifikátor jen rozdělí do kbelíků.
        if ($source === 'bank' && ($r['bank_class'] ?? null) === 'income') {
            return self::bankIncomeAllocation($r);
        }
        if ($source === 'bank' && ($r['bank_class'] ?? null) === 'expense') {
            $fit = self::bankAllocationFit($r);
            $base = $this->taxExpenses->forBankPayment(
                $supplierId,
                (int) $r['source_id'],
                $isVatPayer,
                $year,
                (float) ($taxConstants['fixed_asset_limit'] ?? 80000),
                $batch['purchase_offsets'] ?? null,
                $batch['purchase_inputs'] ?? null,
            );
            return $this->bankExpenseAlloc($fit['portion'], $direction, round($base * $fit['ratio'], 2)) + $fit;
        }

        // 2) Vazba na vydanou fakturu → příjem (i dobropis: out = záporný příjem, R11).
        //    (Legacy 1:1 přes matched_invoice_id — bez předpočítané agregace, single-invoice.)
        if ($r['invoice_id'] !== null) {
            return $this->incomeAlloc($amount, $direction, $r, $isVatPayer);
        }

        // 3) Vazba na přijatou fakturu → výdaj (R8 filtry).
        if ($r['purchase_invoice_id'] !== null) {
            return $this->expenseAlloc($amount, $direction, $r, $isVatPayer, $taxConstants, $supplierId, $year, $batch);
        }

        // 4) Banka bez vazby → bankovní poplatek (heuristika) nebo NEZAŘAZENO (R10).
        if ($source === 'bank') {
            if ($this->isOtherItemPrincipal($r, $amount)) {
                return $direction === 'in'
                    ? $this->single('income_nontax', $amount, 'income_nontax')
                    : $this->single('expense_nontax', $amount, 'expense_nontax');
            }
            $loanPayment = $this->loanInterestAlloc($r, $amount, $direction, $batch['loan_payments'][(int) $r['source_id']] ?? null);
            if ($loanPayment !== null) {
                return $loanPayment;
            }
            if ($direction === 'out' && $this->looksLikeOwnTaxOrInsurance((string) $r['description'])) {
                return $this->single('expense_nontax', $amount, 'expense_nontax');
            }
            if ($direction === 'out' && $this->looksLikeBankFee((string) $r['description'])) {
                return $this->single('expense_taxable', $amount, 'expense_taxable', $amount, 0.0);
            }
            // NIKDY tiše nedaňový: příchozí je blokující (podhodnotil by základ daně).
            return [
                'alloc'        => [],
                'bucket'       => 'nezarazeno',
                'base'         => 0.0,
                'vat'          => 0.0,
                'unclassified' => true,
                'blocking'     => $direction === 'in',
            ];
        }

        // 5) Fallback (nemělo by nastat — noha C má vždy vazbu).
        return $direction === 'in'
            ? $this->single('income_nontax', $amount, 'income_nontax')
            : $this->single('expense_nontax', $amount, 'expense_nontax');
    }

    /**
     * Pohyb vyúčtování GoPay (noha G). Poplatky jsou daňový výdaj ke dni srážky (finanční
     * služba bez DPH, celé = základ), dobropis poplatků ho snižuje, vratka k dobropisu
     * snižuje příjem stejně jako bankovní vratka (prorata DPH dobropisu) a výplata na
     * bankovní účet je převod. Kreditní pohyb bez spárované úhrady faktury a vratka bez
     * dobropisu zůstávají nezařazené (příchozí blokuje), dořeší se v modulu GoPay.
     *
     * @param array<string,mixed> $r
     * @return array{alloc:array<string,float>, bucket:string, base:float, vat:float, unclassified:bool, blocking:bool}
     */
    private function goPayAlloc(float $amount, string $direction, array $r, bool $isVatPayer): array
    {
        switch ((string) ($r['gopay_type'] ?? '')) {
            case 'clearing_fee':
            case 'storno_fee':
                return $this->single('expense_taxable', $amount, 'expense_taxable', $amount, 0.0);
            case 'fee_credit':
                return $this->single('expense_taxable', -$amount, 'expense_taxable', -$amount, 0.0);
            case 'payout':
                return $this->wholeToBucket('transfer', $amount, $direction);
            case 'storno':
                if ($r['invoice_id'] !== null) {
                    return $this->incomeAlloc($amount, $direction, $r, $isVatPayer);
                }
                break;
        }
        return [
            'alloc'        => [],
            'bucket'       => 'nezarazeno',
            'base'         => 0.0,
            'vat'          => 0.0,
            'unclassified' => true,
            'blocking'     => $direction === 'in',
        ];
    }

    /**
     * Opravný řádek zápočtu dobropisu (noha O). Úhrada se dělí jen podle zápočtů známých
     * v den úhrady, takže pozdější zápočet dřívější úhrady nepřerozdělí a uzavřený rok
     * zůstane, jak byl. Rozdíl, který zápočet do těch úhrad vnáší, nese tenhle řádek ke dni
     * zápočtu: každá dřívější úhrada se rozdělí týmiž funkcemi jako její vlastní řádek,
     * jednou se zápočty do tohoto zápočtu včetně a jednou bez něj. Rozdíl jde do daňového
     * (u osvobozené faktury osvobozeného) příjmu, resp. daňového výdaje, a s opačným
     * znaménkem do DPH. Peníze netečou, částka řádku je 0. Bez rozdílu (neplátce, dobropis
     * se stejným složením jako faktura) vrací prázdnou alokaci a řádek se v deníku vynechá.
     *
     * Součet řádků úhrad a oprav za všechny roky tak dá rozdělení podle faktury minus
     * dobropis, stejně jako by se úhrady přerozdělily zpětně.
     *
     * @param array<string,mixed> $r
     * @param array<string,mixed> $batch podklady načtené dávkou ({@see batch()})
     * @return array{alloc:array<string,float>, bucket:string, base:float, vat:float, unclassified:bool, blocking:bool}
     */
    private function offsetCorrectionAlloc(array $r, int $supplierId, array $batch): array
    {
        $basis = isset($batch['corrections'])
            ? ($batch['corrections'][(int) $r['source_id']] ?? null)
            : $this->repo->creditNoteOffsetCorrection($supplierId, (int) $r['source_id']);
        $offsets = isset($batch['purchase_offsets'], $basis['invoice_id'])
            ? ($batch['purchase_offsets'][$basis['invoice_id']] ?? [])
            : null;
        $issued = ($basis['doc_type'] ?? '') === 'invoice';
        $delta = 0.0;
        $overrideAlloc = [];
        $overrideBase = 0.0;
        $overrideVat = 0.0;
        $missingFx = [];
        foreach ($basis['payments'] ?? [] as $p) {
            $context = $p['override_context'] ?? null;
            $missing = ($p['override_bucket'] ?? '') !== '' && $context !== null
                ? (($context['before']['fx_rate_missing'] ?? false) ? $context['before'] : null)
                : ($p['fx_missing_movement'] ?? null);
            if ($missing !== null) {
                $missingFx[] = $missing;
                continue;
            }
            $isVatPayer = $p['is_vat_payer'];
            $shares = [];
            foreach (['before', 'after'] as $phase) {
                $coverage = $p['coverage'];
                if ($phase === 'before' && array_key_exists('raw', $coverage ?? [])
                    && ($p['kind'] !== 'legacy_cash' || $basis['previous_offset_on'] === null)
                    && ($basis['previous_offset_on'] === null || $p['date'] >= $basis['previous_offset_on'])) {
                    $coverage = $coverage['raw'];
                }
                $shares[$phase] = ($coverage['comparable'] ?? false)
                    ? PaymentCoverage::overpaidShare($coverage['prior'], $coverage['amount'], $basis['coverage_' . $phase]) : 0.0;
            }
            if (($p['override_bucket'] ?? '') !== '') {
                if ($context === null && ($p['exchange_rate'] === null || $p['exchange_rate'] <= 0)) {
                    throw new \RuntimeException('Pro cizoměnovou bankovní úhradu chybí kurz ke dni pohybu.');
                }
                $amount = $context !== null ? (float) $context['before']['amount'] : round($p['amount'] * $p['exchange_rate'], 2);
                $allocations = [];
                foreach (['before', 'after'] as $phase) {
                    $payment = $context[$phase] ?? ($issued
                        ? ['invoice_id' => $basis['invoice_id'], 'inv_vat' => $basis['vat_' . $phase],
                           'inv_with_vat' => $basis['gross_' . $phase], 'inv_overpaid' => $amount * $shares[$phase]]
                        : ['purchase_invoice_id' => $basis['invoice_id'], 'pi_vat' => $basis['vat_' . $phase],
                           'pi_with_vat' => $basis['gross_' . $phase]]);
                    if ($context !== null && $p['kind'] === 'legacy_bank') $payment['inv_overpaid'] = $amount * $shares[$phase];
                    // Ruční klasifikace má vlastní prioritu i nad osvobozením, majetkem a odpočtem.
                    // Faktura s řádkovým rozpisem se dělí podle rozpisu jako řádek úhrady
                    // (#555); zápočet podíl rozpisu nemění, oprava tak u ní nic nepřerozdělí.
                    $allocations[$phase] = $this->wholeToBucket($p['override_bucket'], $amount, $p['direction'], $payment,
                        $context !== null ? (bool) $payment['override_is_vat_payer'] : $isVatPayer,
                        $supplierId, (int) substr($p['date'], 0, 4), $batch['purchase_inputs'] ?? null);
                }
                foreach ($allocations['after']['alloc'] as $bucket => $value) {
                    $overrideAlloc[$bucket] = ($overrideAlloc[$bucket] ?? 0.0) + $value - ($allocations['before']['alloc'][$bucket] ?? 0.0);
                }
                $overrideBase += $allocations['after']['base'] - $allocations['before']['base'];
                $overrideVat += $allocations['after']['vat'] - $allocations['before']['vat'];
                continue;
            }
            if ($issued) {
                $sign = $p['direction'] === 'in' ? 1.0 : -1.0;
                $bases = [];
                foreach (['before', 'after'] as $phase) {
                    // C1 odečítá dvě zaokrouhlené korunové částky; legacy banka zaokrouhluje
                    // podíl z celé korunové banky. Moderní agregace dělí platbu před převodem.
                    if ($p['kind'] === 'manual' && $p['native_rate'] !== null) {
                        $covered = round($p['coverage']['amount'] * (1 - $shares[$phase]), 2);
                        $overpaid = round($p['amount'] - round($covered * $p['native_rate'], 2), 2);
                    } elseif ($p['kind'] === 'legacy_bank') {
                        $overpaid = round($p['amount'] * $shares[$phase], 2);
                    } else {
                        $bases[$phase] = $this->prorateBase($p['amount'], $basis['vat_' . $phase], $basis['gross_' . $phase], $isVatPayer, $p['amount'] * $shares[$phase]);
                        continue;
                    }
                    $bases[$phase] = $this->invoiceIncomeBase($p['amount'], [
                        'inv_vat' => $basis['vat_' . $phase], 'inv_with_vat' => $basis['gross_' . $phase], 'inv_overpaid' => $overpaid,
                    ], $isVatPayer);
                }
                $delta += $sign * ($bases['after'] - $bases['before']);
                continue;
            }
            $sign = $p['direction'] === 'out' ? 1.0 : -1.0;
            $year = (int) substr($p['date'], 0, 4);
            $limit = $batch['fixed_asset_limits'][$year] ?? (float) ($this->constants->forYear($year)['fixed_asset_limit'] ?? 80000);
            if ($p['exchange_rate'] === null || $p['exchange_rate'] <= 0) {
                throw new \RuntimeException('Pro cizoměnovou bankovní úhradu chybí kurz ke dni pohybu.');
            }
            $amount = round($p['amount'] * $p['exchange_rate'], 2);
            $taxable = fn (int $throughOffsetId, string $phase): float => $this->taxExpenses->forPurchaseInvoice(
                $supplierId, $basis['invoice_id'], $amount,
                $isVatPayer, $year, $limit, ['overpaid_share' => $shares[$phase]], $basis['offset_on'], $throughOffsetId, $offsets,
                $batch['purchase_inputs'] ?? null,
            );
            $delta += $sign * ($taxable($basis['offset_id'], 'after') - $taxable($basis['offset_id'] - 1, 'before'));
        }

        $delta = round($delta, 2);
        $exempt = $issued && (int) ($r['inv_exempt'] ?? 0) === 1;
        $bucket = $issued ? ($exempt ? 'income_exempt' : 'income_taxable') : 'expense_taxable';
        $nontax = $issued ? 'income_nontax' : 'expense_nontax';
        $alloc = $overrideAlloc;
        $alloc[$bucket] = ($alloc[$bucket] ?? 0.0) + $delta;
        $alloc[$nontax] = ($alloc[$nontax] ?? 0.0) - $delta;
        $alloc = array_filter(array_map(static fn (float $value): float => round($value, 2), $alloc), static fn (float $value): bool => $value != 0.0);
        if ($alloc !== []) $bucket = array_key_first($alloc);
        return ['alloc' => $alloc, 'bucket' => $bucket,
                'base' => round(($exempt ? 0.0 : $delta) + $overrideBase, 2), 'vat' => round(-$delta + $overrideVat, 2),
                'unclassified' => false, 'blocking' => $missingFx !== [],
                'fx_rate_missing' => $missingFx !== [], 'fx_missing_movements' => $missingFx];
    }

    /**
     * Příjem z vydané faktury: R9 (osvobozeno → income_exempt), jinak daňový základ s
     * R7 proratou; znaménko dle směru (out = dobropis/vratka snižuje příjem, R11).
     *
     * @param array<string,mixed> $r
     * @return array{alloc:array<string,float>, bucket:string, base:float, vat:float, unclassified:bool, blocking:bool}
     */
    private function incomeAlloc(float $amount, string $direction, array $r, bool $isVatPayer): array
    {
        $sign = $direction === 'in' ? 1.0 : -1.0;

        if ((int) ($r['inv_exempt'] ?? 0) === 1) {
            // #52: osvobozená noha se u plátce DPH dělí na základ a DPH stejně jako zdanitelná
            // níž — DPH z osvobozené faktury je průběžná položka státu, ne příjem poplatníka.
            // Bez toho by „z toho vyloučeno" bylo brutto, kdežto TaxProfileRepository
            // ::annualExemptIncome() vedle toho hlásí netto.
            $exemptBase = $this->invoiceIncomeBase($amount, $r, $isVatPayer);
            $exemptVat  = round($amount - $exemptBase, 2);
            $alloc = ['income_exempt' => round($sign * $exemptBase, 2)];
            if ($exemptVat != 0.0) {
                $alloc['income_nontax'] = round($sign * $exemptVat, 2);
            }
            return [
                'alloc'        => $alloc,
                'bucket'       => 'income_exempt',
                // `base` = DAŇOVÝ základ (§7), ten je u osvobozené faktury nulový — shodně
                // s bankIncomeAlloc(), kde do base jde jen income_taxable.
                'base'         => 0.0,
                'vat'          => round($sign * $exemptVat, 2),
                'unclassified' => false,
                'blocking'     => false,
            ];
        }

        $base = $this->invoiceIncomeBase($amount, $r, $isVatPayer);
        $vat  = round($amount - $base, 2);
        $alloc = ['income_taxable' => round($sign * $base, 2)];
        if ($vat != 0.0) {
            $alloc['income_nontax'] = round($sign * $vat, 2);
        }
        return [
            'alloc'        => $alloc,
            'bucket'       => 'income_taxable',
            'base'         => round($sign * $base, 2),
            'vat'          => round($sign * $vat, 2),
            'unclassified' => false,
            'blocking'     => false,
        ];
    }

    /**
     * Výdaj z přijaté faktury: R8 (nedaňová / záloha → expense_nontax), jinak daňový
     * základ s R7 proratou. Znaménko dle směru (in = přijatý dobropis/vratka snižuje
     * výdaj, R11) — zrcadlo {@see incomeAlloc}.
     *
     * Bez toho by vratka z přijatého dobropisu (peníze přišly ZPĚT, tedy direction='in')
     * výdaj ZVÝŠILA místo snížila — chyba 2× částka v základu DPFO § 7.
     *
     * @param array<string,mixed> $r
     * @param array<string,mixed> $batch podklady načtené dávkou ({@see batch()})
     * @return array{alloc:array<string,float>, bucket:string, base:float, vat:float, unclassified:bool, blocking:bool}
     */
    private function expenseAlloc(
        float $amount,
        string $direction,
        array $r,
        bool $isVatPayer,
        array $taxConstants,
        int $supplierId,
        int $year,
        array $batch = [],
    ): array
    {
        // Výdaj je 'out'; opačný směr = vratka, tedy záporný výdaj.
        $sign = $direction === 'out' ? 1.0 : -1.0;
        $base = $this->taxExpenses->forPurchaseInvoice(
            $supplierId,
            (int) $r['purchase_invoice_id'],
            $amount,
            $isVatPayer,
            $year,
            (float) ($taxConstants['fixed_asset_limit'] ?? 80000),
            // #247: konkrétní úhrada, podle které kalkulátor pozná přeplatek faktury.
            // Ručně zaplacená faktura (noha C2) platí amount_to_pay, které brutto nepřesáhne.
            $r['source_type'] === 'cash' ? ['type' => 'cash', 'id' => (int) $r['source_id']] : null,
            (string) $r['movement_date'],
            null,
            isset($batch['purchase_offsets']) ? ($batch['purchase_offsets'][(int) $r['purchase_invoice_id']] ?? []) : null,
            $batch['purchase_inputs'] ?? null,
        );
        $vat  = round($sign * ($amount - $base), 2);
        $base = round($sign * $base, 2);
        $alloc = ['expense_taxable' => $base];
        if ($vat != 0.0) {
            $alloc['expense_nontax'] = $vat;
        }
        return [
            'alloc'        => $alloc,
            'bucket'       => 'expense_taxable',
            'base'         => $base,
            'vat'          => $vat,
            'unclassified' => false,
            'blocking'     => false,
        ];
    }

    /**
     * Bankovní PŘÍJEM z předpočítané agregace (repo, CZK): jeden bankovní pohyb může
     * settlovat N vydaných faktur (sloučená úhrada #89). base i exempt jsou už sečtené
     * per-faktura s R7 proratou (od #52 se prorata dělá i na osvobozené noze, tj. obě jsou
     * u plátce DPH bez DPH); DPH složka = amount − base − exempt → income_nontax.
     * Znaménko dle směru (out = dobropis/vratka snižuje příjem, R11).
     *
     * @param array<string,mixed> $r
     * @return array{alloc:array<string,float>, bucket:string, base:float, vat:float, unclassified:bool, blocking:bool}
     */
    public static function bankIncomeAllocation(array $r): array
    {
        $fit = self::bankAllocationFit($r);
        $classification = self::bankIncomeAlloc($fit['portion'], (string) $r['direction'], $r, $fit['ratio']);
        return $classification + $fit;
    }

    private static function bankIncomeAlloc(float $amount, string $direction, array $r, float $ratio): array
    {
        $sign   = $direction === 'in' ? 1.0 : -1.0;
        $base   = round((float) ($r['bank_income_base'] ?? 0.0) * $ratio, 2);
        $exempt = round((float) ($r['bank_income_exempt'] ?? 0.0) * $ratio, 2);
        $vat    = round($amount - $base - $exempt, 2);

        $alloc = [];
        if ($base   != 0.0) $alloc['income_taxable'] = round($sign * $base, 2);
        if ($exempt != 0.0) $alloc['income_exempt']  = round($sign * $exempt, 2);
        if ($vat    != 0.0) $alloc['income_nontax']  = round($sign * $vat, 2);

        $bucket = $base != 0.0 ? 'income_taxable' : ($exempt != 0.0 ? 'income_exempt' : 'income_nontax');
        return [
            'alloc'        => $alloc,
            'bucket'       => $bucket,
            'base'         => round($sign * $base, 2),
            'vat'          => round($sign * $vat, 2),
            'unclassified' => false,
            'blocking'     => false,
        ];
    }

    /**
     * #164: jak se navázané úhrady (alokace) vejdou do skutečného bankovního pohybu.
     * Řádek deníku nese vždy částku pohybu; alokace jen určují, jakou jeho část a v jakém
     * poměru rozdělit do daňových kbelíků.
     *
     *  - portion: část pohybu v CZK, kterou alokace vysvětlují,
     *  - ratio: přepočet daňových složek spočtených z alokací (v CZK) na `portion`,
     *  - unallocated: zbytek pohybu bez alokace (do „nezařazeno"),
     *  - allocation_issue: 'over' = alokace převyšují pohyb (duplicitní nebo chybné
     *    párování), 'under' = část pohybu není rozdělená, null = v pořádku.
     *
     * Nesoulad se posuzuje v měně pohybu, ne v CZK. Jinak by kurz dne úhrady proti
     * kurzu dne pohybu vypadal jako chyba párování. Úhrada v jiné měně, než je účet
     * (EUR faktura zaplacená z korunového účtu), se v měně pohybu porovnat nedá; tam
     * rozhoduje skutečně zaúčtovaná koruna a kurzový rozdíl se rozpustí poměrem.
     *
     * @param array<string,mixed> $r
     * @return array{portion:float, ratio:float, unallocated:float, allocation_issue:?string}
     */
    private static function bankAllocationFit(array $r): array
    {
        $movement = (float) $r['amount'];
        $allocated = abs((float) ($r['bank_alloc_czk'] ?? 0.0));
        $issue = null;
        $portion = $movement;

        if (($r['bank_alloc_cross_ccy'] ?? false) !== true) {
            $allocatedNative = abs((float) ($r['bank_alloc_native'] ?? 0.0));
            $movementNative = abs((float) ($r['bank_native_amount'] ?? 0.0));
            if ($allocatedNative > $movementNative + 0.005) {
                $issue = 'over';
            } elseif ($allocatedNative < $movementNative - 0.005) {
                $issue = 'under';
                $portion = $movementNative > 0.0 ? round($movement * $allocatedNative / $movementNative, 2) : 0.0;
            }
        }

        return [
            'portion'          => $portion,
            'ratio'            => $allocated > 0.0 ? $portion / $allocated : 0.0,
            'unallocated'      => round($movement - $portion, 2),
            'allocation_issue' => $issue,
        ];
    }

    /**
     * Bankovní VÝDAJ z předpočítané agregace (repo, CZK): jeden odchozí pohyb může uhradit
     * N přijatých faktur (payment_matches, H3). Daňový základ = jen deductible ne-zálohové PF
     * (R8, per-PF proratou); zbytek (nedaňové PF, zálohy, DPH složka) → expense_nontax.
     * Příchozí pohyb (vratka k přijatému dobropisu) výdaj snižuje, zrcadlo bankIncomeAlloc().
     * Dřív se směr nebral v úvahu a vratka výdaj zvýšila.
     *
     * @return array{alloc:array<string,float>, bucket:string, base:float, vat:float, unclassified:bool, blocking:bool}
     */
    private function bankExpenseAlloc(float $amount, string $direction, float $taxableAmount): array
    {
        $sign   = $direction === 'out' ? 1.0 : -1.0;
        $base   = round($sign * $taxableAmount, 2);
        $nontax = round($sign * ($amount - $taxableAmount), 2);

        $alloc = [];
        if ($base   != 0.0) $alloc['expense_taxable'] = $base;
        if ($nontax != 0.0) $alloc['expense_nontax']  = $nontax;

        return [
            'alloc'        => $alloc,
            'bucket'       => $base != 0.0 ? 'expense_taxable' : 'expense_nontax',
            'base'         => $base,
            'vat'          => $nontax,
            'unclassified' => false,
            'blocking'     => false,
        ];
    }

    /** @param array{matched: float, taxable: float, manual_source?: bool} $payroll */
    private function payrollExpenseAlloc(float $amount, string $direction, float $nativeAmount, array $payroll): array
    {
        $rate = $nativeAmount > 0.0 ? $amount / $nativeAmount : 0.0;
        $allocated = round($rate * $payroll['matched'], 2);
        $taxable = min($amount, round($rate * $payroll['taxable'], 2));
        $mismatch = abs($payroll['matched'] - $nativeAmount) >= 0.005 || $payroll['taxable'] < $payroll['matched'];
        $signed = $direction === 'out' ? $taxable : -$taxable;
        $manualSource = $payroll['manual_source'] ?? false;
        return [
            'alloc' => $taxable > 0.0 ? ['expense_taxable' => $signed] : [],
            'bucket' => $taxable > 0.0 ? 'expense_taxable' : 'nezarazeno',
            'base' => $signed,
            'vat' => 0.0,
            'unclassified' => $taxable === 0.0 && $mismatch,
            'blocking' => $mismatch || $manualSource,
            'payroll_return_override' => $manualSource,
            'unallocated' => round($amount - $taxable, 2),
            'payroll_mismatch' => $mismatch,
            'payroll_allocated' => $allocated,
        ];
    }

    /**
     * Hotovostní prodej/nákup: DPH split z cash_document_vat_lines (u plátce), jinak
     * celé brutto = základ.
     *
     * @param array<string,mixed> $r
     * @return array{alloc:array<string,float>, bucket:string, base:float, vat:float, unclassified:bool, blocking:bool}
     */
    private function cashVatAlloc(
        float $amount,
        array $r,
        bool $income,
        bool $isVatPayer,
        int $supplierId,
        int $year,
    ): array
    {
        if (!$income) {
            $base = $this->taxExpenses->forCashDocument(
                $supplierId,
                (int) $r['source_id'],
                $isVatPayer,
                $year,
            );
            $nontax = round($amount - $base, 2);
            $alloc = ['expense_taxable' => $base];
            if ($nontax != 0.0) {
                $alloc['expense_nontax'] = $nontax;
            }
            return ['alloc' => $alloc, 'bucket' => 'expense_taxable', 'base' => $base, 'vat' => $nontax,
                'unclassified' => false, 'blocking' => false];
        }

        // $amount i DPH základ/částka z cash_document_vat_lines jsou v DB už v CZK —
        // valutový doklad přepočítá CashDocumentService::resolveCurrency() kurzem PŘED
        // uložením (migrace 1114). Žádný další přepočet kurzem se tu tedy nedělá.
        $base = $amount;
        $vat  = 0.0;
        $vatBase = $r['cash_vat_base'] ?? null;
        $vatAmount = $r['cash_vat_amount'] ?? null;
        if ($isVatPayer && $vatBase !== null && $vatAmount !== null && (float) $vatBase > 0) {
            $base = round((float) $vatBase, 2);
            $vat  = round((float) $vatAmount, 2);
        }
        // Zbytek (amount − base − vat, např. zaokrouhlení nebo nepokrytá část) NESMÍ tiše zmizet
        // (M2) — spadne do nedaňového kbelíku (DPH/ostatní složka).
        $remainder = round($amount - $base - $vat, 2);
        $nontax = round($vat + $remainder, 2);
        if ($income) {
            $alloc = ['income_taxable' => $base];
            if ($nontax != 0.0) {
                $alloc['income_nontax'] = $nontax;
            }
            return ['alloc' => $alloc, 'bucket' => 'income_taxable', 'base' => $base, 'vat' => $nontax,
                    'unclassified' => false, 'blocking' => false];
        }
        throw new \LogicException('Nedostupná větev pokladní klasifikace.');
    }

    /**
     * #247: základ příjmu z úhrady vydané faktury. Poměrem DPH faktury se dělí jen část,
     * která fakturu hradí; přeplatek nad dosud neuhrazené brutto (`inv_overpaid`, v CZK se
     * znaménkem částky řádku, spočítá CashJournalRepository::ipCoverageSql) DPH nenese
     * a celý zůstává v základu. Řádek, který konkrétní úhradu nezná (vratka k dobropisu
     * bez vazby, GoPay vratka), nemá `inv_overpaid` a dělí se poměrem celý jako dosud.
     *
     * @param array<string,mixed> $r
     */
    private function invoiceIncomeBase(float $amount, array $r, bool $isVatPayer): float
    {
        $overpaid = $r['inv_overpaid'] ?? null;
        if ($overpaid === null || (float) $overpaid == 0.0) {
            return $this->prorateBase($amount, $r['inv_vat'] ?? null, $r['inv_with_vat'] ?? null, $isVatPayer);
        }
        $overpaid = (float) $overpaid;
        $covered = round($amount - $overpaid, 2);
        return round(
            $this->prorateBase($covered, $r['inv_vat'] ?? null, $r['inv_with_vat'] ?? null, $isVatPayer) + $overpaid,
            2,
        );
    }

    /**
     * R7: z uhrazeného brutto se vyloučí pouze evidovaná DPH; zaokrouhlení patří do základu.
     *
     * Poměr DPH platí i pro dobropis: ten má DPH i brutto záporné, poměr je tedy stejný
     * jako u faktury. Dřív podmínka `with <= 0` poslala celé brutto dobropisu do základu,
     * takže vratka plátce snížila daňový příjem i o DPH. Stejné pravidlo drží agregace
     * bankovní nohy (CashJournalRepository, binc.czk_base a czk_exempt).
     */
    private function prorateBase(float $amount, mixed $vat, mixed $with, bool $isVatPayer, float $overpaid = 0.0): float
    {
        if (!$isVatPayer || $vat === null || $with === null) {
            return round($amount, 2);
        }
        $w = (float) $with;
        if ($w == 0.0) {
            return round($amount, 2);
        }
        return round(($amount - $overpaid) * (1 - min(1.0, max(0.0, (float) $vat / $w))) + $overpaid, 2);
    }

    /**
     * Override / jednoduchá alokace celého pohybu do kbelíku dle mapy 1027, znaménko dle směru
     * u příjmových/výdajových kbelíků není potřeba (bucket sám nese směr).
     *
     * @return array{alloc:array<string,float>, bucket:string, base:float, vat:float, unclassified:bool, blocking:bool}
     */
    private function wholeToBucket(
        string $bucket,
        float $amount,
        string $direction,
        array $r = [],
        bool $isVatPayer = false,
        int $supplierId = 0,
        int $year = 0,
        ?array $purchaseInputs = null,
    ): array
    {
        $known = ['income_taxable', 'income_exempt', 'income_nontax',
                  'expense_taxable', 'expense_nontax', 'transfer', 'private'];
        if (!in_array($bucket, $known, true)) {
            // neznámý override → chová se jako nezařazeno (bezpečné, mimo totály)
            return ['alloc' => [], 'bucket' => 'nezarazeno', 'base' => 0.0, 'vat' => 0.0,
                    'unclassified' => true, 'blocking' => $direction === 'in'];
        }
        // LOW/pozn.: ruční 1027 override alokuje celé brutto (vč. DPH) jako základ a obchází
        // R7 proratu. Je to přijatelné pro pohyby BEZ faktury (nezná se DPH rozpad); u pohybu
        // s vazbou by měl uživatel spíš opravit klasifikaci dokladu než override.
        if ($bucket === 'income_taxable' && ($r['invoice_id'] ?? null) !== null) {
            $base = $this->invoiceIncomeBase($amount, $r, $isVatPayer);
            return $this->single($bucket, $base, $bucket, $base, round($amount - $base, 2));
        }
        if ($bucket === 'expense_taxable' && ($r['purchase_invoice_id'] ?? null) !== null) {
            // #555: osobní a nedaňové řádky rozpisu faktury zůstávají nedaňovým výdajem
            // i u ručně zařazeného pohybu, stejně jako u automatického (expenseAlloc).
            $allocated = $supplierId > 0 ? $this->taxExpenses->forClassifiedPurchasePayment(
                $supplierId, (int) $r['purchase_invoice_id'], $amount, $isVatPayer, $year, $purchaseInputs,
            ) : null;
            if ($allocated !== null) {
                $nontax = round($amount - $allocated, 2);
                $alloc = $allocated != 0.0 ? ['expense_taxable' => $allocated] : [];
                if ($nontax != 0.0) {
                    $alloc['expense_nontax'] = $nontax;
                }
                return ['alloc' => $alloc, 'bucket' => $allocated != 0.0 ? $bucket : 'expense_nontax',
                        'base' => $allocated, 'vat' => $nontax,
                        'unclassified' => false, 'blocking' => false];
            }
            $base = $this->prorateBase($amount, $r['pi_vat'] ?? null, $r['pi_with_vat'] ?? null, $isVatPayer);
            return $this->single($bucket, $base, $bucket, $base, round($amount - $base, 2));
        }
        $base = in_array($bucket, ['income_taxable', 'expense_taxable'], true) ? $amount : 0.0;
        return $this->single($bucket, $amount, $bucket, $base, 0.0);
    }

    /**
     * @return array{alloc:array<string,float>, bucket:string, base:float, vat:float, unclassified:bool, blocking:bool}
     */
    private function single(string $bucket, float $amount, string $label, float $base = 0.0, float $vat = 0.0): array
    {
        return [
            'alloc'        => [$bucket => round($amount, 2)],
            'bucket'       => $label,
            'base'         => round($base, 2),
            'vat'          => round($vat, 2),
            'unclassified' => false,
            'blocking'     => false,
        ];
    }

    /**
     * Heuristika bankovního poplatku (nespárovaný odchozí pohyb). M3: skenuje JEN popis
     * pohybu (description), NE protistranu — jinak by partner 'Coffee'/'Feeder s.r.o.'
     * planě spadl do daňového výdaje. Vzory s hranicí slova, ať 'fee' nematchne 'Feeder'.
     */
    /**
     * Bankovní pohyb CELÝ přiřazený k ostatním položkám, jejichž peníze nejsou příjmem ani
     * výdajem: splátka přijaté půjčky, vrácení přijaté kauce a vrácení složené kauce.
     * Jdou mimo základ bez dalšího rozhodování (k závazku se přiřazuje jen odchozí platba,
     * k pohledávce jen příchozí).
     *
     * Příchozí platba k poskytnuté půjčce zůstává nezařazená: druh se v aplikaci jmenuje
     * „Poskytnutá půjčka nebo splátka" a splátka prodeje je daňovým příjmem, takže by tiché
     * zařazení mezi nedaňové mohlo podhodnotit základ. Stejně pohyb přiřazený jen zčásti (např.
     * splátka i s úrokem) a ostatní druhy (nájem, pojištění, poplatek, náhrada): rozhoduje uživatel.
     * Výjimkou je splátka úvěru s vyplněnou daňově uznatelnou částí úroku ({@see loanInterestAlloc()}).
     *
     * @param array<string,mixed> $r
     */
    private function isOtherItemPrincipal(array $r, float $amount): bool
    {
        $allocated = $r['other_item_allocated'] ?? null;

        return $allocated !== null
            && abs((float) $allocated - $amount) < 0.005
            && in_array($r['other_item_kind'] ?? null, ['payable:loan', 'payable:deposit', 'receivable:deposit'], true);
    }

    /**
     * Splátka úvěru s úrokem (#445): pohyb CELÝ přiřazený k přijatému úvěru, jehož úrok
     * připadá na splátky s vyplněnou daňově uznatelnou částí úroku. Jistina a neuznatelná
     * část úroku (i se zaokrouhlením) jsou nedaňový výdaj, zadaná uznatelná část skutečně
     * uhrazeného úroku daňový výdaj. U částečné úhrady se uznatelná část bere poměrně
     * k uhrazenému úroku ({@see \MyInvoice\Service\Accounting\OtherItemInstallmentCoverage::deductibleInterest()}).
     *
     * Null = dosavadní chování (pohyb zůstává k ručnímu zařazení): údaj u některé splátky
     * nevyplněný, pohyb přiřazený jen zčásti, poplatek (jeho daňovou povahu nelze
     * předpokládat) nebo úhrada eurové položky.
     *
     * @param array<string,mixed> $r
     * @param array{total:float, principal:float, interest:float, fee:float, deductible:?float, foreign:bool}|null $payment
     * @return array{alloc:array<string,float>, bucket:string, base:float, vat:float, unclassified:bool, blocking:bool}|null
     */
    private function loanInterestAlloc(array $r, float $amount, string $direction, ?array $payment): ?array
    {
        if ($payment === null || $direction !== 'out' || ($r['other_item_kind'] ?? null) !== 'payable:loan'
            || $payment['foreign'] || $payment['deductible'] === null || $payment['interest'] <= 0.0
            || abs($payment['fee']) >= 0.005 || abs($payment['total'] - $amount) >= 0.005) {
            return null;
        }
        $taxable = round($payment['deductible'], 2);
        $nontax = round($amount - $taxable, 2);
        $alloc = $taxable != 0.0 ? ['expense_taxable' => $taxable] : [];
        if ($nontax != 0.0) {
            $alloc['expense_nontax'] = $nontax;
        }
        return ['alloc' => $alloc, 'bucket' => $taxable != 0.0 ? 'expense_taxable' : 'expense_nontax',
                'base' => $taxable, 'vat' => 0.0, 'unclassified' => false, 'blocking' => false];
    }

    private function looksLikeBankFee(string $description): bool
    {
        $hay = mb_strtolower($description);
        $patterns = [
            '/\bpoplat(ek|ky|ku)\b/u',
            '/\bfee\b/u',
            '/bank charge/u',
            '/cena za veden/u',
            '/veden[ií] účtu/u',
            '/\búplata za\b/u',
        ];
        foreach ($patterns as $re) {
            if (preg_match($re, $hay) === 1) {
                return true;
            }
        }
        return false;
    }

    private function looksLikeOwnTaxOrInsurance(string $description): bool
    {
        $hay = mb_strtolower($description);
        foreach ([
            '/\b(čssz|cssz|ossz|mssz)\b/u',
            '/\b(zdravotní|zdravotni)\s+pojišt/u',
            '/\b(vzp|ozp|zp[mšs]|čpzp|cpzp|rbp)\b/u',
            '/\bdaň\s+z\s+příjm/u',
            '/\bfinanční\s+úřad\b/u',
        ] as $pattern) {
            if (preg_match($pattern, $hay) === 1) {
                return true;
            }
        }
        return false;
    }

    // ── reconciliation checks{} (R5) ─────────────────────────────────────────

    /**
     * Vysvětlená variance deník vs TaxProfileRepository::annualIncome — NE rovnostní
     * assert. Vrací rozdíl a jeho rozpad; panel je informativní, nikdy nevyhazuje.
     *
     * @param array<string,float> $totals
     * @param array<string,float> $variance
     * @return array<string,mixed>
     */
    private function reconciliation(int $supplierId, int $year, bool $isVatPayer, array $totals, array $variance): array
    {
        $denikIncome = $totals['prijem_danovy'];
        $annualIncome = $this->taxProfiles->annualIncome($supplierId, $year, $isVatPayer);
        $diff = round($denikIncome - $annualIncome, 2);

        $explained = round(
            $variance['partial_payment_income']
            + $variance['cash_sale_income']
            + $variance['virtual_leg_income']
            + $variance['offset_correction_income'],
            2
        );

        return [
            'denik_prijem_danovy' => $denikIncome,
            'annual_income'       => $annualIncome,
            'variance'            => $diff,
            'explanations'        => [
                'partial_payments'          => $variance['partial_payment_income'],
                'cash_sales_without_invoice' => $variance['cash_sale_income'],
                'virtual_leg'               => $variance['virtual_leg_income'],
                'credit_note_offsets'       => $variance['offset_correction_income'],
            ],
            'explained_total'     => $explained,
            'residual'            => round($diff - $explained, 2),
            'is_equal_assert'     => false, // R5: reconciliation je vysvětlená odchylka, ne rovnost
        ];
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    /**
     * Zůstatky po peněžních prostředcích (pokladna, banka, GoPay, úhrady bez fyzického
     * pohybu). Součet otevíracích i konečných zůstatků = opening_balance / closing_balance.
     * Zůstatek GoPay je částka, kterou GoPay drží a ještě nevyplatil — sesouhlasí se
     * se zůstatkem obchodního účtu GoPay.
     *
     * @param array<string,float> $moves
     * @return list<array{instrument:string, opening:float, movement:float, balance_adjustment:float, closing:float}>
     */
    private function instrumentBalances(CashJournalBalances $balances, array $moves): array
    {
        $opening = $balances->opening();
        $adjustments = $balances->adjustments();
        $out = [];
        foreach (['cash', 'bank', 'gopay', 'virtual'] as $instrument) {
            $open = $opening[$instrument] ?? 0.0;
            $move = $moves[$instrument] ?? 0.0;
            $adjustment = $adjustments[$instrument] ?? 0.0;
            if (!isset($opening[$instrument]) && !isset($moves[$instrument]) && !isset($adjustments[$instrument])) {
                continue;
            }
            $out[] = [
                'instrument' => $instrument,
                'opening'    => round($open, 2),
                'movement'   => round($move, 2),
                'balance_adjustment' => $adjustment,
                'closing'    => round($open + $move + $adjustment, 2),
            ];
        }
        return $out;
    }

    /** @param list<array<string,mixed>> $rows */
    private function sumSigned(array $rows): float
    {
        $sum = 0.0;
        foreach ($rows as $r) {
            $sum += $r['direction'] === 'in' ? (float) $r['amount'] : -(float) $r['amount'];
        }
        return round($sum, 2);
    }

    private function isVatPayerAt(int $supplierId, string $date): bool
    {
        return $this->vatStatus->isVatPayerAt($supplierId, $date);
    }
}
