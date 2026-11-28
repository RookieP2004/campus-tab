import type { TFunction } from 'i18next';
import type { AudienceOptions, CalendarItem } from './api';

/** Who an event is for, in words: 'For the whole school', 'For Class 7, Class 8'. */
export function audienceLabel(t: TFunction, audience: CalendarItem['audience'], options?: AudienceOptions): string {
  const names = audience.values.map((v) => {
    if (audience.type === 'class') return options?.classes.find((c) => c.id === v)?.name ?? v;
    if (audience.type === 'section') return options?.sections.find((s) => s.id === v)?.label ?? v;
    if (audience.type === 'role') return t(`events.roles.${v}`);
    return v;
  });
  return audience.type === 'school' ? t('events.forSchool') : t(`events.for.${audience.type}`, { names: names.join(', ') });
}
