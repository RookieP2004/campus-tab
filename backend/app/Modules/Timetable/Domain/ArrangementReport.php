<?php

namespace App\Modules\Timetable\Domain;

use App\Modules\Identity\Domain\AccessControl;
use App\Modules\Identity\Models\User;
use App\Modules\People\Models\Staff;
use App\Modules\Timetable\Models\Arrangement;

/**
 * The arrangement report for a month: per teacher, how many periods they
 * took as a substitute and how many of their own were covered, and the
 * list of periods for one teacher. School scope sees everyone; wing scope
 * the arrangements in its wing's sections; own scope only yourself.
 */
class ArrangementReport
{
    public function __construct(private readonly AccessControl $access) {}

    /**
     * @return array{month: string, rows: list<array{staff_id: string, name: string, taken: int, covered_for: int}>, detail: list<array<string, mixed>>|null}
     */
    public function for(User $user, string $month, ?string $staffId): array
    {
        $scopes = $this->access->scopesFor($user, 'timetable.reports');
        $query = Arrangement::query()->where('month', $month)->where('active', true);

        if (! in_array('school', $scopes, true)) {
            $wings = in_array('wing', $scopes, true) ? $user->accessScope()['wings'] : [];
            $me = Staff::query()->where('user_id', (string) $user->getKey())->first();
            $myId = $me instanceof Staff ? (string) $me->getKey() : '-';
            $query->where(function ($q) use ($wings, $myId): void {
                $q->whereIn('wing', $wings === [] ? ['-'] : $wings)->orWhere('substitute_id', $myId)->orWhere('absent_teacher_id', $myId);
            });
            if ($wings === []) {
                $staffId = $myId;
            }
        }

        $rows = [];
        $all = $query->orderBy('date')->orderBy('starts')->get();
        foreach ($all as $a) {
            $rows[$a->substitute_id] ??= ['staff_id' => $a->substitute_id, 'name' => $a->substitute_name, 'taken' => 0, 'covered_for' => 0];
            $rows[$a->substitute_id]['taken']++;
            $rows[$a->absent_teacher_id] ??= ['staff_id' => $a->absent_teacher_id, 'name' => $a->absent_teacher_name, 'taken' => 0, 'covered_for' => 0];
            $rows[$a->absent_teacher_id]['covered_for']++;
        }
        $rows = array_values($rows);
        usort($rows, fn ($a, $b) => [-$a['taken'], $a['name']] <=> [-$b['taken'], $b['name']]);

        $detail = null;
        if ($staffId !== null) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['staff_id'] === $staffId));
            $detail = $all->filter(fn (Arrangement $a) => $a->substitute_id === $staffId || $a->absent_teacher_id === $staffId)->map(fn (Arrangement $a) => [
                'id' => (string) $a->getKey(), 'date' => $a->date, 'period' => $a->period, 'starts' => $a->starts, 'ends' => $a->ends,
                'section' => $a->section_label, 'subject' => $a->subject_name, 'substitute' => $a->substitute_name, 'absent_teacher' => $a->absent_teacher_name,
                'role' => $a->substitute_id === $staffId ? 'took' : 'covered',
            ])->values()->all();
        }

        return ['month' => $month, 'rows' => $rows, 'detail' => $detail];
    }
}
