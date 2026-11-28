import { screen, waitFor, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { act } from 'react';
import { beforeEach, describe, expect, it } from 'vitest';
import i18n from '@/i18n';
import { usePreferences } from '@/stores/preferences';
import { demoUser, fakeApi, json } from '@/test/setup';
import { renderApp } from '@/test/renderApp';
import type { CalendarItem } from './api';

const fair: CalendarItem = {
  kind: 'event',
  id: 'e1',
  title: 'Class 7 science fair',
  date: '2026-12-10',
  end_date: '2026-12-10',
  starts: '10:00',
  ends: '13:00',
  place: 'Main hall',
  description: null,
  audience: { type: 'class', values: ['c7'] },
  closes_school: false,
  status: 'published',
};

describe('school calendar', () => {
  beforeEach(async () => {
    act(() => usePreferences.setState({ language: 'en', theme: 'system' }));
    await i18n.changeLanguage('en');
  });

  it('shows a family the events meant for them, each with Add to my calendar', async () => {
    fakeApi.me = { ...demoUser, roles: ['parent'], permissions: ['events.view:own'], modules: ['events'] };
    let downloaded: string | null = null;
    fakeApi.handlers.push((req) => {
      const url = new URL(req.url);
      if (url.pathname.endsWith('/events/e1/ics')) {
        downloaded = url.pathname;
        return new Response('BEGIN:VCALENDAR\r\nEND:VCALENDAR\r\n', { status: 200, headers: { 'Content-Type': 'text/calendar', 'Content-Disposition': 'attachment; filename="event.ics"' } });
      }
      if (url.pathname.endsWith('/events')) {
        return json({ data: [{ ...fair, kind: 'holiday', id: 'holiday:h1', title: 'Christmas', date: '2026-12-25', end_date: '2026-12-25', starts: null, ends: null, place: null, audience: { type: 'school', values: [] } }, fair], from: '2026-12-01', to: '2026-12-31', can: { manage: false, approve: false } });
      }
      return undefined;
    });
    const user = userEvent.setup();
    await renderApp('/events?month=2026-12');

    expect(await screen.findByText('Class 7 science fair')).toBeInTheDocument();
    expect(screen.getByText('Christmas')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Add event' })).not.toBeInTheDocument();
    await user.click(screen.getByRole('button', { name: 'Add to my calendar: Class 7 science fair' }));
    await waitFor(() => expect(downloaded).toBe('/api/v1/events/e1/ics'));
  });

  it('lets the Clerk add an event for chosen classes', async () => {
    fakeApi.me = { ...demoUser, roles: ['clerk'], permissions: ['events.view:school', 'events.manage:school'], modules: ['events'] };
    let sent: Record<string, unknown> | null = null;
    fakeApi.handlers.push(async (req) => {
      const path = new URL(req.url).pathname;
      if (path.endsWith('/events/options')) return json({ data: { wings: ['middle'], classes: [{ id: 'c7', name: 'Class 7' }, { id: 'c8', name: 'Class 8' }], sections: [], roles: ['parent'] } });
      if (path.endsWith('/events') && req.method === 'POST') {
        sent = (await req.clone().json()) as Record<string, unknown>;
        return json({ data: fair }, 201);
      }
      if (path.endsWith('/events')) return json({ data: [], from: '2026-12-01', to: '2026-12-31', can: { manage: true, approve: false } });
      return undefined;
    });
    const user = userEvent.setup();
    await renderApp('/events?month=2026-12');

    await user.click(await screen.findByRole('button', { name: 'Add event' }));
    const dialog = await screen.findByRole('dialog');
    await user.type(within(dialog).getByLabelText('Title'), 'Class 7 science fair');
    await user.selectOptions(within(dialog).getByLabelText('Who is it for'), 'class');
    await user.click(within(dialog).getByLabelText('Class 7'));
    await user.click(within(dialog).getByRole('button', { name: 'Save' }));

    await waitFor(() => expect(sent).toMatchObject({ title: 'Class 7 science fair', date: '2026-12-01', audience: { type: 'class', values: ['c7'] }, closes_school: false }));
  });
});
