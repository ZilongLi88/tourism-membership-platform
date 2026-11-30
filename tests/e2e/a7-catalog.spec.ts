import { expect, test } from '@playwright/test';
test('Admin Tour and Departure lifecycle with confirmations and mobile reads', async ({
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
    await page
        .getByRole('link', { name: '行程与班次管理', exact: true })
        .click();
    await page.getByRole('link', { name: '创建行程', exact: true }).click();
    await page
        .getByLabel('行程名称', { exact: true })
        .fill('A7 Coastal Explorer');
    await page.getByLabel('行程介绍（可选）').fill('A calm coastal journey.');
    await page
        .getByRole('button', { name: '核对并创建行程', exact: true })
        .click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: 'A7 Coastal Explorer', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('暂无出发班次。', { exact: true }),
    ).toBeVisible();
    await page.getByRole('link', { name: '修改行程目录', exact: true }).click();
    await page
        .getByLabel('行程介绍（可选）')
        .fill('Updated catalog description.');
    await page
        .getByRole('button', { name: '核对并修改行程目录', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByText('Updated catalog description.', { exact: true }),
    ).toBeVisible();
    await page.getByRole('link', { name: '创建草稿班次', exact: true }).click();
    await page.getByLabel('出发时间（奥克兰）').fill('2035-01-10T09:00');
    await page.getByLabel('结束时间（奥克兰）').fill('2035-01-10T18:00');
    await page.getByLabel('团费（NZD）', { exact: true }).fill('300.00');
    await page.getByLabel('门票 / 入场费（NZD）').fill('50.00');
    await page.getByLabel('船 / 渡轮费（NZD）').fill('30.00');
    await page
        .getByRole('button', { name: '核对并创建草稿班次', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(page.getByText('草稿', { exact: true })).toBeVisible();
    await expect(
        page.getByText(/出发：2035年1月10日 09:00 NZDT/),
    ).toBeVisible();
    await page
        .getByRole('button', { name: '核对并发布班次', exact: true })
        .click();
    await expect(
        page.getByRole('button', { name: '取消', exact: true }),
    ).toBeFocused();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByRole('listitem').filter({
            hasText: 'The submitted values cannot be used for this action.',
        }),
    ).toBeVisible();
    await page
        .getByRole('link', { name: '修改班次容量和价格', exact: true })
        .click();
    await page.getByLabel('座位容量').fill('12');
    await page
        .getByRole('button', { name: '核对并修改班次容量和价格', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await page
        .getByRole('button', { name: '核对并发布班次', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(page.getByText('已发布', { exact: true })).toBeVisible();
    await page.screenshot({
        path: 'test-results/a7-departure-desktop.png',
        fullPage: true,
    });
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(
        page.getByRole('heading', { name: '日期与座位', exact: true }),
    ).toBeVisible();
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await page.screenshot({
        path: 'test-results/a7-departure-mobile.png',
        fullPage: true,
    });
    await page.getByLabel('取消原因').fill('Weather cancellation');
    await page
        .getByRole('button', { name: '核对并取消班次', exact: true })
        .click();
    await page.getByRole('button', { name: '取消', exact: true }).click();
    await expect(page.getByText('已发布', { exact: true })).toBeVisible();
    await page
        .getByRole('button', { name: '核对并取消班次', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(page.getByText('已取消', { exact: true })).toBeVisible();
    await expect(
        page.getByRole('button', { name: '核对并发布班次' }),
    ).toHaveCount(0);
    await page.getByRole('link', { name: '出发班次', exact: true }).click();
    await expect(
        page.getByRole('link', { name: '查看班次' }).first(),
    ).toBeVisible();
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    expect(
        await page
            .getByRole('region', { name: '可横向滚动的目录表格' })
            .evaluate((el) => el.scrollWidth > el.clientWidth),
    ).toBe(true);
    await page.screenshot({
        path: 'test-results/a7-departure-list-mobile.png',
        fullPage: true,
    });
    expect(errors).toEqual([]);
});
