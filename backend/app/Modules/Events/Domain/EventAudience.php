<?php

namespace App\Modules\Events\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\Events\Models\SchoolEvent;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Enrolment;
use App\Modules\People\Models\Guardian;
use App\Modules\People\Models\Staff;
use App\Modules\People\Models\Student;

/**
 * Who an event is for, decided on the server.
 *
 * A person "belongs" to the sections of their children (parent), their own
 * section (student), and the sections they teach or are class teacher of
 * (staff); to those sections' classes and wings; and to a Vice Principal's
 * own wings. An event for a wing, class or section reaches the people who
 * belong there; an event for roles reaches people holding one of them;
 * a school event reaches everyone. The office (events.view at school
 * scope) sees every event.
 */
class EventAudience
{
    /** @var array<string, array{roles: list<string>, sections: list<string>, classes: list<string>, wings: list<string>}> */
    private array $cache = [];

    public function __construct(private readonly AccessControl $access) {}

    public function seesAll(User $user): bool
    {
        return $this->access->allows($user, 'events.view');
    }

    public function reaches(User $user, SchoolEvent $event): bool
    {
        if ($this->seesAll($user)) {
            return true;
        }

        $facts = $this->facts($user);
        $values = $event->audience['values'] ?? [];

        return match ($event->audience['type'] ?? 'school') {
            'school' => true,
            'role' => array_intersect($values, $facts['roles']) !== [],
            'wing' => array_intersect($values, $facts['wings']) !== [],
            'class' => array_intersect($values, $facts['classes']) !== [],
            'section' => array_intersect($values, $facts['sections']) !== [],
            default => false,
        };
    }

    /**
     * @return array{roles: list<string>, sections: list<string>, classes: list<string>, wings: list<string>}
     */
    public function facts(User $user): array
    {
        $key = (string) $user->getKey();
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $year = AcademicYear::current();
        $scope = $user->accessScope();
        $sections = [...$scope['class_sections'], ...array_map(fn (string $k) => explode(':', $k)[0], $scope['subject_sections'])];
        $students = $scope['children'];
        $own = Student::query()->where('user_id', $key)->first();
        if ($own instanceof Student) {
            $students[] = (string) $own->getKey();
        }
        if ($students !== [] && $year instanceof AcademicYear) {
            $sections = [...$sections, ...Enrolment::query()->where('year_id', (string) $year->getKey())->whereIn('student_id', $students)->pluck('section_id')->map(fn ($id) => (string) $id)->all()];
        }
        $sections = array_values(array_unique($sections));
        $rows = Section::query()->whereIn('_id', $sections)->get();

        return $this->cache[$key] = [
            'roles' => array_values($user->roles ?? []),
            'sections' => $sections,
            'classes' => $rows->pluck('class_id')->map(fn ($id) => (string) $id)->unique()->values()->all(),
            'wings' => array_values(array_unique([...$rows->pluck('wing')->filter()->map(fn ($w) => (string) $w)->all(), ...$scope['wings']])),
        ];
    }

    /**
     * Everyone the event is meant for (to tell them about it).
     *
     * @return list<User>
     */
    public function users(SchoolEvent $event): array
    {
        $type = $event->audience['type'] ?? 'school';
        $values = $event->audience['values'] ?? [];
        $active = User::query()->where('status', User::STATUS_ACTIVE);

        if ($type === 'school') {
            return $active->get()->all();
        }
        if ($type === 'role') {
            return $active->whereIn('roles', $values)->get()->all();
        }

        $year = AcademicYear::current();
        if (! $year instanceof AcademicYear) {
            return [];
        }
        $sections = Section::query()->where('year_id', (string) $year->getKey());
        $sections = match ($type) {
            'wing' => $sections->whereIn('wing', $values),
            'class' => $sections->whereIn('class_id', $values),
            default => $sections->whereIn('_id', $values),
        };
        $sectionRows = $sections->get();
        $sectionIds = $sectionRows->map(fn (Section $s) => (string) $s->getKey())->all();

        $studentIds = Enrolment::query()->where('year_id', (string) $year->getKey())->whereIn('section_id', $sectionIds)->pluck('student_id')->map(fn ($id) => (string) $id)->all();
        $staffIds = [
            ...$sectionRows->pluck('class_teacher_id')->filter()->map(fn ($id) => (string) $id)->all(),
            ...TeachingAssignment::query()->where('year_id', (string) $year->getKey())->whereIn('section_id', $sectionIds)->pluck('teacher_id')->map(fn ($id) => (string) $id)->all(),
        ];
        $wings = $sectionRows->pluck('wing')->filter()->unique()->values()->all();

        $userIds = [
            ...Student::query()->whereIn('_id', $studentIds)->whereNotNull('user_id')->pluck('user_id')->all(),
            ...Guardian::query()->whereIn('student_ids', $studentIds)->whereNotNull('user_id')->pluck('user_id')->all(),
            ...Staff::query()->whereIn('_id', $staffIds)->whereNotNull('user_id')->pluck('user_id')->all(),
            ...Staff::query()->whereIn('wings', $wings)->whereNotNull('user_id')->pluck('user_id')->all(),
        ];

        return $active->whereIn('_id', array_values(array_unique(array_map('strval', $userIds))))->get()->all();
    }
}
