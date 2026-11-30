<?php

namespace App\Modules\Reports;

use App\Modules\Reports\Domain\Pdf\FakePdfRenderer;
use App\Modules\Reports\Domain\Pdf\GotenbergRenderer;
use App\Modules\Reports\Domain\Pdf\OffPdfRenderer;
use App\Modules\Reports\Domain\Pdf\PdfRenderer;
use App\Support\Models\ClosedYears;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;

/**
 * Reports: the grading engine, report card templates, background
 * generation and publishing (PDF with a QR code), public verification,
 * versioned re-issue and the year-end promotion wizard.
 */
class ReportsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One lookup per year per request or job.
        $this->app->scoped(ClosedYears::class);

        $this->app->bind(PdfRenderer::class, function (): PdfRenderer {
            $driver = (string) config('reports.pdf.driver');

            // `off` (no PDFs) is for a demo PC without Docker only: anywhere else it is refused, like the log mailer.
            if ($driver === 'off') {
                return $this->app->environment('local')
                    ? new OffPdfRenderer
                    : throw new RuntimeException('REPORTS_PDF_DRIVER [off] is allowed only when APP_ENV=local. Run Gotenberg and use REPORTS_PDF_DRIVER=gotenberg for '.$this->app->environment().'.');
            }

            return $driver === 'fake' && $this->app->environment('testing') ? new FakePdfRenderer : new GotenbergRenderer;
        });
    }

    public function boot(): void
    {
        RateLimiter::for('verify', fn (Request $request) => Limit::perMinute((int) config('reports.verification.per_minute', 30))->by($request->ip()));
    }
}
