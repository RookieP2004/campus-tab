import { EmptyState, StatusChip } from '@campus-tab/ui';
import { useQuery } from '@tanstack/react-query';
import { CalendarClock, FileClock, Plus, Settings2, UserRoundCheck } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Alert, Card, Spinner } from '@/components/ui/form';
import { errorText } from '@/features/auth/errors';
import { holds } from '@/features/auth/permissions';
import { useCurrentUser } from '@/features/auth/RequireSession';
import { ApiError } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { apiGetBody } from '@/lib/requests';
import { type SectionRow, type SectionWeek, type TeacherWeek, timetable, type TimetableVersion, todayInIndia } from './api';
import { dayLabel } from './dates';
import { DayCard, PeriodLine, WeekNav } from './shared';

const asDate = (d: string) => `${d}T12:00:00+05:30`;

/**
 * Timetable home. The office sees every section it may build or publish,
 * with what is in force, what starts later and any draft; teachers get
 * their own week; students and parents their section's week.
 */
export function TimetableHomePage() {
  const { t, i18n } = useTranslation();
  const me = useCurrentUser();
  const navigate = useNavigate();
  const sections = useQuery({ queryKey: ['timetable', 'sections'], queryFn: apiGetBody<{ data: SectionRow[] }>('/timetable/sections'), retry: false });
  const [error, setError] = useState<string | null>(null);
  const rows = sections.data?.data ?? [];
  const office = rows.some((r) => r.can.manage || r.can.publish);
  const isStaff = !me.roles.every((r) => r === 'parent' || r === 'student');
  const family = !isStaff && rows.length > 0;

  const newDraft = async (row: SectionRow) => {
    setError(null);
    try {
      const draft = await timetable.createDraft(row.id);
      void navigate(`/timetable/drafts/${draft.id}`);
    } catch (e) {
      if (e instanceof ApiError && e.code === 'timetable_draft_exists' && typeof e.details.id === 'string') void navigate(`/timetable/drafts/${e.details.id}`);
      else setError(errorText(t, e));
    }
  };

  return (
    <div className="mx-auto flex max-w-4xl flex-col gap-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-semibold tracking-tight">{t('nav.timetable')}</h1>
          <p className="mt-1 text-sm text-muted">{office ? t('timetable.officeIntro') : t('timetable.intro')}</p>
        </div>
        <div className="flex flex-wrap gap-2">
          {isStaff && holds(me, 'timetable.view', 'own') ? (
            <Button asChild variant="outline">
              <Link to="/timetable/me">
                <CalendarClock aria-hidden="true" />
                {t('timetable.mine')}
              </Link>
            </Button>
          ) : null}
          {holds(me, 'timetable.arrange') ? (
            <Button asChild variant="outline">
              <Link to="/timetable/cover">
                <UserRoundCheck aria-hidden="true" />
                {t('timetable.cover.title')}
              </Link>
            </Button>
          ) : null}
          {holds(me, 'timetable.reports') ? (
            <Button asChild variant="outline">
              <Link to="/timetable/reports">
                <FileClock aria-hidden="true" />
                {t('timetable.report.title')}
              </Link>
            </Button>
          ) : null}
          {holds(me, 'config.edit_policies') ? (
            <Button asChild variant="outline">
              <Link to="/timetable/settings">
                <Settings2 aria-hidden="true" />
                {t('timetable.settings.title')}
              </Link>
            </Button>
          ) : null}
        </div>
      </div>
      {sections.isPending ? <Spinner label={t('common.loading')} /> : null}
      {sections.error ? <Alert tone="danger">{errorText(t, sections.error)}</Alert> : null}
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {sections.data && rows.length === 0 && !isStaff ? <EmptyState icon={<CalendarClock className="size-5" />} title={t('timetable.noSections')} /> : null}

      {family ? (
        rows.length === 1 ? (
          <SectionWeekView sectionId={rows[0]!.id} />
        ) : (
          <ul className="flex flex-col gap-2">
            {rows.map((r) => (
              <li key={r.id}>
                <Link to={`/timetable/sections/${r.id}`} className="flex min-h-11 items-center rounded-card border border-border bg-surface px-4 py-3 text-sm font-semibold hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-ring">
                  {t('timetable.sectionWeek', { section: r.label })}
                </Link>
              </li>
            ))}
          </ul>
        )
      ) : null}

      {isStaff && rows.length > 0 ? (
        <ul className="flex flex-col gap-2">
          {rows.map((r) => (
            <li key={r.id} className="flex flex-wrap items-center gap-3 rounded-card border border-border bg-surface p-4">
              <div className="min-w-0 flex-1">
                <p className="text-base font-semibold">{r.label}</p>
                <p className="text-xs text-muted">
                  {[
                    r.in_force ? t('timetable.inForce', { version: r.in_force.version, date: formatDate(asDate(r.in_force.effective_from ?? ''), i18n.language) }) : t('timetable.noneInForce'),
                    ...r.upcoming.map((u) => t('timetable.upcoming', { version: u.version, date: formatDate(asDate(u.effective_from ?? ''), i18n.language) })),
                  ].join(' · ')}
                </p>
              </div>
              {r.draft ? <StatusChip status="draft" label={t('timetable.draftN', { version: r.draft.version })} /> : null}
              <div className="flex flex-wrap gap-2">
                <Button asChild variant="outline" size="sm" className="h-11">
                  <Link to={`/timetable/sections/${r.id}`}>
                    {t('timetable.viewWeek')}
                    <span className="sr-only">: {r.label}</span>
                  </Link>
                </Button>
                {r.draft && (r.can.manage || r.can.publish) ? (
                  <Button asChild size="sm" className="h-11">
                    <Link to={`/timetable/drafts/${r.draft.id}`}>
                      {r.can.manage ? t('timetable.editDraft') : t('timetable.reviewDraft')}
                      <span className="sr-only">: {r.label}</span>
                    </Link>
                  </Button>
                ) : null}
                {!r.draft && r.can.manage ? (
                  <Button size="sm" className="h-11" onClick={() => void newDraft(r)}>
                    <Plus aria-hidden="true" />
                    {t('timetable.newDraft')}
                    <span className="sr-only">: {r.label}</span>
                  </Button>
                ) : null}
              </div>
            </li>
          ))}
        </ul>
      ) : null}
    </div>
  );
}

/** A section's week (Monday to the last school day), with arrangement periods shown. */
export function SectionWeekPage() {
  const { t } = useTranslation();
  const { id = '' } = useParams();
  const me = useCurrentUser();
  const office = holds(me, 'timetable.manage') || holds(me, 'timetable.publish');
  const versions = useQuery({ queryKey: ['timetable', 'versions', id], queryFn: apiGetBody<{ data: TimetableVersion[] }>('/timetables', { section_id: id }), retry: false, enabled: office });

  return (
    <div className="mx-auto flex max-w-4xl flex-col gap-4">
      <Link to="/timetable" className="text-sm text-primary underline-offset-4 hover:underline">
        {t('timetable.back')}
      </Link>
      <SectionWeekView sectionId={id} />
      {office && versions.data && versions.data.data.length > 0 ? <Versions versions={versions.data.data} /> : null}
    </div>
  );
}

function Versions({ versions }: { versions: TimetableVersion[] }) {
  const { t, i18n } = useTranslation();

  return (
    <Card className="flex flex-col gap-2">
      <h2 className="text-lg font-semibold">{t('timetable.versions')}</h2>
      <p className="text-sm text-muted">{t('timetable.versionsHint')}</p>
      <ul className="flex flex-col divide-y divide-border">
        {versions.map((v) => (
          <li key={v.id} className="flex flex-wrap items-center gap-2 py-2 text-sm">
            <span className="font-semibold">{t('timetable.versionN', { version: v.version })}</span>
            <StatusChip status={v.status === 'draft' ? 'draft' : v.in_force ? 'approved' : 'published'} label={v.status === 'draft' ? t('timetable.status.draft') : v.in_force ? t('timetable.status.inForce') : t('timetable.status.published')} />
            <span className="text-muted">
              {[
                v.effective_from ? t('timetable.from', { date: formatDate(asDate(v.effective_from), i18n.language) }) : null,
                v.published_by ? t('timetable.publishedBy', { name: v.published_by }) : v.created_by ? t('timetable.draftedBy', { name: v.created_by }) : null,
                t('timetable.periodCount', { count: v.periods }),
              ]
                .filter(Boolean)
                .join(' · ')}
            </span>
            {v.status === 'draft' ? (
              <Link to={`/timetable/drafts/${v.id}`} className="ms-auto text-primary underline-offset-4 hover:underline">
                {t('timetable.open')}
                <span className="sr-only">: {t('timetable.versionN', { version: v.version })}</span>
              </Link>
            ) : null}
          </li>
        ))}
      </ul>
    </Card>
  );
}

function SectionWeekView({ sectionId }: { sectionId: string }) {
  const { t, i18n } = useTranslation();
  const [params, setParams] = useSearchParams();
  const date = params.get('date') ?? todayInIndia();
  const week = useQuery({ queryKey: ['timetable', 'week', sectionId, date], queryFn: apiGetBody<{ data: SectionWeek }>(`/timetable/sections/${sectionId}/week`, { date }), retry: false });
  const data = week.data?.data;

  return (
    <div className="flex flex-col gap-3">
      {data ? <h2 className="text-xl font-semibold">{t('timetable.sectionWeek', { section: data.section.label })}</h2> : null}
      <WeekNav start={data?.week_start ?? date} onChange={(d) => setParams({ date: d }, { replace: true })} />
      {week.isPending ? <Spinner label={t('common.loading')} /> : null}
      {week.error ? <Alert tone="danger">{errorText(t, week.error)}</Alert> : null}
      {data && !data.published ? <Alert tone="info">{t('timetable.notPublished')}</Alert> : null}
      {data && data.published ? (
        <div className="grid gap-3 lg:grid-cols-2">
          {data.days.map((d) => (
            <DayCard key={d.date} title={dayLabel(d.date, i18n.language)} note={d.holiday ? <span className="text-xs font-medium text-warning">{t('timetable.holiday', { title: d.holiday })}</span> : null}>
              {d.holiday || d.version === null ? (
                <p className="text-sm text-muted">{d.holiday ? t('timetable.closed') : t('timetable.notYet')}</p>
              ) : (
                <ol className="flex flex-col gap-1">
                  {d.periods.map((p) => (
                    <PeriodLine key={p.period} period={p.period} starts={p.starts} ends={p.ends} tone={p.substitute ? 'cover' : p.subject ? 'default' : 'empty'}>
                      {p.subject ? (
                        <>
                          <p className="font-medium">{p.subject}</p>
                          <p className="text-xs text-muted">
                            {[p.substitute ? t('timetable.coveredBy', { name: p.substitute }) : p.teacher, p.room ? t('timetable.room', { room: p.room }) : null].filter(Boolean).join(' · ')}
                          </p>
                        </>
                      ) : (
                        t('timetable.free')
                      )}
                    </PeriodLine>
                  ))}
                </ol>
              )}
            </DayCard>
          ))}
        </div>
      ) : null}
    </div>
  );
}

/** A teacher's own week: their lessons, the arrangement periods they cover, days on leave. */
export function MyTimetablePage() {
  const { t, i18n } = useTranslation();
  const [params, setParams] = useSearchParams();
  const date = params.get('date') ?? todayInIndia();
  const week = useQuery({ queryKey: ['timetable', 'me', date], queryFn: apiGetBody<{ data: TeacherWeek }>('/timetable/me', { date }), retry: false });
  const data = week.data?.data;

  return (
    <div className="mx-auto flex max-w-4xl flex-col gap-4">
      <Link to="/timetable" className="text-sm text-primary underline-offset-4 hover:underline">
        {t('timetable.back')}
      </Link>
      <h1 className="text-2xl font-semibold tracking-tight">{t('timetable.mine')}</h1>
      <WeekNav start={data?.week_start ?? date} onChange={(d) => setParams({ date: d }, { replace: true })} />
      {week.isPending ? <Spinner label={t('common.loading')} /> : null}
      {week.error ? <Alert tone="danger">{errorText(t, week.error)}</Alert> : null}
      {data ? (
        <div className="grid gap-3 lg:grid-cols-2">
          {data.days.map((d) => (
            <DayCard
              key={d.date}
              title={dayLabel(d.date, i18n.language)}
              note={d.holiday ? <span className="text-xs font-medium text-warning">{t('timetable.holiday', { title: d.holiday })}</span> : d.on_leave ? <StatusChip status="pending" label={t('timetable.onLeave')} /> : null}
            >
              {d.periods.length === 0 ? (
                <p className="text-sm text-muted">{d.holiday ? t('timetable.closed') : t('timetable.nothing')}</p>
              ) : (
                <ol className="flex flex-col gap-1">
                  {d.periods.map((p) => (
                    <PeriodLine key={`${p.kind}-${p.period}-${p.section_id}`} period={p.period} starts={p.starts} ends={p.ends} tone={p.kind === 'arrangement' ? 'cover' : 'default'}>
                      <p className="font-medium">
                        {p.section} · {p.subject}
                      </p>
                      <p className="text-xs text-muted">
                        {[p.kind === 'arrangement' ? t('timetable.arrangementFor', { name: p.absent_teacher }) : null, p.room ? t('timetable.room', { room: p.room }) : null].filter(Boolean).join(' · ')}
                      </p>
                    </PeriodLine>
                  ))}
                </ol>
              )}
            </DayCard>
          ))}
        </div>
      ) : null}
    </div>
  );
}
