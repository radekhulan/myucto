<?php

declare(strict_types=1);

namespace MyInvoice\Service\Pdf\DocumentMerge;

use setasign\Fpdi\PdfParser\Type\PdfArray;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfIndirectObjectReference;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfType;

/** Vrstvy PDF vypnuté ve výchozím zobrazení. Kopie strany je nemá, jejich obsah by na ní byl vidět vždy. */
final readonly class PdfLayers
{
    /** @param array<int,true> $hidden čísla objektů vypnutých vrstev */
    private function __construct(public array $hidden, private \Closure $resolve) {}

    /** @param \Closure(PdfType):PdfType $resolve */
    public static function of(PdfDictionary $catalog, \Closure $resolve): self
    {
        $properties = $resolve(PdfDictionary::get($catalog, 'OCProperties'));
        if (!$properties instanceof PdfDictionary) {
            return new self([], $resolve);
        }
        $configuration = $resolve(PdfDictionary::get($properties, 'D'));
        $configuration = $configuration instanceof PdfDictionary ? $configuration : new PdfDictionary();
        $numbers = static function (PdfDictionary $from, string $key) use ($resolve): array {
            $list = $resolve(PdfDictionary::get($from, $key));
            $references = $list instanceof PdfArray ? array_filter($list->value, static fn (PdfType $v): bool => $v instanceof PdfIndirectObjectReference) : [];
            return array_fill_keys(array_map(static fn (PdfIndirectObjectReference $v): int => $v->value, $references), true);
        };
        $base = $resolve(PdfDictionary::get($configuration, 'BaseState'));
        $hidden = $base instanceof PdfName && $base->value === 'OFF' ? array_diff_key($numbers($properties, 'OCGs'), $numbers($configuration, 'ON')) : [];
        return new self($hidden + $numbers($configuration, 'OFF'), $resolve);
    }

    /** @param PdfType $membership hodnota `/OC`: vrstva, nebo skupina vrstev s pravidlem */
    public function hides(PdfType $membership): bool
    {
        if ($this->hidden === []) {
            return false;
        }
        if ($membership instanceof PdfIndirectObjectReference && isset($this->hidden[$membership->value])) {
            return true;
        }
        $group = ($this->resolve)($membership);
        if (!$group instanceof PdfDictionary) {
            return false;
        }
        $layers = PdfDictionary::get($group, 'OCGs');
        if ($layers instanceof PdfIndirectObjectReference && !isset($this->hidden[$layers->value])) {
            $layers = ($this->resolve)($layers);
        }
        $visible = [];
        foreach ($layers instanceof PdfArray ? $layers->value : [$layers] as $layer) {
            if ($layer instanceof PdfIndirectObjectReference) {
                $visible[] = !isset($this->hidden[$layer->value]);
            }
        }
        if ($visible === []) {
            return false;
        }
        $policy = ($this->resolve)(PdfDictionary::get($group, 'P'));
        return !match ($policy instanceof PdfName ? $policy->value : 'AnyOn') {
            'AllOn'  => !in_array(false, $visible, true),
            'AnyOff' => in_array(false, $visible, true),
            'AllOff' => !in_array(true, $visible, true),
            default  => in_array(true, $visible, true),
        };
    }
}
