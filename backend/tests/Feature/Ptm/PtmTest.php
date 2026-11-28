<?php

use App\Modules\Communication\Models\Notification;
use App\Modules\Identity\Domain\Role;
use App\Modules\People\Domain\ParentLogins;
use App\Modules\Ptm\Domain\Ptm;
use App\Modules\Ptm\Models\PtmBooking;
use App\Modules\Ptm\Models\PtmMeeting;
use App\Modules\Ptm\Models\PtmSlot;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use App\Support\Http\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Tests\Concerns\BuildsSchoolRecords;
use Tests\Concerns\CreatesSchools;
use Tests\Concerns\RefreshMongoDatabase;

uses(RefreshMongoDatabase::class, CreatesSchools::class, BuildsSchoolRecords::class);

/*
| Parent-teacher meetings. Today is Tuesday 1 December 2026, 09:00; the
| meeting is on Saturday 5 December, 09:00-12:00.
*/

beforeEach(function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Kolkata'));
    $this->school = $this->activeSchool('PTM-BPL', ['modules' => ['ptm']]);
    $this->tenant = $this->school['tenant'];
    $this->chief = $this->school['chief'];
    $this->currentYear($this->tenant);

    $this->s7b = $this->makeClass($this->tenant, '7', ['B'], 'middle')['B'];
    $this->s3a = $this->makeClass($this->tenant, '3', ['A'], 'primary')['A'];
    $this->class7 = $this->classOf($this->tenant, $this->s7b);
    $this->math = $this->makeSubject($this->tenant, 'MATH', 'Mathematics');

    $this->clerk = $this->staffMember($this->tenant, Role::Clerk);
    $this->principal = $this->staffMember($this->tenant, Role::Principal);
    $this->anjali = $this->staffMember($this->tenant, Role::ClassTeacher);
    $this->rakesh = $this->staffMember($this->tenant, Role::SubjectTeacher);
    $this->priya = $this->staffMember($this->tenant, Role::ClassTeacher);
    $this->makeClassTeacher($this->tenant, $this->s7b, $this->anjali['staff']);
    $this->makeClassTeacher($this->tenant, $this->s3a, $this->priya['staff']);
    $this->assignTeacher($this->tenant, $this->s7b, $this->math, $this->anjali['staff']);

    $this->aarav = $this->enrol($this->tenant, $this->s7b, 'Aarav Patel');
    $this->kabir = $this->enrol($this->tenant, $this->s7b, 'Kabir Shah');
    $this->riya = $this->enrol($this->tenant, $this->s3a, 'Riya Das');
    $this->parentA = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $this->aarav)));
    $this->parentK = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $this->kabir)));
    $this->parentR = $this->inSchool($this->tenant, fn () => app(ParentLogins::class)->enable($this->chief, $this->guardianOf($this->tenant, $this->riya)));
});

afterEach(fn () => CarbonImmutable::setTestNow());

function meeting(object $test, ?array $classIds = null): string
{
    return $test->actingWithToken($test->principal['user'])->postJson('/api/v1/ptm/meetings', [
        'title' => 'Term 1 parent-teacher meeting', 'date' => '2026-12-05', 'starts' => '09:00', 'ends' => '12:00',
        'class_ids' => $classIds ?? [(string) $test->class7->getKey()],
    ])->assertCreated()->json('data.id');
}

function anjaliSlots(object $test, string $meetingId): array
{
    return $test->actingWithToken($test->anjali['user'])->postJson("/api/v1/ptm/meetings/{$meetingId}/slots", ['starts' => '09:00', 'ends' => '10:00', 'minutes' => 10])
        ->assertCreated()->json('data');
}

it('lets Anjali publish her slots and tells the teachers, then the parents, without details', function () {
    $id = meeting($this);
    $this->inSchool($this->tenant, fn () => expect(Notification::query()->where('type', 'ptm.open')->pluck('user_id')->all())->toBe([(string) $this->anjali['user']->getKey()]));

    $slots = anjaliSlots($this, $id);
    expect($slots)->toHaveCount(6)->and($slots[0])->toMatchArray(['starts' => '09:00', 'ends' => '09:10'])->and($slots[5]['ends'])->toBe('10:00');

    $told = $this->inSchool($this->tenant, fn () => Notification::query()->where('type', 'ptm.open')->where('title', 'Parent-teacher meeting slots are open for booking')->pluck('user_id')->all());
    expect($told)->toContain((string) $this->parentA->getKey())->toContain((string) $this->parentK->getKey())->not->toContain((string) $this->parentR->getKey());

    // Outside the hours, overlapping, or for a meeting she does not teach in: refused.
    $this->actingWithToken($this->anjali['user'])->postJson("/api/v1/ptm/meetings/{$id}/slots", ['starts' => '08:00', 'ends' => '09:00', 'minutes' => 10])->assertStatus(422)->assertJsonPath('error.code', 'ptm_slots_outside');
    $this->actingWithToken($this->anjali['user'])->postJson("/api/v1/ptm/meetings/{$id}/slots", ['starts' => '09:30', 'ends' => '10:30', 'minutes' => 15])->assertStatus(422)->assertJsonPath('error.code', 'ptm_slots_overlap');
    $this->actingWithToken($this->priya['user'])->postJson("/api/v1/ptm/meetings/{$id}/slots", ['starts' => '09:00', 'ends' => '10:00', 'minutes' => 10])->assertForbidden();
    // A teacher cannot create a meeting.
    $this->actingWithToken($this->anjali['user'])->postJson('/api/v1/ptm/meetings', ['title' => 'Mine', 'date' => '2026-12-05', 'starts' => '09:00', 'ends' => '10:00', 'class_ids' => [(string) $this->class7->getKey()]])->assertForbidden();
});

it('never lets two parents take the same slot, and shows a booking to the parent and the teacher', function () {
    $id = meeting($this);
    $slot = anjaliSlots($this, $id)[0]['id'];

    $this->actingWithToken($this->parentA)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slot, 'student_id' => (string) $this->aarav->getKey()])->assertCreated();
    $this->actingWithToken($this->parentK)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slot, 'student_id' => (string) $this->kabir->getKey()])
        ->assertStatus(409)->assertJsonPath('error.code', 'ptm_slot_taken');

    // The database itself refuses a second live booking of the slot, whatever the timing.
    expect(fn () => $this->inSchool($this->tenant, fn () => PtmBooking::create([
        'meeting_id' => $id, 'slot_id' => $slot, 'teacher_id' => (string) $this->anjali['staff']->getKey(), 'student_id' => (string) $this->kabir->getKey(),
        'student_name' => 'Kabir Shah', 'section_label' => '7-B', 'booked_by_id' => (string) $this->parentK->getKey(), 'booked_by_name' => 'x',
        'starts_at' => CarbonImmutable::parse('2026-12-05 09:00', 'Asia/Kolkata'), 'active' => true,
    ])))->toThrow(Exception::class);

    $parentView = $this->actingWithToken($this->parentA)->getJson("/api/v1/ptm/meetings/{$id}")->assertOk()->json('data.children.0.teachers.0');
    expect($parentView['booking'])->toMatchArray(['slot_id' => $slot, 'starts' => '09:00', 'can_change' => true])
        ->and($parentView['slots'][0])->toMatchArray(['free' => false, 'mine' => true]);
    // The other family sees the slot taken, never by whom.
    $other = $this->actingWithToken($this->parentK)->getJson("/api/v1/ptm/meetings/{$id}")->assertOk()->json('data.children.0.teachers.0.slots.0');
    expect($other)->toBe(['id' => $slot, 'starts' => '09:00', 'ends' => '09:10', 'free' => false, 'mine' => false]);

    $teacherView = $this->actingWithToken($this->anjali['user'])->getJson("/api/v1/ptm/meetings/{$id}")->assertOk()->json('data.mine.0.booking');
    expect($teacherView)->toMatchArray(['student' => 'Aarav Patel', 'section' => '7-B']);
    $this->inSchool($this->tenant, fn () => expect(Notification::query()->where('user_id', (string) $this->anjali['user']->getKey())->where('type', 'ptm.booking')->value('title'))->toBe('A parent-teacher meeting booking has changed'));

    // Not your child, or a meeting not for your child's class.
    $this->actingWithToken($this->parentA)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slot, 'student_id' => (string) $this->kabir->getKey()])->assertNotFound();
    $this->actingWithToken($this->parentR)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slot, 'student_id' => (string) $this->riya->getKey()])->assertStatus(422)->assertJsonPath('error.code', 'ptm_child_not_invited');
    $this->actingWithToken($this->parentR)->getJson("/api/v1/ptm/meetings/{$id}")->assertNotFound();
});

it('allows one booking per teacher per meeting for each child; moving and cancelling stop at the cut-off', function () {
    $id = meeting($this);
    $slots = array_column(anjaliSlots($this, $id), 'id');
    $booking = $this->actingWithToken($this->parentA)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slots[0], 'student_id' => (string) $this->aarav->getKey()])->json('data.id');

    $this->actingWithToken($this->parentA)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slots[1], 'student_id' => (string) $this->aarav->getKey()])
        ->assertStatus(409)->assertJsonPath('error.code', 'ptm_already_booked');

    $moved = $this->actingWithToken($this->parentA)->postJson("/api/v1/ptm/bookings/{$booking}/move", ['slot_id' => $slots[2]])->assertOk()->assertJsonPath('data.starts', '09:20')->json('data.id');
    // The old slot is free again; Kabir's parent takes it.
    $this->actingWithToken($this->parentK)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slots[0], 'student_id' => (string) $this->kabir->getKey()])->assertCreated();
    // Kabir's parent cannot touch Aarav's booking.
    $this->actingWithToken($this->parentK)->postJson("/api/v1/ptm/bookings/{$moved}/cancel")->assertNotFound();

    // 24 hours before (the school's cut-off) the booking is fixed.
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-04 10:00', 'Asia/Kolkata'));
    $this->actingWithToken($this->parentA)->postJson("/api/v1/ptm/bookings/{$moved}/cancel")->assertStatus(422)->assertJsonPath('error.code', 'ptm_past_cutoff');
    $this->inSchool($this->tenant, function () {
        $configs = app(SchoolConfigService::class);
        $body = $configs->current()->body;
        $body['policies']['ptm'] = ['change_cutoff_hours' => 2, 'remind_before_hours' => 24];
        $configs->save($this->chief, $body, $configs->current()->version);
    });
    $this->actingWithToken($this->parentA)->postJson("/api/v1/ptm/bookings/{$moved}/cancel")->assertOk()->assertJsonPath('data.active', false);
});

it('reminds parents and teachers once, lets the teacher mark who came, and sums it up for the Principal', function () {
    $id = meeting($this);
    $slots = array_column(anjaliSlots($this, $id), 'id');
    $a = $this->actingWithToken($this->parentA)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slots[0], 'student_id' => (string) $this->aarav->getKey()])->json('data.id');
    $k = $this->actingWithToken($this->parentK)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slots[1], 'student_id' => (string) $this->kabir->getKey()])->json('data.id');

    // Too early: no reminder yet; marking attendance waits for the day.
    Artisan::call('ptm:remind');
    $this->inSchool($this->tenant, fn () => expect(Notification::query()->where('type', 'ptm.reminder')->count())->toBe(0));
    $this->actingWithToken($this->anjali['user'])->postJson("/api/v1/ptm/bookings/{$a}/attendance", ['attended' => true])->assertStatus(422);

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-04 10:00', 'Asia/Kolkata'));
    Artisan::call('ptm:remind');
    Artisan::call('ptm:remind');
    $this->inSchool($this->tenant, function () {
        $sent = Notification::query()->where('type', 'ptm.reminder')->pluck('user_id')->all();
        expect($sent)->toHaveCount(3)->toContain((string) $this->parentA->getKey())->toContain((string) $this->parentK->getKey())->toContain((string) $this->anjali['user']->getKey())
            ->and(Notification::query()->where('type', 'ptm.reminder')->value('title'))->toBe('Reminder: you have a parent-teacher meeting soon');
    });

    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-05 11:00', 'Asia/Kolkata'));
    $this->actingWithToken($this->anjali['user'])->postJson("/api/v1/ptm/bookings/{$a}/attendance", ['attended' => true])->assertOk()->assertJsonPath('data.attendance', 'attended');
    $this->actingWithToken($this->anjali['user'])->postJson("/api/v1/ptm/bookings/{$k}/attendance", ['attended' => false])->assertOk();
    $this->actingWithToken($this->priya['user'])->postJson("/api/v1/ptm/bookings/{$k}/attendance", ['attended' => true])->assertNotFound();

    $summary = $this->actingWithToken($this->principal['user'])->getJson("/api/v1/ptm/meetings/{$id}/summary")->assertOk()->json('data');
    expect($summary['teachers'][0])->toMatchArray(['slots' => 6, 'booked' => 2, 'attended' => 1, 'absent' => 1])
        ->and($summary['classes'][0])->toMatchArray(['section' => '7-B', 'children' => 2, 'booked' => 2, 'attended' => 1]);
    $this->actingWithToken($this->anjali['user'])->getJson("/api/v1/ptm/meetings/{$id}/summary")->assertForbidden();
});

it('keeps a meeting with bookings from being deleted, and answers 403 when the module is off', function () {
    $id = meeting($this);
    $slot = anjaliSlots($this, $id)[0]['id'];
    $this->actingWithToken($this->parentA)->postJson('/api/v1/ptm/bookings', ['slot_id' => $slot, 'student_id' => (string) $this->aarav->getKey()])->assertCreated();
    $this->actingWithToken($this->clerk['user'])->deleteJson("/api/v1/ptm/meetings/{$id}")->assertStatus(409)->assertJsonPath('error.code', 'ptm_has_bookings');
    $this->actingWithToken($this->anjali['user'])->deleteJson("/api/v1/ptm/slots/{$slot}")->assertStatus(409);
    $free = $this->inSchool($this->tenant, fn () => (string) PtmSlot::query()->where('starts', '09:50')->value('_id'));
    $this->actingWithToken($this->anjali['user'])->deleteJson("/api/v1/ptm/slots/{$free}")->assertOk();

    $other = $this->activeSchool('NOPTM-BPL', ['modules' => ['attendance']]);
    $clerk = $this->staffMember($other['tenant'], Role::Clerk);
    $this->actingWithToken($clerk['user'])->getJson('/api/v1/ptm/meetings')->assertForbidden()->assertJsonPath('error.code', 'module_disabled');
});

it('tells each parent once, and refuses overlapping slots, even when publishes start from the same stale meeting', function () {
    $id = meeting($this);
    $this->assignTeacher($this->tenant, $this->s7b, $this->makeSubject($this->tenant, 'SCI', 'Science'), $this->rakesh['staff']);

    $this->inSchool($this->tenant, function () use ($id) {
        // Both requests loaded the meeting before either published (told_parent_ids still empty).
        $stale = PtmMeeting::query()->findOrFail($id);
        $ptm = app(Ptm::class);
        $ptm->publishSlots($this->anjali['user'], $this->tenant, $stale, '09:00', '10:00', 10);
        $ptm->publishSlots($this->rakesh['user'], $this->tenant, $stale, '09:00', '10:00', 10);
        // A double-click of Anjali's form: the second sees the first's slots.
        expect(fn () => $ptm->publishSlots($this->anjali['user'], $this->tenant, $stale, '09:00', '10:00', 10))->toThrow(ApiException::class, 'overlap');

        $told = Notification::query()->where('type', 'ptm.open')->where('user_id', (string) $this->parentA->getKey())->count();
        expect($told)->toBe(1)->and(PtmSlot::query()->where('meeting_id', $id)->count())->toBe(12);
    });
});

it('never leaves a live booking on a slot the teacher removed meanwhile', function () {
    $id = meeting($this);
    $slotId = anjaliSlots($this, $id)[0]['id'];

    $this->inSchool($this->tenant, function () use ($slotId) {
        // The parent's screen loaded the slot; then the teacher removes it.
        $stale = PtmSlot::query()->findOrFail($slotId);
        app(Ptm::class)->removeSlot($this->anjali['user'], $stale);

        expect(fn () => app(Ptm::class)->book($this->parentA, $this->tenant, $stale, (string) $this->aarav->getKey()))->toThrow(ApiException::class, 'just removed this slot');
        expect(PtmBooking::query()->where('slot_id', $slotId)->count())->toBe(0);
    });
});
