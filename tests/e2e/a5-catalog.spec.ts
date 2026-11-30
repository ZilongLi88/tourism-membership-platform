import { expect, test } from '@playwright/test';

for (const mobile of [false, true]) {
    test(`public catalog and detail navigation ${mobile ? 'mobile' : 'desktop'}`, async ({
        page,
    }) => {
        await page.setViewportSize(
            mobile ? { width: 390, height: 844 } : { width: 1280, height: 900 },
        );
        // Dates must not depend on the visitor's browser timezone.
        await page.goto('/tours');
        await expect(
            page.getByRole('heading', { name: '探索旅程', exact: true }),
        ).toBeVisible();
        await expect(page.getByText('不可见草稿')).toHaveCount(0);
        await expect(page.getByText('2035年1月10日 09:00 NZDT')).toBeVisible();
        await expect(page.getByText('120.50', { exact: true })).toBeVisible();
        await expect(page.getByText('暂未提供', { exact: true })).toBeVisible();
        await page
            .getByRole('link', { name: /了解行程\s*：海岸慢旅行/ })
            .click();
        await expect(
            page.getByRole('heading', { name: '海岸慢旅行', exact: true }),
        ).toBeVisible();
        await expect(page.getByText('轻松欣赏海岸风景。')).toBeVisible();
        await expect(
            page.getByText('2035年2月10日', { exact: false }),
        ).toHaveCount(0);
        await expect(
            page.getByText('价格为当前目录参考值', { exact: false }),
        ).toBeVisible();
        await expect(
            page.getByRole('button', { name: /预订|报名|兑换/ }),
        ).toHaveCount(0);
        await page
            .getByRole('link', { name: '过往已发布', exact: true })
            .click();
        await expect(page.getByText('2020年1月10日 09:00 NZDT')).toBeVisible();
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= window.innerWidth,
            ),
        ).toBeTruthy();
        await page.screenshot({
            path: test
                .info()
                .outputPath(
                    mobile ? 'catalog-mobile.png' : 'catalog-desktop.png',
                ),
            fullPage: true,
        });
        await page.getByRole('link', { name: '探索旅程', exact: true }).click();
        await expect(page).toHaveURL(/\/tours$/);
    });
}

test('empty catalog range has a clear safe state', async ({ page }) => {
    await page.goto('/tours?page=2');
    await expect(
        page.getByRole('heading', { name: '暂无符合日期的旅程' }),
    ).toBeVisible();
    await expect(page.getByRole('link', { name: '上一页' })).toBeVisible();
});
