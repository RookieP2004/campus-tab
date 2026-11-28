import { ChevronLeft, ChevronRight } from 'lucide-react';
import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { Button } from '@/components/ui/button';
import { addDays } from './api';

/** Previous and next week, around the week that starts on `start`. */
export function WeekNav({ start, onChange }: { start: string; onChange: (date: string) => void }) {
  const { t, i18n } = useTranslation();
  const end = addDays(start, 6);
  const fmt = (d: string) => new Intl.DateTimeFormat(i18n.language, { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${d}T12:00:00Z`));

  return (
    <div className="flex flex-wrap items-center gap-2">
      <Button variant="outline" size="icon" onClick={() => onChange(addDays(start, -7))} aria-label={t('timetable.prevWeek')}>
        <ChevronLeft aria-hidden="true" />
      </Button>
      <p className="min-w-36 text-center text-sm font-medium" aria-live="polite">
        {t('timetable.weekOf', { from: fmt(start), to: fmt(end) })}
      </p>
      <Button variant="outline" size="icon" onClick={() => onChange(addDays(start, 7))} aria-label={t('timetable.nextWeek')}>
        <ChevronRight aria-hidden="true" />
      </Button>
    </div>
  );
}

/** One school day as a card: its periods in order. Two columns on wide screens, one on phones. */
export function DayCard({ title, note, children }: { title: string; note?: ReactNode; children: ReactNode }) {
  return (
    <section className="flex flex-col gap-2 rounded-card border border-border bg-surface p-4">
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h2 className="text-sm font-semibold">{title}</h2>
        {note}
      </div>
      {children}
    </section>
  );
}

export function PeriodLine({ period, starts, ends, children, tone = 'default' }: { period: number; starts: string; ends: string; children: ReactNode; tone?: 'default' | 'cover' | 'empty' }) {
  const { t } = useTranslation();

  return (
    <li className={`flex gap-3 rounded-input px-2 py-1.5 ${tone === 'cover' ? 'bg-info/10' : ''}`}>
      <div className="w-20 shrink-0 text-xs text-muted">
        <p className="font-medium text-fg">{t('timetable.periodN', { n: period })}</p>
        <p>
          {starts}–{ends}
        </p>
      </div>
      <div className={`min-w-0 flex-1 text-sm ${tone === 'empty' ? 'text-muted' : ''}`}>{children}</div>
    </li>
  );
}
