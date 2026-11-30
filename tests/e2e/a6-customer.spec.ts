import { expect, test } from '@playwright/test';

for (const mobile of [false, true]) {
    test(`Admin Customer read navigation ${mobile ? 'mobile' : 'desktop'}`, async ({
        page,
    }) => {
        if (mobile) await page.setViewportSize({ width: 390, height: 844 });
        const errors: string[] = [];
        page.on('pageerror', (e) => errors.push(e.message));
        await page.goto('/admin/customers');
        await expect(page).toHaveURL(/\/admin\/login$/);
        await page.getByLabel('操作员邮箱').fill('a6-browser@example.test');
        await page
            .getByLabel('密码', { exact: true })
            .fill('a6-browser-fixture-password');
        await page.getByRole('button', { name: '登录', exact: true }).click();
        await expect(page).toHaveURL(/\/admin$/);
        // Safe intended allowlist can fall back to Admin home.
        await page.goto('/admin/customers');
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            '客户列表',
        );
        await expect(
            page.getByRole('link', { name: 'Legacy Guest', exact: true }),
        ).toBeVisible();
        await page.getByLabel('姓名（精确匹配）').fill('Admin Review Customer');
        await page.getByRole('button', { name: '搜索', exact: true }).click();
        await expect(
            page.getByRole('link', { name: 'Legacy Guest', exact: true }),
        ).toHaveCount(0);
        await page
            .getByRole('link', { name: 'Admin Review Customer', exact: true })
            .click();
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            '客户概览',
        );
        await expect(
            page.getByText('当前资料 / 账户', { exact: true }),
        ).toBeVisible();
        await page.screenshot({
            path: `test-results/a6-overview-${mobile ? 'mobile' : 'desktop'}.png`,
            fullPage: true,
        });
        await page.getByRole('link', { name: '订单', exact: true }).click();
        await page.getByRole('link', { name: '查看记录', exact: true }).click();
        await expect(
            page.getByRole('heading', { name: '整笔订单收款摘要' }),
        ).toBeVisible();
        await expect(page.getByText(/实收 75.25/)).toBeVisible();
        for (const label of ['出行记录', '小太阳', '手动 VIP 历史']) {
            await page.getByRole('link', { name: label, exact: true }).click();
            await expect(page.getByRole('table')).toBeVisible();
        }
        await page.getByRole('link', { name: '推荐关系', exact: true }).click();
        await expect(page.getByText('暂无记录', { exact: true })).toBeVisible();
        await page.screenshot({
            path: `test-results/a6-empty-${mobile ? 'mobile' : 'desktop'}.png`,
            fullPage: true,
        });
        await expect(
            page.getByRole('button', { name: /保存|修改|删除|退款|发放/ }),
        ).toHaveCount(0);
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= window.innerWidth,
            ),
        ).toBe(true);
        expect(errors).toEqual([]);
    });
}
