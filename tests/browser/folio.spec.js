const { execFileSync } = require('node:child_process');
const { expect, test } = require('@playwright/test');

function runPhp(code) {
  return execFileSync('docker', ['compose', 'exec', '-T', 'app', 'php', '-r', code], {
    cwd: process.cwd(),
    encoding: 'utf8'
  }).trim();
}

function phpString(value) {
  return JSON.stringify(value);
}

function tokenFrom(link) {
  return new URL(link).searchParams.get('token');
}

async function publicIdForTitle(page, title) {
  const row = page.locator('table.data tbody tr').filter({ hasText: title }).first();
  await expect(row).toBeVisible();
  return (await row.locator('td').first().innerText()).trim();
}

async function createDocument(page, title, body) {
  await page.goto('/admin.php');
  await page.getByLabel('Title', { exact: true }).fill(title);
  await page.getByLabel('Body', { exact: true }).fill(body);
  await page.getByRole('button', { name: 'Create document' }).click();
  await expect(page.getByText(title)).toBeVisible();
  return publicIdForTitle(page, title);
}

async function createShare(page, title, email, publishAt = '') {
  await page.goto('/admin.php');
  const row = page.locator('table.data tbody tr').filter({ hasText: title }).first();
  await row.getByRole('link', { name: /Create share/ }).click();
  await page.getByLabel('Recipient email').fill(email);
  if (publishAt !== '') {
    await page.getByLabel('Publish time').fill(publishAt);
  }
  await page.getByRole('button', { name: 'Generate link' }).click();
  const link = (await page.locator('.banner-success code').innerText()).trim();
  expect(link).toContain('/view.php?');
  return link;
}

function setSharePublishAt(token, publishAtUtc) {
  return runPhp(`
    require '/app/lib/bootstrap.php';
    $stmt = db()->prepare('UPDATE shares SET publish_at = ?, redeemed_at = NULL WHERE token = ?');
    $stmt->execute([${phpString(publishAtUtc)}, ${phpString(token)}]);
    echo $stmt->rowCount();
  `);
}

function latestShareAuditDetails() {
  return runPhp(`
    require '/app/lib/bootstrap.php';
    $row = db()->query("SELECT details FROM audit_log WHERE action = 'create' AND entity_type = 'share' ORDER BY id DESC LIMIT 1")->fetch();
    echo $row ? $row['details'] : '';
  `);
}

test.describe.serial('Folio take-home workflows', () => {
  test.beforeEach(() => {
    runPhp("require '/app/seed.php';");
  });

  test('automates the PRP verification checklist', async ({ page, context }) => {
    await page.goto('/admin.php');
    await expect(page.getByRole('heading', { name: 'Admin' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'New document' })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Documents' })).toBeVisible();

    const seededId = await publicIdForTitle(page, 'Welcome Packet');
    expect(seededId).toMatch(/^FOLIO-[A-Z0-9]+$/);

    const title = `Playwright Verification ${Date.now()}`;
    const body = `Sensitive body ${Date.now()}`;
    const publicId = await createDocument(page, title, body);
    expect(publicId).toMatch(/^FOLIO-[A-Z0-9]+$/);

    for (const query of [title.toLowerCase(), title.toUpperCase(), 'Verification']) {
      await page.goto('/admin.php');
      await page.getByLabel('Search by title', { exact: true }).fill(query);
      await page.getByRole('button', { name: 'Search' }).click();
      await expect(page.locator('table.data tbody tr').filter({ hasText: title })).toBeVisible();
      await expect(page.getByText('Welcome Packet')).toHaveCount(0);
    }

    const immediateLink = await createShare(page, title, 'immediate@example.com');
    expect(immediateLink).toContain(`id=${encodeURIComponent(publicId)}`);
    expect(new URL(immediateLink).searchParams.get('token')).toMatch(/^[a-f0-9]{32}$/);

    const immediatePage = await context.newPage();
    await immediatePage.goto(immediateLink);
    await expect(immediatePage.getByText(body)).toBeVisible();

    const futureTitle = `Future Share ${Date.now()}`;
    const futureBody = `Future body ${Date.now()}`;
    const futureEmail = 'future@example.com';
    const futurePublicId = await createDocument(page, futureTitle, futureBody);
    const futureLink = await createShare(page, futureTitle, futureEmail, '2099-01-01T09:00');
    const futureResponse = await page.goto(futureLink);
    expect(futureResponse.status()).toBe(403);
    await expect(page.getByText('Document not available yet')).toBeVisible();
    await expect(page.getByText(futureBody)).toHaveCount(0);
    await expect(page.getByText(futureTitle)).toHaveCount(0);
    await expect(page.getByText(futureEmail)).toHaveCount(0);
    await expect(page.getByText(futurePublicId)).toHaveCount(0);

    const tokenOnlyTitle = `Token Only ${Date.now()}`;
    const tokenOnlyBody = `Token-only body ${Date.now()}`;
    await createDocument(page, tokenOnlyTitle, tokenOnlyBody);
    const tokenOnlyFullLink = await createShare(page, tokenOnlyTitle, 'token-only@example.com');
    const tokenOnlyUrl = new URL(tokenOnlyFullLink);
    const tokenOnlyLink = `${tokenOnlyUrl.origin}${tokenOnlyUrl.pathname}?token=${tokenOnlyUrl.searchParams.get('token')}`;
    await page.goto(tokenOnlyLink);
    await expect(page.getByText(tokenOnlyBody)).toBeVisible();

    const auditTitle = `Audit Token ${Date.now()}`;
    await createDocument(page, auditTitle, 'Audit body');
    const auditLink = await createShare(page, auditTitle, 'audit-browser@example.com');
    const auditToken = tokenFrom(auditLink);
    expect(latestShareAuditDetails()).not.toContain(auditToken);

    const onceTitle = `One Time ${Date.now()}`;
    const onceBody = `One-time body ${Date.now()}`;
    await createDocument(page, onceTitle, onceBody);
    const onceLink = await createShare(page, onceTitle, 'once@example.com');
    await page.goto(onceLink);
    await expect(page.getByText(onceBody)).toBeVisible();
    await page.goto(onceLink);
    await expect(page.getByText(onceBody)).toHaveCount(0);
    await expect(page.getByRole('heading', { name: 'Share link unavailable' })).toBeVisible();

    const scheduledTitle = `Scheduled Consume ${Date.now()}`;
    const scheduledBody = `Scheduled body ${Date.now()}`;
    await createDocument(page, scheduledTitle, scheduledBody);
    const scheduledLink = await createShare(page, scheduledTitle, 'scheduled@example.com', '2099-01-02T09:00');
    const scheduledToken = tokenFrom(scheduledLink);
    const scheduledBlocked = await page.goto(scheduledLink);
    expect(scheduledBlocked.status()).toBe(403);
    expect(setSharePublishAt(scheduledToken, '2000-01-01 00:00:00')).toBe('1');
    await page.goto(scheduledLink);
    await expect(page.getByText(scheduledBody)).toBeVisible();
  });
});
