import { addDays } from './api';

/** A known Monday, to turn an ISO weekday number into a name. */
const MONDAY = '2026-11-30';

export function weekdayName(day: number, language: string, style: 'long' | 'short' = 'long'): string {
  return new Intl.DateTimeFormat(language, { weekday: style, timeZone: 'UTC' }).format(new Date(`${addDays(MONDAY, day - 1)}T12:00:00Z`));
}

export function dayLabel(date: string, language: string): string {
  return new Intl.DateTimeFormat(language, { weekday: 'long', day: 'numeric', month: 'short', timeZone: 'UTC' }).format(new Date(`${date}T12:00:00Z`));
}
