import { test, expect, type Page } from '@playwright/test';

async function login(page: Page, name: string) {
    await page.goto('/login');
    await page.getByLabel('姓名', { exact: true }).fill('Activity ' + name);
    await page.getByLabel('出生日期').fill('1990-02-03');
    await page
        .getByLabel('密码', { exact: true })
        .fill('member-browser-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/member$/);
}

test('separate Customer sessions cannot read foreign trips financial summaries notifications or archived participation', async ({
    browser,
}) => {
    const owner = await browser.newContext();
    const other = await browser.newContext();
    try {
        const b = await owner.newPage();
        const a = await other.newPage();
        await login(b, 'History');
        await login(a, 'Normal');
        const targets: string[] = [];
        for (const [listing, pattern] of [
            ['/member/trips', /\/member\/trips\/[0-9a-f-]+$/],
            ['/member/notifications', /\/member\/notifications\/[0-9a-f-]+$/],
            [
                '/member/activities?group=history',
                /\/member\/activities\/[0-9a-f-]+$/,
            ],
        ] as const) {
            await b.goto(listing);
            const links = await b
                .locator('a')
                .evaluateAll((nodes) =>
                    nodes.map((node) => node.getAttribute('href') ?? ''),
                );
            const target = links.find((link) => pattern.test(link));
            expect(target).toBeTruthy();
            targets.push(target!);
            expect((await a.goto(target!))!.status()).toBe(404);
            expect((await b.request.get(target!)).status()).toBe(200);
        }
        await a.goto('/member/trips');
        for (const target of targets)
            await expect(a.locator(`a[href="${target}"]`)).toHaveCount(0);
    } finally {
        await owner.close();
        await other.close();
    }
});

test('Member browser is refused Admin financial travel and inbox entry with real session and CSRF', async ({
    page,
}) => {
    await login(page, 'Normal');
    for (const path of [
        '/admin/bookings',
        '/admin/departures',
        '/admin/inbox',
    ]) {
        expect((await page.goto(path))!.status()).toBe(403);
    }
    const cookie = (await page.context().cookies()).find(
        (c) => c.name === 'XSRF-TOKEN',
    );
    expect(cookie).toBeTruthy();
    const denied = await page.request.post('/admin/activities', {
        headers: { 'X-XSRF-TOKEN': decodeURIComponent(cookie!.value) },
        data: { title: 'Unauthorized activity' },
    });
    expect(denied.status()).toBe(403);
    await page.goto('/member/activities');
    await expect(
        page.getByText('Unauthorized activity', { exact: true }),
    ).toHaveCount(0);
});
