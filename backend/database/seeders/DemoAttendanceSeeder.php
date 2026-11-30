<?php

namespace Database\Seeders;

use App\Modules\AcademicStructure\Domain\Structure;
use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\Subject;
use App\Modules\Attendance\Domain\AttendanceRegister;
use App\Modules\Attendance\Models\AttendanceDay;
use App\Modules\Attendance\Models\CalendarEvent;
use App\Modules\Communication\Domain\Notifier;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Attendance by period for the demo school (decision 0020):
 *
 *  - the school takes attendance by period, six periods a day, four on a half day;
 *  - the last three school days before today in 7-B, each period marked by
 *    the teacher who takes it (Anjali Verma, 7-B's Class Mentor, teaches
 *    Mathematics in period 1);
 *  - the middle day is an approved half day (Science exhibition, 4 periods);
 *  - Aarav Patel attends the first three periods of the first day and
 *    misses period 4 (Hindi), so his parent was told; Rohit Yadav is
 *    absent the whole of the last day (one "absent" notice).
 *
 * DemoSchoolSeeder calls it; on a demo school made earlier run
 * `php artisan db:seed --class=DemoAttendanceSeeder`. It does nothing when
 * 7-B already has period registers.
 */
class DemoAttendanceSeeder extends Seeder
{
    /** Period => teacher email (7-B's timetable in DemoSchedulingSeeder). */
    private const SEVEN_B = [1 => 'anjali.verma', 2 => 'rakesh.sharma', 3 => 'pooja.saxena', 4 => 'sunita.rao', 5 => 'deepak.yadav', 6 => 'anjali.verma'];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new RuntimeException('DemoAttendanceSeeder runs only when APP_ENV is local or testing.');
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
        $this->periodMode();
        $this->electives();

        $section = Section::query()->where('label', '7-B')->firstOrFail();
        if (AttendanceDay::query()->where('section_id', (string) $section->getKey())->where('period', '>', 0)->exists()) {
            $this->command?->warn('7-B already has period registers. Attendance was left as it is.');

            return;
        }

        $tenant = Tenant::query()->findOrFail(app(TenantContext::class)->require());
        $principal = User::query()->where('email', 'principal@sunrise.test')->firstOrFail();
        $clerk = User::query()->where('email', 'clerk@sunrise.test')->firstOrFail();
        $days = $this->schoolDaysBefore(now('Asia/Kolkata')->toImmutable(), 3);

        // The middle day is a half day, kept by the Clerk and approved by the Principal.
        CalendarEvent::create([
            'date' => $days[1], 'end_date' => $days[1], 'type' => 'half_day', 'title' => 'Science exhibition', 'periods' => 4, 'status' => 'approved',
            'created_by' => ['id' => (string) $clerk->getKey(), 'name' => $clerk->name], 'decided_by' => ['id' => (string) $principal->getKey(), 'name' => $principal->name],
        ]);

        $roll = array_column(app(AttendanceRegister::class)->roll($section), 'id');
        $aarav = (string) Student::query()->where('name', 'Aarav Patel')->firstOrFail()->getKey();
        $rohit = (string) Student::query()->where('name', 'Rohit Yadav')->firstOrFail()->getKey();
        $year = AcademicYear::current();

        foreach ($days as $i => $date) {
            $periods = $i === 1 ? 4 : 6;
            foreach (range(1, $periods) as $period) {
                $teacher = User::query()->where('email', self::SEVEN_B[$period].'@sunrise.test')->firstOrFail();
                $absent = array_filter([
                    $i === 0 && $period === 4 ? $aarav : null,  // Aarav bunks Hindi
                    $i === 2 ? $rohit : null,                   // Rohit is away all day
                ]);
                AttendanceDay::create([
                    'section_id' => (string) $section->getKey(), 'year_id' => (string) $year?->getKey(), 'date' => $date, 'period' => $period, 'wing' => $section->wing,
                    'entries' => array_map(fn (string $id) => ['student_id' => $id, 'status' => in_array($id, $absent, true) ? 'A' : 'P'], $roll),
                    'marked_by' => ['id' => (string) $teacher->getKey(), 'name' => $teacher->name],
                    'marked_at' => CarbonImmutable::parse($date.' 08:00', 'Asia/Kolkata')->addMinutes(40 * $period),
                    'source' => 'screen', 'late_entry' => null, 'notified_absent' => array_values($absent),
                ]);
            }
        }

        // What the parents were told at the time (generic text on push and email).
        $tell = function (string $studentId, string $title, string $date, ?int $period) use ($tenant): void {
            $student = Student::query()->findOrFail($studentId);
            $parents = User::query()->whereIn('_id', Guardian::query()->whereIn('_id', $student->guardian_ids)->whereNotNull('user_id')->pluck('user_id')->all())->get();
            app(Notifier::class)->notify($tenant, $parents, 'attendance.absent', $title, null, '/students/'.$studentId, array_filter(['student_id' => $studentId, 'date' => $date, 'period' => $period]));
        };
        $when = fn (string $date) => CarbonImmutable::parse($date)->format('j F');
        $tell($aarav, "Aarav Patel missed period 4 (Hindi) on {$when($days[0])}", $days[0], 4);
        $tell($rohit, "Rohit Yadav was absent on {$when($days[2])}", $days[2], null);
    }

    /**
     * An elective (decision 0021): Computer Science in 7-B, taught by Rakesh
     * Sharma, taken by the first fifteen students on the roll. Rakesh sees
     * only those fifteen for it (he still sees all of 7-B for Science).
     */
    private function electives(): void
    {
        if (Subject::query()->where('code', 'CS')->exists()) {
            return;
        }
        $section = Section::query()->where('label', '7-B')->firstOrFail();
        $cs = Subject::create(['code' => 'CS', 'name' => 'Computer Science', 'kind' => 'scholastic', 'elective' => true]);
        $rakesh = Staff::query()->where('email', 'rakesh.sharma@sunrise.test')->firstOrFail();
        app(Structure::class)->assign((string) $section->getKey(), (string) $cs->getKey(), (string) $rakesh->getKey());

        $year = AcademicYear::current();
        $takers = Enrolment::query()->where('year_id', (string) $year?->getKey())->where('section_id', (string) $section->getKey())->orderBy('roll_no')->limit(15)->get();
        foreach ($takers as $enrolment) {
            $enrolment->fill(['electives' => [(string) $cs->getKey()]])->save();
        }
    }

    private function periodMode(): void
    {
        $configs = app(SchoolConfigService::class);
        $current = $configs->current();
        $body = $current->body;
        $attendance = (array) ($body['policies']['attendance'] ?? []);
        if (($attendance['student_mode'] ?? null) === 'period' && ($attendance['periods_per_day'] ?? null) === 6) {
            return;
        }
        $body['policies']['attendance'] = array_merge($attendance, ['student_mode' => 'period', 'periods_per_day' => 6, 'half_day_periods' => 4]);
        $configs->save(User::query()->where('email', 'chief@sunrise.test')->firstOrFail(), $body, $current->version, 'Demo: attendance by period');
    }

    /**
     * The last $count school days (Monday to Saturday, not holidays) before $today, oldest first.
     *
     * @return list<string>
     */
    private function schoolDaysBefore(CarbonImmutable $today, int $count): array
    {
        $days = [];
        for ($d = $today->subDay(); count($days) < $count; $d = $d->subDay()) {
            if ($d->isSunday() || CalendarEvent::holidayOn($d->toDateString()) !== null) {
                continue;
            }
            array_unshift($days, $d->toDateString());
        }

        return $days;
    }
}
