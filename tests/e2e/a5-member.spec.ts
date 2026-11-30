import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
async function login(page: Page, name = 'Member Browser') {
    await page.goto('/login');
    await page.getByLabel('姓名', { exact: true }).fill(name);
    await page.getByLabel('出生日期').fill('1990-02-03');
    await page
        .getByLabel('密码', { exact: true })
        .fill('member-browser-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/member$/);
}
for (const mobile of [false, true]) {
    test(`Member read navigation ${mobile ? 'mobile' : 'desktop'}`, async ({
        page,
    }) => {
        await page.setViewportSize(
            mobile ? { width: 390, height: 844 } : { width: 1280, height: 900 },
        );
        await login(page);
        await expect(
            page.getByRole('heading', { name: '会员首页', exact: true }),
        ).toBeVisible();
        await expect(page.getByText('VIP 会员', { exact: true })).toBeVisible();
        await page.screenshot({
            path: test.info().outputPath('dashboard.png'),
            fullPage: true,
        });
        await page
            .getByRole('link', { name: '查看我的旅程', exact: true })
            .click();
        await expect(
            page.getByRole('heading', { name: '我的旅程', exact: true }),
        ).toBeVisible();
        await page.getByRole('link', { name: '查看旅程详情' }).click();
        await expect(
            page.getByRole('heading', { name: '旅程详情', exact: true }),
        ).toBeVisible();
        await expect(page.getByText('2035年1月10日 09:00 NZDT')).toBeVisible();
        await expect(
            page.getByText('我的预订金额', { exact: true }),
        ).toBeVisible();
        await page.getByRole('link', { name: '返回我的旅程' }).click();
        await page.getByRole('link', { name: '过往旅程', exact: true }).click();
        await expect(page.getByText('2020年1月1日 09:00 NZDT')).toBeVisible();
        await page.getByRole('link', { name: '会员资格', exact: true }).click();
        await expect(page.getByText('VIP 会员', { exact: true })).toBeVisible();
        await expect(
            page.getByText(
                '您当前享有特别授予的 VIP 资格。旅行累计记录单独保留。',
            ),
        ).toBeVisible();
        await page.getByRole('link', { name: '小太阳', exact: true }).click();
        await expect(
            page.getByRole('heading', { name: '我的小太阳', exact: true }),
        ).toBeVisible();
        await expect(page.getByText('7', { exact: true })).toBeVisible();
        await expect(page.getByText('-3', { exact: true })).toBeVisible();
        await expect(
            page.getByRole('button', { name: /兑换|使用|报名|预订/ }),
        ).toHaveCount(0);
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= window.innerWidth,
            ),
        ).toBeTruthy();
        await page.screenshot({
            path: test.info().outputPath('suns.png'),
            fullPage: true,
        });
    });
}
test('Member empty reads remain useful and safe', async ({ page }) => {
    await login(page, 'Empty Browser');
    await expect(
        page.getByRole('heading', { name: '暂无即将出发的旅程' }),
    ).toBeVisible();
    await page.getByRole('link', { name: '我的旅程', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: '此分类暂无旅程' }),
    ).toBeVisible();
    await page.getByRole('link', { name: '小太阳', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: '暂无小太阳记录' }),
    ).toBeVisible();
});

for (const mobile of [false, true]) {
    test(`Community navigation and mark read ${mobile ? 'mobile' : 'desktop'}`, async ({
        page,
    }) => {
        await page.setViewportSize(
            mobile ? { width: 390, height: 844 } : { width: 1280, height: 900 },
        );
        await login(page, mobile ? 'Community Mobile' : 'Community Desktop');
        await page.getByRole('link', { name: '会员活动', exact: true }).click();
        await expect(page.getByText('普通会员', { exact: true })).toBeVisible();
        await page.getByRole('link', { name: '查看活动详情' }).click();
        await expect(page.getByText('2035年1月15日 09:00 NZDT')).toBeVisible();
        await expect(
            page.getByRole('button', { name: /报名|确认|取消/ }),
        ).toHaveCount(0);
        await page.getByRole('link', { name: '会员活动', exact: true }).click();
        await page
            .getByRole('link', { name: '我的活动记录', exact: true })
            .click();
        await expect(page.getByText('已归档', { exact: true })).toBeVisible();
        await expect(page.getByText('我的记录：已确认')).toBeVisible();
        await page.screenshot({
            path: test.info().outputPath('activities.png'),
            fullPage: true,
        });
        await page.getByRole('link', { name: '站内通知', exact: true }).click();
        await expect(page.getByText('未读', { exact: true })).toHaveCount(1);
        await expect(
            page.getByText(/PRIVATE|unsafe.example|Failed/),
        ).toHaveCount(0);
        await page.getByRole('link', { name: '查看通知', exact: true }).click();
        await page.route('**/member/notifications/*/read', async (route) => {
            expect(route.request().method()).toBe('PATCH');
            expect(route.request().postDataJSON()).toHaveProperty(
                'operation_key',
            );
            await new Promise((resolve) => setTimeout(resolve, 400));
            await route.continue();
        });
        await page
            .getByRole('button', { name: '标为已读', exact: true })
            .click();
        await expect(
            page.getByRole('button', { name: '正在标记…', exact: true }),
        ).toBeDisabled();
        await expect(page.getByText('已读', { exact: true })).toBeVisible();
        await page
            .getByRole('link', { name: '返回站内通知', exact: true })
            .click();
        await page.getByRole('link', { name: '未读通知', exact: true }).click();
        await expect(
            page.getByRole('heading', { name: '暂无通知' }),
        ).toBeVisible();
        await page.getByRole('link', { name: '个人资料', exact: true }).click();
        await expect(
            page.getByRole('heading', { name: '个人资料', exact: true }),
        ).toBeVisible();
        await expect(
            page.getByRole('link', { name: '会员活动', exact: true }),
        ).toBeVisible();
        await page.getByRole('link', { name: '会员首页', exact: true }).click();
        await expect(
            page.getByRole('heading', { name: '会员首页', exact: true }),
        ).toBeVisible();
        await expect(page.getByText('正在加载…', { exact: true })).toHaveCount(
            0,
        );
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= window.innerWidth,
            ),
        ).toBeTruthy();
        expect(
            (
                await page
                    .getByRole('button', { name: '退出登录', exact: true })
                    .boundingBox()
            )?.height,
        ).toBeGreaterThanOrEqual(48);
        await page.screenshot({
            path: test.info().outputPath('community-home.png'),
            fullPage: true,
        });
    });
}

test('Member missing resource uses the safe error presentation', async ({
    page,
}) => {
    await login(page, 'Empty Browser');
    const response = await page.goto(
        '/member/notifications/00000000-0000-4000-8000-000000000000',
    );
    expect(response?.status()).toBe(404);
    await expect(
        page.getByRole('heading', { name: '请求未完成' }),
    ).toBeVisible();
    await expect(
        page.getByText('The requested resource is unavailable.'),
    ).toBeVisible();
    await expect(page.getByText(/SQLSTATE|Exception|PRIVATE/)).toHaveCount(0);
    await page.screenshot({
        path: test.info().outputPath('safe-error.png'),
        fullPage: true,
    });
});
