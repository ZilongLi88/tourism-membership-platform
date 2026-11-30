import { readFileSync } from 'node:fs';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';
import type { ApplicationPageProps } from '../../resources/js/types/application';

// Exercise compiled components without adding production fixture/authentication routes.
// Real session/portal/shared-prop authorization is exercised by A0PhaseCTest.php.
async function preview(
    page: Page,
    layout: 'public' | 'member' | 'admin',
    overrides: Partial<ApplicationPageProps> = {},
    component = 'foundation-preview',
) {
    const manifest: Record<string, { file: string; css?: string[] }> =
        JSON.parse(readFileSync('public/build/manifest.json', 'utf8'));
    const entry = manifest['resources/js/app.tsx'];
    const props: ApplicationPageProps & { layout: typeof layout } = {
        name: '应用基础',
        layout,
        auth:
            layout === 'public'
                ? { authenticated: false, principal: null }
                : {
                      authenticated: true,
                      principal:
                          layout === 'member'
                              ? { type: 'customer', portal: 'member' }
                              : { type: 'operator', portal: 'admin' },
                  },
        status: null,
        applicationError: null,
        errors: {},
        ...overrides,
    };
    const data = JSON.stringify({
        component,
        props,
        url: '/__a0_preview',
        version: null,
        clearHistory: false,
        encryptHistory: false,
    }).replaceAll('<', '\\u003c');
    const styles = [
        manifest['resources/css/app.css'].file,
        ...(entry.css ?? []),
    ];
    await page.route('**/__a0_preview', (route) =>
        route.fulfill({
            contentType: 'text/html; charset=utf-8',
            body: `<!doctype html><html lang="zh"><head><meta name="viewport" content="width=device-width,initial-scale=1">${styles.map((file) => `<link rel="stylesheet" href="/build/${file}">`).join('')}</head><body><script data-page="app" type="application/json">${data}</script><div id="app"></div><script type="module" src="/build/${entry.file}"></script></body></html>`,
        }),
    );
    await page.goto('/__a0_preview');
}

for (const layout of ['public', 'member', 'admin'] as const) {
    test(`${layout} shell renders with minimal presentation identity`, async ({
        page,
    }) => {
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(error.message));
        await preview(page, layout);
        await expect(page.getByRole('main')).toHaveCount(1);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            '应用基础预览',
        );
        if (layout === 'member')
            await expect(
                page.getByText('会员账户', { exact: true }),
            ).toBeVisible();
        if (layout === 'admin')
            await expect(
                page.getByText('操作员账户', { exact: true }),
            ).toBeVisible();
        await expect(page.getByRole('navigation')).toHaveCount(0);
        await expect(
            page.locator(
                'a[href*="trips"],a[href*="activities"],a[href*="login"]',
            ),
        ).toHaveCount(0);
        expect(errors).toEqual([]);
    });
}

for (const kind of ['success', 'info', 'warning', 'error'] as const) {
    test(`generic ${kind} status is escaped presentation`, async ({ page }) => {
        await preview(page, 'public', {
            status: { kind, message: '<script>unsafe()</script>' },
        });
        await expect(
            page.getByText('<script>unsafe()</script>', { exact: true }),
        ).toBeVisible();
        expect(
            await page.evaluate(
                () => typeof (window as unknown as { unsafe?: unknown }).unsafe,
            ),
        ).toBe('undefined');
    });
}

test('safe Phase B errors and associated field validation are presented without taxonomy logic', async ({
    page,
}) => {
    await preview(page, 'member', {
        applicationError: {
            code: 'review_required',
            message: 'This action requires manual review.',
            status: 409,
            retryable: false,
            request_id: 'safe-request-reference',
        },
        errors: { example: 'Please check this field.' },
    });
    await expect(
        page.getByText('This action requires manual review.', { exact: true }),
    ).toBeVisible();
    await expect(page.locator('#example-error')).toHaveText(
        'Please check this field.',
    );
    await expect(page.getByLabel('示例输入')).toHaveAttribute(
        'aria-describedby',
        'example-error',
    );
    await expect(page.getByLabel('示例输入')).toHaveAttribute(
        'aria-invalid',
        'true',
    );
    await expect(
        page.getByText('review_required', { exact: true }),
    ).toHaveCount(0);
    await expect(
        page.getByText(/SQLSTATE|stack trace|canary-secret/),
    ).toHaveCount(0);
});

test('submission and generic states are accessible without triggering network mutations', async ({
    page,
}) => {
    let mutations = 0;
    page.on('request', (request) => {
        if (request.method() !== 'GET') mutations++;
    });
    await preview(page, 'member');
    await page.getByRole('button', { name: '提交示例' }).click();
    await expect(
        page.getByRole('button', { name: '正在提交…' }),
    ).toBeDisabled();
    await expect(
        page.getByRole('button', { name: '正在提交…' }),
    ).toHaveAttribute('aria-busy', 'true');
    await expect(
        page
            .getByRole('status', { name: '', exact: true })
            .filter({ hasText: '正在加载…' }),
    ).toBeVisible();
    await expect(page.getByRole('heading', { name: '暂无内容' })).toBeVisible();
    await expect(
        page.getByRole('heading', { name: '暂时无法显示' }),
    ).toBeVisible();
    expect(mutations).toBe(0);
    expect(await page.evaluate(() => localStorage.length)).toBe(0);
});

test('confirmation supports cancel focus, Escape restoration and explicit confirmation', async ({
    page,
}) => {
    await preview(page, 'admin');
    const trigger = page.getByRole('button', { name: '打开确认' });
    await trigger.click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await expect(
        page.getByRole('button', { name: '取消', exact: true }),
    ).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(page.getByRole('dialog')).toHaveCount(0);
    await expect(trigger).toBeFocused();
    await trigger.click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(page.getByText('已确认示例')).toBeVisible();
});

for (const width of [390, 768, 1280]) {
    test(`shell fits ${width}px and offers a keyboard skip link`, async ({
        page,
    }) => {
        await page.setViewportSize({ width, height: 850 });
        await preview(page, 'member');
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
        await page.keyboard.press('Tab');
        await expect(
            page.getByRole('link', { name: '跳至主要内容' }),
        ).toBeFocused();
        await page.keyboard.press('Enter');
        await expect(page.getByRole('main')).toBeFocused();
        expect(
            await page.evaluate(
                () => document.documentElement.scrollWidth <= window.innerWidth,
            ),
        ).toBe(true);
    });
}

test('terminal error page presents only the safe server outcome', async ({
    page,
}) => {
    await preview(
        page,
        'public',
        {
            outcome: {
                code: 'internal_error',
                message: '请求未完成，请稍后重试。',
                status: 500,
                retryable: false,
                request_id: null,
            },
        },
        'application-error',
    );
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(
        '请求未完成',
    );
    await expect(page.getByRole('alert')).toContainText(
        '请求未完成，请稍后重试。',
    );
    await expect(page.locator('body')).not.toContainText('internal_error');
    await expect(page.locator('body')).not.toContainText('SQL');
});
