import { EmptyState, StatusChip } from '@campus-tab/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, Handshake, Plus, Trash2, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Alert, Card, Dialog, Field, Input, Select, Spinner } from '@/components/ui/form';
import { errorText } from '@/features/auth/errors';
import { apiGet } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { apiGetBody } from '@/lib/requests';
import { type MeetingDetail, type Meeting, ptm, type Summary } from './api';

const asDate = (d: string) => `${d}T12:00:00+05:30`;

/** Parent-teacher meetings that concern you; the office creates them. */
export function PtmListPage() {
  const { t, i18n } = useTranslation();
  const list = useQuery({ queryKey: ['ptm', 'meetings'], queryFn: apiGetBody<{ data: Meeting[]; can: { manage: boolean } }>('/ptm/meetings'), retry: false });
  const [creating, setCreating] = useState(false);
  const rows = list.data?.data ?? [];

  return (
    <div className="mx-auto flex max-w-3xl flex-col gap-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-semibold tracking-tight">{t('nav.ptm')}</h1>
          <p className="mt-1 text-sm text-muted">{t('ptm.intro')}</p>
        </div>
        {list.data?.can.manage ? (
          <Button onClick={() => setCreating(true)}>
            <Plus aria-hidden="true" />
            {t('ptm.create')}
          </Button>
        ) : null}
      </div>
      {list.isPending ? <Spinner label={t('common.loading')} /> : null}
      {list.error ? <Alert tone="danger">{errorText(t, list.error)}</Alert> : null}
      {list.data && rows.length === 0 ? <EmptyState icon={<Handshake className="size-5" />} title={t('ptm.empty')} /> : null}
      <ul className="flex flex-col gap-2">
        {rows.map((m) => (
          <li key={m.id}>
            <Link to={`/ptm/${m.id}`} className="flex flex-col gap-1 rounded-card border border-border bg-surface p-4 hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-ring">
              <span className="text-base font-semibold">{m.title}</span>
              <span className="text-sm text-muted">
                {formatDate(asDate(m.date), i18n.language)} · {m.starts}–{m.ends} · {m.classes.join(', ')}
              </span>
            </Link>
          </li>
        ))}
      </ul>
      {creating ? <CreateDialog onClose={() => setCreating(false)} /> : null}
    </div>
  );
}

function CreateDialog({ onClose }: { onClose: () => void }) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const classes = useQuery({ queryKey: ['ptm', 'classes'], queryFn: apiGet<{ id: string; name: string }[]>('/ptm/classes'), retry: false });
  const [form, setForm] = useState({ title: '', date: '', starts: '09:00', ends: '12:00', class_ids: [] as string[] });
  const [error, setError] = useState<string | null>(null);
  const valid = form.title.trim().length >= 2 && form.date !== '' && form.class_ids.length > 0 && form.starts < form.ends;

  const save = async () => {
    setError(null);
    try {
      const m = await ptm.create({ ...form, title: form.title.trim() });
      void queryClient.invalidateQueries({ queryKey: ['ptm'] });
      void navigate(`/ptm/${m.id}`);
    } catch (e) {
      setError(errorText(t, e));
    }
  };

  return (
    <Dialog open title={t('ptm.create')} onClose={onClose}>
      <form
        className="flex flex-col gap-3"
        noValidate
        onSubmit={(e) => {
          e.preventDefault();
          if (valid) void save();
        }}
      >
        <Field label={t('ptm.fields.title')}>{(p) => <Input {...p} value={form.title} maxLength={120} onChange={(e) => setForm({ ...form, title: e.target.value })} />}</Field>
        <div className="grid gap-3 sm:grid-cols-3">
          <Field label={t('ptm.fields.date')}>{(p) => <Input {...p} type="date" value={form.date} onChange={(e) => setForm({ ...form, date: e.target.value })} />}</Field>
          <Field label={t('ptm.fields.starts')}>{(p) => <Input {...p} type="time" value={form.starts} onChange={(e) => setForm({ ...form, starts: e.target.value })} />}</Field>
          <Field label={t('ptm.fields.ends')}>{(p) => <Input {...p} type="time" value={form.ends} onChange={(e) => setForm({ ...form, ends: e.target.value })} />}</Field>
        </div>
        <fieldset className="flex flex-wrap gap-x-4 gap-y-1">
          <legend className="mb-1 text-sm font-medium">{t('ptm.fields.classes')}</legend>
          {(classes.data ?? []).map((c) => (
            <label key={c.id} className="flex min-h-11 items-center gap-2 text-sm">
              <input type="checkbox" className="size-4" checked={form.class_ids.includes(c.id)} onChange={(e) => setForm({ ...form, class_ids: e.target.checked ? [...form.class_ids, c.id] : form.class_ids.filter((x) => x !== c.id) })} />
              {c.name}
            </label>
          ))}
        </fieldset>
        {error ? <Alert tone="danger">{error}</Alert> : null}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>
            {t('common.cancel')}
          </Button>
          <Button type="submit" disabled={!valid}>
            {t('ptm.createSave')}
          </Button>
        </div>
      </form>
    </Dialog>
  );
}

/** One meeting: a teacher's own slots and bookings, or a parent's booking screen. */
export function PtmMeetingPage() {
  const { t, i18n } = useTranslation();
  const { id = '' } = useParams();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const meeting = useQuery({ queryKey: ['ptm', 'meeting', id], queryFn: apiGet<MeetingDetail>(`/ptm/meetings/${id}`), retry: false, refetchOnWindowFocus: true });
  const [error, setError] = useState<string | null>(null);
  const m = meeting.data;

  const run = async (action: () => Promise<unknown>) => {
    setError(null);
    try {
      await action();
      void queryClient.invalidateQueries({ queryKey: ['ptm'] });
      return true;
    } catch (e) {
      setError(errorText(t, e));
      void queryClient.invalidateQueries({ queryKey: ['ptm', 'meeting', id] });
      return false;
    }
  };

  return (
    <div className="mx-auto flex max-w-3xl flex-col gap-4">
      <Link to="/ptm" className="text-sm text-primary underline-offset-4 hover:underline">
        {t('ptm.back')}
      </Link>
      {meeting.isPending ? <Spinner label={t('common.loading')} /> : null}
      {meeting.error ? <Alert tone="danger">{errorText(t, meeting.error)}</Alert> : null}
      {m ? (
        <>
          <div className="flex flex-wrap items-end justify-between gap-3">
            <div>
              <h1 className="text-2xl font-semibold tracking-tight">{m.title}</h1>
              <p className="mt-1 text-sm text-muted">
                {formatDate(asDate(m.date), i18n.language)} · {m.starts}–{m.ends} · {m.classes.join(', ')}
              </p>
            </div>
            <div className="flex flex-wrap gap-2">
              {m.can.summary ? (
                <Button asChild variant="outline">
                  <Link to={`/ptm/${m.id}/summary`}>{t('ptm.summary.title')}</Link>
                </Button>
              ) : null}
              {m.can.manage ? (
                <Button variant="ghost" className="text-danger" onClick={() => void run(() => ptm.remove(m.id)).then((ok) => ok && navigate('/ptm'))}>
                  <Trash2 aria-hidden="true" />
                  {t('ptm.delete')}
                </Button>
              ) : null}
            </div>
          </div>
          {error ? <Alert tone="danger">{error}</Alert> : null}
          {m.mine ? <TeacherSlots meeting={m} run={run} /> : null}
          {m.children ? <ParentBooking meeting={m} run={run} /> : null}
          {m.role === 'office' && !m.mine ? <p className="text-sm text-muted">{t('ptm.officeHint')}</p> : null}
        </>
      ) : null}
    </div>
  );
}

function TeacherSlots({ meeting, run }: { meeting: MeetingDetail; run: (a: () => Promise<unknown>) => Promise<boolean> }) {
  const { t } = useTranslation();
  const [form, setForm] = useState({ starts: meeting.starts, ends: meeting.ends, minutes: '10' });
  const mine = meeting.mine ?? [];

  return (
    <Card className="flex flex-col gap-3">
      <h2 className="text-lg font-semibold">{t('ptm.mySlots')}</h2>
      <form
        className="flex flex-wrap items-end gap-2"
        onSubmit={(e) => {
          e.preventDefault();
          void run(() => ptm.publishSlots(meeting.id, { starts: form.starts, ends: form.ends, minutes: Number(form.minutes) }));
        }}
      >
        <Field label={t('ptm.fields.from')} className="w-32">{(p) => <Input {...p} type="time" value={form.starts} onChange={(e) => setForm({ ...form, starts: e.target.value })} />}</Field>
        <Field label={t('ptm.fields.to')} className="w-32">{(p) => <Input {...p} type="time" value={form.ends} onChange={(e) => setForm({ ...form, ends: e.target.value })} />}</Field>
        <Field label={t('ptm.fields.minutes')} className="w-32">
          {(p) => (
            <Select {...p} value={form.minutes} onChange={(e) => setForm({ ...form, minutes: e.target.value })}>
              {['5', '10', '15', '20', '30'].map((n) => (
                <option key={n} value={n}>
                  {t('ptm.minutesN', { count: Number(n) })}
                </option>
              ))}
            </Select>
          )}
        </Field>
        <Button type="submit">
          <Plus aria-hidden="true" />
          {t('ptm.publish')}
        </Button>
      </form>
      {mine.length === 0 ? <p className="text-sm text-muted">{t('ptm.noSlots')}</p> : null}
      <ul className="flex flex-col divide-y divide-border">
        {mine.map((s) => (
          <li key={s.id} className="flex flex-wrap items-center gap-2 py-2">
            <span className="w-28 text-sm font-medium tabular-nums">
              {s.starts}–{s.ends}
            </span>
            {s.booking ? (
              <>
                <span className="min-w-0 flex-1 text-sm">
                  {s.booking.student} · {s.booking.section}
                  <span className="block text-xs text-muted">{t('ptm.bookedBy', { name: s.booking.parent })}</span>
                </span>
                {s.booking.attendance ? (
                  <StatusChip status={s.booking.attendance === 'attended' ? 'approved' : 'rejected'} label={t(`ptm.attendance.${s.booking.attendance}`)} />
                ) : null}
                <Button size="sm" variant="outline" className="h-11" onClick={() => void run(() => ptm.attendance(s.booking!.id, true))}>
                  <Check aria-hidden="true" />
                  {t('ptm.came')}
                  <span className="sr-only">: {s.booking.student}</span>
                </Button>
                <Button size="sm" variant="ghost" className="h-11" onClick={() => void run(() => ptm.attendance(s.booking!.id, false))}>
                  <X aria-hidden="true" />
                  {t('ptm.didNotCome')}
                  <span className="sr-only">: {s.booking.student}</span>
                </Button>
              </>
            ) : (
              <>
                <span className="min-w-0 flex-1 text-sm text-muted">{t('ptm.free')}</span>
                <Button size="sm" variant="ghost" className="h-11 text-danger" onClick={() => void run(() => ptm.removeSlot(s.id))}>
                  <Trash2 aria-hidden="true" />
                  {t('ptm.removeSlot')}
                  <span className="sr-only">
                    : {s.starts}–{s.ends}
                  </span>
                </Button>
              </>
            )}
          </li>
        ))}
      </ul>
    </Card>
  );
}

function ParentBooking({ meeting, run }: { meeting: MeetingDetail; run: (a: () => Promise<unknown>) => Promise<boolean> }) {
  const { t } = useTranslation();
  const [moving, setMoving] = useState<string | null>(null);

  return (
    <>
      <p className="text-sm text-muted">{t('ptm.parentHint', { hours: meeting.cutoff_hours })}</p>
      {(meeting.children ?? []).map((child) => (
        <Card key={child.student_id} className="flex flex-col gap-3">
          <h2 className="text-lg font-semibold">
            {child.name} · {child.section}
          </h2>
          {child.teachers.map((teacher) => {
            const subjects = teacher.subjects.map((s) => (s === 'class_teacher' ? t('ptm.classTeacher') : s)).join(', ');
            const pickable = teacher.slots.filter((s) => s.free);
            return (
              <section key={teacher.teacher_id} className="flex flex-col gap-2 border-t border-border pt-3">
                <h3 className="text-sm font-semibold">
                  {teacher.name}
                  {subjects ? <span className="font-normal text-muted"> · {subjects}</span> : null}
                </h3>
                {teacher.booking ? (
                  <div className="flex flex-wrap items-center gap-2">
                    <StatusChip status="approved" label={t('ptm.yourSlot', { from: teacher.booking.starts, to: teacher.booking.ends })} />
                    {teacher.booking.can_change ? (
                      <>
                        <Button size="sm" variant="outline" className="h-11" onClick={() => setMoving(moving === teacher.booking!.id ? null : teacher.booking!.id)}>
                          {t('ptm.change')}
                          <span className="sr-only">: {teacher.name}</span>
                        </Button>
                        <Button size="sm" variant="ghost" className="h-11 text-danger" onClick={() => void run(() => ptm.cancel(teacher.booking!.id))}>
                          {t('ptm.cancel')}
                          <span className="sr-only">: {teacher.name}</span>
                        </Button>
                      </>
                    ) : (
                      <span className="text-xs text-muted">{t('ptm.fixed')}</span>
                    )}
                  </div>
                ) : null}
                {teacher.slots.length === 0 ? <p className="text-sm text-muted">{t('ptm.noSlotsYet')}</p> : null}
                {!teacher.booking || moving === teacher.booking.id ? (
                  pickable.length === 0 && teacher.slots.length > 0 ? (
                    <p className="text-sm text-muted">{t('ptm.allTaken')}</p>
                  ) : (
                    <div className="flex flex-wrap gap-2" role="group" aria-label={t('ptm.slotsOf', { name: teacher.name })}>
                      {pickable.map((s) => (
                        <Button
                          key={s.id}
                          size="sm"
                          variant="outline"
                          className="h-11 tabular-nums"
                          onClick={() =>
                            void run(() => (teacher.booking ? ptm.move(teacher.booking.id, s.id) : ptm.book(s.id, child.student_id))).then(() => setMoving(null))
                          }
                        >
                          {s.starts}–{s.ends}
                          <span className="sr-only">: {teacher.booking ? t('ptm.moveTo') : t('ptm.book')}</span>
                        </Button>
                      ))}
                    </div>
                  )
                ) : null}
              </section>
            );
          })}
        </Card>
      ))}
      {(meeting.children ?? []).length === 0 ? <p className="text-sm text-muted">{t('ptm.noChildren')}</p> : null}
    </>
  );
}

/** For the Principal: slots, bookings and who came, per teacher and per class. */
export function PtmSummaryPage() {
  const { t, i18n } = useTranslation();
  const { id = '' } = useParams();
  const summary = useQuery({ queryKey: ['ptm', 'summary', id], queryFn: apiGet<Summary>(`/ptm/meetings/${id}/summary`), retry: false });
  const s = summary.data;

  const table = (label: string, head: string[], rows: (string | number)[][]) => (
    <div tabIndex={0} role="region" aria-label={label} className="overflow-x-auto rounded-input border border-border focus-visible:outline-2 focus-visible:outline-ring">
      <table className="w-full text-sm">
        <thead className="bg-surface-muted">
          <tr>
            {head.map((h, i) => (
              <th key={h} scope="col" className={`px-3 py-2 font-medium ${i === 0 ? 'text-start' : 'text-end'}`}>
                {h}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {rows.map((r) => (
            <tr key={String(r[0])} className="border-t border-border">
              {r.map((c, i) => (
                <td key={i} className={`px-3 py-2 ${i === 0 ? '' : 'text-end tabular-nums'}`}>
                  {c}
                </td>
              ))}
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );

  return (
    <div className="mx-auto flex max-w-3xl flex-col gap-4">
      <Link to={`/ptm/${id}`} className="text-sm text-primary underline-offset-4 hover:underline">
        {t('ptm.backToMeeting')}
      </Link>
      <h1 className="text-2xl font-semibold tracking-tight">{t('ptm.summary.title')}</h1>
      {summary.isPending ? <Spinner label={t('common.loading')} /> : null}
      {summary.error ? <Alert tone="danger">{errorText(t, summary.error)}</Alert> : null}
      {s ? (
        <>
          <p className="text-sm text-muted">
            {s.meeting.title} · {formatDate(asDate(s.meeting.date), i18n.language)}
          </p>
          <h2 className="text-lg font-semibold">{t('ptm.summary.byTeacher')}</h2>
          {table(
            t('ptm.summary.byTeacher'),
            [t('ptm.summary.teacher'), t('ptm.summary.slots'), t('ptm.summary.booked'), t('ptm.summary.attended'), t('ptm.summary.absent')],
            s.teachers.map((r) => [r.teacher, r.slots, r.booked, r.attended, r.absent]),
          )}
          <h2 className="text-lg font-semibold">{t('ptm.summary.byClass')}</h2>
          {table(
            t('ptm.summary.byClass'),
            [t('ptm.summary.section'), t('ptm.summary.children'), t('ptm.summary.families'), t('ptm.summary.came')],
            s.classes.map((r) => [r.section, r.children, r.booked, r.attended]),
          )}
        </>
      ) : null}
    </div>
  );
}
