import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act } from 'react';
import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/i18n';
import { visibleNavItems } from '@/features/shell/navItems';
import { usePreferences } from '@/stores/preferences';
import { demoUser, fakeApi, json } from '@/test/setup';
import { renderApp } from '@/test/renderApp';
import type { CoverRow, TimetableDetail } from './api';

const clerk = { ...demoUser, roles: ['clerk'], permissions: ['timetable.view:school', 'timetable.manage:school', 'timetable.arrange:school', 'timetable.reports:school'], modules: ['timetable'] };

const draft: TimetableDetail = {
  id: 'tt1',
  version: 1,
  status: 'draft',
  effective_from: '2026-12-07',
  in_force: false,
  created_by: 'Ramesh Kumar',
  published_by: null,
  published_at: null,
  periods: 0,
  section: { id: 's7b', label: '7-B', wing: 'middle' },
  revision: 1,
  slots: [],
  bells: [
    { period: 1, starts: '08:00', ends: '08:40' },
    { period: 2, starts: '08:40', ends: '09:20' },
  ],
  days: [1, 2],
  options: [{ subject_id: 'math', subject: 'Mathematics', teacher_id: 'anjali', teacher: 'Anjali Verma' }],
  can: { edit: true, publish: false },
};

const coverRow: CoverRow = {
  date: '2026-12-03',
  day: 4,
  period: 1,
  starts: '08:00',
  ends: '08:40',
  section_id: 's7b',
  section: '7-B',
  subject: 'Mathematics',
  leave_request_id: 'l1',
  teacher: 'Anjali Verma',
  arrangement: null,
};

describe('timetable', () => {
  beforeEach(async () => {
    act(() => usePreferences.setState({ language: 'en', theme: 'system' }));
    await i18n.changeLanguage('en');
  });

  it('keeps each period\'s own number when a bell is removed, so timetables keep their times', async () => {
    fakeApi.me = { ...demoUser, roles: ['principal'], permissions: ['config.view:school', 'config.edit_policies:school', 'timetable.view:school', 'timetable.manage:school'], modules: ['timetable'] };
    const bells = [
      { period: 1, starts: '08:00', ends: '08:40' },
      { period: 2, starts: '08:40', ends: '09:20' },
      { period: 3, starts: '09:20', ends: '10:00' },
      { period: 4, starts: '10:15', ends: '10:55' },
    ];
    let saved: { body: { policies: { timetable: { bells: Record<string, { period: number }[]> } } } } | null = null;
    fakeApi.handlers.push(async (req) => {
      const path = new URL(req.url).pathname;
      if (path.endsWith('/config') && req.method === 'PUT') {
        saved = (await req.clone().json()) as typeof saved;
        return json({ data: { version: 2, body: {} } });
      }
      if (path.endsWith('/config')) return json({ data: { version: 1, body: { policies: {} } } });
      if (path.endsWith('/timetable/settings')) return json({ data: { days: [1, 2, 3, 4, 5, 6], bells: { default: bells }, max_periods_per_day: 6, max_periods_per_week: 30 } });
      if (path.endsWith('/timetable/sections')) return json({ data: [] });
      return undefined;
    });
    const user = userEvent.setup();
    await renderApp('/timetable/settings');

    await user.click(await screen.findByRole('button', { name: 'Remove period 2 from Bells for every wing' }));
    expect(screen.getByText('Period 4')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Save bell schedule' }));

    await waitFor(() => expect(saved?.body.policies.timetable.bells.default?.map((b) => b.period)).toEqual([1, 3, 4]));
  });

  it('hides the menu item while the module is switched off', () => {
    const paths = (modules: string[]) => visibleNavItems({ permissions: clerk.permissions, modules }).map((i) => i.to);
    expect(paths(['timetable'])).toContain('/timetable');
    expect(paths([])).not.toContain('/timetable');
  });

  it('saves a draft with If-Match and lists the clashes the server refuses', async () => {
    fakeApi.me = clerk;
    let ifMatch: string | null = null;
    let body: { slots: { day: number; period: number; subject_id: string; teacher_id: string | null }[] } | null = null;
    fakeApi.handlers.push(async (req) => {
      const path = new URL(req.url).pathname;
      if (path.endsWith('/timetables/tt1') && req.method === 'PUT') {
        ifMatch = req.headers.get('If-Match');
        body = (await req.clone().json()) as typeof body;
        return json(
          {
            error: {
              code: 'timetable_clash',
              message: 'Anjali Verma already teaches 7-A at that time.',
              details: { clashes: [{ kind: 'teacher', day: 1, period: 1, teacher: 'Anjali Verma', room: null, other_section: '7-A', other_period: 1 }] },
            },
          },
          422,
        );
      }
      if (path.endsWith('/timetables/tt1')) return json({ data: draft });
      return undefined;
    });
    const user = userEvent.setup();
    await renderApp('/timetable/drafts/tt1');

    await user.selectOptions(await screen.findByLabelText('Monday, period 1'), 'math|anjali');
    await user.click(screen.getByRole('button', { name: 'Save draft' }));

    expect(await screen.findByText('Monday, period 1: Anjali Verma already teaches 7-A (period 1).')).toBeInTheDocument();
    expect(ifMatch).toBe('"r1"');
    expect(body!.slots).toEqual([{ day: 1, period: 1, subject_id: 'math', teacher_id: 'anjali', room: null }]);
    expect(screen.queryByRole('button', { name: 'Publish' })).not.toBeInTheDocument();
  });

  it('suggests free substitutes for a period and assigns one', async () => {
    fakeApi.me = clerk;
    let assigned: Record<string, unknown> | null = null;
    fakeApi.handlers.push(async (req) => {
      const path = new URL(req.url).pathname;
      if (path.endsWith('/timetable/cover/suggestions')) {
        return json({ data: [{ staff_id: 'pooja', name: 'Pooja Saxena', same_subject: true, this_month: 2, periods_that_day: 3, over_daily_load: false }] });
      }
      if (path.endsWith('/timetable/cover')) return json({ data: [assigned ? { ...coverRow, arrangement: { id: 'a1', substitute_id: 'pooja', substitute: 'Pooja Saxena' } } : coverRow], from: '2026-12-01', to: '2026-12-14' });
      if (path.endsWith('/arrangements') && req.method === 'POST') {
        assigned = (await req.clone().json()) as Record<string, unknown>;
        return json({ data: { id: 'a1' } }, 201);
      }
      return undefined;
    });
    const user = userEvent.setup();
    await renderApp('/timetable/cover');

    expect(await screen.findByText('Period 1 · 08:00–08:40 · 7-B · Mathematics')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: /Choose substitute/ }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByText('Teaches this subject · 2 arrangements this month · 3 periods that day')).toBeInTheDocument();
    await user.click(within(dialog).getByRole('button', { name: /Assign/ }));

    await waitFor(() => expect(assigned).toMatchObject({ leave_request_id: 'l1', date: '2026-12-03', period: 1, section_id: 's7b', substitute_id: 'pooja' }));
    expect(await screen.findByText('Pooja Saxena')).toBeInTheDocument();
  });
});
