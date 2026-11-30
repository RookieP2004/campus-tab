<?php

use App\Modules\Identity\Domain\Role;
use App\Modules\Leave\Http\Controllers\LeaveSetupController;
use App\Modules\Leave\Models\LeaveRequest;
use App\Support\Files\SchoolFiles;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

/*
| FILES_DISK: every school file is written to and served from the disk it
| names. Here a second (fake) disk stands in for the S3 bucket, and the
| local disk must stay empty.
*/

beforeEach(function () {
    Storage::fake('local');
    Storage::fake('s3');
    config(['filesystems.files_disk' => 's3']);
});

afterEach(fn () => CarbonImmutable::setTestNow());

it('uses the local disk when FILES_DISK is not set', function () {
    config(['filesystems.files_disk' => null]);

    expect(SchoolFiles::diskName())->toBe('local');
});

it('stores and serves a paper-register photo through the configured disk', function () {
    $school = $this->activeSchool('DISK-ATT', ['modules' => ['attendance']]);
    $tenant = $school['tenant'];
    $section = $this->makeClass($tenant, '7', ['A'])['A'];
    $teacher = $this->staffMember($tenant, Role::ClassTeacher);
    $this->makeClassTeacher($tenant, $section, $teacher['staff']);
    $this->attendanceSettings($tenant, ['student_mode' => 'daily']);
    $student = $this->enrol($tenant, $section, 'Aarav Patel');

    // Thursday 3 December was missed; it is entered late on Saturday from the paper register.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 10:00', 'Asia/Kolkata'));
    $day = $this->actingWithToken($teacher['user'])->putJson('/api/v1/attendance/sections/'.$section->getKey().'/days/2026-12-03', [
        'statuses' => [(string) $student->getKey() => 'A'], 'reason' => 'No internet on 3 December; entered from the paper register',
    ])->assertOk()->json('data.day_id');

    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    $this->actingWithToken($teacher['user'])->post("/api/v1/attendance/days/{$day}/photo", ['photo' => UploadedFile::fake()->createWithContent('register.png', $png)], ['Accept' => 'application/json'])->assertCreated();

    expect(Storage::disk('s3')->allFiles('tenants/'.$tenant->id.'/attendance'))->toHaveCount(1)
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();

    $link = $this->actingWithToken($teacher['user'])->postJson("/api/v1/attendance/days/{$day}/photo/link")->assertOk()->json('data.url');
    $response = $this->get($link)->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->streamedContent())->toBe($png)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private');
});

it('stores a leave document encrypted on the configured disk and serves it through the signed link', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Kolkata'));
    $school = $this->activeSchool('DISK-LEAVE', ['modules' => ['attendance', 'leave']]);
    $tenant = $school['tenant'];
    $this->currentYear($tenant);
    $this->inSchool($tenant, fn () => LeaveSetupController::addStarterTypes());
    $teacher = $this->staffMember($tenant, Role::ClassTeacher);
    $clerk = $this->staffMember($tenant, Role::Clerk);
    $this->staffMember($tenant, Role::Principal);

    $id = $this->actingWithToken($teacher['user'])->postJson('/api/v1/leave-requests', [
        'type_code' => 'SL', 'from' => '2026-12-03', 'to' => '2026-12-08', 'reason' => 'Fever', 'submit' => false,
    ])->assertCreated()->json('data.id');

    $file = UploadedFile::fake()->createWithContent('certificate.pdf', '%PDF-1.4 medical certificate for the teacher');
    $doc = $this->actingWithToken($teacher['user'])->post("/api/v1/leave-requests/{$id}/documents", ['file' => $file])->assertCreated()->json('data.documents.0.id');

    $stored = $this->inSchool($tenant, fn () => LeaveRequest::query()->findOrFail($id)->documents[0]['path']);
    expect(Storage::disk('s3')->exists($stored))->toBeTrue()
        ->and(Storage::disk('s3')->get($stored))->not->toContain('medical certificate')
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();

    $this->actingWithToken($teacher['user'])->postJson("/api/v1/leave-requests/{$id}/submit")->assertOk();
    $url = $this->actingWithToken($clerk['user'])->postJson("/api/v1/leave-requests/{$id}/documents/{$doc}/link")->assertOk()->json('data.url');
    expect($this->get($url)->assertOk()->getContent())->toContain('medical certificate');
});

it('stores a notice attachment on the configured disk and serves it as a private download', function () {
    $school = $this->activeSchool('DISK-NOTICE');
    $tenant = $school['tenant'];

    $pdf = UploadedFile::fake()->createWithContent('trip-form.pdf', '%PDF-1.4 trip form');
    $notice = $this->actingWithToken($school['chief'])->post('/api/v1/notices', ['title' => 'Trip form', 'body' => 'x', 'audience' => ['type' => 'school'], 'attachments' => [$pdf]], ['Accept' => 'application/json'])
        ->assertCreated()->json('data');

    expect(Storage::disk('s3')->allFiles('tenants/'.$tenant->id.'/notices'))->toHaveCount(1)
        ->and(Storage::disk('local')->allFiles())->toBeEmpty();

    $url = $this->actingWithToken($school['chief'])->postJson("/api/v1/notices/{$notice['id']}/attachments/{$notice['attachments'][0]['id']}/link")->assertOk()->json('data.url');
    app('auth')->forgetGuards();
    $response = $this->get($url)->assertOk()->assertDownload('trip-form.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($response->streamedContent())->toBe('%PDF-1.4 trip form')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});
