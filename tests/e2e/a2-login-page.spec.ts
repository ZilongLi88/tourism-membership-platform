import { expect, test } from '@playwright/test';

test('Member login presents exact lookup fields and a neutral opaque continuation', async ({
    page,
}) => {
    const failures: string[] = [];
    page.on('pageerror', (error) => failures.push(error.message));
    const response = await page.goto('/login');
    if (!response) throw new Error('Missing login response');
    const markup = await response.text();
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        '会员登录',
    );
    await expect(page.getByLabel('姓名', { exact: true })).toHaveAttribute(
        'autocomplete',
        'name',
    );
    await expect(page.getByLabel('出生日期')).toHaveAttribute('type', 'date');
    await expect(page.getByLabel('密码', { exact: true })).toHaveAttribute(
        'type',
        'password',
    );
    await expect(page.locator('input[name="phone"]')).toHaveCount(0);
    await expect(
        page.locator('input[name="email"], input[name="operation_key"]'),
    ).toHaveCount(0);
    const initialPage = await page.evaluate(
        (html) =>
            new DOMParser()
                .parseFromString(html, 'text/html')
                .querySelector('script[data-page="app"]')?.textContent,
        markup,
    );
    if (!initialPage) throw new Error('Missing Inertia page');
    const continuationPage = JSON.parse(initialPage) as {
        props: Record<string, unknown>;
        url: string;
    };
    continuationPage.props.continuation = 'opaque-test-handle';
    continuationPage.url = '/login';
    let submitted: Record<string, unknown> | undefined;
    await page.route('**/login', async (route) => {
        if (route.request().method() === 'POST') {
            submitted = route.request().postDataJSON() as Record<
                string,
                unknown
            >;
            await new Promise((resolve) => setTimeout(resolve, 150));
            return route.fulfill({
                status: 200,
                headers: {
                    'X-Inertia': 'true',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify(continuationPage),
            });
        }
        return route.fulfill({
            status: 200,
            headers: {
                'X-Inertia': 'true',
                'Content-Type': 'application/json',
            },
            body: JSON.stringify(continuationPage),
        });
    });
    await page.getByLabel('姓名', { exact: true }).fill('  Jane Smith  ');
    await page.getByLabel('出生日期').fill('1990-02-03');
    await page.getByLabel('密码', { exact: true }).fill(' secret-password ');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(
        page.getByRole('button', { name: '正在登录…' }),
    ).toBeDisabled();
    await expect(page.getByLabel('完整电话号码（如需要）')).toBeVisible();
    await expect(page.getByLabel('密码', { exact: true })).toHaveValue('');
    await expect(
        page.locator('input[name="name"], input[name="date_of_birth"]'),
    ).toHaveCount(0);
    expect(submitted).toEqual({
        name: '  Jane Smith  ',
        date_of_birth: '1990-02-03',
        password: ' secret-password ',
    });
    await page.route('**/login/disambiguate', async (route) => {
        submitted = route.request().postDataJSON() as Record<string, unknown>;
        await route.fulfill({ status: 303, headers: { location: '/login' } });
    });
    await page.getByLabel('完整电话号码（如需要）').fill('021 123 4567');
    await page.getByLabel('密码', { exact: true }).fill('reentered-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page.getByLabel('密码', { exact: true })).toHaveValue('');
    expect(submitted).toEqual({
        continuation: 'opaque-test-handle',
        phone: '021 123 4567',
        password: 'reentered-password',
    });
    expect(await page.evaluate(() => Object.keys(localStorage))).toEqual([]);
    expect(failures).toEqual([]);
});
