import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Alert, Field, Input } from '@/components/ui/form';
import { ApiError } from '@/lib/api';
import { errorText } from './errors';

/**
 * The second sign-in step: an authenticator code or a recovery code. Shared
 * by the school app and the console, each passing its own request.
 */
export function MfaStep<R extends object>({
  challenge,
  onSignedIn,
  onRestart,
  verify,
}: {
  challenge: string;
  onSignedIn: (result: Exclude<R, { mfa_required: true }>) => void;
  onRestart: () => void;
  verify: (body: { challenge: string; code: string }) => Promise<R>;
}) {
  const { t } = useTranslation();
  const [useRecovery, setUseRecovery] = useState(false);
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  const submit = async (event: React.FormEvent) => {
    event.preventDefault();
    if (code.trim() === '') {
      setError(t(useRecovery ? 'auth.errors.recoveryRequired' : 'auth.errors.codeRequired'));
      return;
    }
    setBusy(true);
    setError(null);
    try {
      const result = await verify({ challenge, code: code.trim() });
      if (!(result as { mfa_required?: boolean }).mfa_required) onSignedIn(result as Exclude<R, { mfa_required: true }>);
    } catch (e) {
      setCode('');
      if (e instanceof ApiError && (e.code === 'mfa_challenge_expired' || e.status === 401)) {
        onRestart();
        return;
      }
      setError(errorText(t, e));
    } finally {
      setBusy(false);
    }
  };

  return (
    <form onSubmit={submit} className="flex flex-col gap-4" noValidate>
      <p className="text-sm text-muted">{t(useRecovery ? 'auth.mfa.recoveryIntro' : 'auth.mfa.intro')}</p>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Field label={t(useRecovery ? 'auth.mfa.recoveryCode' : 'auth.mfa.code')}>
        {(props) => (
          <Input
            {...props}
            value={code}
            onChange={(e) => setCode(e.target.value)}
            autoComplete="one-time-code"
            inputMode={useRecovery ? 'text' : 'numeric'}
            maxLength={useRecovery ? 11 : 6}
            autoFocus
            className="font-mono tracking-widest"
          />
        )}
      </Field>
      <Button type="submit" disabled={busy}>
        {busy ? t('common.working') : t('auth.mfa.submit')}
      </Button>
      <div className="flex flex-wrap justify-between gap-2 text-sm">
        <button
          type="button"
          className="text-primary underline-offset-2 hover:underline"
          onClick={() => {
            setUseRecovery((v) => !v);
            setCode('');
            setError(null);
          }}
        >
          {t(useRecovery ? 'auth.mfa.useApp' : 'auth.mfa.useRecovery')}
        </button>
        <button type="button" className="text-muted underline-offset-2 hover:underline" onClick={onRestart}>
          {t('auth.mfa.startAgain')}
        </button>
      </div>
    </form>
  );
}
