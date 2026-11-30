import { test, expect } from '@playwright/test';
import type { Page } from '@playwright/test';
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
async function open(page: Page, title: string) {
    await page.goto('/member/activities');
    await page
        .getByRole('heading', { name: title, exact: true })
        .locator('..')
        .getByRole('link', { name: '查看活动详情' })
        .click();
    await expect(page).toHaveURL(/\/member\/activities\/[0-9a-f-]+$/);
}
async function confirm(page: Page) {
    await page
        .getByRole('button', { name: '确认我的报名', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByText('您已确认报名。确认记录已保存。', { exact: true }),
    ).toBeVisible();
}
async function intent(page: Page) {
    const version = await page.evaluate(
        () =>
            JSON.parse(
                document.querySelector('script[data-page="app"]')!.textContent!,
            ).version as string,
    );
    const r = await page.request.get(page.url(), {
        headers: {
            'X-Inertia': 'true',
            'X-Requested-With': 'XMLHttpRequest',
            'X-Inertia-Version': version,
        },
    });
    expect(r.status()).toBe(200);
    const key = (await r.json()).props.operation_key;
    expect(key).toEqual(expect.stringMatching(/^[0-9a-f-]{36}$/));
    return key as string;
}
async function submit(page: Page, key: string) {
    const cookie = (await page.context().cookies()).find(
        (c) => c.name === 'XSRF-TOKEN',
    );
    return page.request.post(page.url() + '/confirm', {
        headers: { 'X-XSRF-TOKEN': decodeURIComponent(cookie!.value) },
        data: { operation_key: key },
        maxRedirects: 0,
    });
}
test('VIP self-confirmation refreshes own history and inbox and recovers replay', async ({
    page,
}) => {
    await login(page, 'VIP One');
    await open(page, 'VIP registration');
    const key = await intent(page);
    await confirm(page);
    expect((await submit(page, key)).status()).toBe(303);
    await page.reload();
    await expect(page.getByText('剩余名额：0 / 1')).toBeVisible();
    await page
        .getByRole('link', { name: '查看我的活动记录', exact: true })
        .click();
    await expect(
        page.getByText('我的记录：已确认', { exact: true }),
    ).toBeVisible();
    await page.goto('/member/notifications');
    await expect(page.getByText('活动确认记录', { exact: true })).toBeVisible();
});
test('Normal member can read but cannot confirm even with a valid form intent', async ({
    page,
}) => {
    await login(page, 'Normal');
    await open(page, 'Normal preview');
    await expect(
        page.getByText('此活动仅限当前符合资格的 VIP 会员报名。', {
            exact: true,
        }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: '确认我的报名' }),
    ).toHaveCount(0);
    expect((await submit(page, await intent(page))).status()).toBe(303);
    await page.reload();
    await expect(
        page.getByText('我的记录：已确认', { exact: true }),
    ).toHaveCount(0);
    await expect(page.getByText('剩余名额：1 / 1')).toBeVisible();
});
test('two VIP sessions submit for the last place and only one is confirmed', async ({
    browser,
}) => {
    const contexts = await Promise.all([
        browser.newContext(),
        browser.newContext(),
    ]);
    const pages = await Promise.all(contexts.map((c) => c.newPage()));
    try {
        await Promise.all(
            pages.map((p, i) => login(p, i ? 'VIP Two' : 'VIP One')),
        );
        await Promise.all(pages.map((p) => open(p, 'Last seat')));
        const keys = await Promise.all(pages.map(intent));
        await Promise.all(pages.map((p, i) => submit(p, keys[i])));
        await Promise.all(pages.map((p) => p.reload()));
        let confirmed = 0;
        for (const p of pages) {
            confirmed += await p
                .getByText('您已确认报名。确认记录已保存。', { exact: true })
                .count();
            await expect(p.getByText('剩余名额：0 / 1')).toBeVisible();
        }
        expect(confirmed).toBe(1);
    } finally {
        await Promise.all(contexts.map((c) => c.close()));
    }
});
test('archived own history remains visible without Customer cancellation or foreign data', async ({
    page,
}) => {
    await login(page, 'History');
    await page.goto('/member/activities?group=history');
    await page.getByRole('link', { name: '查看活动详情' }).click();
    await expect(page.getByText('已归档', { exact: true })).toBeVisible();
    await expect(
        page.getByText('我的记录：已确认', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('如需取消报名，请联系工作人员。', { exact: true }),
    ).toBeVisible();
    await expect(page.getByRole('button', { name: /取消报名/ })).toHaveCount(0);
    await expect(
        page.getByRole('button', { name: '确认我的报名' }),
    ).toHaveCount(0);
    await expect(page.getByText('PRIVATE')).toHaveCount(0);
});
test('mobile start-only activity has accessible confirmation and clear success', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await login(page, 'Mobile');
    await open(page, 'Mobile start only');
    await expect(page.locator('time')).toHaveCount(1);
    await confirm(page);
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBeTruthy();
    await page.screenshot({
        path: test.info().outputPath('member-activity-mobile.png'),
        fullPage: true,
    });
});
