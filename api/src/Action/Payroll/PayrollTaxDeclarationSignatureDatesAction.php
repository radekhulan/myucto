<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\I18n\ErrorCatalog;
use MyInvoice\I18n\Locale;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\PayrollTaxDeclarationSignatureDates;
use MyInvoice\Service\Payroll\PayrollTaxDeclarationSignatureDatesException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollTaxDeclarationSignatureDatesAction
{
    use PayrollActionSupport;

    public function __construct(
        private readonly PayrollTaxDeclarationSignatureDates $signatures,
        private readonly PayrollModuleAccess $access,
        private readonly IpMatcher $ipMatcher,
    ) {}

    public function preview(Request $request, Response $response): Response
    {
        if (!$this->authorize($request, $response, $error)) {
            return $error ?? throw new \LogicException('Chybí chybová HTTP odpověď.');
        }
        $query = $request->getQueryParams();
        $period = $query['period'] ?? null;
        $afterId = filter_var($query['after_id'] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $limit = filter_var($query['limit'] ?? PayrollTaxDeclarationSignatureDates::BATCH_SIZE, FILTER_VALIDATE_INT, ['options' => [
            'min_range' => 1,
            'max_range' => PayrollTaxDeclarationSignatureDates::BATCH_SIZE,
        ]]);
        if (($period !== null && !is_string($period)) || $afterId === false || $limit === false) {
            return Json::error($response, 'validation_failed', 'Zkontrolujte období a stránkování seznamu prohlášení.', 422);
        }

        try {
            return Json::ok($response, $this->signatures->preview(
                $this->currentSupplierId($request), $period, $afterId, $limit,
            ));
        } catch (\InvalidArgumentException $exception) {
            return Json::error($response, 'validation_failed', $exception->getMessage(), 422);
        }
    }

    public function apply(Request $request, Response $response): Response
    {
        if (!$this->authorize($request, $response, $error)) {
            return $error ?? throw new \LogicException('Chybí chybová HTTP odpověď.');
        }
        $userId = $this->userId($request);
        if ($userId === null) {
            return Json::sessionRequired($response);
        }
        $body = $request->getParsedBody();
        $items = is_array($body) ? ($body['items'] ?? null) : null;
        if (!is_array($items) || !array_is_list($items)) {
            return Json::error($response, 'validation_failed', 'Požadavek musí obsahovat seznam prohlášení k doplnění data.', 422);
        }

        try {
            $updated = $this->signatures->apply(
                $this->currentSupplierId($request), $items, $userId,
                $this->ipMatcher->clientIpFromRequest($request->getServerParams()), $request->getHeaderLine('User-Agent'),
            );

            return Json::ok($response, ['updated' => $updated]);
        } catch (PayrollTaxDeclarationSignatureDatesException $exception) {
            return Json::error(
                $response, $exception->errorCode, $exception->getMessage(), $exception->httpStatus,
                ['fields' => array_map(
                    static fn (array $messages): array => array_map(
                        static fn (string $message): string => ErrorCatalog::lookup($message, Locale::current()),
                        $messages,
                    ),
                    $exception->fields,
                )],
            );
        }
    }

    private function authorize(Request $request, Response $response, ?Response &$error): bool
    {
        if (!RequestAuthorization::actsAsSession($request)) {
            $error = Json::sessionRequired($response);
            return false;
        }

        return $this->requirePermission($request, $response, 'payroll.person.write', AccessLevel::WRITE, $error)
            && $this->requirePayrollEnabled($request, $response, $this->access, $error);
    }
}
