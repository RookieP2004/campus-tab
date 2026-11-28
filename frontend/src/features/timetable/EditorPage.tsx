import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Save, Send, Trash2 } from 'lucide-react';
import { useId, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, useNavigate, useParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Alert, Card, Field, Input, Select, Spinner } from '@/components/ui/form';
import { errorText } from '@/features/auth/errors';
import { ApiError, apiGet } from '@/lib/api';
import { type Clash, type Slot, timetable, type TimetableDetail, todayInIndia } from './api';
import { weekdayName } from './dates';
import { DayCard } from './shared';

type Cell = { option: string; room: string };

const cellKey = (day: number, period: number) => `${day}:${period}`;
const optionKey = (subjectId: string, teacherId: string | null) => `${subjectId}|${teacherId ?? ''}`;

/**
 * The draft editor: one card per school day, one row per bell period,
 * each with a subject-and-teacher choice (from the section's teaching
 * assignments) and an optional room. Saving sends If-Match with the
 * draft's revision; the server refuses clashes and overloads and the
 * screen lists them. The Principal (or the wing's Vice Principal)
 * publishes with the date it starts.
 */
export function TimetableEditorPage() {
  const { t } = useTranslation();
  const { id = '' } = useParams();
  const detail = useQuery({ queryKey: ['timetable', 'draft', id], queryFn: apiGet<TimetableDetail>(`/timetables/${id}`), retry: false });

  return (
    <div className="mx-auto flex max-w-5xl flex-col gap-4">
      <Link to="/timetable" className="text-sm text-primary underline-offset-4 hover:underline">
        {t('timetable.back')}
      </Link>
      {detail.isPending ? <Spinner label={t('common.loading')} /> : null}
      {detail.error ? <Alert tone="danger">{errorText(t, detail.error)}</Alert> : null}
      {detail.data ? <Editor key={`${detail.data.id}-${detail.data.revision}`} detail={detail.data} /> : null}
    </div>
  );
}

function Editor({ detail }: { detail: TimetableDetail }) {
  const { t, i18n } = useTranslation();
  const navigate = useNavigate();
  const queryClient = useQueryClient();
  const dateId = useId();
  const [cells, setCells] = useState<Record<string, Cell>>(() => {
    const out: Record<string, Cell> = {};
    for (const s of detail.slots) out[cellKey(s.day, s.period)] = { option: optionKey(s.subject_id, s.teacher_id), room: s.room ?? '' };
    return out;
  });
  const [revision, setRevision] = useState(detail.revision);
  const [effective, setEffective] = useState(detail.effective_from ?? todayInIndia());
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [clashes, setClashes] = useState<Clash[]>([]);
  const [saved, setSaved] = useState(false);
  const editable = detail.can.edit;

  const options = useMemo(
    () => [
      ...detail.options.map((o) => ({ key: optionKey(o.subject_id, o.teacher_id), label: `${o.subject} · ${o.teacher}` })),
      // A subject with no teacher (a free or library period) keeps its subject.
      ...[...new Map(detail.options.map((o) => [o.subject_id, o.subject])).entries()].map(([sid, name]) => ({ key: optionKey(sid, null), label: t('timetable.editor.noTeacher', { subject: name }) })),
    ],
    [detail.options, t],
  );

  const slots = (): Slot[] =>
    Object.entries(cells)
      .filter(([, c]) => c.option !== '')
      .map(([k, c]) => {
        const [day, period] = k.split(':').map(Number) as [number, number];
        const [subjectId, teacherId] = c.option.split('|') as [string, string];
        return { day, period, subject_id: subjectId, teacher_id: teacherId === '' ? null : teacherId, room: c.room.trim() === '' ? null : c.room.trim() };
      });

  const handle = (e: unknown) => {
    if (e instanceof ApiError && e.code === 'timetable_clash' && Array.isArray(e.details.clashes)) {
      setClashes(e.details.clashes as Clash[]);
      setError(t('timetable.editor.clashes'));
    } else if (e instanceof ApiError && e.code === 'teacher_overloaded') {
      const d = e.details as { teacher?: string; count?: number; limit?: number; per?: string };
      setClashes([]);
      setError(t(d.per === 'week' ? 'timetable.editor.overloadedWeek' : 'timetable.editor.overloadedDay', { name: d.teacher, count: d.count, limit: d.limit }));
    } else {
      setClashes([]);
      setError(errorText(t, e));
    }
  };

  const save = async (): Promise<number | null> => {
    setBusy(true);
    setError(null);
    setClashes([]);
    try {
      const next = await timetable.saveDraft(detail.id, revision, slots(), effective || null);
      setRevision(next.revision);
      setSaved(true);
      void queryClient.invalidateQueries({ queryKey: ['timetable', 'sections'] });
      return next.revision;
    } catch (e) {
      handle(e);
      return null;
    } finally {
      setBusy(false);
    }
  };

  const publish = async () => {
    if (editable && (await save()) === null) return;
    setBusy(true);
    try {
      await timetable.publish(detail.id, effective);
      void queryClient.invalidateQueries({ queryKey: ['timetable'] });
      void navigate(`/timetable/sections/${detail.section.id}?date=${effective}`);
    } catch (e) {
      handle(e);
    } finally {
      setBusy(false);
    }
  };

  const remove = async () => {
    setBusy(true);
    try {
      await timetable.removeDraft(detail.id);
      void queryClient.invalidateQueries({ queryKey: ['timetable'] });
      void navigate('/timetable');
    } catch (e) {
      handle(e);
      setBusy(false);
    }
  };

  const set = (k: string, patch: Partial<Cell>) => {
    setSaved(false);
    setCells((all) => ({ ...all, [k]: { option: all[k]?.option ?? '', room: all[k]?.room ?? '', ...patch } }));
  };

  return (
    <>
      <div>
        <h1 className="text-2xl font-semibold tracking-tight">{t('timetable.editor.title', { section: detail.section.label, version: detail.version })}</h1>
        <p className="mt-1 text-sm text-muted">{detail.status === 'draft' ? t('timetable.editor.intro') : t('timetable.editor.published')}</p>
      </div>
      {detail.options.length === 0 ? <Alert tone="warning">{t('timetable.editor.noAssignments')}</Alert> : null}

      <Card className="flex flex-wrap items-end gap-3">
        <div className="flex flex-col gap-1">
          <label htmlFor={dateId} className="text-sm font-medium">
            {t('timetable.editor.effectiveFrom')}
          </label>
          <input
            id={dateId}
            type="date"
            min={todayInIndia()}
            value={effective}
            disabled={!editable && !detail.can.publish}
            onChange={(e) => {
              setSaved(false);
              setEffective(e.target.value);
            }}
            className="h-11 rounded-input border border-border bg-surface px-3 text-sm text-fg focus-visible:outline-2 focus-visible:outline-ring disabled:opacity-60"
          />
        </div>
        <div className="flex flex-wrap gap-2">
          {editable ? (
            <Button variant="outline" disabled={busy} onClick={() => void save()}>
              <Save aria-hidden="true" />
              {t('timetable.editor.save')}
            </Button>
          ) : null}
          {detail.can.publish ? (
            <Button disabled={busy || !effective} onClick={() => void publish()}>
              <Send aria-hidden="true" />
              {t('timetable.editor.publish')}
            </Button>
          ) : null}
          {editable ? (
            <Button variant="ghost" className="text-danger" disabled={busy} onClick={() => void remove()}>
              <Trash2 aria-hidden="true" />
              {t('timetable.editor.delete')}
            </Button>
          ) : null}
        </div>
        {editable && !detail.can.publish ? <p className="w-full text-xs text-muted">{t('timetable.editor.publishHint')}</p> : null}
      </Card>

      {saved ? <Alert tone="success">{t('timetable.editor.saved')}</Alert> : null}
      {error ? (
        <Alert tone="danger">
          <p>{error}</p>
          {clashes.length > 0 ? (
            <ul className="mt-1 list-disc ps-5">
              {clashes.map((c, i) => (
                <li key={i}>
                  {c.kind === 'teacher'
                    ? t('timetable.editor.clashTeacher', { day: weekdayName(c.day, i18n.language), period: c.period, name: c.teacher, section: c.other_section, other: c.other_period })
                    : t('timetable.editor.clashRoom', { day: weekdayName(c.day, i18n.language), period: c.period, room: c.room, section: c.other_section, other: c.other_period })}
                </li>
              ))}
            </ul>
          ) : null}
        </Alert>
      ) : null}

      <div className="grid gap-3 lg:grid-cols-2">
        {detail.days.map((day) => (
          <DayCard key={day} title={weekdayName(day, i18n.language)}>
            <ol className="flex flex-col gap-3">
              {detail.bells.map((bell) => {
                const k = cellKey(day, bell.period);
                const cell = cells[k] ?? { option: '', room: '' };
                const where = t('timetable.editor.cellLabel', { day: weekdayName(day, i18n.language), n: bell.period });
                return (
                  <li key={bell.period} className="grid grid-cols-[4.5rem_1fr] items-start gap-2 sm:grid-cols-[4.5rem_1fr_7rem]">
                    <div className="pt-2 text-xs text-muted">
                      <p className="font-medium text-fg">{t('timetable.periodN', { n: bell.period })}</p>
                      <p>
                        {bell.starts}–{bell.ends}
                      </p>
                    </div>
                    <Field label={<span className="sr-only">{where}</span>}>
                      {(p) => (
                        <Select {...p} value={cell.option} disabled={!editable} onChange={(e) => set(k, { option: e.target.value })}>
                          <option value="">{t('timetable.editor.empty')}</option>
                          {options.map((o) => (
                            <option key={o.key} value={o.key}>
                              {o.label}
                            </option>
                          ))}
                        </Select>
                      )}
                    </Field>
                    <Field label={<span className="sr-only">{t('timetable.editor.roomLabel', { where })}</span>} className="col-start-2 sm:col-start-3">
                      {(p) => <Input {...p} value={cell.room} maxLength={30} placeholder={t('timetable.editor.roomPlaceholder')} disabled={!editable || cell.option === ''} onChange={(e) => set(k, { room: e.target.value })} />}
                    </Field>
                  </li>
                );
              })}
            </ol>
          </DayCard>
        ))}
      </div>
    </>
  );
}
