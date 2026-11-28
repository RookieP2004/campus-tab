import { downloadFile, send } from '@/lib/requests';

/**
 * The school calendar: holidays, exam dates and events with an audience.
 * Who sees which event is decided on the server.
 */

export type AudienceType = 'school' | 'wing' | 'class' | 'section' | 'role';

export interface CalendarItem {
  kind: 'holiday' | 'exam' | 'event';
  id: string;
  title: string;
  date: string;
  end_date: string;
  starts: string | null;
  ends: string | null;
  place: string | null;
  description: string | null;
  audience: { type: AudienceType; values: string[] };
  closes_school: boolean;
  status: 'published' | 'pending' | 'rejected';
  created_by?: string | null;
  decided_by?: string | null;
  decision_note?: string | null;
  can?: { manage: boolean; approve: boolean };
}

export interface CalendarList {
  data: CalendarItem[];
  from: string;
  to: string;
  can: { manage: boolean; approve: boolean };
}

export interface AudienceOptions {
  wings: string[];
  classes: { id: string; name: string }[];
  sections: { id: string; label: string }[];
  roles: string[];
}

export interface EventInput {
  title: string;
  date: string;
  end_date?: string | null;
  starts?: string | null;
  ends?: string | null;
  place?: string | null;
  description?: string | null;
  audience: { type: AudienceType; values: string[] };
  closes_school: boolean;
}

const key = () => ({ 'Idempotency-Key': crypto.randomUUID() });

export const events = {
  create: (body: EventInput) => send<CalendarItem>('POST', '/events', { body, headers: key() }),
  update: (id: string, body: EventInput) => send<CalendarItem>('PATCH', '/events/{id}', { path: { id }, body }),
  remove: (id: string) => send('DELETE', '/events/{id}', { path: { id } }),
  approve: (id: string) => send<CalendarItem>('POST', '/events/{id}/approve', { path: { id }, body: {}, headers: key() }),
  reject: (id: string, note: string) => send<CalendarItem>('POST', '/events/{id}/reject', { path: { id }, body: { note }, headers: key() }),
  downloadRange: (from: string, to: string) => downloadFile(`/events/calendar.ics?from=${from}&to=${to}`, 'school-calendar.ics'),
  downloadOne: (id: string) => downloadFile(`/events/${id}/ics`, 'event.ics'),
};

/** The first and last day of a month ("2026-12"). */
export function monthRange(month: string): { from: string; to: string } {
  const [y, m] = month.split('-').map(Number) as [number, number];
  const last = new Date(Date.UTC(y, m, 0)).getUTCDate();
  return { from: `${month}-01`, to: `${month}-${String(last).padStart(2, '0')}` };
}

export function thisMonth(): string {
  return new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', timeZone: 'Asia/Kolkata' }).format(new Date()).slice(0, 7);
}
