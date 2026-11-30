import type { Allocation } from './api';

export const emptyAllocation = (): Allocation => ({ class_mentor_section_id: null, teaching: [] });

/** Only the finished choices: rows with both a section and a subject, each pair once. */
export function completeAllocation(value: Allocation): Allocation {
  const seen = new Set<string>();
  const teaching = value.teaching.filter((p) => {
    const key = `${p.section_id}:${p.subject_id}`;
    if (!p.section_id || !p.subject_id || seen.has(key)) return false;
    seen.add(key);
    return true;
  });
  return { class_mentor_section_id: value.class_mentor_section_id || null, teaching };
}

export function isEmptyAllocation(value: Allocation): boolean {
  const done = completeAllocation(value);
  return done.class_mentor_section_id === null && done.teaching.length === 0;
}
