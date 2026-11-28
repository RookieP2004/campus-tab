import { send } from '@/lib/requests';

/** The exam date sheet and invigilation duties. */

export interface ExamList {
  data: { id: string; name: string; from: string; to: string; classes: { class_id: string; name: string | null; published: boolean }[] }[];
  can: { manage: boolean; assign: boolean };
}

export interface SheetPaper {
  paper_id: string;
  section_id: string;
  section: string;
  room: string | null;
  slot_id: string | null;
  invigilators: { id: string; teacher_id: string; name: string }[];
}

export interface SheetRow {
  subject_id: string;
  subject: string;
  date: string | null;
  starts: string | null;
  ends: string | null;
  papers: SheetPaper[];
}

export interface DateSheet {
  exam: { id: string; name: string; from: string; to: string };
  class: { id: string; name: string | null };
  rows: SheetRow[];
  published: boolean;
  can: { manage: boolean; assign: boolean };
}

export interface Duty {
  id: string;
  exam_slot_id: string;
  date: string;
  starts: string;
  ends: string;
  room: string | null;
  section: string;
  subject: string;
  teacher_id: string;
  teacher: string;
  active: boolean;
}

export interface InvigilatorSuggestion {
  staff_id: string;
  name: string;
  in_exam: number;
  that_day: number;
}

const key = () => ({ 'Idempotency-Key': crypto.randomUUID() });

export const exams = {
  save: (examId: string, classId: string, rows: { subject_id: string; date: string; starts: string; ends: string; rooms: Record<string, string | null> }[]) =>
    send<DateSheet>('PUT', '/exams/{id}/datesheet', { path: { id: examId }, body: { class_id: classId, rows } }),
  publish: (examId: string, classId: string) => send<DateSheet>('POST', '/exams/{id}/datesheet/publish', { path: { id: examId }, body: { class_id: classId }, headers: key() }),
  assign: (slotId: string, teacherId: string) => send<Duty>('POST', '/exams/duties', { body: { exam_slot_id: slotId, teacher_id: teacherId }, headers: key() }),
  remove: (dutyId: string) => send<Duty>('POST', '/exams/duties/{id}/remove', { path: { id: dutyId }, body: {}, headers: key() }),
};
