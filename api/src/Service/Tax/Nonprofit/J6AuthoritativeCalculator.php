<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AssessmentDecisionProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6AuthoritativeSourceProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationHeader;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationReceipt;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CalculationSink;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CostCorrectionGuard;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6CostOrigins;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6ExternalSortQueue;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6FundingNoticeSink;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6LegacyProjectionSink;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6FundingResolver;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\J6WorkingStore;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\LegacyArrayJ6CalculationSink;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\LegacyArrayJ6DecisionProvider;
use MyInvoice\Service\Tax\Nonprofit\Authoritative\LegacyArrayJ6SourceProvider;
use MyInvoice\Service\Tax\Nonprofit\Snapshot\NonprofitTaxSnapshotHasher;

final class J6AuthoritativeCalculator
{
    public function __construct(private readonly Connection $db) {}

    /**
     * @param bool $newAssessment zadání nového posouzení (náhled a potvrzení): navíc ověří vstup podle {@see J6FundingResolver::assertOverlapInput()},
     *     {@see J6FundingResolver::assertResolvedOverlap()} a {@see J6FundingResolver::assertCapitalReversals()}.
     *     Opravy nákladů, na které se čerpá vazbou nebo modulem fondů, posoudí {@see J6CostCorrectionGuard} podle původu `$origins`.
     *     Přepočet uloženého posouzení ho nepoužije, mohlo vzniknout dřív, než pravidlo platilo. Výsledek na něm nezávisí.
     */
    public function calculate(J6AuthoritativeSourceProvider $sources, J6AssessmentDecisionProvider $decisions, J6CalculationSink $sink,
        ?string $expectedPreviewHash = null, bool $newAssessment = false, ?J6CostOrigins $origins = null): J6CalculationReceipt
    {
        $queues = [];
        $working = new J6WorkingStore($this->db->pdo());
        try {
            $sourceHeader = $sources->header();
            $assessment = $decisions->header();
            NonprofitTaxRules::assessment($assessment + ['activities' => [], 'decisions' => [], 'funding' => [],
                'funding_sources' => [], 'funding_costs' => []]);
            $decisionHash = hash_init('sha256');
            hash_update($decisionHash, "J6DECISIONINPUT2\0" . NonprofitTaxRules::canonicalJson($assessment) . "\0");
            foreach ($decisions->activityPages(500) as $page) {
                foreach ($page as $record) {
                    $id = (string) ($record['activity_kind_id'] ?? '');
                    $payload = $record['payload'] ?? null;
                    if ($id === '' || !is_array($payload)) NonprofitTaxRules::invalid('Číselník činností posouzení není jednoznačný.');
                    NonprofitTaxRules::assessment(['activities' => [$payload]]);
                    $recordHash = (string) ($record['record_hash'] ?? '');
                    $working->appendActivity($id, $payload, $recordHash);
                    self::updateInputHash($decisionHash, ['activity_kind_id' => $id, 'payload' => $payload,
                        'record_hash' => $recordHash]);
                }
            }
            $hasFunding = false;
            foreach ($decisions->fundingPoolPages(500) as $page) {
                foreach ($page as $record) {
                    $kind = (string) ($record['pool_kind'] ?? '');
                    $anchor = (string) ($record['anchor'] ?? '');
                    $payload = $record['payload'] ?? null;
                    if (!is_array($payload)) NonprofitTaxRules::invalid('Fond financování nemá strukturovaný podklad.');
                    NonprofitTaxRules::assessment([$kind === 'revenue' ? 'funding_sources' : 'funding_costs' => [$payload]]);
                    $recordHash = (string) ($record['record_hash'] ?? '');
                    $working->appendPool($kind, $anchor, $payload, $recordHash);
                    self::updateInputHash($decisionHash, ['pool_kind' => $kind, 'anchor' => $anchor,
                        'payload' => $payload, 'record_hash' => $recordHash]);
                    $hasFunding = true;
                }
            }
            foreach ($decisions->fundingMemberPages(500) as $page) {
                foreach ($page as $record) {
                    $kind = (string) ($record['pool_kind'] ?? '');
                    $anchor = (string) ($record['anchor'] ?? '');
                    $member = (string) ($record['member_id'] ?? '');
                    $working->appendMember($kind, $anchor, $member);
                    self::updateInputHash($decisionHash, ['pool_kind' => $kind, 'anchor' => $anchor, 'member_id' => $member]);
                    $hasFunding = true;
                }
            }
            foreach ($decisions->fundingLinkPages(500) as $page) {
                foreach ($page as $record) {
                    $sourceId = (string) ($record['source_id'] ?? '');
                    $costId = (string) ($record['cost_id'] ?? '');
                    $payload = $record['payload'] ?? null;
                    if (!is_array($payload)) NonprofitTaxRules::invalid('Vazba financování nemá strukturovaný podklad.');
                    NonprofitTaxRules::assessment(['funding' => [$payload + ['source_id' => $sourceId, 'cost_id' => $costId]]]);
                    $recordHash = (string) ($record['record_hash'] ?? '');
                    $working->appendLink($sourceId, $costId, $payload, $recordHash);
                    self::updateInputHash($decisionHash, ['source_id' => $sourceId, 'cost_id' => $costId,
                        'payload' => $payload, 'record_hash' => $recordHash]);
                    $hasFunding = true;
                }
            }
            $sourceQueue = $queues[] = new J6ExternalSortQueue();
            $decisionQueue = $queues[] = new J6ExternalSortQueue();
            $snapshotHasher = new NonprofitTaxSnapshotHasher();
            $snapshotRoot = $snapshotHasher->startRoot();
            $snapshotContent = $snapshotHasher->startContent();
            $snapshotOrdinal = $snapshotRows = $snapshotFindings = 0;
            $sourceHash = hash_init('sha256');
            hash_update($sourceHash, "J6SOURCEINPUT2\0" . NonprofitTaxRules::canonicalJson($sourceHeader->data) . "\0");
            foreach ($sources->pages(null, 500) as $page) {
                if ($page->rows !== [] || $page->findings !== []) {
                    $chunk = $snapshotHasher->chunk($snapshotOrdinal, $page);
                    $snapshotHasher->updateRoot($snapshotRoot, $chunk['descriptor']);
                    $snapshotHasher->updateContent($snapshotContent, $page->rows, $page->findings);
                    $snapshotRows += $chunk['descriptor']['row_count'];
                    $snapshotFindings += $chunk['descriptor']['finding_count'];
                    ++$snapshotOrdinal;
                }
                if ($page->findings !== []) NonprofitTaxRules::invalid('Zdrojový podklad obsahuje nevyřešená zjištění.');
                foreach ($page->rows as $row) {
                    $id = $row['id'] ?? null;
                    if (!is_string($id) || $id === '') NonprofitTaxRules::invalid('Zdrojový řádek nemá jednoznačný identifikátor.');
                    self::updateInputHash($sourceHash, $row);
                    $sourceQueue->append($id, $row);
                }
            }
            $snapshotRootHash = $snapshotHasher->finishRoot($snapshotRoot, $snapshotOrdinal);
            $snapshotInputHash = $snapshotHasher->contentInput($sourceHeader, $snapshotHasher->header($sourceHeader),
                $snapshotHasher->finishContent($snapshotContent), $snapshotRows, $snapshotFindings);
            if (!hash_equals($decisions->context()->sourceInputHash, $snapshotInputHash)) {
                throw new NonprofitTaxAssessmentException('nonprofit_tax_draft_changed',
                    'Koncept posouzení nebo jeho účetní podklad se změnil.', 409);
            }
            foreach ($decisions->decisionPages(500) as $page) {
                foreach ($page as $record) {
                    $id = $record['source_id'] ?? null;
                    if (!is_string($id) || $id === '' || !is_array($record['payload'] ?? null)) NonprofitTaxRules::invalid('Rozhodnutí nemá jednoznačný zdrojový řádek.');
                    // Jen obsah rozhodnutí jako u fondů a vazeb: odkaz na záznam uložený k období výsledek nemění a zmrazené rozhodnutí ho nenese.
                    self::updateInputHash($decisionHash, ['source_id' => $id, 'payload' => $record['payload'],
                        'record_hash' => (string) ($record['record_hash'] ?? '')]);
                    $decisionQueue->append($id, $record);
                }
            }
            if ($hasFunding) {
                foreach ($sources->fundingReferencePages(500) as $page) {
                    foreach ($page as $row) {
                        if (!is_array($row)) NonprofitTaxRules::invalid('Historický zdroj financování nemá strukturovaný podklad.');
                        self::updateInputHash($sourceHash, ['record_kind' => 'funding_reference', 'payload' => $row]);
                        $working->appendSource($row, false);
                    }
                }
                foreach ($sources->fundingHistoryPages(500) as $page) {
                    foreach ($page as $row) {
                        if (!is_array($row)) NonprofitTaxRules::invalid('Historie čerpání nemá strukturovaný podklad.');
                        self::updateInputHash($sourceHash, ['record_kind' => 'funding_history', 'payload' => $row]);
                        $working->appendHistory($row);
                    }
                }
            }
            $sourceInputHash = hash_final($sourceHash);
            $decisionInputHash = hash_final($decisionHash);
            $calculationInputHash = NonprofitTaxRules::hash(['domain' => 'J6CALCINPUT2', 'ruleset' => NonprofitTaxRules::VERSION,
                'source_input_hash' => $sourceInputHash, 'decision_input_hash' => $decisionInputHash]);
            $header = new J6CalculationHeader($sourceHeader->data['supplier_id'], $sourceHeader->data['period_id'],
                NonprofitTaxRules::VERSION, $sourceInputHash, $decisionInputHash, $calculationInputHash,
                $sources->context()->sourceManifestId, null, $assessment, $snapshotInputHash,
                $hasFunding ? $working->relevantFundingHash() : null);
            if ($expectedPreviewHash !== null && !hash_equals($expectedPreviewHash, $header->previewHash())) {
                throw NonprofitTaxAssessmentException::previewChanged();
            }
            $sink->begin($header);

            foreach ($working->fundingReferenceEvidencePages(500) as $page) $sink->appendFundingReferencePage($page);
            foreach ($working->fundingHistoryEvidencePages(500) as $page) $sink->appendFundingHistoryPage($page);

            $decisionRecordCount = 0;
            $activityDecisionPage = [];
            foreach ($working->activities() as $activity) {
                $activityId = $activity['activity_kind_id'];
                $activityPayload = $activity['payload'];
                $activityDecisionPage[] = ['record_kind' => 'activity', 'activity_kind_id' => $activityId,
                    'payload' => $activityPayload, 'decision_record_hash' => $activity['record_hash']];
                ++$decisionRecordCount;
                if (count($activityDecisionPage) === 500) {
                    $sink->appendDecisionPage($activityDecisionPage);
                    $activityDecisionPage = [];
                }
            }
            if ($activityDecisionPage !== []) $sink->appendDecisionPage($activityDecisionPage);

            $manual = array_key_exists('method', $assessment);
            $profile = $manual ? NonprofitTaxRules::documentedProfile($assessment, $sourceHeader->data['period'])
                : NonprofitTaxRules::profile($assessment['profile'] ?? [], $sourceHeader->data['period']);
            $assertedProfile = $manual ? ($assessment['profile']['entity_kind'] ?? 'documented') : $profile;
            if (isset($sourceHeader->data['legal_profile']) && ($sourceHeader->data['legal_profile']['profile']['kind'] ?? null) !== $assertedProfile) {
                NonprofitTaxRules::invalid('Postavení posouzení musí souhlasit s potvrzeným právním profilem období.');
            }
            if (($sourceHeader->data['svj_module_proof'] ?? []) !== [] && $assertedProfile !== 'svj') {
                NonprofitTaxRules::invalid('Potvrzený profil SVJ nelze posuzovat jako veřejně prospěšného poplatníka.');
            }

            $classified = $queues[] = new J6ExternalSortQueue();
            $receipts = $queues[] = new J6ExternalSortQueue();
            $exemptFunded = [];
            // Čerpání modulu fondů, jehož režim určí roční test činnosti (čerpání => [náklad, částka, skupina]): krátí náklad
            // ve stejném pořadí jako přímý dar v testu (J6FundingResolver::deferCapitalReleases()).
            $pendingFunded = [];
            // Zúčtování neosvobozeného daru mimo majetek převezme výsledek ročního testu činnosti roku přijetí. Je-li přijetí
            // v tomtéž posouzení v testu (`pending`), převezme ho výpočet sám po vyřešení testu ({@see takeOverReceiptTest()}):
            // zúčtování => [přijetí, uvedený výsledek, krácený náklad, částka]; přijetí v testu => skupina činnosti.
            $releaseTests = [];
            $pendingReceipts = [];
            $reversed = false;
            $sourceRows = $sourceQueue->records();
            $decisionRows = $decisionQueue->records();
            $sourceRows->rewind();
            $decisionRows->rewind();
            $decisionPage = [];
            $count = 0;
            $previousId = null;
            while ($sourceRows->valid() || $decisionRows->valid()) {
                if (!$sourceRows->valid() || !$decisionRows->valid()) NonprofitTaxRules::invalid('Počet zdrojových řádků a rozhodnutí se neshoduje.');
                $source = $sourceRows->current();
                $decisionRecord = $decisionRows->current();
                $sourceId = (string) ($source['id'] ?? '');
                $decisionId = (string) ($decisionRecord['source_id'] ?? '');
                if ($sourceId === '' || $sourceId !== $decisionId || $sourceId === $previousId) {
                    NonprofitTaxRules::invalid('Každý zdrojový řádek musí mít právě jedno vlastní posouzení.');
                }
                $decision = $decisionRecord['payload'];
                // Neúplné rozhodnutí tohoto řádku je chyba řádku: odpověď nese jeho source_id (pravidla v NonprofitTaxRules
                // o řádku nevědí), chyba pole navíc cestu pole pro editor. Chyby celku a vazeb čerpání na náklad vznikají mimo.
                $row = NonprofitTaxAssessmentException::atSource($sourceId, static fn (): array => self::classifyRow($source, $decision, $profile,
                    $manual, $assertedProfile, static fn (string $kind): ?array => $working->activity($kind)));
                if (!$hasFunding && $row['kind'] === 'revenue' && $row['amount_cents'] < 0 && !isset($row['fund_release'])
                    && in_array($decision['title'] ?? null, NonprofitTaxRules::FUNDING_SOURCE_TITLES, true)
                    && $sources->context()->currentRead) {
                    throw NonprofitTaxAssessmentException::unlinkedFundingCorrection($sourceId, false);
                }
                if ($row['kind'] === 'receipt' && $row['classification']['regime'] === 'pending') $pendingReceipts[(string) $row['id']] = (string) $row['group'];
                if (!in_array($source['kind'] ?? null, ['receipt', 'fund_decrease'], true)) {
                    $reversed = $reversed || NonprofitTaxRules::capitalReversal($source);
                    $release = $source['fund_release'] ?? null;
                    $cost = null;
                    // § 25 odst. 1 písm. i): náklad hrazený z daru nebo dotace osvobozené či mimo předmět daně (stejné
                    // režimy i tituly jako u financování nákladů) je v rozsahu čerpání nedaňový; fond ze zisku ne. U VPP
                    // se nepoužije na prostředky z kapitálového dovybavení.
                    if (is_array($release) && ($release['mode'] ?? null) === 'capital' && $release['cost_line_id'] !== null
                        && NonprofitTaxRules::fundReleaseSourceRestrictsCost($decision['title'] ?? null)
                        && !(($release['capital_endowment'] ?? false) === true && in_array($manual ? $assertedProfile : $profile, ['narrow_vpp', 'broad_vpp'], true))) {
                        $cost = 'line:' . $release['cost_line_id'];
                    }
                    $receiptTest = self::receiptTestReference($source, $decision);
                    if ($receiptTest !== null) {
                        $releaseTests[(string) $row['id']] = $receiptTest + ['cost' => $cost, 'amount' => $row['amount_cents'],
                            'restricted' => $cost !== null && NonprofitTaxRules::restrictsFundedCost($row['classification']['regime'])];
                    }
                    if ($cost !== null) {
                        if (NonprofitTaxRules::restrictsFundedCost($row['classification']['regime'])) {
                            $exemptFunded[$cost] = ($exemptFunded[$cost] ?? 0) + $row['amount_cents'];
                        } elseif ($row['classification']['regime'] === 'pending') {
                            $pendingFunded[(string) $row['id']] = ['cost' => $cost, 'amount' => $row['amount_cents'], 'group' => (string) $row['group']];
                        }
                    }
                }
                $row['_source_row_hash'] = NonprofitTaxRules::hash(['domain' => 'J6SOURCE2', 'row' => $source]);
                $row['_decision_record_hash'] = (string) ($decisionRecord['record_hash'] ?? NonprofitTaxRules::hash($decisionRecord));
                if (in_array($row['kind'], ['receipt', 'fund_decrease'], true) && $row['classification']['regime'] !== 'pending') {
                    $receipts->append((string) $row['id'], $row);
                } else {
                    $working->appendSource($row, true);
                    $classified->append((string) $row['group'], $row);
                }
                $decisionPage[] = ['record_kind' => 'source', 'source_id' => $sourceId,
                    'decision_record_hash' => $row['_decision_record_hash'], 'payload' => $decision];
                if (count($decisionPage) === 500) {
                    $sink->appendDecisionPage($decisionPage);
                    $decisionPage = [];
                }
                ++$count;
                ++$decisionRecordCount;
                $previousId = $sourceId;
                $sourceRows->next();
                $decisionRows->next();
            }
            if ($decisionPage !== []) $sink->appendDecisionPage($decisionPage);

            // Zúčtování, jehož přijetí je v tomto posouzení v ročním testu: výsledek se převezme po vyřešení testu přijetí.
            // Roční test (§ 18a odst. 1 písm. a), odst. 3 ZDP) porovnává příjmy činnosti s výdaji vynaloženými „podle tohoto
            // zákona“, takže náklad hrazený darem mimo předmět daně se krátí před testem: hned, když je režim daru známý
            // nezávisle na tomto testu (přijetí v potvrzeném dřívějším roce, osvobozený dar), jinak podle pořadí činností.
            // Jedno pravidlo pořadí pro všechny cesty (sdílený kód J6FundingResolver::testDependentLinksSql()): zúčtování jako
            // zdroj financování nákladu (vazba financování), čerpání modulu fondů na náklad v testu i čerpání s přijetím v testu
            // ($pendingFunded níže) se chovají přesně jako přímý dar v testu. Náklad jiné činnosti se krátí před jejím testem
            // podle (převzatého) režimu zdroje, náklad téže činnosti přes podmíněné řešení kruhové závislosti s krácením v testu
            // (J6FundingResolver::deferReceiptTests(), deferCapitalReleases()); kruh bez jediného řešení je samostatné posouzení
            // jako u přímého daru. Po testu se krácení čerpáním uplatní na řádek nákladu (applyLateFunded) touž částkou.
            // Uvedený `receipt.regime` je jen tvrzení o výsledku testu, ověří se proti němu (takeOverReceiptTest) a pořadí
            // nemění, takže uvedený i neuvedený dávají týž výsledek.
            foreach ($releaseTests as $releaseId => $test) {
                if (!isset($pendingReceipts[$test['receipt']])) {
                    unset($releaseTests[$releaseId]);
                    continue;
                }
                $releaseTests[$releaseId]['group'] = $pendingReceipts[$test['receipt']];
                if ($test['restricted']) $exemptFunded[$test['cost']] -= $test['amount'];
                if ($test['cost'] !== null) $pendingFunded[$releaseId] = ['cost' => $test['cost'], 'amount' => $test['amount'],
                    'group' => $pendingReceipts[$test['receipt']]];
            }
            unset($pendingReceipts);
            $resolver = new J6FundingResolver($working);
            // Storno čerpání posouzené jinak než čerpání mění základ i bez financování, nové posouzení proto shodu ověří vždy.
            $checkReversals = $newAssessment && $reversed;
            if ($hasFunding || $pendingFunded !== [] || $checkReversals) {
                // Zúčtování s přijetím v ročním testu: jako zdroj financování krátí náklad až podle převzatého výsledku.
                $resolver->deferReceiptTests(array_map(static fn (array $test): string => $test['receipt'], $releaseTests));
                // Před krácením nákladů: neshodné storno by jinak skončilo chybou, že čerpání přesahuje náklad.
                if ($checkReversals) $resolver->assertCapitalReversals();
            }

            // § 25 odst. 1 písm. i): náklad, ke kterému modul fondů čerpal osvobozený dar, je v rozsahu čerpání
            // nedaňový. Čerpání patří vždy do období nákladu (CapitalService), náklad je tedy v tomto posouzení.
            // Řízené storno čerpání (výnos se záporným znaménkem) je ve stejném období: stornované čerpání náklad nekryje.
            // Chyby vazby čerpání fondu na náklad (zde, applyLateFunded, exemptFundedCost) patří k vazbě zdroj–náklad,
            // ne k jednomu zpracovanému řádku: source_id záměrně nenesou (příčina je v modulu fondů, náklad nemusí být v podkladu).
            $restrictedCosts = [];
            foreach ($exemptFunded as $costId => $funded) {
                if ($funded === 0) {
                    unset($exemptFunded[$costId]);
                    continue;
                }
                $cost = $working->currentSource($costId);
                if ($cost === null || $cost['kind'] !== 'expense') NonprofitTaxRules::invalid('Náklad hrazený z osvobozeného daru z fondu není součástí posouzení.');
                $restrictedCosts[$costId] = $cost;
                $working->replaceCurrentSource(self::exemptFundedCost($cost, $funded));
            }

            // Čerpání modulu fondů v testu krátí náklad podle pořadí činností (hrany a kruhy J6FundingResolver), proto jde
            // výpočtem resolveru i bez financování. Krácení se v testu počítá z nákladu bez čerpání známého předem.
            $capitalReleases = $pendingByCost = $capitalCosts = [];
            foreach ($pendingFunded as $releaseId => $pending) {
                $cost = $capitalCosts[$pending['cost']] ??= $working->currentSource($pending['cost']);
                if ($cost === null || $cost['kind'] !== 'expense') continue;
                $capitalReleases[$releaseId] = ['cost' => $pending['cost'], 'amount' => $pending['amount'],
                    'base' => $cost['amount_cents'] - (int) ($cost['fund_exempt_cents'] ?? 0)];
                $pendingByCost[$pending['cost']] = ($pendingByCost[$pending['cost']] ?? 0) + $pending['amount'];
            }
            // Čerpání nad náklad odmítne výpočet hned, nezávisle na výsledku testu: v kruhové závislosti by jinak podle
            // předpokladu dalo samostatné posouzení místo téže chyby jako mimo kruh (exemptFundedCost po testu).
            foreach ($pendingByCost as $costId => $funded) {
                if ($funded === 0) continue;
                $cost = $capitalCosts[$costId];
                self::exemptFundedCost($cost, (int) ($cost['fund_exempt_cents'] ?? 0) + $funded);
            }
            $corrections = new J6CostCorrectionGuard($working, $origins);
            if ($hasFunding || $pendingFunded !== []) {
                $fundingDecisionPage = [];
                foreach ($working->fundingDecisionRecords() as $record) {
                    $fundingDecisionPage[] = $record;
                    ++$decisionRecordCount;
                    if (count($fundingDecisionPage) === 500) {
                        $sink->appendDecisionPage($fundingDecisionPage);
                        $fundingDecisionPage = [];
                    }
                }
                if ($fundingDecisionPage !== []) $sink->appendDecisionPage($fundingDecisionPage);

                $resolver->deferCapitalReleases($capitalReleases);
                $resolver->prepare($hasFunding);
                if ($newAssessment && $hasFunding) {
                    $corrections->assertNoEarlierCorrections();
                    $resolver->assertOverlapInput();
                }
                $groupCount = $resolver->resolveActivities($newAssessment && $hasFunding ? static function () use ($resolver, $corrections, $sink): void {
                    $resolver->assertResolvedOverlap();
                    foreach ($corrections->assertCorrectedCosts() as $code => $rows) self::noteCorrections($sink, $code, $rows);
                } : null);
                $lateFunded = [];
                // Zúčtování po testu nese převzatý režim přijetí (J6FundingResolver::deferReceiptTests()).
                $resolved = $resolver->resolvedRegimes(array_values(array_unique([...array_keys($pendingFunded), ...array_column($releaseTests, 'receipt')])));
                foreach ($pendingFunded as $releaseId => $pending) {
                    $regime = $resolved[$releaseId] ?? throw new \UnexpectedValueException('J6 activity result is missing.');
                    if (NonprofitTaxRules::restrictsFundedCost($regime)) self::addLateFunded($lateFunded, $pending);
                }
                if ($newAssessment && !$hasFunding) {
                    foreach ($lateFunded as $costId => $funded) if ($funded !== 0) $restrictedCosts[$costId] ??= $capitalCosts[$costId];
                    self::noteCorrections($sink, J6CostCorrectionGuard::BESIDE_CAPITAL, $corrections->besideCapital(array_values($restrictedCosts)));
                }
                if ($hasFunding && $sink instanceof J6FundingNoticeSink) $sink->noteZeroOverlaps($resolver->zeroOverlaps());
                if ($sink instanceof J6LegacyProjectionSink) {
                    $page = [];
                    foreach ($resolver->activityRows() as $activity) {
                        $page[] = $activity;
                        if (count($page) === 500) { $sink->appendLegacyActivityPage($page); $page = []; }
                    }
                    if ($page !== []) $sink->appendLegacyActivityPage($page);
                    $page = [];
                    foreach ($resolver->externalAdjustmentRows() as $adjustment) {
                        $page[] = $adjustment;
                        if (count($page) === 500) { $sink->appendLegacyExternalAdjustmentPage($page); $page = []; }
                    }
                    if ($page !== []) $sink->appendLegacyExternalAdjustmentPage($page);
                }
                $resultPage = $coveragePage = [];
                $accounting = $excluded = $addedBack = 0;
                foreach ($resolver->finalRows() as $row) {
                    if (isset($releaseTests[$row['id']])) $row = self::takeOverReceiptTest($row, $releaseTests[$row['id']],
                        $resolved[$releaseTests[$row['id']]['receipt']] ?? null, $profile, $manual, $assertedProfile);
                    $row = self::applyLateFunded($row, $lateFunded);
                    [$result, $coverage, $accountingDelta, $excludedDelta, $addedBackDelta] = self::finishRow($row);
                    $accounting += $accountingDelta;
                    $excluded += $excludedDelta;
                    $addedBack += $addedBackDelta;
                    $resultPage[] = $result;
                    $coveragePage[] = $coverage;
                    if (count($resultPage) === 500) {
                        $sink->appendResultPage($resultPage);
                        $sink->appendCoveragePage($coveragePage);
                        $resultPage = $coveragePage = [];
                    }
                }
                self::assertLateFundedApplied($lateFunded);
                self::appendReceiptResults($receipts, $sink, $resultPage, $coveragePage);
                $usagePage = [];
                $usageCount = 0;
                foreach ($resolver->usageRows() as $usage) {
                    $usagePage[] = $usage;
                    ++$usageCount;
                    if (count($usagePage) === 500) {
                        $sink->appendFundingUsagePage($usagePage);
                        $usagePage = [];
                    }
                }
                if ($usagePage !== []) $sink->appendFundingUsagePage($usagePage);
                return $sink->complete(self::summary($profile, $manual, $count, $decisionRecordCount, $groupCount,
                    $usageCount, $accounting, $excluded, $addedBack));
            }

            if ($newAssessment) self::noteCorrections($sink, J6CostCorrectionGuard::BESIDE_CAPITAL, $corrections->besideCapital(array_values($restrictedCosts)));
            $rowsForResolution = $queues[] = new J6ExternalSortQueue();
            $groupsByActivity = $queues[] = new J6ExternalSortQueue();
            $group = null;
            $aggregate = null;
            foreach ($classified->records() as $row) {
                if (isset($exemptFunded[$row['id']])) $row = self::exemptFundedCost($row, $exemptFunded[$row['id']]);
                $rowsForResolution->append((string) $row['group'], $row);
                if ($row['classification']['regime'] !== 'pending') continue;
                if ($group !== $row['group']) {
                    if ($aggregate !== null) $groupsByActivity->append((string) $aggregate['activity_kind_id'], $aggregate);
                    $group = $row['group'];
                    $aggregate = ['group' => $group, 'activity_kind_id' => (string) $row['activity_kind_id'],
                        'cohort' => (string) ($row['decision']['cohort'] ?? ''), 'revenue_cents' => 0, 'cost_cents' => 0];
                }
                if ($row['kind'] !== 'expense') $aggregate['revenue_cents'] += $row['amount_cents'];
                else $aggregate['cost_cents'] += $row['deductible_cents'];
            }
            if ($aggregate !== null) $groupsByActivity->append((string) $aggregate['activity_kind_id'], $aggregate);

            $groupReplay = $queues[] = new J6ExternalSortQueue();
            $activityStates = $queues[] = new J6ExternalSortQueue();
            $activity = null;
            $positive = $nonpositive = false;
            foreach ($groupsByActivity->records() as $item) {
                if ($activity !== $item['activity_kind_id']) {
                    if ($activity !== null) $activityStates->append($activity, ['activity_kind_id' => $activity,
                        'mixed' => $positive && $nonpositive]);
                    $activity = $item['activity_kind_id'];
                    $positive = $nonpositive = false;
                }
                if ($item['cohort'] !== '') {
                    $item['revenue_cents'] > $item['cost_cents'] ? $positive = true : $nonpositive = true;
                }
                $groupReplay->append((string) $item['activity_kind_id'], $item);
            }
            if ($activity !== null) $activityStates->append($activity, ['activity_kind_id' => $activity,
                'mixed' => $positive && $nonpositive]);

            // Bez financování a bez čerpání modulu fondů v testu (to jde výpočtem resolveru výše).
            $resolutions = $queues[] = new J6ExternalSortQueue();
            // Výsledek testu skupin přijetí, jejichž výsledek převezme zúčtování v témže posouzení.
            $groupRegimes = [];
            $states = $activityStates->records();
            $states->rewind();
            $currentState = $states->valid() ? $states->current() : null;
            $groupCount = 0;
            $legacyActivityPage = [];
            foreach ($groupReplay->records() as $item) {
                while ($currentState !== null && strcmp($currentState['activity_kind_id'], $item['activity_kind_id']) < 0) {
                    $states->next();
                    $currentState = $states->valid() ? $states->current() : null;
                }
                if ($currentState === null || $currentState['activity_kind_id'] !== $item['activity_kind_id']) {
                    throw new \UnexpectedValueException('J6 activity state is missing.');
                }
                $out = $currentState['mixed'] ? $item['revenue_cents'] <= $item['cost_cents'] : $item['revenue_cents'] < $item['cost_cents'];
                $item['regime'] = $out ? 'out_of_scope' : 'subject';
                $groupRegimes[$item['group']] = $item['regime'];
                $item['contribution_cents'] = $out ? 0 : $item['revenue_cents'] - $item['cost_cents'];
                $resolutions->append((string) $item['group'], $item);
                if ($sink instanceof J6LegacyProjectionSink) {
                    $legacyActivityPage[] = $item;
                    if (count($legacyActivityPage) === 500) {
                        $sink->appendLegacyActivityPage($legacyActivityPage);
                        $legacyActivityPage = [];
                    }
                }
                ++$groupCount;
            }
            while ($states->valid()) $states->next();
            if ($legacyActivityPage !== []) $sink->appendLegacyActivityPage($legacyActivityPage);

            $finalRows = $queues[] = new J6ExternalSortQueue();
            $resolutionRows = $resolutions->records();
            $resolutionRows->rewind();
            $resolution = $resolutionRows->valid() ? $resolutionRows->current() : null;
            $accounting = $excluded = $addedBack = 0;
            foreach ($rowsForResolution->records() as $row) {
                if ($row['classification']['regime'] === 'pending') {
                    while ($resolution !== null && strcmp($resolution['group'], $row['group']) < 0) {
                        $resolutionRows->next();
                        $resolution = $resolutionRows->valid() ? $resolutionRows->current() : null;
                    }
                    if ($resolution === null || $resolution['group'] !== $row['group']) throw new \UnexpectedValueException('J6 activity resolution is missing.');
                    $row['classification']['regime'] = $resolution['regime'];
                    $row['classification']['method'] = $resolution['regime'] === 'subject' ? 'return' : 'none';
                    if ($row['kind'] === 'expense' && $resolution['regime'] === 'out_of_scope') $row['deductible_cents'] = 0;
                }
                if (isset($releaseTests[$row['id']])) $row = self::takeOverReceiptTest($row, $releaseTests[$row['id']],
                    $groupRegimes[$releaseTests[$row['id']]['group']] ?? null, $profile, $manual, $assertedProfile);
                $row['funded_excluded_cents'] = 0;
                [$result, $coverage, $accountingDelta, $excludedDelta, $addedBackDelta] = self::finishRow($row);
                $accounting += $accountingDelta;
                $excluded += $excludedDelta;
                $addedBack += $addedBackDelta;
                $finalRows->append((string) $row['id'], ['result' => $result, 'coverage' => $coverage]);
            }
            while ($resolutionRows->valid()) $resolutionRows->next();

            $resultPage = $coveragePage = [];
            foreach ($finalRows->records() as $pair) {
                $resultPage[] = $pair['result'];
                $coveragePage[] = $pair['coverage'];
                if (count($resultPage) === 500) {
                    $sink->appendResultPage($resultPage);
                    $sink->appendCoveragePage($coveragePage);
                    $resultPage = $coveragePage = [];
                }
            }
            self::appendReceiptResults($receipts, $sink, $resultPage, $coveragePage);
            return $sink->complete(self::summary($profile, $manual, $count, $decisionRecordCount, $groupCount,
                0, $accounting, $excluded, $addedBack));
        } catch (\Throwable $failure) {
            $sink->abort();
            throw $failure;
        } finally {
            unset($sourceRows, $decisionRows, $states, $resolutionRows);
            foreach ($queues as $queue) $queue->closeAndDelete();
            $working->closeAndDelete();
        }
    }

    private static function updateInputHash(\HashContext $context, array $record): void
    {
        $json = NonprofitTaxRules::canonicalJson($record);
        hash_update($context, pack('N', strlen($json)) . $json);
    }

    /**
     * Výsledky přijetí na fond (mimo výsledek hospodaření, souhrn J6 nemění) za ostatními řádky; přičtení
     * podle § 23 odst. 3 písm. a) bod 14 promítne do ř. 30 NonprofitDppoClassificationBridge.
     */
    private static function appendReceiptResults(J6ExternalSortQueue $receipts, J6CalculationSink $sink, array $resultPage, array $coveragePage): void
    {
        foreach ($receipts->records() as $row) {
            [$result, $coverage] = self::finishRow($row);
            $resultPage[] = $result;
            $coveragePage[] = $coverage;
            if (count($resultPage) === 500) {
                $sink->appendResultPage($resultPage);
                $sink->appendCoveragePage($coveragePage);
                $resultPage = $coveragePage = [];
            }
        }
        if ($resultPage !== []) {
            $sink->appendResultPage($resultPage);
            $sink->appendCoveragePage($coveragePage);
        }
    }

    /** @param array<string,mixed> $source zdrojový řádek druhu `receipt` */
    private static function classifyReceipt(array $source, array $decision, string $profile, bool $manual): array
    {
        if (!is_int($source['amount_cents'] ?? null)) NonprofitTaxRules::invalid('Částka zdroje musí být vyjádřena v celých haléřích.');
        NonprofitTaxRules::evidence($decision['evidence'] ?? null, 'evidence');
        // Pravidla čtou rozhodnutí bez prázdných polí (NonprofitTaxDecisionFields::normalize), řádek nese uložené rozhodnutí.
        $rules = NonprofitTaxDecisionFields::normalize($decision);
        if (isset($rules['facts']['receipt'])) NonprofitTaxRules::invalid('Odkaz na přijetí daru patří jen k zúčtování fondu.', 'facts.receipt');
        $classification = $manual ? NonprofitTaxRules::documentedReceipt($rules) : NonprofitTaxRules::receipt($profile, $rules);
        // Storno přijetí z dřívějšího roku nevstupuje do ročního testu činnosti tohoto roku (zkreslilo by ho); do ř. 30
        // se nepromítá (most) a opravuje se posouzení roku přijetí.
        if (($source['prior_period_reversal'] ?? false) === true && $classification['regime'] === 'pending') {
            $classification = ['regime' => 'subject', 'method' => 'unbooked_addition', 'legal_basis' => 'fund_prior_period_reversal'];
        }
        return $source + ['decision' => $decision, 'group' => 'receipt', 'deductible_cents' => 0, 'classification' => $classification];
    }

    /**
     * Odkaz zúčtování neosvobozeného daru mimo majetek na přijetí (výsledek ročního testu roku přijetí, `receipt.regime`):
     * přijetí a uvedený výsledek, nebo null u jiného řádku. Storno zúčtování z dřívějšího roku přebírá výsledek roku zúčtování.
     *
     * @return ?array{receipt:string, declared:?string}
     */
    public static function receiptTestReference(array $source, array $decision): ?array
    {
        $facts = NonprofitTaxDecisionFields::normalize($decision)['facts'] ?? null;
        $release = $source['fund_release'] ?? null;
        if (!is_array($release) || ($release['prior_period_reversal'] ?? false) === true || ($decision['title'] ?? null) !== 'gift' || !is_array($facts)
            || ($facts['claim_exemption'] ?? null) !== false || ($facts['asset_purpose'] ?? null) !== false
            || !is_array($facts['receipt'] ?? null) || !is_int($facts['receipt']['line_id'] ?? null)) {
            return null;
        }
        return ['receipt' => 'line:' . $facts['receipt']['line_id'],
            'declared' => is_string($facts['receipt']['regime'] ?? null) ? $facts['receipt']['regime'] : null];
    }

    /**
     * Zúčtování daru převezme vyřešený výsledek ročního testu přijetí v tomtéž posouzení (stejná pravidla jako s uvedeným
     * `receipt.regime`, NonprofitTaxRules::releasedGift). Uvedený jiný výsledek se odmítne.
     *
     * @param array{receipt:string, declared:?string} $test
     */
    private static function takeOverReceiptTest(array $row, array $test, ?string $regime, string $profile, bool $manual, string $assertedProfile): array
    {
        if (!in_array($regime, ['subject', 'out_of_scope'], true)) throw new \UnexpectedValueException('J6 activity result of fund receipt is missing.');
        return NonprofitTaxAssessmentException::atSource($row['id'] ?? null,
            static fn (): array => self::takeOverReceiptTestAt($row, $test, $regime, $profile, $manual, $assertedProfile));
    }

    private static function takeOverReceiptTestAt(array $row, array $test, string $regime, string $profile, bool $manual, string $assertedProfile): array
    {
        if ($test['declared'] !== null && $test['declared'] !== $regime) {
            NonprofitTaxRules::invalid('Výsledek ročního testu činnosti uvedený u zúčtování daru musí souhlasit s výsledkem testu jeho přijetí v tomto posouzení.', 'facts.receipt.regime');
        }
        $decision = NonprofitTaxDecisionFields::normalize($row['decision']);
        $decision['facts']['receipt']['regime'] = $regime;
        $row['classification'] = self::classifyDecision($row, $decision, $profile, $manual, $assertedProfile)['classification'];
        return $row;
    }

    /** @param array<string,int|null> $lateFunded náklad => čerpání; po použití null @param array{cost:string,amount:int} $pending */
    private static function addLateFunded(array &$lateFunded, array $pending): void
    {
        $lateFunded[$pending['cost']] = ($lateFunded[$pending['cost']] ?? 0) + $pending['amount'];
    }

    /**
     * Krácení nákladu podle čerpání, jehož režim určil až roční test činnosti; přičte se ke krácení známému předem.
     *
     * @param array<string,int|null> $lateFunded
     */
    private static function applyLateFunded(array $row, array &$lateFunded): array
    {
        $funded = $lateFunded[$row['id']] ?? null;
        if ($funded === null) return $row;
        $lateFunded[$row['id']] = null;
        if ($funded === 0) return $row;
        if ($row['kind'] !== 'expense') NonprofitTaxRules::invalid('Náklad hrazený z daru z fondu není součástí posouzení.');
        // Náklad mimo předmět daně je neuznatelný celý; krácení se jen zaznamená.
        if (($row['classification']['regime'] ?? null) === 'out_of_scope') {
            $row['fund_exempt_cents'] = (int) ($row['fund_exempt_cents'] ?? 0) + $funded;
            return $row;
        }
        // Financování nákladů už uznatelnou část snížilo o překryv (J6FundingResolver::finalRows). Krácení podle čerpání
        // se počítá ze stavu před financováním a financování se odečte znovu, stejně jako u krácení známého předem.
        $sign = $row['amount_cents'] <=> 0;
        $overlap = abs((int) ($row['funded_excluded_cents'] ?? 0));
        $row['deductible_cents'] += $sign * $overlap;
        $row = self::exemptFundedCost($row, (int) ($row['fund_exempt_cents'] ?? 0) + $funded);
        if (abs($row['deductible_cents']) < $overlap) NonprofitTaxRules::invalid('Čerpání daru z fondu a financování nákladu přesahují náklad, ke kterému patří.');
        $row['deductible_cents'] -= $sign * $overlap;
        return $row;
    }

    /** Starší náhled v celku upozornění nemá: účetnictví s modulem fondů odmítá celé (NonprofitTaxAssessmentService). */
    private static function noteCorrections(J6CalculationSink $sink, string $code, array $rows): void
    {
        if ($sink instanceof J6FundingNoticeSink) $sink->noteCorrections($code, $rows);
    }

    /** @param array<string,int|null> $lateFunded */
    private static function assertLateFundedApplied(array $lateFunded): void
    {
        foreach ($lateFunded as $funded) {
            if ($funded !== null && $funded !== 0) NonprofitTaxRules::invalid('Náklad hrazený z daru z fondu není součástí posouzení.');
        }
    }

    /**
     * Uznatelná část nákladu hrazeného z osvobozeného daru čerpaného z fondu (§ 25 odst. 1 písm. i)):
     * nejvýše částka nákladu bez čerpání, rozhodnutí účetního se jen zmenší.
     */
    private static function exemptFundedCost(array $row, int $funded): array
    {
        $amount = $row['amount_cents'];
        $remaining = $amount - $funded;
        if (($funded <=> 0) !== ($amount <=> 0) || ($remaining !== 0 && ($remaining <=> 0) !== ($amount <=> 0))) {
            NonprofitTaxRules::invalid('Čerpání daru z fondu přesahuje náklad, ke kterému patří.');
        }
        if (abs($row['deductible_cents']) > abs($remaining)) $row['deductible_cents'] = $remaining;
        $row['fund_exempt_cents'] = $funded;
        return $row;
    }

    private static function finishRow(array $row): array
    {
        $accounting = $excluded = $addedBack = 0;
        if ($row['kind'] === 'fund_decrease') {
            $row['adjustment_cents'] = 0;
        } elseif ($row['kind'] === 'receipt') {
            $row['adjustment_cents'] = 0;
            // Přijetí zahrnuté do ročního testu činnosti: zdanitelná činnost dar přičte (ř. 30).
            if ($row['classification']['method'] === 'return') $row['classification']['method'] = 'unbooked_addition';
        } elseif ($row['kind'] === 'revenue') {
            $accounting = $row['amount_cents'];
            $row['adjustment_cents'] = $row['classification']['regime'] !== 'subject'
                || in_array($row['classification']['method'], ['final_withholding', 'already_taxed'], true) ? -$row['amount_cents'] : 0;
            $excluded = -$row['adjustment_cents'];
        } else {
            $accounting = -$row['amount_cents'];
            $row['adjustment_cents'] = $row['amount_cents'] - $row['deductible_cents'];
            $addedBack = $row['adjustment_cents'];
        }
        $sourceRowHash = $row['_source_row_hash'] ?? null;
        $decisionRecordHash = $row['_decision_record_hash'] ?? null;
        if (!is_string($sourceRowHash) || !is_string($decisionRecordHash)) {
            throw new \UnexpectedValueException('J6 result row has no immutable source and decision binding.');
        }
        unset($row['_source_row_hash'], $row['_decision_record_hash']);
        $resultHash = NonprofitTaxRules::hash(['domain' => 'J6RESULT2', 'row' => $row]);
        $factHashes = [];
        foreach ($row['module_facts'] ?? [] as $schema => $fact) {
            $factHashes[$schema] = NonprofitTaxRules::hash(['domain' => 'J6FACT2', 'fact' => $fact]);
        }
        ksort($factHashes, SORT_STRING);
        $coverage = ['source_id' => $row['id'], 'source_line_id' => $row['line_id'] ?? null,
            'source_row_hash' => $sourceRowHash, 'decision_record_hash' => $decisionRecordHash,
            'result_row_hash' => $resultHash, 'module_fact_hashes' => $factHashes];
        $coverage['coverage_record_hash'] = NonprofitTaxRules::hash(['domain' => 'J6COVERAGE2', 'row' => $coverage]);
        $row['result_row_hash'] = $resultHash;
        return [$row, $coverage, $accounting, $excluded, $addedBack];
    }

    private static function summary(string $profile, bool $manual, int $sourceCount, int $decisionCount,
        int $groupCount, int $usageCount, int $accounting, int $excluded, int $addedBack): array
    {
        return ['schema' => 'nonprofit-j6-summary.v2', 'ruleset' => NonprofitTaxRules::VERSION,
            'profile' => $profile, 'assessment_method' => $manual ? 'documented_manual' : 'ruleset',
            'scope' => 'classification_bridge_before_general_adjustments', 'source_row_count' => $sourceCount,
            'decision_record_count' => $decisionCount, 'activity_group_count' => $groupCount,
            'funding_usage_count' => $usageCount, 'accounting_result_cents' => $accounting,
            'excluded_revenue_cents' => $excluded, 'cost_addbacks_cents' => $addedBack,
            'assessed_result_cents' => $accounting - $excluded + $addedBack,
            'external_adjustment_cents' => 0, 'dppo_supported' => false];
    }

    public function calculateLegacyArray(array $snapshot, array $assessment, bool $newAssessment = false, ?J6CostOrigins $origins = null): array
    {
        NonprofitTaxRules::assessment($assessment);
        $sources = new LegacyArrayJ6SourceProvider($snapshot);
        $context = $sources->context();
        $decisions = new LegacyArrayJ6DecisionProvider($assessment, $context->supplierId, $context->periodId, $sources->inputHash());
        $sourceOrder = $groupOrder = $poolOrder = [];
        foreach ((array) ($snapshot['sources'] ?? []) as $source) {
            $id = (string) ($source['id'] ?? '');
            $sourceOrder[] = $id;
            $decision = (array) (($assessment['decisions'] ?? [])[$id] ?? []);
            $groupOrder[] = (string) ($source['activity_kind_id'] ?? '') . ':' . (string) ($decision['cohort'] ?? '');
        }
        foreach ((array) ($assessment['funding_sources'] ?? []) as $pool) $poolOrder[] = (string) ($pool['anchor'] ?? '');
        foreach (array_merge((array) ($snapshot['sources'] ?? []), array_values((array) ($snapshot['funding_reference_sources'] ?? []))) as $source) {
            if (($source['kind'] ?? null) === 'revenue'
                && in_array($source['decision']['title'] ?? (($assessment['decisions'] ?? [])[$source['id']]['title'] ?? null),
                    NonprofitTaxRules::FUNDING_SOURCE_TITLES, true)) {
                $poolOrder[] = (string) ($source['id'] ?? '');
            }
        }
        $sink = new LegacyArrayJ6CalculationSink($assessment, $sourceOrder,
            array_values(array_unique($groupOrder)), array_values(array_unique($poolOrder)));
        $this->calculate($sources, $decisions, $sink, newAssessment: $newAssessment, origins: $origins);
        return $sink->result();
    }

    /**
     * Skupina ročního testu činnosti: druh činnosti zdroje a doložená cenová kohorta. Jediné místo pravidla
     * „řádek potřebuje doložený druh činnosti a kohortu“ (i pro dar přijatý na fond v ročním testu):
     * `$activities` = doložení z konceptu podle druhu, chybějící = nedoloženo. Chyby jsou chybami řádku
     * (source_id, pole), ne chybou serveru.
     */
    private static function activityGroup(array $source, array $decision, array $activities): string
    {
        $kind = (string) ($source['activity_kind_id'] ?? '');
        $id = (string) ($source['id'] ?? '');
        if ($kind === '') NonprofitTaxRules::invalidRow(match (true) {
            ($source['kind'] ?? null) === 'receipt' => 'Dar přijatý na fond v nepodnikatelské činnosti musí mít na řádku fondu druh činnosti.',
            default => 'Řádek nemá druh činnosti.',
        }, $id, 'activity_kind_id');
        if (!is_array($activities[$kind] ?? null)) NonprofitTaxRules::invalidRow('Druh činnosti řádku nemá v konceptu doložení.', $id, 'activity_kind_id');
        self::activityEvidence($activities[$kind]['evidence'] ?? null, 'Druh činnosti řádku nemá v konceptu průkazné doložení.', $id, 'activity_kind_id');
        $cohort = (string) ($decision['cohort'] ?? '');
        $declared = $activities[$kind]['cohorts'] ?? [];
        if ($declared !== []) {
            if ($cohort === '' || !array_key_exists($cohort, $declared)) NonprofitTaxRules::invalidRow('Zdroj nemá doloženou cenovou kohortu.', $id, 'cohort');
            self::activityEvidence($declared[$cohort], 'Cenová kohorta řádku nemá v konceptu průkazné doložení.', $id, 'cohort');
        } elseif ($cohort !== '') {
            NonprofitTaxRules::invalidRow('Cenová kohorta musí mít předem doložené podmínky.', $id, 'cohort');
        }
        return $kind . ':' . $cohort;
    }

    /** Doložení druhu činnosti nebo kohorty platí podle `NonprofitTaxRules::evidence`; chybějící je chybou řádku. */
    private static function activityEvidence(mixed $value, string $message, string $sourceId, string $field): void
    {
        try {
            NonprofitTaxRules::evidence($value);
        } catch (NonprofitTaxAssessmentException) {
            NonprofitTaxRules::invalidRow($message, $sourceId, $field);
        }
    }

    /**
     * Řádek podkladu s rozhodnutím: větev podle druhu řádku a skupina ročního testu činnosti ({@see activityGroup()}, kohorta)
     * jen tam, kde ji výpočet čte: výnos a náklad vždy, přijetí na fond jen v ročním testu (`pending`), úbytek fondu nikdy.
     * Jediné místo pro výpočet ({@see calculate()}) i pro kontrolu schématu rozhodnutí (NonprofitTaxDecisionSchema).
     *
     * @param callable(string): ?array $activity doložení druhu činnosti (`evidence`, `cohorts`), null = nedoloženo
     */
    public static function classifyRow(array $source, array $decision, string $profile, bool $manual, string $assertedProfile, callable $activity): array
    {
        if (($source['kind'] ?? null) === 'receipt') {
            // Přijetí na fond je mimo výsledek hospodaření: nevstupuje do financování a do činnosti jen
            // jako dar úzkého VPP v nepodnikatelské činnosti (roční test § 18a).
            $row = self::classifyReceipt($source, $decision, $profile, $manual);
            if ($row['classification']['regime'] === 'pending') {
                $activityKind = (string) ($source['activity_kind_id'] ?? '');
                $row['group'] = self::activityGroup($source, $decision, $activityKind === '' ? [] : [$activityKind => $activity($activityKind)]);
            }
            return $row;
        }
        if (($source['kind'] ?? null) === 'fund_decrease') {
            // Úbytek fondu je mimo výsledek hospodaření i činnost: výsledek jen nese rozhodnutí (vrácení daru
            // hlídá proti přijetí NonprofitGiftElectionGuard).
            if (!is_int($source['amount_cents'] ?? null)) NonprofitTaxRules::invalid('Částka zdroje musí být vyjádřena v celých haléřích.');
            // Záporný úbytek by strop přijetí zvětšil; oprava zápisu fondu patří do storna.
            if ($source['amount_cents'] <= 0) NonprofitTaxRules::invalid('Úbytek fondu se zápornou částkou je opravou zápisu: zaúčtujte ji stornem původního zápisu.');
            return $source + ['decision' => $decision, 'group' => 'receipt', 'deductible_cents' => 0,
                'classification' => NonprofitTaxRules::fundDecrease(NonprofitTaxDecisionFields::normalize($decision))];
        }
        $activityKind = (string) ($source['activity_kind_id'] ?? '');
        return self::classifySource($source, $decision, $activityKind === '' ? [] : [$activityKind => $activity($activityKind)], $profile, $manual, $assertedProfile);
    }

    public static function classifySource(array $source, array $decision, array $activities, string $profile, bool $manual, string $assertedProfile): array
    {
        NonprofitTaxRules::evidence($decision['evidence'] ?? null, 'evidence');
        if (!is_int($source['amount_cents'] ?? null)) NonprofitTaxRules::invalid('Částka zdroje musí být vyjádřena v celých haléřích.');
        $row = $source + ['decision' => $decision, 'group' => self::activityGroup($source, $decision, $activities)];
        $classified = self::classifyDecision($source, $decision, $profile, $manual, $assertedProfile);
        $row['classification'] = $classified['classification'];
        $row['deductible_cents'] = $classified['deductible_cents'];
        return $row;
    }

    /**
     * Zařazení řádku před ročním testem činnosti pro náhled obnovy konceptu (J6DraftRestorePlanner), který test nepočítá.
     * Zúčtování neosvobozeného daru mimo majetek ({@see receiptTestReference()}), jehož přijetí je v tomtéž posouzení
     * v ročním testu (`pending`), náhled označí jako `pending`: jeho zařazení závisí na výsledku testu přijetí. Do agregátu
     * testu zúčtování nevstupuje; výpočet ({@see calculate()}) převezme výsledek testu přijetí až po testu
     * ({@see takeOverReceiptTest()}), ať ho rozhodnutí uvádí, nebo ne. `pending` je tu jen označení, ne účast v testu.
     *
     * @param ?array{0: array<string,mixed>, 1: array<string,mixed>} $receipt řádek podkladu a rozhodnutí přijetí v tomtéž konceptu
     */
    public static function classifyDecisionBeforeTest(array $source, array $decision, string $profile, bool $manual, string $assertedProfile, ?array $receipt): array
    {
        $classified = self::classifyDecision($source, $decision, $profile, $manual, $assertedProfile);
        if ($receipt === null || self::receiptTestReference($source, $decision) === null) return $classified;
        try {
            $regime = self::classifyDecision($receipt[0], $receipt[1], $profile, $manual, $assertedProfile)['classification']['regime'];
        } catch (NonprofitTaxAssessmentException) {
            return $classified;
        }
        if ($regime !== 'pending') return $classified;
        $classified['classification'] = ['regime' => 'pending', 'method' => 'annual_activity_test', 'legal_basis' => 'zdp_18a_1a_3_19b_3'];
        return $classified;
    }

    /**
     * Režim, způsob zdanění a uznatelná část řádku podle rozhodnutí a postavení, bez doložení činnosti
     * a kohorty. Jediné místo pravidel pro výpočet i pro obnovu konceptu po změně postavení
     * (J6DraftRestorePlanner porovná výsledek pro staré a cílové postavení). Přijetí na fond a úbytek fondu
     * výpočet třídí ve vlastní větvi (mimo výsledek hospodaření); tady se klasifikují stejnými pravidly.
     *
     * @return array{classification: array, deductible_cents: int}
     */
    public static function classifyDecision(array $source, array $decision, string $profile, bool $manual, string $assertedProfile): array
    {
        $amount = $source['amount_cents'] ?? null;
        if (!is_int($amount)) NonprofitTaxRules::invalid('Částka zdroje musí být vyjádřena v celých haléřích.');
        $decision = NonprofitTaxDecisionFields::normalize($decision);
        // Větev podle druhu řádku: tutéž funkci čte editor konceptu (decision_kinds, NonprofitTaxDecisionSchema).
        $branch = NonprofitTaxRules::decisionBranch($source)['decision_kind'];
        if ($branch === 'receipt') {
            return ['classification' => self::classifyReceipt($source, $decision, $profile, $manual)['classification'], 'deductible_cents' => 0];
        }
        if ($branch === 'fund_decrease') {
            if ($amount <= 0) NonprofitTaxRules::invalid('Úbytek fondu se zápornou částkou je opravou zápisu: zaúčtujte ji stornem původního zápisu.');
            return ['classification' => NonprofitTaxRules::fundDecrease($decision), 'deductible_cents' => 0];
        }
        $row = [];
        if (in_array($branch, ['revenue', 'fund_release', 'svj_owner'], true)) {
            // Zúčtování daru z fondu přebírá rozhodnutí přijetí i při ruční metodě. Ruční zúčtování odkazuje
            // na řádek fondu u každého titulu (příděl ze zisku čerpá jiný zdroj než dar).
            $release = $branch === 'fund_release' ? $source['fund_release'] : null;
            if ($release !== null) {
                NonprofitTaxRules::fundReceipt(is_array($decision['facts'] ?? null) ? $decision['facts'] : [], $release);
            } elseif (isset($decision['facts']['receipt'])) {
                NonprofitTaxRules::invalid('Odkaz na přijetí daru patří jen k zúčtování fondu.', 'facts.receipt');
            }
            $released = ($decision['title'] ?? null) === 'gift' && is_array($release);
            $row['classification'] = $released ? NonprofitTaxRules::releasedGift($decision, $release, $profile, $manual)
                : ($manual ? NonprofitTaxRules::documentedClassification($decision, 'revenue') : NonprofitTaxRules::revenue($profile, $decision));
            if ($row['classification']['method'] === 'final_withholding') {
                $facts = $decision['facts'] ?? [];
                $gross = $facts['gross_interest_cents'] ?? null;
                $withheld = $facts['withholding_cents'] ?? null;
                // Obě částky platí za tento řádek: čistý úrok v jedné částce, nebo hrubý úrok a daň na samostatných řádcích.
                if (!is_int($gross) || !is_int($withheld) || $gross - $withheld !== $amount) {
                    NonprofitTaxRules::invalid('Částka řádku musí být hrubý úrok minus sražená daň na tomto řádku. Je-li daň na samostatném řádku, zadejte u úroku sraženou daň 0 a u řádku daně hrubý úrok 0.', 'facts.gross_interest_cents');
                }
                // Hrubý úrok 0 = řádek nese jen sraženou daň (záporný výnos), její storno je kladné.
                if ($gross !== 0 && (abs($withheld) > abs($gross) || $withheld * ($gross <=> 0) < 0)) {
                    NonprofitTaxRules::invalid('Sražená daň nesmí být vyšší než hrubý úrok a musí mít stejné znaménko. Je-li na řádku jen sražená daň, zadejte hrubý úrok 0.', 'facts.withholding_cents');
                }
            }
            $row['deductible_cents'] = 0;
        } elseif ($branch === 'expense') {
            $allowed = $decision['deductible_cents'] ?? null;
            if (!is_int($allowed) || abs($allowed) > abs($amount) || $allowed * ($amount <=> 0) < 0) NonprofitTaxRules::invalid('Uznatelná část nákladu musí odpovídat znaménku a rozsahu zdrojové částky.', 'deductible_cents');
            NonprofitTaxRules::evidence($decision['legal_basis'] ?? null, 'legal_basis');
            $zero = NonprofitTaxRules::deductibleZeroReason($source);
            if ($zero !== null && $allowed !== 0) NonprofitTaxRules::invalid($zero, 'deductible_cents');
            $title = $decision['title'] ?? '';
            if (!in_array($title, NonprofitTaxRules::EXPENSE_TITLES, true)) NonprofitTaxRules::invalid('Náklad nemá podporovaný účel.', 'title');
            if ($title === 'excluded_cost' && $allowed !== 0) NonprofitTaxRules::invalid('Vyloučený náklad nemůže být daňově uznatelný.', 'deductible_cents');
            if (!in_array($title, NonprofitTaxRules::decisionTitles($profile, $assertedProfile)['expense'], true)) NonprofitTaxRules::invalid('Výjimka nákladů na srážkové úroky vyžaduje veřejně prospěšného poplatníka.', 'title');
            $row['classification'] = $manual ? NonprofitTaxRules::documentedClassification($decision, 'expense')
                : ['regime' => $title === 'nonbusiness_cost' && $profile === 'narrow_vpp' ? 'pending' : 'subject',
                    'method' => 'cost', 'legal_basis' => $decision['legal_basis']];
            $row['deductible_cents'] = $allowed;
        } else {
            NonprofitTaxRules::invalid('Neznámý druh zdrojového řádku.');
        }
        $row['classification'] = NonprofitTaxRules::svjClassification($source, $decision, $row['classification'], $assertedProfile);
        return $row;
    }

    public function fundingIncomePools(array $result,array $snapshot,array $assessment):array
    {
        $rows=array_column($result['rows'],null,'id');
        return $this->pools($rows+($snapshot['funding_reference_sources']??[]),$assessment['funding_sources']??[],'revenue',$rows,($assessment['funding']??[])!==[]);
    }

    public function fundingCostPools(array $result,array $assessment):array
    {
        $rows=array_column($result['rows'],null,'id');
        return $this->pools($rows,$assessment['funding_costs']??[],'expense',$rows,($assessment['funding']??[])!==[]);
    }

    private function pools(array $catalog, array $declared, string $kind, array $currentRows, bool $hasFunding): array
    {
        $eligible = static fn (array $row): bool => $row['kind'] === $kind && ($kind === 'expense'
            || in_array($row['decision']['title'] ?? '', NonprofitTaxRules::FUNDING_SOURCE_TITLES, true));
        $owned = static fn (array $row): bool => $kind === 'expense' || NonprofitTaxRules::fundingSourceOwned($row);
        $pools = $claimed = [];
        foreach ($declared as $pool) {
            NonprofitTaxRules::evidence($pool['evidence'] ?? null);
            $anchor = $pool['anchor'] ?? null;
            $members = $pool['members'] ?? null;
            if (!is_string($anchor) || !is_array($members) || !array_is_list($members) || $members === []
                || !in_array($anchor, $members, true) || !isset($catalog[$anchor])
                || ($catalog[$anchor]['amount_cents'] <= 0 && ($kind !== 'expense' || array_any($members, static fn (mixed $id): bool => !is_string($id) || ($catalog[$id]['amount_cents'] ?? 0) >= 0)))) $this->review('Financování vyžaduje jednoznačný původní kladný řádek a doložené členy včetně oprav.');
            $base = $catalog[$anchor];
            $total = $deductible = 0;
            foreach ($members as $id) {
                if (!is_string($id) || !isset($catalog[$id]) || isset($claimed[$id]) || !$eligible($catalog[$id])) NonprofitTaxRules::invalid('Člen financování chybí, patří k jinému druhu nebo je použit opakovaně.');
                $row = $catalog[$id];
                if (!$owned($row)) NonprofitTaxRules::fundingSourceNotOwned();
                if (!isset($currentRows[$id]) && ($row['reference_current'] ?? false) !== true) $this->review('Historický zdroj financování nemá aktuálně ověřený účetní podklad.');
                if ($row['activity_kind_id'] !== $base['activity_kind_id'] || ($kind === 'revenue'
                    && ($row['decision']['title'] !== $base['decision']['title'] || $row['classification']['regime'] !== $base['classification']['regime']))) {
                    $this->review('Spojení zdrojů s odlišnou činností nebo právním režimem vyžaduje samostatné posouzení.');
                }
                $claimed[$id] = true;
                $total += $row['amount_cents'];
                $deductible += $row['deductible_cents'] ?? 0;
            }
            sort($members, SORT_STRING);
            $pools[$anchor] = ['id' => $anchor, 'members' => $members, 'amount_cents' => $total, 'deductible_cents' => $deductible,
                'classification' => $base['classification'], 'prior_period_review' => $pool['prior_period_review'] ?? null];
        }
        foreach ($currentRows as $id => $row) {
            if (!$eligible($row) || isset($claimed[$id])) continue;
            // Vrácení zdroje vyžaduje posouzení bez ohledu na původ zápisu; zdrojem bez vlastníka účetního toku jen není.
            if ($row['amount_cents'] < 0 && ($hasFunding || $kind === 'revenue') && !NonprofitTaxRules::capitalReversal($row)) $this->review('Vrácení zdroje nebo nákladu musí mít doloženou vazbu na původní řádek financování.');
            if ($row['amount_cents'] <= 0 || !$owned($row)) continue;
            $pools[$id] = ['id' => $id, 'members' => [$id], 'amount_cents' => $row['amount_cents'],
                'deductible_cents' => $row['deductible_cents'] ?? 0, 'classification' => $row['classification']];
        }
        return $pools;
    }

    private function review(string $message): never
    {
        throw new NonprofitTaxAssessmentException('nonprofit_tax_review_required', $message);
    }
}
