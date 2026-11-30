<?php

namespace App\Modules\Reports\Domain\Pdf;

use App\Support\Http\ApiException;

/**
 * No PDFs on this computer (REPORTS_PDF_DRIVER=off): for demos on a PC
 * without Docker, where there is no Gotenberg. Report cards are still made,
 * published and shown on screen, just without a PDF; "Download PDF" and the
 * fee report's PDF export answer `pdf_unavailable`. Allowed only when
 * APP_ENV=local (ReportsServiceProvider), like the log mailer.
 */
class OffPdfRenderer implements PdfRenderer
{
    public const MESSAGE = "PDFs aren't available on this computer. They are made only where the PDF service runs (the normal setup).";

    public static function active(): bool
    {
        return config('reports.pdf.driver') === 'off';
    }

    public function render(string $html): string
    {
        throw self::unavailable();
    }

    public static function unavailable(): ApiException
    {
        return new ApiException('pdf_unavailable', self::MESSAGE, 409);
    }
}
