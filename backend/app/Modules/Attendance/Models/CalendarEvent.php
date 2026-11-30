<?php

namespace App\Modules\Attendance\Models;

use App\Support\Models\SchoolModel;

/**
 * A holiday, a half day or a school event. The Clerk keeps the calendar;
 * the Principal approves. Only an approved holiday closes the register for
 * its dates; only an approved half day limits the periods held.
 *
 * @property string $date Y-m-d
 * @property string $end_date Y-m-d (same as date for one day)
 * @property string $type holiday | half_day | event
 * @property string $title
 * @property int|null $periods half day: periods held (null = the school's half_day_periods)
 * @property string $status pending | approved | rejected
 * @property array{id: string, name: string} $created_by
 * @property array{id: string, name: string}|null $decided_by
 * @property string|null $decision_note
 */
class CalendarEvent extends SchoolModel
{
    public const TYPES = ['holiday', 'half_day', 'event'];

    protected $table = 'calendar_events';

    /** @var list<string> */
    protected $fillable = ['tenant_id', 'date', 'end_date', 'type', 'title', 'periods', 'status', 'created_by', 'decided_by', 'decision_note'];

    /** @var array<string, mixed> */
    protected $attributes = ['type' => 'holiday', 'periods' => null, 'status' => 'pending', 'decided_by' => null, 'decision_note' => null];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['periods' => 'integer'];
    }

    public function auditCategory(): string
    {
        return 'admin';
    }

    /** An approved holiday covering this date? */
    public static function holidayOn(string $date): ?self
    {
        return self::approvedOn('holiday', $date);
    }

    /** An approved half day covering this date? */
    public static function halfDayOn(string $date): ?self
    {
        return self::approvedOn('half_day', $date);
    }

    private static function approvedOn(string $type, string $date): ?self
    {
        return self::query()->where('type', $type)->where('status', 'approved')
            ->where('date', '<=', $date)->where('end_date', '>=', $date)->first();
    }
}
