import { mkdirSync, writeFileSync } from 'node:fs';
import { relative, sep } from 'node:path';
import { fileURLToPath, URL } from 'node:url';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import type { Plugin, UserConfig } from 'vite';

/**
 * What the two front-end apps share: the school app (vite.config.ts,
 * index.html, port 5173) and the platform console (vite.console.config.ts,
 * console/index.html, port 5174). Each is its own build with its own
 * output folder; scripts/check-bundles.mjs proves neither contains the
 * other's code.
 */
export const frontendDir = fileURLToPath(new URL('.', import.meta.url));
const reportsDir = fileURLToPath(new URL('./build-reports', import.meta.url));

/**
 * Writes build-reports/<app>.json after every build: each source file that
 * ended up in the output, relative to frontend/. Kept outside the output
 * folder, so it is never deployed.
 */
export function moduleReport(app: 'school' | 'console'): Plugin {
  return {
    name: 'campus-tab-module-report',
    apply: 'build',
    generateBundle(_options, bundle) {
      const modules = new Set<string>();
      for (const file of Object.values(bundle)) {
        if (file.type !== 'chunk') continue;
        for (const id of file.moduleIds) {
          if (id.startsWith('\0')) continue;
          modules.add(relative(frontendDir, id.split('?')[0]!).split(sep).join('/'));
        }
      }
      mkdirSync(reportsDir, { recursive: true });
      writeFileSync(`${reportsDir}/${app}.json`, `${JSON.stringify({ app, files: Object.keys(bundle).sort(), modules: [...modules].sort() }, null, 2)}\n`);
    },
  };
}

/** The settings both apps use; each config adds its own entry, port and output. */
export function sharedConfig(port: number): UserConfig {
  const usePolling = process.env.VITE_USE_POLLING === 'true';
  const api = process.env.VITE_API_PROXY_TARGET ?? 'http://127.0.0.1:8000';

  return {
    plugins: [react(), tailwindcss()],
    // Tailwind runs through its Vite plugin, so no PostCSS config is needed.
    // An empty inline config stops Vite from searching for postcss.config.*
    // in the folders above the project (a stray D:\postcss.config.mjs once
    // broke the CSS of the no-Docker setup).
    css: { postcss: {} },
    // Logo and favicon are served straight from packages/ui/assets/.
    publicDir: fileURLToPath(new URL('../packages/ui/assets', import.meta.url)),
    // VITE_* settings come from frontend/.env for both apps.
    envDir: frontendDir,
    resolve: {
      alias: {
        '@': fileURLToPath(new URL('./src', import.meta.url)),
      },
    },
    server: {
      host: '0.0.0.0',
      port,
      strictPort: true,
      // Docker on Windows does not forward file-change events from the D:
      // drive into the container, so watch by polling.
      watch: usePolling ? { usePolling: true, interval: 300 } : undefined,
      hmr: { host: '127.0.0.1', clientPort: port },
      proxy: {
        // Same-origin API calls: the browser talks to 127.0.0.1:<port> and
        // Vite forwards /api and /sanctum to the api container.
        '/api': { target: api, changeOrigin: false },
        '/sanctum': { target: api, changeOrigin: false },
      },
    },
  };
}
