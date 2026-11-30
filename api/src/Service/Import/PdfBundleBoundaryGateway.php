<?php

declare(strict_types=1);

namespace MyInvoice\Service\Import;

interface PdfBundleBoundaryGateway
{
    /** @return array{ok:bool,text?:string,error?:string} */
    public function detectPdfBundle(int $supplierId, string $pdfBytes, int $pageCount): array;
}
