<?php

declare(strict_types=1);

namespace MyInvoice\Action\Report;

use MyInvoice\Http\Json;
use MyInvoice\Http\SupplierGuard;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Service\License\CommercialFeatureAccess;
use MyInvoice\Service\License\TaxSubmissionAccess;
use MyInvoice\Repository\TaxSubmissionEpoRepository;
use MyInvoice\Repository\TaxSubmissionRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\ClientTaxSubmissionPolicy;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\RetentionGuard;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\Epo\EpoSchemaCatalog;
use MyInvoice\Service\Payroll\TaxStatement\TaxStatementService;
use MyInvoice\Service\Pdf\TaxSubmissionPdfRenderer;
use MyInvoice\Service\Report\TaxSubmissionArchiver;
use MyInvoice\Service\Report\TaxSubmissionFilename;
use MyInvoice\Service\Report\TaxSubmissionPrintout;
use MyInvoice\Service\Report\TaxSubmissionReceiptEvidence;
use MyInvoice\Service\Report\VatAnnualFilingGuard;
use MyInvoice\Service\Tax\VatPaymentInstruction;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Historie archivovaných EPO XML výkazů včetně asistovaného předání a důkazních souborů.
 *
 *   GET    /api/reports/submissions             → list (`scope=payroll|tax` odliší mzdová vyúčtování)
 *   GET    /api/reports/submissions/{id}        → detail (s XML obsahem)
 *   GET    /api/reports/submissions/{id}/xml    → XML download
 *   GET    /api/reports/submissions/{id}/pdf    → PDF podaného výkazu z uloženého XML + potvrzení o podání
 *   GET    /api/reports/submissions/{id}/payment → platební údaje přiznání k DPH
 *   POST   /api/reports/submissions/{id}/submit → označit jako prokazatelně PODANÉ (§2.4)
 *   DELETE /api/reports/submissions/{id}        → smazat archiv (admin)
 *
 * Mazání: blokuje jen to, co PROKAZATELNĚ odešlo, plus nedořešená předání — ta jde
 * uvolnit vědomým smazáním; nepovinný `not_submitted_note` navíc odliší,
 * že uživatel v portálu EPO ověřil, že podání nevzniklo. Pravidlo drží
 * {@see TaxSubmissionEpoRepository::deletionBlocker()}.
 */
final class TaxSubmissionAction
{
    public function __construct(
        private readonly TaxSubmissionRepository $repo,
        private readonly TaxSubmissionEpoRepository $epo,
        private readonly TaxSubmissionArchiver $archiver,
        private readonly ActivityLogger $logger,
        private readonly Connection $db,
        private readonly RetentionGuard $retention,
        private readonly CommercialFeatureAccess $commercial,
        private readonly VatPaymentInstruction $vatPayment,
        private readonly TaxSubmissionPdfRenderer $pdf,
    ) {}

    public function checkXml(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::canReadTaxSubmissions($request)) {
            return Json::error($response, 'forbidden', 'Nemáte oprávnění.', 403);
        }
        SupplierGuard::currentId($request);
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof \Psr\Http\Message\UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK
            || ($file->getSize() ?? PHP_INT_MAX) > EpoSchemaCatalog::MAX_BYTES) {
            return Json::error($response, 'validation_failed', 'Vyberte soubor XML do 16 MiB.', 422);
        }

        return Json::ok($response, EpoSchemaCatalog::check($file->getStream()->getContents()));
    }

    public function list(Request $request, Response $response): Response
    {
        if (!RequestAuthorization::canReadTaxSubmissions($request)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $query = $request->getQueryParams();

        $submissionId = null;
        if (array_key_exists('submission_id', $query)) {
            $submissionId = filter_var($query['submission_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($submissionId === false) {
                return Json::error($response, 'validation_failed', 'Neplatné ID podání (submission_id).', 422);
            }
        }

        $status = trim((string) ($query['status'] ?? ''));
        // Neznámý stav je chyba klienta, ne důvod k tichému vypsání všeho:
        // uživatel by dostal plný seznam v domnění, že se filtruje.
        if ($status !== '' && $status !== 'all'
            && !in_array($status, TaxSubmissionRepository::LIST_STATUSES, true)
        ) {
            return Json::error(
                $response,
                'validation_failed',
                'Neplatný stav podání (status): ' . implode(', ', TaxSubmissionRepository::LIST_STATUSES) . '.',
                422,
            );
        }
        $formCode = strtolower(trim((string) ($query['form_code'] ?? '')));
        if ($formCode !== '' && $formCode !== 'all' && !preg_match('/^[a-z0-9]{1,20}$/', $formCode)) {
            return Json::error($response, 'validation_failed', 'Neplatný kód výkazu (form_code).', 422);
        }

        $scope = trim((string) ($query['scope'] ?? ''));
        if ($scope !== '' && $scope !== 'payroll' && $scope !== 'tax') {
            return Json::error($response, 'validation_failed', 'Neplatný rozsah (scope): payroll, tax.', 422);
        }

        $limit = min(200, max(1, (int) ($query['limit'] ?? 50)));
        $offset = max(0, (int) ($query['offset'] ?? 0));

        // Bez licence se ukážou jen výkazy bezplatné části. Zbytek se
        // nevypisuje vůbec — nabízet detail, který skončí 403, je horší
        // než ho neukázat. Omezení jde do SQL, ne nad načtenou stránku:
        // filtrovat až v PHP by dávalo krátké stránky a špatný celkový počet.
        $filters = [
            'submission_id' => $submissionId,
            'status'    => $status === 'all' ? '' : $status,
            'form_code' => $formCode === 'all' ? '' : $formCode,
            'q'         => trim((string) ($query['q'] ?? '')),
            'allowed_form_codes' => $this->commercial->isAvailable()
                ? null
                : TaxSubmissionAccess::freeFormCodes(),
            // Mzdová vyúčtování mají vlastní záložku pod Mzdami; bez `scope`
            // zůstává společný archiv beze změny.
            'scope_form_codes' => $scope === 'payroll' ? TaxStatementService::FORMS : null,
            // Mzdová vyúčtování nesou mzdové údaje (u firmy s jedním zaměstnancem
            // přímo jeho), takže je obecné `reports` bez `payroll.reports` nevidí.
            'excluded_form_codes' => $scope === 'tax' || !self::canSeePayrollForms($request)
                ? TaxStatementService::FORMS
                : null,
        ];

        if (RequestAuthorization::usesClientTaxSubmissionScope($request)) {
            $filters['allowed_form_codes'] = $filters['allowed_form_codes'] === null
                ? ClientTaxSubmissionPolicy::FORM_CODES
                : array_values(array_intersect($filters['allowed_form_codes'], ClientTaxSubmissionPolicy::FORM_CODES));
        }

        // Obohacení běží až nad stránkou, ne nad celým archivem.
        $rows = self::withReceiptEvidence(
            $this->epo->enrich($this->repo->list($supplierId, $filters, $limit, $offset), $supplierId),
        );

        return Json::ok($response, [
            'data' => $rows,
            'meta' => [
                'total'      => $this->repo->countList($supplierId, $filters),
                'limit'      => $limit,
                'offset'     => $offset,
                // Dlaždice nahoře popisují celý viditelný archiv, ne aktuální stránku
                // ani filtr — viz {@see TaxSubmissionRepository::listStats()}.
                'stats'      => $this->repo->listStats($supplierId, $filters),
                'form_codes' => $this->repo->listFormCodes($supplierId, $filters),
            ],
        ]);
    }

    /**
     * Smí se na tenhle konkrétní výkaz sáhnout?
     *
     * Cesta o typu výkazu nic neví, takže licenční middleware to rozhodnout
     * nemůže; archiv je společný pro bezplatné i placené výkazy.
     */
    private static function canSeePayrollForms(Request $request): bool
    {
        return RequestAuthorization::allows($request, 'payroll.reports', AccessLevel::READ);
    }

    /**
     * Mzdové vyúčtování bez `payroll.reports` se tváří jako neexistující,
     * stejně jako v seznamu, ze kterého je vynechané.
     *
     * @param array<string,mixed> $row
     */
    private static function hiddenPayrollForm(array $row, Request $request): bool
    {
        return in_array(strtolower((string) ($row['form_code'] ?? '')), TaxStatementService::FORMS, true)
            && !self::canSeePayrollForms($request);
    }

    private function deniedByLicense(array $row, Response $response): ?Response
    {
        if (TaxSubmissionAccess::isFreeForm($row['form_code'] ?? null) || $this->commercial->isAvailable()) {
            return null;
        }
        return Json::error(
            $response,
            'license_commercial_feature_unavailable',
            'Tenhle výkaz patří do účetní nadstavby a vyžaduje aktivní licenci.',
            403,
        );
    }

    public function detail(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::canReadTaxSubmissions($request)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $row = $this->repo->find((int) ($args['id'] ?? 0), $supplierId);
        if ($row === null || self::hiddenPayrollForm($row, $request)) {
            return Json::error($response, 'not_found', 'Záznam nenalezen.', 404);
        }
        if (!RequestAuthorization::canAccessTaxSubmission($request, $row)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        if (($denied = $this->deniedByLicense($row, $response)) !== null) return $denied;
        $row = self::withReceiptEvidence($this->epo->enrich([$row], $supplierId))[0];
        // Celé XML je totéž, co stažení, které vyžaduje `reports.export`.
        if (!RequestAuthorization::allows($request, 'reports.export', AccessLevel::READ)) {
            unset($row['xml_content']);
        }
        return Json::ok($response, $row);
    }

    /** Platební údaje k přiznání k DPH: účet FÚ, VS, částka, splatnost a QR. */
    public function payment(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::canReadTaxSubmissions($request)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $row = $this->repo->find((int) ($args['id'] ?? 0), $supplierId);
        if ($row === null || self::hiddenPayrollForm($row, $request)) {
            return Json::error($response, 'not_found', 'Záznam nenalezen.', 404);
        }
        if (!RequestAuthorization::canAccessTaxSubmission($request, $row)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        if (($denied = $this->deniedByLicense($row, $response)) !== null) return $denied;
        return Json::ok($response, $this->vatPayment->forSubmission($row, $this->db->pdo()));
    }

    public function downloadXml(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::canExportTaxSubmission($request)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $row = $this->repo->find((int) ($args['id'] ?? 0), $supplierId);
        if ($row === null || self::hiddenPayrollForm($row, $request)) {
            return Json::error($response, 'not_found', 'Záznam nenalezen.', 404);
        }

        if (!RequestAuthorization::canAccessTaxSubmission($request, $row)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        if (($denied = $this->deniedByLicense($row, $response)) !== null) return $denied;

        $filename = TaxSubmissionFilename::forSnapshot($row, 'archive.xml');

        $response->getBody()->write((string) $row['xml_content']);
        return $response
            ->withHeader('Content-Type', 'application/xml; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * PDF odeslaného přiznání k DPH, kontrolního nebo souhrnného hlášení. Obsah se tiskne
     * z uloženého XML snapshotu (ne z aktuálních dat) a na začátku nese, čím je podání
     * doložené: podací číslo, čas podání a uložené doručenky, nebo proč doklad chybí.
     */
    public function downloadPdf(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::canExportTaxSubmission($request)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $row = $this->repo->find((int) ($args['id'] ?? 0), $supplierId);
        if ($row === null || self::hiddenPayrollForm($row, $request)) {
            return Json::error($response, 'not_found', 'Záznam nenalezen.', 404);
        }
        if (!RequestAuthorization::canAccessTaxSubmission($request, $row)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        if (($denied = $this->deniedByLicense($row, $response)) !== null) return $denied;
        if (!in_array(strtolower((string) ($row['form_code'] ?? '')), TaxSubmissionPrintout::FORM_CODES, true)) {
            return Json::error(
                $response,
                'pdf_unsupported_form',
                'PDF je k dispozici pro přiznání k DPH, kontrolní a souhrnné hlášení.',
                422,
            );
        }

        try {
            $data = TaxSubmissionPrintout::build($this->epo->enrich([$row], $supplierId)[0]);
        } catch (\RuntimeException $e) {
            return Json::error($response, 'pdf_xml_unreadable', $e->getMessage(), 422);
        }
        $response->getBody()->write($this->pdf->render($data));
        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="' . TaxSubmissionFilename::forSnapshot($row, 'pdf') . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * @param list<array<string,mixed>> $rows obohacené snapshoty
     * @return list<array<string,mixed>>
     */
    private static function withReceiptEvidence(array $rows): array
    {
        foreach ($rows as &$row) {
            $row['receipt_evidence'] = TaxSubmissionReceiptEvidence::summarize($row);
        }
        unset($row);
        return $rows;
    }

    /**
     * Označí archivovaný snapshot jako PROKAZATELNĚ PODANÝ (audit §2.4). Teprve tím se
     * stává základem opravného/následného tvrzení, posouvá daňový zámek a v UI je "podáno".
     * Vyžaduje čas podání; identifikátor/č.j. potvrzení podatelny je doporučený.
     *
     * Body: { submitted_at?: 'YYYY-MM-DD'|ISO, submission_ref?: string }
     */
    public function submit(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::allows($request, 'reports.submit', AccessLevel::WRITE)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění označit podání.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $id = (int) ($args['id'] ?? 0);

        $existing = $this->repo->find($id, $supplierId);
        if ($existing === null) {
            return Json::error($response, 'not_found', 'Záznam nenalezen.', 404);
        }
        if (!RequestAuthorization::canAccessTaxSubmission($request, $existing)) {
            return Json::error($response, 'forbidden', 'Nemáš oprávnění.', 403);
        }
        // Neplatné (XSD failed) přiznání nelze doložit jako podané — na EPO by neprošlo.
        if (($existing['validation_status'] ?? null) === 'failed') {
            return Json::error(
                $response,
                'validation_failed',
                'Snapshot neprošel XSD validací — nelze jej označit jako podaný.',
                422,
            );
        }

        $body = (array) ($request->getParsedBody() ?? []);
        // Opakované označení už podaného snapshotu: vynechaný klíč drží uložené datum podání
        // i číslo jednací (issue #113); now() jen při prvním označení nebo na explicitní "".
        if (in_array((string) ($existing['status'] ?? ''), ['submitted', 'accepted'], true)) {
            if (!array_key_exists('submitted_at', $body) && !empty($existing['submitted_at'])) {
                $body['submitted_at'] = (string) $existing['submitted_at'];
            }
            if (!array_key_exists('submission_ref', $body)) {
                $body['submission_ref'] = $existing['submission_ref'] ?? null;
            }
        }
        $submittedAt = trim((string) ($body['submitted_at'] ?? ''));
        $suppliedFilingDate = $submittedAt !== '';
        if ($submittedAt === '') {
            $submittedAt = date('Y-m-d H:i:s');
        } else {
            $ts = strtotime($submittedAt);
            if ($ts === false) {
                return Json::error($response, 'validation_failed', 'Neplatné datum podání (submitted_at).', 422);
            }
            $submittedAt = date('Y-m-d H:i:s', $ts);
        }
        $submissionRef = trim((string) ($body['submission_ref'] ?? '')) ?: null;

        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0) ?: null;
        $pdo = $this->db->pdo();
        $ownsTransaction = !$pdo->inTransaction();
        if ($ownsTransaction) {
            $pdo->beginTransaction();
        }
        try {
            if (isset($existing['summary'][VatAnnualFilingGuard::SUMMARY_KEY])) {
                $lock = $pdo->prepare("SELECT id FROM tax_submissions WHERE supplier_id = ? AND form_code = 'dphdp3'
                    AND period_year = ? ORDER BY id FOR UPDATE");
                $lock->execute([$supplierId, $existing['period_year']]);
                $lock->closeCursor();
            }
            $locked = $this->epo->lockSubmission($id, $supplierId);
            if ($locked === null) {
                if ($ownsTransaction) {
                    $pdo->rollBack();
                }
                return Json::error($response, 'not_found', 'Záznam nenalezen.', 404);
            }
            $confirmableAttempt = $this->epo->latestConfirmableAttempt($id, $supplierId);
            if (($confirmableAttempt['epo_environment'] ?? null) === 'test') {
                if ($ownsTransaction) {
                    $pdo->rollBack();
                }
                return Json::error(
                    $response,
                    'epo_test_attempt',
                    'Zkušební předání EPO nelze označit jako právně účinné podání.',
                    409,
                );
            }
            if (!($suppliedFilingDate && $submissionRef !== null)
                && !(new VatAnnualFilingGuard($this->repo))->isCurrent($supplierId, $locked)) {
                if ($ownsTransaction) {
                    $pdo->rollBack();
                }
                return Json::error($response, VatAnnualFilingGuard::ERROR_CODE,
                    VatAnnualFilingGuard::ERROR_MESSAGE . ' Pokud už podání skutečně odešlo, uveďte datum a referenci z podatelny.', 409);
            }

            // Dodatečné přiznání (D/E): špička řetězce „poslední známé daně" se od stavby
            // snapshotu nesměla pohnout. Kdyby ano, započetla by se do kumulativní základny
            // delta, která už v řetězci je — typicky když se XML stáhne dvakrát a účetní
            // označí jako podané oba snapshoty. Tichá chyba v ř. 66 dalšího dodatečného.
            // Opakované označení už podaného snapshotu jen aktualizuje metadata — tam je
            // špička řetězce logicky on sám, takže kontrola neplatí.
            $moved = $this->repo->amendmentBaselineMoved($locked + ['summary' => $existing['summary'] ?? null], $supplierId);
            if ($moved !== null) {
                if ($ownsTransaction) {
                    $pdo->rollBack();
                }
                return Json::error(
                    $response,
                    'amendment_baseline_moved',
                    'Od vytvoření tohoto dodatečného přiznání se změnila poslední známá daň '
                        . 'období (mezitím bylo označeno jako podané jiné dodatečné přiznání). '
                        . 'Rozdíl by se započetl dvakrát — vygenerujte dodatečné přiznání znovu '
                        . 'proti aktuálnímu stavu.',
                    409,
                    ['expected_reference_submission_id' => $moved['expected'],
                     'current_reference_submission_id'  => $moved['current']],
                );
            }

            $row = $this->archiver->markSubmitted(
                $id,
                $supplierId,
                $submittedAt,
                $submissionRef,
                $userId,
            );
            if ($row === null) {
                throw new \RuntimeException('Tax submission disappeared.');
            }
            $attemptId = isset($confirmableAttempt['id']) ? (int) $confirmableAttempt['id'] : null;
            if ($attemptId !== null) {
                $this->epo->markAttemptConfirmed($attemptId, $submittedAt);
            }
            if ($ownsTransaction) {
                $pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($ownsTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $this->logger->log('report.submission_marked_submitted', $userId, null, null, [
            'submission_id' => $id,
            'attempt_id' => $attemptId,
            'form_code'     => $row['form_code'] ?? null,
            'period_year'   => $row['period_year'] ?? null,
            'period_month'  => $row['period_month'] ?? null,
            'period_quarter' => $row['period_quarter'] ?? null,
            'submitted_at'  => $submittedAt,
            'submission_ref' => $submissionRef,
        ]);

        return Json::ok($response, $row);
    }

    public function delete(Request $request, Response $response, array $args): Response
    {
        if (!RequestAuthorization::canDeleteTaxSubmission($request)) {
            return Json::error($response, 'forbidden', 'Pouze admin.', 403);
        }
        $supplierId = SupplierGuard::currentId($request);
        $user = (array) $request->getAttribute(AuthMiddleware::ATTR_USER, []);
        $userId = (int) ($user['id'] ?? 0);
        $id = (int) ($args['id'] ?? 0);

        $snapshot = $this->repo->find($id, $supplierId);
        if ($snapshot === null) {
            return Json::error($response, 'not_found', 'Záznam nenalezen.', 404);
        }

        // § 32 ZoÚ: běží-li nad obdobím daňové řízení, nesmí být mazání snapshotu cestou,
        // jak se zbavit podkladu, který správce daně prověřuje. Lhůty § 31 / § 35a se
        // naopak neuplatní — nepodaný XML snapshot není účetní ani daňový doklad, a ten
        // podaný blokuje `delivered_attempt`, což je přísnější než jakákoli lhůta.
        $hold = $this->retention->submissionHold($supplierId, $snapshot);
        if ($hold !== null) {
            return Json::error(
                $response,
                'submission_on_retention_hold',
                'Snapshot nelze smazat: záznamy období jsou zadržené podle § 32 ZoÚ. Po skončení řízení '
                    . 'zadržení uvolněte v Nástroje → Retenční lhůty. Zadržené období: '
                    . ($hold['period_year'] === null ? 'celé účetnictví' : (string) (int) $hold['period_year']) . '.',
                409,
            );
        }

        $body = (array) ($request->getParsedBody() ?? []);
        $note = trim((string) ($body['not_submitted_note'] ?? ''));
        $unresolved = $this->epo->unresolvedAttempts($id, $supplierId);

        $outcome = $this->epo->deleteSubmission(
            $id,
            $supplierId,
            $userId > 0 ? $userId : null,
            $note !== '' ? $note : null,
        );

        if ($outcome['result'] === 'not_found') {
            return Json::error($response, 'not_found', 'Záznam nenalezen.', 404);
        }
        if ($outcome['result'] === 'blocked') {
            return match ($outcome['blocker']) {
                TaxSubmissionEpoRepository::BLOCK_UNRESOLVED => Json::error(
                    $response,
                    'submission_outcome_unresolved',
                    'Snapshot má předání do EPO, u kterého se nepodařilo doložit, '
                        . 'že nevzniklo. Ověřte v portálu EPO, jestli podání prošlo.',
                    409,
                    ['attempts' => $unresolved],
                ),
                TaxSubmissionEpoRepository::BLOCK_ISDS_PENDING => Json::error(
                    $response,
                    'submission_isds_pending',
                    'Snapshot čeká ve frontě datové schránky nebo se jeho odeslání nedořešilo. '
                        . 'Nejdřív zprávu ve frontě zrušte, případně dořešte, jestli odešla.',
                    409,
                ),
                default => Json::error(
                    $response,
                    'submission_has_evidence',
                    'Snapshot má důkaz o podání (potvrzený pokus, podací číslo nebo doručenku) '
                        . 'a nelze ho smazat — je to zákonný doklad o podání.',
                    409,
                ),
            };
        }

        // Auditní stopa musí přežít smazaný snapshot: navázané řádky odejdou s ním
        // (FK ON DELETE CASCADE), takže co se smazalo, se pak z DB nedozvíme.
        $this->logger->log('report.submission_deleted', $userId ?: null, 'tax_submission', $id, [
            'submission_id'   => $id,
            'form_code'       => $snapshot['form_code'] ?? null,
            'period_year'     => $snapshot['period_year'] ?? null,
            'period_month'    => $snapshot['period_month'] ?? null,
            'period_quarter'  => $snapshot['period_quarter'] ?? null,
            'status'          => $snapshot['status'] ?? null,
            'xml_sha256'      => $snapshot['xml_sha256'] ?? null,
            'purged'          => $outcome['purged'],
            'released_attempts' => $outcome['released_attempts'],
            'not_submitted_note' => $outcome['released_attempts'] > 0 && $note !== '' ? $note : null,
            // Čím se nedořešené předání uzavřelo. Poznámka znamená, že uživatel ověřil
            // v portálu EPO, že podání nevzniklo; bez ní víme jen to, že smazání vědomě
            // potvrdil. Auditní stopa to nesmí slévat dohromady.
            'closed_as' => $outcome['released_attempts'] > 0
                ? ($note !== '' ? 'verified_not_submitted' : 'discarded_by_user')
                : null,
            'unresolved_attempts' => $outcome['released_attempts'] > 0 ? $unresolved : [],
        ], null, null, $supplierId);

        return Json::ok($response, [
            'deleted' => true,
            'purged' => $outcome['purged'],
            'released_attempts' => $outcome['released_attempts'],
        ]);
    }
}
