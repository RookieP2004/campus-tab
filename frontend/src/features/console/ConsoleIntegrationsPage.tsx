import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { Activity, PlugZap, Send } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Alert, Card, Spinner } from '@/components/ui/form';
import { errorText } from '@/shared/errors';
import { cn } from '@/lib/utils';
import { type IntegrationRow, type IntegrationsStatus, consoleIntegrations, integrationsKey } from './integrations';

const STATE_TONE: Record<IntegrationRow['state'], string> = {
  ready: 'border-success/40 text-success',
  local: 'border-info/40 text-info',
  missing: 'border-warning/40 text-warning',
  package_missing: 'border-warning/40 text-warning',
  error: 'border-danger/40 text-danger',
  unknown: 'border-border text-muted',
};

const LIVE_TONE = { ok: 'success', fail: 'danger', skipped: 'info' } as const;

/**
 * The platform's outside services (SMS, email, file storage, push,
 * payments): the same report as `php artisan integrations:check`, read-only.
 * Keys live only in the server's .env and never reach this page. SMS and
 * email have a "Send test" that the server sends to the signed-in admin's
 * own number or email; this page cannot name anybody else.
 */
export function ConsoleIntegrationsPage() {
  const { t, i18n } = useTranslation();
  const queryClient = useQueryClient();
  const status = useQuery({ queryKey: integrationsKey, queryFn: consoleIntegrations.status });
  const live = useMutation({
    mutationFn: consoleIntegrations.liveCheck,
    onSuccess: (data) => queryClient.setQueryData(integrationsKey, data),
  });
  const when = (iso: string) => new Intl.DateTimeFormat(i18n.language, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(iso));

  return (
    <div className="flex flex-col gap-4">
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="flex items-center gap-2 text-2xl font-semibold tracking-tight">
          <PlugZap aria-hidden="true" className="size-6" />
          {t('console.integrations.title')}
        </h1>
        <Button variant="outline" size="sm" onClick={() => live.mutate()} disabled={live.isPending || status.isPending}>
          <Activity aria-hidden="true" />
          {t('console.integrations.runLive')}
        </Button>
      </div>
      <p className="text-sm text-muted">{t('console.integrations.intro')}</p>
      <p className="text-xs text-muted">{t('console.integrations.liveHint')}</p>
      {status.isPending || live.isPending ? <Spinner label={t('common.loading')} /> : null}
      {status.isError ? <Alert tone="danger">{errorText(t, status.error)}</Alert> : null}
      {live.isError ? <Alert tone="danger">{errorText(t, live.error)}</Alert> : null}
      {status.data ? <p className="text-xs text-muted">{t('console.integrations.checkedAt', { when: when(status.data.checked_at) })}</p> : null}
      <ul className="flex flex-col gap-3">
        {status.data?.services.map((row) => (
          <li key={`${row.service}:${row.driver ?? 'none'}`}>
            <ServiceCard row={row} recipient={status.data.recipient} />
          </li>
        ))}
      </ul>
    </div>
  );
}

function ServiceCard({ row, recipient }: { row: IntegrationRow; recipient: IntegrationsStatus['recipient'] }) {
  const { t } = useTranslation();
  const headingId = `integration-${row.service}-${row.driver ?? 'none'}`;
  const note = t(`console.integrations.notes.${row.service}`, { defaultValue: '' });

  return (
    <Card aria-labelledby={headingId} className="flex flex-col gap-3">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <h2 id={headingId} className="text-lg font-semibold">
          {t(`console.integrations.services.${row.service}`, { defaultValue: row.label })}
        </h2>
        <span className={cn('rounded-full border px-2.5 py-0.5 text-xs font-medium', STATE_TONE[row.state])}>{t(`console.integrations.state.${row.state}`)}</span>
      </div>
      <dl className="grid gap-x-4 gap-y-1 text-sm sm:grid-cols-[10rem_1fr]">
        <dt className="text-muted">{t('console.integrations.driver')}</dt>
        <dd className="font-mono">{row.driver ?? '—'}</dd>
        <dt className="text-muted">{t('console.integrations.keys')}</dt>
        <dd>
          {row.env.length === 0 ? (
            t('console.integrations.noKeys')
          ) : (
            <ul className="flex flex-wrap gap-x-3 gap-y-1">
              {row.env.map((e) => (
                <li key={e.name} className="font-mono text-xs">
                  {e.name}: <span className={e.set ? 'text-success' : 'text-warning'}>{e.set ? t('console.integrations.set') : t('console.integrations.notSet')}</span>
                </li>
              ))}
            </ul>
          )}
        </dd>
        {row.missing.length > 0 ? (
          <>
            <dt className="text-muted">{t('console.integrations.missingKeys')}</dt>
            <dd className="font-mono text-xs break-all">{row.missing.join(', ')}</dd>
          </>
        ) : null}
        {row.packages.length > 0 ? (
          <>
            <dt className="text-muted">{t('console.integrations.missingPackages')}</dt>
            <dd className="font-mono text-xs">{row.packages.join(', ')}</dd>
          </>
        ) : null}
      </dl>
      {row.message ? <Alert tone="danger">{row.message}</Alert> : null}
      {row.live ? (
        <Alert tone={LIVE_TONE[row.live.result]}>
          {t('console.integrations.liveResult')}: {t(`console.integrations.live.${row.live.result}`)} · {row.live.message}
        </Alert>
      ) : null}
      {note ? <p className="text-xs text-muted">{note}</p> : null}
      {row.test_send && (row.service === 'sms' || row.service === 'mail') ? (
        <TestSend channel={row.service} to={row.service === 'sms' ? recipient.phone : recipient.email} />
      ) : null}
    </Card>
  );
}

function TestSend({ channel, to }: { channel: 'sms' | 'mail'; to: string | null }) {
  const { t } = useTranslation();
  const send = useMutation({ mutationFn: () => consoleIntegrations.sendTest(channel) });

  return (
    <div className="flex flex-col gap-2 border-t border-border pt-3">
      <div className="flex flex-wrap items-center gap-3">
        <Button size="sm" onClick={() => send.mutate()} disabled={send.isPending || to === null}>
          <Send aria-hidden="true" />
          {t('console.integrations.test.send')}
        </Button>
        <span className="text-sm text-muted">{to === null ? t('console.integrations.test.noPhone') : t('console.integrations.test.toYou', { to })}</span>
      </div>
      <p className="text-xs text-muted">{t('console.integrations.test.auditNote')}</p>
      {send.isSuccess ? <Alert tone="success">{t('console.integrations.test.sent', { to: send.data.to, driver: send.data.driver })}</Alert> : null}
      {send.isError ? <Alert tone="danger">{errorText(t, send.error)}</Alert> : null}
    </div>
  );
}
