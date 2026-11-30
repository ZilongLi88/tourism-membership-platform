import { expect, test } from '@playwright/test';
test('Admin reviews server pricing and creates a Guest booking on mobile', async ({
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
    await page.goto('/admin/bookings/create');
    await page.getByLabel('Guest 姓名').fill('Browser Reviewed Guest');
    await page
        .getByLabel('已核查的身份依据')
        .fill('Reviewed exact new Guest for isolated test');
    await page.getByRole('button', { name: '加载可预订班次' }).click();
    await page.getByRole('radio', { name: /A72 Pricing Coast/ }).check();
    await page
        .getByRole('button', { name: '核算并核对价格', exact: true })
        .click();
    await expect(
        page.getByRole('heading', { name: '系统价格核对 · NZD' }),
    ).toBeVisible();
    await expect(
        page.getByText('预订总价 NZD 380.00', { exact: true }),
    ).toBeVisible();
    await page.screenshot({
        path: 'test-results/a72-review-desktop.png',
        fullPage: true,
    });
    // Another authorized tab changes the catalog after review.
    const edit = await page.context().newPage();
    await edit.goto('/admin/departures');
    await edit
        .getByRole('row')
        .filter({ hasText: 'A72 Pricing Coast' })
        .getByRole('link', { name: '查看班次' })
        .click();
    await edit
        .getByRole('link', { name: '修改班次容量和价格', exact: true })
        .click();
    await edit.getByLabel('团费（NZD）', { exact: true }).fill('310.00');
    await edit
        .getByRole('button', { name: '核对并修改班次容量和价格', exact: true })
        .click();
    await edit.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        edit.getByRole('heading', { name: '日期与座位', exact: true }),
    ).toBeVisible();
    await edit.close();
    await page
        .getByRole('button', { name: '核对并创建预订', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page
            .getByText(
                'Pricing changed since review. Review the updated price before booking.',
                { exact: true },
            )
            .first(),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: '核对并创建预订', exact: true }),
    ).toHaveCount(0);
    const intent = new URL(page.url()).pathname.split('/').at(-1)!;
    const remaining = await page.request.get(
        `/admin/bookings/options?intent=${intent}&kind=departures`,
        { headers: { Accept: 'application/json' } },
    );
    expect(remaining.ok()).toBe(true);
    const choices = await remaining.json();
    expect(
        choices.items.find(
            (d: { title: string }) => d.title === 'A72 Pricing Coast',
        ).reserved,
    ).toBe(0);
    const guests = await page.request.get(
        `/admin/bookings/options?intent=${intent}&kind=customers&name=Browser%20Reviewed%20Guest`,
        { headers: { Accept: 'application/json' } },
    );
    expect((await guests.json()).items).toEqual([]);
    await page
        .getByRole('button', { name: '核算并核对价格', exact: true })
        .click();
    await expect(
        page.getByText('预订总价 NZD 390.00', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText(
            'Pricing changed since review. Review the updated price before booking.',
            { exact: true },
        ),
    ).toHaveCount(0);
    await page.setViewportSize({ width: 390, height: 844 });
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await page.screenshot({
        path: 'test-results/a72-review-mobile.png',
        fullPage: true,
    });
    await page
        .getByRole('button', { name: '核对并创建预订', exact: true })
        .click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await expect(
        page.getByRole('button', { name: '取消', exact: true }),
    ).toBeFocused();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: '预订已创建', exact: true }),
    ).toBeVisible();
    await page
        .getByRole('link', { name: '创建另一笔预订', exact: true })
        .click();
    await page
        .getByLabel('准确姓名', { exact: true })
        .fill('Admin Review Customer');
    await page.getByRole('button', { name: '搜索客户', exact: true }).click();
    await page
        .getByRole('button', {
            name: '选定 Admin Review Customer',
            exact: true,
        })
        .click();
    await page
        .getByRole('button', { name: '加载可预订班次', exact: true })
        .click();
    await page.getByRole('radio', { name: /A72 Pricing Coast/ }).check();
    await page
        .getByRole('button', { name: '核算并核对价格', exact: true })
        .click();
    await expect(
        page.getByRole('heading', {
            name: 'Admin Review Customer · VIP',
            exact: true,
        }),
    ).toBeVisible();
    await expect(
        page.getByText('预订总价 NZD 328.00', { exact: true }),
    ).toBeVisible();
    await page
        .getByRole('button', { name: '核对并创建预订', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: '预订已创建', exact: true }),
    ).toBeVisible();
    expect(errors).toEqual([]);
});
