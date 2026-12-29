<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll;

use DomainException;
use Mpdf\Mpdf;
use Mpdf\Output\Destination;
use MyInvoice\Http\IsoDate;
use MyInvoice\Infrastructure\Config\RuntimePaths;
use MyInvoice\Service\Pdf\MpdfFontConfig;
use UnexpectedValueException;

final class PayrollTaxpayerDeclarationPdf
{
    public const MAX_CHILDREN = 5;

    private const PATTERNS = [2026 => 27, 2027 => 28];

    /** @var array<string, array{float, float, float}> Levý okraj, účaří a šířka v mm. */
    private const COMMON_FIELDS = [
        'period' => [152.5, 28.1, 37.5],
        'employer_name' => [41.4, 49.4, 151.1],
        'employer_address' => [25.8, 55.8, 166.7],
        'last_name' => [26.0, 69.5, 50.8],
        'first_name' => [93.6, 69.5, 38.2],
        'birth_number' => [153.2, 69.5, 39.3],
        'address_continued' => [15.2, 82.7, 177.3],
        'document' => [84.3, 96.6, 42.4],
        'document_country' => [170.3, 96.6, 22.2],
        'tax_country' => [170.3, 102.8, 22.2],
    ];

    private const FIELDS_BY_PATTERN = [
        27 => [
            'address' => [68.5, 75.7, 124.0],
            'birth_date' => [85.7, 89.7, 106.8],
            'tax_id' => [85.7, 102.8, 32.5],
        ],
        28 => [
            'last_name' => [26.0, 69.5, 53.6],
            'address' => [46.6, 75.7, 94.2],
            'postal_code' => [151.7, 75.7, 40.8],
            'tax_id' => [90.5, 102.8, 27.1],
            'foreign_address' => [45.1, 108.7, 147.4],
        ],
    ];

    private const CLAIM_BASELINES = [
        27 => ['basic' => 131.8, 'first_second' => 148.8, 'third' => 165.8, 'ztp_p' => 182.7],
        28 => ['basic' => 139.5, 'first_second' => 149.9, 'third' => 167.6, 'ztp_p' => 182.0, 'student' => 192.3],
    ];

    private const FIRST_CHILD_BASELINE = [27 => 232.6, 28 => 237.8];
    private const CHILD_ROW_HEIGHT = 4.46;

    private const LATE_MARK = 'XD';
    private const LATE_DECLARATION_FIELD = [67.6, 37.4, 14.9];
    private const LATE_CHILDREN_BASELINE = [27 => 206.6, 28 => 211.8];

    public static function patternForYear(int $year): int
    {
        return self::PATTERNS[$year] ?? throw new DomainException(
            "Pro rok {$year} není k dispozici ověřený vzor prohlášení poplatníka.",
        );
    }

    public function render(array $person, int $year, int $monthFrom, int $monthTo, bool $late = false): string
    {
        $pattern = self::patternForYear($year);
        if ($monthFrom < 1 || $monthTo > 12 || $monthFrom > $monthTo) {
            throw new DomainException('Neplatné období prohlášení poplatníka.');
        }

        $tmpDir = RuntimePaths::storage('cache/mpdf');
        if (!is_dir($tmpDir)) {
            @mkdir($tmpDir, 0755, true);
        }
        $pdf = new Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'margin_left' => 0,
            'margin_right' => 0,
            'margin_top' => 0,
            'margin_bottom' => 0,
            'tempDir' => $tmpDir,
            'autoPageBreak' => false,
            ...MpdfFontConfig::options(),
        ]);

        try {
            $source = dirname(__DIR__, 3) . "/resources/payroll/taxpayer-declarations/5457_{$pattern}.pdf";
            if ($pdf->SetSourceFile($source) !== 2) {
                throw new UnexpectedValueException('Tiskopis prohlášení poplatníka musí mít dvě strany.');
            }
            $pdf->SetTitle("Prohlášení poplatníka {$year}");
            $pdf->SetCreator('MyÚčto.cz');

            $pdf->AddPage();
            $pdf->UseTemplate($pdf->ImportPage(1), 0, 0, 210, 297);
            $pdf->SetTextColor(0, 0, 0);
            $fields = array_replace(self::COMMON_FIELDS, self::FIELDS_BY_PATTERN[$pattern]);
            $period = match (true) {
                $monthFrom === 1 && $monthTo === 12 => (string) $year,
                $monthFrom === $monthTo => sprintf('%02d/%d', $monthFrom, $year),
                default => sprintf('%02d–%02d/%d', $monthFrom, $monthTo, $year),
            };
            $this->text($pdf, $fields['period'], $period, center: true, fontSize: 10);
            $this->fillIdentity($pdf, $person, $pattern, $fields);
            if ($late) {
                $this->text($pdf, self::LATE_DECLARATION_FIELD, self::LATE_MARK, center: true, fontSize: 11);
            }
            $lateMonths = match (true) {
                !$late => null,
                $monthFrom === $monthTo => (string) $monthFrom,
                default => "{$monthFrom}–{$monthTo}",
            };
            $this->fillClaims($pdf, $person, $pattern, $lateMonths);

            $pdf->AddPage();
            $pdf->UseTemplate($pdf->ImportPage(2), 0, 0, 210, 297);

            return $pdf->Output('', Destination::STRING_RETURN);
        } finally {
            $pdf->cleanup();
        }
    }

    private function fillIdentity(Mpdf $pdf, array $person, int $pattern, array $fields): void
    {
        foreach (['employer_name', 'employer_address', 'last_name', 'first_name'] as $name) {
            $this->text($pdf, $fields[$name], (string) ($person[$name] ?? ''));
        }

        $birthNumber = trim((string) ($person['birth_number'] ?? ''));
        $birthDate = $this->birthDate((string) ($person['birth_date'] ?? ''));
        $citizenship = $person['citizenship_country_code'] ?? '';
        $foreignCitizen = $citizenship !== '' && $citizenship !== 'CZ';
        if ($pattern === 28 && $birthNumber === '' && $foreignCitizen) {
            $birthNumber = $birthDate;
        }
        $this->text($pdf, $fields['birth_number'], $birthNumber);

        $nonresident = ($person['nonresident'] ?? false) === true;
        $address = (string) ($person['address'] ?? '');
        $postalCode = (string) ($person['postal_code'] ?? '');
        $foreignAddress = $nonresident ? (string) ($person['foreign_address'] ?? '') : '';
        if ($pattern === 27) {
            $address = trim($address . ' ' . $postalCode);
            $address = $address === '' ? $foreignAddress : $address;
        }
        $this->address($pdf, $fields['address'], $fields['address_continued'], $address);
        if ($pattern === 28) {
            $this->text($pdf, $fields['postal_code'], $postalCode);
        }

        if ($nonresident) {
            $document = trim(($person['document_type'] ?? '') . ' ' . ($person['document_number'] ?? ''));
            $this->text($pdf, $fields['document'], $document);
            foreach (['document_country', 'tax_id', 'tax_country'] as $name) {
                $this->text($pdf, $fields[$name], (string) ($person[$name] ?? ''));
            }
            if ($pattern === 27) {
                $this->text($pdf, $fields['birth_date'], $birthDate);
            } else {
                $this->text($pdf, $fields['foreign_address'], $foreignAddress);
            }
        }
    }

    /** @param ?string $lateMonths Měsíce dodatečného uplatnění podle § 38k odst. 7 ZDP; `null` = řádné prohlášení. */
    private function fillClaims(Mpdf $pdf, array $person, int $pattern, ?string $lateMonths): void
    {
        $claims = $person['claims'] ?? [];
        $disability = $claims['disability'] ?? 'none';
        $checks = [
            'basic' => ($claims['basic'] ?? false) === true,
            'first_second' => $disability === 'first_second',
            'third' => $disability === 'third',
            'ztp_p' => ($claims['ztp_p'] ?? false) === true,
            'student' => ($claims['student'] ?? false) === true,
        ];
        foreach (self::CLAIM_BASELINES[$pattern] as $name => $baseline) {
            if ($checks[$name]) {
                // Podle upozornění na tiskopisu se měsíce neuvádějí u základní slevy.
                $mark = match (true) {
                    $lateMonths === null => 'X',
                    $name === 'basic' => self::LATE_MARK,
                    default => self::LATE_MARK . ' ' . $lateMonths,
                };
                $this->text($pdf, [10.1, $baseline, 17.9], $mark, center: true, fontSize: 11);
            }
        }

        $selected = $claims['children'] ?? [];
        if (count($selected) > self::MAX_CHILDREN) {
            throw new DomainException('Na tiskopis lze předvyplnit nejvýše pět dětí.');
        }
        if (array_filter($selected, static fn (array $child): bool => $child['order'] > 0) === []) {
            return;
        }

        if ($lateMonths !== null) {
            $this->text($pdf, [92.1, self::LATE_CHILDREN_BASELINE[$pattern], 14.8], self::LATE_MARK, center: true, fontSize: 11);
        }
        $children = array_column($person['children'] ?? [], null, 'id');
        foreach (array_values($selected) as $index => $selection) {
            $child = $children[$selection['id']] ?? throw new DomainException(
                'Vybrané dítě není v evidenci pro zvolené období.',
            );
            $order = $selection['order'];
            $baseline = self::FIRST_CHILD_BASELINE[$pattern] + ($index * self::CHILD_ROW_HEIGHT);
            $identifier = trim((string) ($child['birth_number'] ?? ''));
            if ($identifier === '' && $pattern === 28) {
                $identifier = $this->birthDate((string) ($child['birth_date'] ?? ''));
            }
            $this->text($pdf, [11.4, $baseline, 32.8], (string) ($child['first_name'] ?? ''));
            $this->text($pdf, [46.6, $baseline, 41.5], (string) ($child['last_name'] ?? ''));
            $this->text($pdf, [90.6, $baseline, 22.4], $identifier, center: true);
            $this->text($pdf, [114.4, $baseline, 30.7], $order === 0 ? 'N' : "{$order}.", center: true);
            if ($order > 0 && ($child['ztp_p'] ?? false) === true) {
                $this->text($pdf, [145.3, $baseline, 14.5], 'X', center: true);
            }
            if ($order > 0 && ($child['adult_eligible'] ?? false) === true) {
                $this->text($pdf, [159.9, $baseline, 15.7], 'X', center: true);
            }
            if ($order > 0 && $lateMonths !== null) {
                $this->text($pdf, [176.3, $baseline, 22.8], $lateMonths, center: true);
            }
        }
    }

    private function birthDate(string $date): string
    {
        if (!IsoDate::isValid($date)) {
            return '';
        }

        [$year, $month, $day] = explode('-', $date);

        return "{$day}.{$month}.{$year}";
    }

    private function address(Mpdf $pdf, array $field, array $continued, string $address): void
    {
        $words = explode(' ', $this->singleLine($address));
        $pdf->SetFont(MpdfFontConfig::DEFAULT_FONT, '', 9);
        $firstLine = array_shift($words);
        $secondLine = '';
        foreach ($words as $index => $word) {
            $candidate = $firstLine . ' ' . $word;
            if ($pdf->GetStringWidth($candidate, false) > $field[2]) {
                $secondLine = implode(' ', array_slice($words, $index));
                break;
            }
            $firstLine = $candidate;
        }
        $this->text($pdf, $field, $firstLine);
        $this->text($pdf, $continued, $secondLine);
    }

    private function singleLine(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    private function text(Mpdf $pdf, array $field, string $value, bool $center = false, int $fontSize = 9): void
    {
        $value = $this->singleLine($value);
        if ($value === '') {
            return;
        }
        [$left, $baseline, $width] = $field;
        $pdf->SetFont(MpdfFontConfig::DEFAULT_FONT, '', $fontSize);
        $textWidth = $pdf->GetStringWidth($value);
        if ($textWidth > $width) {
            $pdf->SetFontSize($fontSize * $width / $textWidth);
            $textWidth = $pdf->GetStringWidth($value, false);
        }
        $pdf->WriteText($left + ($center ? ($width - $textWidth) / 2 : 0), $baseline, $value);
    }
}
