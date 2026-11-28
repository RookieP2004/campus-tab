import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Link } from 'react-router';
import { Button } from '@/components/ui/button';
import { Alert, Card, Field, Input, Select, Spinner } from '@/components/ui/form';
import { errorText } from '@/features/auth/errors';
import { holds } from '@/features/auth/permissions';
import { useCurrentUser } from '@/features/auth/RequireSession';
import { ApiError, apiGet } from '@/lib/api';
import { apiGetBody, send } from '@/lib/requests';
import type { Bell, SectionRow, TimetableSettings } from './api';
import { weekdayName } from './dates';

interface SchoolConfig {
  version: number;
  body: { policies: Record<string, unknown> } & Record<string, unknown>;
}

/**
 * The bell schedule and load limits (policies.timetable in the school
 * config): school days, the periods and their times for every wing
 * ("default" for wings without their own), and the most periods a
 * teacher may have in a day and a week. The Principal and the Chief edit
 * it; saving sends If-Match with the config version.
 */
export function TimetableSettingsPage() {
  const { t } = useTranslation();
  const config = useQuery({ queryKey: ['config'], queryFn: apiGet<SchoolConfig>('/config'), retry: false });
  const current = useQuery({ queryKey: ['timetable', 'settings'], queryFn: apiGetBody<{ data: TimetableSettings }>('/timetable/settings'), retry: false });

  return (
    <div className="mx-auto flex max-w-3xl flex-col gap-4">
      <Link to="/timetable" className="text-sm text-primary underline-offset-4 hover:underline">
        {t('timetable.back')}
      </Link>
      <div>
        <h1 className="text-2xl font-semibold tracking-tight">{t('timetable.settings.title')}</h1>
        <p className="mt-1 text-sm text-muted">{t('timetable.settings.intro')}</p>
      </div>
      {config.isPending || current.isPending ? <Spinner label={t('common.loading')} /> : null}
      {config.error ? <Alert tone="danger">{errorText(t, config.error)}</Alert> : null}
      {config.data && current.data ? <SettingsForm key={config.data.version} config={config.data} settings={current.data.data} /> : null}
    </div>
  );
}

function SettingsForm({ config, settings }: { config: SchoolConfig; settings: TimetableSettings }) {
  const { t, i18n } = useTranslation();
  const me = useCurrentUser();
  const queryClient = useQueryClient();
  const sections = useQuery({ queryKey: ['timetable', 'sections'], queryFn: apiGetBody<{ data: SectionRow[] }>('/timetable/sections'), retry: false });
  const wings = [...new Set((sections.data?.data ?? []).map((s) => s.wing).filter((w): w is string => typeof w === 'string'))];
  const canEdit = holds(me, 'config.edit_policies');
  const [days, setDays] = useState<number[]>(settings.days);
  const [bells, setBells] = useState<Record<string, Bell[]>>(settings.bells);
  const [perDay, setPerDay] = useState(String(settings.max_periods_per_day));
  const [perWeek, setPerWeek] = useState(String(settings.max_periods_per_week));
  const [addWing, setAddWing] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const [busy, setBusy] = useState(false);

  const valid = Object.values(bells).every((list) => list.length > 0 && list.every((b) => /^\d{2}:\d{2}$/.test(b.starts) && /^\d{2}:\d{2}$/.test(b.ends) && b.starts < b.ends)) && days.length > 0 && Number(perDay) >= 1 && Number(perWeek) >= 1;

  const save = async () => {
    setBusy(true);
    setError(null);
    setSaved(false);
    try {
      await send('PUT', '/config', {
        body: {
          body: {
            ...config.body,
            policies: {
              ...config.body.policies,
              timetable: {
                days: [...days].sort(),
                bells: Object.fromEntries(Object.entries(bells).map(([w, list]) => [w, list.map((b) => ({ period: b.period, starts: b.starts, ends: b.ends }))])),
                max_periods_per_day: Number(perDay),
                max_periods_per_week: Number(perWeek),
              },
            },
          },
          reason: 'Bell schedule',
        },
        headers: { 'If-Match': `"v${config.version}"` },
      });
      setSaved(true);
      void queryClient.invalidateQueries({ queryKey: ['config'] });
      void queryClient.invalidateQueries({ queryKey: ['timetable'] });
    } catch (e) {
      setError(e instanceof ApiError && e.code === 'config_conflict' ? t('timetable.settings.conflict') : errorText(t, e));
    } finally {
      setBusy(false);
    }
  };

  // Each bell keeps its own period number: timetables refer to periods by
  // number, so removing period 3 must not turn period 4 into a new period 3.
  const setBell = (wing: string, i: number, patch: Partial<Bell>) => setBells((all) => ({ ...all, [wing]: (all[wing] ?? []).map((b, j) => (j === i ? { ...b, ...patch } : b)) }));
  const wingLabel = (w: string) => (w === 'default' ? t('timetable.settings.defaultBells') : t('timetable.settings.wingBells', { wing: w }));

  return (
    <>
      {!canEdit ? <Alert tone="info">{t('timetable.settings.readOnly')}</Alert> : null}
      <Card className="flex flex-col gap-3">
        <h2 className="text-lg font-semibold">{t('timetable.settings.days')}</h2>
        <fieldset className="flex flex-wrap gap-3">
          <legend className="sr-only">{t('timetable.settings.days')}</legend>
          {[1, 2, 3, 4, 5, 6, 7].map((d) => (
            <label key={d} className="flex min-h-11 items-center gap-2 text-sm">
              <input type="checkbox" className="size-4" disabled={!canEdit} checked={days.includes(d)} onChange={(e) => setDays(e.target.checked ? [...days, d] : days.filter((x) => x !== d))} />
              {weekdayName(d, i18n.language)}
            </label>
          ))}
        </fieldset>
        <div className="grid gap-3 sm:grid-cols-2">
          <Field label={t('timetable.settings.perDay')} hint={t('timetable.settings.loadHint')}>
            {(p) => <Input {...p} type="number" min={1} max={12} inputMode="numeric" disabled={!canEdit} value={perDay} onChange={(e) => setPerDay(e.target.value)} />}
          </Field>
          <Field label={t('timetable.settings.perWeek')}>{(p) => <Input {...p} type="number" min={1} max={72} inputMode="numeric" disabled={!canEdit} value={perWeek} onChange={(e) => setPerWeek(e.target.value)} />}</Field>
        </div>
      </Card>

      {Object.entries(bells).map(([wing, list]) => (
        <Card key={wing} className="flex flex-col gap-3">
          <div className="flex flex-wrap items-center justify-between gap-2">
            <h2 className="text-lg font-semibold">{wingLabel(wing)}</h2>
            {wing !== 'default' && canEdit ? (
              <Button variant="ghost" size="sm" className="h-11 text-danger" onClick={() => setBells(({ [wing]: _, ...rest }) => rest)}>
                <Trash2 aria-hidden="true" />
                {t('timetable.settings.removeWing')}
                <span className="sr-only">: {wing}</span>
              </Button>
            ) : null}
          </div>
          <ol className="flex flex-col gap-2">
            {list.map((b, i) => (
              <li key={i} className="flex flex-wrap items-end gap-2">
                <span className="w-20 pb-3 text-sm font-medium">{t('timetable.periodN', { n: b.period })}</span>
                <Field label={t('timetable.settings.starts')} className="w-32">
                  {(p) => <Input {...p} type="time" disabled={!canEdit} value={b.starts} onChange={(e) => setBell(wing, i, { starts: e.target.value })} />}
                </Field>
                <Field label={t('timetable.settings.ends')} className="w-32">
                  {(p) => <Input {...p} type="time" disabled={!canEdit} value={b.ends} onChange={(e) => setBell(wing, i, { ends: e.target.value })} />}
                </Field>
                {canEdit && list.length > 1 ? (
                  <Button variant="ghost" size="icon" aria-label={t('timetable.settings.removePeriod', { n: b.period, wing: wingLabel(wing) })} onClick={() => setBells((all) => ({ ...all, [wing]: list.filter((_, j) => j !== i) }))}>
                    <Trash2 aria-hidden="true" />
                  </Button>
                ) : null}
              </li>
            ))}
          </ol>
          {canEdit && list.length < 12 ? (
            <Button variant="outline" className="self-start" onClick={() => setBells((all) => ({ ...all, [wing]: [...list, { period: Math.max(0, ...list.map((x) => x.period)) + 1, starts: list.at(-1)?.ends ?? '08:00', ends: list.at(-1)?.ends ?? '08:40' }] }))}>
              <Plus aria-hidden="true" />
              {t('timetable.settings.addPeriod')}
            </Button>
          ) : null}
        </Card>
      ))}

      {canEdit && wings.some((w) => !bells[w]) ? (
        <Card className="flex flex-wrap items-end gap-2">
          <Field label={t('timetable.settings.ownBells')} className="min-w-48">
            {(p) => (
              <Select {...p} value={addWing} onChange={(e) => setAddWing(e.target.value)}>
                <option value="">{t('timetable.settings.chooseWing')}</option>
                {wings
                  .filter((w) => !bells[w])
                  .map((w) => (
                    <option key={w} value={w}>
                      {w}
                    </option>
                  ))}
              </Select>
            )}
          </Field>
          <Button
            variant="outline"
            disabled={addWing === ''}
            onClick={() => {
              setBells((all) => ({ ...all, [addWing]: (all.default ?? []).map((b) => ({ ...b })) }));
              setAddWing('');
            }}
          >
            <Plus aria-hidden="true" />
            {t('timetable.settings.addWing')}
          </Button>
        </Card>
      ) : null}

      {error ? <Alert tone="danger">{error}</Alert> : null}
      {saved ? <Alert tone="success">{t('timetable.settings.saved')}</Alert> : null}
      {canEdit ? (
        <Button className="self-start" disabled={!valid || busy} onClick={() => void save()}>
          {t('timetable.settings.save')}
        </Button>
      ) : null}
    </>
  );
}
