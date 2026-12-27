<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\Nonprofit\J6AuthoritativeCalculator;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxDecisionFields;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxDecisionSchema;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxRules;
use PDO;

/**
 * Ověření šablony rozhodnutí skupiny před skupinovým zápisem (#402 bod 6): šablona se pro každý řádek dávky převede na
 * rozhodnutí řádku a projde pravidly výpočtu ({@see J6AuthoritativeCalculator::classifyRow()}) s postavením konceptu
 * a doložením druhů činnosti z konceptu, stejně jako v náhledu. Vazby mezi řádky (překryv financování, strážce volby
 * daru, roční test činnosti) ověří až náhled.
 *
 * Šablona nenese pole, která se liší řádek od řádku: uznatelnou část určí volba `full` (celá částka řádku) nebo `none`
 * (nula). Titul, kterému schéma nabídne pole na řádek ({@see PER_ROW_FACTS}), vyžaduje volbu, co řádky skupiny jsou
 * ({@see INTEREST}): hrubý úrok, nebo sražená daň; částky pak doplní služba podle řádku. Bez volby (čistý úrok v jedné
 * částce) se šablona odmítne celá (`nonprofit_tax_group_template_per_row`). Rozhodují pole schématu pro titul a postavení ({@see NonprofitTaxDecisionSchema}),
 * ne seznam účtů. Ověřené rozhodnutí vrací služba po řádcích; klient zapíše právě je.
 */
final readonly class J6GroupTemplateCheck
{
    /** Nejvýše tolik řádků ověří jedno volání (= dávka PATCH rozhodnutí). */
    public const int MAX_ROWS = 500;

    /** Nejvýše tolik chyb pravidel vrátí jedno volání. */
    public const int MAX_ERRORS = 20;

    /**
     * Skutková zjištění, jejichž hodnota patří jednomu řádku: hrubý úrok a sražená daň. Odkaz na přijetí a výsledek jeho
     * testu (`receipt`, `receipt.regime`) čtou jen zúčtování fondu a úbytek fondu, které se rozhodují po řádku podle klíče
     * skupiny ({@see J6SourceGroupKey::ROW_ONLY_BRANCHES}).
     */
    public const array PER_ROW_FACTS = ['gross_interest_cents', 'withholding_cents'];

    /**
     * Úrok a daň na samostatných řádcích: `gross` = hrubý úrok (sražená daň 0), `withheld` = sražená daň (hrubý úrok 0).
     * Volí uživatel pro vybrané řádky. Ze znaménka řádku volbu odvodit nejde: záporný řádek může být daň i storno úroku.
     */
    public const array INTEREST = ['gross', 'withheld'];

    /** Volby uznatelné části nákladu: celá částka řádku, nebo nula. */
    public const array DEDUCTIBLE = ['full', 'none'];

    /**
     * @param int $scanChunks kolik chunků snímku smí dávka zasáhnout (dávka ze stránky seznamu skupiny jich zasáhne nejvýš
     *        rozpočet průchodu skupin, {@see J6SourceGroupScan::SCAN_CHUNKS})
     */
    public function __construct(
        private Connection $db,
        private J6SourceFilterScan $scan,
        private J6DraftSourceStaleness $staleness,
        private int $scanChunks = J6SourceGroupScan::SCAN_CHUNKS,
    ) {
        if ($scanChunks < 1) throw new \InvalidArgumentException('Scan budget must be positive.');
    }

    /**
     * @param array<string,mixed> $draft koncept (J6AssessmentDraftQueryService::get) téže revize jako $context
     * @param callable(int):array{rows:list<array<string,mixed>>, findings:list<array<string,mixed>>, next_cursor:?int} $chunk
     *        ověřené čtení stránky snímku za pořadím chunku ({@see J6AssessmentDraftQueryService::sourceChunks()})
     * @param array{branch:string, account_id:int, activity:?string, activity_kind_id:?int, tax_regime:?string} $key skupina
     * @param array<string,mixed> $template rozhodnutí bez uznatelné části
     * @param list<string> $sourceIds řádky skupiny, nerozhodnuté a bez výjimky
     * @return array{checked:int, refused:int, errors:list<array{source_id:string, code:string, field:?string, message:string}>,
     *     decisions:list<array{source_id:string, payload:array<string,mixed>}>, opposite_sign:list<string>,
     *     totals:array{amount_cents:int, deductible_cents:?int}} `opposite_sign` = přijaté řádky se znaménkem opačným k volbě
     *     `$interest` (záporný úrok, kladná daň): storno, nebo řádek druhé volby; `totals` = součet přijatých řádků se znaménkem
     *     a u nákladu jejich uznatelná část (null u výnosu)
     */
    public function check(J6DraftContext $context, array $draft, callable $chunk, array $key, array $template, ?string $deductible, array $sourceIds,
        ?string $interest = null): array
    {
        if (in_array($key['branch'], J6SourceGroupKey::ROW_ONLY_BRANCHES, true)) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_group_template_per_row', 'Řádky této skupiny se rozhodují jednotlivě.', 422);
        }
        if (array_key_exists('deductible_cents', $template)) throw new \InvalidArgumentException('Template must not carry a deductible amount.');
        $expense = str_starts_with($key['branch'], 'expense');
        if ($expense ? !in_array($deductible, self::DEDUCTIBLE, true) : $deductible !== null) {
            throw new \InvalidArgumentException('Deductible choice does not match the group.');
        }
        if ($interest !== null && !in_array($interest, self::INTEREST, true)) throw new \InvalidArgumentException('Interest choice is invalid.');
        $lines = self::lines($sourceIds);
        $template = NonprofitTaxDecisionFields::normalize($template);
        // Postavení konceptu ověřilo jeho založení (J6AssessmentDraftService::capture), jako u náhledu se tu jen čte.
        $posture = J6DraftRestorePlanner::posture(is_array($draft['header'] ?? null) ? $draft['header'] : []);
        self::assertPerRowFields($expense ? 'expense' : $key['branch'], $template, $posture, $interest);

        $rows = $this->rows($context, $draft, $chunk, $lines, $key);
        // Doložení druhu činnosti z konceptu jako v náhledu (J6WorkingStore::activity); všechny řádky skupiny mají týž druh.
        // Nedoložený druh (null) odmítnou pravidla výpočtu stejnou chybou řádku jako náhled (pole `activity_kind_id`).
        // Řádek bez druhu činnosti má zjištění podkladu, do dávky se nedostane (výjimka skupiny).
        $declared = $this->activity($context, (string) ($key['activity_kind_id'] ?? ''));
        $activity = static fn (string $kind): ?array => $declared;

        $refused = $amount = $allowed = 0;
        $errors = $decisions = $opposite = [];
        foreach ($sourceIds as $sourceId) {
            $row = $rows[$sourceId];
            $payload = $template;
            // Uznatelná část: celá částka řádku se znaménkem řádku (jako zdrojová částka ve výpočtu), nebo nula.
            if ($expense) $payload['deductible_cents'] = $deductible === 'full' ? $row['amount_cents'] : 0;
            // Úrok nebo daň celou částkou řádku: storno úroku má hrubý úrok záporný, storno daně zápornou sraženou daň.
            if ($interest !== null) {
                $payload['facts']['gross_interest_cents'] = $interest === 'gross' ? $row['amount_cents'] : 0;
                $payload['facts']['withholding_cents'] = $interest === 'withheld' ? -$row['amount_cents'] : 0;
            }
            try {
                J6AuthoritativeCalculator::classifyRow($row, $payload, $posture['profile'], $posture['manual'], $posture['asserted'], $activity);
                $decisions[] = ['source_id' => $sourceId, 'payload' => $payload];
                $amount += $row['amount_cents'];
                $allowed += $payload['deductible_cents'] ?? 0;
                if ($interest !== null && ($interest === 'gross' ? $row['amount_cents'] < 0 : $row['amount_cents'] > 0)) $opposite[] = $sourceId;
            } catch (NonprofitTaxAssessmentException $error) {
                $refused++;
                if (count($errors) < self::MAX_ERRORS) $errors[] = ['source_id' => $sourceId, 'code' => $error->errorCode,
                    'field' => $error->field, 'message' => $error->getMessage()];
            }
        }
        return ['checked' => count($sourceIds), 'refused' => $refused, 'errors' => $errors, 'decisions' => $decisions,
            'opposite_sign' => $opposite, 'totals' => ['amount_cents' => $amount, 'deductible_cents' => $expense ? $allowed : null]];
    }

    /**
     * Šablona, které schéma pro titul a postavení nabídne pole na řádek (bez podmínky nebo s podmínkou splněnou hodnotami
     * šablony), jde skupinově zapsat jen s volbou `$interest`; samotné hodnoty šablona nenese nikdy. Volba u šablony bez
     * pole na řádek je chyba požadavku. Titul mimo schéma odmítnou pravidla u každého řádku.
     *
     * @param array{profile:string, manual:bool, asserted:string} $posture
     */
    private static function assertPerRowFields(string $kind, array $template, array $posture, ?string $interest): void
    {
        $schema = NonprofitTaxDecisionSchema::forPosture($posture['profile'], $posture['manual'], $posture['asserted'])[$kind] ?? null;
        $title = $template['title'] ?? null;
        $fields = is_array($schema) && is_string($title) ? ((array) $schema['title_fields'])[$title] ?? null : null;
        $facts = is_array($template['facts'] ?? null) ? $template['facts'] : [];
        $offered = false;
        foreach ($fields['facts'] ?? [] as $fact) {
            if (!in_array($fact['key'], self::PER_ROW_FACTS, true)) continue;
            // Údaj na řádek nepatří do šablony ani mimo podmínku: zapsal by se do všech řádků skupiny a pravidla by ho četla,
            // jakmile by se podmínka u jednoho řádku splnila.
            $asked = self::offered($fact, $template);
            $offered = $offered || $asked;
            if (array_key_exists($fact['key'], $facts) || ($asked && $interest === null)) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_group_template_per_row', array_key_exists($fact['key'], $facts)
                    ? 'Šablona vyžaduje údaj, který patří jednomu řádku. Rozhodněte tyto řádky jednotlivě.'
                    : 'Titul vyžaduje hrubý úrok a sraženou daň. Zvolte, zda jsou řádky hrubý úrok, nebo sražená daň; čistý úrok rozhodněte po řádcích.',
                    422, 'facts.' . $fact['key']);
            }
        }
        if ($interest !== null && !$offered) throw new \InvalidArgumentException('Interest choice does not match the template.');
    }

    /** Schéma pole k hodnotám šablony nabízí: splněné `requires` a u pole s `when` aspoň jedna alternativa. */
    private static function offered(array $fact, array $template): bool
    {
        if (!self::satisfied($fact['requires'] ?? [], $template)) return false;
        if (!isset($fact['when'])) return true;
        foreach ($fact['when'] as $alternative) if (self::satisfied($alternative['requires'] ?? [], $template)) return true;
        return false;
    }

    /** Podmínka pole schématu (`requires`: pole a jejich hodnoty, null = neuvedené) podle hodnot šablony. */
    private static function satisfied(array $requires, array $template): bool
    {
        $facts = is_array($template['facts'] ?? null) ? $template['facts'] : [];
        foreach ($requires as $field => $value) {
            $actual = array_key_exists($field, $facts) ? $facts[$field] : ($template[$field] ?? null);
            if ($actual !== $value) return false;
        }
        return true;
    }

    /** @param list<string> $sourceIds @return list<int> */
    private static function lines(array $sourceIds): array
    {
        if ($sourceIds === [] || !array_is_list($sourceIds) || count($sourceIds) > self::MAX_ROWS) throw new \InvalidArgumentException('Source ids exceed their bound.');
        $lines = [];
        foreach ($sourceIds as $sourceId) {
            if (!is_string($sourceId) || preg_match('/^line:([1-9][0-9]{0,18})$/D', $sourceId, $match) !== 1) throw new \InvalidArgumentException('Source id is invalid.');
            $lines[] = (int) $match[1];
        }
        if (count(array_unique($lines)) !== count($lines)) throw new \InvalidArgumentException('Source ids must be unique.');
        return $lines;
    }

    /**
     * Řádky dávky ze snímku konceptu (J6SourceFilterScan::rowsByLine: jen chunky, jejichž rozsah klíče řádek obsahuje).
     * Každý řádek musí ve snímku být, patřit do skupiny, být bez výjimky a nerozhodnutý; jinak dávka neplatí (422).
     * Řádek, který se nenajde, může znamenat změnu deníku od snímku: pak se ověří, že koncept není zastaralý (409).
     *
     * @param list<int> $lines
     * @return array<string,array<string,mixed>> řádky podle source_id
     */
    private function rows(J6DraftContext $context, array $draft, callable $chunk, array $lines, array $key): array
    {
        $read = [];
        $budgeted = function (int $afterOrdinal) use ($chunk, &$read): array {
            $read[$afterOrdinal] = true;
            if (count($read) > $this->scanChunks) throw new \InvalidArgumentException('Source ids span too many chunks.');
            return $chunk($afterOrdinal);
        };
        $manifest = $draft['source_manifest_id'] ?? null;
        if (!is_int($manifest) || $manifest <= 0) {
            throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_source_not_captured', 'Koncept nemá neměnný stránkovaný zdroj.', 409);
        }
        $found = $this->scan->rowsByLine($budgeted, $context->supplierId, $manifest, $lines);
        if (count($found) !== count($lines)) $this->staleness->assertCurrent($draft);
        $wanted = J6SourceGroupKey::encode($key);
        $decided = $this->decided($context, $lines);
        $rows = [];
        foreach ($lines as $line) {
            $item = $found[$line] ?? null;
            $codes = $item === null ? [] : array_map(static fn (array $finding): string => (string) ($finding['code'] ?? ''), $item['findings']);
            if ($item === null || J6SourceGroupKey::encode(J6SourceGroupKey::of($item['row'])) !== $wanted
                || J6SourceGroupKey::exception($item['row'], $codes) !== null || isset($decided['line:' . $line])) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_group_rows_invalid',
                    'Dávka obsahuje řádek, který do skupinového zápisu nepatří. Načtěte řádky skupiny znovu.', 422, null, 'line:' . $line);
            }
            $rows['line:' . $line] = $item['row'];
        }
        return $rows;
    }

    /**
     * Doložení druhu činnosti v konceptu (záznam po primárním klíči), null = nedoložený. Náhled čte týž `payload_json`
     * přes {@see J6WorkingStore::activity()}, ale z pracovních tabulek výpočtu, které ověření nemá; obsah je shodný
     * (parita drží J6SourceGroupsHttpTest, nedoložený druh i doložená činnost).
     */
    private function activity(J6DraftContext $context, string $kind): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT payload_json FROM nonprofit_tax_draft_activities WHERE supplier_id=? AND draft_id=? AND activity_kind_id=?');
        $stmt->execute([$context->supplierId, $context->draftId, $kind]);
        $json = $stmt->fetchColumn();
        return is_string($json) ? json_decode($json, true, flags: JSON_THROW_ON_ERROR) : null;
    }

    /** @param list<int> $lines @return array<string,true> rozhodnuté řádky dávky (jeden dotaz po primárním klíči) */
    private function decided(J6DraftContext $context, array $lines): array
    {
        $ids = array_map(static fn (int $line): string => 'line:' . $line, $lines);
        $stmt = $this->db->pdo()->prepare('SELECT source_id FROM nonprofit_tax_draft_decisions WHERE supplier_id=? AND draft_id=? AND source_id IN ('
            . J6InBatch::marks($ids) . ')');
        $stmt->execute([$context->supplierId, $context->draftId, ...$ids]);
        return array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);
    }
}
