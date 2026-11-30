<?php

namespace App\Modules\People\Domain;

use App\Modules\Audit\Domain\AuditRecorder;
use App\Modules\Identity\Domain\Role;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Guardian;
use App\Modules\Tenancy\Domain\SchoolConfigService;
use App\Support\Http\ApiException;

/**
 * Parent logins, made automatically.
 *
 * When a student is admitted (on screen or by import), a guardian is added,
 * or a guardian's phone is set, each guardian with a phone gets a Parent
 * account at once: it signs in with an SMS code, so it has no password, and
 * nothing is sent to the parent. Because siblings share one guardian record,
 * the one login covers all of that guardian's children. If someone in the
 * school already has an account with that phone (a teacher who is also a
 * parent), the Parent role is added to it instead, so there is never a second
 * account for one phone. Parent accounts never use a seat.
 *
 * A school may switch this off (sign_in.automatic_parent_logins: false); it
 * is on when the setting is missing. The office may turn one guardian's login
 * off (custody, a wrong number); that guardian then stays off until their
 * phone changes or the office switches it back on with a reason (switchOn).
 *
 * An inactive account that holds a staff role (a former teacher) is never
 * woken up to serve as a parent login: that would give back their staff
 * access. Such a guardian is left without a login and the skip is audited.
 */
class ParentLogins
{
    public function __construct(
        private readonly AuditRecorder $audit,
        private readonly SchoolConfigService $configs,
    ) {}

    /** Whether this school makes parent logins automatically (on unless switched off). */
    public function automatic(): bool
    {
        return ($this->configs->current()->body['sign_in']['automatic_parent_logins'] ?? true) !== false;
    }

    /**
     * Gives the guardian a parent login when the school makes them
     * automatically, the guardian has a phone and the office has not turned
     * theirs off. Never throws for a guardian it cannot serve, so an
     * admission is never blocked by it.
     */
    public function provision(Guardian $guardian): ?User
    {
        if (! $this->automatic() || ($guardian->parent_login_off ?? false) === true) {
            return null;
        }

        if (! is_string($guardian->phone) || $guardian->phone === '') {
            return null;
        }

        return $this->link($guardian);
    }

    /**
     * Gives every guardian with a phone and no login one (not those the
     * office turned off). For schools from before automatic logins
     * (people:parent-logins) and when a school turns the setting back on.
     * Returns how many guardians got a login.
     */
    public function backfill(): int
    {
        $made = 0;

        Guardian::query()
            ->whereNotNull('phone')->where('phone', '!=', '')
            ->whereNull('user_id')
            ->where('parent_login_off', '!=', true)
            ->orderBy('_id')
            ->each(function (Guardian $guardian) use (&$made): void {
                if ($this->link($guardian) instanceof User) {
                    $made++;
                }
            });

        return $made;
    }

    /**
     * The guardian's parent login, made now if it does not exist (used by
     * the back-fill command and tests). Needs a phone.
     */
    public function enable(User $actor, Guardian $guardian): User
    {
        if (! is_string($guardian->phone) || $guardian->phone === '') {
            throw new ApiException('phone_required', 'A parent login needs the guardian\'s mobile number: parents sign in with a code sent by SMS.', 422);
        }

        return $this->link($guardian) ?? throw new ApiException('parent_login_unavailable', 'This phone belongs to an account that is switched off; the Principal can reactivate it.', 409);
    }

    private function link(Guardian $guardian, string $how = 'automatic'): ?User
    {
        if (is_string($guardian->user_id)) {
            $linked = User::query()->find($guardian->user_id);

            if ($linked instanceof User && $linked->status !== User::STATUS_INACTIVE) {
                return $linked;
            }
        }

        // withTrashed: the phone is unique per school, recycle bin included.
        $user = User::query()->withTrashed()->where('phone', $guardian->phone)->first();

        if ($user instanceof User && ($user->trashed() || ($user->status === User::STATUS_INACTIVE && ! $user->isParentOnly()))) {
            $this->audit->record('parent_login.skipped', 'admin', 'guardians', (string) $guardian->getKey(), meta: [
                'user_id' => (string) $user->getKey(),
                'reason' => $user->trashed() ? 'account_deleted' : 'account_inactive',
            ]);

            return null;
        }

        if ($user instanceof User) {
            $changes = [];

            if ($user->status === User::STATUS_INACTIVE) {
                $changes['status'] = User::STATUS_ACTIVE;
            }

            if (! $user->hasRole(Role::Parent)) {
                $changes['roles'] = array_values(array_unique([...$user->roles, Role::Parent->value]));
            }

            if ($changes !== []) {
                $user->forceFill($changes)->save();
            }
        } else {
            $user = AuditRecorder::muted(fn () => User::create([
                'name' => $guardian->name,
                'phone' => $guardian->phone,
                'email' => null,
                'password' => null,
                'roles' => [Role::Parent->value],
                'status' => User::STATUS_ACTIVE,
            ]));

            $this->audit->record('user.created', 'admin', 'users', (string) $user->getKey(), after: [
                'name' => $user->name, 'phone' => $user->phone, 'roles' => $user->roles, 'status' => $user->status, 'how' => 'parent_login',
            ]);
        }

        $guardian->forceFill(['user_id' => (string) $user->getKey()])->save();
        $this->audit->record('parent_login.enabled', 'admin', 'guardians', (string) $guardian->getKey(), meta: [
            'user_id' => (string) $user->getKey(),
            'children' => count($guardian->student_ids),
            'how' => $how,
        ]);

        return $user;
    }

    /**
     * The office switches a guardian's login back on (after turning it off,
     * or while the school makes none automatically): Clerk, Principal,
     * Chief, or the Vice Principal of a child's wing (PeoplePolicy). The
     * reason is kept in the audit entry `parent_login.switched_on`. Nothing
     * is sent to the parent.
     */
    public function switchOn(User $actor, Guardian $guardian, string $reason): User
    {
        if (is_string($guardian->user_id) && User::query()->whereKey($guardian->user_id)->where('status', '!=', User::STATUS_INACTIVE)->exists()) {
            throw new ApiException('parent_login_on', 'This guardian already has a parent login.', 409);
        }

        if (! is_string($guardian->phone) || $guardian->phone === '') {
            throw new ApiException('phone_required', 'A parent login needs the guardian\'s mobile number: parents sign in with a code sent by SMS.', 422);
        }

        $user = $this->link($guardian, 'switched_on')
            ?? throw new ApiException('parent_login_unavailable', 'This phone belongs to an account that is switched off; the Principal can reactivate it.', 409);

        $guardian->forceFill(['parent_login_off' => false])->save();
        $this->audit->record('parent_login.switched_on', 'admin', 'guardians', (string) $guardian->getKey(), meta: [
            'user_id' => (string) $user->getKey(),
            'reason' => $reason,
        ]);

        return $user;
    }

    /**
     * Takes the login off this guardian: a Parent-only account is
     * deactivated, otherwise only the Parent role is removed (and only when
     * no other guardian record uses it). $sticky keeps automation from making
     * it again (the office turned it off); a phone change passes false.
     */
    public function disable(User $actor, Guardian $guardian, bool $sticky = true): void
    {
        $userId = $guardian->user_id;

        if ($sticky) {
            $guardian->forceFill(['parent_login_off' => true]);
        }

        if (! is_string($userId)) {
            $guardian->save();

            return;
        }

        $guardian->forceFill(['user_id' => null])->save();
        $user = User::query()->find($userId);

        if ($user instanceof User && ! Guardian::query()->where('user_id', $userId)->exists()) {
            if ($user->isParentOnly()) {
                $user->forceFill(['status' => User::STATUS_INACTIVE])->save();
            } else {
                $user->forceFill(['roles' => array_values(array_diff($user->roles, [Role::Parent->value]))])->save();
            }
        }

        $this->audit->record('parent_login.disabled', 'admin', 'guardians', (string) $guardian->getKey(), meta: ['user_id' => $userId]);
    }
}
