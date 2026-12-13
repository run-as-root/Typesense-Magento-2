import { defineConfig, devices } from '@playwright/test';

import { ADMIN_URL, AUTH_FILE, BASE_URL } from './env';

const HYVA_AVAILABLE = !!process.env.HYVA_AVAILABLE;

const projects: any[] = [
  {
    name: 'admin-auth',
    testDir: './fixtures',
    testMatch: /auth\.setup\.ts/,
    // Must use the same device/user-agent profile as the dependent "admin" project below.
    // Magento's session validator (web/session/use_http_user_agent, enabled by default) ties the
    // admin session cookie to the user agent that created it — without this, the "admin" project's
    // devices['Desktop Chrome'] context presents a different UA than this setup project's browser
    // default, and Magento invalidates the session on the very first navigation, bouncing every
    // admin test back to the login screen regardless of which URL it requested.
    use: { ...devices['Desktop Chrome'] },
  },
  {
    name: 'admin',
    // All workers would share a single admin session and consume each other's flash messages.
    workers: 1,
    testDir: './tests/admin',
    dependencies: ['admin-auth'],
    use: {
      ...devices['Desktop Chrome'],
      storageState: AUTH_FILE,
      baseURL: ADMIN_URL,
    },
  },
];

// Frontend tests require Hyva theme (Alpine.js components)
// Skip in CI unless HYVA_AVAILABLE=true is set
if (HYVA_AVAILABLE || !process.env.CI) {
  projects.push({
    name: 'frontend',
    testDir: './tests/frontend',
    use: { ...devices['Desktop Chrome'] },
  });
}

export default defineConfig({
  testDir: './tests',
  // CI only: starts Typesense next to the check-extension job's store and configures the module.
  globalSetup: './global-setup.ts',
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  workers: process.env.CI ? 2 : undefined,
  reporter: [
    ['html', { open: 'never' }],
    ['list'],
  ],
  timeout: 60_000,
  expect: {
    timeout: 10_000,
  },
  use: {
    baseURL: BASE_URL,
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
    ignoreHTTPSErrors: true,
    navigationTimeout: 30_000,
  },
  projects,
});
