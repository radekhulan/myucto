<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\TaxReturnRepository;
use MyInvoice\Service\Xml\SafeXmlLoader;
use PDO;

/**
 * Jediné místo, které rozhoduje, zda archivované XML přiznání k dani z příjmů smí odejít.
 *
 * Archiv drží i XML, která přiznání mezitím překonalo (znovu otevřené, opravené, znovu
 * finalizované). Odejít smí jen XML aktuálního finálního snímku své vlastní varianty a pořadí,
 * a jen dokud není doloženě podaná varianta pozdější: opravným přiznáním se nahrazuje to, které
 * daňový subjekt „již podal", a k předchozímu „se nepřihlíží" (§ 138 odst. 1 a 2 DŘ).
 *
 * Pro zápis toho, co už odešlo, se brána nevolá: odeslání se nestane neprovedeným.
 */
final class IncomeTaxSubmissionGate
{
    private const DPPO_FORMS = ['dppdp9', 'dppd10'];
    private const DPFO_FORMS = ['dpfdp5', 'dpfdp7'];

    /** Atribut věty D s druhem přiznání → druh přiznání v aplikaci. */
    private const VARIANT_BY_FORMA = ['B' => 'radne', 'O' => 'opravne', 'D' => 'dodatecne', 'E' => 'dodatecne'];
    private const VARIANT_ORDER = ['radne' => 0, 'opravne' => 1, 'dodatecne' => 2];

    public function __construct(private readonly Connection $db) {}

    /** Rada musí platit i u doloženého podání, kde by brána nově stažené totéž XML odmítla. Proto vede na portál. */
    public static function alreadyMarkedMessage(string $formCode, string $otherwise): string
    {
        return self::covers($formCode)
            ? 'Tento XML snapshot je označený jako podaný. Pokud ve skutečnosti podaný nebyl, podejte XML na daňovém portálu.'
            : $otherwise;
    }

    /** Řídí se odeslání formuláře touto bránou? Ostatní formuláře propouští bez kontroly. */
    public static function covers(string $formCode): bool
    {
        return in_array(strtolower($formCode), [...self::DPPO_FORMS, ...self::DPFO_FORMS], true);
    }

    /** @return list<string> kódy agend ve frontě datové schránky */
    public static function agendaCodes(): array
    {
        return array_map(strtoupper(...), [...self::DPPO_FORMS, ...self::DPFO_FORMS]);
    }

    /** Nese zpráva fronty datové schránky přiznání, které se touto bránou řídí? */
    public static function coversMessage(array $outboxRow): bool
    {
        return (string) $outboxRow['artifact_kind'] === 'tax_submission' && self::covers((string) $outboxRow['agenda_code']);
    }

    /** Úplná kontrola před odesláním. U rámce 504 přepočítává podklady, proto ji nevolej uvnitř transakce, která zabírá pokus. */
    public function assertReady(int $supplierId, array $submission): void
    {
        $formCode = strtolower((string) ($submission['form_code'] ?? ''));
        if (in_array($formCode, self::DPPO_FORMS, true)) {
            // Rámec 504 má vlastní přísnější důkaz aktuálnosti {@see \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoFilingGate}.
            if ((new AccountingDecreeService($this->db))->assertDppoSubmissionSupported($supplierId, $submission, true) !== '504') {
                $this->assertCurrentFiling($supplierId, $submission, 'po', null);
                return;
            }
            $own = self::ownReturn($this->returns($supplierId, (int) $submission['period_year'], 'po', false), $submission);
            $this->assertNotFiled($this->history($supplierId, (int) $submission['period_year'], 'po'), $submission, $own, null);
            return;
        }
        if (!in_array($formCode, self::DPFO_FORMS, true)) {
            return;
        }

        // Starší archiv má u DPFO jen výsledek XSD kontroly. Věcný výsledek
        // dohledáme v původním snímku přiznání podle otisku archivovaného XML.
        $errors = (new TaxReturnRepository($this->db))->snapshotBusinessErrorsForXml(
            $supplierId,
            (int) $submission['period_year'],
            'fo',
            hash('sha256', (string) ($submission['xml_content'] ?? '')),
        );
        if ($errors !== []) {
            throw new TaxReturnException(
                'dpfo_business_validation_failed',
                'DPFO má nevyřešené věcné chyby. Opravte podklady, přiznání znovu finalizujte a stáhněte nové XML.',
                422,
            );
        }
        $this->assertCurrentFiling($supplierId, $submission, 'fo', null);
    }

    /**
     * Lehké zopakování kontroly aktuálnosti těsně před odesláním, uvnitř transakce volajícího.
     *
     * Volej ji hned po zámku řádku `tax_submissions`, před prvním obyčejným čtením: přiznání čte
     * zamykacím čtením, takže vidí znovuotevření potvrzené po {@see assertReady()}. Po ní už v téže
     * transakci nezamykej období ani firmu, znovuotevření je zamyká před přiznáním.
     *
     * Odesílající nejdřív zapíše, že odesílá, a teprve potom volá tuhle kontrolu. Ze dvou souběžných odeslání
     * proto aspoň jedno uvidí druhé. Zastaví ho každé jiné rozjeté odeslání, i jiná zpráva téhož řádku archivu.
     * Vynechá jen samo sebe: fronta i odesílací brána svoji zabranou zprávu. EPO nevynechává nic z datové schránky.
     *
     * @param 'epo'|'isds' $channel cesta, kterou podání právě odchází
     * @param int|null $ownMessageId zpráva fronty, kterou volající (fronta nebo odesílací brána) sám zabral
     */
    public function assertStillCurrent(int $supplierId, array $submission, string $channel, ?int $ownMessageId = null): void
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new \LogicException('Kontrola aktuálnosti před odesláním vyžaduje transakci volajícího.');
        }
        $own = ['channel' => $channel, 'message' => $ownMessageId];
        $formCode = strtolower((string) ($submission['form_code'] ?? ''));
        if (in_array($formCode, self::DPFO_FORMS, true)) {
            $this->assertCurrentFiling($supplierId, $submission, 'fo', $own);
        } elseif (in_array($formCode, self::DPPO_FORMS, true)) {
            $returns = $this->returns($supplierId, (int) $submission['period_year'], 'po', true);
            if ($this->isNonprofit($submission)) {
                $this->assertEffectiveNonprofit($returns, $submission);
                $this->assertNotFiled($this->history($supplierId, (int) $submission['period_year'], 'po', $own), $submission, self::ownReturn($returns, $submission), $own);
                return;
            }
            $this->assertCurrentFiling($supplierId, $submission, 'po', $own, $returns);
        }
    }

    /**
     * @param array{channel:'epo'|'isds',message:?int}|null $sender null = úplná kontrola mimo transakci, bez zámku přiznání
     * @param list<array<string,mixed>>|null $returns
     */
    private function assertCurrentFiling(int $supplierId, array $submission, string $type, ?array $sender, ?array $returns = null): void
    {
        $year = (int) $submission['period_year'];
        $returns ??= $this->returns($supplierId, $year, $type, $sender !== null);
        $own = self::ownReturn($returns, $submission);
        $history = $this->history($supplierId, $year, $type, $sender);
        $this->assertNotFiled($history, $submission, $own, $sender);
        if ($own === null) {
            throw new TaxReturnException(
                'income_tax_filing_not_current',
                'XML neodpovídá aktuálnímu finálnímu přiznání, proto ho aplikace neodešle. Není-li finální, finalizujte ho. '
                . 'Potom stáhněte nové XML a odešlete to. Chcete-li podat právě toto XML, stáhněte ho a nahrajte přímo na daňovém portálu.',
                409,
            );
        }
    }

    /**
     * Ochrana proti dvojímu podání, záměně pořadí a jinému XML už podané varianty. Platí pro všechny rámce,
     * i pro 504, který má navíc vlastní důkaz aktuálnosti: § 138 DŘ mezi nimi nerozlišuje.
     *
     * @param list<array{id:int,sha:string,filed:bool,pending:list<'epo'|'isds'>,variant:?string,variant_seq:?int,submitted_at:?string}> $history
     * @param array{channel:'epo'|'isds',message:?int}|null $sender
     */
    private function assertNotFiled(array $history, array $submission, ?array $own, ?array $sender): void
    {
        $this->assertNotSentTwice($history, $submission, $own, $sender);
        if ($own === null) {
            return;
        }
        $sha = hash('sha256', (string) ($submission['xml_content'] ?? ''));
        foreach ($history as $filed) {
            if (!$filed['filed'] || hash_equals($filed['sha'], $sha)) {
                continue;
            }
            $order = self::compareOrder($filed, $own);
            if ($order === null) {
                continue;
            }
            if ($order > 0) {
                throw new TaxReturnException(
                    'income_tax_filing_superseded',
                    'Za tento rok už je podané pozdější opravné nebo dodatečné přiznání, starší XML proto aplikace neodešle. '
                    . 'Další změnu podejte jako dodatečné přiznání, před uplynutím lhůty jako opravné.',
                    409,
                );
            }
            // Znovu finalizované opravné smí nahradit podané opravné (§ 138 odst. 2 DŘ).
            if ($order === 0 && $own['variant'] !== 'opravne') {
                throw new TaxReturnException(
                    'income_tax_filing_variant_filed',
                    $own['variant'] === 'radne'
                        ? 'Řádné přiznání za tento rok už je podané s jiným obsahem. Změnu podejte jako opravné přiznání, po uplynutí lhůty jako dodatečné.'
                        : 'Toto dodatečné přiznání už je podané s jiným obsahem. Změnu podejte jako další dodatečné přiznání.',
                    409,
                );
            }
        }
    }

    /** Finální přiznání, kterému XML patří. */
    private static function ownReturn(array $returns, array $submission): ?array
    {
        $xml = (string) ($submission['xml_content'] ?? '');
        $sha = hash('sha256', $xml);
        foreach ($returns as $return) {
            if ($return['status'] !== 'final') {
                continue;
            }
            // Finální přiznání bez snímku vzniká převodem MyÚčto → MyÚčto a u starších DPPO. Porovnat jde
            // jen s XML, které k němu bylo naposledy staženo.
            $matches = $return['final_sha256'] !== null
                ? hash_equals((string) $return['final_sha256'], $sha)
                : $return['last_sha256'] !== null
                    && hash_equals((string) $return['last_sha256'], $sha)
                    && self::variantFromXml($xml) === $return['variant'];
            if ($matches) {
                return $return;
            }
        }
        return null;
    }

    /**
     * Ochrana proti dvojímu podání a proti záměně pořadí. Každé stažení založí nový řádek archivu, takže stav
     * samotného řádku nestačí.
     *
     * Zastaví totéž XML, které už je podané, a dále XML, jehož odeslání právě běží nebo má nejistý výsledek.
     * Totéž platí pro jiné XML stejné nebo pozdější varianty: dřívější přiznání by úřadu mohlo dojít až po tom,
     * které ho nahrazuje. Rozjeté dřívější přiznání pozdějšímu nebrání. Pouhé čekání ve frontě nevadí.
     *
     * Bez odesílajícího (úplná kontrola, zkušební odeslání) se vlastní řádek přeskočí celý. Dva pokusy EPO nad týmž
     * řádkem hlídá zámek řádku v {@see \MyInvoice\Service\Epo\EpoDirectSubmissionService}.
     *
     * @param list<array{id:int,sha:string,filed:bool,pending:list<'epo'|'isds'>,variant:?string,variant_seq:?int,submitted_at:?string}> $history
     * @param array{channel:'epo'|'isds',message:?int}|null $sender
     */
    private function assertNotSentTwice(array $history, array $submission, ?array $own, ?array $sender): void
    {
        $sha = hash('sha256', (string) ($submission['xml_content'] ?? ''));
        $replacedAt = null;
        if (($own['variant'] ?? null) === 'opravne' && $own['final_sha256'] !== null) {
            foreach ($history as $row) {
                if (!$row['filed'] || $row['variant'] !== 'opravne') {
                    continue;
                }
                if ($row['id'] >= (int) ($submission['id'] ?? 0) || $row['submitted_at'] === null) {
                    $replacedAt = null;
                    break;
                }
                if (!hash_equals($row['sha'], $sha) && $row['submitted_at'] > $replacedAt) {
                    $replacedAt = $row['submitted_at'];
                }
            }
        }
        foreach ($history as $row) {
            if ($row['filed'] && hash_equals($row['sha'], $sha)) {
                if ($replacedAt !== null && $row['variant'] === 'opravne' && $row['submitted_at'] < $replacedAt) {
                    continue;
                }
                throw new TaxReturnException('already_submitted', 'Toto XML už je podané, i když třeba z jiného záznamu archivu. Podruhé ho aplikace neodešle. Pokud ve skutečnosti podané nebylo, podejte ho na daňovém portálu.', 409);
            }
        }
        foreach ($history as $row) {
            $pending = $row['pending'];
            if ($row['id'] === (int) ($submission['id'] ?? 0)) {
                $pending = $sender === null ? [] : ($sender['channel'] === 'epo' ? array_values(array_diff($pending, ['epo'])) : $pending);
            }
            if ($pending === []) {
                continue;
            }
            $same = hash_equals($row['sha'], $sha);
            $order = $own === null ? null : self::compareOrder($row, $own);
            if ($same || ($order !== null && $order >= 0)) {
                throw new TaxReturnException(
                    $pending[0] === 'isds' ? 'isds_dispatch_active' : 'submission_outcome_unresolved',
                    $same || $order === 0
                        ? 'Totéž přiznání se právě odesílá, nebo je výsledek jeho odeslání nejistý. Nejdřív ho v archivu podání vyřešte.'
                        : 'Pozdější opravné nebo dodatečné přiznání za tento rok se právě odesílá, nebo je výsledek jeho odeslání nejistý. '
                            . 'Dřívější přiznání půjde odeslat, až se v archivu podání potvrdí, že pozdější podané nebylo.',
                    409,
                );
            }
        }
    }

    /**
     * Pořadí jiného XML vůči vlastnímu přiznání: kladné = pozdější, 0 = tatáž varianta a pořadí.
     * Null = nejde doložit, a na dohad se neblokuje. U dodatečného č. 1 dohad potřeba není: jiné dodatečné
     * je tatáž č. 1, nebo pozdější.
     */
    private static function compareOrder(array $row, array $own): ?int
    {
        if ($row['variant'] === null) {
            return null;
        }
        $order = self::VARIANT_ORDER[$row['variant']] <=> self::VARIANT_ORDER[$own['variant']];
        if ($order !== 0 || $own['variant'] !== 'dodatecne') {
            return $order;
        }
        return $row['variant_seq'] === null && (int) $own['variant_seq'] > 1
            ? null
            : ($row['variant_seq'] ?? 1) <=> (int) $own['variant_seq'];
    }

    /** Poslední účinné přiznání, stejné pořadí jako {@see TaxReturnRepository::findLastFinalized()}. */
    private function assertEffectiveNonprofit(array $returns, array $submission): void
    {
        $effective = null;
        foreach ($returns as $return) {
            if ($return['status'] !== 'final') {
                continue;
            }
            $key = [self::VARIANT_ORDER[$return['variant']], (int) $return['variant_seq']];
            if ($effective === null || $key > [self::VARIANT_ORDER[$effective['variant']], (int) $effective['variant_seq']]) {
                $effective = $return;
            }
        }
        if ($effective === null || $effective['final_sha256'] === null
            || !hash_equals((string) $effective['final_sha256'], hash('sha256', (string) ($submission['xml_content'] ?? '')))) {
            throw new TaxReturnException('nonprofit_dppo_filing_snapshot_stale', 'K podání vyberte aktuální finální přiznání příslušného období.', 409);
        }
    }

    /**
     * Zamyká jen přiznání. Otisky se čtou zvlášť obyčejným čtením: XML podání ani snímku se nepřepisuje a zámek
     * cizích řádků `tax_submissions` by se mohl zaklínit s odesláním jiné varianty téhož roku.
     *
     * @return list<array<string,mixed>>
     */
    private function returns(int $supplierId, int $year, string $type, bool $lock): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT id, variant, variant_seq, status, final_snapshot_id, last_submission_id
               FROM income_tax_returns
              WHERE supplier_id = ? AND year = ? AND taxpayer_type = ?
              ORDER BY id' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([$supplierId, $year, $type]);
        $returns = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $final = $this->shas('income_tax_return_snapshots', $supplierId, array_column($returns, 'final_snapshot_id'));
        $last = $this->shas('tax_submissions', $supplierId, array_column($returns, 'last_submission_id'));
        foreach ($returns as &$return) {
            $return['final_sha256'] = $final[(int) $return['final_snapshot_id']] ?? null;
            $return['last_sha256'] = $last[(int) $return['last_submission_id']] ?? null;
        }
        return $returns;
    }

    /**
     * @param 'income_tax_return_snapshots'|'tax_submissions' $table
     * @return array<int,string>
     */
    private function shas(string $table, int $supplierId, array $ids): array
    {
        $ids = array_values(array_filter($ids));
        if ($ids === []) {
            return [];
        }
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, xml_sha256 FROM $table WHERE supplier_id = ? AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ')'
        );
        $stmt->execute([$supplierId, ...$ids]);
        return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /**
     * Doloženě podaná přiznání daného roku od nejstaršího záznamu archivu. Co je důkaz, určuje {@see history()}.
     *
     * @return list<array{id:int,sha:string,filed:bool,pending:list<'epo'|'isds'>,variant:?string,variant_seq:?int,submitted_at:?string}>
     */
    public function filed(int $supplierId, int $year, string $type): array
    {
        return array_values(array_filter($this->history($supplierId, $year, $type), static fn (array $row): bool => $row['filed']));
    }

    /**
     * Co se s XML přiznání daného roku dělo: jediný dotaz pro podané i rozjeté odeslání.
     *
     * Podané je XML přijaté, ručně zapsané (identifikátor nebo autor), s potvrzeným ostrým pokusem EPO nebo
     * s ID odeslané ostré datové zprávy, i když ho zná jen pokus o odeslání nebo relace odesílací brány. Poslední dva důkazy platí
     * i tehdy, když se zápis do archivu nepovedl. Číslo zprávy, kterou úřad odmítl, důkazem není.
     * Samotný stav `submitted` důkazem není: migrace 1110 tak označila všechna dříve jen vygenerovaná XML.
     *
     * U podaného řádku se nedořešený pokus nehlásí: výsledek už je známý a ručně by uzavřít nešel.
     * Otevřený odkaz asistovaného předání se za odeslání nepočítá, podání z něj dokončuje uživatel na portálu.
     *
     * Odesílací brána zprávu zabere (`sending`) dřív, než vloží koncept, takže koncept čekající na schválení
     * je vidět stejně jako každé jiné rozjeté odeslání. Po vypršení relace je výsledek nejistý a blokuje dál.
     *
     * Čti až po zámku přiznání: souběžné odeslání druhého řádku na něm čeká a jeho výsledek pak musí být vidět.
     *
     * @param array{channel:'epo'|'isds',message:?int}|null $sender
     * @return list<array{id:int,sha:string,filed:bool,pending:list<'epo'|'isds'>,variant:?string,variant_seq:?int,submitted_at:?string}>
     */
    private function history(int $supplierId, int $year, string $type, ?array $sender = null): array
    {
        $forms = $type === 'po' ? self::DPPO_FORMS : self::DPFO_FORMS;
        $legacy = \MyInvoice\Repository\Submission\IsdsGatewaySessionRepository::LEGACY_CONCEPT_AT_SQL;
        $message = "FROM submission_outbox o
                    WHERE o.supplier_id = t.supplier_id AND o.artifact_kind = 'tax_submission' AND o.artifact_id = t.id
                      AND o.channel = 'isds' AND o.environment = 'production'";
        $sent = 'FROM submission_outbox_attempts s WHERE s.supplier_id = o.supplier_id AND s.outbox_id = o.id AND s.external_message_id IS NOT NULL';
        $session = 'FROM isds_gateway_sessions g WHERE g.supplier_id = o.supplier_id AND g.outbox_id = o.id';
        $attempt = "FROM tax_submission_attempts a
                    WHERE a.tax_submission_id = t.id AND a.supplier_id = t.supplier_id AND a.epo_environment = 'production'";
        $stmt = $this->db->pdo()->prepare(
            "SELECT h.* FROM (
                SELECT t.id, t.xml_sha256 AS xml_hash, t.submitted_at,
                       JSON_VALUE(t.summary_json, '$.variant') AS stored_variant, JSON_VALUE(t.summary_json, '$.variant_seq') AS stored_seq,
                       (t.status = 'accepted'
                        OR (t.status = 'submitted' AND (COALESCE(t.submission_ref, '') <> '' OR t.submitted_by IS NOT NULL)
                            AND NOT EXISTS (SELECT 1 $message AND o.acceptance_state = 'rejected'
                                               AND t.submission_ref IN (o.external_message_id, CONCAT('ISDS ', o.external_message_id))))
                        OR (t.status <> 'rejected' AND (
                              EXISTS (SELECT 1 $attempt AND a.status = 'confirmed')
                              OR EXISTS (SELECT 1 $message AND o.acceptance_state <> 'rejected' AND (
                                    (o.dispatch_state IN ('sent','delivered') AND o.external_message_id IS NOT NULL)
                                    OR EXISTS (SELECT 1 $sent)
                                    OR EXISTS (SELECT 1 $session AND g.concept_dm_id IS NOT NULL)))))) AS filed,
                       EXISTS (SELECT 1 $attempt AND a.channel = 'epo_direct' AND a.status IN ('submitting','processing','uncertain')) AS pending_epo,
                       EXISTS (SELECT 1 $message AND (o.dispatch_state IN ('sending','send_uncertain') OR $legacy IS NOT NULL) AND o.id <> ?) AS pending_isds
                  FROM tax_submissions t
                 WHERE t.supplier_id = ? AND t.form_code IN (?, ?) AND t.period_year = ?
             ) h
              WHERE h.filed = 1 OR h.pending_epo = 1 OR h.pending_isds = 1
              ORDER BY h.id"
        );
        $stmt->execute([$sender['message'] ?? 0, $supplierId, ...$forms, $year]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        // Druh a pořadí dokládá údaj zapsaný u XML v archivu ({@see \MyInvoice\Repository\TaxReturnRepository::setLastSubmission()}).
        // Starší XML ho nemají: tam rozhoduje snímek přiznání se stejným otiskem, jinak vazba na poslední stažené XML.
        // Otisk sám nestačí, dvě dodatečná se stejným obsahem ho mají společný.
        // `form_variant` starších řádků má vždy výchozí B, proto poslední slovo má obsah XML.
        $marks = implode(',', array_fill(0, count($rows), '?'));
        $known = $this->db->pdo()->prepare(
            "SELECT s.xml_sha256 AS xml_hash, NULL AS submission_id, r.variant, r.variant_seq
               FROM income_tax_return_snapshots s
               JOIN income_tax_returns r ON r.id = s.tax_return_id AND r.supplier_id = s.supplier_id
              WHERE s.supplier_id = ? AND r.year = ? AND r.taxpayer_type = ? AND s.xml_sha256 IN ($marks)
              UNION ALL
             SELECT NULL, r.last_submission_id, r.variant, r.variant_seq
               FROM income_tax_returns r
              WHERE r.supplier_id = ? AND r.year = ? AND r.taxpayer_type = ? AND r.last_submission_id IN ($marks)"
        );
        $known->execute([
            $supplierId, $year, $type, ...array_column($rows, 'xml_hash'),
            $supplierId, $year, $type, ...array_column($rows, 'id'),
        ]);
        $bySha = [];
        $byId = [];
        foreach ($known->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $origin = ['variant' => (string) $row['variant'], 'variant_seq' => (int) $row['variant_seq']];
            $row['xml_hash'] !== null ? $bySha[(string) $row['xml_hash']] = $origin : $byId[(int) $row['submission_id']] = $origin;
        }
        $xml = $this->db->pdo()->prepare("SELECT id, xml_content FROM tax_submissions WHERE supplier_id = ? AND id IN ($marks)");
        $unknown = array_filter($rows, static fn (array $row): bool => !isset($bySha[(string) $row['xml_hash']]) && !isset($byId[(int) $row['id']]));
        $contents = [];
        if ($unknown !== []) {
            $ids = array_pad(array_values(array_column($unknown, 'id')), count($rows), 0);
            $xml->execute([$supplierId, ...$ids]);
            $contents = $xml->fetchAll(PDO::FETCH_KEY_PAIR);
        }

        return array_map(static function (array $row) use ($bySha, $byId, $contents): array {
            $stored = isset(self::VARIANT_ORDER[(string) $row['stored_variant']]) && (int) $row['stored_seq'] > 0
                ? ['variant' => (string) $row['stored_variant'], 'variant_seq' => (int) $row['stored_seq']] : null;
            $origin = $stored ?? $bySha[(string) $row['xml_hash']] ?? $byId[(int) $row['id']]
                ?? ['variant' => self::variantFromXml((string) ($contents[(int) $row['id']] ?? '')), 'variant_seq' => null];
            $pending = $row['filed'] ? [] : array_keys(array_filter(['epo' => $row['pending_epo'], 'isds' => $row['pending_isds']]));
            return ['id' => (int) $row['id'], 'sha' => (string) $row['xml_hash'], 'filed' => (bool) $row['filed'], 'pending' => $pending, 'submitted_at' => $row['submitted_at']] + $origin;
        }, $rows);
    }

    private static function variantFromXml(string $xml): ?string
    {
        $header = self::header($xml);
        if ($header === null) {
            return null;
        }
        $forma = $header->getAttribute('dapdpp_forma') ?: $header->getAttribute('dap_typ') ?: 'B';
        return self::VARIANT_BY_FORMA[$forma] ?? null;
    }

    /** Rámec 504 se v XML zapisuje vždy a {@see assertReady()} ověřila, že odpovídá rámci období. */
    private function isNonprofit(array $submission): bool
    {
        return self::header((string) ($submission['xml_content'] ?? ''))?->getAttribute('uv_vyhl') === '504';
    }

    private static function header(string $xml): ?\DOMElement
    {
        $header = SafeXmlLoader::tryLoad($xml)?->getElementsByTagName('VetaD')->item(0);
        return $header instanceof \DOMElement ? $header : null;
    }
}
