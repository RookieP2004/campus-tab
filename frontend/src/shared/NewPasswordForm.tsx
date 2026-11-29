import { zodResolver } from '@hookform/resolvers/zod';
import { useState } from 'react';
import { useForm } from 'react-hook-form';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { z } from 'zod';
import { Button } from '@/components/ui/button';
import { Alert, Field, Input } from '@/components/ui/form';
import { errorText, fieldError } from './errors';

/** Choose a password twice. Shared by school and console pages. */
export function NewPasswordForm({
  submit,
  onDone,
  doneLink,
}: {
  submit: (password: string, confirmation: string) => Promise<unknown>;
  onDone?: () => void;
  doneLink: string;
}) {
  const { t } = useTranslation();
  const schema = z
    .object({
      password: z.string().min(12, t('auth.password.tooShort')),
      password_confirmation: z.string(),
    })
    .refine((v) => v.password === v.password_confirmation, { message: t('auth.password.mismatch'), path: ['password_confirmation'] });
  const form = useForm<z.infer<typeof schema>>({ resolver: zodResolver(schema), defaultValues: { password: '', password_confirmation: '' } });
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState(false);

  const onSubmit = form.handleSubmit(async (values) => {
    setError(null);
    try {
      await submit(values.password, values.password_confirmation);
      form.reset();
      setDone(true);
      onDone?.();
    } catch (e) {
      const passwordError = fieldError(e, 'password');
      if (passwordError) form.setError('password', { message: passwordError });
      else setError(errorText(t, e));
    }
  });

  if (done) {
    return (
      <div className="flex flex-col gap-4">
        <Alert tone="success">{t('auth.password.done')}</Alert>
        <Button asChild>
          <Link to={doneLink}>{t('auth.signIn.submit')}</Link>
        </Button>
      </div>
    );
  }

  return (
    <form onSubmit={onSubmit} className="flex flex-col gap-4" noValidate>
      {error ? <Alert tone="danger">{error}</Alert> : null}
      <Field label={t('auth.password.new')} error={form.formState.errors.password?.message}>
        {(props) => <Input {...props} {...form.register('password')} type="password" autoComplete="new-password" />}
      </Field>
      <Field label={t('auth.password.confirm')} error={form.formState.errors.password_confirmation?.message}>
        {(props) => <Input {...props} {...form.register('password_confirmation')} type="password" autoComplete="new-password" />}
      </Field>
      <Button type="submit" disabled={form.formState.isSubmitting}>
        {form.formState.isSubmitting ? t('common.working') : t('auth.password.save')}
      </Button>
    </form>
  );
}
