import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act } from 'react';
import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/i18n';
import { usePreferences } from '@/stores/preferences';
import { renderApp } from '@/test/renderApp';
import { demoUser, fakeApi, json } from '@/test/setup';

/*
| The Staff Affairs duty (academic.allocate): it can be given when adding
| staff, its holder changes a teacher's classes and subjects from the
| profile and School setup, and the server's refusal of their own shows.
*/

function on(method: string, path: string, answer: (request: Request) => Response | Promise<Response>) {
  fakeApi.handlers.push((request) => {
    const url = new URL(request.url);
    return request.method === method && url.pathname === `/api/v1${path}` ? answer(request) : undefined;
  });
}

const section = (id: string, label: string, name: string) => ({ id, class_id: 'c7', name, label, wing: null, room: null, class_teacher_id: null, class_teacher_name: null });
const classes = [{ id: 'c7', year_id: 'y1', grade: '7', name: 'Class 7', order: 7, wing: null, sections: [section('s7a', '7-A', 'A'), section('s7b', '7-B', 'B')] }];
const subjects = [{ id: 'math', code: 'MATH', name: 'Mathematics', kind: 'scholastic', elective: false }];
const holder = { ...demoUser, roles: ['clerk', 'staff_affairs'], level: 60, permissions: ['staff.view:school', 'academic.view:school', 'academic.allocate:school'] };
const row = (id: string, name: string) => ({
  id, employee_code: 'EMP-1', name, designation: null, type: 'teaching', email: null, phone: null, status: 'active', joined_on: null, wings: [],
  roles: ['clerk', 'staff_affairs'], account: null, requested_roles: [], drafted_by: null, proposed_allocation: null,
});
const selfRefusal = { error: { code: 'allocation_self', message: 'You cannot change your own classes and subjects.', details: {} } };

describe('Staff Affairs', () => {
  beforeEach(async () => {
    act(() => usePreferences.setState({ language: 'en' }));
    await i18n.changeLanguage('en');
    on('GET', '/classes', () => json({ data: classes }));
    on('GET', '/subjects', () => json({ data: subjects }));
    on('GET', '/teaching-assignments', () => json({ data: [] }));
    on('POST', '/staff/allocation-preview', () => json({ data: { class_mentor: null, teaching: [], removes: { class_mentor_of: [], teaching: [] }, problems: [] } }));
  });

  it('can be given when the Principal adds staff', async () => {
    const user = userEvent.setup();
    fakeApi.me = { ...demoUser, roles: ['principal'], level: 80, permissions: ['staff.view:school', 'staff.create:school', 'academic.view:school', 'academic.manage:school'] };
    on('GET', '/staff', () => json({ data: [], can: { create: true, draft: false, approve: true } }));

    await renderApp('/staff');
    await user.click(await screen.findByRole('button', { name: 'Add staff' }));
    expect(within(await screen.findByRole('dialog')).getByLabelText('Staff Affairs')).toBeInTheDocument();
  });

  it('shows the holder the classes and subjects on a profile, and the server refusal of their own', async () => {
    const user = userEvent.setup();
    fakeApi.me = holder;
    on('GET', '/staff/me1', () => json({ data: { ...row('me1', 'Sunil Clerk'), class_teacher_of: [], teaches: [], allocation: { class_mentor_section_id: null, teaching: [] }, custom: null } }));
    on('PUT', '/staff/me1/allocation', () => json(selfRefusal, 403));

    await renderApp('/staff/me1');
    expect(await screen.findByRole('heading', { name: 'Classes and subjects' })).toBeInTheDocument();
    await screen.findByRole('option', { name: '7-A' });
    await user.selectOptions(screen.getByLabelText('Class Mentor of'), 's7a');
    await user.click(screen.getByRole('button', { name: 'Save classes and subjects' }));

    expect(await screen.findByText('You cannot change your own classes and subjects. Ask the Principal.')).toBeInTheDocument();
  });

  it('opens School setup on teachers\' classes and subjects only, and shows the refusal', async () => {
    const user = userEvent.setup();
    fakeApi.me = holder;
    on('GET', '/staff', () => json({ data: [row('me1', 'Sunil Clerk')], can: { create: false, draft: false, approve: false } }));
    on('PATCH', '/sections/s7a', () => json(selfRefusal, 403));

    await renderApp('/setup');
    expect(await screen.findByText(/With Staff Affairs you can change teachers/)).toBeInTheDocument();
    expect(screen.queryByRole('navigation', { name: 'Setup steps' })).not.toBeInTheDocument();

    const mentor = await screen.findByLabelText('Class Mentor of 7-A');
    await within(mentor).findByRole('option', { name: 'Sunil Clerk' });
    await user.selectOptions(mentor, 'me1');

    await waitFor(() => expect(fakeApi.requests.some((r) => r.method === 'PATCH' && new URL(r.url).pathname === '/api/v1/sections/s7a')).toBe(true));
    expect(await screen.findByText('You cannot change your own classes and subjects. Ask the Principal.')).toBeInTheDocument();
  });
});
