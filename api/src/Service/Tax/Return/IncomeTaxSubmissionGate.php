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

    /** Řídí se odeslání formuláře touto bránou? Ostatní formuláře propouští bez kontroly. */
    public static function covers(string $formCode): bool
    {
        return in_array(strtolower($formCode), [...self::DPPO_FORMS, ...self::DPFO_FORMS], true);
    }

    /** Úplná kontrola před odesláním. U rámce 504 přepočítává podklady, proto ji nevolej uvnitř transakce, která zabírá pokus. */
    public function assertReady(int $supplierId, array $submission): void
    {
        $formCode = strtolower((string) ($submission['form_code'] ?? ''));
        if (in_array($formCode, self::DPPO_FORMS, true)) {
            // Rámec 504 má vlastní přísnější důkaz aktuálnosti {@see \MyInvoice\Service\Tax\Nonprofit\NonprofitDppoFilingGate}.
            if ((new AccountingDecreeService($this->db))->assertDppoSubmissionSupported($supplierId, $submission, true) !== '504') {
                $this->assertCurrentFiling($supplierId, $submission, 'po', false);
                return;
            }
            $returns = $this->returns($supplierId, (int) $submission['period_year'], 'po', false);
            $this->assertNotSentTwice($this->history($supplierId, (int) $submission['period_year'], 'po'), $submission, self::ownReturn($returns, $submission));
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
        $this->assertCurrentFiling($supplierId, $submission, 'fo', false);
    }

    /**
     * Lehké zopakování kontroly aktuálnosti těsně před odesláním, uvnitř transakce volajícího.
     *
     * Volej ji hned po zámku řádku `tax_submissions`, před prvním obyčejným čtením: přiznání čte
     * zamykacím čtením, takže vidí znovuotevření potvrzené po {@see assertReady()}. Po ní už v téže
     * transakci nezamykej období ani firmu, znovuotevření je zamyká před přiznáním.
     */
    public function assertStillCurrent(int $supplierId, array $submission): void
    {
        if (!$this->db->pdo()->inTransaction()) {
            throw new \LogicException('Kontrola aktuálnosti před odesláním vyžaduje transakci volajícího.');
        }
        $formCode = strtolower((string) ($submission['form_code'] ?? ''));
        if (in_array($formCode, self::DPFO_FORMS, true)) {
            $this->assertCurrentFiling($supplierId, $submission, 'fo', true);
        } elseif (in_array($formCode, self::DPPO_FORMS, true)) {
            $returns = $this->returns($supplierId, (int) $submission['period_year'], 'po', true);
            if ($this->isNonprofit($submission)) {
                $this->assertEffectiveNonprofit($returns, $submission);
                $this->assertNotSentTwice($this->history($supplierId, (int) $submission['period_year'], 'po'), $submission, self::ownReturn($returns, $submission));
                return;
            }
            $this->assertCurrentFiling($supplierId, $submission, 'po', true, $returns);
        }
    }

    /** @param list<array<string,mixed>>|null $returns */
    private function assertCurrentFiling(int $supplierId, array $submission, string $type, bool $lock, ?array $returns = null): void
    {
        $year = (int) $submission['period_year'];
        $sha = hash('sha256', (string) ($submission['xml_content'] ?? ''));
        $returns ??= $this->returns($supplierId, $year, $type, $lock);
        $own = self::ownReturn($returns, $submission);
        $history = $this->history($supplierId, $year, $type);
        $this->assertNotSentTwice($history, $submission, $own);
        if ($own === null) {
            throw new TaxReturnException(
                'income_tax_filing_not_current',
                'XML neodpovídá aktuálnímu finálnímu přiznání, proto ho aplikace neodešle. Není-li finální, finalizujte ho. '
                . 'Potom stáhněte nové XML a odešlete to. Chcete-li podat právě toto XML, stáhněte ho a nahrajte přímo na daňovém portálu.',
                409,
            );
        }

        foreach ($history as $filed) {
            if (!$filed['filed'] || $filed['variant'] === null || hash_equals($filed['sha'], $sha)) {
                continue;
            }
            $order = self::VARIANT_ORDER[$filed['variant']] <=> self::VARIANT_ORDER[$own['variant']];
            if ($order === 0 && $own['variant'] === 'dodatecne') {
                if ($filed['variant_seq'] === null && (int) $own['variant_seq'] > 1) {
                    continue; // Pořadí podaného dodatečného nejde doložit, blokovat na dohad nesmíme.
                }
                // U dodatečného č. 1 dohad není potřeba: jiné podané dodatečné je tatáž č. 1, nebo pozdější.
                $order = ($filed['variant_seq'] ?? 1) <=> (int) $own['variant_seq'];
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
     * Ochrana proti dvojímu podání: každé stažení založí nový řádek archivu, takže stav samotného řádku nestačí.
     *
     * Zastaví totéž XML, které už je podané, a dále XML, jehož odeslání z jiného řádku právě běží nebo má
     * nejistý výsledek. Totéž platí pro jiné XML stejné varianty a pořadí. Pouhé čekání ve frontě nevadí.
     *
     * @param list<array{id:int,sha:string,filed:bool,pending:?string,variant:?string,variant_seq:?int}> $history
     */
    private function assertNotSentTwice(array $history, array $submission, ?array $own): void
    {
        $sha = hash('sha256', (string) ($submission['xml_content'] ?? ''));
        foreach ($history as $row) {
            if ($row['filed'] && hash_equals($row['sha'], $sha)) {
                throw new TaxReturnException('already_submitted', 'Toto XML už je podané, i když třeba z jiného záznamu archivu. Podruhé ho aplikace neodešle.', 409);
            }
        }
        foreach ($history as $row) {
            if ($row['pending'] === null || $row['id'] === (int) ($submission['id'] ?? 0)) {
                continue;
            }
            $sameVariant = $own !== null && $row['variant'] === $own['variant']
                && ($own['variant'] !== 'dodatecne' || ($row['variant_seq'] ?? 1) === (int) $own['variant_seq']);
            if (hash_equals($row['sha'], $sha) || $sameVariant) {
                throw new TaxReturnException(
                    $row['pending'] === 'isds' ? 'isds_dispatch_active' : 'submission_outcome_unresolved',
                    'Totéž přiznání se právě odesílá z jiného záznamu archivu, nebo je výsledek jeho odeslání nejistý. Nejdřív ho v archivu podání vyřešte.',
                    409,
                );
            }
        }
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
     * Co se s XML přiznání daného roku dělo: jediný dotaz pro podané i rozjeté odeslání.
     *
     * Podané je XML přijaté, ručně zapsané (identifikátor nebo autor), s potvrzeným ostrým pokusem EPO nebo
     * s ID odeslané ostré datové zprávy, i když ho zná jen relace odesílací brány. Poslední dva důkazy platí
     * i tehdy, když se zápis do archivu nepovedl. Číslo zprávy, kterou úřad odmítl, důkazem není.
     * Samotný stav `submitted` důkazem není: migrace 1110 tak označila všechna dříve jen vygenerovaná XML.
     *
     * U podaného řádku se nedořešený pokus nehlásí: výsledek už je známý a ručně by uzavřít nešel.
     * Otevřený odkaz asistovaného předání se za odeslání nepočítá, podání z něj dokončuje uživatel na portálu.
     *
     * Čti až po zámku přiznání: souběžné odeslání druhého řádku na něm čeká a jeho výsledek pak musí být vidět.
     *
     * @return list<array{id:int,sha:string,filed:bool,pending:?string,variant:?string,variant_seq:?int}>
     */
    private function history(int $supplierId, int $year, string $type): array
    {
        $forms = $type === 'po' ? self::DPPO_FORMS : self::DPFO_FORMS;
        $message = "FROM submission_outbox o
                    WHERE o.supplier_id = t.supplier_id AND o.artifact_kind = 'tax_submission' AND o.artifact_id = t.id
                      AND o.channel = 'isds' AND o.environment = 'production'";
        $session = 'FROM isds_gateway_sessions g WHERE g.supplier_id = o.supplier_id AND g.outbox_id = o.id';
        $attempt = "FROM tax_submission_attempts a
                    WHERE a.tax_submission_id = t.id AND a.supplier_id = t.supplier_id AND a.epo_environment = 'production'";
        $stmt = $this->db->pdo()->prepare(
            "SELECT h.* FROM (
                SELECT t.id, t.xml_sha256 AS xml_hash,
                       (t.status = 'accepted'
                        OR (t.status = 'submitted' AND (COALESCE(t.submission_ref, '') <> '' OR t.submitted_by IS NOT NULL)
                            AND NOT EXISTS (SELECT 1 $message AND o.acceptance_state = 'rejected'
                                               AND t.submission_ref IN (o.external_message_id, CONCAT('ISDS ', o.external_message_id))))
                        OR (t.status <> 'rejected' AND (
                              EXISTS (SELECT 1 $attempt AND a.status = 'confirmed')
                              OR EXISTS (SELECT 1 $message AND o.acceptance_state <> 'rejected' AND (
                                    (o.dispatch_state IN ('sent','delivered') AND o.external_message_id IS NOT NULL)
                                    OR EXISTS (SELECT 1 $session AND g.state = 'approved' AND g.concept_dm_id IS NOT NULL)))))) AS filed,
                       CASE
                         WHEN EXISTS (SELECT 1 $attempt AND a.channel = 'epo_direct' AND a.status IN ('submitting','processing','uncertain')) THEN 'epo'
                         WHEN EXISTS (SELECT 1 $message AND (o.dispatch_state IN ('sending','send_uncertain')
                              OR (o.dispatch_state = 'ready' AND EXISTS (SELECT 1 $session
                                       AND g.state = 'awaiting_approval' AND g.expires_at >= UTC_TIMESTAMP())))) THEN 'isds'
                       END AS pending
                  FROM tax_submissions t
                 WHERE t.supplier_id = ? AND t.form_code IN (?, ?) AND t.period_year = ?
             ) h
              WHERE h.filed = 1 OR h.pending IS NOT NULL
              ORDER BY h.id"
        );
        $stmt->execute([$supplierId, ...$forms, $year]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return [];
        }

        // Druh a pořadí dokládá snímek přiznání se stejným otiskem, jinak vazba na poslední stažené XML.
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
            $origin = $bySha[(string) $row['xml_hash']] ?? $byId[(int) $row['id']]
                ?? ['variant' => self::variantFromXml((string) ($contents[(int) $row['id']] ?? '')), 'variant_seq' => null];
            return ['id' => (int) $row['id'], 'sha' => (string) $row['xml_hash'], 'filed' => (bool) $row['filed'], 'pending' => $row['filed'] ? null : $row['pending']] + $origin;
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
