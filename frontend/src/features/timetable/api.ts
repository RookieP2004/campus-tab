import { send } from '@/lib/requests';

/**
 * Timetable and substitution. The server decides what each person sees (a
 * section's week only for its own people and the office) and what they
 * may do (`can`); the screens show exactly that.
 */

export interface Bell {
  period: number;
  starts: string;
  ends: string;
}

export interface TimetableSettings {
  days: number[];
  bells: Record<string, Bell[]>;
  max_periods_per_day: number;
  max_periods_per_week: number;
}

export interface VersionRef {
  id: string;
  version: number;
  effective_from: string | null;
}

export interface SectionRow {
  id: string;
  label: string;
  wing: string | null;
  in_force: VersionRef | null;
  upcoming: VersionRef[];
  draft: VersionRef | null;
  can: { manage: boolean; publish: boolean };
}

export interface Slot {
  day: number;
  period: number;
  subject_id: string;
  subject_name?: string;
  teacher_id: string | null;
  teacher_name?: string | null;
  room: string | null;
}

export interface TimetableVersion {
  id: string;
  version: number;
  status: 'draft' | 'published';
  effective_from: string | null;
  in_force: boolean;
  created_by: string | null;
  published_by: string | null;
  published_at: string | null;
  periods: number;
}

export interface TimetableDetail extends TimetableVersion {
  section: { id: string; label: string; wing: string | null };
  revision: number;
  slots: Slot[];
  bells: Bell[];
  days: number[];
  options: { subject_id: string; subject: string; teacher_id: string; teacher: string }[];
  can: { edit: boolean; publish: boolean };
}

export interface SectionWeek {
  section: { id: string; label: string };
  week_start: string;
  published: boolean;
  days: {
    date: string;
    day: number;
    holiday: string | null;
    version: number | null;
    periods: { period: number; starts: string; ends: string; subject: string | null; teacher: string | null; room: string | null; substitute: string | null }[];
  }[];
}

export interface TeacherPeriod {
  kind: 'lesson' | 'arrangement';
  period: number;
  starts: string;
  ends: string;
  section_id: string;
  section: string;
  subject: string;
  room: string | null;
  absent_teacher?: string;
}

export interface TeacherWeek {
  teacher: { id: string; name: string };
  week_start: string;
  days: { date: string; day: number; holiday: string | null; on_leave: boolean; periods: TeacherPeriod[] }[];
}

export interface CoverRow {
  date: string;
  day: number;
  period: number;
  starts: string;
  ends: string;
  section_id: string;
  section: string;
  subject: string;
  leave_request_id: string;
  teacher: string;
  arrangement: { id: string; substitute_id: string; substitute: string } | null;
}

export interface Suggestion {
  staff_id: string;
  name: string;
  same_subject: boolean;
  this_month: number;
  periods_that_day: number;
  over_daily_load: boolean;
}

export interface ArrangementReport {
  month: string;
  rows: { staff_id: string; name: string; taken: number; covered_for: number }[];
  detail: { id: string; date: string; period: number; starts: string; ends: string; section: string; subject: string; substitute: string; absent_teacher: string; role: 'took' | 'covered' }[] | null;
}

/** A clash the server refused, from error.details.clashes. */
export interface Clash {
  kind: 'teacher' | 'room';
  day: number;
  period: number;
  teacher: string | null;
  room: string | null;
  other_section: string;
  other_period: number;
}

function key(): Record<string, string> {
  return { 'Idempotency-Key': crypto.randomUUID() };
}

export const timetable = {
  createDraft: (sectionId: string, effectiveFrom?: string) => send<TimetableDetail>('POST', '/timetables', { body: { section_id: sectionId, ...(effectiveFrom ? { effective_from: effectiveFrom } : {}) }, headers: key() }),
  saveDraft: (id: string, revision: number, slots: Slot[], effectiveFrom: string | null) =>
    send<TimetableDetail>('PUT', '/timetables/{id}', {
      path: { id },
      body: { slots: slots.map((s) => ({ day: s.day, period: s.period, subject_id: s.subject_id, teacher_id: s.teacher_id, room: s.room })), ...(effectiveFrom ? { effective_from: effectiveFrom } : {}) },
      headers: { 'If-Match': `"r${revision}"` },
    }),
  publish: (id: string, effectiveFrom: string) => send<TimetableDetail>('POST', '/timetables/{id}/publish', { path: { id }, body: { effective_from: effectiveFrom }, headers: key() }),
  removeDraft: (id: string) => send('DELETE', '/timetables/{id}', { path: { id } }),
  arrange: (row: CoverRow, substituteId: string) =>
    send('POST', '/arrangements', { body: { leave_request_id: row.leave_request_id, date: row.date, period: row.period, section_id: row.section_id, substitute_id: substituteId }, headers: key() }),
  removeArrangement: (id: string, reason: string) => send('POST', '/arrangements/{id}/remove', { path: { id }, body: { reason }, headers: key() }),
};

/** Today in India, as Y-m-d. */
export function todayInIndia(): string {
  return new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', timeZone: 'Asia/Kolkata' }).format(new Date());
}

export function addDays(date: string, days: number): string {
  const d = new Date(`${date}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}
