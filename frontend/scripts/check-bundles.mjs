#!/usr/bin/env node
/**
 * Proves the school app and the platform console are two separate builds:
 * neither contains the other's code.
 *
 * Reads build-reports/school.json and build-reports/console.json (written
 * by the moduleReport plugin in vite.shared.ts during each build: every
 * source file that ended up in the output) and the built files themselves.
 *
 *   npm run build -w @campus-tab/frontend
 *   npm run build:console -w @campus-tab/frontend
 *   npm run check:bundles -w @campus-tab/frontend     exit 1 on any leak
 *
 * Shared by both (allowed in either): src/shared, src/components, src/lib,
 * src/stores, src/i18n, src/theme, src/styles, src/app/Providers.tsx,
 * src/app/queryClient.ts, src/locales/<code>/common.json, packages/*.
 */
import { existsSync, readdirSync, readFileSync, statSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const frontend = join(dirname(fileURLToPath(import.meta.url)), '..');

/** Console code: never in the school app (nor in the phone and desktop apps, built from it). */
const CONSOLE_ONLY = [/^console\//, /^src\/console\//, /^src\/features\/console\//, /^src\/locales\/[^/]+\/console\.json$/];

/** School code: never in the console. Everything under src/features/ except the console's own folder. */
const SCHOOL_ONLY = [/^index\.html$/, /^src\/main\.tsx$/, /^src\/app\/routes\.tsx$/, /^src\/features\/(?!console\/)/, /^src\/lib\/native/];

/** Text that only console code sends or shows: the platform API and the console's own words. */
const CONSOLE_TEXT = ['/platform/', 'Platform console'];

const apps = {
  school: { out: 'dist', mustHave: 'src/app/routes.tsx', forbidden: CONSOLE_ONLY, text: CONSOLE_TEXT },
  console: { out: 'dist-console', mustHave: 'src/console/main.tsx', forbidden: SCHOOL_ONLY, text: [] },
};

const problems = [];

function filesUnder(dir) {
  return readdirSync(dir).flatMap((name) => {
    const path = join(dir, name);
    return statSync(path).isDirectory() ? filesUnder(path) : [path];
  });
}

for (const [app, rule] of Object.entries(apps)) {
  const reportPath = join(frontend, 'build-reports', `${app}.json`);
  const outDir = join(frontend, rule.out);
  if (!existsSync(reportPath) || !existsSync(join(outDir, 'index.html'))) {
    problems.push(`${app}: no build found. Run "npm run build" and "npm run build:console" first.`);
    continue;
  }

  const report = JSON.parse(readFileSync(reportPath, 'utf8'));
  // An empty or stale report must not pass silently.
  if (!report.modules.includes(rule.mustHave)) problems.push(`${app}: the build report does not list ${rule.mustHave}; rebuild.`);

  for (const module of report.modules) {
    if (rule.forbidden.some((pattern) => pattern.test(module))) problems.push(`${app}: contains ${module}`);
  }

  for (const file of filesUnder(outDir).filter((f) => /\.(js|html|json)$/.test(f))) {
    const text = readFileSync(file, 'utf8');
    for (const needle of rule.text) {
      if (text.includes(needle)) problems.push(`${app}: ${file.slice(frontend.length + 1)} contains the text "${needle}"`);
    }
  }
}

if (problems.length > 0) {
  console.error('The school app and the console must not contain each other\'s code:');
  for (const problem of problems) console.error(`  - ${problem}`);
  process.exit(1);
}

console.log('Bundles are separate: no console code in dist/, no school code in dist-console/.');
