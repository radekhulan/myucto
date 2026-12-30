<?php

declare(strict_types=1);

namespace MyInvoice\Service\Payroll\Submission\HealthInsurance;

enum HealthInsurerIsdsAttachmentFormat: string
{
    case Xml = 'xml';
    case TextPdf = 'text_pdf';
    /** Jedna zpráva s oběma podobami: PDF je hlavní příloha, XML další. */
    case TextPdfAndXml = 'text_pdf_and_xml';
    case None = 'none';

    public static function fromParts(bool $pdf, bool $xml): self
    {
        return match (true) {
            $pdf && $xml => self::TextPdfAndXml,
            $pdf => self::TextPdf,
            $xml => self::Xml,
            default => self::None,
        };
    }

    public function hasXml(): bool
    {
        return $this === self::Xml || $this === self::TextPdfAndXml;
    }

    public function hasPdf(): bool
    {
        return $this === self::TextPdf || $this === self::TextPdfAndXml;
    }
}
