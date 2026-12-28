<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use MyInvoice\Infrastructure\Database\Connection;
use MyInvoice\Repository\AccountingFrameworkRepository;
use MyInvoice\Repository\AccountingModeRepository;
use MyInvoice\Repository\AccountingPeriodRepository;
use MyInvoice\Service\Accounting\AccountingFrameworkService;
use MyInvoice\Service\Accounting\FiscalPeriodKey;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoAcceptanceService;
use MyInvoice\Service\Tax\Nonprofit\NonprofitDppoFilingGate;

final class AccountingDecreeService
{
    /** Přiznání nese výkazy podle vyhlášky 500, firma má uloženou jinou (501 až 503, 325, 410). */
    public const OTHER_DECREE = 'Aplikace sestavuje výkazy přiznání jen podle vyhlášky 500, závěrka firmy se podle nastavení řídí jinou, proto se XML přiznání nevydá. '
        . 'Vyhlášku opravte v Nastavení → Daně a účetnictví → Účetní vyhláška závěrky, nebo přiznání podejte ručně v portálu EPO. Vyhláška v nastavení firmy: ';

    public function __construct(private readonly Connection $db) {}

    public function forDate(int $supplierId, string $date): string
    {
        $mode = (new AccountingModeRepository($this->db))->forDate($supplierId, $date);
        if ($mode === 'double_entry') {
            $frameworks = new AccountingFrameworkService($this->db, new AccountingFrameworkRepository($this->db));
            return match ($frameworks->forDate($supplierId, $date)) {
                AccountingFrameworkService::CZ_504 => '504',
                default => '500',
            };
        }

        $stmt = $this->db->pdo()->prepare('SELECT tax_accounting_decree FROM supplier WHERE id = ?');
        $stmt->execute([$supplierId]);
        return trim((string) ($stmt->fetchColumn() ?: TaxpayerTypeCodebook::SUPPORTED_DECREE));
    }

    public function forYear(int $supplierId, int $year): string
    {
        $period = (new AccountingPeriodRepository($this->db))->findByYear($supplierId, $year);
        return $this->forDate($supplierId, (string) ($period['starts_on'] ?? sprintf('%04d-01-01', FiscalPeriodKey::year($year))));
    }

    public function assertDppoSupported(int $supplierId, int $year, string $operation = Dppo504CapabilityService::COMPUTE): string
    {
        $period = (new AccountingPeriodRepository($this->db))->findByYear($supplierId, $year);
        // Struktura EPO závisí na typu přiznání jen u začátku 31. 12. 2025, jinde typ netřeba zjišťovat.
        $returnType = $period !== null && !EpoFormPeriods::dppoAcceptsStart((string) $period['starts_on'], endsOn: (string) $period['ends_on'])
            ? (new DppoReturnType($this->db))->forPeriod($supplierId, $period)
            : DppoReturnType::REGULAR;
        return $this->assertDppoPeriodSupported(
            $supplierId,
            (string) ($period['starts_on'] ?? sprintf('%04d-01-01', FiscalPeriodKey::year($year))),
            (string) ($period['ends_on'] ?? sprintf('%04d-12-31', FiscalPeriodKey::year($year))),
            $operation,
            $returnType,
        );
    }

    public function assertDppoPeriodSupported(int $supplierId, string $startsOn, string $endsOn, string $operation = Dppo504CapabilityService::COMPUTE, string $returnType = 'A'): string
    {
        $decree = $this->forDate($supplierId, $startsOn);
        $dates = [$startsOn, $endsOn, ...(new AccountingModeRepository($this->db))->effectiveDatesBetween($supplierId, $startsOn, $endsOn)];
        foreach ((new AccountingFrameworkRepository($this->db))->listForTenant($supplierId) as $row) if ($row['effective_from'] > $startsOn && $row['effective_from'] < $endsOn) $dates[] = $row['effective_from'];
        foreach (array_unique($dates) as $date) if ($this->forDate($supplierId, $date) !== $decree) throw new TaxReturnException('nonprofit_dppo_mixed_framework', 'DPPO vyžaduje stejný účetní rámec v celém skutečném zdaňovacím období.', 422);
        if ($decree === '504') {
            foreach (array_unique($dates) as $date) if ((new AccountingModeRepository($this->db))->forDate($supplierId, $date) !== 'double_entry') throw new TaxReturnException('nonprofit_dppo_accounting_mode_required', 'Nativní504 vyžaduje podvojné účetnictví v celém skutečném období.',422);
            $q=$this->db->pdo()->prepare('SELECT id FROM accounting_periods WHERE supplier_id=? AND starts_on=? AND ends_on=?');$q->execute([$supplierId,$startsOn,$endsOn]);
            if ($q->fetchColumn() === false) throw new TaxReturnException('nonprofit_dppo_period_required', 'DPPO504 vyžaduje celé skutečné účetní období.',422);
            $this->assert504Capability($supplierId, $operation, $startsOn, $endsOn, $returnType);
        } else self::assertSupportedDecree($decree);
        return $decree;
    }

    /** @return ?string vyhláška platná pro období v XML, null u jiného formuláře */
    public function assertDppoSubmissionSupported(int $supplierId, array $submission, bool $requireCurrent = false): ?string
    {
        return $this->assertDppoArtifactSupported($supplierId, $submission, Dppo504CapabilityService::SUBMIT, $requireCurrent);
    }

    public function assertDppoExportSupported(int $supplierId, array $submission, bool $requireCurrent = false): void
    {
        $this->assertDppoArtifactSupported($supplierId, $submission, Dppo504CapabilityService::EXPORT_XML, $requireCurrent);
    }

    private function assertDppoArtifactSupported(int $supplierId, array $submission, string $operation, bool $requireCurrent): ?string
    {
        if (!in_array(strtolower((string) ($submission['form_code'] ?? '')), ['dppdp9', 'dppd10'], true)) {
            return null;
        }
        $submitting = $operation === Dppo504CapabilityService::SUBMIT;
        $dom = \MyInvoice\Service\Xml\SafeXmlLoader::tryLoad((string) ($submission['xml_content'] ?? ''));
        $form = $dom === null ? null : DppoEpoForm::element($dom);
        $header = $form === null ? null : (new \DOMXPath($dom))->query('./VetaD', $form)?->item(0);
        if ($header instanceof \DOMElement) {
            $declaredDecree = $header->getAttribute('uv_vyhl');
            $startsOn = $this->xmlDate($header->getAttribute('zdobd_od'));
            $endsOn = $this->xmlDate($header->getAttribute('zdobd_do'));
            // Přiznání 500 bez přílohy závěrky atribut uv_vyhl nenese; neuvedený rámec
            // je v rozporu jen s obdobím 504, které uv_vyhl vždy zapisuje.
            $effectiveDecree = $startsOn === null ? null : $this->forDate($supplierId, $startsOn);
            if ($effectiveDecree !== null && ($declaredDecree === '' ? $effectiveDecree === '504' : $effectiveDecree !== $declaredDecree)) {
                if ($declaredDecree === TaxpayerTypeCodebook::SUPPORTED_DECREE && $effectiveDecree !== '504') {
                    throw new TaxReturnException('dppo_accounting_framework_not_supported', self::OTHER_DECREE . $effectiveDecree, 422);
                }
                throw new TaxReturnException('dppo_accounting_framework_not_supported', 'Účetní rámec v DPPO neodpovídá rámci platnému pro skutečné zdaňovací období.', 422);
            }
            if ($startsOn !== null && $endsOn !== null) {
                $returnType = $header->getAttribute('typ_dapdpp') ?: 'A';
                $decree = $this->assertDppoPeriodSupported($supplierId, $startsOn, $endsOn, returnType: $returnType);
                $expectedForm = EpoFormPeriods::dppoFormCode($startsOn, $returnType, $endsOn);
                $actualForm = strtolower($form->tagName);
                if ($submitting) {
                    if ($expectedForm === null) {
                        throw new TaxReturnException('dppo_form_period_not_supported', EpoFormPeriods::dppoUnsupportedWarning($startsOn), 422);
                    }
                    $document = $header->getAttribute('dokument');
                    if ($actualForm !== $expectedForm || !DppoEpoForm::matchesDocument($form, $document) || ($actualForm === 'dppd10' && $document === '')) {
                        throw new TaxReturnException('dppo_form_generation_mismatch', 'Pro toto období použijte XML přiznání ve struktuře ' . strtoupper($expectedForm) . '. Vytvořte nové podání ze správné verze přiznání.', 422);
                    }
                }
                if ($decree === '504') {
                    if ($submitting || $actualForm === $expectedForm) {
                        $this->assert504Capability($supplierId, $operation, $startsOn, $endsOn, $returnType);
                    }
                    (new NonprofitDppoFilingGate($this->db))->submission($supplierId, $submission, $requireCurrent);
                }
                return $decree;
            }
            if ($declaredDecree === '504') {
                throw new TaxReturnException('nonprofit_dppo_period_required', 'DPPO 504 vyžaduje platný skutečný interval účetního období.', 422);
            }
        }
        if ($submitting) {
            throw new TaxReturnException('dppo_form_period_required', 'Pro odeslání DPPO je nutná platná hlavička XML se začátkem a koncem zdaňovacího období.', 422);
        }
        return $this->assertDppoSupported($supplierId, (int) $submission['period_year'], $operation);
    }

    private function assert504Capability(int $supplierId, string $operation, string $startsOn, string $endsOn, string $returnType): void
    {
        $formCode = EpoFormPeriods::dppoFormCode($startsOn, $returnType, $endsOn);
        $accepted = $operation !== Dppo504CapabilityService::COMPUTE && $formCode !== null
            && (new NonprofitDppoAcceptanceService($this->db))->isAccepted($supplierId, $formCode);
        (new Dppo504CapabilityService())->assert($operation, $startsOn, $endsOn, $returnType, $accepted);
    }

    private function xmlDate(string $date): ?string
    {
        if (preg_match('/^(\d{1,2})\.(\d{1,2})\.(\d{4})$/D', trim($date), $parts) !== 1
            || !checkdate((int) $parts[2], (int) $parts[1], (int) $parts[3])) {
            return null;
        }
        return sprintf('%04d-%02d-%02d', (int) $parts[3], (int) $parts[2], (int) $parts[1]);
    }

    public static function assertSupportedDecree(string $decree): void
    {
        if ($decree === '504') {
            throw new TaxReturnException(
                'dppo_accounting_framework_not_supported',
                'Výpočet, export a podání DPPO podle vyhlášky 504 zatím nejsou podporovány. Přiznání zpracujte externě; potvrzenou daň lze zaúčtovat ručně.',
                422,
            );
        }
    }
}
