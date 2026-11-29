/// <reference types="vitest/config" />
import { defineConfig, mergeConfig, type Plugin } from 'vite';
import { moduleReport, sharedConfig } from './vite.shared';

/**
 * The school app: index.html, port 5173, output dist/ (also what the
 * Android, iOS, Windows and macOS apps are built from). The platform
 * console is a separate build (vite.console.config.ts).
 *
 * The browser always opens the app at http://127.0.0.1:5173 (never
 * "localhost"), so sign-in cookies stay on one host.
 */

/**
 * The dev server would otherwise serve frontend/console/ (the console's
 * page) and the console's source files. Here a visit to /console is just
 * an unknown address: the school page loads and its router answers "page
 * not found"; console files are a plain 404. The production build never
 * contains them (scripts/check-bundles.mjs).
 */
function hideConsole(): Plugin {
  return {
    name: 'campus-tab-hide-console',
    apply: 'serve',
    configureServer(server) {
      server.middlewares.use((req, res, next) => {
        const path = (req.url ?? '').split('?')[0] ?? '';
        if (/^\/console(\/[^.]*|\/index\.html)?$/.test(path)) {
          req.url = '/';
        } else if (/^\/(console\/|src\/console\/|src\/features\/console\/|src\/locales\/[^/]+\/console\.json)/.test(path)) {
          res.statusCode = 404;
          res.end();
          return;
        }
        next();
      });
    },
  };
}

export default mergeConfig(sharedConfig(5173), defineConfig({
  plugins: [hideConsole(), moduleReport('school')],
  preview: {
    host: '0.0.0.0',
    port: 4173,
  },
  test: {
    environment: 'jsdom',
    globals: true,
    setupFiles: ['./src/test/setup.ts'],
    css: false,
    // Fixed worker count and a longer timeout so the default run also passes on
    // slower machines and CI runners (the default workers made a few UI tests
    // pass the 5-second limit on a busy laptop).
    maxWorkers: 2,
    testTimeout: 15_000,
  },
}));
