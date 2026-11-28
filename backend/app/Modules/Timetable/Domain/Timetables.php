<?php

namespace App\Modules\Timetable\Domain;

use App\Modules\AcademicStructure\Models\AcademicYear;
use App\Modules\AcademicStructure\Models\Section;
use App\Modules\AcademicStructure\Models\Subject;
use App\Modules\AcademicStructure\Models\TeachingAssignment;
use App\Modules\Communication\Domain\Notifier;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Staff;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Timetable\Models\Timetable;
use App\Support\Http\ApiException;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Section timetables: drafts, publishing with an "effective from" date, and
 * which version is in force on a date.
 *
 * Every save of a draft and every publish runs the clash check against the
 * other sections' published timetables that are (or will be) in force from
 * the draft's effective date:
 *  - a teacher in two places at once is refused (timetable_clash),
 *  - a room booked twice at once is refused (timetable_clash),
 *  - a teacher over the daily or weekly load limit is refused
 *    (teacher_overloaded).
 * "At once" means the bell times overlap, so two wings with different bells
 * are compared by the clock, not by the period number.
 */
class Timetables
{
    /** @var array<string, list<array{id: string, from: string, to: string}>> by school */
    private array $years = [];

    public function __construct(
        private readonly TimetableSettings $settings,
        private readonly Notifier $notifier,
        private readonly ScheduleLock $lock,
    ) {}

    public function inForce(string $sectionId, string $date): ?Timetable
    {
        return Timetable::query()->where('year_id', $this->yearIdFor($date))->where('section_id', $sectionId)->where('status', Timetable::PUBLISHED)->where('effective_from', '<=', $date)
            ->orderBy('effective_from', 'desc')->orderBy('version', 'desc')->first();
    }

    /**
     * The version in force on a date for every section that has one.
     *
     * @param  list<string>|null  $sectionIds  null for every section
     * @return array<string, Timetable> by section id
     */
    public function inForceAll(string $date, ?array $sectionIds = null): array
    {
        $query = Timetable::query()->where('year_id', $this->yearIdFor($date))->where('status', Timetable::PUBLISHED)->where('effective_from', '<=', $date);
        if ($sectionIds !== null) {
            $query->whereIn('section_id', $sectionIds);
        }

        $out = [];
        foreach ($query->orderBy('effective_from', 'desc')->orderBy('version', 'desc')->get() as $t) {
            $out[$t->section_id] ??= $t;
        }

        return $out;
    }

    /**
     * The academic year a date belongs to (its timetables are the only ones
     * that can be in force then); the current year when no year covers it.
     * A year's timetables never carry over into the next year.
     */
    public function yearIdFor(string $date): string
    {
        $school = (string) app(TenantContext::class)->id();
        $this->years[$school] ??= AcademicYear::query()->get()->map(fn (AcademicYear $y) => ['id' => (string) $y->getKey(), 'from' => $y->starts_on, 'to' => $y->ends_on])->all();
        foreach ($this->years[$school] as $y) {
            if ($y['from'] <= $date && $date <= $y['to']) {
                return $y['id'];
            }
        }

        return (string) AcademicYear::current()?->getKey();
    }

    /**
     * Timetables in force on a date that have this teacher in them.
     *
     * @return array<string, Timetable>
     */
    public function inForceForTeacher(string $staffId, string $date): array
    {
        $sections = Timetable::query()->where('year_id', $this->yearIdFor($date))->where('status', Timetable::PUBLISHED)->where('slots.teacher_id', $staffId)->pluck('section_id')->unique()->values()->all();

        return array_filter($this->inForceAll($date, $sections), fn (Timetable $t) => array_filter($t->slots, fn (array $s) => ($s['teacher_id'] ?? null) === $staffId) !== []);
    }

    public function createDraft(User $actor, Section $section, ?string $effectiveFrom): Timetable
    {
        $year = AcademicYear::current();
        if (! $year instanceof AcademicYear || $section->year_id !== (string) $year->getKey()) {
            throw new ApiException('section_not_current', 'Timetables are made for sections of the current year.', 422);
        }

        $existing = Timetable::query()->where('section_id', (string) $section->getKey())->where('status', Timetable::DRAFT)->first();
        if ($existing instanceof Timetable) {
            throw new ApiException('timetable_draft_exists', 'This section already has a draft. Open it to carry on.', 409, ['id' => (string) $existing->getKey()]);
        }

        // A new draft starts from the latest published version, also one that
        // starts later, so publishing the draft never undoes an upcoming change.
        $base = Timetable::query()->where('section_id', (string) $section->getKey())->where('status', Timetable::PUBLISHED)
            ->orderBy('effective_from', 'desc')->orderBy('version', 'desc')->first();
        $version = (int) Timetable::query()->withTrashed()->where('section_id', (string) $section->getKey())->max('version') + 1;

        try {
            return Timetable::create([
                'year_id' => $section->year_id, 'section_id' => (string) $section->getKey(), 'section_label' => $section->label, 'wing' => $section->wing,
                'status' => Timetable::DRAFT, 'draft_key' => (string) $section->getKey(), 'version' => $version, 'effective_from' => $effectiveFrom, 'slots' => $base->slots ?? [],
                'created_by' => self::who($actor),
            ]);
        } catch (Throwable $e) {
            // Two "New draft" presses at once: the unique index on draft_key lets one through.
            if (str_contains($e->getMessage(), 'E11000')) {
                $other = Timetable::query()->where('section_id', (string) $section->getKey())->where('status', Timetable::DRAFT)->first();
                throw new ApiException('timetable_draft_exists', 'This section already has a draft. Open it to carry on.', 409, ['id' => (string) $other?->getKey()]);
            }
            throw $e;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $slots
     */
    public function saveDraft(Timetable $draft, array $slots, ?string $effectiveFrom, int $revision): Timetable
    {
        return DB::connection('mongodb')->transaction(function () use ($draft, $slots, $effectiveFrom, $revision): Timetable {
            $fresh = $this->freshDraft($draft);
            if ($fresh->revision !== $revision) {
                throw new ApiException('timetable_conflict', 'Someone else saved this draft a moment ago. Reload it to see their changes.', 409, ['revision' => $fresh->revision]);
            }

            $this->lock->take('timetable');
            $clean = $this->cleanSlots($fresh, $slots);
            $effective = $effectiveFrom ?? $fresh->effective_from;
            if ($effective !== null) {
                $this->assertFutureDate($effective);
            }
            $this->assertNoClash($fresh, $clean, $effective ?? $this->settings->today());

            $fresh->fill(['slots' => $clean, 'effective_from' => $effective, 'revision' => $fresh->revision + 1, 'draft_key' => $fresh->section_id])->save();

            return $fresh;
        }, 5);
    }

    public function publish(User $actor, Tenant $tenant, Timetable $draft, ?string $effectiveFrom): Timetable
    {
        $published = DB::connection('mongodb')->transaction(function () use ($actor, $draft, $effectiveFrom): Timetable {
            // Two sections published at once must see each other: see ScheduleLock.
            $this->lock->take('timetable');
            $fresh = $this->freshDraft($draft);
            $effective = $effectiveFrom ?? $fresh->effective_from;

            if ($effective === null) {
                throw new ApiException('effective_from_required', 'Choose the date this timetable starts.', 422);
            }
            if ($fresh->slots === []) {
                throw new ApiException('timetable_empty', 'Add at least one period before publishing.', 422);
            }
            $this->assertFutureDate($effective);
            // Others may have published since this draft was saved: check again.
            $this->assertNoClash($fresh, $fresh->slots, $effective);

            $fresh->fill(['status' => Timetable::PUBLISHED, 'draft_key' => null, 'effective_from' => $effective, 'published_by' => self::who($actor), 'published_at' => now()])->save();

            return $fresh;
        }, 5);

        $teacherIds = array_values(array_unique(array_filter(array_column($published->slots, 'teacher_id'))));
        $users = User::query()->whereIn('_id', Staff::query()->whereIn('_id', $teacherIds)->whereNotNull('user_id')->pluck('user_id')->all())->get();
        $this->notifier->notify($tenant, $users, 'timetable.published', 'A timetable you teach in has changed', null, '/timetable/me?date='.$published->effective_from);

        return $published;
    }

    /**
     * Teacher and room clashes, and load limits, for these slots of this
     * section from this date.
     *
     * @param  list<array{day: int, period: int, subject_id: string, subject_name: string, teacher_id: string|null, teacher_name: string|null, room: string|null}>  $slots
     */
    public function assertNoClash(Timetable $draft, array $slots, string $effective): void
    {
        // From this section's own next published version on, the draft is no
        // longer in force: versions of other sections starting then cannot clash.
        $ownNext = $this->ownNext($draft, $effective);
        $competing = array_values(array_filter($this->competing($draft, $effective), fn (Timetable $t) => $ownNext === null || $t->effective_from < $ownNext));
        $clashes = [];

        foreach ($slots as $slot) {
            $bell = $this->settings->bell($draft->wing, $slot['period']);
            if ($bell === null) {
                continue;
            }
            foreach ($competing as $other) {
                foreach ($other->slots as $theirs) {
                    if ($theirs['day'] !== $slot['day']) {
                        continue;
                    }
                    $theirBell = $this->settings->bell($other->wing, (int) $theirs['period']);
                    if ($theirBell === null || ! TimetableSettings::overlaps($bell['starts'], $bell['ends'], $theirBell['starts'], $theirBell['ends'])) {
                        continue;
                    }
                    if ($slot['teacher_id'] !== null && $slot['teacher_id'] === ($theirs['teacher_id'] ?? null)) {
                        $clashes[] = ['kind' => 'teacher', 'day' => $slot['day'], 'period' => $slot['period'], 'teacher' => $slot['teacher_name'], 'room' => null, 'other_section' => $other->section_label, 'other_period' => (int) $theirs['period']];
                    }
                    if ($slot['room'] !== null && self::sameRoom($slot['room'], $theirs['room'] ?? null)) {
                        $clashes[] = ['kind' => 'room', 'day' => $slot['day'], 'period' => $slot['period'], 'teacher' => null, 'room' => $slot['room'], 'other_section' => $other->section_label, 'other_period' => (int) $theirs['period']];
                    }
                }
            }
        }

        if ($clashes !== []) {
            $first = $clashes[0];
            $message = $first['kind'] === 'teacher'
                ? "{$first['teacher']} already teaches {$first['other_section']} at that time."
                : "Room {$first['room']} is already booked for {$first['other_section']} at that time.";

            throw new ApiException('timetable_clash', $message, 422, ['clashes' => array_slice($clashes, 0, 20)]);
        }

        $this->assertLoad($draft, $slots, $effective);
    }

    /**
     * @param  list<array{day: int, period: int, teacher_id: string|null, teacher_name: string|null}>  $slots
     */
    private function assertLoad(Timetable $draft, array $slots, string $effective): void
    {
        $teachers = [];
        foreach ($slots as $slot) {
            if ($slot['teacher_id'] !== null) {
                $teachers[$slot['teacher_id']] = $slot['teacher_name'];
            }
        }
        if ($teachers === []) {
            return;
        }

        // The load can change on every date another section's version starts,
        // until this section's own next published version replaces the draft.
        $competing = $this->competing($draft, $effective);
        $ownNext = $this->ownNext($draft, $effective);
        $dates = array_values(array_unique([$effective, ...array_map(fn (Timetable $t) => (string) $t->effective_from, array_filter($competing, fn (Timetable $t) => $t->effective_from > $effective))]));
        foreach ($dates as $date) {
            if (is_string($ownNext) && $date >= $ownNext) {
                continue;
            }
            $inForce = [];
            foreach ($competing as $t) {
                if ($t->effective_from <= $date && (! isset($inForce[$t->section_id]) || [$t->effective_from, $t->version] > [$inForce[$t->section_id]->effective_from, $inForce[$t->section_id]->version])) {
                    $inForce[$t->section_id] = $t;
                }
            }
            $this->assertLoadOn($slots, $inForce, $teachers);
        }
    }

    /**
     * @param  list<array{day: int, period: int, teacher_id: string|null, teacher_name: string|null}>  $slots
     * @param  array<string, Timetable>  $inForce
     * @param  array<string, string|null>  $teachers
     */
    private function assertLoadOn(array $slots, array $inForce, array $teachers): void
    {
        $limits = $this->settings->all();

        foreach ($teachers as $teacherId => $name) {
            $perDay = [];
            foreach ([['slots' => $slots], ...array_map(fn (Timetable $t) => ['slots' => $t->slots], array_values($inForce))] as $tt) {
                foreach ($tt['slots'] as $s) {
                    if (($s['teacher_id'] ?? null) === $teacherId) {
                        $perDay[(int) $s['day']] = ($perDay[(int) $s['day']] ?? 0) + 1;
                    }
                }
            }

            foreach ($perDay as $day => $count) {
                if ($count > $limits['max_periods_per_day']) {
                    throw new ApiException('teacher_overloaded', "{$name} would teach {$count} periods on one day; the school's limit is {$limits['max_periods_per_day']}.", 422, ['teacher' => $name, 'day' => $day, 'count' => $count, 'limit' => $limits['max_periods_per_day'], 'per' => 'day']);
                }
            }
            $week = array_sum($perDay);
            if ($week > $limits['max_periods_per_week']) {
                throw new ApiException('teacher_overloaded', "{$name} would teach {$week} periods a week; the school's limit is {$limits['max_periods_per_week']}.", 422, ['teacher' => $name, 'count' => $week, 'limit' => $limits['max_periods_per_week'], 'per' => 'week']);
            }
        }
    }

    /**
     * Other sections' published versions that are in force on the date or
     * start later.
     *
     * @return list<Timetable>
     */
    private function competing(Timetable $draft, string $effective): array
    {
        $all = Timetable::query()->where('status', Timetable::PUBLISHED)->where('year_id', $draft->year_id)->where('section_id', '!=', $draft->section_id)
            ->orderBy('effective_from', 'desc')->orderBy('version', 'desc')->get()->groupBy('section_id');
        $out = [];

        foreach ($all as $versions) {
            $inForceTaken = false;
            foreach ($versions as $v) {
                if ($v->effective_from > $effective) {
                    $out[] = $v;
                } elseif (! $inForceTaken) {
                    $out[] = $v;
                    $inForceTaken = true;
                }
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $slots
     * @return list<array{day: int, period: int, subject_id: string, subject_name: string, teacher_id: string|null, teacher_name: string|null, room: string|null}>
     */
    private function cleanSlots(Timetable $draft, array $slots): array
    {
        $settings = $this->settings->all();
        $subjects = Subject::query()->whereIn('_id', array_values(array_unique(array_map(fn ($s) => (string) ($s['subject_id'] ?? ''), $slots))))->get()->keyBy(fn ($s) => (string) $s->getKey());
        $teacherIds = array_values(array_unique(array_filter(array_map(fn ($s) => $s['teacher_id'] ?? null, $slots))));
        $teachers = Staff::query()->whereIn('_id', $teacherIds)->where('status', Staff::STATUS_ACTIVE)->get()->keyBy(fn ($s) => (string) $s->getKey());
        $assigned = TeachingAssignment::query()->where('year_id', $draft->year_id)->where('section_id', $draft->section_id)->get()
            ->map(fn (TeachingAssignment $a) => $a->subject_id.':'.$a->teacher_id)->all();

        $seen = [];
        $out = [];
        foreach ($slots as $i => $slot) {
            $day = (int) ($slot['day'] ?? 0);
            $period = (int) ($slot['period'] ?? 0);
            if (! in_array($day, $settings['days'], true)) {
                throw new ApiException('timetable_day_invalid', 'The school does not meet on that day.', 422, ['slot' => $i]);
            }
            if ($this->settings->bell($draft->wing, $period) === null) {
                throw new ApiException('timetable_period_invalid', 'That period is not in the bell schedule for this section.', 422, ['slot' => $i]);
            }
            if (isset($seen["{$day}:{$period}"])) {
                throw new ApiException('timetable_slot_twice', 'A period can hold only one lesson.', 422, ['slot' => $i]);
            }
            $seen["{$day}:{$period}"] = true;

            $subject = $subjects[(string) ($slot['subject_id'] ?? '')] ?? null;
            if (! $subject instanceof Subject) {
                throw new ApiException('subject_not_found', 'Choose a subject for every period.', 422, ['slot' => $i]);
            }

            $teacherId = isset($slot['teacher_id']) && $slot['teacher_id'] !== '' ? (string) $slot['teacher_id'] : null;
            $teacher = $teacherId !== null ? ($teachers[$teacherId] ?? null) : null;
            if ($teacherId !== null && ! $teacher instanceof Staff) {
                throw new ApiException('teacher_not_found', 'That teacher was not found.', 422, ['slot' => $i]);
            }
            // The timetable follows the teaching assignments, so the teacher's own
            // subject scope (marks, period attendance) matches what they teach.
            if ($teacherId !== null && ! in_array((string) $subject->getKey().':'.$teacherId, $assigned, true)) {
                throw new ApiException('teacher_not_assigned', "{$teacher?->name} is not assigned to teach {$subject->name} in this section. Add the assignment in Setup first.", 422, ['slot' => $i]);
            }

            $room = trim((string) ($slot['room'] ?? ''));
            $out[] = [
                'day' => $day, 'period' => $period, 'subject_id' => (string) $subject->getKey(), 'subject_name' => $subject->name,
                'teacher_id' => $teacherId, 'teacher_name' => $teacher?->name, 'room' => $room === '' ? null : mb_substr($room, 0, 30),
            ];
        }

        usort($out, fn ($a, $b) => [$a['day'], $a['period']] <=> [$b['day'], $b['period']]);

        return $out;
    }

    /** The start of this section's next published version after the date, if any. */
    private function ownNext(Timetable $draft, string $effective): ?string
    {
        $next = Timetable::query()->where('status', Timetable::PUBLISHED)->where('year_id', $draft->year_id)->where('section_id', $draft->section_id)
            ->where('effective_from', '>', $effective)->min('effective_from');

        return is_string($next) ? $next : null;
    }

    private function freshDraft(Timetable $draft): Timetable
    {
        $fresh = Timetable::query()->findOrFail((string) $draft->getKey());
        if (! $fresh->isDraft()) {
            throw new ApiException('timetable_not_draft', 'A published timetable cannot be changed. Make a new draft instead.', 409);
        }

        return $fresh;
    }

    private function assertFutureDate(string $date): void
    {
        if ($date < $this->settings->today()) {
            throw new ApiException('effective_from_past', 'A timetable can start today or later, never in the past.', 422);
        }
    }

    private static function sameRoom(string $a, ?string $b): bool
    {
        return $b !== null && mb_strtolower(trim($a)) === mb_strtolower(trim($b));
    }

    /**
     * @return array{id: string, name: string}
     */
    public static function who(User $user): array
    {
        return ['id' => (string) $user->getKey(), 'name' => $user->name];
    }
}
