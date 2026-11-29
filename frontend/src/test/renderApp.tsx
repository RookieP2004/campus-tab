import { QueryClient } from '@tanstack/react-query';
import { render, screen, waitFor } from '@testing-library/react';
import { createMemoryRouter, type RouteObject, RouterProvider } from 'react-router';
import { Providers } from '@/app/Providers';
import { routes } from '@/app/routes';
import { consoleRoutes } from '@/console/routes';
import { i18nReady } from '@/i18n';
import { useSessionState } from '@/stores/session';
import { fakeApi } from './setup';

const PUBLIC = ['/school', '/sign-in', '/password', '/activate', '/mfa'];

/**
 * Renders the whole school app at `path` with a fresh query cache. For a
 * signed-in screen it waits until the shell has loaded GET /me.
 */
export async function renderApp(path = '/', appRoutes: RouteObject[] = routes) {
  await i18nReady;
  useSessionState.setState({ ended: false, reason: null });
  const router = createMemoryRouter(appRoutes, { initialEntries: [path] });
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } });

  const result = render(
    <Providers queryClient={queryClient}>
      <RouterProvider router={router} />
    </Providers>,
  );

  // Routes load lazily: wait until the first screen's code has arrived.
  // The first test in a file also waits for the page's code to compile.
  await waitFor(() => expect(router.state.initialized).toBe(true), { timeout: 10_000 });

  if (appRoutes === routes && fakeApi.me && !PUBLIC.some((p) => path.startsWith(p))) await screen.findByTestId('signed-in-name', {}, { timeout: 10_000 });

  return Object.assign(result, { router, queryClient });
}

/** Renders the platform console (its own app) at `path`. */
export function renderConsole(path = '/') {
  return renderApp(path, consoleRoutes);
}
