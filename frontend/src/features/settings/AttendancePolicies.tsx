import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Alert, Card, Field, Input, Select } from '@/components/ui/form';
import { holds } from '@/features/auth/permissions';
import { useCurrentUser } from '@/features/auth/RequireSession';
import { errorText } from '@/shared/errors';
import { send } from '@/lib/requests';

interface Config {
  version: number;
  body: { policies?: { attendance?: Record<string, unknown> } & Record<string, unknown> } & Record<string, unknown>;
}

/**
 * How the school takes student attendance (policies.attendance): daily
 * (one register a day) or by period (decision 0020), the periods in a day
 * and on a half day. The Principal and the Chief change it
 * (config.edit_policies); only this section of the config changes.
 */
export function AttendancePolicies({ config }: { config: Config }) {
  const { t } = useTranslation();
  const me = useCurrentUser();
  const queryClient = useQueryClient();
  const canEdit = holds(me, 'config.edit_policies') || holds(me, 'config.edit');
  const current = (config.body.policies?.attendance ?? {}) as { student_mode?: string; periods_per_day?: number; half_day_periods?: number };
  const [mode, setMode] = useState(current.student_mode ?? 'daily');
  const [periods, setPeriods] = useState(String(current.periods_per_day ?? 8));
  const [halfDay, setHalfDay] = useState(String(current.half_day_periods ?? 4));
  const valid = Number(periods) >= 1 && Number(periods) <= 12 && Number(halfDay) >= 1 && Number(halfDay) <= Number(periods);

  const save = useMutation({
    mutationFn: () =>
      send('PUT', '/config', {
        body: {
          body: {
            ...config.body,
            policies: {
              ...config.body.policies,
              attendance: { ...current, student_mode: mode, periods_per_day: Number(periods), half_day_periods: Number(halfDay) },
            },
          },
          reason: 'Attendance settings',
        },
        headers: { 'If-Match': `"v${config.version}"` },
      }),
    onSuccess: async () => {
      await queryClient.invalidateQueries({ queryKey: ['config'] });
      void queryClient.invalidateQueries({ queryKey: ['attendance'] });
    },
  });

  return (
    <Card className="flex flex-col gap-4">
      <h2 className="text-lg font-semibold">{t('settings.attendance.title')}</h2>
      <p className="text-sm text-muted">{t('settings.attendance.intro')}</p>
      {save.isError ? <Alert tone="danger">{errorText(t, save.error)}</Alert> : null}
      {save.isSuccess ? <Alert tone="success">{t('settings.school.saved')}</Alert> : null}
      <form
        className="flex flex-col gap-4"
        noValidate
        onSubmit={(e) => {
          e.preventDefault();
          if (canEdit && valid) save.mutate();
        }}
      >
        <fieldset disabled={!canEdit} className="grid gap-4 sm:grid-cols-3">
          <Field label={t('settings.attendance.mode')} hint={t(mode === 'period' ? 'settings.attendance.periodHint' : 'settings.attendance.dailyHint')}>
            {(p) => (
              <Select {...p} value={mode} onChange={(e) => setMode(e.target.value)}>
                <option value="period">{t('settings.attendance.modes.period')}</option>
                <option value="daily">{t('settings.attendance.modes.daily')}</option>
              </Select>
            )}
          </Field>
          <Field label={t('settings.attendance.periodsPerDay')}>
            {(p) => <Input {...p} type="number" inputMode="numeric" min={1} max={12} value={periods} onChange={(e) => setPeriods(e.target.value)} />}
          </Field>
          <Field label={t('settings.attendance.halfDayPeriods')} hint={t('settings.attendance.halfDayHint')} error={valid ? undefined : t('settings.attendance.invalid')}>
            {(p) => <Input {...p} type="number" inputMode="numeric" min={1} max={12} value={halfDay} onChange={(e) => setHalfDay(e.target.value)} />}
          </Field>
        </fieldset>
        {canEdit ? (
          <div>
            <Button type="submit" disabled={!valid || save.isPending}>
              {t('settings.attendance.save')}
            </Button>
          </div>
        ) : null}
      </form>
    </Card>
  );
}
