import { expect, test } from '@playwright/test';
test('Admin lifecycle preserves pricing and separates cancellation from money', async ({
    page,
}) => {
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.goto('/admin/login');
    await page.getByLabel('操作员邮箱').fill('a6-browser@example.test');
    await page
        .getByLabel('密码', { exact: true })
        .fill('a6-browser-fixture-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/admin$/);
    await page.getByRole('link', { name: '预订管理', exact: true }).click();
    await page
        .getByRole('row')
        .filter({ hasText: 'Lifecycle Operational Tour' })
        .getByRole('link', { name: '查看预订', exact: true })
        .click();
    await expect(
        page.getByText('本预订旅客 2 · 占位 2 · 已取消 / 释放 0', {
            exact: true,
        }),
    ).toBeVisible();
    await expect(page).toHaveURL(/\/admin\/bookings\/[0-9a-f-]{36}$/);
    const url = page.url();
    const other = await page.context().newPage();
    await other.goto(url);
    await other
        .getByLabel('确认预订原因')
        .fill('Confirmed in another Admin tab');
    await other
        .getByRole('button', { name: '核对并确认预订', exact: true })
        .click();
    await other.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        other.getByText('预订状态：已确认', { exact: true }),
    ).toBeVisible();
    await other.close();
    await page.getByLabel('确认预订原因').fill('Checked exact booking');
    await page
        .getByRole('button', { name: '核对并确认预订', exact: true })
        .click();
    await expect(
        page.getByRole('button', { name: '取消', exact: true }),
    ).toBeFocused();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByText('预订状态：已确认', { exact: true }),
    ).toBeVisible();
    await expect(
        page
            .getByText('This action is not available in the current state.', {
                exact: true,
            })
            .first(),
    ).toBeVisible();
    const article = page.locator('article').first();
    await article
        .getByLabel('取消旅客 Admin Review Customer原因')
        .fill('One traveler cancels');
    await article
        .getByRole('button', {
            name: '核对并取消旅客 Admin Review Customer',
            exact: true,
        })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByText('本预订旅客 2 · 占位 1 · 已取消 / 释放 1', {
            exact: true,
        }),
    ).toBeVisible();
    await expect(
        page.getByText('班次容量 10 · 已预留 1 · 可用 9', { exact: true }),
    ).toBeVisible();
    await page.screenshot({
        path: 'test-results/a73-detail-desktop.png',
        fullPage: true,
    });
    await page.setViewportSize({ width: 390, height: 844 });
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await page
        .getByLabel('取消整笔预订原因')
        .fill('Remaining booking cancelled');
    await page
        .getByRole('button', { name: '核对并取消整笔预订', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByText('预订状态：已取消', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('本预订旅客 2 · 占位 0 · 已取消 / 释放 2', {
            exact: true,
        }),
    ).toBeVisible();
    await expect(
        page.getByText('0 笔收款 · 实收 NZD 0.00 · 实际退款 NZD 0.00', {
            exact: true,
        }),
    ).toBeVisible();
    await page.screenshot({
        path: 'test-results/a73-detail-mobile.png',
        fullPage: true,
    });
    await page
        .getByRole('link', { name: '同班次全部预订', exact: true })
        .click();
    await expect(
        page.getByRole('row').filter({ hasText: 'Lifecycle Operational Tour' }),
    ).toBeVisible();
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await page.goto(url);
    expect(errors).toEqual([]);
});
