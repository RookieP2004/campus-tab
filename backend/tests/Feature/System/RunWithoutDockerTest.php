<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Domain\Role;
use App\Modules\Reports\Domain\Pdf\OffPdfRenderer;
use App\Modules\Reports\Domain\Pdf\PdfRenderer;
use App\Modules\Reports\Domain\ReportCards;
use App\Modules\Reports\Models\ReportCard;
use App\Modules\System\Domain\HealthCheck;
use App\Support\Uploads\OffVirusScanner;
use App\Support\Uploads\VirusScanner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

/*
| Running Campus TAB on a Windows PC without Docker, for demos
| (docs/report/how-to/run-without-docker.md): no Gotenberg (REPORTS_PDF_DRIVER=off),
| no ClamAV (VIRUS_SCAN_DRIVER=off), the queue on MongoDB with no Redis or
| Horizon. Both "off" drivers are refused unless APP_ENV=local.
*/

afterEach(function () {
    app()->detectEnvironment(fn () => 'testing');
    app()->forgetInstance(VirusScanner::class);
});

/** A tiny valid PNG upload. */
function rwdPng(): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'png').'.png';
    file_put_contents($path, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));

    return new UploadedFile($path, 'logo.png', 'image/png', null, true);
}

describe('the "off" drivers are refused unless APP_ENV=local', function () {
    it('refuses REPORTS_PDF_DRIVER=off in production and in tests', function (string $env) {
        config(['reports.pdf.driver' => 'off']);
        app()->detectEnvironment(fn () => $env);

        expect(fn () => app(PdfRenderer::class))->toThrow(RuntimeException::class, 'REPORTS_PDF_DRIVER [off] is allowed only when APP_ENV=local');
    })->with(['production', 'staging', 'testing']);

    it('refuses VIRUS_SCAN_DRIVER=off in production and in tests', function (string $env) {
        config(['uploads.scanner' => 'off']);
        app()->forgetInstance(VirusScanner::class);
        app()->detectEnvironment(fn () => $env);

        expect(fn () => app(VirusScanner::class))->toThrow(RuntimeException::class, 'VIRUS_SCAN_DRIVER [off] is allowed only when APP_ENV=local');
    })->with(['production', 'staging', 'testing']);

    it('allows both in local', function () {
        config(['reports.pdf.driver' => 'off', 'uploads.scanner' => 'off']);
        app()->forgetInstance(VirusScanner::class);
        app()->detectEnvironment(fn () => 'local');

        expect(app(PdfRenderer::class))->toBeInstanceOf(OffPdfRenderer::class)
            ->and(app(VirusScanner::class))->toBeInstanceOf(OffVirusScanner::class);
    });
});

it('accepts uploads with scanning off and records each one as not scanned', function () {
    Storage::fake('local');
    $school = $this->activeSchool('RWD-BPL');
    config(['uploads.scanner' => 'off']);
    app()->forgetInstance(VirusScanner::class);
    app()->detectEnvironment(fn () => 'local');

    $this->actingWithToken($school['chief'])->post('/api/v1/config/logo', ['file' => rwdPng()], ['Accept' => 'application/json'])->assertSuccessful();

    $entry = $this->inSchool($school['tenant'], fn () => AuditLog::query()->where('action', 'upload.not_scanned')->first());
    expect($entry)->not->toBeNull()
        ->and($entry->meta['field'])->toBe('file')
        ->and($entry->meta['scanner'])->toBe('off')
        ->and($entry->meta['sha256'])->toHaveLength(64);
});

describe('report cards with PDFs off', function () {
    beforeEach(function () {
        // A demo PC: no Gotenberg and no ClamAV.
        config(['reports.pdf.driver' => 'off', 'uploads.scanner' => 'off']);
        app()->forgetInstance(VirusScanner::class);
        app()->detectEnvironment(fn () => 'local');
        $this->school = $this->activeSchool('RWDPDF-BPL', ['modules' => ['attendance', 'assessment', 'reports']]);
        $this->tenant = $this->school['tenant'];
        $this->section = $this->makeClass($this->tenant, '7', ['A'])['A'];
        $this->student = $this->enrol($this->tenant, $this->section, 'Aarav Mehta');
        $this->card = $this->inSchool($this->tenant, fn () => ReportCard::create([
            'year_id' => (string) $this->currentYear($this->tenant)->getKey(), 'year_name' => '2026-27', 'student_id' => (string) $this->student->getKey(),
            'student_name' => 'Aarav Mehta', 'section_id' => (string) $this->section->getKey(), 'section_label' => $this->section->label, 'wing' => null,
            'template_id' => 'tpl', 'scheme_id' => 'sch', 'version' => 1, 'status' => ReportCard::DRAFT,
            'snapshot' => ['subjects' => [], 'overall' => ['percent' => '75', 'grade' => 'B1', 'result' => 'pass']],
            'remarks' => [], 'co_scholastic' => [], 'history' => [], 'pdf' => null,
        ]));
    });

    it('publishes a card without a PDF, and Download PDF says PDFs are not available on this computer', function () {
        $principal = $this->staffMember($this->tenant, Role::Principal);
        $this->actingWithToken($principal['user'])->postJson('/api/v1/report-templates', ['name' => 'Middle', 'grades' => ['7'], 'preset' => 'cbse_9_10'])->assertCreated();

        // Publishing goes through ReportCards::issue, as a publish run does.
        $this->inSchool($this->tenant, function (): void {
            $cards = app(ReportCards::class);
            (fn (ReportCard $card) => $this->issue($card, ['id' => 'x', 'name' => 'Principal'], 'published'))->call($cards, $this->card);
        });
        $card = $this->inSchool($this->tenant, fn () => ReportCard::query()->findOrFail($this->card->getKey()));
        expect($card->status)->toBe(ReportCard::PUBLISHED)->and($card->pdf)->toBeNull();

        $this->actingWithToken($principal['user'])->getJson('/api/v1/report-cards/'.$card->getKey())->assertOk()
            ->assertJsonPath('data.pdf_off', true)->assertJsonPath('data.has_pdf', false)->assertJsonPath('data.can.download', true);
        $this->actingWithToken($principal['user'])->postJson('/api/v1/report-cards/'.$card->getKey().'/link')
            ->assertStatus(409)->assertJsonPath('error.code', 'pdf_unavailable')->assertJsonPath('error.message', OffPdfRenderer::MESSAGE);
    });
});

describe('the queue on MongoDB, with no Redis or Horizon', function () {
    it('queues and counts jobs in MongoDB, and the health check passes on it', function () {
        config(['queue.default' => 'mongodb']);

        Queue::connection('mongodb')->pushRaw(json_encode(['job' => 'noop', 'data' => []]));
        expect(Queue::connection('mongodb')->size())->toBe(1);

        expect(app(HealthCheck::class)->run())->toMatchArray(['db' => 'ok', 'queue' => 'ok', 'status' => 'ok']);
    });

    it('shows a plain page instead of the Horizon dashboard, which needs Redis', function () {
        config(['queue.default' => 'mongodb']);
        app()->detectEnvironment(fn () => 'local');

        $this->get('/horizon')->assertOk()->assertSee('The queue dashboard needs Redis')->assertSee('QUEUE_CONNECTION=mongodb', false);
    });
});
