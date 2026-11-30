import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act } from 'react';
import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/i18n';
import { usePreferences } from '@/stores/preferences';
import { renderApp } from '@/test/renderApp';
import { demoUser, fakeApi, json } from '@/test/setup';

function on(method: string, path: string, answer: (request: Request) => Response | Promise<Response>) {
  fakeApi.handlers.push((request) => {
    const url = new URL(request.url);
    return request.method === method && url.pathname === `/api/v1${path}` ? answer(request) : undefined;
  });
}

const section = (id: string, label: string, name: string) => ({ id, class_id: 'c7', name, label, wing: null, room: null, class_teacher_id: null, class_teacher_name: null });
const classes = [{ id: 'c7', year_id: 'y1', grade: '7', name: 'Class 7', order: 7, wing: null, sections: [section('s7a', '7-A', 'A'), section('s7b', '7-B', 'B')] }];
const subjects = [
  { id: 'math', code: 'MATH', name: 'Mathematics', kind: 'scholastic', elective: false },
  { id: 'sci', code: 'SCI', name: 'Science', kind: 'scholastic', elective: false },
];

describe('classes and subjects when adding staff', () => {
  beforeEach(async () => {
    act(() => usePreferences.setState({ language: 'en' }));
    await i18n.changeLanguage('en');
    on('GET', '/classes', () => json({ data: classes }));
    on('GET', '/subjects', () => json({ data: subjects }));
  });

  it('shows whom a choice replaces, from the server, and sends the allocation with the new staff member', async () => {
    const user = userEvent.setup();
    fakeApi.me = { ...demoUser, roles: ['principal'], level: 80, permissions: ['staff.view:school', 'staff.create:school', 'academic.view:school', 'academic.manage:school'] };
    on('GET', '/staff', () => json({ data: [], can: { create: true, draft: false, approve: true } }));
    on('POST', '/staff/allocation-preview', async (request) => {
      const body = (await request.json()) as { allocation: { class_mentor_section_id: string | null; teaching: { section_id: string; subject_id: string }[] } };
      return json({
        data: {
          class_mentor: body.allocation.class_mentor_section_id ? { section_id: body.allocation.class_mentor_section_id, section_label: '7-B', replaces: { id: 'st9', name: 'Ravi Kumar' } } : null,
          teaching: body.allocation.teaching.map((p) => ({ ...p, section_label: '7-A', subject_name: 'Science', replaces: p.subject_id === 'sci' ? { id: 'st8', name: 'Neha Gupta' } : null })),
          removes: { class_mentor_of: [], teaching: [] },
          problems: [],
        },
      });
    });
    on('POST', '/staff', () => json({ data: { id: 'new1', password_setup: null } }, 201));

    await renderApp('/staff');
    await user.click(await screen.findByRole('button', { name: 'Add staff' }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByRole('heading', { name: 'Classes and subjects' })).toBeInTheDocument();

    await user.type(within(dialog).getByLabelText('Full name'), 'Meera Joshi');
    await within(dialog).findByRole('option', { name: '7-B' });
    await user.selectOptions(within(dialog).getByLabelText('Class Mentor of'), 's7b');
    expect(await within(dialog).findByText('This replaces Ravi Kumar.')).toBeInTheDocument();

    await user.click(within(dialog).getByRole('button', { name: 'Add a subject' }));
    await within(dialog).findByRole('option', { name: 'Science' });
    await user.selectOptions(within(dialog).getByLabelText('Subject 1'), 'sci');
    await user.selectOptions(within(dialog).getByLabelText('Section for subject 1'), 's7a');
    expect(await within(dialog).findByText('This replaces Neha Gupta.')).toBeInTheDocument();

    await user.click(within(dialog).getByRole('button', { name: 'Add staff' }));
    await waitFor(() => expect(fakeApi.requests.some((r) => r.method === 'POST' && new URL(r.url).pathname === '/api/v1/staff')).toBe(true));
    const sent = fakeApi.requests.find((r) => r.method === 'POST' && new URL(r.url).pathname === '/api/v1/staff');
    const body = (await sent!.clone().json()) as { allocation: unknown };
    expect(body.allocation).toEqual({ class_mentor_section_id: 's7b', teaching: [{ section_id: 's7a', subject_id: 'sci' }] });
  });

  it('tells a Clerk the classes and subjects wait for the Principal', async () => {
    const user = userEvent.setup();
    fakeApi.me = { ...demoUser, roles: ['clerk'], level: 60, permissions: ['staff.view:school', 'staff.draft:school', 'academic.view:school'] };
    on('GET', '/staff', () => json({ data: [], can: { create: false, draft: true, approve: false } }));

    await renderApp('/staff');
    await user.click(await screen.findByRole('button', { name: 'Draft for the Principal' }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByText(/apply only when the Principal approves/)).toBeInTheDocument();
    expect(within(dialog).getByLabelText('Class Mentor of')).toBeInTheDocument();
  });
});
