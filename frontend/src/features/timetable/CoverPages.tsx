import { EmptyState, StatusChip } from '@campus-tab/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { UserRoundCheck, X } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Alert, Card, Dialog, Field, Input, Spinner } from '@/components/ui/form';
import { errorText } from '@/features/auth/errors';
import { holds } from '@/features/auth/permissions';
import { useCurrentUser } from '@/features/auth/RequireSession';
import { apiGetBody } from '@/lib/requests';
import { addDays, type ArrangementReport, type CoverRow, type Suggestion, timetable, todayInIndia } from './api';
import { dayLabel } from './dates';

/**
 * Needs cover: every timetabled period of staff on approved leave, with
 * the substitute if one is arranged. "Choose" lists the teachers free in
 * that period (same subject first, then the fewest arrangements this
 * month); nobody on leave is ever offered. Opened from a leave request
 * with ?leave=<id> it shows only that leave.
 */
export function CoverPage() {
  const { t, i18n } = useTranslation();
  const queryClient = useQueryClient();
  const [params] = useSearchParams();
  const leaveId = params.get('leave') ?? undefined;
  const list = useQuery({
    queryKey: ['timetable', 'cover', leaveId ?? 'all'],
    queryFn: apiGetBody<{ data: CoverRow[]; from: string; to: string }>('/timetable/cover', leaveId ? { leave_request_id: leaveId, from: todayInIndia(), to: addDays(todayInIndia(), 60) } : {}),
    retry: false,
  });
  const [choosing, setChoosing] = useState<CoverRow | null>(null);
  const [removing, setRemoving] = useState<CoverRow | null>(null);
  const [error, setError] = useState<string | null>(null);
  const rows = list.data?.data ?? [];
  const byDate = rows.reduce<Record<string, CoverRow[]>>((acc, r) => ({ ...acc, [r.date]: [...(acc[r.date] ?? []), r] }), {});
  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['timetable'] });

  return (
    <div className="mx-auto flex max-w-4xl flex-col gap-4">
      <Link to="/timetable" className="text-sm text-primary underline-offset-4 hover:underline">
        {t('timetable.back')}
      </Link>
      <div>
        <h1 className="text-2xl font-semibold tracking-tight">{t('timetable.cover.title')}</h1>
        <p className="mt-1 text-sm text-muted">{t('timetable.cover.intro')}</p>
      </div>
      {leaveId ? (
        <Link to="/timetable/cover" className="text-sm text-primary underline-offset-4 hover:underline">
          {t('timetable.cover.showAll')}
        </Link>
      ) : null}
      {list.isPending ? <Spinner label={t('common.loading')} /> : null}
      {list.error ? <Alert tone="danger">{errorText(t, list.error)}</Alert> : null}
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {list.data && rows.length === 0 ? <EmptyState icon={<UserRoundCheck className="size-5" />} title={t('timetable.cover.empty')} /> : null}

      {Object.entries(byDate).map(([date, items]) => (
        <section key={date} className="flex flex-col gap-2">
          <h2 className="text-sm font-semibold">{dayLabel(date, i18n.language)}</h2>
          <ul className="flex flex-col gap-2">
            {items.map((r) => (
              <li key={`${r.section_id}-${r.period}`} className="flex flex-wrap items-center gap-3 rounded-card border border-border bg-surface p-4">
                <div className="min-w-0 flex-1">
                  <p className="text-sm font-semibold">
                    {t('timetable.periodN', { n: r.period })} · {r.starts}–{r.ends} · {r.section} · {r.subject}
                  </p>
                  <p className="text-xs text-muted">{t('timetable.cover.away', { name: r.teacher })}</p>
                </div>
                {r.arrangement ? (
                  <>
                    <StatusChip status="approved" label={t('timetable.cover.arranged', { name: r.arrangement.substitute })} />
                    <Button variant="ghost" size="sm" className="h-11" onClick={() => setRemoving(r)}>
                      <X aria-hidden="true" />
                      {t('timetable.cover.remove')}
                      <span className="sr-only">: {r.section}, {t('timetable.periodN', { n: r.period })}</span>
                    </Button>
                  </>
                ) : (
                  <>
                    <StatusChip status="pending" label={t('timetable.cover.needed')} />
                    <Button size="sm" className="h-11" onClick={() => setChoosing(r)}>
                      {t('timetable.cover.choose')}
                      <span className="sr-only">: {r.section}, {t('timetable.periodN', { n: r.period })}</span>
                    </Button>
                  </>
                )}
              </li>
            ))}
          </ul>
        </section>
      ))}

      {choosing ? (
        <ChooseDialog
          row={choosing}
          onClose={() => setChoosing(null)}
          onDone={() => {
            setChoosing(null);
            refresh();
          }}
        />
      ) : null}
      {removing?.arrangement ? (
        <RemoveDialog
          row={removing}
          onClose={() => setRemoving(null)}
          onRemove={async (reason) => {
            setError(null);
            try {
              await timetable.removeArrangement(removing.arrangement!.id, reason);
              setRemoving(null);
              refresh();
            } catch (e) {
              setError(errorText(t, e));
              setRemoving(null);
            }
          }}
        />
      ) : null}
    </div>
  );
}

function ChooseDialog({ row, onClose, onDone }: { row: CoverRow; onClose: () => void; onDone: () => void }) {
  const { t } = useTranslation();
  const list = useQuery({
    queryKey: ['timetable', 'suggestions', row.leave_request_id, row.date, row.period, row.section_id],
    queryFn: apiGetBody<{ data: Suggestion[] }>('/timetable/cover/suggestions', { leave_request_id: row.leave_request_id, date: row.date, period: row.period, section_id: row.section_id }),
    retry: false,
  });
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const assign = async (s: Suggestion) => {
    setBusy(true);
    setError(null);
    try {
      await timetable.arrange(row, s.staff_id);
      onDone();
    } catch (e) {
      setError(errorText(t, e));
      setBusy(false);
    }
  };

  return (
    <Dialog open title={t('timetable.cover.chooseTitle', { section: row.section, n: row.period })} onClose={onClose}>
      <p className="text-sm text-muted">{t('timetable.cover.chooseHint')}</p>
      {list.isPending ? <Spinner label={t('common.loading')} /> : null}
      {list.error ? <Alert tone="danger">{errorText(t, list.error)}</Alert> : null}
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {list.data && list.data.data.length === 0 ? <Alert tone="warning">{t('timetable.cover.nobodyFree')}</Alert> : null}
      <ul className="flex max-h-[50vh] flex-col divide-y divide-border overflow-y-auto">
        {(list.data?.data ?? []).map((s) => (
          <li key={s.staff_id} className="flex flex-wrap items-center gap-2 py-2">
            <div className="min-w-0 flex-1">
              <p className="text-sm font-semibold">{s.name}</p>
              <p className="text-xs text-muted">
                {[s.same_subject ? t('timetable.cover.sameSubject') : null, t('timetable.cover.thisMonth', { count: s.this_month }), t('timetable.cover.thatDay', { count: s.periods_that_day }), s.over_daily_load ? t('timetable.cover.overLoad') : null]
                  .filter(Boolean)
                  .join(' · ')}
              </p>
            </div>
            <Button size="sm" className="h-11" disabled={busy} onClick={() => void assign(s)}>
              {t('timetable.cover.assign')}
              <span className="sr-only">: {s.name}</span>
            </Button>
          </li>
        ))}
      </ul>
      <div className="flex justify-end">
        <Button variant="outline" onClick={onClose}>
          {t('common.cancel')}
        </Button>
      </div>
    </Dialog>
  );
}

function RemoveDialog({ row, onClose, onRemove }: { row: CoverRow; onClose: () => void; onRemove: (reason: string) => Promise<void> }) {
  const { t } = useTranslation();
  const [reason, setReason] = useState('');

  return (
    <Dialog open title={t('timetable.cover.removeTitle', { name: row.arrangement?.substitute ?? '' })} onClose={onClose}>
      <form
        className="flex flex-col gap-3"
        onSubmit={(e) => {
          e.preventDefault();
          if (reason.trim().length >= 3) void onRemove(reason.trim());
        }}
      >
        <Field label={t('timetable.cover.reason')}>{(p) => <Input {...p} value={reason} maxLength={200} onChange={(e) => setReason(e.target.value)} />}</Field>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>
            {t('common.cancel')}
          </Button>
          <Button type="submit" variant="danger" disabled={reason.trim().length < 3}>
            {t('timetable.cover.remove')}
          </Button>
        </div>
      </form>
    </Dialog>
  );
}

/** The arrangement report: per teacher, periods taken and periods covered, for a month. */
export function ArrangementReportPage() {
  const { t, i18n } = useTranslation();
  const me = useCurrentUser();
  const monthId = useId();
  const [params, setParams] = useSearchParams();
  const month = params.get('month') ?? todayInIndia().slice(0, 7);
  const staffId = params.get('staff') ?? undefined;
  const report = useQuery({ queryKey: ['timetable', 'report', month, staffId ?? ''], queryFn: apiGetBody<{ data: ArrangementReport }>('/timetable/reports/arrangements', { month, staff_id: staffId }), retry: false });
  const data = report.data?.data;
  const wide = holds(me, 'timetable.reports', 'school') || holds(me, 'timetable.reports', 'wing');

  return (
    <div className="mx-auto flex max-w-3xl flex-col gap-4">
      <Link to="/timetable" className="text-sm text-primary underline-offset-4 hover:underline">
        {t('timetable.back')}
      </Link>
      <div>
        <h1 className="text-2xl font-semibold tracking-tight">{t('timetable.report.title')}</h1>
        <p className="mt-1 text-sm text-muted">{t('timetable.report.intro')}</p>
      </div>
      <div className="flex flex-col gap-1">
        <label htmlFor={monthId} className="text-sm font-medium">
          {t('timetable.report.month')}
        </label>
        <input
          id={monthId}
          type="month"
          value={month}
          onChange={(e) => e.target.value && setParams({ month: e.target.value }, { replace: true })}
          className="h-11 w-48 rounded-input border border-border bg-surface px-3 text-sm text-fg focus-visible:outline-2 focus-visible:outline-ring"
        />
      </div>
      {report.isPending ? <Spinner label={t('common.loading')} /> : null}
      {report.error ? <Alert tone="danger">{errorText(t, report.error)}</Alert> : null}
      {data && data.rows.length === 0 ? <EmptyState icon={<UserRoundCheck className="size-5" />} title={t('timetable.report.empty')} /> : null}
      {data && data.rows.length > 0 ? (
        <div tabIndex={0} role="region" aria-label={t('timetable.report.title')} className="overflow-x-auto rounded-input border border-border focus-visible:outline-2 focus-visible:outline-ring">
          <table className="w-full text-sm">
            <thead className="bg-surface-muted">
              <tr>
                <th scope="col" className="px-3 py-2 text-start font-medium">{t('timetable.report.teacher')}</th>
                <th scope="col" className="px-3 py-2 text-end font-medium">{t('timetable.report.taken')}</th>
                <th scope="col" className="px-3 py-2 text-end font-medium">{t('timetable.report.covered')}</th>
              </tr>
            </thead>
            <tbody>
              {data.rows.map((r) => (
                <tr key={r.staff_id} className="border-t border-border">
                  <td className="px-3 py-2">
                    {wide ? (
                      <Link to={`?month=${month}&staff=${r.staff_id}`} className="text-primary underline-offset-4 hover:underline">
                        {r.name}
                      </Link>
                    ) : (
                      r.name
                    )}
                  </td>
                  <td className="px-3 py-2 text-end tabular-nums">{r.taken}</td>
                  <td className="px-3 py-2 text-end tabular-nums">{r.covered_for}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : null}
      {data?.detail && data.detail.length > 0 ? (
        <Card className="flex flex-col gap-2">
          <h2 className="text-lg font-semibold">{t('timetable.report.periods')}</h2>
          <ul className="flex flex-col divide-y divide-border">
            {data.detail.map((d) => (
              <li key={d.id} className="py-2 text-sm">
                <p className="font-medium">
                  {dayLabel(d.date, i18n.language)} · {t('timetable.periodN', { n: d.period })} · {d.section} · {d.subject}
                </p>
                <p className="text-xs text-muted">{d.role === 'took' ? t('timetable.report.tookFor', { name: d.absent_teacher }) : t('timetable.report.coveredBy', { name: d.substitute })}</p>
              </li>
            ))}
          </ul>
        </Card>
      ) : null}
    </div>
  );
}
