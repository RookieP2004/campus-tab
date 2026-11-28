<?php

namespace App\Modules\Timetable\Models;

use App\Modules\Identity\Domain\Scopes\AccessSubject;
use App\Support\Models\SchoolModel;

/**
 * An arrangement period: a substitute takes one period of a teacher on
 * approved leave. The Clerk, the Principal or the wing's Vice Principal
 * assigns it from the needs-cover list.
 *
 * A removed arrangement keeps its record with active = false (it is never
 * deleted, so the arrangement report stays true). A unique index over the
 * live ones (active: true) keeps one substitute per section, date and
 * period.
 *
 * @property string $date Y-m-d
 * @property string $month Y-m, for the "fewest this month" rule and the report
 * @property int $day ISO weekday
 * @property int $period
 * @property string $starts H:i
 * @property string $ends H:i
 * @property string $section_id
 * @property string $section_label
 * @property string|null $wing
 * @property string $subject_id
 * @property string $subject_name
 * @property string $absent_teacher_id staff id
 * @property string $absent_teacher_name
 * @property string $leave_request_id
 * @property string $substitute_id staff id
 * @property string $substitute_name
 * @property bool $active
 * @property array{id: string, name: string} $assigned_by
 * @property array{id: string, name: string, reason: string}|null $removed
 */
class Arrangement extends SchoolModel implements AccessSubject
{
    protected $table = 'arrangements';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id', 'date', 'month', 'day', 'period', 'starts', 'ends', 'section_id', 'section_label', 'wing', 'subject_id', 'subject_name',
        'absent_teacher_id', 'absent_teacher_name', 'leave_request_id', 'substitute_id', 'substitute_name', 'active', 'assigned_by', 'removed',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['active' => true, 'removed' => null];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['day' => 'integer', 'period' => 'integer', 'active' => 'boolean'];
    }

    public function accessFacts(): array
    {
        return ['section_id' => $this->section_id, 'wing' => $this->wing];
    }
}
