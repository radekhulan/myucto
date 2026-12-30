<?php

declare(strict_types=1);

namespace MyInvoice\Action\Payroll;

use MyInvoice\Http\Json;
use MyInvoice\Middleware\AuthMiddleware;
use MyInvoice\Repository\Payroll\PayrollImportedJmhzProtocolRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionQueueRepository;
use MyInvoice\Repository\Payroll\PayrollSubmissionTransportAttemptRepository;
use MyInvoice\Repository\Submission\SubmissionInboxRepository;
use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Payroll\PayrollModuleAccess;
use MyInvoice\Service\Payroll\PayrollProductionGate;
use MyInvoice\Service\ActivityLogger;
use MyInvoice\Service\IpMatcher;
use MyInvoice\Service\Payroll\PayrollProductionGateException;
use MyInvoice\Service\Payroll\Submission\PayrollObligationSubjectResolver;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionAttemptDeletionService;
use MyInvoice\Service\Payroll\Submission\PayrollSubmissionManualAcceptanceReader;
use MyInvoice\Service\Payroll\Submission\Jmhz\JmhzSubmissionBridgeService;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzDispatchOutcome;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzDispatchService;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzProtocolExplainer;
use MyInvoice\Service\Payroll\Submission\Jmhz\Transport\JmhzTransportException;
use MyInvoice\Service\Payroll\Submission\Registration\PayrollRegistrationTransportService;
use MyInvoice\Service\Payroll\Submission\Vrep\CsszFormVrepTransportService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use MyInvoice\Support\PeriodFilter;

/**
 * Odeslání měsíčního hlášení na ČSSZ a dotažení výsledku.
 *
 * Tři kroky, schválně oddělené, protože se dějí v různém čase a mají různé
 * důsledky:
 *
 *  * `send` odešle zmrazené podání. Vrací potvrzení o PŘEVZETÍ, ne o přijetí —
 *    zpracování na straně ČSSZ teprve začíná a vydávat to za hotovo je přesně
 *    ta záměna, po které uživatel přestane sledovat výsledek.
 *  * `poll` se ptá na výsledek. Dokud VREP odpovídá potvrzením, běží zpracování
 *    a podání zůstává otevřené.
 *  * `close` uzavře transakci. Podací protokol to vyžaduje výslovně; aplikace,
 *    které transakce neuzavírají, porušují pravidla provozu. Uzavírá se až po
 *    dotažení protokolu — dřív by se výsledek ztratil.
 *
 * `Idempotency-Key` je u odeslání povinný. Bez něj by druhé kliknutí založilo
 * druhé podání za totéž období; ČSSZ takové podání odmítne jako duplicitu
 * a vzít zpět se nedá.
 */
final class PayrollJmhzTransportAction
{
    use PayrollActionSupport;

    public function __construct(
        private readonly JmhzDispatchService $dispatch,
        private readonly JmhzProtocolExplainer $explainer,
        private readonly PayrollSubmissionTransportAttemptRepository $attempts,
        private readonly PayrollModuleAccess $access,
        private readonly PayrollProductionGate $productionGate,
        private readonly PayrollSubmissionAttemptDeletionService $deletion,
        private readonly ActivityLogger $logger,
        private readonly IpMatcher $ipMatcher,
        // Kvůli nabídce roků ve filtru: načtený protokol může být jediná stopa
        // po hlášení podaném přímo na portálu ČSSZ, takže bez něj by rok
        // v nabídce chyběl a protokol by se nedal najít.
        private readonly PayrollImportedJmhzProtocolRepository $protocols,
        private readonly PayrollSubmissionManualAcceptanceReader $manualAcceptances,
        private readonly SubmissionInboxRepository $inbox,
        private readonly PayrollObligationSubjectResolver $subjects,
        private readonly PayrollRegistrationTransportService $registrations,
        private readonly CsszFormVrepTransportService $csszForms,
    ) {}

    /** @param array{submissionId:string} $args */
    public function send(Request $request, Response $response, array $args): Response
    {
        if (($denied = $this->authorize($request, $response)) !== null) {
            return $denied;
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $idempotencyKey = trim($request->getHeaderLine('Idempotency-Key'));
        if ($idempotencyKey === '') {
            return $this->invalid($response, 'Hlavička Idempotency-Key je povinná.');
        }
        if (($missing = $this->missingSendEnvironment($request, $response)) !== null) {
            return $missing;
        }
        // Datovou větu klient NEPOSÍLÁ. Odesílá se výhradně ZMRAZENÝ artefakt
        // z archivu — jediný dokument, který prošel XSD i katalogem kontrol a
        // na jehož otisk se odvolává ledger. Dokud se sem `payload_xml` bralo
        // z těla requestu, dalo se pod evidovaným podáním odeslat na VREP
        // libovolné XML a archiv pak tvrdil, že odešlo to zmrazené.
        $variableSymbol = $body['variable_symbol'] ?? null;
        if (!is_string($variableSymbol) || preg_match('/^[0-9]{1,10}$/D', $variableSymbol) !== 1) {
            return $this->invalid(
                $response,
                'Variabilní symbol zaměstnavatele musí mít nejvýše deset číslic.',
            );
        }

        return $this->run($request, $response, function (string $environment) use (
            $request,
            $args,
            $variableSymbol,
            $idempotencyKey,
        ): JmhzDispatchOutcome {
            $supplierId = $this->currentSupplierId($request);
            $this->productionGate->assertEnvironmentActive(
                $supplierId,
                $environment,
            );

            return $this->dispatch->send(
                $supplierId,
                $environment,
                $this->id($args, 'submissionId'),
                null,
                $variableSymbol,
                $idempotencyKey,
                $this->userId($request),
            );
        });
    }

    /**
     * Přehled odeslaných podání a jejich stavu.
     *
     * Bez něj odpověď na otázku „co jsem odeslal a jak to dopadlo" existuje
     * jen v databázi. Ledger je append-only, takže se tu ukazuje i to, co
     * selhalo — právě neúspěšné pokusy jsou to, kvůli čemu se sem uživatel
     * podívá.
     */
    public function history(Request $request, Response $response): Response
    {
        if (($denied = $this->authorize($request, $response, AccessLevel::READ)) !== null) {
            return $denied;
        }
        $environment = $this->environment($request);
        if ($environment === null) {
            return $this->invalid($response, 'Prostředí musí být test nebo production.');
        }

        // Ledger jen mlčky usekával na dvou stech pokusech. Strop zůstává
        // tvrdý (z URL ho zvednout nejde), ale odpověď teď nese celkový počet
        // a starší pokusy jdou dolistovat.
        $query = $request->getQueryParams();
        $limit = max(1, min(
            PayrollSubmissionTransportAttemptRepository::LIST_MAX_LIMIT,
            (int) ($query['limit']
                ?? PayrollSubmissionTransportAttemptRepository::LIST_DEFAULT_LIMIT),
        ));
        $offset = max(0, (int) ($query['offset'] ?? 0));
        try {
            $period = PeriodFilter::fromQuery($query);
        } catch (\InvalidArgumentException $exception) {
            return $this->invalid($response, $exception->getMessage());
        }
        $supplierId = $this->currentSupplierId($request);
        $focus = filter_var($query['focus_submission_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $page = $this->attempts->listRecentPage(
            $supplierId,
            $environment,
            $limit,
            $offset,
            $period,
            $focus === false ? null : $focus,
        );
        // Rozsah obrazovky „Stav odeslání" je právě JMHZ. Je to obrazovka
        // kanálu VREP/APEP (variabilní symbol, doptání na protokol, uzavření
        // transakce) a jiná agenda tudy odeslat NEJDE: PREZEC/REGZEC mají
        // vlastní přenosovou obrazovku, OZUSPOJ nemá odesílací adaptér a
        // NEMPRI/HZUPN nemají v protokolu v1.47 identifikátor třídy podání,
        // takže se odesílají datovou schránkou ze své vlastní obrazovky.
        // Nabídnout je tady by znamenalo tlačítko, které vždycky selže.
        $readySubmissions = $this->attempts->listReadySubmissions(
            $supplierId,
            $environment,
            [JmhzSubmissionBridgeService::AGENDA_CODE],
            50,
            $period,
        );
        // Hlášení odeslané datovou schránkou nezakládá pokus a ze stavu
        // `ready` odejde hned při zařazení do fronty. Bez tohohle seznamu
        // by z obrazovky zmizelo úplně, a s ním i storno a oprava.
        $dispatchedSubmissions = $this->attempts->listDispatchedSubmissions(
            $supplierId,
            $environment,
            [JmhzSubmissionBridgeService::AGENDA_CODE],
            50,
            $period,
        );

        // Tlačítko smazání rozhoduje server stejným pravidlem jako samotné
        // smazání, aby UI nenabízelo smazat ostré podání.
        $subjects = $this->subjects->resolve($supplierId, $page['items']);
        $attempts = array_map(
            function (array $attempt, array $subject): array {
                $decorated = $attempt + $subject + [
                    'can_delete' => $this->deletion->blockedReason($attempt) === null,
                    'registration_action' => $attempt['agenda_code'] === null
                        ? null
                        : PayrollSubmissionQueueRepository::registrationAction($attempt),
                ];
                unset($decorated['source_event_reference'], $decorated['registration_event_action']);

                return $decorated;
            },
            $page['items'],
            $subjects,
        );

        // Ruční potvrzení přijetí ke každému zobrazenému podání — štítek karty
        // ho musí odlišit od přijetí podle protokolu.
        $submissionIds = array_values(array_unique(array_merge(
            array_map(static fn (array $row): int => (int) $row['submission_id'], $attempts),
            array_map(static fn (array $row): int => (int) $row['submission_id'], $dispatchedSubmissions),
        )));
        $manualAcceptances = array_values(
            $this->manualAcceptances->summaries($supplierId, $environment, $submissionIds),
        );
        $inboxProtocols = RequestAuthorization::allows($request, 'settings.signing', AccessLevel::READ)
            ? $this->inbox->jmhzProtocolMessages($supplierId, $environment, $submissionIds)
            : [];

        return $this->noStore(Json::ok($response, [
            'environment' => $environment,
            'attempts' => $attempts,
            'ready_submissions' => $readySubmissions,
            'dispatched_submissions' => $dispatchedSubmissions,
            'manual_acceptances' => $manualAcceptances,
            'inbox_protocols' => $inboxProtocols,
            'total' => $page['total'],
            'years' => $this->availableYears($supplierId, $environment),
            'limit' => $limit,
            'offset' => $offset,
        ]));
    }

    /**
     * Roky do nabídky filtru za CELOU obrazovku.
     *
     * Obrazovka slévá pokusy, zmrazená podání, podání odeslaná datovkou
     * a načtené protokoly. Kdyby se nabídka brala jen z ledgeru pokusů (jak ji
     * vrací stránkovaný seznam), chyběl by v ní rok, ve kterém firma odeslala
     * datovkou nebo podala rovnou na portálu ČSSZ — a k těm datům by se přes
     * filtr nešlo dostat.
     *
     * @return list<int>
     */
    private function availableYears(int $supplierId, string $environment): array
    {
        $years = array_unique(array_merge(
            $this->attempts->availableYears(
                $supplierId,
                $environment,
                [
                    JmhzSubmissionBridgeService::AGENDA_CODE,
                    ...PayrollSubmissionTransportAttemptRepository::REGISTRATION_AGENDAS,
                    ...CsszFormVrepTransportService::AGENDAS,
                ],
            ),
            $this->protocols->availableYears($supplierId, $environment),
        ));
        rsort($years);

        return array_values($years);
    }

    /** @param array{attemptId:string} $args */
    public function poll(Request $request, Response $response, array $args): Response
    {
        if (($denied = $this->authorize($request, $response, AccessLevel::READ)) !== null) {
            return $denied;
        }
        $variableSymbol = $this->queryVariableSymbol($request);
        if ($variableSymbol === null && array_key_exists('variable_symbol', $request->getQueryParams())) {
            return $this->invalid(
                $response,
                'Variabilní symbol zaměstnavatele musí mít nejvýše deset číslic.',
            );
        }

        return $this->run($request, $response, function (string $environment) use (
            $request,
            $args,
            $variableSymbol,
        ): JmhzDispatchOutcome {
            $supplierId = $this->currentSupplierId($request);
            $attemptId = $this->id($args, 'attemptId');
            $service = $this->agendaTransport($supplierId, $environment, $attemptId);

            return $service === null
                ? $this->dispatch->poll($supplierId, $environment, $attemptId, $variableSymbol)
                : $service->poll($supplierId, $environment, $attemptId);
        });
    }

    /**
     * Uložený protokol pokusu ve stejném tvaru jako dotaz na výsledek.
     *
     * @param array{attemptId:string} $args
     */
    public function protocol(Request $request, Response $response, array $args): Response
    {
        if (($denied = $this->authorize($request, $response, AccessLevel::READ)) !== null) {
            return $denied;
        }

        return $this->run($request, $response, function (string $environment) use ($request, $args): JmhzDispatchOutcome {
            return $this->dispatch->storedReport(
                $this->currentSupplierId($request),
                $environment,
                $this->id($args, 'attemptId'),
            ) ?? throw new JmhzTransportException(
                'jmhz_protocol_reverify_not_found',
                'Protokol k tomuto odeslání zatím není uložený.',
                404,
            );
        });
    }

    /**
     * Historie slévá pokusy všech agend, ale na výsledek se každá ptá svou
     * třídou podání a variabilní symbol má v datové větě jinde. `null` = JMHZ.
     */
    private function agendaTransport(
        int $supplierId,
        string $environment,
        int $attemptId,
    ): PayrollRegistrationTransportService|CsszFormVrepTransportService|null {
        $agenda = $this->attempts->agendaCode($supplierId, $environment, $attemptId);

        return match (true) {
            in_array($agenda, PayrollSubmissionTransportAttemptRepository::REGISTRATION_AGENDAS, true) => $this->registrations,
            in_array($agenda, CsszFormVrepTransportService::AGENDAS, true) => $this->csszForms,
            default => null,
        };
    }

    /** @param array{attemptId:string} $args */
    public function close(Request $request, Response $response, array $args): Response
    {
        if (($denied = $this->authorize($request, $response)) !== null) {
            return $denied;
        }
        $variableSymbol = $this->queryVariableSymbol($request);
        if ($variableSymbol === null && array_key_exists('variable_symbol', $request->getQueryParams())) {
            return $this->invalid(
                $response,
                'Variabilní symbol zaměstnavatele musí mít nejvýše deset číslic.',
            );
        }
        $environment = $this->environment($request);
        if ($environment === null) {
            return $this->invalid($response, 'Prostředí musí být test nebo production.');
        }
        try {
            $supplierId = $this->currentSupplierId($request);
            $attemptId = $this->id($args, 'attemptId');
            $service = $this->agendaTransport($supplierId, $environment, $attemptId);
            $result = $service === null
                ? $this->dispatch->close($supplierId, $environment, $attemptId, $variableSymbol)
                : $service->close($supplierId, $environment, $attemptId);
        } catch (JmhzTransportException $exception) {
            return $this->transportError($response, $exception);
        } catch (\InvalidArgumentException $exception) {
            return $this->invalid($response, $exception->getMessage());
        } catch (\DomainException $exception) {
            return Json::error($response, 'conflict', $exception->getMessage(), 409);
        }

        return $this->noStore(Json::ok($response, [
            'closed' => $result['closed'],
            'already_closed' => $result['already_closed'],
            'attempt' => $result['attempt'],
        ]));
    }

    /**
     * Znovu ověří uložený protokol, který se při dotažení neověřil.
     *
     * Právo je stejné jako u „Zjistit stav": obojí vede jedinou cestou
     * k `remote_status`, tedy přes ověřený podpis ČSSZ, a obojí může podání
     * posunout. Ověření samo nic neoslabuje — protokol, který neprojde, nechá
     * podání tam, kde bylo, a vrátí důvod.
     *
     * @param array{submissionId:string} $args
     */
    public function reverifyProtocol(Request $request, Response $response, array $args): Response
    {
        if (($denied = $this->authorize($request, $response, AccessLevel::READ)) !== null) {
            return $denied;
        }
        $environment = $this->environment($request);
        if ($environment === null) {
            return $this->invalid($response, 'Prostředí musí být test nebo production.');
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $receiptId = $body['receipt_id'] ?? null;
        if (!(is_int($receiptId) && $receiptId > 0)
            && (!is_string($receiptId) || preg_match('/^[1-9][0-9]*$/D', $receiptId) !== 1)
        ) {
            return $this->invalid($response, 'Protokol musí být určený kladným celým číslem.');
        }

        try {
            $result = $this->dispatch->reverifyStoredProtocol(
                $this->currentSupplierId($request),
                $environment,
                $this->id($args, 'submissionId'),
                (int) $receiptId,
                $this->userId($request),
            );
        } catch (JmhzTransportException $exception) {
            return $this->transportError($response, $exception);
        } catch (\InvalidArgumentException $exception) {
            return $this->invalid($response, $exception->getMessage());
        } catch (\DomainException $exception) {
            return $this->noStore(Json::error($response, 'conflict', $exception->getMessage(), 409));
        }

        $this->logger->log(
            'payroll_submission.protocol_reverify',
            $this->userId($request),
            'payroll_submission',
            $result['submission_id'],
            [
                'environment' => $environment,
                'outcome' => $result['outcome'],
                'code' => $result['code'],
                'receipt_id' => $result['receipt_id'],
                'verified_receipt_id' => $result['verified_receipt_id'],
                'remote_status' => $result['remote_status'],
                'submission_status' => $result['submission_status'],
            ],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
        );

        return $this->noStore(Json::ok($response, $result));
    }

    /**
     * Trvale smaže pokus o odeslání z historie.
     *
     * Běžná cesta ven je ZAHOZENÍ pokusu — řádek zůstane i s odpovědí úřadu.
     * Tohle je pro záznam, který nic nedokládá a v přehledu jen mate: pokus,
     * který úřad nikdy nepřijal a nemá k sobě dodejku. Co smazat nejde a proč,
     * rozhoduje {@see PayrollSubmissionAttemptDeletionService}.
     *
     * Verze řádku je povinná — bez ní by šlo smazat pokus, do kterého mezitím
     * dorazil protokol.
     *
     * @param array{attemptId:string} $args
     */
    public function delete(Request $request, Response $response, array $args): Response
    {
        if (($denied = $this->authorize($request, $response)) !== null) {
            return $denied;
        }
        $environment = $this->environment($request);
        if ($environment === null) {
            return $this->invalid($response, 'Prostředí musí být test nebo production.');
        }
        $body = (array) ($request->getParsedBody() ?? []);
        $rowVersion = $body['row_version'] ?? null;
        if (!is_int($rowVersion)
            && (!is_string($rowVersion) || preg_match('/^[1-9][0-9]*$/D', $rowVersion) !== 1)
        ) {
            return $this->invalid(
                $response,
                'Verze pokusu musí být kladné celé číslo — bez ní by se dal smazat'
                    . ' pokus, který se mezitím pohnul.',
            );
        }

        try {
            $deleted = $this->deletion->delete(
                $this->currentSupplierId($request),
                $environment,
                $this->id($args, 'attemptId'),
                (int) $rowVersion,
            );
        } catch (\InvalidArgumentException $exception) {
            return $this->invalid($response, $exception->getMessage());
        } catch (\DomainException $exception) {
            return $this->noStore(Json::error($response, 'conflict', $exception->getMessage(), 409));
        }

        // Po řádku nezůstane nic — auditní zápis je jediná stopa, že tu byl.
        $this->logger->log(
            'payroll_submission.transport_attempt_deleted',
            $this->userId($request),
            'payroll_submission',
            $deleted['submission_id'],
            $deleted + ['environment' => $environment],
            $this->ipMatcher->clientIpFromRequest($request->getServerParams()),
            $request->getHeaderLine('User-Agent'),
        );

        return $this->noStore(Json::ok($response, $deleted));
    }

    /** @param callable(string):JmhzDispatchOutcome $operation */
    private function run(Request $request, Response $response, callable $operation): Response
    {
        $environment = $this->environment($request);
        if ($environment === null) {
            return $this->invalid($response, 'Prostředí musí být test nebo production.');
        }
        try {
            $outcome = $operation($environment);
        } catch (PayrollProductionGateException $exception) {
            return $this->noStore(Json::error(
                $response,
                PayrollProductionGateException::ERROR_CODE,
                $exception->getMessage(),
                409,
            ));
        } catch (JmhzTransportException $exception) {
            return $this->transportError($response, $exception);
        } catch (\InvalidArgumentException $exception) {
            return $this->invalid($response, $exception->getMessage());
        } catch (\DomainException $exception) {
            return Json::error($response, 'conflict', $exception->getMessage(), 409);
        }

        return $this->noStore(Json::ok($response, [
            'attempt' => $outcome->attempt,
            'acknowledgement' => $outcome->acknowledgement === null ? null : [
                'correlation_id' => $outcome->acknowledgement->correlationId,
                'poll_interval_seconds' => $outcome->acknowledgement->pollIntervalSeconds,
                'gateway_timestamp' => $outcome->acknowledgement->gatewayTimestamp,
            ],
            'settled' => $outcome->isSettled(),
            'report' => $outcome->report === null ? null : [
                'status' => $outcome->report->status->name,
                // Jediná chyba „shodné podání už existuje": originál je u ČSSZ,
                // nejde o zamítnutí, po kterém se posílá nové podání.
                'original_at_cssz' => $outcome->report->originalAlreadyAtCssz(),
                // Chyby se posílají vysvětlené: samotná hláška z protokolu
                // říká, co je špatně, ale ne u koho a ve kterém údaji.
                'errors' => $this->explainer->explain($outcome->report, $outcome->reportingYear),
            ],
        ]));
    }

    private function transportError(
        Response $response,
        JmhzTransportException $exception,
    ): Response {
        // Chyba na straně ČSSZ není chyba klienta ani naše: 502 říká, že cesta
        // ven selhala, aniž by to vypadalo jako neplatný požadavek.
        $status = match (true) {
            $exception->errorCode === 'jmhz_dispatch_attempt_unknown' => 404,
            $exception->errorCode === 'jmhz_protocol_reverify_not_found' => 404,
            $exception->errorCode === 'jmhz_signing_profile_missing' => 422,
            str_starts_with($exception->errorCode, 'jmhz_signing_') => 422,
            str_starts_with($exception->errorCode, 'jmhz_vrep_') => 502,
            default => 422,
        };

        return $this->noStore(
            Json::error($response, $exception->errorCode, $exception->getMessage(), $status),
        );
    }

    private function queryVariableSymbol(Request $request): ?string
    {
        $value = $request->getQueryParams()['variable_symbol'] ?? null;
        if (!is_string($value) || preg_match('/^[0-9]{1,10}$/D', $value) !== 1) {
            return null;
        }

        return $value;
    }

    private function environment(Request $request): ?string
    {
        $body = $request->getParsedBody();
        $value = is_array($body) ? ($body['environment'] ?? null) : null;
        if (!is_string($value)) {
            $value = $request->getQueryParams()['environment'] ?? 'production';
        }

        return in_array($value, ['test', 'production'], true) ? $value : null;
    }

    /** @param array<string,string> $args */
    private function id(array $args, string $key): int
    {
        $value = $args[$key] ?? '';
        if (preg_match('/^[1-9][0-9]*$/D', $value) !== 1) {
            throw new \InvalidArgumentException("{$key} musí být kladné celé číslo.");
        }

        return (int) $value;
    }

    private function invalid(Response $response, string $message): Response
    {
        return $this->noStore(Json::error($response, 'validation_failed', $message, 422));
    }

    private function noStore(Response $response): Response
    {
        return $response
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Pragma', 'no-cache');
    }

    private function authorize(
        Request $request,
        Response $response,
        AccessLevel $level = AccessLevel::WRITE,
    ): ?Response {
        // Odeslání úředního podání jménem firmy se nikdy nespouští přes token:
        // token se dá odcizit a na rozdíl od relace u něj není druhý faktor.
        if (!RequestAuthorization::actsAsSession($request)) {
            return Json::sessionRequired($response);
        }
        $error = null;
        if (!$this->requirePermission($request, $response, 'payroll.submissions', $level, $error)) {
            return $error;
        }
        if (!$this->requirePayrollEnabled($request, $response, $this->access, $error)) {
            return $error;
        }

        return null;
    }
}
