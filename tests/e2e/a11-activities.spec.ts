import { test, expect } from '@playwright/test';
import type { Page } from '@playwright/test';
async function confirm(page: Page, title: string) {
    await page
        .getByRole('button', { name: '核对并' + title, exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
}
async function setup(page: Page, n: number) {
    await page.goto('/admin/login');
    await page.getByLabel('操作员邮箱').fill('a6-browser@example.test');
    await page
        .getByLabel('密码', { exact: true })
        .fill('a6-browser-fixture-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await page.getByRole('link', { name: 'VIP 活动管理', exact: true }).click();
    await page.getByRole('link', { name: '创建活动', exact: true }).click();
    await page.getByLabel('活动名称').fill('Activity Browser ' + n);
    await page
        .getByLabel('开始时间（奥克兰）', { exact: true })
        .fill('2026-12-01T10:00');
    await page.getByLabel('容量', { exact: true }).fill('1');
    await confirm(page, '创建活动');
    await expect(page.getByRole('heading', { name: '活动详情' })).toBeVisible();
    await expect(page.getByText('结束：未设置', { exact: true })).toBeVisible();
    await page.getByRole('link', { name: '发布活动', exact: true }).click();
    await confirm(page, '发布活动');
    await expect(page.getByText('已发布', { exact: true })).toBeVisible();
}
async function register(page: Page, n: number) {
    await page.getByRole('link', { name: '为客户确认报名' }).click();
    await page.getByLabel('客户姓名').fill('Activity VIP ' + n);
    await page.getByRole('button', { name: '查找', exact: true }).click();
    await page.getByRole('link', { name: '核实此客户报名' }).click();
    await expect(page.getByText('会员：VIP', { exact: false })).toBeVisible();
    await confirm(page, '确认客户报名');
    await expect(
        page.getByText('容量 1 · 已确认 1 · 剩余 0', { exact: true }),
    ).toBeVisible();
}
test('admin creates and publishes nullable-end activity', async ({ page }) => {
    await setup(page, 1);
    await page.getByRole('link', { name: '活动列表', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: 'Activity Browser 1' }),
    ).toBeVisible();
});
test('admin confirms eligible VIP and safely recovers replay', async ({
    page,
}) => {
    await setup(page, 2);
    await page.getByRole('link', { name: '为客户确认报名' }).click();
    await page.getByLabel('客户姓名').fill('Activity VIP 2');
    await page.getByRole('button', { name: '查找', exact: true }).click();
    await page.getByRole('link', { name: '核实此客户报名' }).click();
    const pending = page.waitForRequest(
        (r) => r.method() === 'POST' && r.url().endsWith('/confirm'),
    );
    await confirm(page, '确认客户报名');
    const req = await pending;
    await expect(
        page.getByText('容量 1 · 已确认 1 · 剩余 0', { exact: true }),
    ).toBeVisible();
    const replay = await page.request.post(req.url(), {
        headers: {
            'X-XSRF-TOKEN': (await req.headerValue('x-xsrf-token')) ?? '',
        },
        data: JSON.parse(req.postData()!),
        maxRedirects: 0,
    });
    expect(replay.status()).toBe(303);
    await page.reload();
    await expect(
        page.getByText('容量 1 · 已确认 1 · 剩余 0', { exact: true }),
    ).toBeVisible();
});
test('admin cancellation retains confirmation history and restores capacity', async ({
    page,
}) => {
    await setup(page, 3);
    await register(page, 3);
    await page.getByRole('link', { name: '取消此报名' }).click();
    await page.getByLabel('操作原因').fill('客户来电取消');
    await confirm(page, '取消报名');
    await expect(
        page.getByText('容量 1 · 已确认 0 · 剩余 1', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('报名已取消，原确认记录仍保留；不能重新确认。'),
    ).toBeVisible();
    await expect(page.getByText('客户来电取消', { exact: true })).toBeVisible();
});
test('mobile archive retains confirmed places and refuses new registration', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await setup(page, 4);
    await register(page, 4);
    const detail = page.url();
    await page.getByRole('link', { name: '归档活动', exact: true }).click();
    await page.getByLabel('操作原因').fill('截止新报名');
    await confirm(page, '归档活动');
    await expect(
        page.getByText('已归档：不再接受新报名，原有确认名额和历史保留。'),
    ).toBeVisible();
    await expect(
        page.getByText('容量 1 · 已确认 1 · 剩余 0', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('link', { name: '为客户确认报名' }),
    ).toHaveCount(0);
    await page.goto(detail + '/customers');
    await page.getByLabel('客户姓名').fill('Activity VIP 1');
    await page.getByRole('button', { name: '查找', exact: true }).click();
    await page.getByRole('link', { name: '核实此客户报名' }).click();
    await confirm(page, '确认客户报名');
    await expect(
        page
            .locator('form')
            .getByText('活动未发布或已归档，不能接受新报名。', { exact: true }),
    ).toBeVisible();
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBeTruthy();
});
