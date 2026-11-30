import { expect, test } from '@playwright/test';
import type { Browser, Page } from '@playwright/test';

async function start(page: Page, name?: string, companion?: string) {
    await page.goto('/tours');
    await page.getByRole('link', { name: '了解行程' }).click();
    await page.getByRole('link', { name: '填写预订资料', exact: true }).click();
    await page.getByRole('button', { name: '开始填写' }).click();
    if (name) await page.getByLabel('预订人姓名', { exact: true }).fill(name);
    if (companion) {
        await page.getByRole('button', { name: '添加旅客' }).click();
        await page.getByLabel('旅客 1 姓名', { exact: true }).fill(companion);
    }
    await page.getByRole('button', { name: '检查并保存资料' }).click();
    await page.getByRole('button', { name: '查看价格', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: '核对价格并预订', exact: true }),
    ).toBeVisible();
}
async function confirm(page: Page) {
    await page.getByRole('checkbox').check();
    await page.getByRole('button', { name: '确认预订', exact: true }).click();
}
async function admin(browser: Browser) {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto('/admin/login');
    await page.getByLabel('操作员邮箱').fill('a8-admin@example.test');
    await page.getByLabel('密码', { exact: true }).fill('a8-browser-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/admin$/);
    return { context, page };
}
async function editDeparture(page: Page, field: string, value: string) {
    await page.goto('/admin/departures');
    await page
        .getByRole('row')
        .filter({ hasText: '海岸慢旅行' })
        .getByRole('link', { name: '查看班次' })
        .click();
    await page
        .getByRole('link', { name: '修改班次容量和价格', exact: true })
        .click();
    await page.getByLabel(field, { exact: true }).fill(value);
    await page
        .getByRole('button', { name: '核对并修改班次容量和价格', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: '日期与座位', exact: true }),
    ).toBeVisible();
}
test('Member VIP self and Normal companion review and submission on mobile', async ({
    page,
}) => {
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/login');
    await page.getByLabel('姓名', { exact: true }).fill('Entry Member');
    await page.getByLabel('出生日期').fill('1990-02-03');
    await page
        .getByLabel('密码', { exact: true })
        .fill('member-browser-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/member$/);
    await start(page, undefined, 'Mobile independent companion');
    await expect(
        page.getByText('会员状态：VIP', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('会员状态：普通', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('预订总额：NZ$700.00', { exact: true }),
    ).toBeVisible();
    await expect(page.getByRole('textbox')).toHaveCount(0);
    await expect(
        page.getByRole('button', { name: '确认预订', exact: true }),
    ).toBeDisabled();
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
        ),
    ).toBeTruthy();
    expect(
        (
            await page
                .getByRole('button', { name: '确认预订', exact: true })
                .boundingBox()
        )?.height,
    ).toBeGreaterThanOrEqual(48);
    await page.screenshot({
        path: test.info().outputPath('member-mobile-review.png'),
        fullPage: true,
    });
    await confirm(page);
    await expect(page.getByRole('status')).toContainText('预订已收到');
    await expect(
        page.getByText('当前付款状态：未付款（尚无收款记录）。'),
    ).toBeVisible();
    await expect(
        page.getByRole('heading', { name: '报名已提交', exact: true }),
    ).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(
        page.getByRole('link', { name: '查看我的旅程', exact: true }),
    ).toBeFocused();
    expect(
        (
            await page
                .getByRole('link', { name: '查看我的旅程', exact: true })
                .boundingBox()
        )?.height,
    ).toBeGreaterThanOrEqual(48);
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
        ),
    ).toBeTruthy();
    await page.screenshot({
        path: test.info().outputPath('member-success-mobile.png'),
        fullPage: true,
    });
    await page
        .getByRole('link', { name: '查看此预订详情', exact: true })
        .click();
    await expect(page.getByText('报名时总额（NZD）：700.00')).toBeVisible();
    expect(errors).toEqual([]);
});
test('public Guest reviews Normal pricing and receives session-only result', async ({
    page,
    browser,
}) => {
    await start(page, 'Browser independent Guest');
    await expect(
        page.getByText('预订总额：NZ$380.00', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('会员状态：普通', { exact: true }),
    ).toBeVisible();
    await confirm(page);
    await expect(page.getByRole('status')).toContainText('预订已收到');
    const receiptUrl = page.url();
    await page.reload();
    await expect(page.getByRole('status')).toContainText('预订已收到');
    await expect(page.getByText(/您可以在当前浏览器会话中刷新/)).toBeVisible();
    await expect(page.getByText(/请先联系 客服/)).toBeVisible();
    await expect(page).toHaveURL(receiptUrl);
    await page.screenshot({
        path: test.info().outputPath('guest-receipt.png'),
        fullPage: true,
    });
    await expect(
        page.getByRole('button', { name: /付款|取消预订/ }),
    ).toHaveCount(0);
    const foreign = await browser.newContext();
    const other = await foreign.newPage();
    const response = await other.goto(page.url());
    expect(response?.status()).toBe(404);
    await foreign.close();
});
test('another Admin price change requires a fresh review and explicit reconfirmation', async ({
    page,
    browser,
}) => {
    await start(page, 'Stale price Guest');
    const staff = await admin(browser);
    await editDeparture(staff.page, '团费（NZD）', '310.00');
    await confirm(page);
    await expect(page.getByRole('alert')).toContainText('价格已更新');
    await expect(
        page.getByRole('button', { name: '确认预订', exact: true }),
    ).toHaveCount(0);
    await page.getByRole('button', { name: '重新查看价格' }).click();
    await expect(
        page.getByText('预订总额：NZ$390.00', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: '确认预订', exact: true }),
    ).toBeDisabled();
    await page.screenshot({
        path: test.info().outputPath('fresh-review.png'),
        fullPage: true,
    });
    await confirm(page);
    await expect(page.getByRole('status')).toContainText('预订已收到');
    await editDeparture(staff.page, '团费（NZD）', '300.00');
    await staff.context.close();
});
test('a Guest conflict appearing after preview returns safe review-required state', async ({
    page,
    browser,
}) => {
    await start(page, 'Concurrent declared name');
    const otherContext = await browser.newContext();
    const other = await otherContext.newPage();
    await start(other, 'Concurrent declared name');
    await confirm(other);
    await expect(other.getByRole('status')).toContainText('预订已收到');
    await confirm(page);
    await expect(page.getByRole('alert')).toContainText('需要确认这些旅客资料');
    await expect(
        page.getByRole('button', { name: '确认预订', exact: true }),
    ).toHaveCount(0);
    await expect(
        page.getByText(/customer_id|pricing-review-v1|SQLSTATE|setting_id/),
    ).toHaveCount(0);
    await page.screenshot({
        path: test.info().outputPath('identity-review.png'),
        fullPage: true,
    });
    await otherContext.close();
});
test('Normal Member success links to My Trips without implying payment', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('姓名', { exact: true }).fill('Normal Entry Member');
    await page.getByLabel('出生日期').fill('1990-02-03');
    await page
        .getByLabel('密码', { exact: true })
        .fill('member-browser-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/member$/);
    await start(page);
    await expect(
        page.getByText('会员状态：普通', { exact: true }),
    ).toBeVisible();
    await confirm(page);
    await expect(
        page.getByRole('heading', { name: '报名已提交', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('当前付款状态：未付款（尚无收款记录）。'),
    ).toBeVisible();
    const reference = await page.getByText(/预订查询编号：/).textContent();
    await page.getByRole('link', { name: '查看我的旅程', exact: true }).click();
    await expect(
        page.getByText(
            reference!.replace('预订查询编号：', '查询编号：').trim(),
            { exact: true },
        ),
    ).toBeVisible();
});
test('Member can book for companions without traveling', async ({ page }) => {
    await page.goto('/login');
    await page.getByLabel('姓名', { exact: true }).fill('Entry Member');
    await page.getByLabel('出生日期').fill('1990-02-03');
    await page
        .getByLabel('密码', { exact: true })
        .fill('member-browser-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/member$/);
    await page.goto('/tours');
    await page.getByRole('link', { name: '了解行程' }).click();
    await page.getByRole('link', { name: '填写预订资料', exact: true }).click();
    await page.getByRole('button', { name: '开始填写' }).click();
    await page.getByRole('checkbox').uncheck();
    await page.getByRole('button', { name: '添加旅客' }).click();
    await page
        .getByLabel('旅客 1 姓名', { exact: true })
        .fill('Companion only booking');
    await page.getByRole('button', { name: '检查并保存资料' }).click();
    await page.getByRole('button', { name: '查看价格', exact: true }).click();
    await expect(
        page.getByText('预订总额：NZ$380.00', { exact: true }),
    ).toBeVisible();
    await confirm(page);
    await expect(page.getByText(/不参加行程，为同行人预订/)).toBeVisible();
    await page
        .getByRole('link', { name: '查看此预订详情', exact: true })
        .click();
    await expect(
        page.getByText('您是预订人，本人不参加此行程。', { exact: true }),
    ).toBeVisible();
});
test('lost successful response is recovered by revisiting the same receipt', async ({
    page,
}) => {
    await start(page, 'Lost response Guest');
    const reviewed = page.url();
    let finish: () => void = () => {};
    const lost = new Promise<void>((resolve) => {
        finish = resolve;
    });
    await page.route('**/confirm', async (route) => {
        const response = await route.fetch({ maxRedirects: 0 });
        expect(response.status()).toBe(303);
        await route.abort('failed');
        finish();
    });
    await confirm(page);
    await lost;
    await page.unroute('**/confirm');
    await page.goto(reviewed);
    await expect(page.getByRole('status')).toContainText('预订已收到');
    const reference = await page.getByText(/预订查询编号：/).textContent();
    await page.reload();
    await expect(page.getByText(reference!, { exact: true })).toBeVisible();
});
test('last available seat is lost safely after two Guest previews', async ({
    page,
    browser,
}) => {
    const staff = await admin(browser);
    await staff.page.goto('/admin/departures');
    await staff.page
        .getByRole('row')
        .filter({ hasText: '海岸慢旅行' })
        .getByRole('link', { name: '查看班次' })
        .click();
    const capacityText = await staff.page
        .getByText(/容量：.*已预留/)
        .textContent();
    const reserved = Number(capacityText?.match(/已预留：\s*(\d+)/)?.[1]);
    expect(Number.isFinite(reserved)).toBeTruthy();
    await editDeparture(staff.page, '座位容量', String(reserved + 1));
    await start(page, 'Last seat losing Guest');
    const otherContext = await browser.newContext();
    const other = await otherContext.newPage();
    await start(other, 'Last seat winning Guest');
    await Promise.all([confirm(page), confirm(other)]);
    await expect
        .poll(
            async () =>
                (await page.getByRole('status').count()) +
                (await other.getByRole('status').count()),
        )
        .toBe(1);
    await expect
        .poll(
            async () =>
                (await page.getByRole('alert').count()) +
                (await other.getByRole('alert').count()),
        )
        .toBe(1);
    const loser = (await page.getByRole('alert').count()) ? page : other;
    await expect(loser.getByRole('alert')).toContainText('剩余名额不足');
    await expect(
        loser.getByRole('button', { name: '确认预订', exact: true }),
    ).toHaveCount(0);
    await loser.setViewportSize({ width: 390, height: 844 });
    expect(
        await loser.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
        ),
    ).toBeTruthy();
    await loser.screenshot({
        path: test.info().outputPath('sold-out-mobile.png'),
        fullPage: true,
    });
    await otherContext.close();
    await staff.context.close();
});
