import { EmptyState, StatusChip } from '@campus-tab/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { CalendarRange, Plus, Send, ShieldCheck, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useParams, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Alert, Card, Dialog, Field, Input, Spinner } from '@/components/ui/form';
import { errorText } from '@/features/auth/errors';
import { holds } from '@/features/auth/permissions';
import { useCurrentUser } from '@/features/auth/RequireSession';
import { ApiError, apiGet } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { apiGetBody } from '@/lib/requests';
import { type DateSheet, type Duty, type ExamList, exams, type InvigilatorSuggestion, type SheetPaper, type SheetRow } from './api';

const asDate = (d: string) => `${d}T12:00:00+05:30`;

/** Exams and the classes whose date sheets you may see (drafts only for the office). */
export function ExamListPage() {
  const { t, i18n } = useTranslation();
  const me = useCurrentUser();
  const list = useQuery({ queryKey: ['exams', 'list'], queryFn: apiGetBody<ExamList>('/exams/datesheets'), retry: false });
  const rows = list.data?.data ?? [];

  return (
    <div className="mx-auto flex max-w-3xl flex-col gap-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-semibold tracking-tight">{t('nav.exams')}</h1>
          <p className="mt-1 text-sm text-muted">{list.data?.can.manage ? t('exams.officeIntro') : t('exams.intro')}</p>
        </div>
        {holds(me, 'invigilation.view', 'own') ? (
          <Button asChild variant="outline">
            <Link to="/exams/duties">
              <ShieldCheck aria-hidden="true" />
              {t('exams.myDuties')}
            </Link>
          </Button>
        ) : null}
      </div>
      {list.isPending ? <Spinner label={t('common.loading')} /> : null}
      {list.error ? <Alert tone="danger">{errorText(t, list.error)}</Alert> : null}
      {list.data && rows.length === 0 ? <EmptyState icon={<CalendarRange className="size-5" />} title={t('exams.empty')} /> : null}
      {rows.map((exam) => (
        <Card key={exam.id} className="flex flex-col gap-2">
          <h2 className="text-lg font-semibold">{exam.name}</h2>
          <p className="text-sm text-muted">{t('exams.range', { from: formatDate(asDate(exam.from), i18n.language), to: formatDate(asDate(exam.to), i18n.language) })}</p>
          <ul className="flex flex-wrap gap-2">
            {exam.classes.map((c) => (
              <li key={c.class_id}>
                <Link
                  to={`/exams/${exam.id}?class=${c.class_id}`}
                  className="inline-flex min-h-11 items-center gap-2 rounded-input border border-border px-3 text-sm font-medium hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-ring"
                >
                  {c.name}
                  {list.data?.can.manage ? <StatusChip status={c.published ? 'published' : 'draft'} label={c.published ? t('exams.published') : t('exams.draft')} /> : null}
                </Link>
              </li>
            ))}
          </ul>
        </Card>
      ))}
    </div>
  );
}

type Edit = Record<string, { date: string; starts: string; ends: string; rooms: Record<string, string> }>;

/** A class's date sheet: the office edits dates, times and rooms and gives invigilation duties; everyone else reads it. */
export function DateSheetPage() {
  const { t, i18n } = useTranslation();
  const { id = '' } = useParams();
  const [params] = useSearchParams();
  const classId = params.get('class') ?? '';
  const queryClient = useQueryClient();
  const sheet = useQuery({ queryKey: ['exams', 'sheet', id, classId], queryFn: apiGet<DateSheet>(`/exams/${id}/datesheet`, { class_id: classId }), retry: false });
  const [edit, setEdit] = useState<Edit | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState<string | null>(null);
  const [assigning, setAssigning] = useState<{ row: SheetRow; paper: SheetPaper } | null>(null);
  const s = sheet.data;

  const refresh = () => void queryClient.invalidateQueries({ queryKey: ['exams'] });
  const run = async (action: () => Promise<unknown>, done?: string) => {
    setError(null);
    setSaved(null);
    try {
      await action();
      refresh();
      if (done) setSaved(done);
      return true;
    } catch (e) {
      setError(e instanceof ApiError && e.code === 'date_sheet_clash' ? `${t('exams.clash')} ${e.message}` : errorText(t, e));
      return false;
    }
  };

  const startEdit = (data: DateSheet) =>
    setEdit(
      Object.fromEntries(
        data.rows.map((r) => [r.subject_id, { date: r.date ?? data.exam.from, starts: r.starts ?? '09:00', ends: r.ends ?? '12:00', rooms: Object.fromEntries(r.papers.map((p) => [p.section_id, p.room ?? ''])) }]),
      ),
    );

  const save = async () => {
    if (!edit) return;
    const rows = Object.entries(edit).map(([subjectId, r]) => ({ subject_id: subjectId, date: r.date, starts: r.starts, ends: r.ends, rooms: Object.fromEntries(Object.entries(r.rooms).map(([k, v]) => [k, v.trim() || null])) }));
    if (await run(() => exams.save(id, classId, rows), t('exams.saved'))) setEdit(null);
  };

  return (
    <div className="mx-auto flex max-w-4xl flex-col gap-4">
      <Link to="/exams" className="text-sm text-primary underline-offset-4 hover:underline">
        {t('exams.back')}
      </Link>
      {sheet.isPending ? <Spinner label={t('common.loading')} /> : null}
      {sheet.error ? <Alert tone="danger">{errorText(t, sheet.error)}</Alert> : null}
      {s ? (
        <>
          <div className="flex flex-wrap items-end justify-between gap-3">
            <div>
              <h1 className="text-2xl font-semibold tracking-tight">{t('exams.sheetTitle', { exam: s.exam.name, class: s.class.name })}</h1>
              <p className="mt-1 text-sm text-muted">{t('exams.range', { from: formatDate(asDate(s.exam.from), i18n.language), to: formatDate(asDate(s.exam.to), i18n.language) })}</p>
            </div>
            {s.can.manage ? (
              <div className="flex flex-wrap items-center gap-2">
                <StatusChip status={s.published ? 'published' : 'draft'} label={s.published ? t('exams.published') : t('exams.draft')} />
                {edit ? null : (
                  <Button variant="outline" onClick={() => startEdit(s)}>
                    {t('exams.edit')}
                  </Button>
                )}
                {!s.published && !edit ? (
                  <Button disabled={s.rows.some((r) => !r.date)} title={s.rows.some((r) => !r.date) ? t('exams.publishNeedsDates') : undefined} onClick={() => void run(() => exams.publish(id, classId), t('exams.publishedNow'))}>
                    <Send aria-hidden="true" />
                    {t('exams.publish')}
                  </Button>
                ) : null}
              </div>
            ) : null}
          </div>
          {error ? <Alert tone="danger">{error}</Alert> : null}
          {saved ? <Alert tone="success">{saved}</Alert> : null}

          {edit ? (
            <Card className="flex flex-col gap-4">
              <p className="text-sm text-muted">{t('exams.editHint')}</p>
              {s.rows.map((r) => {
                const e = edit[r.subject_id]!;
                const set = (patch: Partial<Edit[string]>) => setEdit({ ...edit, [r.subject_id]: { ...e, ...patch } });
                return (
                  <fieldset key={r.subject_id} className="flex flex-col gap-2 border-t border-border pt-3">
                    <legend className="text-sm font-semibold">{r.subject}</legend>
                    <div className="grid gap-2 sm:grid-cols-3">
                      <Field label={t('exams.date')}>{(p) => <Input {...p} type="date" min={s.exam.from} max={s.exam.to} value={e.date} onChange={(ev) => set({ date: ev.target.value })} />}</Field>
                      <Field label={t('exams.starts')}>{(p) => <Input {...p} type="time" value={e.starts} onChange={(ev) => set({ starts: ev.target.value })} />}</Field>
                      <Field label={t('exams.ends')}>{(p) => <Input {...p} type="time" value={e.ends} onChange={(ev) => set({ ends: ev.target.value })} />}</Field>
                    </div>
                    <div className="grid gap-2 sm:grid-cols-3">
                      {r.papers.map((p) => (
                        <Field key={p.section_id} label={t('exams.roomFor', { section: p.section })}>
                          {(fp) => <Input {...fp} value={e.rooms[p.section_id] ?? ''} maxLength={30} onChange={(ev) => set({ rooms: { ...e.rooms, [p.section_id]: ev.target.value } })} />}
                        </Field>
                      ))}
                    </div>
                  </fieldset>
                );
              })}
              <div className="flex flex-wrap gap-2">
                <Button onClick={() => void save()}>{t('exams.save')}</Button>
                <Button variant="outline" onClick={() => setEdit(null)}>
                  {t('common.cancel')}
                </Button>
              </div>
            </Card>
          ) : (
            <ul className="flex flex-col gap-2">
              {s.rows.map((r) => (
                <li key={r.subject_id} className="flex flex-col gap-2 rounded-card border border-border bg-surface p-4">
                  <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 className="text-base font-semibold">{r.subject}</h2>
                    <p className="text-sm font-medium">{r.date ? `${formatDate(asDate(r.date), i18n.language)} · ${r.starts}–${r.ends}` : t('exams.notScheduled')}</p>
                  </div>
                  <ul className="flex flex-col gap-1">
                    {r.papers.map((p) => (
                      <li key={p.paper_id} className="flex flex-wrap items-center gap-2 text-sm">
                        <span className="w-12 font-medium">{p.section}</span>
                        <span className="text-muted">{p.room ? t('exams.room', { room: p.room }) : t('exams.noRoom')}</span>
                        {s.can.assign && p.slot_id ? (
                          <span className="flex flex-wrap items-center gap-1 sm:ms-auto">
                            {p.invigilators.map((d) => (
                              <span key={d.id} className="inline-flex items-center gap-1 rounded-full bg-surface-muted ps-3 text-xs">
                                {d.name}
                                <Button variant="ghost" size="icon" className="size-9" aria-label={t('exams.removeDuty', { name: d.name, section: p.section, subject: r.subject })} onClick={() => void run(() => exams.remove(d.id))}>
                                  <X aria-hidden="true" />
                                </Button>
                              </span>
                            ))}
                            <Button size="sm" variant="outline" className="h-11" onClick={() => setAssigning({ row: r, paper: p })}>
                              <Plus aria-hidden="true" />
                              {t('exams.addInvigilator')}
                              <span className="sr-only">
                                : {p.section}, {r.subject}
                              </span>
                            </Button>
                          </span>
                        ) : null}
                      </li>
                    ))}
                  </ul>
                </li>
              ))}
            </ul>
          )}
          {s.can.assign ? <DutyCounts examId={id} /> : null}
        </>
      ) : null}
      {assigning ? (
        <AssignDialog
          row={assigning.row}
          paper={assigning.paper}
          onClose={() => setAssigning(null)}
          onAssign={async (teacherId) => {
            const ok = await run(() => exams.assign(assigning.paper.slot_id!, teacherId));
            if (ok) setAssigning(null);
          }}
        />
      ) : null}
    </div>
  );
}

function DutyCounts({ examId }: { examId: string }) {
  const { t } = useTranslation();
  const data = useQuery({ queryKey: ['exams', 'duties', examId], queryFn: apiGet<{ counts: { teacher_id: string; name: string; duties: number }[]; max_per_day: number }>(`/exams/${examId}/duties`), retry: false });
  if (!data.data) return null;

  return (
    <Card className="flex flex-col gap-2">
      <h2 className="text-lg font-semibold">{t('exams.dutyCounts')}</h2>
      <p className="text-sm text-muted">{t('exams.dutyCountsHint', { max: data.data.max_per_day })}</p>
      {data.data.counts.length === 0 ? <p className="text-sm text-muted">{t('exams.noDuties')}</p> : null}
      <ul className="flex flex-wrap gap-2">
        {data.data.counts.map((c) => (
          <li key={c.teacher_id} className="rounded-full bg-surface-muted px-3 py-1 text-sm">
            {c.name} · {t('exams.dutiesN', { count: c.duties })}
          </li>
        ))}
      </ul>
    </Card>
  );
}

function AssignDialog({ row, paper, onClose, onAssign }: { row: SheetRow; paper: SheetPaper; onClose: () => void; onAssign: (teacherId: string) => Promise<void> }) {
  const { t } = useTranslation();
  const list = useQuery({ queryKey: ['exams', 'suggestions', paper.slot_id], queryFn: apiGet<InvigilatorSuggestion[]>(`/exams/slots/${paper.slot_id}/suggestions`), retry: false });

  return (
    <Dialog open title={t('exams.assignTitle', { section: paper.section, subject: row.subject })} onClose={onClose}>
      <p className="text-sm text-muted">{t('exams.assignHint')}</p>
      {list.isPending ? <Spinner label={t('common.loading')} /> : null}
      {list.error ? <Alert tone="danger">{errorText(t, list.error)}</Alert> : null}
      {list.data && list.data.length === 0 ? <Alert tone="warning">{t('exams.nobodyFree')}</Alert> : null}
      <ul className="flex max-h-[50vh] flex-col divide-y divide-border overflow-y-auto">
        {(list.data ?? []).map((s) => (
          <li key={s.staff_id} className="flex flex-wrap items-center gap-2 py-2">
            <div className="min-w-0 flex-1">
              <p className="text-sm font-semibold">{s.name}</p>
              <p className="text-xs text-muted">{[t('exams.inExam', { count: s.in_exam }), t('exams.thatDay', { count: s.that_day })].join(' · ')}</p>
            </div>
            <Button size="sm" className="h-11" onClick={() => void onAssign(s.staff_id)}>
              {t('exams.assign')}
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

/** A teacher's own invigilation duties. */
export function MyDutiesPage() {
  const { t, i18n } = useTranslation();
  const list = useQuery({ queryKey: ['exams', 'mine'], queryFn: apiGet<Duty[]>('/exams/duties/me'), retry: false });

  return (
    <div className="mx-auto flex max-w-3xl flex-col gap-4">
      <Link to="/exams" className="text-sm text-primary underline-offset-4 hover:underline">
        {t('exams.back')}
      </Link>
      <h1 className="text-2xl font-semibold tracking-tight">{t('exams.myDuties')}</h1>
      {list.isPending ? <Spinner label={t('common.loading')} /> : null}
      {list.error ? <Alert tone="danger">{errorText(t, list.error)}</Alert> : null}
      {list.data && list.data.length === 0 ? <EmptyState icon={<ShieldCheck className="size-5" />} title={t('exams.noMyDuties')} /> : null}
      <ul className="flex flex-col gap-2">
        {(list.data ?? []).map((d) => (
          <li key={d.id} className="flex flex-col gap-1 rounded-card border border-border bg-surface p-4">
            <span className="text-sm font-semibold">
              {formatDate(asDate(d.date), i18n.language)} · {d.starts}–{d.ends}
            </span>
            <span className="text-sm">
              {d.section} · {d.subject}
            </span>
            <span className="text-xs text-muted">{d.room ? t('exams.room', { room: d.room }) : t('exams.noRoom')}</span>
          </li>
        ))}
      </ul>
    </div>
  );
}
