<?php

declare(strict_types=1);

namespace MyInvoice\Service\Migration\Pohoda;

use MyInvoice\Service\Accounting\FiscalCalendar;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Migration\MoneyS3\ImportProtocol;

/**
 * Stav jednoho běhu převodu, který si kroky předávají: cílová firma, export, protokol
 * a mapy vzniklé v předchozích krocích.
 *
 * Doklady se v mapách drží pod číslem dokladu z Pohody - v rámci agendy (roku) je
 * jednoznačné a právě pod ním je vede i deník (`act:number`).
 */
final class PohodaContext
{
    /** @var array<string,int> kód účtu v MyÚčtu (`221.001`) => chart_of_accounts.id */
    public array $accountIds = [];

    /** @var array{id:int,starts_on:string,ends_on:string,status:string,locked:bool}|null */
    public ?array $period = null;

    /**
     * Účetní období, do kterých převod zapisuje: rok agendy a roky po něm, do kterých
     * padají doklady agendy (`null` = rok zůstal v období agendy, viz {@see ChartJournalImporter}).
     *
     * @var array<int,array{id:int,starts_on:string,ends_on:string,status:string,locked:bool}|null>
     */
    public array $periods = [];

    /** @var array<string,int> id bankovního dokladu v Pohodě => bank_transactions.id */
    public array $bankByPohodaId = [];

    /** @var array<int,list<string>> bank_transactions.id => párovací symboly pohybu a jeho položek z Pohody */
    public array $bankSymbols = [];

    /** @var array<string,float> „typ|id“ dokladu => zbývá uhradit podle Pohody (Kč) */
    public array $remaining = [];

    public array $invoiceRevaluations = [];
    public ?PohodaInvoiceFxLinker $invoiceFxLinks = null;

    /** @var array<string,string> kód střediska z nově převedených řádků deníku => název */
    public array $costCenters = [];

    /**
     * Řádky deníku s analytickým členěním POHODY (zakázka `CisloZAK`, činnost `RefCin`), i u zápisů
     * z dřívějšího převodu ({@see ChartJournalImporter}): členění ({@see PohodaSplitDimension::SPLITS})
     * => kód => seznam [journal_entries.id, line_no].
     *
     * @var array<string,array<string,list<array{0:int,1:int}>>>
     */
    public array $splitLines = [];

    /**
     * Členění převedených faktur podle exportu ({@see InvoiceImporter}), i u dokladů z dřívějšího
     * převodu: členění => typ dokladu (`invoice`, `purchase_invoice`) => id => kód hlavičky a položek.
     *
     * @var array<string,array<string,array<int,array{header:string,items:list<string>}>>>
     */
    public array $splitDocuments = [];

    /**
     * Dorovnání novější zálohou: datum prvního zápisu zadaného v MyÚčtu. Od něj se účtuje
     * v MyÚčtu, záznamy POHODY s tímto nebo pozdějším datem převod nepřebírá (nevznikne dvojí zápis).
     */
    public ?string $ownJournalFrom = null;

    /** Řádky deníku, kterým převod hlavní činnost nastavil už při zápisu (firma 504 z dřívějšího převodu). */
    public int $nonprofitLines = 0;

    /** @var array<int,float> other_items.id => uhrazeno podle Pohody (Kč) bez úhrad v nepřevedených rocích */
    public array $otherItemPaid = [];

    /** @var array<string,int> id adresy v Pohodě => clients.id */
    public array $clientsByPohodaId = [];

    /** @var array<string,int> IČO => clients.id */
    public array $clientsByIco = [];

    /** @var array<string,array<string,int>> IČO => [klíč názvu karty adresáře => clients.id] */
    public array $clientsByIcoName = [];

    /** @var array<string,int> číslo dokladu => invoices.id */
    public array $issuedInvoices = [];

    /** @var list<int> */
    public array $foreignIssuedPaymentIds = [];

    public bool $verifyPaidIssuedCurrency = false;

    /** @var array<string,int> číslo ostatní pohledávky => invoices.id */
    public array $receivables = [];

    /** @var array<string,int> číslo dokladu => purchase_invoices.id */
    public array $purchaseInvoices = [];

    /** @var array<string,int> číslo ostatního závazku => purchase_invoices.id */
    public array $commitments = [];

    /** @var array<string,int> číslo interního dokladu (daňový doklad k přijaté platbě) => invoices.id */
    public array $internalSales = [];

    /** @var array<string,int> číslo interního dokladu (daňový doklad k uhrazené záloze) => purchase_invoices.id */
    public array $internalPurchases = [];

    /** @var array<string,int> číslo dokladu => cash_documents.id */
    public array $cashDocuments = [];

    /** @var array<string,int> id pokladního dokladu v POHODĚ => cash_documents.id */
    public array $cashByPohodaId = [];

    /** @var array<string,list<array{id:int,date:string,amount:float}>> číslo pohybu => bank_transactions (částka v Kč se znaménkem) */
    public array $bankTransactions = [];

    /**
     * Pohyby účtů v cizí měně ({@see CashBankImporter::importBank()}): částka v měně účtu,
     * v Kč a kurz. Podle nich {@see PohodaForeignBank} přepočte párování a doplní měnu do deníku.
     *
     * @var array<int,array{foreign:float,czk:float,rate:float,currency:string,account_id:?int}>
     */
    public array $foreignBankTx = [];

    /**
     * Počáteční stavy účtů v cizí měně pro otevírací zápis ({@see PohodaForeignBank::fillOpening()}).
     *
     * @var list<array{account_id:int,period_id:int,currency:string,foreign:float,rate:float}>
     */
    public array $foreignBankOpenings = [];

    /**
     * Převedené bankovní účty pro kontrolu konečného stavu proti deníku v rekonciliaci
     * ({@see PohodaReconciler}): účet POHODY => analytika 221, měna a výpisy v pořadí.
     * Účty se sdílenou analytikou tu nejsou (zůstatek analytiky je součtem účtů).
     *
     * @var array<string,array{account_id:int,analytic:string,currency:string,statement_ids:list<int>}>
     */
    public array $bankBalanceChecks = [];

    /**
     * Řádky deníku POHODY ze zdroje Banka po číslech dokladu ({@see PohodaBankJournal::row()}).
     * Podle nich {@see PohodaBankJournal} rozhoduje, kterým pohybům se stejným číslem zápis patří.
     *
     * @var array<string,list<array{date:string,source_id:string,net:float,candidates:list<float>}>>
     */
    public array $bankJournalRows = [];

    /**
     * Úhrady dokladů z `liquidations` - kterým bankovním nebo pokladním dokladem Pohody
     * byl doklad uhrazen. Páruje je {@see DocumentLinker::matchPayments()}.
     *
     * @var list<array{doc:string,id:int,number:string,agenda:string,source:string,source_id:string,date:?string,amount:float,liq:string,tax_document_ref?:string}>
     */
    public array $liquidations = [];

    /** @var array<int,array<string,int>> id vydané zálohy => id úhrady POHODY => id DDKP v MyÚčtu */
    public array $taxDocumentsByLiquidation = [];

    /**
     * DDKP čekající na vazbu platby zálohy ({@see DocumentLinker::matchPayments()}); co zůstane,
     * převod ohlásí.
     *
     * @var array<int,array{tax_document:string,advance:string,source:string}> id DDKP => čísla dokladů
     */
    public array $taxDocumentPaymentPending = [];

    /** @var array<string,true> id převedených dokladů minulého období („typ|id“) - nemají zápis v deníku roku */
    public array $previousPeriod = [];

    /**
     * Doklady minulého období, které POHODA nezaúčtovala (`accountingType = withoutAccounting`,
     * vydané zálohové a proforma faktury). V počátečních stavech nejsou, a proto se nevážou
     * na otevírací zápis ({@see DocumentLinker}).
     *
     * @var array<string,true> „typ|id“
     */
    public array $previousPeriodUnbooked = [];

    /** @var array<int,true> pokladní doklady bez zaúčtování k začátku období - jsou v počátečních stavech */
    public array $openingCash = [];

    /** @var array<string,string> číslo pokladního dokladu => účet pokladny z deníku (`211.001`) */
    public array $cashAccountsByNumber = [];

    /** @var list<int> klienti převedených vydaných faktur (přepočet statistik) */
    public array $statsClients = [];

    /**
     * Roky po roce agendy, které uživatel v průvodci nevybral: zápisy, pohyby, doklady
     * a úhrady s datem v nich se přeskočí. Opakovaný převod s vybraným rokem je doplní.
     *
     * @var array<int,true>
     */
    public array $skippedYears = [];

    /** @var array<int,true>|null */
    public ?array $selectedYears = null;

    /**
     * Převod skladu zvolený v průvodci: volba po skladech POHODY (kód skladu => `goods`,
     * `material` nebo `skip`) pro karty bez druhu zásoby. `null` = sklad se nepřevádí.
     *
     * @var array{warehouses:array<string,string>}|null
     */
    public ?array $stock = null;

    public ?int $runId = null;

    /**
     * Opravný převod vazeb: firma už je převedená a v MyÚčtu se mezitím účtuje. Převod
     * projde export, ale nic nového nezaloží (zápis, doklad, pohyb, partnera, kartu) - jen
     * u převzatých záznamů znovu dopočítá úhrady, zápočty, zálohy a kurzové rozdíly.
     * Novější doklady z POHODY by se jinak zdvojily s tím, co uživatel zadal v MyÚčtu.
     */
    public bool $relinkOnly = false;

    /**
     * Agenda vedená v POHODĚ jako daňová evidence ({@see PohodaTaxEvidenceImporter}): firma
     * zůstává v daňové evidenci, převod zapisuje doklady, banku a pokladnu bez zaúčtování
     * a úhrady jen tam, kde je nese navázaný pohyb.
     */
    public bool $taxEvidence = false;

    /**
     * Daňová evidence: převzít i pokladní doklady s DPH do období DPH, které je v MyÚčtu
     * podané ({@see CashBankImporter::importCash()}). Bez volby je převod přeskočí a vypíše;
     * s ní je potřeba dodatečné přiznání a následné kontrolní hlášení.
     */
    public bool $allowFiledVat = false;

    /** @var (callable(string,int,int):void)|null */
    public $progress = null;

    /**
     * Kalendář účetního roku firmy a období agendy v něm ({@see PohodaAgendaYear}). Bez
     * něj (kroky volané samostatně) kalendářní rok s rokem agendy ze složky exportu.
     */
    public FiscalCalendar $calendar;

    public ?PohodaAgendaYear $agendaYear = null;

    public function __construct(
        public readonly int $supplierId,
        public readonly int $userId,
        public readonly PohodaExport $export,
        public readonly PohodaVat $vat,
        public readonly bool $dryRun,
        public readonly ImportProtocol $protocol,
    ) {
        $this->calendar = FiscalCalendar::calendar();
    }

    public function useAgendaYear(PohodaAgendaYear $agendaYear): void
    {
        $this->agendaYear = $agendaYear;
        $this->calendar = $agendaYear->calendar;
    }

    /** Label účetního období firmy, do kterého agenda patří (u kalendářní firmy rok agendy). */
    public function year(): int
    {
        return $this->agendaYear?->label ?? $this->export->year;
    }

    /** Label předchozího období firmy; jeho agenda mohla přinést i doklady tohoto období. */
    public function previousYear(): int
    {
        return $this->calendar->before($this->year());
    }

    /** První den období agendy. */
    public function periodStart(): string
    {
        return (string) ($this->period['starts_on'] ?? $this->calendar->periodStart($this->year()));
    }

    /** Poslední den období agendy. */
    public function periodEnd(): string
    {
        return (string) ($this->period['ends_on'] ?? $this->calendar->periodEnd($this->year()));
    }

    /** Datum padá do období po období agendy, které se nepřevádí ({@see $skippedYears}). */
    public function skipsDate(?string $date): bool
    {
        if ($date === null || preg_match('/^\d{4}-\d{2}-\d{2}/', $date) !== 1) {
            return false;
        }
        if ($this->ownJournalFrom !== null && substr($date, 0, 10) >= $this->ownJournalFrom) {
            return true;
        }
        if ($this->skippedYears === [] && $this->selectedYears === null) {
            return false;
        }
        $year = $this->calendar->fiscalYearOfDate(substr($date, 0, 10));
        return FiscalPeriodKey::compare($year, $this->year()) > 0 && (isset($this->skippedYears[$year]) || ($this->selectedYears !== null && !isset($this->selectedYears[$year])));
    }

    /** @return list<int> */
    public function skippedYearList(): array
    {
        $years = array_keys($this->skippedYears);
        sort($years);
        return $years;
    }

    /** @return list<int> id všech období, do kterých převod zapisuje */
    public function periodIds(): array
    {
        $ids = [];
        foreach ($this->periods as $p) {
            if ($p !== null) {
                $ids[] = (int) $p['id'];
            }
        }
        if ($ids === [] && $this->period !== null) {
            $ids[] = (int) $this->period['id'];
        }
        return array_values(array_unique($ids));
    }

    /** Poslední den posledního období, do kterého převod zapisuje. */
    public function lastPeriodEnd(): ?string
    {
        $end = $this->period['ends_on'] ?? null;
        foreach ($this->periods as $p) {
            if ($p !== null && ($end === null || $p['ends_on'] > $end)) {
                $end = $p['ends_on'];
            }
        }
        return $end;
    }

    public function report(string $step, int $done, int $total): void
    {
        if ($this->progress !== null) {
            ($this->progress)($step, $done, $total);
        }
    }

    /** Opravný převod nový záznam nezakládá; započítá ho v protokolu kroku jako vynechaný. */
    public function skipsNew(string $step): bool
    {
        if (!$this->relinkOnly) {
            return false;
        }
        $this->protocol->count($step, 'relink_skipped');
        return true;
    }

    public function userOrNull(): ?int
    {
        return $this->userId > 0 ? $this->userId : null;
    }
}
