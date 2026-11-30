import type { ComponentType } from 'react';
import type { RouteObject } from 'react-router';

/** Loads each console screen only when its route is opened. */
function page<M extends Record<string, unknown>>(load: () => Promise<M>, name: keyof M & string): RouteObject['lazy'] {
  return async () => ({ Component: (await load())[name] as ComponentType });
}

/**
 * The platform console's routes (our team only). It is its own app on its
 * own address (CONSOLE_URL, locally http://127.0.0.1:5174), built from
 * frontend/console/index.html; the school app has none of these routes.
 */
export const consoleRoutes: RouteObject[] = [
  { path: '/sign-in', lazy: page(() => import('@/features/console/ConsoleAuthPages'), 'ConsoleSignInPage') },
  { path: '/enrol', lazy: page(() => import('@/features/console/ConsoleAuthPages'), 'ConsoleEnrolPage') },
  { path: '/set-password', lazy: page(() => import('@/features/console/ConsoleAuthPages'), 'ConsoleSetPasswordPage') },
  {
    path: '/',
    lazy: page(() => import('@/features/console/ConsoleLayout'), 'ConsoleLayout'),
    children: [
      { index: true, lazy: page(() => import('@/features/console/ConsoleSchoolsPages'), 'ConsoleSchoolsPage') },
      { path: 'schools/:code', lazy: page(() => import('@/features/console/ConsoleSchoolsPages'), 'ConsoleSchoolPage') },
      { path: 'alerts', lazy: page(() => import('@/features/console/ConsoleSchoolExtras'), 'ConsoleAlertsPage') },
      { path: 'audit', lazy: page(() => import('@/features/console/ConsoleSchoolsPages'), 'ConsoleAuditPage') },
      { path: 'integrations', lazy: page(() => import('@/features/console/ConsoleIntegrationsPage'), 'ConsoleIntegrationsPage') },
      { path: 'sessions', lazy: page(() => import('@/features/console/ConsoleSchoolsPages'), 'ConsoleSessionsPage') },
      { path: '*', lazy: page(() => import('@/features/console/ConsoleNotFoundPage'), 'ConsoleNotFoundPage') },
    ],
  },
];
