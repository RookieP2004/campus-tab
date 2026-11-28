import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act } from 'react';
import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/i18n';
import { usePreferences } from '@/stores/preferences';
import { demoUser, fakeApi, json } from '@/test/setup';
import { renderApp } from '@/test/renderApp';
import type { DateSheet } from './api';

const sheet: DateSheet = {
  exam: { id: 'x1', name: 'Half-yearly exam', from: '2026-12-14', to: '2026-12-19' },
  class: { id: 'c7', name: 'Class 7' },
  rows: [
    {
      subject_id: 'math',
      subject: 'Mathematics',
      date: '2026-12-14',
      starts: '09:00',
      ends: '12:00',
      papers: [{ paper_id: 'p1', section_id: 's7b', section: '7-B', room: 'Room 7B', slot_id: 'slot1', invigilators: [] }],
    },
  ],
  published: true,
  can: { manage: true, assign: true },
};

describe('exam date sheet', () => {
  beforeEach(async () => {
    act(() => usePreferences.setState({ language: 'en', theme: 'system' }));
    await i18n.changeLanguage('en');
  });

  it('shows the server\'s refusal when an invigilator is on leave', async () => {
    fakeApi.me = { ...demoUser, roles: ['clerk'], permissions: ['datesheet.manage:school', 'invigilation.assign:school'], modules: ['exam_schedule'] };
    fakeApi.handlers.push((req) => {
      const path = new URL(req.url).pathname;
      if (path.endsWith('/exams/slots/slot1/suggestions')) return json({ data: [{ staff_id: 'anjali', name: 'Anjali Verma', in_exam: 0, that_day: 0 }] });
      if (path.endsWith('/exams/duties') && req.method === 'POST') return json({ error: { code: 'invigilation_on_leave', message: 'Anjali Verma is on leave that day and cannot invigilate.', details: {} } }, 422);
      if (path.endsWith('/exams/x1/duties')) return json({ data: { counts: [], max_per_day: 2 } });
      if (path.endsWith('/exams/x1/datesheet')) return json({ data: sheet });
      return undefined;
    });
    const user = userEvent.setup();
    await renderApp('/exams/x1?class=c7');

    expect(await screen.findByText('Room Room 7B')).toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Invigilator: 7-B, Mathematics' }));
    const dialog = await screen.findByRole('dialog');
    await user.click(await within(dialog).findByRole('button', { name: 'Assign: Anjali Verma' }));
    await waitFor(() => expect(screen.getByText('That teacher is on leave that day and cannot invigilate.')).toBeInTheDocument());
  });
});
