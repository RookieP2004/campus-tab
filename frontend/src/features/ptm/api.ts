import { send } from '@/lib/requests';

/**
 * Parent-teacher meetings. What each person sees of a meeting (their own
 * slots, their own children's teachers) is decided on the server.
 */

export interface Meeting {
  id: string;
  title: string;
  date: string;
  starts: string;
  ends: string;
  classes: string[];
  class_ids: string[];
  role?: 'office' | 'teacher' | 'parent';
}

export interface Booking {
  id: string;
  slot_id: string;
  teacher_id: string;
  student_id: string;
  student: string;
  starts: string | null;
  ends: string | null;
  date: string | null;
  active: boolean;
  attendance: 'attended' | 'absent' | null;
  can_change?: boolean;
}

export interface MeetingDetail extends Meeting {
  role: 'office' | 'teacher' | 'parent';
  cutoff_hours: number;
  can: { manage: boolean; summary: boolean };
  mine?: { id: string; starts: string; ends: string; booking: { id: string; student: string; section: string; parent: string; attendance: Booking['attendance'] } | null }[];
  children?: {
    student_id: string;
    name: string;
    section: string;
    teachers: { teacher_id: string; name: string; subjects: string[]; slots: { id: string; starts: string; ends: string; free: boolean; mine: boolean }[]; booking: Booking | null }[];
  }[];
}

export interface Summary {
  meeting: Meeting;
  teachers: { teacher: string; slots: number; booked: number; attended: number; absent: number }[];
  classes: { section: string; children: number; booked: number; attended: number }[];
}

const key = () => ({ 'Idempotency-Key': crypto.randomUUID() });

export const ptm = {
  create: (body: { title: string; date: string; starts: string; ends: string; class_ids: string[] }) => send<Meeting>('POST', '/ptm/meetings', { body, headers: key() }),
  remove: (id: string) => send('DELETE', '/ptm/meetings/{id}', { path: { id } }),
  publishSlots: (id: string, body: { starts: string; ends: string; minutes: number }) => send('POST', '/ptm/meetings/{id}/slots', { path: { id }, body, headers: key() }),
  removeSlot: (id: string) => send('DELETE', '/ptm/slots/{id}', { path: { id } }),
  book: (slotId: string, studentId: string) => send<Booking>('POST', '/ptm/bookings', { body: { slot_id: slotId, student_id: studentId }, headers: key() }),
  move: (id: string, slotId: string) => send<Booking>('POST', '/ptm/bookings/{id}/move', { path: { id }, body: { slot_id: slotId }, headers: key() }),
  cancel: (id: string) => send<Booking>('POST', '/ptm/bookings/{id}/cancel', { path: { id }, body: {}, headers: key() }),
  attendance: (id: string, attended: boolean) => send<Booking>('POST', '/ptm/bookings/{id}/attendance', { path: { id }, body: { attended } }),
};
