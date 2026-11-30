import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

async function entry(page: Page) {
    await page.goto('/tours');
    await page.getByRole('link', { name: '了解行程' }).click();
    await page.getByRole('link', { name: '填写预订资料', exact: true }).click();
    await expect(page.getByText(/当前可用名额：20/)).toBeVisible();
    await page.getByRole('button', { name: '开始填写' }).click();
    await expect(
        page.getByRole('heading', { name: '预订人和旅客资料', exact: true }),
    ).toBeVisible();
}
for (const mobile of [false, true]) {
    test(`Guest declarations and safe review ${mobile ? 'mobile' : 'desktop'}`, async ({
        page,
    }) => {
        await page.setViewportSize(
            mobile ? { width: 390, height: 844 } : { width: 1280, height: 900 },
        );
        await entry(page);
        await page
            .getByLabel('预订人姓名', { exact: true })
            .fill('New Browser Guest');
        await page.getByRole('button', { name: '添加旅客' }).click();
        await page
            .getByLabel('旅客 1 姓名', { exact: true })
            .fill('New Browser Companion');
        await page.getByRole('button', { name: '添加旅客' }).click();
        await page
            .getByLabel('旅客 2 姓名', { exact: true })
            .fill('New Browser Companion');
        await page.getByRole('button', { name: '移除旅客 2' }).click();
        await page.getByLabel('预订人也参加行程').uncheck();
        await page.getByRole('button', { name: '检查并保存资料' }).click();
        await expect(
            page.getByRole('status').filter({ hasText: '资料检查完成' }),
        ).toBeVisible();
        await expect(page.getByText(/共 1 位旅客/)).toBeVisible();
        await page
            .getByLabel('旅客 1 姓名', { exact: true })
            .fill('Review Person');
        await expect(page.getByText(/资料检查完成/)).toHaveCount(0);
        await page.getByRole('button', { name: '检查并保存资料' }).click();
        await expect(
            page
                .getByRole('status')
                .filter({ hasText: '需要确认这些旅客资料' }),
        ).toBeVisible();
        await expect(
            page.getByText(/customer_id|fingerprint|SQLSTATE|已注册/),
        ).toHaveCount(0);
        await expect(
            page.getByRole('button', { name: /确认预订|核价|付款|取消预订/ }),
        ).toHaveCount(0);
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= innerWidth,
            ),
        ).toBeTruthy();
        expect(
            (
                await page
                    .getByRole('button', { name: '检查并保存资料' })
                    .boundingBox()
            )?.height,
        ).toBeGreaterThanOrEqual(48);
        await page.screenshot({
            path: test.info().outputPath('guest-review.png'),
            fullPage: true,
        });
    });
}
test('Member self and companions-only entry with session isolation', async ({
    page,
    browser,
}) => {
    await page.goto('/login');
    await page.getByLabel('姓名', { exact: true }).fill('Entry Member');
    await page.getByLabel('出生日期').fill('1990-02-03');
    await page
        .getByLabel('密码', { exact: true })
        .fill('member-browser-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/member$/);
    await entry(page);
    await expect(page).toHaveURL(/\/member\/booking\/[0-9a-f-]+$/);
    await expect(page.getByLabel('预订人姓名')).toHaveCount(0);
    await page.getByRole('button', { name: '检查并保存资料' }).click();
    await expect(page.getByText(/资料检查完成/)).toBeVisible();
    await page.getByLabel('预订人也参加行程').uncheck();
    await expect(
        page.getByRole('button', { name: '检查并保存资料' }),
    ).toBeDisabled();
    await page.getByRole('button', { name: '添加旅客' }).click();
    await page
        .getByLabel('旅客 1 姓名', { exact: true })
        .fill('New Independent Companion');
    await page.getByRole('button', { name: '检查并保存资料' }).click();
    await expect(page.getByText(/资料检查完成/)).toBeVisible();
    await expect(page.getByText(/优惠不会转给其他旅客/)).toBeVisible();
    await page.screenshot({
        path: test.info().outputPath('member-companions.png'),
        fullPage: true,
    });
    const foreign = await browser.newContext();
    const other = await foreign.newPage();
    await other.goto(page.url());
    await expect(other).toHaveURL(/\/login$/);
    await foreign.close();
});
