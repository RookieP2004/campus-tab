<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use MongoDB\Laravel\Schema\Blueprint;

/**
 * Scheduling (v1.5): timetables and arrangement periods, the school
 * calendar's events, parent-teacher meetings, the exam date sheet and
 * invigilation. Every index starts with tenant_id.
 *
 * Two bookings can never take the same PTM slot, and a child gets one
 * booking per teacher per meeting: both are unique indexes over the live
 * bookings only (active: true), so a cancelled booking frees its slot.
 * The same pattern keeps one live arrangement per section, date and period.
 */
return new class extends Migration
{
    protected $connection = 'mongodb';

    public function up(): void
    {
        Schema::create('timetables', function (Blueprint $c): void {
            $c->index(['tenant_id', 'section_id', 'status', 'effective_from']);
            $c->index(['tenant_id', 'year_id', 'status']);
            $c->index(['tenant_id', 'slots.teacher_id', 'status']);
        });

        Schema::create('arrangements', function (Blueprint $c): void {
            $c->index(['tenant_id', 'section_id', 'date', 'period'], 'tenant_section_date_period_live', null, [
                'unique' => true, 'partialFilterExpression' => ['active' => true],
            ]);
            $c->index(['tenant_id', 'substitute_id', 'date']);
            $c->index(['tenant_id', 'substitute_id', 'month']);
            $c->index(['tenant_id', 'leave_request_id']);
            $c->index(['tenant_id', 'date']);
        });

        Schema::create('school_events', function (Blueprint $c): void {
            $c->index(['tenant_id', 'status', 'date', 'end_date']);
            $c->index(['tenant_id', 'closes_school', 'status', 'date']);
        });

        Schema::create('ptm_meetings', function (Blueprint $c): void {
            $c->index(['tenant_id', 'date']);
        });

        Schema::create('ptm_slots', function (Blueprint $c): void {
            $c->index(['tenant_id', 'meeting_id', 'teacher_id', 'starts']);
            $c->index(['tenant_id', 'teacher_id', 'date']);
        });

        Schema::create('ptm_bookings', function (Blueprint $c): void {
            $c->index(['tenant_id', 'slot_id'], 'tenant_slot_live_unique', null, [
                'unique' => true, 'partialFilterExpression' => ['active' => true],
            ]);
            $c->index(['tenant_id', 'meeting_id', 'teacher_id', 'student_id'], 'tenant_meeting_teacher_child_live_unique', null, [
                'unique' => true, 'partialFilterExpression' => ['active' => true],
            ]);
            $c->index(['tenant_id', 'meeting_id', 'active']);
            $c->index(['tenant_id', 'booked_by_id', 'active']);
            $c->index(['tenant_id', 'active', 'reminded', 'starts_at']);
        });

        Schema::create('exam_slots', function (Blueprint $c): void {
            $c->index(['tenant_id', 'paper_id'], 'tenant_paper_unique', null, ['unique' => true]);
            $c->index(['tenant_id', 'assessment_id', 'class_id']);
            $c->index(['tenant_id', 'date', 'section_id']);
            $c->index(['tenant_id', 'date', 'room']);
        });

        Schema::create('invigilation_duties', function (Blueprint $c): void {
            $c->index(['tenant_id', 'exam_slot_id', 'teacher_id'], 'tenant_slot_teacher_live_unique', null, [
                'unique' => true, 'partialFilterExpression' => ['active' => true],
            ]);
            $c->index(['tenant_id', 'teacher_id', 'date', 'active']);
            $c->index(['tenant_id', 'assessment_id', 'active']);
        });
    }

    public function down(): void
    {
        foreach (['invigilation_duties', 'exam_slots', 'ptm_bookings', 'ptm_slots', 'ptm_meetings', 'school_events', 'arrangements', 'timetables'] as $collection) {
            Schema::dropIfExists($collection);
        }
    }
};
