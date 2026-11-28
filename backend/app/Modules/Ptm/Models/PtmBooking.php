<?php

namespace App\Modules\Ptm\Models;

use App\Support\Models\SchoolModel;
use Illuminate\Support\Carbon;

/**
 * A parent's booking of one teacher's slot for one child.
 *
 * Two unique indexes over the live bookings (active: true) hold the rules
 * in the database itself, whatever the timing of two requests:
 *  - one booking per slot (two families can never take the same slot),
 *  - one booking per child per teacher per meeting.
 * A cancelled or moved booking stays, inactive, so the record is kept and
 * its slot is free again.
 *
 * @property string $meeting_id
 * @property string $slot_id
 * @property string $teacher_id
 * @property string $student_id
 * @property string $student_name
 * @property string $section_label
 * @property string $booked_by_id user id of the parent
 * @property string $booked_by_name
 * @property Carbon $starts_at
 * @property bool $active
 * @property string|null $ended why it stopped: cancelled | moved
 * @property string|null $attendance attended | absent | null
 * @property bool $reminded
 */
class PtmBooking extends SchoolModel
{
    protected $table = 'ptm_bookings';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id', 'meeting_id', 'slot_id', 'teacher_id', 'student_id', 'student_name', 'section_label',
        'booked_by_id', 'booked_by_name', 'starts_at', 'active', 'ended', 'attendance', 'reminded',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['active' => true, 'ended' => null, 'attendance' => null, 'reminded' => false];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'active' => 'boolean', 'reminded' => 'boolean'];
    }

    /**
     * @return list<string>
     */
    public function auditIgnored(): array
    {
        return ['updated_at', 'reminded'];
    }
}
