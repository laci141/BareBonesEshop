// @ts-check
// Cookieless analytics (config cookieless_analytics) under the shop's real CSP, which only a browser enforces: the script
// loads and reports the visit without a cookie choice, and its origin stays blocked while the setting is off.
const { test, expect } = require('./support');

const FIXTURE = '/tests/e2e/analytics-fixture.php';
const STATS = 'https://stats.example';

/** Stands in for the analytics server; returns the visits it received. */
async function stubStats(page) {
  const visits = [];
  await page.route(`${STATS}/**`, async (route) => {
    if (route.request().url() === `${STATS}/script.js`) {
      await route.fulfill({
        contentType: 'application/javascript',
        body: `(function(){var id=document.currentScript.dataset.websiteId;fetch('${STATS}/api/send',{method:'POST',body:JSON.stringify({website:id,url:location.href})});})();`,
      });
      return;
    }
    visits.push(JSON.parse(route.request().postData() || '{}'));
    await route.fulfill({ status: 200, headers: { 'Access-Control-Allow-Origin': '*' }, contentType: 'application/json', body: '{}' });
  });
  return visits;
}

test('cookieless analytics: the visit is reported without a cookie choice', async ({ page, context }) => {
  const visits = await stubStats(page);
  await page.goto(`${FIXTURE}?analytics=on`);
  await expect.poll(() => visits.length, { message: 'the CSP lets the script load and report' }).toBe(1);
  expect(visits[0].website).toBe('e2e-website');
  expect((await context.cookies()).map(cookie => cookie.name), 'no consent was given').not.toContain('cc_v1');
});

test('cookieless analytics: a page opened by a secret link is not reported', async ({ page }) => {
  const visits = await stubStats(page);
  await page.goto(`${FIXTURE}?analytics=on&confirmation_token=e2e-secret`);
  await page.waitForLoadState('networkidle');
  await expect(page.locator('script[data-website-id]')).toHaveCount(0);
  expect(visits).toEqual([]);
});

test('cookieless analytics: its origin is blocked while the setting is off', async ({ page, cspViolations }, testInfo) => {
  testInfo.annotations.push({ type: 'csp-violation-expected', description: 'a script of the unconfigured origin must be blocked' });
  const visits = await stubStats(page);
  await page.goto(FIXTURE);
  await expect(page.locator('script[data-website-id]')).toHaveCount(0);
  await page.evaluate((src) => {
    const script = document.createElement('script');
    script.src = src;
    document.head.append(script);
  }, `${STATS}/script.js`);
  await expect.poll(() => cspViolations.filter(v => /script-src/i.test(v)).length).toBeGreaterThan(0);
  expect(visits).toEqual([]);
});
