import { screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import { fakeApi, json } from '@/test/setup';
import { renderConsole } from '@/test/renderApp';

const path = (r: Request) => new URL(r.url).pathname;

/** The server's rule, enough for the screen: initials, a city part, then a new random part on every call. */
function fakeCodes() {
  const randoms = ['7K3', 'M2Q', 'X9P', 'B4T', 'H6W'];
  let calls = 0;
  return (r: Request) => {
    const params = new URL(r.url).searchParams;
    const initials = (params.get('name') ?? '')
      .split(' ')
      .filter(Boolean)
      .map((w) => w[0]?.toUpperCase())
      .join('');
    const city = params.get('city') === 'Bhopal' ? '-BPL' : params.get('city') ? '-IND' : '';
    return json({ data: { code: `${initials}${city}-${randoms[calls++ % randoms.length]}` } });
  };
}

async function openForm() {
  const created: unknown[] = [];
  const codes = fakeCodes();
  fakeApi.me = null;
  fakeApi.handlers.push(async (r) => {
    if (path(r).endsWith('/platform/me')) {
      return json({ data: { id: 'a', name: 'Ravi Platform', email: 'ravi@campustab.test', mfa: { enabled: true, required: true }, session: { idle_minutes: 15, ends_at: null, mfa_enrolment_only: false } } });
    }
    if (path(r).endsWith('/platform/schools/code-suggestion')) return codes(r);
    if (path(r).endsWith('/platform/schools') && r.method === 'POST') {
      created.push(await r.json());
      return json({ data: { id: 't_2', code: 'X', name: 'X' } }, 201);
    }
    if (path(r).endsWith('/platform/schools')) return json({ data: [] });
    return undefined;
  });

  await renderConsole('/');
  const user = userEvent.setup();
  await user.click(await screen.findByRole('button', { name: 'New school' }));
  return { user, created };
}

describe('create school form', () => {
  it('shows the code the console made, read-only, and sends it back', async () => {
    const { user, created } = await openForm();
    const code = screen.getByLabelText('School code');

    expect(code).toHaveAttribute('readonly');
    expect(screen.getByText('Type the school name and city to make the code.')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Create school' })).toBeDisabled();

    await user.type(screen.getByLabelText('School name'), 'Sunrise Public School');
    await user.type(screen.getByLabelText('Town or city'), 'Bhopal');

    await waitFor(() => expect((code as HTMLInputElement).value).toMatch(/^SPS-BPL-[A-Z0-9]{3}$/));
    const shown = (code as HTMLInputElement).value;
    await user.type(code, 'OWN');
    expect(code).toHaveValue(shown);

    await user.type(screen.getByLabelText('Registered email'), 'office@sunrise.test');
    await user.click(screen.getByRole('button', { name: 'Create school' }));

    await waitFor(() => expect(created).toHaveLength(1));
    expect(created[0]).toMatchObject({ code: shown, name: 'Sunrise Public School', city: 'Bhopal' });
  });

  it('makes another code on Regenerate and a new one when the city changes', async () => {
    const { user, created } = await openForm();
    const code = screen.getByLabelText('School code');

    await user.type(screen.getByLabelText('School name'), 'Green Valley School');
    await waitFor(() => expect((code as HTMLInputElement).value).toMatch(/^GVS-[A-Z0-9]{3}$/));
    const first = (code as HTMLInputElement).value;

    await user.click(screen.getByRole('button', { name: 'Regenerate' }));
    await waitFor(() => expect((code as HTMLInputElement).value).toMatch(/^GVS-[A-Z0-9]{3}$/));
    await waitFor(() => expect(code).not.toHaveValue(first));

    await user.type(screen.getByLabelText('Town or city'), 'Indore');
    await waitFor(() => expect((code as HTMLInputElement).value).toMatch(/^GVS-IND-[A-Z0-9]{3}$/));
    const last = (code as HTMLInputElement).value;

    await user.type(screen.getByLabelText('Registered email'), 'office@gvs.test');
    await user.click(screen.getByRole('button', { name: 'Create school' }));
    await waitFor(() => expect(created).toHaveLength(1));
    expect(created[0]).toMatchObject({ code: last, city: 'Indore' });
  });
});
