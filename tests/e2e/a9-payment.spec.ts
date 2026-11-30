import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
async function open(page: Page) {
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
        .getByRole('link', { name: '查看预订' })
        .click();
    await page.getByRole('link', { name: '财务明细与记录收款' }).click();
    await expect(
        page.getByRole('heading', { name: '预订财务明细', exact: true }),
    ).toBeVisible();
}
async function fill(page: Page, amount: string, source: string) {
    await page.getByLabel('到账金额（NZD）', { exact: true }).fill(amount);
    await page
        .getByLabel('付款人说明', { exact: true })
        .fill('王女士代家人支付');
    await page.getByLabel('银行交易标识', { exact: true }).fill(source);
    await page.getByLabel('转账备注（可选）').fill('海岸旅程');
    await page
        .getByLabel('实际到账时间（含时区）')
        .fill('2026-01-01T12:00:00+13:00');
    await page.getByLabel('核实说明').fill('已核对银行流水与实际到账');
}
async function submit(page: Page) {
    await page
        .getByRole('button', { name: '核对并记录已核实收款', exact: true })
        .click();
    await expect(page.getByRole('dialog')).toContainText('不会向客户扣款');
    await page.getByRole('button', { name: '确认', exact: true }).click();
}
test('verified partial and over receipts preserve frozen total and replay source safely', async ({
    page,
}) => {
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await open(page);
    await expect(page.getByText('暂无收款记录。')).toBeVisible();
    const gross = await page
        .getByText('报名时总额（不可修改）', { exact: true })
        .locator('..')
        .textContent();
    await fill(page, '200', 'browser-receipt-001');
    await submit(page);
    await expect(
        page.getByRole('heading', { name: '收款历史（1 笔）' }),
    ).toBeVisible();
    await expect(
        page.getByText('按报名时价格比较：部分覆盖报名总额'),
    ).toBeVisible();
    await expect(
        page.getByLabel('到账金额（NZD）', { exact: true }),
    ).toHaveValue('');
    await fill(page, '200', 'browser-receipt-001');
    await submit(page);
    await expect(page.getByText('操作已完成。')).toBeVisible();
    await expect(
        page.getByRole('heading', { name: '收款历史（1 笔）' }),
    ).toBeVisible();
    await fill(page, '600', 'browser-receipt-002');
    await submit(page);
    await expect(
        page.getByRole('heading', { name: '收款历史（2 笔）' }),
    ).toBeVisible();
    await expect(
        page.getByText('按报名时价格比较：已覆盖报名总额'),
    ).toBeVisible();
    expect(
        await page
            .getByText('报名时总额（不可修改）', { exact: true })
            .locator('..')
            .textContent(),
    ).toBe(gross);
    await page.reload();
    await expect(
        page.getByRole('heading', { name: '收款历史（2 笔）' }),
    ).toBeVisible();
    await page.screenshot({
        path: 'test-results/a91-financial-desktop.png',
        fullPage: true,
    });
    expect(errors).toEqual([]);
});
test('mobile validation preserves input and displays safe financial refusal', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page);
    await fill(page, '0', 'invalid-receipt');
    await submit(page);
    await expect(
        page.getByText('Please check this field.', { exact: true }).first(),
    ).toBeVisible();
    await expect(page.getByLabel('付款人说明', { exact: true })).toHaveValue(
        '王女士代家人支付',
    );
    await page.getByLabel('到账金额（NZD）', { exact: true }).fill('12.50');
    await page
        .getByLabel('实际到账时间（含时区）')
        .fill('2099-01-01T12:00:00+13:00');
    await submit(page);
    await expect(
        page
            .getByText('The submitted values cannot be used for this action.')
            .first(),
    ).toBeVisible();
    await expect(
        page.getByLabel('到账金额（NZD）', { exact: true }),
    ).toHaveValue('12.50');
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await page.screenshot({
        path: 'test-results/a91-financial-mobile.png',
        fullPage: true,
    });
});
