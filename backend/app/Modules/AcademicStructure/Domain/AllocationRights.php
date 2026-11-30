<?php

namespace App\Modules\AcademicStructure\Domain;

use App\Modules\Communication\Domain\Notifier;
use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Domain\Authority;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Staff;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Http\ApiException;

/**
 * Who may change teachers' classes and subjects (Class Mentor sections and
 * subject-section pairs), and what happens when they do.
 *
 *  - academic.manage (Chief, Principal) sets up the whole structure, as before;
 *  - academic.allocate (the Staff Affairs duty, also the Chief and Principal)
 *    changes only teachers' classes and subjects, from the staff profile and
 *    School setup.
 *
 * Someone who allocates through academic.allocate alone, or who holds the
 * Staff Affairs duty, never changes their own classes and subjects
 * (allocation_self): not as the teacher who gets them, nor as the one who
 * loses them. On every path: the staff profile, School setup, a new
 * section's Class Mentor, a new staff member and an approved draft.
 *
 * No escalation (assertMayChange): without academic.manage, only teachers
 * and people below one's own level.
 *
 * Every change is audited by the Section and TeachingAssignment models;
 * for a change made under that rule, notify() tells each teacher concerned
 * and the Principal(s).
 */
class AllocationRights
{
    public const DUTY = 'staff_affairs';

    public const NOTIFICATION = 'academic.allocation';

    /** The Class Mentor's level: anyone at or below it is a teacher (or below) for the rank rule. */
    public const TEACHER_LEVEL = 50;

    public function __construct(
        private readonly AccessControl $access,
        private readonly Notifier $notifier,
        private readonly Authority $authority,
    ) {}

    public function mayAllocate(User $actor): bool
    {
        return $this->access->allows($actor, 'academic.manage') || $this->access->allows($actor, 'academic.allocate');
    }

    /** Bound by the no-self rule: allocating without academic.manage, or holding the duty. */
    public function bound(User $actor): bool
    {
        return in_array(self::DUTY, $actor->roles ?? [], true) || ! $this->access->allows($actor, 'academic.manage');
    }

    /**
     * Every rule for changing these teachers' classes and subjects: the
     * no-self rule, then no escalation. Someone allocating without
     * academic.manage (the Staff Affairs holder) changes only teachers and
     * people they outrank: never the classes and subjects of a Clerk, Vice
     * Principal, Principal or Chief (or a custom role above the teacher
     * levels) at or above their own level, as the one who gets them nor as
     * the one who loses them. A staff record with no account is anyone's to
     * allocate.
     *
     * @param  list<string|null>  $staffIds  every teacher the change gives to or takes from
     */
    public function assertMayChange(User $actor, array $staffIds): void
    {
        $this->assertNotSelf($actor, $staffIds);

        if ($this->access->allows($actor, 'academic.manage')) {
            return;
        }

        $ids = array_values(array_unique(array_filter($staffIds, 'is_string')));
        $userIds = $ids === [] ? [] : Staff::query()->whereIn('_id', $ids)->pluck('user_id')->filter()->values()->all();
        $users = $userIds === [] ? collect() : User::query()->whereIn('_id', $userIds)->get();

        foreach ($users as $user) {
            if ($user->level() > self::TEACHER_LEVEL && ! $this->authority->outranks($actor, $user)) {
                throw new ApiException('allocation_outranked', "You cannot change {$user->name}'s classes and subjects: they are not below your level. Ask the Principal.", 403);
            }
        }
    }

    /**
     * @param  list<string|null>  $staffIds  every teacher the change gives to or takes from
     */
    public function assertNotSelf(User $actor, array $staffIds): void
    {
        if (! $this->bound($actor)) {
            return;
        }

        $own = Staff::query()->where('user_id', (string) $actor->getKey())->get()->map(fn (Staff $s) => (string) $s->getKey())->all();

        if (array_intersect($own, array_filter($staffIds, 'is_string')) !== []) {
            throw new ApiException('allocation_self', 'You cannot change your own classes and subjects. Ask the Principal.', 403);
        }
    }

    /**
     * The teachers whose classes or subjects an allocation preview gives or takes.
     *
     * @param  array<string, mixed>  $preview  TeacherAllocations::preview()
     * @return list<string>
     */
    public static function affected(?string $staffId, array $preview): array
    {
        $ids = [$staffId, $preview['class_mentor']['replaces']['id'] ?? null];

        foreach ((array) ($preview['teaching'] ?? []) as $pair) {
            $ids[] = $pair['replaces']['id'] ?? null;
        }

        return array_values(array_unique(array_filter($ids, 'is_string')));
    }

    /**
     * Tells each teacher concerned that their classes and subjects changed,
     * and the Principal(s) who changed whose. The actor is not told, and
     * nothing is sent for someone not bound by the rule (academic.manage).
     *
     * @param  list<string|null>  $staffIds
     */
    public function notify(Tenant $tenant, User $actor, array $staffIds): void
    {
        $staffIds = array_values(array_unique(array_filter($staffIds, 'is_string')));

        // The Chief and Principal setting up the school (academic.manage) are not
        // announced to everyone: the Principal oversees what Staff Affairs changes.
        if ($staffIds === [] || ! $this->bound($actor)) {
            return;
        }

        $actorId = (string) $actor->getKey();
        $staff = Staff::query()->whereIn('_id', $staffIds)->get();
        $teachers = User::query()->whereIn('_id', $staff->pluck('user_id')->filter()->values()->all())->get()
            ->reject(fn (User $u) => (string) $u->getKey() === $actorId);

        $this->notifier->notify($tenant, $teachers, self::NOTIFICATION, 'Your classes and subjects have changed', "Changed by {$actor->name}.", null);

        $principals = User::query()->where('roles', Role::Principal->value)->where('status', User::STATUS_ACTIVE)->get()
            ->reject(fn (User $u) => (string) $u->getKey() === $actorId);
        $names = $staff->pluck('name')->sort()->implode(', ');
        $link = $staff->count() === 1 ? '/staff/'.$staff->first()?->getKey() : '/staff';

        $this->notifier->notify($tenant, $principals, self::NOTIFICATION, "Classes and subjects changed: {$names}", "Changed by {$actor->name}.", $link);
    }
}
