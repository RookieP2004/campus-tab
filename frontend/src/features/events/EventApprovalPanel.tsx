import { useQuery, useQueryClient } from '@tanstack/react-query';
import { Check, X } from 'lucide-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { Alert, Field, Spinner, Textarea } from '@/components/ui/form';
import { errorText } from '@/features/auth/errors';
import { apiGet } from '@/lib/api';
import { formatDate } from '@/lib/format';
import { type CalendarItem, events } from './api';

const asDate = (d: string) => `${d}T12:00:00+05:30`;

/** An event that closes the school, in the approvals inbox: approve, or turn down with a note. */
export function EventApprovalPanel({ id }: { id: string }) {
  const { t, i18n } = useTranslation();
  const queryClient = useQueryClient();
  const event = useQuery({ queryKey: ['events', 'one', id], queryFn: apiGet<CalendarItem>(`/events/${id}`), retry: false });
  const [note, setNote] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);

  if (event.isPending) return <Spinner label={t('common.loading')} />;
  if (event.error) return <Alert tone="danger">{errorText(t, event.error)}</Alert>;
  const e = event.data;

  const decide = async (approve: boolean) => {
    setBusy(true);
    setError(null);
    try {
      await (approve ? events.approve(id) : events.reject(id, note.trim()));
      void queryClient.invalidateQueries({ queryKey: ['approvals'] });
      void queryClient.invalidateQueries({ queryKey: ['events'] });
    } catch (err) {
      setError(errorText(t, err));
    } finally {
      setBusy(false);
    }
  };

  return (
    <div className="flex flex-col gap-3">
      <h2 className="text-lg font-semibold break-words">{e.title}</h2>
      <p className="text-sm">
        {e.end_date !== e.date ? t('events.range', { from: formatDate(asDate(e.date), i18n.language), to: formatDate(asDate(e.end_date), i18n.language) }) : formatDate(asDate(e.date), i18n.language)}
      </p>
      <Alert tone="warning">{t('events.approveHint')}</Alert>
      {e.description ? <p className="text-sm text-muted">{e.description}</p> : null}
      {e.created_by ? <p className="text-xs text-muted">{t('events.addedBy', { name: e.created_by })}</p> : null}
      {error ? <Alert tone="danger">{error}</Alert> : null}
      {e.status !== 'pending' ? <Alert tone="info">{t(`events.status.${e.status}`)}</Alert> : null}
      {e.can?.approve ? (
        <>
          <Field label={t('events.rejectNote')} hint={t('events.rejectNoteHint')}>
            {(p) => <Textarea {...p} rows={2} value={note} maxLength={300} onChange={(ev) => setNote(ev.target.value)} />}
          </Field>
          <div className="flex flex-wrap gap-2">
            <Button disabled={busy} onClick={() => void decide(true)}>
              <Check aria-hidden="true" />
              {t('events.approve')}
            </Button>
            <Button variant="outline" disabled={busy || note.trim().length < 3} onClick={() => void decide(false)}>
              <X aria-hidden="true" />
              {t('events.reject')}
            </Button>
          </div>
        </>
      ) : null}
    </div>
  );
}
