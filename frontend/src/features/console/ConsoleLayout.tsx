import { useQueryClient } from '@tanstack/react-query';
import { Bell, Building2, History, LogOut, MonitorSmartphone, PlugZap } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Navigate, NavLink, Outlet, useNavigate } from 'react-router';
import { BrandLockup } from '@/components/brand/BrandLockup';
import { Button } from '@/components/ui/button';
import { Dialog, Spinner } from '@/components/ui/form';
import { isSignedOutError } from '@/shared/errors';
import { IdleWarning } from '@/shared/IdleWarning';
import { LanguagePicker } from '@/shared/LanguagePicker';
import { api } from '@/lib/api';
import { cn } from '@/lib/utils';
import { useActivity } from '@/stores/activity';
import { useSessionState } from '@/stores/session';
import { consoleAuth, useConsoleMe } from './api';
import { ConsoleSignInForm } from './ConsoleAuthPages';

/**
 * The platform console frame (our team only): its own sign-in, the same
 * idle rules as school users, and sign-in again over the page when the
 * session ends, so nothing typed is lost. The same fixed look as the school
 * app: the dark menu (a left sidebar from 1024 px, a strip along the top
 * below that) beside a light main area.
 */
export function ConsoleLayout() {
  const { t } = useTranslation();
  const me = useConsoleMe();
  const ended = useSessionState((s) => s.ended);
  const navigate = useNavigate();
  const queryClient = useQueryClient();

  if (me.isPending) {
    return (
      <div className="flex min-h-dvh items-center justify-center bg-bg">
        <Spinner label={t('common.loading')} />
      </div>
    );
  }

  const admin = me.data;

  if (!admin) return <Navigate to="/sign-in" replace />;
  if (me.data?.session.mfa_enrolment_only || me.data?.mfa.enabled === false) return <Navigate to="/enrol" replace />;

  const signOut = async () => {
    await consoleAuth.logout().catch(() => undefined);
    queryClient.clear();
    navigate('/sign-in', { replace: true });
  };

  const links = [
    { to: '/', label: t('console.nav.schools'), icon: Building2, end: true },
    { to: '/alerts', label: t('console.nav.alerts'), icon: Bell, end: false },
    { to: '/audit', label: t('console.nav.audit'), icon: History, end: false },
    { to: '/integrations', label: t('console.nav.integrations'), icon: PlugZap, end: false },
    { to: '/sessions', label: t('console.nav.sessions'), icon: MonitorSmartphone, end: false },
  ];

  return (
    <div className="min-h-dvh bg-bg text-fg lg:flex">
      <aside
        className="ct-nav flex flex-col gap-3 bg-nav px-4 py-3 lg:sticky lg:top-0 lg:h-dvh lg:w-60 lg:shrink-0 lg:gap-5 lg:overflow-y-auto lg:px-3.5 lg:py-5"
        data-layout="sidebar"
      >
        <div className="flex items-center gap-3 lg:flex-col lg:items-start lg:px-1.5" data-testid="brand-stack">
          <BrandLockup size="compact" />
          <span className="rounded-full bg-nav-active px-2.5 py-1 text-xs font-semibold text-nav-active-fg">{t('console.badge')}</span>
        </div>
        <nav aria-label={t('a11y.mainNavigation')}>
          <ul className="flex gap-1 overflow-x-auto lg:flex-col lg:gap-0.5">
            {links.map(({ to, label, icon: Icon, end }) => (
              <li key={to}>
                <NavLink
                  to={to}
                  end={end}
                  className={({ isActive }) =>
                    cn(
                      'flex h-11 items-center gap-2.5 rounded-lg px-3 text-sm whitespace-nowrap focus-visible:outline-2 focus-visible:outline-ring',
                      isActive ? 'bg-nav-active font-semibold text-nav-active-fg' : 'text-nav-fg hover:bg-nav-surface',
                    )
                  }
                >
                  <Icon aria-hidden="true" className="size-4 shrink-0" />
                  {label}
                </NavLink>
              </li>
            ))}
          </ul>
        </nav>
      </aside>
      <div className="flex min-w-0 flex-1 flex-col">
        <header className="flex flex-wrap items-center justify-end gap-2 border-b border-border bg-surface px-4 py-3 lg:px-8">
          <span className="me-auto hidden text-sm text-muted sm:inline">{admin.name}</span>
          <LanguagePicker />
          <Button variant="outline" size="sm" onClick={() => void signOut()}>
            <LogOut aria-hidden="true" />
            {t('session.signOut')}
          </Button>
        </header>
        <main id="main" className="mx-auto w-full max-w-6xl px-4 py-6 lg:px-8">
          <Outlet />
        </main>
      </div>
      <IdleWarning idleMinutes={admin.session.idle_minutes} stay={() => void api.GET('/platform/me')} signOut={signOut} />
      <Dialog open={ended || (me.isError && isSignedOutError(me.error))} dismissible={false} title={t('session.ended.title')}>
        <p className="text-sm text-muted">{t('session.ended.body')}</p>
        <ConsoleSignInForm
          initialEmail={admin.email}
          onDone={async (enrolOnly) => {
            useActivity.getState().touch();
            useSessionState.getState().resume();
            if (enrolOnly) navigate('/enrol', { replace: true });
            await queryClient.invalidateQueries();
          }}
        />
        <p className="text-xs text-muted">{t('session.ended.kept')}</p>
      </Dialog>
    </div>
  );
}
