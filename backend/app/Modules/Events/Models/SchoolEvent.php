<?php

namespace App\Modules\Events\Models;

use App\Modules\Audit\Domain\Recyclable;
use App\Support\Models\SchoolModel;

/**
 * An event on the school calendar, meant for an audience:
 *
 *   audience.type   school | wing | class | section | role
 *   audience.values wings, class ids, section ids or role keys (empty for school)
 *
 * The Clerk (or the Principal, or the Chief) adds events. An event that
 * closes the school waits for the Principal (status pending); once
 * approved it is written into the holiday calendar as an approved holiday
 * (holiday_id), so the registers close that day like any holiday. Other
 * events are published at once.
 *
 * @property string $title
 * @property string|null $description
 * @property string $date Y-m-d
 * @property string $end_date Y-m-d
 * @property string|null $starts H:i, null for all day
 * @property string|null $ends H:i
 * @property string|null $place
 * @property array{type: string, values: list<string>} $audience
 * @property bool $closes_school
 * @property string $status published | pending | rejected
 * @property string|null $holiday_id the approved holiday a closing event wrote
 * @property array{id: string, name: string} $created_by
 * @property array{id: string, name: string}|null $decided_by
 * @property string|null $decision_note
 */
class SchoolEvent extends SchoolModel implements Recyclable
{
    public const PUBLISHED = 'published';

    public const PENDING = 'pending';

    public const REJECTED = 'rejected';

    public const AUDIENCES = ['school', 'wing', 'class', 'section', 'role'];

    /** Role keys an event may be aimed at. */
    public const ROLES = ['principal', 'vice_principal', 'clerk', 'class_teacher', 'subject_teacher', 'staff', 'parent', 'student'];

    protected $table = 'school_events';

    /** @var list<string> */
    protected $fillable = ['tenant_id', 'title', 'description', 'date', 'end_date', 'starts', 'ends', 'place', 'audience', 'closes_school', 'status', 'holiday_id', 'created_by', 'decided_by', 'decision_note'];

    /** @var array<string, mixed> */
    protected $attributes = ['description' => null, 'starts' => null, 'ends' => null, 'place' => null, 'closes_school' => false, 'status' => self::PUBLISHED, 'holiday_id' => null, 'decided_by' => null, 'decision_note' => null];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['closes_school' => 'boolean'];
    }

    /**
     * Deleting a closing event removes the holiday it wrote. Restoring it
     * from the recycle bin therefore does not close the school again by
     * itself: it goes back to the Principal, whose approval writes a new
     * holiday.
     */
    protected static function booted(): void
    {
        static::restoring(function (SchoolEvent $event): void {
            if ($event->closes_school && $event->status === self::PUBLISHED) {
                $event->status = self::PENDING;
                $event->holiday_id = null;
                $event->decided_by = null;
                $event->decision_note = null;
            }
        });
    }

    public function auditCategory(): string
    {
        return 'admin';
    }

    public function recycleType(): string
    {
        return 'school_event';
    }

    public function recycleLabel(): string
    {
        return $this->title.' · '.$this->date;
    }
}
