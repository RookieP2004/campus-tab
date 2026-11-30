import type { TFunction } from 'i18next';

/**
 * A staff member's roles as words, with what a subject teacher teaches:
 * "Subject Teacher (Mathematics, Science)". Someone in another role who also
 * teaches (a Class Mentor with a subject) gets "Teaches English" after their
 * roles instead, so "Class Mentor (English)" is never read as "mentor of English".
 */
/** One role as words: "Subject Teacher (Mathematics, Science)" for a subject teacher who teaches, otherwise the role's name. */
export function roleName(t: TFunction, role: string, subjects: string[] = [], fallback?: string): string {
  const name = t(`roles.${role}`, { defaultValue: fallback ?? role });
  return role === 'subject_teacher' && subjects.length > 0 ? `${name} (${subjects.join(', ')})` : name;
}

export function roleNames(t: TFunction, roles: string[], subjects: string[] = []): string[] {
  const list = subjects.join(', ');
  const names = roles.map((r) => roleName(t, r, subjects));

  return list !== '' && !roles.includes('subject_teacher') ? [...names, t('staff.teachesList', { list })] : names;
}
