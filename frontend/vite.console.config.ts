import { join } from 'node:path';
import { defineConfig, mergeConfig, type Plugin } from 'vite';
import { frontendDir, moduleReport, sharedConfig } from './vite.shared';

/**
 * The dev server's root is frontend/console/, but the start file lives in
 * frontend/src/. The page asks for /src/console/main.tsx; serve /src/* from
 * frontend/src/ (the build resolves the same file from the page's
 * ../src/console/main.tsx by itself).
 */
function serveSource(): Plugin {
  const base = `/@fs/${frontendDir.replace(/\\/g, '/').replace(/^\/+/, '').replace(/\/?$/, '/')}`;

  return {
    name: 'campus-tab-console-source',
    apply: 'serve',
    transformIndexHtml: {
      order: 'pre',
      handler: (html) => html.replaceAll('src="../src/', `src="${base}src/`),
    },
    configureServer(server) {
      server.middlewares.use((req, _res, next) => {
        if (req.url?.startsWith('/src/')) req.url = base + req.url.slice(1);
        next();
      });
    },
  };
}

/**
 * The platform console (our team only): its own app on its own address.
 * Page console/index.html, start file src/console/main.tsx, port 5174,
 * output dist-console/. Web only: the Android, iOS, Windows and macOS
 * apps are built from dist/ (the school app) and never include it.
 *
 *   npm run dev:console -w @campus-tab/frontend
 *   npm run build:console -w @campus-tab/frontend
 */
export default mergeConfig(sharedConfig(5174), defineConfig({
  root: join(frontendDir, 'console'),
  plugins: [serveSource(), moduleReport('console')],
  build: {
    outDir: join(frontendDir, 'dist-console'),
    emptyOutDir: true,
  },
  preview: {
    host: '0.0.0.0',
    port: 4174,
  },
}));
