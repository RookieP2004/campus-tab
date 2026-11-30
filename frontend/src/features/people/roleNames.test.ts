import { beforeAll, describe, expect, it } from 'vitest';
import i18n from '@/i18n';
import { roleName, roleNames } from './roleNames';

describe('roleNames', () => {
  beforeAll(async () => {
    await i18n.changeLanguage('en');
  });

  it('puts a subject teacher\'s subjects beside the role', () => {
    expect(roleNames(i18n.t, ['subject_teacher'], ['Mathematics', 'Science'])).toEqual(['Subject Teacher (Mathematics, Science)']);
  });

  it('says "Teaches …" for someone in another role who also teaches, and nothing extra without subjects', () => {
    expect(roleNames(i18n.t, ['class_teacher'], ['English'])).toEqual(['Class Mentor', 'Teaches English']);
    expect(roleNames(i18n.t, ['clerk'])).toEqual(['Clerk']);
  });

  it(`names one role the same way, for the role switcher, "viewing as" and a correction's requester`, () => {
    expect(roleName(i18n.t, 'subject_teacher', ['Hindi'])).toBe('Subject Teacher (Hindi)');
    expect(roleName(i18n.t, 'class_teacher', ['Hindi'])).toBe('Class Mentor');
    expect(roleName(i18n.t, 'subject_teacher')).toBe('Subject Teacher');
  });
});
