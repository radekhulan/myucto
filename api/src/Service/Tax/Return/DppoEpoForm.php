<?php

declare(strict_types=1);

namespace MyInvoice\Service\Tax\Return;

use DOMDocument;
use DOMElement;

final class DppoEpoForm
{
    public const ROOT_DOCUMENTS = ['DPPDP9' => 'DP9', 'DPPD10' => 'D10'];

    public static function element(DOMDocument $document): ?DOMElement
    {
        $root = $document->documentElement;
        if ($root === null) {
            return null;
        }
        if (isset(self::ROOT_DOCUMENTS[$root->tagName])) {
            return $root;
        }
        if ($root->tagName !== 'Pisemnost') {
            return null;
        }

        $form = null;
        foreach ($root->childNodes as $child) {
            if ($child instanceof DOMElement && isset(self::ROOT_DOCUMENTS[$child->tagName])) {
                if ($form !== null) {
                    return null;
                }
                $form = $child;
            }
        }
        return $form;
    }

    public static function matchesDocument(DOMElement $form, string $document): bool
    {
        return (self::ROOT_DOCUMENTS[$form->tagName] ?? null) === $document
            || ($form->tagName === 'DPPDP9' && $document === '');
    }
}
