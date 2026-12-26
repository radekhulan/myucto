<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Nonprofit\Authoritative;

/** Změny uloženého zadání pro {@see J6CorrectedCalculation}. */
final readonly class J6Correction
{
    /** Přípona pomocného neuznaného nákladu, do jehož fondu se oprava přesune. */
    private const string HOST = ':fond';

    /**
     * @param array<string,array<string,mixed>> $decisions řádek => změněná pole rozhodnutí
     * @param array<string,true> $allowed opravy, které se posoudí, jako by jejich účet nebo doklad nedaňový nebyl
     * @param array<string,true> $moved záporné opravy přesunuté do vlastního fondu, mimo fond hrazeného nákladu
     */
    public function __construct(
        public array $decisions,
        public array $allowed,
        public array $moved,
    ) {}

    public static function host(string $id): string { return $id . self::HOST; }
}
