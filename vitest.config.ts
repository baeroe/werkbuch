import path from 'node:path';
import { defineConfig } from 'vitest/config';
import { fsModuleCacheFollowsDependencies } from './scripts/dependency-layout.mjs';

export default defineConfig({
  resolve: { alias: { '@': path.resolve(import.meta.dirname, 'resources/js') } },
  // the cached modules import the pnpm folders they were resolved to: a relinked node_modules needs other cache keys
  plugins: [fsModuleCacheFollowsDependencies(import.meta.dirname)],
  test: {
    environment: 'jsdom',
    setupFiles: ['./resources/js/test/setup.ts'],
    // room for the longer waits of resources/js/test/setup.ts on a slow CI runner
    testTimeout: 20_000,
    // CSS is handed over as empty text, except a file a test reads as text with `?raw` (the colour tokens)
    css: { include: [/\/tokens\.css\?raw$/] },
    include: ['resources/js/**/*.test.{ts,tsx}', 'scripts/**/*.test.mjs'],
    coverage: {
      provider: 'istanbul',
      reporter: ['json', 'text-summary'],
      reportsDirectory: 'coverage/unit',
      include: ['resources/js/**/*.{ts,tsx}'],
      exclude: ['resources/js/**/*.test.{ts,tsx}', 'resources/js/test/**', 'resources/js/**/*.d.ts', 'resources/js/types.ts'],
      // one entry per folder, added by the task that creates the folder (plan "Abdeckung über die Tasks")
      thresholds: {
        'resources/js/lib/**': { lines: 100 },
        'resources/js/api/**': { lines: 100 },
        'resources/js/hooks/**': { lines: 100 },
        'resources/js/components/ui/**': { lines: 100 },
        'resources/js/store/**': { lines: 100 },
        'resources/js/domain/**': { lines: 100 },
        'resources/js/editor/**': { lines: 100 },
        'resources/js/components/fields/**': { lines: 100 },
        'resources/js/components/items/**': { lines: 100 },
        'resources/js/features/palette/**': { lines: 100 },
        'resources/js/features/item-detail/**': { lines: 100 },
        'resources/js/features/create-item/**': { lines: 100 },
        'resources/js/features/items/**': { lines: 100 },
        // from the task whose screens use the frame on (P30)
        'resources/js/features/settings/frame/**': { lines: 100 },
        'resources/js/features/settings/catalog/**': { lines: 100 },
        'resources/js/features/settings/org/catalogs/**': { lines: 100 },
        'resources/js/features/settings/org/types/**': { lines: 100 },
        'resources/js/features/settings/org/properties/**': { lines: 100 },
        'resources/js/features/settings/org/workflows/**': { lines: 100 },
        'resources/js/features/settings/org/system/**': { lines: 100 },
        'resources/js/features/settings/org/webhooks/**': { lines: 100 },
        'resources/js/features/settings/org/runners/**': { lines: 100 },
        'resources/js/features/settings/org/github/**': { lines: 100 },
        'resources/js/features/settings/org/bots/**': { lines: 100 },
        'resources/js/features/settings/org/agents/**': { lines: 100 },
        'resources/js/features/settings/org/automations/**': { lines: 100 },
        'resources/js/features/settings/org/mcp-servers/**': { lines: 100 },
        'resources/js/features/settings/org/skills/**': { lines: 100 },
        'resources/js/features/settings/agents/**': { lines: 100 },
        'resources/js/features/settings/org/*.{ts,tsx}': { lines: 100 },
        'resources/js/features/settings/project/**': { lines: 100 },
        'resources/js/features/projects/**': { lines: 100 },
        'resources/js/features/favorites/**': { lines: 100 },
        'resources/js/features/views/**': { lines: 100 },
        'resources/js/features/inbox/**': { lines: 100 },
        'resources/js/features/wiki/**': { lines: 100 },
        'resources/js/features/templates/**': { lines: 100 },
        'resources/js/features/questions/**': { lines: 100 },
        'resources/js/features/dashboard/**': { lines: 100 },
        'resources/js/features/settings/personal/notifications/**': { lines: 100 },
        // the sidebar's sections (K22: the rest of shell/ is not at 100 % in Vitest yet)
        'resources/js/shell/sidebar/**': { lines: 100 },
      },
    },
  },
});
