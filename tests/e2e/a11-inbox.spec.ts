import { test, expect } from '@playwright/test';
import type { Page } from '@playwright/test';
async function login(page: Page) {
    await page.goto('/admin/login');
    await page.getByLabel('操作员邮箱').fill('a6-browser@example.test');
    await page
        .getByLabel('密码', { exact: true })
        .fill('a6-browser-fixture-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await page.getByRole('link', { name: '运营待核查', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: '运营待核查', exact: true }),
    ).toBeVisible();
}
async function customer(page: Page) {
    await page.goto('/admin/customers?name=Admin%20Review%20Customer');
    await page
        .getByRole('link', { name: 'Admin Review Customer', exact: true })
        .click();
}
test('Admin reads persisted settlement and follows source with no generic resolution', async ({
    page,
}) => {
    await login(page);
    await expect(
        page.getByRole('heading', { name: '出行结算需核查' }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: /解决|批准|忽略/ }),
    ).toHaveCount(0);
    await page.getByRole('link', { name: '查看来源记录' }).click();
    await expect(page).toHaveURL(/\/admin\/departures\/.+\/travel$/);
});
test('refund review links to original financial evidence and preserves stored success', async ({
    page,
}) => {
    await login(page);
    await page.goto('/admin/bookings');
    await page
        .getByRole('row')
        .filter({ hasText: 'Inbox review trip' })
        .getByRole('link', { name: '查看预订', exact: true })
        .click();
    await page.getByRole('link', { name: /财务/ }).click();
    await page.getByRole('link', { name: '退款核查记录' }).click();
    await expect(page.getByText('来源记录状态：已记录成功')).toBeVisible();
    await page.getByRole('link', { name: '查看来源记录' }).click();
    await expect(page).toHaveURL(/\/refunds\/[0-9a-f-]+$/);
    await expect(page.getByRole('button', { name: /解决|忽略/ })).toHaveCount(
        0,
    );
});
test('historical impact remains a warning and links to original Customer travel evidence', async ({
    page,
}) => {
    await login(page);
    await customer(page);
    await page.getByRole('link', { name: '历史更正影响', exact: true }).click();
    await expect(page.getByText(/已有会员及奖励结果保留/)).toBeVisible();
    await page.getByRole('link', { name: '查看来源记录' }).click();
    await expect(page).toHaveURL(/\/customers\/.+\/travel\/.+$/);
});
test('mobile referral review is gated with no activation or posting control', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await login(page);
    await page.getByLabel('类别', { exact: true }).selectOption('referral');
    await page.getByRole('button', { name: '筛选记录' }).click();
    await expect(
        page.getByRole('heading', { name: '推荐奖励记录需审核' }),
    ).toBeVisible();
    await expect(page.getByText(/推荐配置证据缺失/)).toBeVisible();
    await expect(
        page.getByRole('button', { name: /启用|发放|批准/ }),
    ).toHaveCount(0);
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await page.screenshot({
        path: test.info().outputPath('inbox-mobile.png'),
        fullPage: true,
    });
    await page.getByRole('link', { name: '查看来源记录' }).click();
    await expect(page).toHaveURL(/\/referral-events\/.+$/);
});
test('Member cannot read the Admin operational Inbox', async ({ page }) => {
    await page.goto('/login');
    await page
        .getByLabel('姓名', { exact: true })
        .fill('Admin Review Customer');
    await page.getByLabel('出生日期').fill('1990-02-03');
    await page.getByLabel('密码', { exact: true }).fill(' exact-password ');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/member$/);
    const response = await page.goto('/admin/inbox');
    expect(response?.status()).toBe(403);
    await expect(page.getByText('PRIVATE bank reference')).toHaveCount(0);
});
