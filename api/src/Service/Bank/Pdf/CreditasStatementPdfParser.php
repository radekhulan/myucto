<?php

declare(strict_types=1);

namespace MyInvoice\Service\Bank\Pdf;

use Psr\Log\LoggerInterface;

/**
 * Parser PDF výpisu od Banky CREDITAS — běžný i spořicí účet, CZ i EN jazyk
 * (Creditas neposkytuje GPC/ABO export, jen PDF a interní API). Text extrahuje
 * registry (Smalot\PdfParser), tahle třída ho jen rozparsuje — deterministicky,
 * žádné AI (finanční data).
 *
 * Layout (ověřeno na reálných výpisech): hlavička výpisu s labely „Číslo účtu:",
 * „Období výpisu:", „Počáteční/Konečný zůstatek:", „Připsáno:/Odepsáno:", pak tabulka
 * transakcí, kde každý řádek zabírá VÍC fyzických textových řádků (banka/karta,
 * VS/KS/SS, volný text, částka) oddělených prázdnou "buňkou" (` `). Sloupce se v PDF
 * textovém streamu občas slepí tabulátorem, občas jen mezerou (nekonzistentní podle
 * délky obsahu) — parsování proto NEspoléhá na pozici v řádku, ale na tokeny hledané
 * kdekoli ve slice (VS:/KS:/SS:, číslo účtu/kód banky, maskovaná karta, částka).
 *
 * Self-check: součet transakcí musí sedět na `curr_balance - prev_balance` z hlavičky
 * (na haléř přesně — jde o nativní PDF text, ne OCR) — jinak parse() vyhodí, ať se
 * špatně přečtená finanční data nikdy neuloží.
 */
final class CreditasStatementPdfParser implements BankStatementPdfParserInterface
{
    /** Opakované záhlaví tabulky a patička stránky nového vzhledu. */
    private const CURRENT_SKIP_LINES = [
        '/^(?:Datum zaúčtování|Datum valuty|Transakce|Reference|Název protiúčtu|Protiúčet|Identifikace protistrany|Detail transakce|Částka původní)$/u',
        '/^Identifikace transakce\h+Částka transakce$/u',
        '/^Banka CREDITAS a\.s\.,/u',
        '/^OR:\h/u',
        '/^Volejte zdarma/u',
        '/^CSTM-ACC-/u',
    ];

    private const SKIP_LINE_PATTERNS = [
        '/^VÝPIS Z BĚŽNÉHO ÚČTU$/u',
        '/^CURRENT ACCOUNT STATEMENT$/u',
        '/^VÝPIS ZE SPOŘICÍHO ÚČTU$/u',
        '/^SAVINGS ACCOUNT STATEMENT$/u',
        '/^Zaúčtování$/u',
        '/^Provedení$/u',
        '/^realizationed$/u',
        '/^Typ transakce$/u',
        '/^Transaction type$/u',
        '/^Číslo transakce$/u',
        '/^Transaction code$/u',
        '/^Číslo účtu \/ karty$/u',
        '/^Account number \/ Payment$/u',
        '/^Card Number$/u',
        '/^Název$/u',
        '/^Account Type Name$/u',
        '/^Detaily$/u',
        '/^Details$/u',
        '/^Částka v [A-Z]{3}$/u',
        '/^Amount on$/u',
        // Patička "Banka CREDITAS a.s., Sokolovská…" — POZOR: "Banka CREDITAS" samotné
        // (bez "a.s.,") je i legitimní protistrana u interních transakcí (např. "Převod
        // úroků" — bance se připisuje/odečítá úrok, counterparty_name = "Banka CREDITAS").
        // Kotvit na celý začátek patičky, ne jen prefix, ať se taková transakce nesmaže.
        '/^Banka CREDITAS a\.s\.,/u',
        '/^OR:\s/u',
        '/^Volejte zdarma/u',
        '/^Informace k pojištění/u',
        '/^Podrobnější přehled/u',
        '/územních samosprávných/u',
        '/garancnisystem\.cz/u',
    ];

    public function __construct(private readonly LoggerInterface $logger) {}

    public function key(): string
    {
        return 'creditas';
    }

    /** Nadpis výpisu — 4 varianty: CZ/EN × běžný/spořicí účet (layout je jinak identický). */
    private const TITLES = [
        'VÝPIS Z BĚŽNÉHO ÚČTU',
        'CURRENT ACCOUNT STATEMENT',
        'VÝPIS ZE SPOŘICÍHO ÚČTU',
        'SAVINGS ACCOUNT STATEMENT',
    ];

    /** Nadpis výpisu z nového bankovnictví (od prosince 2026), společný běžnému i spořicímu účtu. */
    private const CURRENT_TITLE = 'VÝPIS Z ÚČTU';

    private static function isCurrentLayout(string $text): bool
    {
        // Nadpis je obecný, ostatní banky ho mají také, a „Banka CREDITAS" může být
        // protistrana. Rozhoduje BIC vlastního účtu a patička banky.
        return preg_match('/^' . self::CURRENT_TITLE . '\h*$/mu', $text) === 1
            && str_contains($text, 'CTASCZ22') && str_contains($text, 'Banka CREDITAS a.s.,')
            && str_contains($text, 'Datum zaúčtování');
    }

    public function supports(string $text): bool
    {
        if (self::isCurrentLayout($text)) {
            return true;
        }
        // Creditas umí vygenerovat výpis i anglicky (uživatel má EN jako preferovaný
        // jazyk internetbankingu) — nadpis i labely hlavičky se pak přeloží, patička
        // (Banka CREDITAS a.s. / IČO / creditas.cz) zůstává vždy česky. Spořicí účet
        // (SU) má jiný nadpis než běžný účet (BU), ale jinak identický layout.
        foreach (self::TITLES as $title) {
            if (str_contains($text, $title)) {
                return str_contains($text, 'Banka CREDITAS') || str_contains($text, 'creditas.cz') || str_contains($text, 'CTASCZ22');
            }
        }
        return false;
    }

    public function parse(string $pdfBytes, string $text): array
    {
        $header = $this->parseHeaderFromText($text);
        $transactions = $this->parseTransactionsFromText($text);
        // Prázdný měsíc je legitimní stav (Creditas tiskne "Během období výpisu
        // nebyly zpracovány žádné transakce.", zůstatky se nemění) — self-check níže
        // to ověří (0 == curr-prev), takže žádnou transakci NENÍ potřeba zvlášť odmítat.

        // Self-check: součet transakcí musí souhlasit s pohybem zůstatku na haléř přesně
        // (nativní PDF text, ne OCR — žádná tolerance na "skoro sedí").
        $sum = 0.0;
        foreach ($transactions as $tx) $sum += (float) $tx['amount'];
        $expected = round($header['curr_balance'] - $header['prev_balance'], 2);
        if (abs(round($sum, 2) - $expected) > 0.01) {
            throw new \RuntimeException(sprintf(
                'Creditas PDF: součet transakcí (%.2f) nesedí na změnu zůstatku dle hlavičky (%.2f). Parsování zamítnuto.',
                $sum,
                $expected,
            ));
        }

        $currency = $header['currency'] ?? 'CZK';
        foreach ($transactions as &$tx) {
            $tx['currency'] = $currency;
        }
        unset($tx);
        unset($header['currency']);

        return ['header' => $header, 'transactions' => $transactions];
    }

    /**
     * @return array{account_number:string, statement_date:string, statement_number:string,
     *   prev_balance:float, curr_balance:float, debit_total:float, credit_total:float, currency:?string}
     */
    public function parseHeaderFromText(string $text): array
    {
        $money = '(-?\d[\d \x{00A0}]*+,\d{2})';

        // Labely hlavičky umí Creditas vygenerovat i anglicky (viz supports()) — každé
        // pole zkusí obě varianty.
        if (!preg_match('/(?:Číslo účtu|Account number):\s*([\d\-]+)\/(\d{3,4})/u', $text, $m)) {
            throw new \RuntimeException('Creditas PDF: chybí "Číslo účtu:" v hlavičce.');
        }
        $accountNumber = $m[1];

        if (!preg_match('/(?:Období výpisu|Statement period):\s*\d{1,2}\.\h?\d{1,2}\.\h?\d{4}\s*-\s*(\d{1,2}\.\h?\d{1,2}\.\h?\d{4})/u', $text, $m)) {
            throw new \RuntimeException('Creditas PDF: chybí "Období výpisu:" v hlavičce.');
        }
        $statementDate = $this->parseDateCz($m[1]) ?? date('Y-m-d');

        $statementNumber = preg_match('/(?:Číslo výpisu|Statement number):\s*(\d+)/u', $text, $m) ? $m[1] : '';
        $currency = preg_match('/(?:Měna|Currency):\s*([A-Z]{3})/u', $text, $m) ? $m[1] : null;

        if (!preg_match('/(?:Počáteční zůstatek|Starting balance):\s*+' . $money . '/u', $text, $m)) {
            throw new \RuntimeException('Creditas PDF: chybí "Počáteční zůstatek:" v hlavičce.');
        }
        $prevBalance = $this->num($m[1]);

        if (!preg_match('/(?:Konečný zůstatek|Final Balance):\s*+' . $money . '/u', $text, $m)) {
            throw new \RuntimeException('Creditas PDF: chybí "Konečný zůstatek:" v hlavičce.');
        }
        $currBalance = $this->num($m[1]);

        $creditTotal = preg_match('/(?:Připsáno|Attributed):\s*+' . $money . '/u', $text, $m) ? $this->num($m[1]) : 0.0;
        // Na PDF je "Odepsáno:"/"Written of:" tištěno se záporným znaménkem, ale
        // bank_statements.debit_total je (stejně jako u GpcParser) kladná magnituda —
        // UI šablona si znaménko doplňuje sama. (Anglický label "Written of:" je
        // doslovný překlep z Creditas PDF generátoru, ne naše chyba.)
        $debitTotal = preg_match('/(?:Odepsáno|Written of):\s*+' . $money . '/u', $text, $m) ? abs($this->num($m[1])) : 0.0;

        return [
            'account_number'   => $accountNumber,
            'statement_date'   => $statementDate,
            'statement_number' => $statementNumber,
            'prev_balance'     => $prevBalance,
            'curr_balance'     => $currBalance,
            'debit_total'      => $debitTotal,
            'credit_total'     => $creditTotal,
            'currency'         => $currency,
        ];
    }

    /**
     * Testovací seam — vytěží transakce z prostého textu (bez PDF bytes / self-checku).
     *
     * @return list<array<string,mixed>>
     */
    public function parseTransactionsFromText(string $text): array
    {
        if (self::isCurrentLayout($text)) {
            return $this->parseCurrentLayout($text);
        }
        $lines = preg_split('/\r\n|\n|\r/', $text) ?: [];

        // Zpracovávat začneme až ZA prvním sloupcovým záhlavím tabulky ("Částka v CZK")
        // — vynechá adresní blok příjemce a info-box hlavičky, které předchází samotné
        // tabulce transakcí (ty parsuje parseHeaderFromText přes vlastní kotvící regexy).
        $startIdx = 0;
        foreach ($lines as $i => $ln) {
            if (preg_match('/^Částka v [A-Z]{3}$/u', trim($ln))) { $startIdx = $i + 1; break; }
        }
        $lines = array_slice($lines, $startIdx);

        // Rozsekat na "slice" = řádky jedné transakce, oddělené prázdnou buňkou (" "/"").
        // Header/footer šum (opakovaná záhlaví na dalších stránkách, patička banky)
        // je potřeba přeskočit i UVNITŘ tabulky — filtrujeme řádek po řádku.
        $slices = [];
        $current = [];
        foreach ($lines as $raw) {
            $t = trim((string) preg_replace('/\x{00A0}/u', ' ', $raw));
            if ($t === '') {
                if ($current !== []) { $slices[] = $current; $current = []; }
                continue;
            }
            if ($this->isSkipLine($t)) continue;
            $current[] = $t;
        }
        if ($current !== []) $slices[] = $current;

        $rows = [];
        foreach ($slices as $slice) {
            $row = $this->parseSlice($slice);
            if ($row !== null) $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Nové bankovnictví: buňky jsou na samostatných řádcích a pohyby dělí prázdný řádek.
     *
     *   datum zaúčtování [typ] / datum valuty (jen liší-li se) / typ / reference /
     *   název protiúčtu / protiúčet / detail a symboly / [identifikace TAB] částka / původní částka
     *
     * @return list<array<string,mixed>>
     */
    private function parseCurrentLayout(string $text): array
    {
        $date = '\d{1,2}\.\h?\d{1,2}\.\h?\d{4}';
        $money = '-?\d{1,3}(?:\h\d{3})*,\d{2}\h[A-Z]{3}';
        $currency = preg_match('/Měna:\s*([A-Z]{3})/u', $text, $m) === 1 ? $m[1] : 'CZK';
        $start = mb_strpos($text, 'Částka původní');
        if ($start === false) {
            return [];
        }
        $slices = [[]];
        foreach (preg_split('/\r\n|\n|\r/', mb_substr($text, $start)) ?: [] as $raw) {
            $line = trim(str_replace("\u{00A0}", ' ', $raw), " \r\n");
            if ($line === '') {
                $slices[] = [];
                continue;
            }
            foreach (self::CURRENT_SKIP_LINES as $pattern) {
                if (preg_match($pattern, $line) === 1) continue 2;
            }
            $slices[array_key_last($slices)][] = $line;
        }
        // Pohyb rozdělený koncem stránky pokračuje úsekem, který nezačíná datem.
        $blocks = [];
        foreach (array_filter($slices) as $slice) {
            $last = array_key_last($blocks);
            if (preg_match("/^{$date}(?:\h|$)/u", $slice[0]) === 1) {
                $blocks[] = $slice;
            } elseif ($last !== null && preg_grep("/(?:^|\t){$money}$/u", $blocks[$last]) === []) {
                array_push($blocks[$last], ...$slice);
            }
        }

        $rows = [];
        foreach ($blocks as $block) {
            preg_match("/^({$date})\h*(.*)$/u", array_shift($block), $m);
            $postedAt = $this->parseDateCz($m[1]);
            $type = trim($m[2]) === '' ? [] : [trim($m[2])];
            if ($type === [] && preg_match("/^{$date}$/u", $block[0] ?? '') === 1) {
                array_shift($block); // datum valuty
            }
            while ($block !== [] && preg_match('/^(?:\d{6,}|\d{3}[A-Z0-9]{8,})$/D', $block[0]) !== 1
                && preg_match("/(?:^|\t){$money}$/u", $block[0]) !== 1) {
                $type[] = array_shift($block);
            }
            $reference = preg_match('/^[A-Z0-9]+$/D', $block[0] ?? '') === 1 ? array_shift($block) : null;

            $amounts = [];
            $symbols = ['VS' => null, 'KS' => null, 'SS' => null];
            $account = $bank = $card = null;
            $texts = [];
            $details = [];
            // Symbol může stát i za protiúčtem na témže řádku.
            $cells = array_merge(...array_map(static fn (string $line): array =>
                preg_split('/\h+(?=(?:VS|KS|SS):)/u', $line) ?: [$line], $block ?: ['']));
            foreach ($cells as $line) {
                if (preg_match("/^(?:(.*)\t)?({$money})$/u", $line, $am) === 1) {
                    $amounts[] = [$this->num(mb_substr($am[2], 0, -4)), mb_substr($am[2], -3)];
                    $line = trim($am[1]);
                }
                $line = trim(str_replace("\t", ' ', $line));
                if ($line === '') continue;
                if (preg_match('/^(VS|KS|SS):\h*(\S*)$/u', $line, $sm) === 1) {
                    $symbols[$sm[1]] = ltrim($sm[2], '0') ?: null;
                } elseif (preg_match('/^(\d{6})\*+(\d{4})$/D', $line, $cm) === 1) {
                    $card = $cm[2];
                } elseif ($account === null && preg_match('#^((?:\d{1,6}-)?\d{2,10})/(\d{4})(?:\h+(.+))?$#Du', $line, $acm) === 1) {
                    [$account, $bank] = [$acm[1], $acm[2]];
                    if (isset($acm[3])) $texts[] = $acm[3]; // inkaso: jméno za číslem účtu
                } elseif (preg_match('/^(?:PM\d{6,}|\d{6,16})$/D', $line) === 1 && $line !== '' && $account === null && $texts === []) {
                    continue; // vlastní účet u úroku
                } elseif (preg_match('/^PM\d{6,}$/D', $line) === 1) {
                    continue; // identifikace převodu
                } elseif ($account === null) {
                    $texts[] = $line;
                } else {
                    $details[] = $line;
                }
            }
            if ($postedAt === null || $amounts === []) {
                $this->logger->warning('Creditas PDF parser: transakce bez rozpoznané částky, přeskočeno');
                continue;
            }
            // Poslední částka v jiné měně je původní částka nákupu, před ní stojí částka na účtu.
            $original = count($amounts) > 1 && $amounts[array_key_last($amounts)][1] !== $currency ? array_pop($amounts) : null;
            $amount = $amounts[array_key_last($amounts)][0];
            // U karty protiúčet chybí: první řádek je obchodník, zbytek detail.
            if ($account === null && $texts !== []) {
                $details = array_slice($texts, 1);
                $texts = [$texts[0]];
            }
            $typeText = implode(' ', $type);
            $name = $texts === [] ? null : mb_substr(implode(' ', $texts), 0, 190);
            // Typ je popisem jen tehdy, když něco říká (úrok, převod); „domácí platba" ne.
            $description = $details !== [] ? implode(' ', $details) : (str_contains($typeText, 'platba') ? '' : $typeText);
            $rows[] = [
                'posted_at'            => $postedAt,
                'amount'               => round($amount, 2),
                'variable_symbol'      => $symbols['VS'],
                'constant_symbol'      => $symbols['KS'],
                'specific_symbol'      => $symbols['SS'],
                'counterparty_account' => $account,
                'counterparty_bank'    => $bank,
                'counterparty_name'    => $name,
                'description'          => $description === '' ? null : mb_substr($description, 0, 255),
                'bank_ref'             => $reference,
            ] + ($card === null ? [] : ['card_last4' => $card])
              + ($original === null ? [] : ['original_amount' => $original[0], 'original_currency' => $original[1]]);
        }

        return $rows;
    }

    private function isSkipLine(string $line): bool
    {
        foreach (self::SKIP_LINE_PATTERNS as $pat) {
            if (preg_match($pat, $line)) return true;
        }
        return false;
    }

    /**
     * @param list<string> $slice
     */
    private function parseSlice(array $slice): ?array
    {
        $idx = 0;
        $n = count($slice);

        // 1) Datum(y) + typ transakce.
        //    Shoda A (1 datum): "D.M.YYYY <typ>" na jednom řádku.
        //    Shoda B (2 data):  "D.M.YYYY" / "D.M.YYYY" / "<typ>" na 3 řádcích
        //                       (zaúčtování je vždy PRVNÍ datum — provedení druhé).
        if ($idx >= $n || !preg_match('/^(\d{1,2}\.\d{1,2}\.\d{4})\s*(.*)$/u', $slice[$idx], $m)) {
            return null; // slice bez data na začátku není transakční řádek
        }
        $postingDateRaw = $m[1];
        $idx++;
        if (trim($m[2]) === '') {
            // Datum bylo samotné → další řádek je druhé (provedení) datum, pak typ.
            if ($idx < $n && preg_match('/^\d{1,2}\.\d{1,2}\.\d{4}$/u', $slice[$idx])) {
                $idx++; // provedení — neukládáme, tabulka nemá pro to sloupec
            }
            $idx++; // typ transakce (nepoužíváme — směr je ze znaménka částky)
        }
        $postingDate = $this->parseDateCz($postingDateRaw);
        if ($postingDate === null) return null;

        // 2) Číslo transakce (bankovní reference) — čistě číselný řádek.
        $bankRef = null;
        if ($idx < $n && preg_match('/^\d{6,}$/', $slice[$idx])) {
            $bankRef = $slice[$idx];
            $idx++;
        }

        // 3) Zbylé řádky (detaily) — hledáme částku (kdekoli, i slepenou na konci
        //    řádku s jiným obsahem), VS/KS/SS tokeny, číslo účtu/karty, volný text.
        $amount = null;
        $account = null;
        $bankCode = null;
        $vs = null; $ks = null; $ss = null;
        $cardLast4 = null;
        $texts = [];

        for (; $idx < $n; $idx++) {
            $line = $slice[$idx];

            // Částka může být na vlastním řádku, nebo slepená na konci řádku s jiným
            // obsahem (hranice sloupce = tab NEBO mezera dle PDF layoutu) — vždy jde
            // o POSLEDNÍ takový výskyt. ⚠️ Uvnitř samotné částky (oddělovač tisíců) smí
            // být JEN mezera, NIKDY tab — tab je vždy hranice mezi sloupci, ne oddělovač
            // tisíců. Bug nalezen na reálném výpisu: `[\t ]?` jako oddělovač tisíců
            // spolklo hranici sloupce a slilo referenční číslo vkladu (u interní
            // transakce "Banka CREDITAS\t...vkladu <ref>\t<částka>") s částkou do
            // jednoho obřího čísla — viz regresní test.
            if (preg_match('/^(.*?)[\t ]*(-?\d{1,3}(?: ?\d{3})*,\d{2})$/u', $line, $am)) {
                $amount = $this->num($am[2]);
                $line = trim($am[1]);
                if ($line === '') continue;
            }

            // Rozsekat zbytek na buňky přes tabulátor (sloupce se v PDF textu slepují tabem).
            foreach (preg_split('/\t/', $line) as $cell) {
                $cell = trim($cell);
                if ($cell === '') continue;

                // Maskovaná platební karta, volitelně + obchodník na stejné buňce.
                if (preg_match('/^(\d{6}\*{6}\d{4})\s*(.*)$/u', $cell, $cm)) {
                    $cardLast4 = substr($cm[1], -4);
                    if (trim($cm[2]) !== '') $texts[] = trim($cm[2]);
                    continue;
                }
                // Číslo účtu/kód banky, volitelně + zbytek (VS glued) na stejné buňce.
                if (preg_match('/^([\dA-Za-z][\dA-Za-z\-]{2,})\/(\d{3,4})\s*(.*)$/u', $cell, $acm)) {
                    $account = $acm[1];
                    $bankCode = $acm[2];
                    $cell = trim($acm[3]);
                    if ($cell === '') continue;
                }
                // VS:/KS:/SS: tokeny — může jich být víc v jedné buňce (mezerou oddělené).
                if (preg_match_all('/\b(VS|KS|SS):(\S*)/u', $cell, $tm, PREG_SET_ORDER)) {
                    foreach ($tm as $t) {
                        $val = ltrim(trim($t[2]), '0') ?: null;
                        if ($t[1] === 'VS') $vs = $val;
                        elseif ($t[1] === 'KS') $ks = $val;
                        else $ss = $val;
                    }
                    $cell = trim((string) preg_replace('/\b(VS|KS|SS):(\S*)/u', '', $cell));
                    if ($cell === '') continue;
                }
                if ($cell !== '') $texts[] = $cell;
            }
        }

        if ($amount === null) {
            $this->logger->warning('Creditas PDF parser: transakce bez rozpoznané částky, přeskočeno', ['slice' => $slice]);
            return null;
        }

        $counterpartyName = $texts[0] ?? null;
        $description = count($texts) > 1 ? mb_substr(implode(' | ', array_slice($texts, 1)), 0, 255) : null;

        $row = [
            'posted_at'            => $postingDate,
            'amount'               => round($amount, 2),
            'variable_symbol'      => $vs,
            'constant_symbol'      => $ks,
            'specific_symbol'      => $ss,
            'counterparty_account' => $account,
            'counterparty_bank'    => $bankCode,
            'counterparty_name'    => $counterpartyName !== null ? mb_substr($counterpartyName, 0, 190) : null,
            'description'          => $description,
            'bank_ref'             => $bankRef,
        ];
        // Klíč jen u karetního pohybu — ostatní řádky zůstávají tvarem beze změny.
        if ($cardLast4 !== null) {
            $row['card_last4'] = $cardLast4;
        }
        return $row;
    }

    /** "1 155,94" / "-2 107 708,37" → float (mezery/NBSP jako oddělovač tisíců, čárka desetinná). */
    private function num(string $s): float
    {
        $s = str_replace(["\u{00A0}", ' '], '', $s);
        $s = str_replace(',', '.', $s);
        return (float) $s;
    }

    /** "1.9.2025" → "2025-09-01", nebo null když formát nesedí. */
    private function parseDateCz(string $d): ?string
    {
        if (!preg_match('/^(\d{1,2})\.\h?(\d{1,2})\.\h?(\d{4})$/u', $d, $m)) return null;
        $day = (int) $m[1]; $month = (int) $m[2]; $year = (int) $m[3];
        if ($month < 1 || $month > 12 || $day < 1 || $day > 31) return null;
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
