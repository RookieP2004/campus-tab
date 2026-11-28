<?php

use App\Modules\Assessment\Domain\Assessments;
use App\Modules\Attendance\Models\CalendarEvent;
use App\Modules\Communication\Models\Notification;
use App\Modules\Events\Domain\Events;
use App\Modules\Events\Models\SchoolEvent;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Domain\RoleRegistry;
use App\Modules\Identity\Models\SchoolRole;
use App\Modules\People\Domain\ParentLogins;
use App\Support\Http\ApiException;
use Carbon\CarbonImmutable;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

/*
| The school calendar: audiences, approval of events that close the
| school, holidays and exam dates in one list, and the .ics file.
| Today is Tuesday 1 December 2026.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Kolkata'));
    $this->school = $this->activeSchool('EV-BPL', ['modules' => ['attendance', 'assessment', 'events']]);
    $this->tenant = $this->school['tenant'];
    $this->chief = $this->school['chief'];
    $this->currentYear($this->tenant);

    $this->s7a = $this->makeClass($this->tenant, '7', ['A'], 'middle')['A'];
    $this->s3a = $this->makeClass($this->tenant, '3', ['A'], 'primary')['A'];
    $this->class7 = $this->classOf($this->tenant, $this->s7a);
    $this->math = $this->makeSubject($this->tenant, 'MATH', 'Mathematics');

    $this->clerk = $this->staffMember($this->tenant, Role::Clerk);
    $this->principal = $this->staffMember($this->tenant, Role::Principal);
    $this->teacher7 = $this->staffMember($this->tenant, Role::SubjectTeacher);
    $this->teacher3 = $this->staffMember($this->tenant, Role::ClassTeacher);
    $this->assignTeacher($this->tenant, $this->s7a, $this->math, $this->teacher7['staff']);
    $this->makeClassTeacher($this->tenant, $this->s3a, $this->teacher3['staff']);

    $kid7 = $this->enrol($this->tenant, $this->s7a, 'Aarav Patel');
    $kid3 = $this->enrol($this->tenant, $this->s3a, 'Riya Shah');
    $this->parent7 = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $kid7)));
    $this->parent3 = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $kid3)));
});

afterEach(fn () => CarbonImmutable::setTestNow());

function titles(object $test, object $user, string $from = '2026-12-01', string $to = '2026-12-31'): array
{
    return array_column($test->actingWithToken($user)->getJson("/api/v1/events?from={$from}&to={$to}")->assertOk()->json('data'), 'title');
}

it('shows an event for Class 7 only to Class 7 families and staff, and tells them without details', function () {
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/events', [
        'title' => 'Class 7 science fair', 'date' => '2026-12-10', 'starts' => '10:00', 'ends' => '13:00', 'place' => 'Main hall',
        'audience' => ['type' => 'class', 'values' => [(string) $this->class7->getKey()]],
    ])->assertCreated()->assertJsonPath('data.status', 'published');

    expect(titles($this, $this->parent7))->toContain('Class 7 science fair')
        ->and(titles($this, $this->teacher7['user']))->toContain('Class 7 science fair')
        ->and(titles($this, $this->parent3))->not->toContain('Class 7 science fair')
        ->and(titles($this, $this->teacher3['user']))->not->toContain('Class 7 science fair')
        ->and(titles($this, $this->principal['user']))->toContain('Class 7 science fair');

    $told = $this->inSchool($this->tenant, fn () => Notification::query()->where('type', 'events.new')->pluck('user_id')->all());
    expect($told)->toContain((string) $this->parent7->getKey())->toContain((string) $this->teacher7['user']->getKey())
        ->not->toContain((string) $this->parent3->getKey())->not->toContain((string) $this->teacher3['user']->getKey());
    $this->inSchool($this->tenant, fn () => expect(Notification::query()->where('type', 'events.new')->value('title'))->toBe('There is a new event on the school calendar'));

    // Another family's parent cannot download it either.
    $id = $this->inSchool($this->tenant, fn () => (string) SchoolEvent::query()->value('_id'));
    $this->actingWithToken($this->parent3)->get("/api/v1/events/{$id}/ics")->assertNotFound();
});

it('aims events at a section, a wing or roles', function () {
    $post = fn (string $title, array $audience) => $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/events', ['title' => $title, 'date' => '2026-12-12', 'audience' => $audience])->assertCreated();
    $post('Primary story day', ['type' => 'wing', 'values' => ['primary']]);
    $post('3-A picnic', ['type' => 'section', 'values' => [(string) $this->s3a->getKey()]]);
    $post('Staff meeting', ['type' => 'role', 'values' => ['class_teacher', 'subject_teacher']]);

    expect(titles($this, $this->parent3))->toContain('Primary story day')->toContain('3-A picnic')->not->toContain('Staff meeting')
        ->and(titles($this, $this->parent7))->not->toContain('Primary story day')->not->toContain('3-A picnic')
        ->and(titles($this, $this->teacher7['user']))->toContain('Staff meeting')->not->toContain('3-A picnic');

    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/events', ['title' => 'Bad', 'date' => '2026-12-12', 'audience' => ['type' => 'section', 'values' => ['nope']]])
        ->assertStatus(422)->assertJsonPath('error.code', 'audience_invalid');
    $this->actingWithToken($this->teacher7['user'])->postJson('/api/v1/events', ['title' => 'Mine', 'date' => '2026-12-12', 'audience' => ['type' => 'school']])->assertForbidden();
});

it('sends an event that closes the school to the Principal, and approving it closes the registers', function () {
    $id = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/events', [
        'title' => 'Annual sports day (school closed for classes)', 'date' => '2026-12-18', 'audience' => ['type' => 'school'], 'closes_school' => true,
    ])->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');

    // Waiting: not on families' calendars, in the Principal's inbox, and the register is open.
    expect(titles($this, $this->parent7))->not->toContain('Annual sports day (school closed for classes)');
    $inbox = $this->actingWithToken($this->principal['user'])->getJson('/api/v1/approvals/inbox')->assertOk();
    expect(collect($inbox->json('data'))->firstWhere('kind', 'events'))->toMatchArray(['id' => $id, 'flags' => ['closes_school']]);
    $this->inSchool($this->tenant, fn () => expect(CalendarEvent::holidayOn('2026-12-18'))->toBeNull());

    $this->actingWithToken($this->clerk['user'])->postJson("/api/v1/events/{$id}/approve")->assertForbidden();
    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/events/{$id}/reject")->assertStatus(422)->assertJsonPath('error.code', 'note_required');
    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/events/{$id}/approve")->assertOk()->assertJsonPath('data.status', 'published');

    $this->inSchool($this->tenant, fn () => expect(CalendarEvent::holidayOn('2026-12-18')?->title)->toBe('Annual sports day (school closed for classes)'));
    expect(titles($this, $this->parent7))->toContain('Annual sports day (school closed for classes)');

    // Only a whole-school event can close the school; deleting removes the holiday.
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/events', ['title' => 'Class 7 off', 'date' => '2026-12-19', 'closes_school' => true, 'audience' => ['type' => 'class', 'values' => [(string) $this->class7->getKey()]]])
        ->assertStatus(422)->assertJsonPath('error.code', 'closing_needs_whole_school');
    $this->actingWithToken($this->clerk['user'])->deleteJson("/api/v1/events/{$id}")->assertOk();
    $this->inSchool($this->tenant, fn () => expect(CalendarEvent::holidayOn('2026-12-18'))->toBeNull());
});

it('puts holidays and exam dates on the same calendar, exams only for the sections sitting them', function () {
    $this->inSchool($this->tenant, function () {
        CalendarEvent::create(['date' => '2026-12-25', 'end_date' => '2026-12-25', 'type' => 'holiday', 'title' => 'Christmas', 'status' => 'approved', 'created_by' => ['id' => 'x', 'name' => 'Clerk']]);
        app(Assessments::class)->create($this->clerk['user'], ['kind' => 'exam', 'type' => 'half_yearly', 'name' => 'Half-yearly exam', 'from' => '2026-12-14', 'to' => '2026-12-19',
            'papers' => [['section_id' => (string) $this->s7a->getKey(), 'subject_id' => (string) $this->math->getKey(), 'max_marks' => 80]]]);
    });

    $items = $this->actingWithToken($this->parent7)->getJson('/api/v1/events?from=2026-12-01&to=2026-12-31')->assertOk()->json('data');
    expect(collect($items)->pluck('kind', 'title')->all())->toMatchArray(['Christmas' => 'holiday', 'Half-yearly exam' => 'exam']);
    expect(titles($this, $this->parent3))->toContain('Christmas')->not->toContain('Half-yearly exam');
});

it('downloads the calendar as an .ics file a phone calendar can open', function () {
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/events', [
        'title' => 'Class 7 science fair, with parents', 'date' => '2026-12-10', 'starts' => '10:00', 'ends' => '13:00', 'place' => 'Main hall',
        'audience' => ['type' => 'class', 'values' => [(string) $this->class7->getKey()]],
    ])->assertCreated();
    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/events', ['title' => 'Winter break begins', 'date' => '2026-12-24', 'end_date' => '2026-12-26', 'audience' => ['type' => 'school']])->assertCreated();

    $response = $this->actingWithToken($this->parent7)->get('/api/v1/events/calendar.ics?from=2026-12-01&to=2026-12-31')->assertOk();
    expect($response->headers->get('Content-Type'))->toStartWith('text/calendar')
        ->and($response->headers->get('Content-Disposition'))->toContain('school-calendar.ics');
    $ics = $response->getContent();
    expect($ics)->toStartWith("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:")
        ->toContain("SUMMARY:Class 7 science fair\\, with parents\r\n")
        ->toContain("DTSTART:20261210T043000Z\r\nDTEND:20261210T073000Z\r\n") // 10:00-13:00 India time
        ->toContain("DTSTART;VALUE=DATE:20261224\r\nDTEND;VALUE=DATE:20261227\r\n")
        ->toContain('LOCATION:Main hall')->toEndWith("END:VCALENDAR\r\n");
    foreach (explode("\r\n", $ics) as $line) {
        expect(strlen($line))->toBeLessThanOrEqual(75);
    }
    expect(substr_count($ics, 'BEGIN:VEVENT'))->toBe(2);
    $this->actingWithToken($this->parent3)->get('/api/v1/events/calendar.ics?from=2026-12-01&to=2026-12-31')->assertOk()->assertDontSee('science fair');
});

it('answers 403 module_disabled when the events module is off', function () {
    $other = $this->activeSchool('NOEV-BPL', ['modules' => ['attendance']]);
    $clerk = $this->staffMember($other['tenant'], Role::Clerk);
    $this->actingWithToken($clerk['user'])->getJson('/api/v1/events')->assertForbidden()->assertJsonPath('error.code', 'module_disabled');
});

it('writes one holiday even when a closing event is approved twice from copies loaded before either decision', function () {
    $id = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/events', [
        'title' => 'Annual sports day', 'date' => '2026-12-18', 'audience' => ['type' => 'school'], 'closes_school' => true,
    ])->assertCreated()->json('data.id');
    $stale = $this->inSchool($this->tenant, fn () => SchoolEvent::query()->findOrFail($id));

    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/events/{$id}/approve")->assertOk();
    // The Chief's approval, made from a copy that still says "pending".
    $this->inSchool($this->tenant, function () use ($stale) {
        expect(fn () => app(Events::class)->decide($this->chief, $this->tenant, $stale, true, null))->toThrow(ApiException::class, 'Only an event waiting for approval');
        expect(CalendarEvent::query()->where('date', '2026-12-18')->count())->toBe(1);
    });
});

it('sends a restored school-closing event back to the Principal instead of leaving the school open', function () {
    $id = $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/events', [
        'title' => 'Diwali break', 'date' => '2026-12-21', 'audience' => ['type' => 'school'], 'closes_school' => true,
    ])->json('data.id');
    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/events/{$id}/approve")->assertOk();
    $this->actingWithToken($this->clerk['user'])->deleteJson("/api/v1/events/{$id}")->assertOk();

    $this->actingWithToken($this->chief)->postJson("/api/v1/recycle-bin/school_event/{$id}/restore")->assertOk();
    $this->actingWithToken($this->principal['user'])->getJson("/api/v1/events/{$id}")->assertJsonPath('data.status', 'pending');
    $this->inSchool($this->tenant, fn () => expect(CalendarEvent::holidayOn('2026-12-21'))->toBeNull());

    $this->actingWithToken($this->principal['user'])->postJson("/api/v1/events/{$id}/approve")->assertOk();
    $this->inSchool($this->tenant, fn () => expect(CalendarEvent::holidayOn('2026-12-21')?->title)->toBe('Diwali break'));
});

it('tells everyone who may approve closing events, whatever their role', function () {
    // The school gives the Vice Principal role the right to approve events.
    $vp = $this->staffMember($this->tenant, Role::VicePrincipal);
    $this->inSchool($this->tenant, function () {
        $role = SchoolRole::query()->where('name', 'vice_principal')->firstOrFail();
        $role->forceFill(['permissions' => [...$role->permissions, 'events.approve:school']])->save();
        app(RoleRegistry::class)->flush();
    });

    $this->actingWithToken($this->clerk['user'])->postJson('/api/v1/events', ['title' => 'Annual day', 'date' => '2026-12-22', 'audience' => ['type' => 'school'], 'closes_school' => true])->assertCreated();
    $told = $this->inSchool($this->tenant, fn () => Notification::query()->where('type', 'events.waiting')->pluck('user_id')->all());
    expect($told)->toContain((string) $vp['user']->getKey())->toContain((string) $this->principal['user']->getKey());
});
