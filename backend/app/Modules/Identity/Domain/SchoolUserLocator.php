<?php

namespace App\Modules\Identity\Domain;

use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Staff;
use App\Modules\Tenancy\Models\Tenant;
use App\Support\Tenancy\TenantContext;

/**
 * Password sign-in and forgot-password: find the school from its code
 * first, then look up the user inside that school only. The same email,
 * phone or login name in another school is never matched.
 *
 * The login is an email (has "@"), a phone (digits, optional +, spaces and
 * dashes) or a login name. When a phone or login name finds nobody, it is
 * tried as a staff number (Staff::employee_code, any letter case; unique in
 * the school in any case, see StaffRecords::codeTaken): an active
 * staff record's linked account, and only an account that holds a staff
 * role (a parent or student account is never found this way). Only active
 * accounts are found: an invited account has no password yet.
 *
 * Whatever the login, the result is the account itself, so lockout and
 * failure counts (kept on the account) are shared by every way of naming it.
 */
class SchoolUserLocator
{
    /** Staff numbers are at most this long (StaffController validation). */
    private const STAFF_NUMBER_MAX = 30;

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @return array{0: Tenant, 1: User}|null
     */
    public function find(string $schoolCode, string $login): ?array
    {
        $tenant = Tenant::findActiveByCode($schoolCode);

        if ($tenant === null) {
            return null;
        }

        [$field, $value] = self::field($login);

        $user = $this->context->run($tenant->id, function () use ($field, $value, $login): ?User {
            $user = User::query()
                ->where($field, $value)
                ->where('status', User::STATUS_ACTIVE)
                ->first();

            if ($user instanceof User || $field === 'email') {
                return $user instanceof User ? $user : null;
            }

            return self::byStaffNumber(trim($login));
        });

        return $user instanceof User ? [$tenant, $user] : null;
    }

    /**
     * @return array{0: string, 1: string}
     */
    public static function field(string $login): array
    {
        $login = trim($login);

        if (str_contains($login, '@')) {
            return ['email', mb_strtolower($login)];
        }

        if (preg_match('/^\+?[\d\s\-()]{10,20}$/', $login) === 1) {
            return ['phone', preg_replace('/[\s\-()]/', '', $login) ?? $login];
        }

        return ['username', mb_strtolower($login)];
    }

    /** Runs inside the school: the account behind an active staff number, staff roles only. */
    private static function byStaffNumber(string $number): ?User
    {
        if ($number === '' || mb_strlen($number) > self::STAFF_NUMBER_MAX) {
            return null;
        }

        $matches = Staff::query()
            ->where('employee_code', 'regex', '/^'.preg_quote($number, '/').'$/i')
            ->where('status', Staff::STATUS_ACTIVE)
            ->whereNotNull('user_id')
            ->limit(10)
            ->get();

        // Numbers are unique in any letter case now, but records from before
        // that rule may hold SPS-007 and sps-007: an exact match wins, and a
        // number that still names two people finds nobody (no failure is
        // counted against the wrong account).
        $exact = $matches->filter(fn (Staff $s) => $s->employee_code === $number);
        $staff = $matches->count() === 1 ? $matches->first() : ($exact->count() === 1 ? $exact->first() : null);

        if (! $staff instanceof Staff || ! is_string($staff->user_id)) {
            return null;
        }

        $user = User::query()->where('status', User::STATUS_ACTIVE)->find($staff->user_id);

        if (! $user instanceof User) {
            return null;
        }

        // A staff number names a staff account: never a parent's or student's.
        $staffRoles = array_diff($user->roles ?? [], [Role::Parent->value, Role::Student->value]);

        return $staffRoles === [] ? null : $user;
    }
}
