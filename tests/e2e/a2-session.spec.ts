import { expect, test } from '@playwright/test';

for (const ambiguous of [false, true]) {
    test(`real ${ambiguous ? 'ambiguous' : 'unique'} Customer session reaches Member home and logs out`, async ({
        page,
    }) => {
        const errors: string[] = [];
        const logoutMethods: string[] = [];
        page.on('pageerror', (error) => errors.push(error.message));
        page.on('request', (request) => {
            if (new URL(request.url()).pathname === '/logout')
                logoutMethods.push(request.method());
        });
        await page.goto('/member');
        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            '会员登录',
        );
        await expect(page.getByLabel('密码', { exact: true })).toHaveAttribute(
            'type',
            'password',
        );
        await expect(page.getByLabel('密码', { exact: true })).toHaveAttribute(
            'autocomplete',
            'current-password',
        );
        await expect(page.locator('input[name="phone"]')).toHaveCount(0);
        await page
            .getByLabel('姓名', { exact: true })
            .fill(ambiguous ? 'Shared Browser Name' : 'Unique Browser Member');
        await page.getByLabel('出生日期').fill('1990-02-03');
        await page
            .getByLabel('密码', { exact: true })
            .fill(
                ambiguous
                    ? 'first-browser-password'
                    : 'unique-browser-password',
            );
        if (ambiguous) {
            const continuationResponse = page.waitForResponse(
                (response) =>
                    new URL(response.url()).pathname === '/login' &&
                    response.request().method() === 'GET' &&
                    response.headers()['x-inertia'] === 'true',
            );
            await page
                .getByRole('button', { name: '登录', exact: true })
                .click();
            await expect(
                page.getByLabel('完整电话号码（如需要）'),
            ).toBeVisible();
            await expect(page.getByLabel('密码', { exact: true })).toHaveValue(
                '',
            );
            await expect(
                page.locator('input[name="name"], input[name="date_of_birth"]'),
            ).toHaveCount(0);
            const { props } = (await (await continuationResponse).json()) as {
                props: Record<string, unknown>;
            };
            expect(props.continuation).toEqual(expect.any(String));
            expect(props.auth).toEqual({
                authenticated: false,
                principal: null,
            });
            for (const field of [
                'candidates',
                'candidate_count',
                'customer',
                'customer_id',
                'account',
                'ambiguous',
                'phone',
                'date_of_birth',
            ])
                expect(props).not.toHaveProperty(field);
            await expect(page.getByRole('main')).not.toContainText(
                'Shared Browser Name',
            );
            await page
                .getByLabel('完整电话号码（如需要）')
                .fill('021 765 4321');
            await page
                .getByLabel('密码', { exact: true })
                .fill('second-browser-password');
        }
        const homeResponse = page.waitForResponse(
            (response) =>
                new URL(response.url()).pathname === '/member' &&
                response.status() === 200,
        );
        await page.getByRole('button', { name: '登录', exact: true }).click();
        await expect(page).toHaveURL(/\/member$/);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            '会员首页',
        );
        await expect(page.getByText('会员账户', { exact: true })).toBeVisible();
        await expect(page.getByRole('main')).toHaveCount(1);
        await expect(page.getByRole('navigation')).toHaveCount(0);
        const { props } = (await (await homeResponse).json()) as {
            props: Record<string, unknown>;
        };
        expect(props.auth).toEqual({
            authenticated: true,
            principal: { type: 'customer', portal: 'member' },
        });
        for (const field of [
            'customer',
            'account',
            'customer_id',
            'bookings',
            'membership',
            'suns',
            'notifications',
            'operation_key',
            'continuation',
        ])
            expect(props).not.toHaveProperty(field);
        await expect(page.locator('body')).not.toContainText(
            'browser-password',
        );
        await page
            .getByRole('button', { name: '退出登录', exact: true })
            .click();
        await expect(page).toHaveURL(/\/login$/);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            '会员登录',
        );
        await expect(page.getByText('您已登录会员空间。')).toHaveCount(0);
        await expect(page.locator('input[name="phone"]')).toHaveCount(0);
        expect(logoutMethods).toEqual(['POST']);
        await page.goto('/member');
        await expect(page).toHaveURL(/\/login$/);
        await expect(
            page.getByRole('button', { name: '退出登录' }),
        ).toHaveCount(0);
        expect(await page.evaluate(() => Object.keys(localStorage))).toEqual(
            [],
        );
        expect(errors).toEqual([]);
    });
}
