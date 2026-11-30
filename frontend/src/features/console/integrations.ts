import { api, apiGet, unwrap } from '@/lib/api';

/** One outside service and driver, as `php artisan integrations:check` reports it. Never a key value. */
export interface IntegrationRow {
  service: 'sms' | 'mail' | 'storage' | 'push' | 'payments';
  label: string;
  note: string | null;
  test_send: boolean;
  driver: string | null;
  state: 'ready' | 'local' | 'missing' | 'package_missing' | 'error' | 'unknown';
  local: boolean;
  message: string | null;
  env: { name: string; set: boolean }[];
  missing: string[];
  packages: string[];
  live: { result: 'ok' | 'fail' | 'skipped'; message: string } | null;
}

export interface IntegrationsStatus {
  services: IntegrationRow[];
  /** The signed-in admin's own addresses, masked: the only place a test goes. */
  recipient: { email: string | null; phone: string | null };
  live: boolean;
  checked_at: string;
}

export const integrationsKey = ['console', 'integrations'] as const;

export const consoleIntegrations = {
  status: apiGet<IntegrationsStatus>('/platform/integrations'),
  liveCheck: () => unwrap<IntegrationsStatus>(api.POST('/platform/integrations/live-check')),
  /** No recipient is sent: the server uses the signed-in admin's own number or email. */
  sendTest: (channel: 'sms' | 'mail') =>
    unwrap<{ channel: string; driver: string; to: string }>(api.POST('/platform/integrations/{channel}/test', { params: { path: { channel } } })),
};
