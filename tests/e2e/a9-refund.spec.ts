import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
async function confirm(page: Page, title: string) {
    await page
        .getByRole('button', { name: '核对并' + title, exact: true })
        .click();
    await expect(page.getByRole('dialog')).toContainText(
        /不表示钱已汇出|不会汇款|不会向客户扣款/,
    );
    await page.getByRole('button', { name: '确认', exact: true }).click();
}
async function open(page: Page) {
    await page.goto('/admin/login');
    await page.getByLabel('操作员邮箱').fill('a6-browser@example.test');
    await page
        .getByLabel('密码', { exact: true })
        .fill('a6-browser-fixture-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await page.getByRole('link', { name: '预订管理', exact: true }).click();
    await page
        .getByRole('row')
        .filter({ hasText: 'Lifecycle Operational Tour' })
        .getByRole('link', { name: '查看预订' })
        .click();
}
async function authorize(page: Page, reference: string, amount: string) {
    await page.getByRole('link', { name: '从此收款申请退款' }).first().click();
    await page.getByRole('link', { name: '审核此旅客退款' }).first().click();
    await page.getByLabel('批准金额（NZD，可为零）').fill(amount);
    await page.getByLabel('退款决定编号').fill(reference);
    await page
        .getByLabel('退款原因', { exact: true })
        .fill('旅客取消，已核实批准退款');
    await page
        .getByLabel('原始收款与取消来源核实说明')
        .fill('已核对原始到账和取消记录');
    await confirm(page, '批准退款');
}
async function execution(page: Page, amount: string, reference: string) {
    await page.getByLabel('已核实的执行情况').selectOption('Succeeded');
    await page.getByLabel('实际退款金额（NZD，未知则留空）').fill(amount);
    await page.getByLabel('退款银行交易标识').fill(reference);
    const text = await page.getByText(/奥克兰当前时间示例/).textContent();
    const instant = text?.match(
        /\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}/,
    )?.[0];
    expect(instant).toBeTruthy();
    await page.getByLabel('实际汇出时间（含时区，未知则留空）').fill(instant!);
    await page.getByLabel('执行核实说明').fill('已核对外部银行退款证据');
}
test('authorization and sent evidence preserve cash distinction and allow safe reconciliation replay', async ({
    page,
}) => {
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await open(page);
    const article = page.locator('article').first();
    await article
        .getByLabel('取消旅客 Admin Review Customer原因')
        .fill('Refund source cancellation');
    await article
        .getByRole('button', {
            name: '核对并取消旅客 Admin Review Customer',
            exact: true,
        })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await page.getByRole('link', { name: '财务明细与记录收款' }).click();
    await page.getByLabel('到账金额（NZD）', { exact: true }).fill('400');
    await page.getByLabel('付款人说明', { exact: true }).fill('家人代付');
    await page
        .getByLabel('银行交易标识', { exact: true })
        .fill('refund-browser-receipt');
    await page
        .getByLabel('实际到账时间（含时区）')
        .fill('2026-01-01T12:00:00+13:00');
    await page.getByLabel('核实说明', { exact: true }).fill('原始收款核实');
    await confirm(page, '记录已核实收款');
    await authorize(page, 'browser-decision-one', '100');
    await expect(
        page.getByText('当前记录：已批准 — 待记录执行', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('已记录实际退款：尚未确定 / 未记录'),
    ).toBeVisible();
    await execution(page, '100', 'refund-bank-one');
    await confirm(page, '记录退款执行情况');
    await expect(
        page.getByText('当前记录：已记录核实退款', { exact: true }),
    ).toBeVisible();
    await page.reload();
    await expect(
        page.getByText('已记录实际退款：NZD $100.00', { exact: true }),
    ).toBeVisible();
    await page.getByLabel('已核实的执行情况').selectOption('Succeeded');
    await page.getByLabel('实际退款金额（NZD，未知则留空）').fill('99');
    await page.getByLabel('执行核实说明').fill('差异复核，不覆盖原事实');
    await confirm(page, '登记退款核对结果');
    await expect(
        page.getByText('本次登记结果：需人工核对', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('当前退款记录：已记录核实退款', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByLabel('实际退款金额（NZD，未知则留空）'),
    ).toHaveValue('100.00');
    await page.screenshot({
        path: 'test-results/a92-refund-desktop.png',
        fullPage: true,
    });
    expect(errors).toEqual([]);
});
test('mobile discrepancy retains actual evidence and over-limit refusal preserves input', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page);
    await page.getByRole('link', { name: '财务明细与记录收款' }).click();
    await authorize(page, 'browser-decision-two', '100');
    await execution(page, '40', 'refund-bank-two');
    await confirm(page, '记录退款执行情况');
    await expect(
        page.getByText('当前记录：需人工核对', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('已记录实际退款：NZD $40.00', { exact: true }),
    ).toBeVisible();
    await expect(page.getByText(/实际退款证据已记录，仍需核对/)).toBeVisible();
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await page.screenshot({
        path: 'test-results/a92-refund-mobile.png',
        fullPage: true,
    });
    await page.getByRole('link', { name: '财务汇总与收款' }).click();
    await authorize(page, 'browser-excess', '301');
    await expect(
        page
            .getByText('This action is not available in the current state.')
            .first(),
    ).toBeVisible();
    await expect(page.getByLabel('批准金额（NZD，可为零）')).toHaveValue('301');
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
});
