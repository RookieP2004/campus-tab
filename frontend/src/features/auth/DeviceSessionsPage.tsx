import { useTranslation } from 'react-i18next';
import { Card } from '@/components/ui/form';
import { DeviceSessionsPanel } from '@/shared/DeviceSessionsPanel';
import { sessions } from './api';

export function DeviceSessionsPage() {
  const { t } = useTranslation();

  return (
    <div className="mx-auto flex max-w-3xl flex-col gap-4">
      <Card>
        <h1 className="text-2xl font-semibold tracking-tight">{t('sessions.title')}</h1>
        <p className="mt-2 text-sm text-muted">{t('sessions.subtitle')}</p>
      </Card>
      <DeviceSessionsPanel queryKey={['me', 'sessions']} list={sessions.list} revoke={sessions.revoke} revokeOthers={sessions.revokeOthers} />
    </div>
  );
}
