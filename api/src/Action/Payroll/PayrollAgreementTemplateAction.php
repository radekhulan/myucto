<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\Repository\Payroll\PayrollAgreementTemplateRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Payroll\PayrollEmploymentValidator;
use MyInvoice\Service\Payroll\PayrollFieldValidationException;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use PDOException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PayrollAgreementTemplateAction
{
    use PayrollActionSupport;

    public function __construct(
        private readonly PayrollAgreementTemplateRepository $templates,
        private readonly PayrollEmploymentValidator $validator,
        private readonly PayrollModuleAccess $access,
    ) {}

    public function list(Request $request, Response $response): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::READ)) !== null) {
            return $error;
        }
        return Json::ok($response, ['templates' => $this->templates->listForSupplier($this->currentSupplierId($request))]);
    }

    public function create(Request $request, Response $response): Response
    {
        return $this->save($request, $response, null);
    }

    /** @param array{id:string} $args */
    public function update(Request $request, Response $response, array $args): Response
    {
        return $this->save($request, $response, (int) $args['id']);
    }

    /** @param array{id:string} $args */
    public function delete(Request $request, Response $response, array $args): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        $rawVersion = $request->getQueryParams()['row_version'] ?? null;
        $version = is_string($rawVersion) || is_int($rawVersion)
            ? filter_var($rawVersion, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($version === false) {
            return Json::error($response, 'validation_failed', 'row_version musí být kladné celé číslo.', 422);
        }
        $supplierId = $this->currentSupplierId($request);
        $id = (int) $args['id'];
        if (!$this->templates->delete($supplierId, $id, $version, $this->userId($request))) {
            return $this->staleOrMissing($response, $supplierId, $id);
        }
        return $response->withStatus(204);
    }

    private function save(Request $request, Response $response, ?int $id): Response
    {
        if (($error = $this->authorize($request, $response, AccessLevel::WRITE)) !== null) {
            return $error;
        }
        $supplierId = $this->currentSupplierId($request);
        $input = $request->getParsedBody();
        if (!is_array($input) || array_is_list($input)) {
            return Json::error($response, 'validation_failed', 'Tělo požadavku musí být objekt.', 422);
        }
        try {
            $data = $this->validator->agreementTemplate($input, $id === null);
            $userId = $this->userId($request);
            if ($id === null) {
                return Json::ok($response, ['template' => $this->templates->create($supplierId, $data, $userId)], 201);
            }
            $version = $this->validator->rowVersion($input);
            $template = $this->templates->update($supplierId, $id, $version, $data, $userId);
            return $template === null
                ? $this->staleOrMissing($response, $supplierId, $id)
                : Json::ok($response, ['template' => $template]);
        } catch (\InvalidArgumentException $e) {
            return Json::error($response, 'validation_failed', $e->getMessage(), 422, PayrollFieldValidationException::responseExtra($e));
        } catch (PDOException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) !== 1062) {
                throw $e;
            }
            return Json::error($response, 'agreement_template_name_conflict', 'Pro tento druh dohody již existuje šablona se stejným názvem.', 409);
        }
    }

    private function staleOrMissing(Response $response, int $supplierId, int $id): Response
    {
        $version = $this->templates->version($supplierId, $id);
        if ($version === null) {
            return Json::error($response, 'not_found', 'Šablona dohody nebyla nalezena.', 404);
        }
        return Json::error($response, 'row_version_conflict', 'Šablona dohody se mezitím změnila. Načtěte seznam znovu.', 409, ['current_row_version' => $version]);
    }

    private function authorize(Request $request, Response $response, AccessLevel $level): ?Response
    {
        if (RequestAuthorization::isRestrictedBearer($request)) {
            return Json::sessionRequired($response);
        }
        $error = null;
        $permission = $level === AccessLevel::WRITE ? 'payroll.employment.write' : 'payroll';
        if (!$this->requirePermission($request, $response, $permission, $level, $error)
            || !$this->requirePayrollEnabled($request, $response, $this->access, $error)) {
            return $error ?? throw new \LogicException('Chybí chybová odpověď pro mzdové šablony.');
        }
        return null;
    }
}
