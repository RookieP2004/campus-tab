// First: the console's strings join the language files before i18n loads them.
import './locales';
import '@fontsource-variable/inter';
import '@fontsource-variable/noto-sans-devanagari';
import '@/styles/index.css';
import { StrictMode } from 'react';
import { createRoot } from 'react-dom/client';
import { createBrowserRouter, RouterProvider } from 'react-router';
import { Providers } from '@/app/Providers';
import { i18nReady } from '@/i18n';
import { consoleRoutes } from './routes';

/**
 * The platform console's start file (frontend/console/index.html). A web
 * app only: the Android, iOS, Windows and macOS apps are built from the
 * school app (frontend/index.html) and never include this.
 */
const router = createBrowserRouter(consoleRoutes);
const root = document.getElementById('root');

if (!root) {
  throw new Error('Missing #root element in console/index.html');
}

void i18nReady.then(() => {
  createRoot(root).render(
    <StrictMode>
      <Providers>
        <RouterProvider router={router} />
      </Providers>
    </StrictMode>,
  );
});
