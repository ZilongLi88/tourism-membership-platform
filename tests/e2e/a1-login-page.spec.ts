import { expect, test } from '@playwright/test';

test('Operator login page is accessible and submits only ephemeral credentials', async ({
    page,
}) => {
    const failures: string[] = [];
    page.on('pageerror', (error) => failures.push(error.message));
    await page.goto('/admin/login');
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        '运营管理登录',
    );
    const email = page.getByLabel('操作员邮箱');
    const password = page.getByLabel('密码', { exact: true });
    await expect(email).toHaveAttribute('autocomplete', 'username');
    await expect(password).toHaveAttribute('autocomplete', 'current-password');
    await expect(password).toHaveAttribute('type', 'password');
    await expect(page.getByRole('checkbox')).toHaveCount(0);
    await expect(page.locator('input[name="operation_key"]')).toHaveCount(0);
    await expect(
        page.getByRole('link', { name: /注册|找回|忘记|会员/ }),
    ).toHaveCount(0);
    await email.fill(' ADMIN@example.test ');
    await password.fill(' exact-password ');
    let submitted: Record<string, unknown> | undefined;
    // Page-only seam: no real credentials/authentication, Admin-home or logout workflow.
    await page.route('**/admin/login', async (route) => {
        if (route.request().method() !== 'POST') return route.continue();
        submitted = route.request().postDataJSON() as Record<string, unknown>;
        await new Promise((resolve) => setTimeout(resolve, 200));
        await route.fulfill({
            status: 303,
            headers: { location: '/admin/login' },
        });
    });
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(
        page.getByRole('button', { name: '正在登录…' }),
    ).toBeDisabled();
    await expect(password).toHaveValue('');
    expect(submitted).toEqual({
        email: 'ADMIN@example.test',
        password: ' exact-password ',
    });
    expect(await page.evaluate(() => Object.keys(localStorage))).toEqual([]);
    expect(failures).toEqual([]);
});
