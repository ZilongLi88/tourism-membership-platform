import { test, expect } from '@playwright/test';
import type { Page } from '@playwright/test';
async function confirm(page: Page, title: string) {
    await page
        .getByRole('button', { name: '核对并' + title, exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
}
async function open(page: Page, n: number) {
    await page.goto('/admin/login');
    await page.getByLabel('操作员邮箱').fill('a6-browser@example.test');
    await page
        .getByLabel('密码', { exact: true })
        .fill('a6-browser-fixture-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await page
        .getByRole('link', { name: '行程与班次管理', exact: true })
        .click();
    await page.getByRole('link', { name: '出发班次', exact: true }).click();
    await page
        .getByRole('row')
        .filter({ hasText: 'Travel Attendance ' + n })
        .getByRole('link', { name: '查看班次', exact: true })
        .click();
    await page.getByRole('link', { name: '出行记录与出席管理' }).click();
    await page
        .getByLabel('实际开始时间', { exact: false })
        .fill('2026-10-01T14:00:00+13:00');
    await page.getByLabel('核实依据编号').fill('driver-' + n);
    await page.getByLabel('记录说明').fill('司机核实实际出发');
    await confirm(page, '记录实际出发');
    await expect(
        page.getByRole('heading', { name: '记录出席情况' }),
    ).toBeVisible();
}
test('records partial travel, recovers replay, settles, corrects and shows review', async ({
    page,
}) => {
    await open(page, 1);
    await page
        .getByLabel('实际出行日期', { exact: false })
        .fill('2026-10-01\n2026-10-02');
    await page.getByLabel('核实依据编号').fill('attendance-1');
    await page.getByLabel('记录说明').first().fill('名单核实只参加前两天');
    const requestPromise = page.waitForRequest(
        (r) => r.method() === 'POST' && r.url().endsWith('/attendance'),
    );
    await confirm(page, '记录出席情况');
    const request = await requestPromise;
    await expect(
        page.getByRole('heading', { name: '处理已核实出行记录' }),
    ).toBeVisible();
    const replay = await page.request.post(request.url(), {
        headers: {
            'X-XSRF-TOKEN': (await request.headerValue('x-xsrf-token')) ?? '',
        },
        data: JSON.parse(request.postData()!),
        maxRedirects: 0,
    });
    expect(replay.status()).toBe(303);
    await page.getByLabel('记录说明').first().fill('处理已核实日期');
    await confirm(page, '处理已核实出行记录');
    await expect(
        page.getByText('后续处理：已处理', { exact: false }),
    ).toBeVisible();
    await page.getByRole('link', { name: '核对更正' }).first().click();
    await page.getByLabel('有效性').selectOption('Invalid');
    await page.getByLabel('核实依据').fill('重新核对原始名单');
    await page.getByLabel('更正原因').fill('原日期记录错误');
    await confirm(page, '保存事实更正');
    await expect(
        page.getByText('需要核对相关历史。', { exact: false }),
    ).toBeVisible();
    await page.reload();
    await expect(
        page.getByText('需要核对相关历史。', { exact: false }),
    ).toBeVisible();
    await page.screenshot({
        path: 'test-results/a101-review-desktop.png',
        fullPage: true,
    });
});
test('mobile NoShow and finalization remain separate with no facts', async ({
    page,
}) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await open(page, 2);
    await page.getByLabel('出席情况', { exact: true }).selectOption('NoShow');
    await page.getByLabel('核实依据编号').fill('absence-2');
    await page.getByLabel('记录说明').first().fill('名单确认未出席');
    await confirm(page, '记录出席情况');
    await expect(
        page.getByText('出席：未出席', { exact: false }),
    ).toBeVisible();
    await page.getByLabel('记录说明').fill('所有旅客情况已核实');
    await confirm(page, '结束班次出行记录');
    await expect(page.getByText('已完成', { exact: true })).toBeVisible();
    await page.reload();
    await expect(page.getByRole('link', { name: '核对更正' })).toHaveCount(0);
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
        ),
    ).toBe(true);
    await page.screenshot({
        path: 'test-results/a101-noshow-mobile.png',
        fullPage: true,
    });
});

test('dated Admin consequences and Customer membership and Suns refresh together', async ({
    page,
    browser,
}) => {
    const customer = await browser.newContext();
    const member = await customer.newPage();
    await member.goto('/login');
    await member.getByLabel('姓名', { exact: true }).fill('Consequence Member');
    await member.getByLabel('出生日期').fill('1990-02-03');
    await member
        .getByLabel('密码', { exact: true })
        .fill('consequence-password');
    await member.getByRole('button', { name: '登录', exact: true }).click();
    await expect(member).toHaveURL(/\/member$/);
    await member.goto('/member/membership');
    await expect(member.getByText('10 天', { exact: true })).toBeVisible();
    await open(page, 3);
    await page
        .getByLabel('实际出行日期', { exact: false })
        .fill('2026-10-01\n2026-10-02\n2026-10-03');
    await page.getByLabel('核实依据编号').fill('consequence-attendance');
    await page.getByLabel('记录说明').first().fill('核实三日出行');
    await confirm(page, '记录出席情况');
    await page.getByLabel('记录说明').first().fill('核实逐日结果');
    await confirm(page, '处理已核实出行记录');
    await expect(
        page.getByText('本日达到 12 天资格门槛', { exact: false }),
    ).toBeVisible();
    await expect(
        page.getByText('此来源 Own 小太阳：+2', { exact: false }),
    ).toHaveCount(1);
    await expect(
        page.getByText('此来源 Own 小太阳：+4', { exact: false }),
    ).toHaveCount(2);
    await page.screenshot({
        path: 'test-results/a102-consequences.png',
        fullPage: true,
    });
    await member.reload();
    await expect(member.getByText('13 天', { exact: true })).toBeVisible();
    await member.goto('/member/suns');
    await expect(member.getByText('10', { exact: true })).toBeVisible();
    await expect(member.getByText('旅行获得', { exact: true })).toHaveCount(3);
    await member.setViewportSize({ width: 390, height: 844 });
    expect(
        await member.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
        ),
    ).toBe(true);
    await member.screenshot({
        path: 'test-results/a102-member-suns.png',
        fullPage: true,
    });
    const adminReview = await page
        .getByRole('link', { name: '推荐关系核对', exact: true })
        .getAttribute('href');
    const forbidden = await member.goto(adminReview!);
    expect(forbidden?.status()).toBe(403);
    await customer.close();
});

test('referral review preserves missing gate and factual attendance on mobile', async ({
    page,
}) => {
    await open(page, 4);
    await page
        .getByLabel('实际出行日期', { exact: false })
        .fill('2026-10-01\n2026-10-02');
    await page.getByLabel('核实依据编号').fill('attendance-4');
    await page.getByLabel('记录说明').first().fill('核实实际出席');
    await confirm(page, '记录出席情况');
    await page.getByLabel('记录说明').first().fill('核实后续处理');
    await confirm(page, '处理已核实出行记录');
    await page.getByRole('link', { name: '推荐关系核对', exact: true }).click();
    await expect(
        page.getByText('推荐奖励配置证据不完整，当前记录需要审核。'),
    ).toBeVisible();
    await expect(
        page.getByText('最后实际出行日：2026-10-02', { exact: false }),
    ).toBeVisible();
    await expect(
        page.getByRole('button', { name: /启用|发放|补发/ }),
    ).toHaveCount(0);
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(
        page.getByRole('heading', { name: '推荐关系核对' }),
    ).toBeVisible();
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBeTruthy();
    await page.screenshot({
        path: 'test-results/a103-referral-mobile.png',
        fullPage: true,
    });
});
