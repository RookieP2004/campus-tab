<?php

namespace Database\Seeders;

use App\Modules\AcademicStructure\Models\SchoolClass;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\Subject;
use App\Modules\Assessment\Models\Assessment;
use App\Modules\Events\Domain\Events;
use App\Modules\Events\Models\SchoolEvent;
use App\Modules\ExamSchedule\Domain\DateSheets;
use App\Modules\ExamSchedule\Domain\Invigilation;
use App\Modules\ExamSchedule\Models\ExamSlot;
use App\Modules\Identity\Models\User;
use App\Modules\Leave\Domain\LeaveWorkflow;
use App\Modules\People\Domain\ParentLogins;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\Ptm\Domain\Ptm;
use App\Modules\Ptm\Models\PtmMeeting;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Timetable\Domain\Timetables;
use App\Modules\Timetable\Models\Timetable;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Scheduling for the demo school, made through the real services:
 *
 *  - Timetable: 7-B's and 8-A's weeks, drafted by Ramesh Kumar (Clerk) and
 *    published by Dr. Meera Iyer from today, with no clashes. Anjali
 *    Verma's leave (waiting for the Principal) then lists her periods for
 *    cover when approved.
 *
 * DemoSchoolSeeder calls it; on a demo school made earlier run
 * `php artisan db:seed --class=DemoSchedulingSeeder`. Each part does
 * nothing if the school already has its records.
 */
class DemoSchedulingSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('DemoSchedulingSeeder runs only when APP_ENV is local or testing.');
        }

        $context = app(TenantContext::class);
        if ($context->has()) {
            $this->build();

            return;
        }

        $tenant = Tenant::findByCode(DemoSchoolSeeder::CODE) ?? throw new RuntimeException('Load the demo school first (DemoSchoolSeeder).');
        $context->run($tenant->id, fn () => $this->build());
    }

    private function build(): void
    {
        $this->timetables();
        $this->events();
        $this->meetings();
        $this->dateSheet();
    }

    /**
     * The half-yearly exam's date sheet for Class 7 (Mathematics on 21
     * September, Science on 23 September, 7-B in Room 7B), published, with
     * Pooja Saxena invigilating Mathematics. Sunita Rao had approved sick
     * leave on 23 September, so she is never offered for Science.
     */
    private function dateSheet(): void
    {
        $exam = Assessment::query()->where('kind', 'exam')->where('name', 'Half-yearly exam')->first();
        if (! $exam instanceof Assessment || ExamSlot::query()->exists()) {
            $this->command?->warn('No half-yearly exam, or the date sheet already exists. The date sheet was left as it is.');

            return;
        }

        $tenant = Tenant::query()->findOrFail(app(TenantContext::class)->require());
        $class7 = (string) SchoolClass::query()->where('grade', '7')->firstOrFail()->getKey();
        $section = (string) Section::query()->where('label', '7-B')->firstOrFail()->getKey();
        $subject = fn (string $code) => (string) Subject::query()->where('code', $code)->firstOrFail()->getKey();

        $sheets = app(DateSheets::class);
        $sheets->save($tenant, $exam, $class7, [
            ['subject_id' => $subject('MATH'), 'date' => '2026-09-21', 'starts' => '09:00', 'ends' => '12:00', 'rooms' => [$section => 'Room 7B']],
            ['subject_id' => $subject('SCI'), 'date' => '2026-09-23', 'starts' => '09:00', 'ends' => '12:00', 'rooms' => [$section => 'Room 7B']],
        ]);
        $sheets->publish($tenant, $exam, $class7);

        $workflow = app(LeaveWorkflow::class);
        $sunita = $workflow->apply($this->user('sunita.rao@sunrise.test'), ['type_code' => 'SL', 'from' => '2026-09-23', 'to' => '2026-09-23', 'reason' => 'Fever; doctor advised rest for the day.']);
        $workflow->verify($this->user('clerk@sunrise.test'), $sunita, null);
        $workflow->approve($this->user('principal@sunrise.test'), $sunita, null);

        $maths = ExamSlot::query()->where('assessment_id', (string) $exam->getKey())->where('subject_name', 'Mathematics')->firstOrFail();
        $pooja = (string) Staff::query()->where('email', 'pooja.saxena@sunrise.test')->firstOrFail()->getKey();
        app(Invigilation::class)->assign($this->user('clerk@sunrise.test'), $tenant, $maths, $pooja);
    }

    /**
     * A parent-teacher meeting for Class 7 in a week: Rakesh Sharma has
     * published his slots and Suresh Patel booked one for Aarav. Anjali
     * Verma has not published hers yet (that is the demo step). A second
     * 7-B parent, Mr. Mehta (Kabir), gets a login to try booking a slot
     * Suresh has taken.
     */
    private function meetings(): void
    {
        if (PtmMeeting::query()->exists()) {
            $this->command?->warn('The demo school already has parent-teacher meetings. Meetings were left as they are.');

            return;
        }

        $tenant = Tenant::query()->findOrFail(app(TenantContext::class)->require());
        $ptm = app(Ptm::class);
        $date = now('Asia/Kolkata')->addDays(7);
        $date = $date->isSunday() ? $date->addDay() : $date;
        $class7 = (string) SchoolClass::query()->where('grade', '7')->firstOrFail()->getKey();

        $meeting = $ptm->createMeeting($this->user('principal@sunrise.test'), $tenant, [
            'title' => 'Term 2 parent-teacher meeting', 'date' => $date->toDateString(), 'starts' => '09:00', 'ends' => '12:00', 'class_ids' => [$class7],
        ]);
        $slots = $ptm->publishSlots($this->user('rakesh.sharma@sunrise.test'), $tenant, $meeting, '09:00', '10:00', 10);

        $suresh = $this->user('parent@sunrise.test');
        $aarav = Student::query()->where('name', 'Aarav Patel')->firstOrFail();
        $ptm->book($suresh, $tenant, $slots[1], (string) $aarav->getKey());

        $kabir = Student::query()->where('name', 'Kabir Mehta')->firstOrFail();
        $guardian = Guardian::query()->findOrFail($kabir->guardian_ids[0]);
        $guardian->forceFill(['name' => 'Rajesh Mehta'])->save();
        $chief = $this->user('chief@sunrise.test');
        $mehta = app(ParentLogins::class)->enable($chief, $guardian);
        $mehta->forceFill(['name' => 'Rajesh Mehta', 'email' => 'parent2@sunrise.test', 'password' => DemoSchoolSeeder::DEMO_PASSWORD])->save();
    }

    private function events(): void
    {
        if (SchoolEvent::query()->exists()) {
            $this->command?->warn('The demo school already has calendar events. Events were left as they are.');

            return;
        }

        $tenant = Tenant::query()->findOrFail(app(TenantContext::class)->require());
        $clerk = $this->user('clerk@sunrise.test');
        $service = app(Events::class);
        $day = fn (int $ahead) => now('Asia/Kolkata')->addDays($ahead)->toDateString();
        $class7 = (string) SchoolClass::query()->where('grade', '7')->firstOrFail()->getKey();

        $service->create($clerk, $tenant, [
            'title' => 'Class 7 science exhibition', 'date' => $day(10), 'starts' => '10:00', 'ends' => '13:00', 'place' => 'Main hall',
            'description' => 'Students show their projects. Parents are welcome.', 'audience' => ['type' => 'class', 'values' => [$class7]],
        ]);
        $service->create($clerk, $tenant, [
            'title' => 'Staff meeting', 'date' => $day(3), 'starts' => '14:30', 'ends' => '15:30', 'place' => 'Staff room',
            'audience' => ['type' => 'role', 'values' => ['class_teacher', 'subject_teacher']],
        ]);
        // Closes the school, so it waits for Dr. Meera Iyer.
        $service->create($clerk, $tenant, [
            'title' => 'Annual sports day', 'date' => $day(20), 'place' => 'School ground', 'audience' => ['type' => 'school'], 'closes_school' => true,
        ]);
    }

    private function timetables(): void
    {
        if (Timetable::query()->exists()) {
            $this->command?->warn('The demo school already has timetables. Timetables were left as they are.');

            return;
        }

        $tenant = Tenant::query()->findOrFail(app(TenantContext::class)->require());
        $clerk = $this->user('clerk@sunrise.test');
        $principal = $this->user('principal@sunrise.test');
        $service = app(Timetables::class);
        $today = now('Asia/Kolkata')->toDateString();

        // Period => [subject code, teacher email, days (ISO), room].
        $weeks = [
            '7-B' => [
                1 => ['MATH', 'anjali.verma', [1, 2, 3, 4, 5, 6], null],
                2 => ['SCI', 'rakesh.sharma', [1, 2, 3, 4, 5, 6], 'Science Lab'],
                3 => ['ENG', 'pooja.saxena', [1, 2, 3, 4, 5, 6], null],
                4 => ['HIN', 'sunita.rao', [1, 2, 3, 4, 5, 6], null],
                5 => ['PE', 'deepak.yadav', [1, 3, 5], 'Playground'],
            ],
            '8-A' => [
                1 => ['SCI', 'rakesh.sharma', [1, 2, 3, 4, 5, 6], 'Science Lab'],
                2 => ['MATH', 'anjali.verma', [1, 2, 3, 4, 5, 6], null],
                3 => ['HIN', 'sunita.rao', [1, 2, 3, 4, 5, 6], null],
                4 => ['ENG', 'pooja.saxena', [1, 2, 3, 4, 5, 6], null],
                6 => ['PE', 'deepak.yadav', [2, 4, 6], 'Playground'],
            ],
        ];

        foreach ($weeks as $label => $periods) {
            $section = Section::query()->where('label', $label)->firstOrFail();
            $slots = [];
            foreach ($periods as $period => [$code, $email, $days, $room]) {
                $subject = (string) Subject::query()->where('code', $code)->firstOrFail()->getKey();
                $teacher = (string) Staff::query()->where('email', $email.'@sunrise.test')->firstOrFail()->getKey();
                foreach ($days as $day) {
                    $slots[] = ['day' => $day, 'period' => $period, 'subject_id' => $subject, 'teacher_id' => $teacher, 'room' => $room];
                }
            }

            $draft = $service->createDraft($clerk, $section, $today);
            $draft = $service->saveDraft($draft, $slots, $today, $draft->revision);
            $service->publish($principal, $tenant, $draft, $today);
        }
    }

    private function user(string $email): User
    {
        return User::query()->where('email', $email)->firstOrFail();
    }
}
