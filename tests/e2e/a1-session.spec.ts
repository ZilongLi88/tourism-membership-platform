import { expect, test } from '@playwright/test';

test('real Operator session logs in, renders the protected shell and logs out', async ({
    page,
}) => {
    const errors: string[] = [];
    const logoutMethods: string[] = [];
    page.on('pageerror', (error) => errors.push(error.message));
    page.on('request', (request) => {
        if (new URL(request.url()).pathname === '/admin/logout')
            logoutMethods.push(request.method());
    });
    await page.goto('/admin');
    await expect(page).toHaveURL(/\/admin\/login$/);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        '运营管理登录',
    );
    await expect(page.getByLabel('密码', { exact: true })).toHaveAttribute(
        'type',
        'password',
    );
    await expect(page.getByLabel('密码', { exact: true })).toHaveAttribute(
        'autocomplete',
        'current-password',
    );
    await page.getByLabel('操作员邮箱').fill('a1-browser@example.test');
    await page
        .getByLabel('密码', { exact: true })
        .fill('a1-browser-fixture-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/admin$/);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        '运营管理首页',
    );
    await expect(page.getByText('操作员账户', { exact: true })).toBeVisible();
    await expect(page.getByRole('main')).toHaveCount(1);
    await expect(page.getByRole('navigation')).toHaveCount(0);
    await expect(page.locator('body')).not.toContainText(
        'a1-browser-fixture-password',
    );
    await page.getByRole('button', { name: '退出登录', exact: true }).click();
    await expect(page).toHaveURL(/\/admin\/login$/);
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        '运营管理登录',
    );
    await expect(page.getByText('您已登录运营管理空间。')).toHaveCount(0);
    expect(logoutMethods).toEqual(['POST']);
    await page.goto('/admin');
    await expect(page).toHaveURL(/\/admin\/login$/);
    await expect(page.getByRole('button', { name: '退出登录' })).toHaveCount(0);
    expect(errors).toEqual([]);
});
