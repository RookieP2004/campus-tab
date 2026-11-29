import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Dialog } from '@/components/ui/form';
import { useActivity } from '@/stores/activity';
import { useSessionState } from '@/stores/session';

/**
 * One minute before the idle limit (counted from the last real request, as
 * the server counts), offer to stay signed in. Background requests never
 * move this clock.
 */
export function IdleWarning({
  idleMinutes,
  stay,
  signOut,
}: {
  idleMinutes: number;
  /** A real request that counts as use. */
  stay: () => void;
  signOut: () => Promise<void>;
}) {
  const { t } = useTranslation();
  const last = useActivity((s) => s.lastRealRequestAt);
  const ended = useSessionState((s) => s.ended);
  const end = useSessionState((s) => s.end);
  const [now, setNow] = useState(() => Date.now());

  useEffect(() => {
    const timer = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timer);
  }, []);

  const remaining = Math.ceil((last + idleMinutes * 60_000 - now) / 1000);

  useEffect(() => {
    if (!ended && remaining <= 0) end('session_expired');
  }, [remaining, ended, end]);

  const open = !ended && remaining > 0 && remaining <= 60;

  return (
    <Dialog open={open} title={t('session.idle.title')} onClose={stay}>
      <p className="text-sm text-muted" aria-live="polite">
        {t('session.idle.body', { seconds: remaining })}
      </p>
      <div className="flex flex-wrap justify-end gap-2">
        <Button variant="outline" onClick={() => void signOut()}>
          {t('session.signOut')}
        </Button>
        {/* A real request: it counts as use and resets the idle time. */}
        <Button onClick={stay}>{t('session.idle.stay')}</Button>
      </div>
    </Dialog>
  );
}
