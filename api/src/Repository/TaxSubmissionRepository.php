<?php

declare(strict_types=1);

namespace MyInvoice\Repository;

use MyInvoice\Infrastructure\Database\Connection;

/**
 * Archiv generovaných EPO XML výkazů (DPHDP3, DPHKH1, DPHSHV, DPFDP7, DPPDP9).
 *
 * Asistované předání pouze otevře formulář EPO; konečné podání provádí uživatel.
 * Tabulka drží neměnný snapshot, na který navazují pokusy a důkazní dokumenty.
 *
 * ── Write-once vůči tomu, co odešlo ────────────────────────────────────────────────
 * Snapshot se po založení nikdy nepřepisuje: {@see archive()} vždy VKLÁDÁ nový řádek
 * a jediné, co se na existujícím mění, jsou metadata podání ({@see markSubmitted()}) —
 * `xml_content`, `xml_sha256` ani částek v `summary_json` se nedotkne nic. Starším XML přiznání
 * k dani z příjmů se do `summary_json` jen jednou doplní chybějící druh a pořadí
 * ({@see TaxReturnRepository::setLastSubmission()}). Nová podoba období
 * tedy vzniká vedle té staré, ne místo ní, a {@see delete()} odmítá zahodit řádek,
 * který systém opustil. Na tom stojí rekonciliace: bez toho by ji šlo umlčet prostým
 * opakovaným stažením (viz {@see findLatestArchivedForPeriod()}).
 */
final class TaxSubmissionRepository
{
    public function __construct(private readonly Connection $db) {}

    /**
     * Archivovat vygenerovaný XML. Vrátí ID záznamu.
     *
     * @param array<string,mixed> $summary
     * @param list<string> $validationErrors
     */
    public function archive(
        int $supplierId,
        string $formCode,
        int $year,
        ?int $month,
        ?int $quarter,
        string $xml,
        array $summary,
        string $validationStatus,
        array $validationErrors,
        ?int $generatedBy,
        string $variant = 'B',
        string $status = 'generated',
    ): int {
        $stmt = $this->db->pdo()->prepare(
            "INSERT INTO tax_submissions
                (supplier_id, form_code, period_year, period_month, period_quarter, form_variant,
                 xml_content, xml_size_bytes, xml_sha256,
                 validation_status, status, validation_errors, summary_json, generated_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
        );
        $stmt->execute([
            $supplierId, $formCode, $year, $month, $quarter, $variant,
            $xml, strlen($xml), hash('sha256', $xml),
            $validationStatus, $status,
            !empty($validationErrors) ? json_encode($validationErrors, JSON_UNESCAPED_UNICODE) : null,
            json_encode($summary, JSON_UNESCAPED_UNICODE),
            $generatedBy,
        ]);
        return (int) $this->db->pdo()->lastInsertId();
    }

    /**
     * Označí archivovaný snapshot jako PROKAZATELNĚ PODANÝ (audit §2.4). Teprve tento
     * stav (`submitted`) je základ pro opravné/následné tvrzení, posun daňového zámku,
     * označení "podáno" v UI a rekonciliaci "s podaným". Vygenerování ani stažení XML
     * podáním není.
     *
     * Idempotentní vůči datům: opakované volání jen přepíše metadata podání. Vrací
     * aktualizovaný řádek (vč. form/period pro rozhodnutí o zámku), nebo null když
     * záznam neexistuje / nepatří tenantovi.
     *
     * @return array<string,mixed>|null
     */
    public function markSubmitted(
        int $id,
        int $supplierId,
        string $submittedAt,
        ?string $submissionRef,
        ?int $submittedBy,
    ): ?array {
        $stmt = $this->db->pdo()->prepare(
            "UPDATE tax_submissions
                SET status = IF(status = 'accepted', 'accepted', 'submitted'),
                    submitted_at = ?, submission_ref = ?, submitted_by = ?
              WHERE id = ? AND supplier_id = ?"
        );
        $stmt->execute([$submittedAt, $submissionRef, $submittedBy, $id, $supplierId]);
        return $this->find($id, $supplierId);
    }

    /**
     * Poslední archivované podání pro dané období a druh(y) — základna dodatečného/následného
     * podání (C7'). Filtruje `form_variant IN (...)` (typicky řádné/opravné B/O) a vynechává
     * neplatná (`validation_status = 'failed'`) — z těch se rozdíl počítat nedá. Řadí dle
     * `generated_at DESC` (poslední skutečně podané = základna „poslední známé daně").
     *
     * @param list<string> $variants povolené druhy podání (např. ['B','O'])
     * @return array<string,mixed>|null celý řádek vč. xml_content a generated_at, nebo null
     */
    public function findLatestForPeriod(
        int $supplierId,
        string $formCode,
        int $year,
        ?int $month,
        ?int $quarter,
        array $variants,
        bool $currentRead = false,
    ): ?array {
        $variants = array_values(array_filter($variants, static fn ($v) => $v !== ''));
        if ($variants === []) {
            return null;
        }
        $ph = implode(',', array_fill(0, count($variants), '?'));
        // Období: měsíční (period_month) vs kvartální (period_quarter) — porovnáváme přesně
        // tu složku, která je vyplněná, druhá musí být NULL, ať se měsíc nespáruje s kvartálem.
        $periodSql = $month !== null
            ? 'period_month = ? AND period_quarter IS NULL'
            : 'period_month IS NULL AND period_quarter = ?';
        // Audit §2.4: základnou opravného/následného tvrzení smí být JEN prokazatelně
        // PODANÝ snapshot. `accepted` je vzdáleně potvrzený podstav `submitted`,
        // ne důvod vyřadit snapshot z daňového řetězce.
        $sql =
            "SELECT * FROM tax_submissions
              WHERE supplier_id = ? AND form_code = ? AND period_year = ?
                AND {$periodSql}
                AND form_variant IN ({$ph})
                AND status IN ('submitted','accepted')
                AND validation_status <> 'failed'
           ORDER BY submitted_at DESC, generated_at DESC, id DESC
              LIMIT 1" . ($currentRead ? ' FOR UPDATE' : '');
        $params = array_merge(
            [$supplierId, $formCode, $year, $month !== null ? $month : $quarter],
            $variants,
        );
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->normalize($row) : null;
    }

    public function filedDphCoefficients(int $supplierId, array $years, bool $includeAmendedSettlement = true): array
    {
        if ($years === []) return [];
        $marks = implode(',', array_fill(0, count($years), '?'));
        $stmt = $this->db->pdo()->prepare("WITH recent AS (
            SELECT id,period_year,period_month,period_quarter,
                ROW_NUMBER() OVER (PARTITION BY period_year,period_month,period_quarter
                    ORDER BY submitted_at DESC,generated_at DESC,id DESC) AS position
            FROM tax_submissions
            WHERE supplier_id=? AND form_code='dphdp3' AND period_year IN ($marks)
                AND status IN ('submitted','accepted') AND validation_status<>'failed' AND form_variant IN ('B','O')
        )
        SELECT r.period_year,r.period_month,r.period_quarter,s.xml_content,
            NOT EXISTS (SELECT 1 FROM tax_submissions corr
                WHERE corr.supplier_id=s.supplier_id AND corr.form_code=s.form_code AND corr.period_year=s.period_year
                    AND corr.period_month<=>s.period_month AND corr.period_quarter<=>s.period_quarter
                    AND corr.status IN ('submitted','accepted') AND corr.validation_status<>'failed'
                    AND corr.form_variant IN ('D','E') AND corr.submitted_at>=s.submitted_at) AS has_original_amount
        FROM recent r JOIN tax_submissions s ON s.id=r.id
        WHERE r.position=1");
        $stmt->execute([$supplierId, ...$years]);
        $result = [];
        while ($row = $stmt->fetch(\PDO::FETCH_ASSOC)) {
            $xml = simplexml_load_string($row['xml_content'], options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            if ($xml === false) continue;
            $values = $xml->DPHDP3->Veta5;
            $provisional = isset($values['koef_p20_nov']) ? (int) $values['koef_p20_nov'] : null;
            $deduction = isset($values['odp_uprav_kf']) ? (float) $values['odp_uprav_kf'] : 0.0;
            $final = isset($values['koef_p20_vypor']) ? (int) $values['koef_p20_vypor'] : null;
            $year = (int) $row['period_year'];
            $quarter = (int) $row['period_quarter'];
            $month = (int) $row['period_month'];
            if ($provisional !== null) {
                if ($month > 0) $result[$year]['months'][$month] = $provisional;
                elseif ($quarter > 0) $result[$year]['quarters'][$quarter] = $provisional;
            }
            if ((bool) $row['has_original_amount']) {
                if ($month > 0) $result[$year]['applied_months'][$month] = $deduction;
                elseif ($quarter > 0) $result[$year]['applied_quarters'][$quarter] = $deduction;
            }
            if ($final !== null && ($month === 12 || $quarter === 4)) {
                $result[$year]['final_percent'] = $final;
            }
        }
        $settledYears = $includeAmendedSettlement ? array_keys(array_filter(
            $result, static fn (array $filed): bool => isset($filed['final_percent']),
        )) : [];
        if ($settledYears !== []) {
            foreach ($this->amendedDphSettlements($supplierId, $settledYears) as $year => $percent) {
                $result[$year]['final_percent'] = $percent;
            }
        }
        return $result;
    }

    /** @return list<string> */
    public function filedDphPeriodTypes(int $supplierId, int $year): array
    {
        $stmt = $this->db->pdo()->prepare("SELECT DISTINCT IF(period_month IS NULL, 'quarterly', 'monthly')
            FROM tax_submissions WHERE supplier_id=? AND form_code='dphdp3' AND period_year=?
              AND ((period_month BETWEEN 1 AND 12 AND period_quarter IS NULL)
                OR (period_month IS NULL AND period_quarter BETWEEN 1 AND 4))
              AND status IN ('submitted','accepted') AND validation_status<>'failed' AND form_variant IN ('B','O')");
        $stmt->execute([$supplierId, $year]);
        return $stmt->fetchAll(\PDO::FETCH_COLUMN);
    }

    public function filedDphAnnualChain(int $supplierId, int $year, bool $quarterly): array
    {
        return $this->filedDphChains($supplierId, [$year], $quarterly);
    }

    public function filedDphChains(int $supplierId, array $years, ?bool $quarterly = null): array
    {
        if ($years === []) return [];
        $marks = implode(',', array_fill(0, count($years), '?'));
        $periodFilter = match ($quarterly) {
            true => 'period_quarter BETWEEN 1 AND 4 AND period_month IS NULL',
            false => 'period_month BETWEEN 1 AND 12 AND period_quarter IS NULL',
            null => '((period_month BETWEEN 1 AND 12 AND period_quarter IS NULL) OR
                (period_month IS NULL AND period_quarter BETWEEN 1 AND 4))',
        };
        $stmt = $this->db->pdo()->prepare("WITH filed AS (
            SELECT id, period_year, period_quarter IS NOT NULL AS quarterly,
                COALESCE(period_month, period_quarter) AS period_slot, form_variant, submitted_at, generated_at
            FROM tax_submissions WHERE supplier_id=? AND form_code='dphdp3' AND period_year IN ($marks)
              AND {$periodFilter}
              AND status IN ('submitted','accepted') AND validation_status<>'failed'
        ), originals AS (
            SELECT *, ROW_NUMBER() OVER (PARTITION BY period_year, quarterly, period_slot
                ORDER BY submitted_at DESC, generated_at DESC, id DESC) AS position
            FROM filed WHERE form_variant IN ('B','O')
        )
        SELECT f.id,f.period_year,f.quarterly,f.period_slot,f.form_variant,f.submitted_at,f.generated_at,s.xml_content,
            JSON_VALUE(s.summary_json,'$.reference_submission_id') AS reference_submission_id
        FROM filed f JOIN tax_submissions s ON s.id=f.id
        LEFT JOIN originals o ON o.period_year=f.period_year AND o.quarterly=f.quarterly AND o.period_slot=f.period_slot AND o.position=1
        WHERE f.id=o.id OR (f.form_variant IN ('D','E') AND (o.id IS NULL OR f.submitted_at>=o.submitted_at))
        ORDER BY f.period_year,f.quarterly,f.period_slot, f.form_variant NOT IN ('B','O'), f.submitted_at, f.generated_at, f.id");
        $stmt->execute([$supplierId, ...$years]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array<int,int> */
    private function amendedDphSettlements(int $supplierId, array $years): array
    {
        $tips = [];
        $latest = [];
        $types = [];
        $invalid = [];
        foreach ($this->filedDphChains($supplierId, $years) as $row) {
            $year = (int) $row['period_year'];
            $quarterly = (bool) $row['quarterly'];
            $slot = (int) $row['period_slot'];
            $key = $year . ':' . (int) $quarterly . ':' . $slot;
            $variant = $row['form_variant'];
            $types[$year][(int) $quarterly] = true;
            if ($variant === 'E' || ($variant === 'D' && ($tips[$key] ?? null) !== (int) $row['reference_submission_id'])) {
                $invalid[$year] = true;
                continue;
            }
            $xml = simplexml_load_string($row['xml_content'], options: LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            if ($xml === false || !isset($xml->DPHDP3)) {
                $invalid[$year] = true;
                continue;
            }
            $tips[$key] = (int) $row['id'];
            $value = $xml->DPHDP3->Veta5['koef_p20_vypor'];
            if ($value === null || ($variant !== 'D' && $slot !== ($quarterly ? 4 : 12))) continue;
            $order = [$row['submitted_at'], $row['generated_at'], (int) $row['id']];
            if (!isset($latest[$year]) || $order > $latest[$year]['order']) {
                $latest[$year] = ['order' => $order, 'percent' => (int) $value, 'variant' => $variant];
            }
        }
        $result = [];
        foreach ($latest as $year => $row) {
            if ($row['variant'] === 'D' && !isset($invalid[$year]) && count($types[$year]) === 1) {
                $result[$year] = $row['percent'];
            }
        }
        return $result;
    }

    /**
     * REFERENCE PRO REKONCILIACI — „proti čemu porovnat dnešní náhled".
     *
     * Odlišná otázka než {@see findLatestForPeriod()}, proto vlastní metoda a ne parametr:
     * ta hledá ZÁKLADNU DALŠÍHO TVRZENÍ, a tou smí být jen prokazatelně podaný snapshot
     * (audit §2.4). Tahle hledá referenci pro srovnání. U OSS je to nutné rozlišit, protože
     * OSS podání se dnes jen stahuje (status `downloaded`) a jinak by rekonciliace neměla
     * co porovnat vůbec nikdy. Volající si stav vrátí v řádku a MUSÍ ho zobrazit — stažený
     * soubor podáním není.
     *
     * ── Reference se NESMÍ dát přepsat dalším stažením ─────────────────────────────────
     * Do konce roku 2026 se tady bralo POSLEDNÍ archivované XML období. Tím se rekonciliace
     * sama „vyléčila": účetní opravila doklad zpětně, rekonciliace rozdíl ukázala, účetní
     * si stáhla XML znovu — a protože nový snapshot vznikl ze stavu PO opravě, stal se
     * referencí a rozdíl proti tomu, co se za období SKUTEČNĚ odeslalo, zmizel. Kontrola,
     * kterou lze umlčet tím, že se spustí znovu, není kontrola.
     *
     * Pořadí je proto dané důkazní silou, ne časem:
     *   1. DOLOŽENÉ PODÁNÍ (`submitted`/`accepted`) — přesně jak to dělají DPH a KH
     *      ({@see findLatestForPeriod()}), kterým jiný než podaný snapshot za referenci
     *      neprojde vůbec. Z nich poslední: opravné/dodatečné tvrzení referenci posouvá
     *      právem.
     *   2. Není-li žádné, PRVNÍ POUŽITELNÉ STAŽENÍ období (`downloaded`, nejstarší, které
     *      prošlo XSD) — první podoba výkazu, která opustila systém a dala se podat, a tedy
     *      nejbližší tomu, co drží správce daně. Další stažení už referencí nepohne; kdo
     *      chce referenci posunout legitimně, označí skutečně podaný snapshot přes
     *      {@see markSubmitted()}.
     * Pouhé `generated` (vygenerováno k náhledu) se za referenci nebere NIKDY — nic
     * neopustilo systém, takže není proti čemu se poměřovat.
     *
     * Na `validation_status` se tady — na rozdíl od {@see findLatestForPeriod()} — NEfiltruje.
     * Tam jde o daňový řetězec, do kterého nevalidní výkaz nepatří; tady jde o otázku „co
     * jsme odeslali", a na tu je uživatelovo doložené podání silnější odpověď než verdikt
     * našeho XSD (které může být zastaralé). U pouhých stažení se nevalidní snapshot aspoň
     * zařadí ZA platné. Slepá rekonciliace je horší než rekonciliace nad horším podkladem.
     *
     * @return array<string,mixed>|null
     */
    public function findLatestArchivedForPeriod(
        int $supplierId,
        string $formCode,
        int $year,
        ?int $month,
        ?int $quarter,
    ): ?array {
        $periodSql = $month !== null
            ? 'period_month = ? AND period_quarter IS NULL'
            : 'period_month IS NULL AND period_quarter = ?';
        $params = [$supplierId, $formCode, $year, $month !== null ? $month : $quarter];

        // 1) Doložené podání — poslední z nich.
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM tax_submissions
              WHERE supplier_id = ? AND form_code = ? AND period_year = ?
                AND {$periodSql}
                AND status IN ('submitted','accepted')
           ORDER BY submitted_at DESC, generated_at DESC, id DESC
              LIMIT 1"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if ($row !== false) {
            return $this->normalize($row);
        }

        // 2) Jinak PRVNÍ stažení — ASC, ať ho opakované stažení nepřepíše.
        $stmt = $this->db->pdo()->prepare(
            "SELECT * FROM tax_submissions
              WHERE supplier_id = ? AND form_code = ? AND period_year = ?
                AND {$periodSql}
                AND status = 'downloaded'
           ORDER BY (validation_status = 'failed') ASC, generated_at ASC, id ASC
              LIMIT 1"
        );
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);

        return $row !== false ? $this->normalize($row) : null;
    }

    /**
     * Seznam archivovaných snapshotů JEDNOHO druhu výkazu (bez `xml_content`).
     *
     * Bez tohohle filtru by se stránka OSS musela ptát na celý archiv a druh výkazu
     * dofiltrovat v PHP — u firmy, která podává DPH i KH měsíčně, by přitom limit
     * seznamu utnul OSS podání dřív, než se k němu dojde.
     *
     * @return list<array<string,mixed>>
     */
    public function listForForm(int $supplierId, string $formCode, int $limit = 100): array
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id, supplier_id, form_code, period_year, period_month, period_quarter, form_variant,
                    xml_size_bytes, xml_sha256, validation_status,
                    status, submitted_at, submission_ref, submitted_by,
                    validation_errors, summary_json, generated_by, generated_at, notes
               FROM tax_submissions
              WHERE supplier_id = ? AND form_code = ?
           ORDER BY period_year DESC, period_quarter DESC, period_month DESC, generated_at DESC
              LIMIT ?"
        );
        $stmt->execute([$supplierId, $formCode, $limit]);
        return array_map(fn ($r) => $this->normalize($r), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Všechna DODATEČNÁ přiznání (druhy D/E) téhož období, chronologicky (generated_at ASC) —
     * pro rekonstrukci kumulativní „poslední známé daně" u 2.+ dodatečného přiznání (C7').
     * Vrací i `xml_content` (nese ROZDÍLY oproti předchozímu stavu). Vynechává neplatná
     * (`validation_status = 'failed'`).
     *
     * @return list<array<string,mixed>>
     */
    public function findAmendmentsForPeriod(
        int $supplierId,
        string $formCode,
        int $year,
        ?int $month,
        ?int $quarter,
    ): array {
        return $this->findFiledChainForPeriod($supplierId, $formCode, $year, $month, $quarter, ['D', 'E']);
    }

    /**
     * PODANÁ podání jednoho období a vybraných druhů, CHRONOLOGICKY (vč. `xml_content`).
     *
     * Zobecnění {@see findAmendmentsForPeriod()}: dodatečné přiznání k DPH potřebuje řetězec
     * D/E, následné souhrnné hlášení řetězec R/N (jeho storno řádky se párují proti stavu,
     * který ve VIES vznikl řádným hlášením A VŠEMI předchozími následnými). Pravidlo je
     * u obou stejné — do řetězce patří jen prokazatelně podané a XSD-platné snapshoty.
     *
     * @param list<string> $variants
     * @return list<array<string,mixed>>
     */
    public function findFiledChainForPeriod(
        int $supplierId,
        string $formCode,
        int $year,
        ?int $month,
        ?int $quarter,
        array $variants,
    ): array {
        $variants = array_values(array_filter($variants, static fn ($v) => $v !== ''));
        if ($variants === []) {
            return [];
        }
        $periodSql = $month !== null
            ? 'period_month = ? AND period_quarter IS NULL'
            : 'period_month IS NULL AND period_quarter = ?';
        $ph = implode(',', array_fill(0, count($variants), '?'));
        // Audit §2.4: kumulativní řetězec staví jen na prokazatelně PODANÝCH snapshotech.
        // Přijetí EPO (`accepted`) jejich důkazní sílu dále zvyšuje.
        $sql =
            "SELECT * FROM tax_submissions
              WHERE supplier_id = ? AND form_code = ? AND period_year = ?
                AND {$periodSql}
                AND form_variant IN ({$ph})
                AND status IN ('submitted','accepted')
                AND validation_status <> 'failed'
           ORDER BY submitted_at ASC, generated_at ASC, id ASC";
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute(array_merge(
            [$supplierId, $formCode, $year, $month !== null ? $month : $quarter],
            $variants,
        ));
        return array_map(fn ($r) => $this->normalize($r), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * ŠPIČKA ŘETĚZCE „poslední známé daně" období — id posledního podaného dodatečného (D/E),
     * a když žádné není, id podaného řádného/opravného (B/O). Null, když období nemá základnu.
     *
     * K čemu to je: builder si při stavbě dodatečného uloží do summary
     * `reference_submission_id` = špičku, proti které diff počítal. Než se snapshot označí
     * jako podaný, musí špička být pořád tatáž — jinak by se do kumulativní základny
     * započetla delta, která už v řetězci je (typicky: XML se stáhne dvakrát a účetní
     * omylem označí jako podané oba snapshoty). Řádkový zámek chrání jeden řádek,
     * tenhle invariant celé období.
     */
    public function amendmentChainTipId(
        int $supplierId,
        string $formCode,
        int $year,
        ?int $month,
        ?int $quarter,
    ): ?int {
        $chain = $this->findAmendmentsForPeriod($supplierId, $formCode, $year, $month, $quarter);
        if ($chain !== []) {
            $last = $chain[count($chain) - 1];
            return (int) $last['id'];
        }
        $prior = $this->findLatestForPeriod($supplierId, $formCode, $year, $month, $quarter, ['B', 'O']);
        return $prior !== null ? (int) $prior['id'] : null;
    }

    /**
     * Posunula se od stavby dodatečného přiznání (D/E) špička řetězce „poslední známé daně"?
     * Null = podat lze; jinak dvojice očekávané a aktuální špičky. Platí jen pro dosud
     * nepodaný snapshot — u podaného je špičkou on sám. Jediné místo pravidla pro ruční
     * označení podání i pro odeslání datovou schránkou.
     *
     * @param array<string,mixed> $submission normalizovaný řádek z {@see find()}
     * @return array{expected:int,current:?int}|null
     */
    public function amendmentBaselineMoved(array $submission, int $supplierId): ?array
    {
        $variant = (string) ($submission['form_variant'] ?? '');
        $alreadyFiled = in_array((string) ($submission['status'] ?? ''), ['submitted', 'accepted'], true);
        if (!in_array($variant, ['D', 'E'], true) || $alreadyFiled) {
            return null;
        }
        $expectedTip = $submission['summary']['reference_submission_id'] ?? null;
        if ($expectedTip === null) {
            return null;
        }
        $currentTip = $this->amendmentChainTipId(
            $supplierId,
            (string) $submission['form_code'],
            (int) $submission['period_year'],
            $submission['period_month'] !== null ? (int) $submission['period_month'] : null,
            $submission['period_quarter'] !== null ? (int) $submission['period_quarter'] : null,
        );
        return (int) $expectedTip !== (int) $currentTip
            ? ['expected' => (int) $expectedTip, 'current' => $currentTip]
            : null;
    }

    /** Stavy životního cyklu snapshotu — hodnoty ENUM sloupce `tax_submissions.status`. */
    public const LIST_STATUSES = ['draft', 'generated', 'downloaded', 'submitted', 'accepted', 'rejected'];

    /**
     * Podmínky seznamu podání sdílené mezi stránkou, jejím součtem a souhrny.
     *
     * `allowed_form_codes` je licenční omezení, ne uživatelský filtr: bez licence
     * se ukazují jen bezplatné výkazy. Musí být tady v SQL, ne až v PHP nad
     * načtenou stránkou — jinak by stránkování vracelo krátké stránky a celkový
     * počet by lhal o tom, kolik toho uživatel vlastně uvidí.
     *
     * @param array<string,mixed> $filters
     * @return array{0:string,1:list<mixed>}
     */
    private function listConditions(int $supplierId, array $filters): array
    {
        // ⚠️ `t.supplier_id = ?` sem ZÁMĚRNĚ nepatří. Tenant predikát musí být
        // doslova v každém statementu, jinak ho `TenantPredicateTest` nevidí —
        // a brána, která se dá obejít interpolací pomocné metody, nechrání nic.
        $where = [];
        $params = [];

        $allowed = $filters['allowed_form_codes'] ?? null;
        if (is_array($allowed)) {
            if ($allowed === []) {
                return [' AND 0 = 1', []];
            }
            $where[] = 't.form_code IN (' . implode(',', array_fill(0, count($allowed), '?')) . ')';
            $params = array_merge($params, array_values($allowed));
        }

        // Rozsah obrazovky: mzdová vyúčtování mají vlastní místo pod Mzdami
        // a mezi daněmi se nepletou. Na rozdíl od `form_code` to není volba
        // uživatele, takže platí i pro dlaždice a nabídku filtru.
        $scopeIn = $filters['scope_form_codes'] ?? null;
        if (is_array($scopeIn) && $scopeIn !== []) {
            $where[] = 't.form_code IN (' . implode(',', array_fill(0, count($scopeIn), '?')) . ')';
            $params = array_merge($params, array_values($scopeIn));
        }
        $scopeOut = $filters['excluded_form_codes'] ?? null;
        if (is_array($scopeOut) && $scopeOut !== []) {
            $where[] = 't.form_code NOT IN (' . implode(',', array_fill(0, count($scopeOut), '?')) . ')';
            $params = array_merge($params, array_values($scopeOut));
        }

        if (isset($filters['submission_id'])) {
            $where[] = 't.id = ?';
            $params[] = (int) $filters['submission_id'];
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '') {
            $where[] = 't.status = ?';
            $params[] = $status;
        }

        $formCode = trim((string) ($filters['form_code'] ?? ''));
        if ($formCode !== '') {
            $where[] = 't.form_code = ?';
            $params[] = $formCode;
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            // Hledá se nad skutečnými sloupci, ne nad přeloženými popisky: kód výkazu
            // pokrývá i hledání „dph", rok pokrývá hledání podle období. Kdyby hledání
            // zůstalo v prohlížeči, prohledávalo by jen aktuální stránku.
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where[] = '(t.submission_ref LIKE ? OR t.xml_sha256 LIKE ? OR t.form_code LIKE ? '
                . "OR CAST(t.period_year AS CHAR) LIKE ?)";
            $params = array_merge($params, [$like, $like, $like, $like]);
        }

        return [$where === [] ? '' : ' AND ' . implode(' AND ', $where), $params];
    }

    /**
     * Stránka seznamu per tenant. Vrátí bez `xml_content` (jen metadata) pro list view.
     *
     * @param array<string,mixed> $filters submission_id|status|form_code|q|allowed_form_codes
     * @return list<array<string,mixed>>
     */
    public function list(int $supplierId, array $filters = [], int $limit = 50, int $offset = 0): array
    {
        [$whereSql, $params] = $this->listConditions($supplierId, $filters);
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        $stmt = $this->db->pdo()->prepare(
            "SELECT t.id, t.supplier_id, t.form_code, t.period_year, t.period_month, t.period_quarter,
                    t.form_variant, t.xml_size_bytes, t.xml_sha256, t.validation_status,
                    t.status, t.submitted_at, t.submission_ref, t.submitted_by,
                    t.validation_errors, t.summary_json, t.generated_by, t.generated_at, t.notes
               FROM tax_submissions t
              WHERE t.supplier_id = ?{$whereSql}
           ORDER BY t.generated_at DESC, t.id DESC
              LIMIT {$limit} OFFSET {$offset}"
        );
        $stmt->execute([$supplierId, ...$params]);
        return array_map(fn ($r) => $this->normalize($r), $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /**
     * Kolik řádků filtru odpovídá celkem — bez toho nejde vykreslit stránkování.
     *
     * @param array<string,mixed> $filters
     */
    public function countList(int $supplierId, array $filters = []): int
    {
        [$whereSql, $params] = $this->listConditions($supplierId, $filters);
        $stmt = $this->db->pdo()->prepare(
            "SELECT COUNT(*) FROM tax_submissions t WHERE t.supplier_id = ?{$whereSql}"
        );
        $stmt->execute([$supplierId, ...$params]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Souhrnné dlaždice nad CELÝM archivem, který uživatel vidí (tedy s licenčním
     * omezením, ale bez stavového/výkazového filtru a bez hledání).
     *
     * PROČ ne per stránka a ne per filtr: dlaždice jsou navigace, ne součet výpisu.
     * Počítat je z načtené stránky by po zavedení stránkování lhalo („2 problémy",
     * když jich je 30 o dvě stránky dál). Vázat je na filtr je stejně bezcenné —
     * po volbě „zamítnuté" by dlaždice „podáno" vždy ukazovala nulu. Uživatel se
     * z nich potřebuje dozvědět, co ho v archivu čeká, a teprve pak si to filtrem
     * najít; počet aktuálního výpisu říká `meta.total` u stránkování.
     *
     * @param array<string,mixed> $filters bere v potaz jen licenci a rozsah obrazovky
     * @return array{total:int,waiting:int,submitted:int,problems:int}
     */
    public function listStats(int $supplierId, array $filters = []): array
    {
        [$whereSql, $params] = $this->listConditions($supplierId, self::scopeOnly($filters));
        $stmt = $this->db->pdo()->prepare(
            "SELECT
                COUNT(*) AS total,
                SUM(t.status IN ('submitted','accepted')) AS submitted,
                SUM(
                    t.status NOT IN ('submitted','accepted')
                    AND (SELECT a.status
                           FROM tax_submission_attempts a
                          WHERE a.supplier_id = t.supplier_id AND a.tax_submission_id = t.id
                       ORDER BY a.id DESC
                          LIMIT 1) = 'awaiting_confirmation'
                ) AS waiting,
                SUM(
                    t.validation_status = 'failed'
                    OR EXISTS (SELECT 1 FROM tax_submission_attempts a
                                WHERE a.supplier_id = t.supplier_id AND a.tax_submission_id = t.id
                                  AND a.status = 'failed')
                    OR EXISTS (SELECT 1
                                 FROM tax_submission_artifacts ar
                                 JOIN documents d ON d.id = ar.document_id AND d.deleted_at IS NULL
                                WHERE ar.supplier_id = t.supplier_id AND ar.tax_submission_id = t.id
                                  AND ar.verification_status = 'invalid')
                ) AS problems
               FROM tax_submissions t
              WHERE t.supplier_id = ?{$whereSql}"
        );
        $stmt->execute([$supplierId, ...$params]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        return [
            'total'     => (int) ($row['total'] ?? 0),
            'waiting'   => (int) ($row['waiting'] ?? 0),
            'submitted' => (int) ($row['submitted'] ?? 0),
            'problems'  => (int) ($row['problems'] ?? 0),
        ];
    }

    /**
     * Kódy výkazů, které archiv skutečně obsahuje — nabídka filtru se nesmí
     * odvozovat z načtené stránky, jinak by po stránkování zmizely volby.
     *
     * @param array<string,mixed> $filters bere v potaz jen licenci a rozsah obrazovky
     * @return list<string>
     */
    public function listFormCodes(int $supplierId, array $filters = []): array
    {
        [$whereSql, $params] = $this->listConditions($supplierId, self::scopeOnly($filters));
        $stmt = $this->db->pdo()->prepare(
            "SELECT DISTINCT t.form_code FROM tax_submissions t"
            . " WHERE t.supplier_id = ?{$whereSql} ORDER BY t.form_code"
        );
        $stmt->execute([$supplierId, ...$params]);
        return array_map(static fn ($v): string => (string) $v, $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: []);
    }

    /**
     * Jen omezení, která nejsou uživatelským filtrem: licence a rozsah obrazovky.
     *
     * @param array<string,mixed> $filters
     * @return array<string,mixed>
     */
    private static function scopeOnly(array $filters): array
    {
        return [
            'allowed_form_codes' => $filters['allowed_form_codes'] ?? null,
            'scope_form_codes' => $filters['scope_form_codes'] ?? null,
            'excluded_form_codes' => $filters['excluded_form_codes'] ?? null,
        ];
    }

    public function find(int $id, int $supplierId): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT * FROM tax_submissions WHERE id = ? AND supplier_id = ?'
        );
        $stmt->execute([$id, $supplierId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row !== false ? $this->normalize($row) : null;
    }

    /**
     * Smazat archivovaný snapshot. Co OPUSTILO systém, se smazat nedá.
     *
     * Archiv je write-once vůči odeslanému výkazu: `xml_content` ani částky v `summary_json` nikdo
     * nepřepisuje (nová podoba období = nový řádek) a doložené podání (`submitted`/
     * `accepted`) navíc nejde ani zahodit — je to důkaz pro správce daně, základna
     * opravného tvrzení a reference rekonciliace zároveň. Smazatelné zůstává jen to, co
     * se nikam neodeslalo (`draft`, `generated`) nebo bylo odmítnuto (`rejected`).
     * Stažené (`downloaded`) se drží taky: je to jediná reference, kterou u OSS máme.
     */
    public function delete(int $id, int $supplierId): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "DELETE FROM tax_submissions
              WHERE id = ? AND supplier_id = ?
                AND status NOT IN ('downloaded','submitted','accepted')"
        );
        $stmt->execute([$id, $supplierId]);
        return $stmt->rowCount() > 0;
    }

    private function normalize(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['supplier_id'] = (int) $row['supplier_id'];
        $row['period_year'] = (int) $row['period_year'];
        $row['period_month'] = $row['period_month'] !== null ? (int) $row['period_month'] : null;
        $row['period_quarter'] = $row['period_quarter'] !== null ? (int) $row['period_quarter'] : null;
        if (isset($row['form_variant'])) {
            $row['form_variant'] = (string) $row['form_variant'];
        }
        if (array_key_exists('submitted_by', $row)) {
            $row['submitted_by'] = $row['submitted_by'] !== null ? (int) $row['submitted_by'] : null;
        }
        $row['xml_size_bytes'] = (int) $row['xml_size_bytes'];
        if (isset($row['summary_json']) && $row['summary_json'] !== null) {
            $row['summary'] = json_decode((string) $row['summary_json'], true) ?: null;
            unset($row['summary_json']);
        }
        if (isset($row['validation_errors']) && $row['validation_errors'] !== null) {
            $row['validation_errors'] = json_decode((string) $row['validation_errors'], true) ?: [];
        } else {
            $row['validation_errors'] = [];
        }
        return $row;
    }
}
