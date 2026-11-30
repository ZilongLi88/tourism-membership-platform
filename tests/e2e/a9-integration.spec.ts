import { expect, test } from '@playwright/test';
import type { Page, Request } from '@playwright/test';
async function confirm(page: Page, title: string) {
    await page
        .getByRole('button', { name: '核对并' + title, exact: true })
        .click();
    await expect(page.getByRole('dialog')).toContainText(
        /不表示钱已汇出|不会汇款|不会向客户扣款/,
    );
    await page.getByRole('button', { name: '确认', exact: true }).click();
}
async function open(page: Page) {
    await page.goto('/admin/login');
    await page.getByLabel('操作员邮箱').fill('a6-browser@example.test');
    await page
        .getByLabel('密码', { exact: true })
        .fill('a6-browser-fixture-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await page.getByRole('link', { name: '预订管理', exact: true }).click();
    await page
        .getByRole('row')
        .filter({ hasText: 'Lifecycle Operational Tour' })
        .getByRole('link', { name: '查看预订' })
        .click();
    await expect(page).toHaveURL(/\/admin\/bookings\/[0-9a-f-]{36}$/);
}
async function authorize(page: Page, reference: string, amount: string) {
    await page.getByRole('link', { name: '从此收款申请退款' }).first().click();
    await page.getByRole('link', { name: '审核此旅客退款' }).first().click();
    await page.getByLabel('批准金额（NZD，可为零）').fill(amount);
    await page.getByLabel('退款决定编号').fill(reference);
    await page
        .getByLabel('退款原因', { exact: true })
        .fill('旅客取消，已核实批准退款');
    await page
        .getByLabel('原始收款与取消来源核实说明')
        .fill('已核对原始到账和取消记录');
    await confirm(page, '批准退款');
}
async function execution(page: Page, amount: string, reference: string) {
    await page.getByLabel('已核实的执行情况').selectOption('Succeeded');
    await page.getByLabel('实际退款金额（NZD，未知则留空）').fill(amount);
    await page.getByLabel('退款银行交易标识').fill(reference);
    const text = await page.getByText(/奥克兰当前时间示例/).textContent();
    const instant = text?.match(
        /\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}[+-]\d{2}:\d{2}/,
    )?.[0];
    expect(instant).toBeTruthy();
    await page.getByLabel('实际汇出时间（含时区，未知则留空）').fill(instant!);
    await page.getByLabel('执行核实说明').fill('已核对外部银行退款证据');
}
async function replay(page: Page, request: Request) {
    const response = await page.request.post(request.url(), {
        headers: {
            'X-XSRF-TOKEN': (await request.headerValue('x-xsrf-token')) ?? '',
        },
        data: JSON.parse(request.postData()!),
        maxRedirects: 0,
    });
    expect(response.status()).toBe(303);
}
async function payment(page: Page, amount: string, source: string) {
    await page.getByLabel('到账金额（NZD）', { exact: true }).fill(amount);
    await page.getByLabel('付款人说明', { exact: true }).fill('同行家人');
    await page.getByLabel('银行交易标识', { exact: true }).fill(source);
    await page
        .getByLabel('实际到账时间（含时区）')
        .fill('2026-01-01T12:00:00+13:00');
    await page.getByLabel('核实说明', { exact: true }).fill('核对实际到账');
}
test('integrated payments refunds Customer facts notifications and response recovery', async ({
    page,
    browser,
}) => {
    await open(page);
    const booking = page.url().split('/').pop()!;
    await page.getByRole('link', { name: '财务明细与记录收款' }).click();
    await expect(page).toHaveURL(/\/financials$/);
    const financial = page.url();
    const memberContext = await browser.newContext();
    const member = await memberContext.newPage();
    await member.goto('/login');
    await member
        .getByLabel('姓名', { exact: true })
        .fill('Admin Review Customer');
    await member.getByLabel('出生日期').fill('1990-02-03');
    await member.getByLabel('密码', { exact: true }).fill(' exact-password ');
    await member.getByRole('button', { name: '登录', exact: true }).click();
    await expect(member).toHaveURL(/\/member$/);
    await member.goto('/member/trips/' + booking);
    await expect(
        member.getByText('已收款（NZD）：0.00', { exact: true }),
    ).toBeVisible();
    // Drop the HTTP response only after the server has committed. Recover with the exact original request.
    let resolve!: (request: Request) => void;
    const committed = new Promise<Request>((r) => {
        resolve = r;
    });
    await page.route(
        '**/payments',
        async (route) => {
            const request = route.request();
            await route.fetch({ maxRedirects: 0 });
            await route.abort('failed');
            resolve(request);
        },
        { times: 1 },
    );
    await payment(page, '200', 'integration-receipt-one');
    await confirm(page, '记录已核实收款');
    const original = await committed;
    await replay(page, original);
    await page.goto(financial);
    await expect(
        page.getByRole('heading', { name: '收款历史（1 笔）' }),
    ).toBeVisible();
    await member.reload();
    await expect(
        member.getByText('已收款（NZD）：200.00', { exact: true }),
    ).toBeVisible();
    await payment(page, '440', 'integration-receipt-two');
    await confirm(page, '记录已核实收款');
    await member.reload();
    await expect(
        member.getByText('已收款（NZD）：640.00', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('按报名时价格比较：已覆盖报名总额'),
    ).toBeVisible();
    await page.getByRole('link', { name: '返回预订详情' }).click();
    const article = page.locator('article').first();
    await article
        .getByLabel('取消旅客 Admin Review Customer原因')
        .fill('退款来源取消');
    await article
        .getByRole('button', {
            name: '核对并取消旅客 Admin Review Customer',
            exact: true,
        })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await page.getByRole('link', { name: '财务明细与记录收款' }).click();
    const authRequest = page.waitForRequest(
        (r) => r.method() === 'POST' && r.url().endsWith('/refund'),
    );
    await authorize(page, 'integration-refund-one', '100');
    await expect(
        page.getByText('当前记录：已批准 — 待记录执行', { exact: true }),
    ).toBeVisible();
    await replay(page, await authRequest);
    await page.reload();
    await member.reload();
    await expect(
        member.getByText('已记录退款（NZD）：0.00', { exact: true }),
    ).toBeVisible();
    const executionRequest = page.waitForRequest(
        (r) => r.method() === 'POST' && r.url().endsWith('/execution'),
    );
    await execution(page, '100', 'integration-refund-bank');
    await confirm(page, '记录退款执行情况');
    await expect(
        page.getByText('当前记录：已记录核实退款', { exact: true }),
    ).toBeVisible();
    await replay(page, await executionRequest);
    await page.reload();
    await member.reload();
    await expect(
        member.getByText('已记录退款（NZD）：100.00', { exact: true }),
    ).toBeVisible();
    await member.goto('/member/notifications');
    await expect(
        member.getByRole('heading', { name: '收款记录更新', exact: true }),
    ).toHaveCount(2);
    await expect(
        member.getByRole('heading', { name: '退款已批准', exact: true }),
    ).toHaveCount(1);
    await expect(
        member.getByRole('heading', { name: '退款记录更新', exact: true }),
    ).toHaveCount(1);
    await page.getByRole('link', { name: '财务汇总与收款' }).click();
    await page.setViewportSize({ width: 768, height: 1024 });
    await expect(
        page.getByText('净收款', { exact: true }).locator('..'),
    ).toContainText('$540.00');
    await page.screenshot({
        path: 'test-results/a93-financial-tablet.png',
        fullPage: true,
    });
    const csrf = (await memberContext.cookies()).find(
        (c) => c.name === 'XSRF-TOKEN',
    );
    expect(csrf).toBeTruthy();
    const mutation = await member.request.post(original.url(), {
        headers: {
            'X-XSRF-TOKEN': decodeURIComponent(csrf!.value),
            Accept: 'application/json',
        },
        data: JSON.parse(original.postData()!),
    });
    expect(mutation.status()).toBe(403);
    const forbidden = await member.request.get(
        '/admin/bookings/' + booking + '/financials',
    );
    expect(forbidden.status()).toBe(403);
    await memberContext.close();
});
test('review warning remains after refresh and refund navigation returns safely', async ({
    page,
}) => {
    await open(page);
    await page.getByRole('link', { name: '财务明细与记录收款' }).click();
    await authorize(page, 'integration-refund-review', '100');
    await execution(page, '40', 'integration-refund-review-bank');
    await confirm(page, '记录退款执行情况');
    await page.reload();
    const own = page.url();
    const refundId = own.split('/').pop()!;
    const list = await page.context().newPage();
    await list.goto('/admin/bookings');
    const links = await list
        .getByRole('link', { name: '查看预订', exact: true })
        .evaluateAll((nodes) => nodes.map((n) => n.getAttribute('href')));
    const other = links.find((href) => href && !own.includes(href));
    expect(other).toBeTruthy();
    expect(
        (await page.request.get(other + '/refunds/' + refundId)).status(),
    ).toBe(404);
    await list.close();
    await expect(page.getByText(/退款核对：需人工复核/)).toBeVisible();
    await expect(
        page.getByText('已记录实际退款：NZD $40.00', { exact: true }),
    ).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await page.screenshot({
        path: 'test-results/a93-review-mobile.png',
        fullPage: true,
    });
    await page.getByRole('link', { name: '返回预订详情' }).click();
    await expect(
        page.getByRole('link', { name: '财务明细与记录收款' }),
    ).toBeVisible();
});
