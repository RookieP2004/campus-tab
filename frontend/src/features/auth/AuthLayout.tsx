import type { ReactNode } from 'react';
import { SchoolBadge } from '@/features/shell/SchoolCard';
import { AuthFrame } from '@/shared/AuthFrame';
import type { PublicConfig } from './api';

/**
 * The school app's screens before sign-in: the shared frame, with the
 * school's accent colour, logo and name once a school is chosen.
 */
export function AuthLayout({
  school,
  title,
  subtitle,
  children,
  wide = false,
}: {
  school?: PublicConfig | null;
  title: ReactNode;
  subtitle?: ReactNode;
  children: ReactNode;
  wide?: boolean;
}) {
  return (
    <AuthFrame accent={school?.accent} badge={school ? <SchoolBadge config={school} compact /> : null} title={title} subtitle={subtitle} wide={wide}>
      {children}
    </AuthFrame>
  );
}
