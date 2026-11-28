<?php

namespace App\Modules\Timetable\Http\Controllers;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Timetable\Domain\ArrangementReport;
use App\Modules\Timetable\Domain\Cover;
use App\Modules\Timetable\Domain\TimetableSettings;
use App\Modules\Timetable\Models\Arrangement;
use App\Support\Http\ApiException;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Substitution and the arrangement report.
 *
 *   GET  /timetable/cover ?from&to&leave_request_id      periods that need cover, with what is arranged
 *   GET  /timetable/cover/suggestions ?leave_request_id&date&period&section_id   ranked free teachers
 *   POST /arrangements { leave_request_id, date, period, section_id, substitute_id }   assign; the substitute is told
 *   POST /arrangements/{id}/remove { reason }             call it off (the record stays, inactive)
 *   GET  /timetable/reports/arrangements ?month&staff_id  per teacher: periods taken and periods covered
 */
class CoverController
{
    public function __construct(
        private readonly Cover $cover,
        private readonly TimetableSettings $settings,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'leave_request_id' => ['nullable', 'string', 'max:30'],
        ]);
        $from = $input['from'] ?? $this->settings->today();
        $to = $input['to'] ?? CarbonImmutable::parse($from)->addDays(13)->toDateString();
        if ($to < $from || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 62) {
            throw new ApiException('range_invalid', 'Choose a range of at most two months.', 422);
        }

        return response()->json(['data' => $this->cover->list($this->user($request), $from, $to, $input['leave_request_id'] ?? null), 'from' => $from, 'to' => $to]);
    }

    public function suggestions(Request $request): JsonResponse
    {
        $input = $this->periodInput($request);
        ['leave' => $leave, 'period' => $period] = $this->cover->findPeriod($input['leave_request_id'], $input['date'], (int) $input['period'], $input['section_id']);
        if (! $this->cover->mayArrange($this->user($request), $period)) {
            throw new ApiException('not_found', 'The record was not found.', 404);
        }

        return response()->json(['data' => $this->cover->suggestions($period, (string) $leave->applicant['staff_id'])]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $this->periodInput($request, true);
        $a = $this->cover->assign($this->user($request), $this->tenant($request), $input['leave_request_id'], $input['date'], (int) $input['period'], $input['section_id'], $input['substitute_id']);

        return response()->json(['data' => self::present($a)], $a->wasRecentlyCreated ? 201 : 200);
    }

    public function remove(Request $request, string $id): JsonResponse
    {
        $reason = (string) $request->validate(['reason' => ['required', 'string', 'min:3', 'max:200']])['reason'];
        $a = Arrangement::query()->findOrFail($id);

        return response()->json(['data' => self::present($this->cover->remove($this->user($request), $this->tenant($request), $a, $reason))]);
    }

    public function report(Request $request, ArrangementReport $report): JsonResponse
    {
        $input = $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'staff_id' => ['nullable', 'string', 'max:30'],
        ]);

        return response()->json(['data' => $report->for($this->user($request), $input['month'] ?? substr($this->settings->today(), 0, 7), $input['staff_id'] ?? null)]);
    }

    /**
     * @return array{leave_request_id: string, date: string, period: int|string, section_id: string, substitute_id: string}
     */
    private function periodInput(Request $request, bool $withSubstitute = false): array
    {
        /** @var array{leave_request_id: string, date: string, period: int|string, section_id: string, substitute_id: string} $input */
        $input = $request->validate(array_filter([
            'leave_request_id' => ['required', 'string', 'max:30'],
            'date' => ['required', 'date_format:Y-m-d'],
            'period' => ['required', 'integer', 'min:1', 'max:12'],
            'section_id' => ['required', 'string', 'max:30'],
            'substitute_id' => $withSubstitute ? ['required', 'string', 'max:30'] : null,
        ]));

        return $input + ['substitute_id' => ''];
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(Arrangement $a): array
    {
        return [
            'id' => (string) $a->getKey(), 'date' => $a->date, 'period' => $a->period, 'starts' => $a->starts, 'ends' => $a->ends,
            'section_id' => $a->section_id, 'section' => $a->section_label, 'subject' => $a->subject_name,
            'absent_teacher' => $a->absent_teacher_name, 'substitute_id' => $a->substitute_id, 'substitute' => $a->substitute_name,
            'active' => $a->active, 'assigned_by' => $a->assigned_by['name'] ?? null,
        ];
    }

    private function tenant(Request $request): Tenant
    {
        $tenant = $request->attributes->get('tenant');

        return $tenant instanceof Tenant ? $tenant : throw new ApiException('school_account_required', 'Sign in with a school account to continue.', 403);
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new ApiException('school_account_required', 'Sign in with a school account to continue.', 403);
    }
}
