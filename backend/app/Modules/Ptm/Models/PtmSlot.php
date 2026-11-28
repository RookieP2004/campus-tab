<?php

namespace App\Modules\Ptm\Models;

use App\Support\Models\SchoolModel;
use Illuminate\Support\Carbon;

/**
 * One teacher's time slot at a parent-teacher meeting. The teacher
 * publishes and may remove their own slots while nobody has booked them.
 *
 * @property string $meeting_id
 * @property string $teacher_id staff id
 * @property string $teacher_name
 * @property string|null $teacher_user_id
 * @property string $date Y-m-d
 * @property string $starts H:i
 * @property string $ends H:i
 * @property Carbon $starts_at the slot's start as a moment (for the cut-off and reminders)
 */
class PtmSlot extends SchoolModel
{
    protected $table = 'ptm_slots';

    /** @var list<string> */
    protected $fillable = ['tenant_id', 'meeting_id', 'teacher_id', 'teacher_name', 'teacher_user_id', 'date', 'starts', 'ends', 'starts_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['starts_at' => 'datetime'];
    }
}
