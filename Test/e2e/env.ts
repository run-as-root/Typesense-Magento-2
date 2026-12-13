// One place for every URL and credential the suite reads.
// CI (graycoreio/github-actions-magento2 check-extension, job "e2e-test") sets PLAYWRIGHT_BASE_URL and
// MAGENTO_ADMIN_*; the older BASE_URL/ADMIN_* names and the defaults below serve a local Warden store.
const trimSlash = (url: string) => url.replace(/\/+$/, '');

export const BASE_URL = trimSlash(
  process.env.PLAYWRIGHT_BASE_URL || process.env.BASE_URL || 'https://app.mage-os-typesense.test',
);

// Must be the admin frontName root without a trailing "admin/" segment: Playwright resolves a
// relative goto() path against this baseURL by simple path concatenation, so an extra "admin/"
// would land every admin page object one directory too deep, and a leading-slash goto() path
// resolves against the origin root regardless of this value.
export const ADMIN_URL =
  process.env.ADMIN_URL || `${BASE_URL}/${process.env.MAGENTO_ADMIN_FRONTNAME || 'backend'}/`;

export const ADMIN_USER = process.env.MAGENTO_ADMIN_USER || process.env.ADMIN_USER || 'david';
export const ADMIN_PASSWORD = process.env.MAGENTO_ADMIN_PASSWORD || process.env.ADMIN_PASSWORD || 'Admin12345!';

export const AUTH_FILE = process.env.PLAYWRIGHT_AUTH_FILE || `${__dirname}/.auth/admin.json`;
