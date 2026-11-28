<?php

namespace App\Modules\ExamSchedule\Models;

use App\Support\Models\SchoolModel;

/**
 * A teacher invigilating one paper's room. The Clerk assigns it. A
 * removed duty stays on record with active = false; a unique index over
 * the live ones keeps a teacher from being given the same paper twice.
 *
 * @property string $exam_slot_id
 * @property string $assessment_id
 * @property string $date Y-m-d
 * @property string $starts H:i
 * @property string $ends H:i
 * @property string|null $room
 * @property string $section_label
 * @property string $subject_name
 * @property string $teacher_id staff id
 * @property string $teacher_name
 * @property bool $active
 * @property array{id: string, name: string} $assigned_by
 * @property array{id: string, name: string}|null $removed_by
 */
class InvigilationDuty extends SchoolModel
{
    protected $table = 'invigilation_duties';

    /** @var list<string> */
    protected $fillable = ['tenant_id', 'exam_slot_id', 'assessment_id', 'date', 'starts', 'ends', 'room', 'section_label', 'subject_name', 'teacher_id', 'teacher_name', 'active', 'assigned_by', 'removed_by'];

    /** @var array<string, mixed> */
    protected $attributes = ['active' => true, 'removed_by' => null];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
