import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act } from 'react';
import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/i18n';
import { usePreferences } from '@/stores/preferences';
import { demoUser, fakeApi, json } from '@/test/setup';
import { renderApp } from '@/test/renderApp';
import type { MeetingDetail } from './api';

const base = { id: 'm1', title: 'Term 1 parent-teacher meeting', date: '2026-12-05', starts: '09:00', ends: '12:00', classes: ['Class 7'], class_ids: ['c7'], cutoff_hours: 24, can: { manage: false, summary: false } };

describe('parent-teacher meetings', () => {
  beforeEach(async () => {
    act(() => usePreferences.setState({ language: 'en', theme: 'system' }));
    await i18n.changeLanguage('en');
  });

  it('lets a parent book a free slot with their child\'s teacher, showing taken slots as unavailable', async () => {
    fakeApi.me = { ...demoUser, roles: ['parent'], permissions: ['ptm.book:child'], modules: ['ptm'] };
    let booked: Record<string, unknown> | null = null;
    const detail = (): MeetingDetail => ({
      ...base,
      role: 'parent',
      children: [
        {
          student_id: 'aarav',
          name: 'Aarav Patel',
          section: '7-B',
          teachers: [
            {
              teacher_id: 'anjali',
              name: 'Anjali Verma',
              subjects: ['class_teacher', 'Mathematics'],
              slots: [
                { id: 's1', starts: '09:00', ends: '09:10', free: false, mine: false },
                { id: 's2', starts: '09:10', ends: '09:20', free: !booked, mine: Boolean(booked) },
              ],
              booking: booked ? { id: 'b1', slot_id: 's2', teacher_id: 'anjali', student_id: 'aarav', student: 'Aarav Patel', starts: '09:10', ends: '09:20', date: '2026-12-05', active: true, attendance: null, can_change: true } : null,
            },
          ],
        },
      ],
    });
    fakeApi.handlers.push(async (req) => {
      const path = new URL(req.url).pathname;
      if (path.endsWith('/ptm/bookings') && req.method === 'POST') {
        booked = (await req.clone().json()) as Record<string, unknown>;
        return json({ data: { id: 'b1' } }, 201);
      }
      if (path.endsWith('/ptm/meetings/m1')) return json({ data: detail() });
      return undefined;
    });
    const user = userEvent.setup();
    await renderApp('/ptm/m1');

    expect(await screen.findByText('Anjali Verma')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /09:00–09:10/ })).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: '09:10–09:20: book' }));

    await waitFor(() => expect(booked).toEqual({ slot_id: 's2', student_id: 'aarav' }));
    expect(await screen.findByText('Your time: 09:10–09:20')).toBeInTheDocument();
  });

  it('shows the teacher who booked each of their slots', async () => {
    fakeApi.me = { ...demoUser, roles: ['class_teacher'], permissions: ['ptm.slots:own'], modules: ['ptm'] };
    fakeApi.handlers.push((req) => {
      if (new URL(req.url).pathname.endsWith('/ptm/meetings/m1')) {
        return json({ data: { ...base, role: 'teacher', mine: [{ id: 's1', starts: '09:00', ends: '09:10', booking: { id: 'b1', student: 'Aarav Patel', section: '7-B', parent: 'Suresh Patel', attendance: null } }, { id: 's2', starts: '09:10', ends: '09:20', booking: null }] } });
      }
      return undefined;
    });
    await renderApp('/ptm/m1');

    expect(await screen.findByText('Booked by Suresh Patel')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Came: Aarav Patel' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Remove: 09:10–09:20' })).toBeInTheDocument();
  });
});
