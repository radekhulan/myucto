<?php

declare(strict_types=1);

namespace MyInvoice\Service\Nonprofit\Funding;

use MyInvoice\Security\AccessLevel;
use MyInvoice\Security\CrossSupplierAuthorization;
use MyInvoice\Security\FrameworkScopePolicy;
use MyInvoice\Security\RequestAuthorization;
use MyInvoice\Service\Accounting\Reports\JournalDocumentPackageService;
use MyInvoice\Service\Accounting\Reports\ReportException;
use MyInvoice\Service\Nonprofit\Funding\Work\FundingWorkException;
use MyInvoice\Service\Tax\Nonprofit\NonprofitTaxAssessmentException;

/**
 * Zdroj financování jako vstup balíčku podkladů ({@see JournalDocumentPackageService}, #356). Úloha si
 * pamatuje jen který zdroj, doklady a stav vazeb čte až ve chvíli, kdy se balíček skládá.
 *
 * Výběr v úloze: `basis` = `work` (`period_id`, `source_id`) nebo `confirmed` (`source_key`);
 * název a období zdroje (`title`, `period_from`, `period_to`) slouží jen k popisu v seznamu balíčků.
 */
final class FundingDocumentPackageSource
{
    public const WORK = 'work';
    public const CONFIRMED = 'confirmed';

    public function __construct(
        private readonly FundingDocumentListService $lists,
        private readonly FrameworkScopePolicy $frameworkScope,
        private readonly CrossSupplierAuthorization $authorization,
    ) {}

    /**
     * @param array<string,mixed> $selection
     * @return array<string,mixed> neprázdná soupiska zdroje ({@see FundingDocumentListService})
     * @throws ReportException zdroj neexistuje, je zrušený, prázdný nebo nad limit balíčku
     */
    public function documentList(int $supplierId, array $selection, ?string $preparedBy, int $maxDocuments): array
    {
        try {
            $list = ($selection['basis'] ?? null) === self::WORK
                ? $this->lists->work($supplierId, (int) ($selection['period_id'] ?? 0), (int) ($selection['source_id'] ?? 0), $preparedBy, $maxDocuments)
                : $this->lists->confirmed($supplierId, (string) ($selection['source_key'] ?? ''), $preparedBy, $maxDocuments);
        } catch (FundingWorkException|NonprofitTaxAssessmentException $e) {
            throw new ReportException($e->errorCode, $e->getMessage(), $e->httpStatus);
        } catch (ReportException $e) {
            // Limit soupisky mluví o jedné soupisce, balíček má nižší strop a jinou radu.
            if ($e->errorCode !== 'too_many_rows') {
                throw $e;
            }
            throw new ReportException('too_many_rows', 'Zdroj má pro jeden balíček příliš mnoho dokladů nebo přiřazených nákladů. '
                . 'Soupisku jde stáhnout samostatně až do 5 000 dokladů a 20 000 přiřazených nákladů, originály k ní přiložte zvlášť. Limit dokladů balíčku: ' . $maxDocuments, 422);
        }
        if ($list['funding']['cancelled']) {
            throw new ReportException('funding_source_cancelled', 'Zdroj je zrušený, podklady k vyúčtování k němu nejde připravit.', 409);
        }
        if ($list['documents'] === []) {
            throw new ReportException('empty_selection', 'Zdroj nemá přiřazený žádný doklad.', 422);
        }
        return $list;
    }

    /** Nad limit velikosti: filtr k zúžení zdroj nemá, ale limit dokladů už splnil, takže jeho soupiska stáhnout jde. */
    public static function tooLarge(string $maxMegabytes, bool $withOptionalDocuments): ReportException
    {
        return new ReportException('too_large', 'Soubory zdroje se nevejdou do jednoho balíčku. '
            . ($withOptionalDocuments ? 'Zkuste to bez volitelných účetních dokladů a dokladů o úhradě, nebo stáhněte jen soupisku a originály přiložte zvlášť. '
                : 'Stáhněte jen soupisku a originály přiložte zvlášť. ')
            . 'Limit v MB: ' . $maxMegabytes, 422);
    }

    /** Evidence zdrojů je jen pro nevýdělečné organizace (podle právní formy) a firmy s rámcem 504, stejně jako cesty modulu. */
    public function availableFor(int $supplierId): bool
    {
        return $this->frameworkScope->allows($supplierId, FrameworkScopePolicy::NONPROFIT_504);
    }

    /**
     * Ověření těsně před sestavením: aktivní uživatel, členství ve firmě, čtení účetnictví a přístupy, se kterými
     * úlohu spustil. Úlohu ze zdroje zakládá jen přihlášená relace, proto se práva posuzují jako v ní.
     *
     * @param array<string,mixed> $access přístupy uložené při spuštění
     * @throws ReportException 403 access_changed nebo framework_changed
     */
    public function assertStillAllowed(int $supplierId, ?int $userId, array $access): void
    {
        $request = $userId === null ? null : $this->authorization->backgroundRequestFor($userId, $supplierId);
        if ($request !== null) {
            if (!$this->availableFor($supplierId)) {
                throw new ReportException('framework_changed', 'Firma už nemá přístup ke Grantům, podklady zdroje proto nejde připravit. Agenda je jen pro nevýdělečné organizace a firmy účtující podle vyhlášky 504/2002 Sb.', 403);
            }
            $request = RequestAuthorization::asSessionStartedJob($request);
            if (RequestAuthorization::allows($request, 'accounting', AccessLevel::READ)
                && JournalDocumentPackageService::accessStillGranted($access,
                    JournalDocumentPackageService::accessFromRequest($request, ($access['accounting_document'] ?? []) !== []))) {
                return;
            }
        }
        throw new ReportException('access_changed', 'Od spuštění balíčku se změnila vaše oprávnění k podkladům. Připravte balíček znovu.', 403);
    }
}
