<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\Jmhz;

use DOMDocument;
use DOMXPath;

final readonly class JmhzMonthlyXmlLayout
{
    private function __construct(
        public JmhzSpecVersion $version,
        private string $submissionNamespace,
        public string $formNamespace,
        public string $formsPath,
        public string $formHeaderPath,
    ) {}

    public static function forRoot(string $name, string $namespace): ?self
    {
        if ($name !== 'jmhz') {
            return null;
        }

        return match ($namespace) {
            JmhzSchemaCatalog::NS_PODANI => new self(
                JmhzSpecVersion::V2026,
                $namespace,
                JmhzSchemaCatalog::NS_FORM,
                'p:formulareOsob/p:formularOsoby',
                'p:hlavicka/p:',
            ),
            JmhzSchemaCatalog::NS_PODANI_2027 => new self(
                JmhzSpecVersion::V2027,
                $namespace,
                JmhzSchemaCatalog::NS_FORM_2027,
                'p:formulareZamestnani/f:formularZamestnani',
                'f:hlavicka/f:',
            ),
            default => null,
        };
    }

    public static function fromDocument(DOMDocument $document): ?self
    {
        $root = $document->documentElement;

        return $root === null ? null : self::forRoot($root->localName, (string) $root->namespaceURI);
    }

    public function xpath(DOMDocument $document): DOMXPath
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('p', $this->submissionNamespace);
        $xpath->registerNamespace('f', $this->formNamespace);

        return $xpath;
    }
}
