import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act } from 'react';
import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/i18n';
import { usePreferences } from '@/stores/preferences';
import { renderApp } from '@/test/renderApp';
import { demoUser, fakeApi, json } from '@/test/setup';

/** Answers one method and API path (after /api/v1). */
function on(method: string, path: string, answer: (request: Request) => Response | Promise<Response>) {
  fakeApi.handlers.push((request) => {
    const url = new URL(request.url);
    return request.method === method && url.pathname === `/api/v1${path}` ? answer(request) : undefined;
  });
}

const classes = [
  {
    id: 'c11',
    year_id: 'y1',
    grade: '11',
    name: 'Class 11',
    order: 11,
    wing: 'senior',
    sections: [{ id: 's11a', class_id: 'c11', name: 'A', label: '11-A', wing: 'senior', room: null, class_teacher_id: 'm1', class_teacher_name: 'Meera Iyer' }],
  },
];

const subjects = [
  { id: 'fren', code: 'FREN', name: 'French' },
  { id: 'sans', code: 'SANS', name: 'Sanskrit' },
];

const grid = {
  section: { id: 's11a', label: '11-A' },
  subjects,
  students: [
    { id: 'st1', name: 'Aarav Mehta', roll_no: 1, admission_no: 'A-1', electives: ['sans'] },
    { id: 'st2', name: 'Riya Sen', roll_no: 2, admission_no: 'A-2', electives: [] },
  ],
};

const mentor = {
  ...demoUser,
  roles: ['class_teacher'],
  level: 50,
  permissions: ['students.view:class', 'students.edit:class', 'students.login_codes:class'],
  scope: { ...demoUser.scope, class_sections: ['s11a'] },
};

describe('electives', () => {
  beforeEach(async () => {
    act(() => usePreferences.setState({ language: 'en' }));
    await i18n.changeLanguage('en');
    on('GET', '/classes', () => json({ data: classes }));
  });

  it('lets the Class Mentor tick who takes each elective and sends only the students that changed', async () => {
    const user = userEvent.setup();
    fakeApi.me = mentor;
    let sent: unknown = null;
    on('GET', '/sections/s11a/electives', () => json({ data: grid }));
    on('PUT', '/sections/s11a/electives', async (request) => {
      sent = await request.json();
      return json({ data: { ...grid, students: [grid.students[0], { ...grid.students[1], electives: ['fren'] }] }, meta: { changed: 1 } });
    });

    await renderApp('/sections/s11a/electives');
    expect(await screen.findByRole('heading', { name: 'Electives: 11-A' })).toBeInTheDocument();
    const table = screen.getByRole('table');
    expect(within(table).getByRole('columnheader', { name: 'French' })).toBeInTheDocument();
    expect(within(table).getByRole('checkbox', { name: 'Aarav Mehta takes Sanskrit' })).toBeChecked();

    const save = screen.getByRole('button', { name: 'Save' });
    expect(save).toBeDisabled();
    await user.click(within(table).getByRole('checkbox', { name: 'Riya Sen takes French' }));
    await user.click(save);

    expect(await screen.findByText('Electives saved.')).toBeInTheDocument();
    expect(sent).toEqual({ choices: { st2: ['fren'] } });
    expect(within(screen.getByRole('table')).getByRole('checkbox', { name: 'Riya Sen takes French' })).toBeChecked();
  });

  it('says what to do when the section has no electives', async () => {
    fakeApi.me = mentor;
    on('GET', '/sections/s11a/electives', () => json({ data: { ...grid, subjects: [] } }));

    await renderApp('/sections/s11a/electives');
    expect(await screen.findByText(/No elective subjects are taught in this section/)).toBeInTheDocument();
  });

  it('links to the electives screen from the mentor\'s own section, not from another', async () => {
    fakeApi.me = mentor;
    on('GET', '/students', () => json({ data: [], columns: [], meta: { total: 0, page: 1, per_page: 50 } }));

    const first = await renderApp('/students?section=s11a');
    expect(await screen.findByRole('link', { name: 'Electives for this section' })).toHaveAttribute('href', '/sections/s11a/electives');
    first.unmount();

    fakeApi.me = { ...mentor, permissions: ['students.view:subject'], scope: { ...demoUser.scope, subject_sections: ['s11a:sans'] } };
    await renderApp('/students?section=s11a');
    await screen.findByText('No students to show here yet.');
    expect(screen.queryByRole('link', { name: 'Electives for this section' })).not.toBeInTheDocument();
  });

  it('shows a student\'s electives on the profile and lets the mentor change them; a teacher only reads them', async () => {
    const user = userEvent.setup();
    fakeApi.me = mentor;
    const profile = {
      id: 'st2',
      admission_no: 'A-2',
      name: 'Riya Sen',
      dob: '2010-01-02',
      gender: 'female',
      status: 'active',
      section_id: 's11a',
      section_label: '11-A',
      roll_no: 2,
      custom: {},
      ids: null,
      login_name: null,
      guardians: [],
      consents: {},
      columns: [],
      can: { edit: true, manage_guardians: false, delete: false },
      electives: { offered: subjects, chosen: [], can_set: true },
    };
    let sent: unknown = null;
    on('GET', '/students/st2', () => json({ data: profile }));
    on('PUT', '/students/st2/electives', async (request) => {
      sent = await request.json();
      return json({ data: { offered: subjects, chosen: ['fren'], can_set: true } });
    });

    const first = await renderApp('/students/st2');
    expect(await screen.findByRole('heading', { name: 'Electives' })).toBeInTheDocument();
    await user.click(screen.getByRole('checkbox', { name: 'French' }));
    const card = screen.getByRole('heading', { name: 'Electives' }).parentElement as HTMLElement;
    await user.click(within(card).getByRole('button', { name: 'Save' }));
    expect(sent).toEqual({ subject_ids: ['fren'] });
    first.unmount();

    fakeApi.me = { ...mentor, permissions: ['students.view:subject'] };
    fakeApi.handlers = [];
    on('GET', '/classes', () => json({ data: classes }));
    on('GET', '/students/st2', () => json({ data: { ...profile, can: { edit: false, manage_guardians: false, delete: false }, electives: { offered: subjects, chosen: ['fren'], can_set: false } } }));
    await renderApp('/students/st2');
    expect(await screen.findByText('French')).toBeInTheDocument();
    expect(screen.queryByRole('checkbox', { name: 'French' })).not.toBeInTheDocument();
  });
});
