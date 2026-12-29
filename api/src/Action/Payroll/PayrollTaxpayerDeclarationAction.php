<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use DomainException;
use InvalidArgumentException;
use MyInvoice\Http\Json;
use MyInvoice\Repository\Payroll\PayrollPersonNotFoundException;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\PayrollTaxpayerDeclaration;
use MyInvoice\Service\Payroll\PayrollTaxpayerDeclarationPdf;
use MyInvoice\Service\Payroll\PayrollTaxpayerDeclarationRequest;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Stream;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

final class PayrollTaxpayerDeclarationAction
{
    use PayrollActionSupport;

    public function __construct(
        private readonly PayrollTaxpayerDeclaration $declaration,
        private readonly PayrollTaxpayerDeclarationPdf $pdfWriter,
        private readonly PayrollModuleAccess $access,
        private readonly ActivityLogger $activity,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function preview(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, 'preview');
    }

    public function pdf(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, 'pdf');
    }

    public function zip(Request $request, Response $response): Response
    {
        return $this->handle($request, $response, 'zip');
    }

    private function handle(Request $request, Response $response, string $operation): Response
    {
        if (!RequestAuthorization::isSessionAuth($request)) {
            return Json::sessionRequired($response);
        }
        $error = null;
        if (!$this->requirePermission($request, $response, 'payroll.person.read_sensitive', AccessLevel::READ, $error)
            || !$this->requirePayrollEnabled($request, $response, $this->access, $error)
        ) {
            return $error ?? throw new \LogicException('Chybí chybová HTTP odpověď.');
        }
        $actor = $this->userId($request);
        if ($actor === null) {
            return Json::error($response, 'unauthenticated', 'Nepřihlášený uživatel.', 401);
        }
        $supplierId = $this->currentSupplierId($request);
        try {
            $input = PayrollTaxpayerDeclarationRequest::parse($request->getParsedBody(), $operation);
            $includeChildren = ($operation === 'preview' && count($input->employeeIds) === 1) || $input->claims['children'] !== [];
            $items = $this->declaration->prepare($supplierId, $input, $includeChildren);
        } catch (PayrollPersonNotFoundException) {
            return Json::error($response, 'not_found', 'Vybraný zaměstnanec nebyl nalezen.', 404);
        } catch (InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        } catch (DomainException) {
            return Json::error($response, 'sensitive_data_integrity_failed', 'Citlivé podklady pro prohlášení nelze bezpečně načíst.', 409);
        }

        $result = match ($operation) {
            'preview' => Json::ok($response, [
                'year' => $input->year,
                'month_from' => $input->monthFrom,
                'month_to' => $input->monthTo,
                'pattern' => $input->pattern,
                'late_declaration' => $input->late,
                'items' => $items,
            ]),
            'pdf' => $this->pdfResponse($response, $input, $items[0]),
            'zip' => $this->zipResponse($response, $input, $items),
        };
        $this->activity->log(
            action: 'payroll.taxpayer_declaration.' . $operation,
            userId: $actor,
            entityType: 'payroll_employee',
            entityId: count($input->employeeIds) === 1 ? $input->employeeIds[0] : null,
            payload: [
                'employee_ids' => $input->employeeIds,
                'year' => $input->year,
                'month_from' => $input->monthFrom,
                'month_to' => $input->monthTo,
                'pattern' => $input->pattern,
                ...($input->late ? ['late_declaration' => true] : []),
            ],
            ip: $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            userAgent: $request->getHeaderLine('User-Agent'),
            supplierId: $supplierId,
        );

        return $result->withHeader('Cache-Control', 'private, no-store')->withHeader('Pragma', 'no-cache');
    }

    private function pdfResponse(Response $response, PayrollTaxpayerDeclarationRequest $input, array $person): Response
    {
        $response->getBody()->write(
            $this->pdfWriter->render($person, $input->year, $input->monthFrom, $input->monthTo, $input->late),
        );

        return $response
            ->withHeader('Content-Type', 'application/pdf')
            ->withHeader('Content-Disposition', 'attachment; filename="' . self::pdfName($input->year, $person['employee_id']) . '"');
    }

    private function zipResponse(Response $response, PayrollTaxpayerDeclarationRequest $input, array $items): Response
    {
        $resource = fopen('php://temp/maxmemory:1048576', 'w+b');
        if ($resource === false) {
            throw new \RuntimeException('Nelze vytvořit dočasný proud pro ZIP.');
        }
        $stream = new Stream($resource);
        try {
            $zip = new ZipStream(outputStream: $resource, defaultCompressionMethod: CompressionMethod::STORE, sendHttpHeaders: false);
            foreach ($items as $person) {
                $zip->addFile(
                    self::pdfName($input->year, $person['employee_id']),
                    $this->pdfWriter->render($person, $input->year, $input->monthFrom, $input->monthTo, $input->late),
                );
            }
            $size = $zip->finish();
            $stream->rewind();
        } catch (\Throwable $exception) {
            $stream->close();
            throw $exception;
        }

        return $response
            ->withBody($stream)
            ->withHeader('Content-Type', 'application/zip')
            ->withHeader('Content-Length', (string) $size)
            ->withHeader('Content-Disposition', sprintf('attachment; filename="prohlaseni-poplatnika-%04d.zip"', $input->year));
    }

    private static function pdfName(int $year, int $employeeId): string
    {
        return sprintf('prohlaseni-poplatnika-%04d-zamestnanec-%d.pdf', $year, $employeeId);
    }
}
