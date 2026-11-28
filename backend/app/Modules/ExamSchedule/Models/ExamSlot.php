<?php

namespace App\Modules\ExamSchedule\Models;

use App\Support\Models\SchoolModel;
use Illuminate\Support\Carbon;

/**
 * One paper on the date sheet: when it is written and in which room. There
 * is one per paper (unique index on paper_id). A class's date sheet is all
 * its sections' slots for one exam; it is published per class, and only
 * then do students and parents see it.
 *
 * @property string $assessment_id
 * @property string $assessment_name
 * @property string $paper_id
 * @property string $class_id
 * @property string $section_id
 * @property string $section_label
 * @property string|null $wing
 * @property string $subject_id
 * @property string $subject_name
 * @property string $date Y-m-d
 * @property string $starts H:i
 * @property string $ends H:i
 * @property string|null $room
 * @property Carbon|null $published_at
 */
class ExamSlot extends SchoolModel
{
    protected $table = 'exam_slots';

    /** @var list<string> */
    protected $fillable = [
        'tenant_id', 'assessment_id', 'assessment_name', 'paper_id', 'class_id', 'section_id', 'section_label', 'wing',
        'subject_id', 'subject_name', 'date', 'starts', 'ends', 'room', 'published_at',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['room' => null, 'published_at' => null];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['published_at' => 'datetime'];
    }
}
