import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link, Navigate, useParams, useSearchParams } from 'react-router';
import { Button } from '@/components/ui/button';
import { Alert, Field, Input } from '@/components/ui/form';
import { usePreferences } from '@/stores/preferences';
import { useSchoolCode } from '@/stores/school';
import { signIn, usePublicConfig } from './api';
import { AuthLayout } from './AuthLayout';
import { errorText } from '@/shared/errors';
import { NewPasswordForm } from '@/shared/NewPasswordForm';

/** Forgot password: the same answer whether or not the account exists. */
export function ForgotPasswordPage() {
  const { t } = useTranslation();
  const code = useSchoolCode((s) => s.code);
  const { data: school } = usePublicConfig(code);
  const [login, setLogin] = useState('');
  const [done, setDone] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  if (!code) return <Navigate to="/school" replace />;

  const submit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (login.trim() === '') {
      setError(t('auth.errors.loginRequired'));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      await signIn.forgot({ school_code: code, login: login.trim() });
      setDone(true);
    } catch (e) {
      setError(errorText(t, e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <AuthLayout school={school ?? null} title={t('auth.forgot.title')} subtitle={t('auth.forgot.subtitle')}>
      {done ? (
        <Alert tone="success">{t('auth.forgot.sent')}</Alert>
      ) : (
        <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
          {error ? <Alert tone="danger">{error}</Alert> : null}
          <Field label={t('auth.signIn.login')} hint={t('auth.signIn.loginHint')}>
            {(props) => <Input {...props} value={login} onChange={(e) => setLogin(e.target.value)} autoComplete="username" />}
          </Field>
          <Button type="submit" disabled={busy}>
            {busy ? t('common.working') : t('auth.forgot.submit')}
          </Button>
        </form>
      )}
      <div className="mt-6 border-t border-border pt-4 text-sm">
        <Link to="/sign-in" className="text-primary underline-offset-2 hover:underline">
          {t('auth.forgot.back')}
        </Link>
      </div>
    </AuthLayout>
  );
}

/**
 * Set a new password from a one-time link: /password/set (new account) or
 * /password/reset (forgot, or sent by the Principal), both with ?school=&token=.
 */
export function SetPasswordPage() {
  const { purpose } = useParams();
  const [params, setParams] = useSearchParams();
  const school = params.get('school') ?? '';
  // The one-time token is read once, then taken out of the address so it
  // never travels in a Referer header or stays in the browser history.
  const [token] = useState(() => params.get('token') ?? '');
  useEffect(() => {
    if (!params.has('token')) return;
    const next = new URLSearchParams(params);
    next.delete('token');
    setParams(next, { replace: true });
  }, [params, setParams]);
  const { data: config } = usePublicConfig(school || null);
  const { t } = useTranslation();
  const setCode = useSchoolCode((s) => s.setCode);
  const reset = purpose === 'reset';

  return (
    <AuthLayout
      school={config ?? null}
      title={t(reset ? 'auth.password.resetTitle' : 'auth.password.setTitle')}
      subtitle={t('auth.password.rules')}
    >
      {!school || !token ? (
        <Alert tone="danger">{t('auth.apiErrors.password_link_invalid')}</Alert>
      ) : (
        <NewPasswordForm
          submit={(password, confirmation) =>
            signIn.setPassword({
              school_code: school,
              token,
              password,
              password_confirmation: confirmation,
              // The language picked on this page becomes the person's own.
              language: usePreferences.getState().language,
            })
          }
          onDone={() => setCode(school)}
          doneLink="/sign-in"
        />
      )}
    </AuthLayout>
  );
}
