import { EmptyState, type Status, StatusChip } from '@campus-tab/ui';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import { CalendarDays, CalendarPlus, Check, Download, Pencil, Plus, Trash2, X } from 'lucide-react';
import { useId, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Alert, Dialog, Field, Input, Select, Spinner, Textarea } from '@/components/ui/form';
import { errorText } from '@/features/auth/errors';
import { apiGet } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { apiGetBody } from '@/lib/requests';
import { type AudienceOptions, type AudienceType, type CalendarItem, type CalendarList, type EventInput, events, monthRange, thisMonth } from './api';
import { audienceLabel } from './audience';

const asDate = (d: string) => `${d}T12:00:00+05:30`;
const kindChip: Record<CalendarItem['kind'], Status> = { holiday: 'locked', exam: 'verified', event: 'published' };

/**
 * The school calendar for a month: holidays, exam dates and the events
 * meant for you, each one downloadable for a phone calendar (.ics). The
 * Clerk adds events for the whole school, a wing, classes, sections or
 * roles; one that closes the school waits for the Principal.
 */
export function EventsPage() {
  const { t, i18n } = useTranslation();
  const queryClient = useQueryClient();
  const monthId = useId();
  const [params, setParams] = useSearchParams();
  const month = params.get('month') ?? params.get('date')?.slice(0, 7) ?? thisMonth();
  const { from, to } = monthRange(month);
  const list = useQuery({ queryKey: ['events', from, to], queryFn: apiGetBody<CalendarList>('/events', { from, to }), retry: false });
  const can = list.data?.can ?? { manage: false, approve: false };
  const options = useQuery({ queryKey: ['events', 'options'], queryFn: apiGet<AudienceOptions>('/events/options'), retry: false, enabled: can.manage });
  const [editing, setEditing] = useState<CalendarItem | 'new' | null>(null);
  const [rejecting, setRejecting] = useState<CalendarItem | null>(null);
  const [error, setError] = useState<string | null>(null);
  const items = list.data?.data ?? [];

  const refresh = () => {
    void queryClient.invalidateQueries({ queryKey: ['events'] });
    void queryClient.invalidateQueries({ queryKey: ['approvals'] });
  };
  const run = async (action: () => Promise<unknown>) => {
    setError(null);
    try {
      await action();
      refresh();
    } catch (e) {
      setError(errorText(t, e));
    }
  };

  const when = (e: CalendarItem) => {
    const days = e.end_date !== e.date ? t('events.range', { from: formatDate(asDate(e.date), i18n.language), to: formatDate(asDate(e.end_date), i18n.language) }) : formatDate(asDate(e.date), i18n.language);
    return e.starts && e.ends ? `${days} · ${e.starts}–${e.ends}` : days;
  };

  return (
    <div className="mx-auto flex max-w-3xl flex-col gap-4">
      <div className="flex flex-wrap items-end justify-between gap-3">
        <div>
          <h1 className="text-2xl font-semibold tracking-tight">{t('nav.events')}</h1>
          <p className="mt-1 text-sm text-muted">{t('events.intro')}</p>
        </div>
        {can.manage ? (
          <Button onClick={() => setEditing('new')}>
            <Plus aria-hidden="true" />
            {t('events.add')}
          </Button>
        ) : null}
      </div>
      <div className="flex flex-wrap items-end gap-3">
        <div className="flex flex-col gap-1">
          <label htmlFor={monthId} className="text-sm font-medium">
            {t('events.month')}
          </label>
          <input
            id={monthId}
            type="month"
            value={month}
            onChange={(e) => e.target.value && setParams({ month: e.target.value }, { replace: true })}
            className="h-11 w-48 rounded-input border border-border bg-surface px-3 text-sm text-fg focus-visible:outline-2 focus-visible:outline-ring"
          />
        </div>
        <Button variant="outline" disabled={items.length === 0} onClick={() => void run(() => events.downloadRange(from, to))}>
          <Download aria-hidden="true" />
          {t('events.downloadMonth')}
        </Button>
      </div>
      {can.manage && !can.approve ? <p className="text-sm text-muted">{t('events.closingHint')}</p> : null}
      {list.isPending ? <Spinner label={t('common.loading')} /> : null}
      {list.error ? <Alert tone="danger">{errorText(t, list.error)}</Alert> : null}
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {list.data && items.length === 0 ? <EmptyState icon={<CalendarDays className="size-5" />} title={t('events.empty')} /> : null}

      {items.length > 0 ? (
        <ul className="flex flex-col gap-2">
          {items.map((e) => (
            <li key={e.id} className="flex flex-col gap-2 rounded-card border border-border bg-surface p-4">
              <div className="flex flex-wrap items-center gap-2">
                <span className="text-sm font-semibold">{when(e)}</span>
                <StatusChip status={kindChip[e.kind]} label={t(`events.kinds.${e.kind}`)} />
                {e.closes_school && e.kind === 'event' ? <span className="text-xs font-medium text-warning">{t('events.closesSchool')}</span> : null}
                {e.status !== 'published' ? <StatusChip status={e.status === 'pending' ? 'pending' : 'rejected'} label={t(`events.status.${e.status}`)} className="ms-auto" /> : null}
              </div>
              <p className="text-base break-words">{e.title}</p>
              {e.place || e.description ? <p className="text-sm text-muted">{[e.place ? t('events.at', { place: e.place }) : null, e.description].filter(Boolean).join(' · ')}</p> : null}
              {can.manage && e.kind === 'event' ? <p className="text-xs text-muted">{audienceLabel(t, e.audience, options.data)}</p> : null}
              {e.decision_note && e.status === 'rejected' ? <p className="text-xs text-muted">{t('events.rejectedNote', { note: e.decision_note })}</p> : null}
              <div className="flex flex-wrap gap-2">
                {e.kind === 'event' && e.status === 'published' ? (
                  <Button size="sm" variant="outline" className="h-11" onClick={() => void run(() => events.downloadOne(e.id))}>
                    <CalendarPlus aria-hidden="true" />
                    {t('events.addToCalendar')}
                    <span className="sr-only">: {e.title}</span>
                  </Button>
                ) : null}
                {e.kind === 'event' && e.status === 'pending' && can.approve ? (
                  <>
                    <Button size="sm" className="h-11" onClick={() => void run(() => events.approve(e.id))}>
                      <Check aria-hidden="true" />
                      {t('events.approve')}
                      <span className="sr-only">: {e.title}</span>
                    </Button>
                    <Button size="sm" variant="outline" className="h-11" onClick={() => setRejecting(e)}>
                      <X aria-hidden="true" />
                      {t('events.reject')}
                      <span className="sr-only">: {e.title}</span>
                    </Button>
                  </>
                ) : null}
                {e.kind === 'event' && can.manage ? (
                  <>
                    <Button size="sm" variant="outline" className="h-11" onClick={() => setEditing(e)}>
                      <Pencil aria-hidden="true" />
                      {t('events.edit')}
                      <span className="sr-only">: {e.title}</span>
                    </Button>
                    <Button size="sm" variant="ghost" className="h-11 text-danger" onClick={() => void run(() => events.remove(e.id))}>
                      <Trash2 aria-hidden="true" />
                      {t('events.delete')}
                      <span className="sr-only">: {e.title}</span>
                    </Button>
                  </>
                ) : null}
              </div>
            </li>
          ))}
        </ul>
      ) : null}

      {editing && options.data ? <EventDialog item={editing === 'new' ? null : editing} month={month} options={options.data} onClose={() => setEditing(null)} onSaved={refresh} /> : null}
      {rejecting ? (
        <RejectDialog
          item={rejecting}
          onClose={() => setRejecting(null)}
          onReject={async (note) => {
            await run(() => events.reject(rejecting.id, note));
            setRejecting(null);
          }}
        />
      ) : null}
    </div>
  );
}

function EventDialog({ item, month, options, onClose, onSaved }: { item: CalendarItem | null; month: string; options: AudienceOptions; onClose: () => void; onSaved: () => void }) {
  const { t } = useTranslation();
  const [form, setForm] = useState<EventInput>({
    title: item?.title ?? '',
    date: item?.date ?? `${month}-01`,
    end_date: item?.end_date ?? null,
    starts: item?.starts ?? '',
    ends: item?.ends ?? '',
    place: item?.place ?? '',
    description: item?.description ?? '',
    audience: item?.audience ?? { type: 'school', values: [] },
    closes_school: item?.closes_school ?? false,
  });
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const choices: { value: string; label: string }[] =
    form.audience.type === 'wing'
      ? options.wings.map((w) => ({ value: w, label: w }))
      : form.audience.type === 'class'
        ? options.classes.map((c) => ({ value: c.id, label: c.name }))
        : form.audience.type === 'section'
          ? options.sections.map((s) => ({ value: s.id, label: s.label }))
          : form.audience.type === 'role'
            ? options.roles.map((r) => ({ value: r, label: t(`events.roles.${r}`) }))
            : [];
  const valid = form.title.trim().length >= 2 && form.date !== '' && (form.audience.type === 'school' || form.audience.values.length > 0);

  const save = async () => {
    setBusy(true);
    setError(null);
    const body: EventInput = {
      ...form,
      title: form.title.trim(),
      end_date: form.end_date || null,
      starts: form.starts || null,
      ends: form.ends || null,
      place: form.place?.trim() || null,
      description: form.description?.trim() || null,
      closes_school: form.audience.type === 'school' && form.closes_school,
    };
    try {
      await (item ? events.update(item.id, body) : events.create(body));
      onSaved();
      onClose();
    } catch (e) {
      setError(errorText(t, e));
      setBusy(false);
    }
  };

  return (
    <Dialog open title={item ? t('events.editTitle') : t('events.addTitle')} onClose={onClose}>
      <form
        className="flex flex-col gap-3"
        noValidate
        onSubmit={(e) => {
          e.preventDefault();
          if (valid) void save();
        }}
      >
        <Field label={t('events.fields.title')}>{(p) => <Input {...p} value={form.title} maxLength={120} onChange={(e) => setForm({ ...form, title: e.target.value })} />}</Field>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label={t('events.fields.date')}>{(p) => <Input {...p} type="date" value={form.date} onChange={(e) => setForm({ ...form, date: e.target.value })} />}</Field>
          <Field label={t('events.fields.endDate')} hint={t('events.fields.endDateHint')}>
            {(p) => <Input {...p} type="date" min={form.date} value={form.end_date ?? ''} onChange={(e) => setForm({ ...form, end_date: e.target.value })} />}
          </Field>
          <Field label={t('events.fields.starts')}>{(p) => <Input {...p} type="time" value={form.starts ?? ''} onChange={(e) => setForm({ ...form, starts: e.target.value })} />}</Field>
          <Field label={t('events.fields.ends')}>{(p) => <Input {...p} type="time" value={form.ends ?? ''} onChange={(e) => setForm({ ...form, ends: e.target.value })} />}</Field>
        </div>
        <Field label={t('events.fields.place')}>{(p) => <Input {...p} value={form.place ?? ''} maxLength={120} onChange={(e) => setForm({ ...form, place: e.target.value })} />}</Field>
        <Field label={t('events.fields.description')}>{(p) => <Textarea {...p} rows={3} value={form.description ?? ''} maxLength={1000} onChange={(e) => setForm({ ...form, description: e.target.value })} />}</Field>
        <Field label={t('events.fields.audience')}>
          {(p) => (
            <Select {...p} value={form.audience.type} onChange={(e) => setForm({ ...form, audience: { type: e.target.value as AudienceType, values: [] } })}>
              {(['school', 'wing', 'class', 'section', 'role'] as const).map((a) => (
                <option key={a} value={a}>
                  {t(`events.audiences.${a}`)}
                </option>
              ))}
            </Select>
          )}
        </Field>
        {choices.length > 0 ? (
          <fieldset className="flex flex-wrap gap-x-4 gap-y-1">
            <legend className="mb-1 text-sm font-medium">{t('events.fields.which')}</legend>
            {choices.map((c) => (
              <label key={c.value} className="flex min-h-11 items-center gap-2 text-sm">
                <input
                  type="checkbox"
                  className="size-4"
                  checked={form.audience.values.includes(c.value)}
                  onChange={(e) => setForm({ ...form, audience: { ...form.audience, values: e.target.checked ? [...form.audience.values, c.value] : form.audience.values.filter((v) => v !== c.value) } })}
                />
                {c.label}
              </label>
            ))}
          </fieldset>
        ) : null}
        {form.audience.type === 'school' ? (
          <label className="flex min-h-11 items-start gap-2 text-sm">
            <input type="checkbox" className="mt-1 size-4" checked={form.closes_school} onChange={(e) => setForm({ ...form, closes_school: e.target.checked })} />
            <span>
              {t('events.fields.closesSchool')}
              <span className="block text-xs text-muted">{t('events.fields.closesSchoolHint')}</span>
            </span>
          </label>
        ) : null}
        {error ? <Alert tone="danger">{error}</Alert> : null}
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>
            {t('common.cancel')}
          </Button>
          <Button type="submit" disabled={!valid || busy}>
            {t('events.save')}
          </Button>
        </div>
      </form>
    </Dialog>
  );
}

function RejectDialog({ item, onClose, onReject }: { item: CalendarItem; onClose: () => void; onReject: (note: string) => Promise<void> }) {
  const { t } = useTranslation();
  const [note, setNote] = useState('');

  return (
    <Dialog open title={t('events.rejectTitle', { title: item.title })} onClose={onClose}>
      <form
        className="flex flex-col gap-3"
        onSubmit={(e) => {
          e.preventDefault();
          if (note.trim().length >= 3) void onReject(note.trim());
        }}
      >
        <Field label={t('events.rejectNote')}>{(p) => <Textarea {...p} rows={3} value={note} maxLength={300} onChange={(e) => setNote(e.target.value)} />}</Field>
        <div className="flex justify-end gap-2">
          <Button type="button" variant="outline" onClick={onClose}>
            {t('common.cancel')}
          </Button>
          <Button type="submit" variant="danger" disabled={note.trim().length < 3}>
            {t('events.reject')}
          </Button>
        </div>
      </form>
    </Dialog>
  );
}
