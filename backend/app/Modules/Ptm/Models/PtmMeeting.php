<?php

namespace App\Modules\Ptm\Models;

use App\Modules\Audit\Domain\Recyclable;
use App\Support\Models\SchoolModel;

/**
 * A parent-teacher meeting: a date, the hours teachers may set slots in,
 * and the classes it is for. The Principal or the Clerk creates it;
 * teachers then publish their own slots.
 *
 * @property string $title
 * @property string $date Y-m-d
 * @property string $starts H:i
 * @property string $ends H:i
 * @property list<string> $class_ids
 * @property list<string> $class_names
 * @property array{id: string, name: string} $created_by
 * @property list<string> $told_parent_ids parents already told that slots are open
 * @property list<string> $reminded_teacher_ids
 */
class PtmMeeting extends SchoolModel implements Recyclable
{
    protected $table = 'ptm_meetings';

    /** @var list<string> */
    protected $fillable = ['tenant_id', 'title', 'date', 'starts', 'ends', 'class_ids', 'class_names', 'created_by', 'told_parent_ids', 'reminded_teacher_ids'];

    /** @var array<string, mixed> */
    protected $attributes = ['told_parent_ids' => [], 'reminded_teacher_ids' => []];

    /**
     * @return list<string>
     */
    public function auditIgnored(): array
    {
        return ['updated_at', 'told_parent_ids', 'reminded_teacher_ids'];
    }

    public function recycleType(): string
    {
        return 'ptm_meeting';
    }

    public function recycleLabel(): string
    {
        return $this->title.' · '.$this->date;
    }
}
