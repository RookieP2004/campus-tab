import type { ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import { BrandLockup } from '@/components/brand/BrandLockup';
import { LanguagePicker } from './LanguagePicker';
import { ThemePicker } from './ThemePicker';

/**
 * The frame of every screen before sign-in, in the school app and the
 * console. Brand stack top-left (our logo and name, then `badge`, e.g. the
 * school), theme and language pickers top-right. One column on phones,
 * centred card on desktop.
 */
export function AuthFrame({
  accent,
  badge,
  title,
  subtitle,
  children,
  wide = false,
}: {
  /** A thin coloured bar along the top (the school's accent colour). */
  accent?: string | null;
  badge?: ReactNode;
  title: ReactNode;
  subtitle?: ReactNode;
  children: ReactNode;
  wide?: boolean;
}) {
  const { t } = useTranslation();

  return (
    <div className="flex min-h-dvh flex-col bg-bg text-fg">
      {accent ? <div aria-hidden="true" className="h-1 w-full" style={{ backgroundColor: accent }} /> : null}
      <a
        href="#main"
        className="sr-only focus:not-sr-only focus:fixed focus:start-4 focus:top-4 focus:z-50 focus:rounded-input focus:bg-surface focus:px-4 focus:py-2"
      >
        {t('a11y.skipToContent')}
      </a>
      <header className="flex flex-wrap items-start justify-between gap-3 px-4 pt-4 sm:px-6 sm:pt-5">
        <div className="flex min-w-0 flex-col gap-2.5" data-testid="brand-stack">
          <BrandLockup size="compact" className="sm:hidden" />
          <BrandLockup className="hidden sm:flex" />
          {badge}
        </div>
        <div className="flex items-center gap-2">
          <LanguagePicker />
          <ThemePicker />
        </div>
      </header>
      <main id="main" className="flex flex-1 items-start justify-center px-4 py-8 sm:items-center sm:px-6">
        <div className={wide ? 'w-full max-w-2xl' : 'w-full max-w-md'}>
          <div className="rounded-card border border-border bg-surface p-5 shadow-sm sm:p-8">
            <h1 className="text-2xl font-semibold tracking-tight">{title}</h1>
            {subtitle ? <p className="mt-2 text-sm text-muted">{subtitle}</p> : null}
            <div className="mt-6">{children}</div>
          </div>
        </div>
      </main>
    </div>
  );
}
