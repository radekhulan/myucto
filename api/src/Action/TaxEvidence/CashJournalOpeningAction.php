<?php

declare(strict_types=1);

namespace MyInvoice\Action\TaxEvidence;

use MyInvoice\Action\Accounting\AccountingActionSupport;
use MyInvoice\Http\GuardsAccountingMode;
use MyInvoice\Http\Json;
use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Service\TaxEvidence\CashJournalOpeningImport;
use MyInvoice\Service\TaxEvidence\CashJournalOpeningProof;
use MyInvoice\Service\TaxEvidence\CashJournalOpeningService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;

final class CashJournalOpeningAction
{
    use AccountingActionSupport;
    use GuardsAccountingMode;

    public function __construct(
        private readonly CashJournalOpeningService $service,
        private readonly Connection $db,
    ) {}

    public function get(Request $request, Response $response): Response
    {
        return $this->run($request, $response, AccessLevel::READ,
            fn (int $sid, string $day) => $this->service->overview($sid, $day));
    }

    public function preview(Request $request, Response $response): Response
    {
        return $this->run($request, $response, AccessLevel::WRITE, function (int $sid, string $day) use ($request): array {
            $file = $request->getUploadedFiles()['file'] ?? null;
            if (!$file instanceof UploadedFileInterface) throw new \InvalidArgumentException('Vyberte soubor CSV nebo XLSX.');
            return $this->service->preview($sid, $day, CashJournalOpeningImport::parse($file));
        });
    }

    public function save(Request $request, Response $response): Response
    {
        return $this->run($request, $response, AccessLevel::WRITE, function (int $sid, string $day, array $data) use ($request): array {
            $revision = $data['revision'] ?? null;
            $rows = $data['rows'] ?? null;
            if (is_string($rows)) $rows = json_decode($rows, true, 6);
            if ((!is_int($revision) && !is_string($revision)) || !ctype_digit((string) $revision)
                || !is_array($rows) || !array_is_list($rows)) {
                throw new \InvalidArgumentException('Chybí revize nebo seznam stavů.');
            }
            $proofs = [];
            $size = 0;
            $count = count($request->getUploadedFiles());
            if ($count > 20 || (isset($data['proof_count']) && !in_array($data['proof_count'], [$count, (string) $count], true))) {
                throw new \InvalidArgumentException('Zkontrolujte počet nahraných příloh. Najednou lze přiložit nejvýše 20 souborů.');
            }
            foreach ($request->getUploadedFiles() as $name => $file) {
                if (!$file instanceof UploadedFileInterface || !preg_match('/^proof_(0|[1-9]\d?)$/D', (string) $name, $match)
                    || !isset($rows[$match[1]])) {
                    throw new \InvalidArgumentException('Přílohu nelze přiřadit ke stavu.');
                }
                $proof = CashJournalOpeningProof::read($file);
                $size += strlen($proof['bytes']);
                if ($size > 20 * 1024 * 1024) throw new \InvalidArgumentException('Přílohy smí mít dohromady nejvýše 20 MiB.');
                $proofs[(int) $match[1]] = $proof;
            }
            return $this->service->save($sid, $day, (int) $revision, $rows, $proofs, $this->userId($request));
        });
    }

    public function proof(Request $request, Response $response, array $args): Response
    {
        if (!$this->requirePermission($request, $response, 'tax_evidence', AccessLevel::READ, $err)) return $err;
        $sid = $this->currentSupplierId($request);
        $proof = $this->service->proof($sid, (int) $args['id']);
        if (!$proof) return Json::error($response, 'not_found', 'Příloha nebyla nalezena.', 404);
        if (!$this->requireTaxEvidenceForYear($this->db, $sid, (int) substr($proof['effective_on'], 0, 4), $response, $err)) return $err;
        $response->getBody()->write($proof['proof_content']);
        return $response->withHeader('Content-Type', $proof['proof_mime'])
            ->withHeader('Content-Disposition', "attachment; filename*=UTF-8''" . rawurlencode($proof['proof_name']))
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store');
    }

    private function run(Request $request, Response $response, AccessLevel $level, callable $operation): Response
    {
        if (!$this->requirePermission($request, $response, 'tax_evidence', $level, $err)) return $err;
        $sid = $this->currentSupplierId($request);
        $data = $level === AccessLevel::READ ? $request->getQueryParams() : (array) $request->getParsedBody();
        $day = $data['effective_on'] ?? null;
        if (!is_string($day) || !preg_match('/^(20\d\d)-(\d\d)-(\d\d)$/D', $day, $m)
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return Json::error($response, 'validation_failed', 'Zvolte platné datum přechodu.', 422);
        }
        if (!$this->requireTaxEvidenceForYear($this->db, $sid, (int) $m[1], $response, $err)) return $err;
        try {
            return Json::ok($response, $operation($sid, $day, $data));
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422);
        } catch (\DomainException $e) {
            return Json::error($response, 'opening_conflict', $e->getMessage(), 409);
        }
    }
}
