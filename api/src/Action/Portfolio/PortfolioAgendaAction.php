<?php

declare(strict_types=1);

namespace MyInvoice\Action\Portfolio;

use DateTimeImmutable;
use MyInvoice\Http\Json;
use MyInvoice\Service\Portfolio\PortfolioAgendaService;
use MyInvoice\Service\Portfolio\PortfolioObligationsService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class PortfolioAgendaAction
{
    public function __construct(
        private readonly PortfolioAgendaService $agendas,
        private readonly PortfolioObligationsService $obligations,
    ) {}

    /** Nepodané a nezaplacené povinnosti firem pro úvodní přehled. */
    public function obligations(Request $request, Response $response): Response
    {
        return Json::ok($response, $this->obligations->overview($request, new DateTimeImmutable('today')));
    }

    public function overview(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $today = new DateTimeImmutable('today');
        $year = $this->year($query, $today);
        $month = $query['month'] ?? null;
        if ($year === null || ($month !== null && (!is_scalar($month) || preg_match('/^(0?[1-9]|1[0-2])$/D', (string) $month) !== 1))) {
            return Json::error($response, 'agenda_period_invalid', 'Zvolte platný rok a měsíc.', 422);
        }
        return Json::ok($response, $this->agendas->overview($request, $year, $month === null ? null : (int) $month, $today));
    }

    /** Od kterého termínu se hlídají podání a platby, hromadně pro firmy uživatele. */
    public function watchFrom(Request $request, Response $response): Response
    {
        $input = $request->getParsedBody();
        $date = is_array($input) ? ($input['watch_from'] ?? null) : false;
        $ids = is_array($input) ? ($input['company_ids'] ?? null) : null;
        if (($date !== null && !is_string($date)) || ($ids !== null && (!is_array($ids) || array_filter($ids, static fn (mixed $id): bool => !is_int($id)) !== []))) {
            return Json::error($response, 'agenda_period_invalid', 'Zvolte platné datum.', 422);
        }
        try {
            $saved = $this->agendas->saveWatchFrom($request, $date, $ids);
        } catch (\InvalidArgumentException) {
            return Json::error($response, 'agenda_period_invalid', 'Zvolte platné datum.', 422);
        }
        return $saved === null
            ? Json::error($response, 'forbidden', 'Hlídání lze nastavit jen v přihlášené relaci.', 403)
            : Json::ok($response, $saved);
    }

    public function completions(Request $request, Response $response): Response
    {
        $today = new DateTimeImmutable('today');
        $year = $this->year($request->getQueryParams(), $today);
        if ($year === null) {
            return Json::error($response, 'agenda_period_invalid', 'Zvolte platný rok.', 422);
        }
        return Json::ok($response, ['items' => $this->agendas->completions($request, $year, $today)]);
    }

    public function saveRule(Request $request, Response $response, array $args): Response
    {
        return $this->write($request, $response, $args, $this->agendas->saveRule(...));
    }

    public function savePeriod(Request $request, Response $response, array $args): Response
    {
        return $this->write($request, $response, $args, $this->agendas->savePeriod(...));
    }

    public function autoSetup(Request $request, Response $response): Response
    {
        $input = $request->getParsedBody();
        $year = is_array($input) ? ($input['year'] ?? null) : null;
        $dryRun = is_array($input) ? ($input['dry_run'] ?? true) : null;
        if (!is_int($year) || $year < 2000 || $year > 2199 || !is_bool($dryRun)) {
            return Json::error($response, 'agenda_period_invalid', 'Zvolte platný rok.', 422);
        }
        $result = $this->agendas->autoSetup($request, $year, $dryRun);
        if ($result === null) {
            return Json::error($response, 'forbidden', 'Agendy lze nastavit jen v přihlášené relaci.', 403);
        }
        return Json::ok($response, $result);
    }

    private function write(Request $request, Response $response, array $args, callable $save): Response
    {
        $input = $request->getParsedBody();
        if (!is_array($input)) {
            return Json::error($response, 'agenda_rule_invalid', 'Údaje agendy nejsou platné.', 422);
        }
        try {
            $saved = $save($request, (int) $args['supplierId'], $args['agendaCode'], $input);
        } catch (\InvalidArgumentException $error) {
            return Json::error($response, $error->getMessage(), 'Údaje agendy nejsou platné.', 422);
        } catch (\DomainException $error) {
            return Json::error($response, $error->getMessage(), 'Agenda se změnila nebo už má rozpracovaná období.', 409);
        }
        if ($saved === null) {
            return Json::error($response, 'not_found', 'Agenda nenalezena.', 404);
        }
        return Json::ok($response, $saved);
    }

    private function year(array $query, DateTimeImmutable $today): ?int
    {
        $year = $query['year'] ?? $today->format('Y');
        return is_scalar($year) && preg_match('/^2[01]\d{2}$/D', (string) $year) === 1 ? (int) $year : null;
    }
}
