import { screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { describe, expect, it } from 'vitest';
import { fakeApi, json } from '@/test/setup';
import { renderConsole } from '@/test/renderApp';
import type { IntegrationRow, IntegrationsStatus } from './integrations';

const path = (r: Request) => new URL(r.url).pathname;

const admin = { id: 'a', name: 'Ravi Platform', email: 'ravi@campustab.test', mfa: { enabled: true, required: true }, session: { idle_minutes: 15, ends_at: null, mfa_enrolment_only: false } };

function row(partial: Partial<IntegrationRow> & Pick<IntegrationRow, 'service' | 'driver' | 'state'>): IntegrationRow {
  return { label: partial.service, note: null, test_send: false, local: false, message: null, env: [], missing: [], packages: [], live: null, ...partial };
}

const status: IntegrationsStatus = {
  services: [
    row({
      service: 'sms',
      driver: 'msg91',
      state: 'missing',
      test_send: true,
      env: [
        { name: 'SMS_DRIVER', set: true },
        { name: 'MSG91_AUTH_KEY', set: true },
        { name: 'MSG91_SENDER_ID', set: false },
      ],
      missing: ['MSG91_SENDER_ID'],
    }),
    row({ service: 'mail', driver: 'smtp', state: 'ready', test_send: true, env: [{ name: 'MAIL_HOST', set: true }] }),
    row({ service: 'storage', driver: 's3', state: 'package_missing', packages: ['league/flysystem-aws-s3-v3'] }),
    row({ service: 'push', driver: 'none', state: 'local', local: true }),
    row({ service: 'payments', driver: 'razorpay', state: 'ready' }),
  ],
  recipient: { email: 'r***@campustab.test', phone: '*********0555' },
  live: false,
  checked_at: '2026-11-29T09:00:00+00:00',
};

function serve(overrides: Partial<IntegrationsStatus> = {}) {
  fakeApi.me = null;
  fakeApi.handlers.push(async (r) => {
    const p = path(r);
    if (p.endsWith('/platform/me')) return json({ data: admin });
    if (p.endsWith('/platform/integrations') && r.method === 'GET') return json({ data: { ...status, ...overrides } });
    if (p.endsWith('/platform/integrations/live-check')) {
      return json({ data: { ...status, live: true, services: status.services.map((s) => (s.service === 'payments' ? { ...s, live: { result: 'ok', message: 'Razorpay is reachable (HTTP 401).' } } : s)) } });
    }
    if (p.endsWith('/platform/integrations/sms/test')) return json({ data: { channel: 'sms', driver: 'msg91', to: '*********0555' } });
    return undefined;
  });
}

describe('console Integrations page', () => {
  it('is in the console menu and shows each service, its driver and which keys are missing, never a value', async () => {
    serve();
    await renderConsole('/integrations');

    expect(await screen.findByRole('heading', { name: 'Integrations', level: 1 })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Integrations' })).toHaveAttribute('href', '/integrations');

    const sms = await screen.findByRole('region', { name: 'SMS' });
    expect(within(sms).getByText('msg91')).toBeInTheDocument();
    expect(within(sms).getByText('Missing keys', { selector: 'span' })).toBeInTheDocument();
    expect(within(sms).getByText('MSG91_SENDER_ID', { selector: 'dd' })).toBeInTheDocument();
    expect(within(screen.getByRole('region', { name: 'File storage' })).getByText('league/flysystem-aws-s3-v3')).toBeInTheDocument();
    expect(within(screen.getByRole('region', { name: 'Push notifications' })).getByText('Local only')).toBeInTheDocument();
    // Only SMS and email can send a test, and the page says where it goes.
    expect(screen.getAllByRole('button', { name: 'Send test' })).toHaveLength(2);
    expect(within(sms).getByText('Goes only to you: *********0555')).toBeInTheDocument();
  });

  it('sends a test without naming a recipient: the server picks the signed-in admin', async () => {
    serve();
    await renderConsole('/integrations');
    const sms = await screen.findByRole('region', { name: 'SMS' });

    await userEvent.click(within(sms).getByRole('button', { name: 'Send test' }));

    expect(await within(sms).findByText('Test sent to *********0555 through msg91.')).toBeInTheDocument();
    const sent = fakeApi.requests.find((r) => path(r).endsWith('/platform/integrations/sms/test'));
    expect(sent?.method).toBe('POST');
    expect(await sent?.clone().text()).toBe('');
  });

  it('runs the live checks on request and shows each result', async () => {
    serve();
    await renderConsole('/integrations');
    await screen.findByRole('region', { name: 'Online fee payments' });

    await userEvent.click(screen.getByRole('button', { name: 'Run live checks' }));

    expect(await screen.findByText(/Razorpay is reachable/)).toBeInTheDocument();
    expect(fakeApi.requests.some((r) => path(r).endsWith('/platform/integrations/live-check') && r.method === 'POST')).toBe(true);
  });

  it('cannot send an SMS test when the account has no number', async () => {
    serve({ recipient: { email: 'r***@campustab.test', phone: null } });
    await renderConsole('/integrations');
    const sms = await screen.findByRole('region', { name: 'SMS' });

    expect(within(sms).getByRole('button', { name: 'Send test' })).toBeDisabled();
    expect(within(sms).getByText(/no mobile number/)).toBeInTheDocument();
  });
});
