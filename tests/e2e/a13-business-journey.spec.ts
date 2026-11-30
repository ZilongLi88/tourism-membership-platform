import { execFileSync } from 'node:child_process';
import { readFileSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, test } from '@playwright/test';
import type { Page } from '@playwright/test';

const directory = join(tmpdir(), 'tourism-a13-browser');
function evidence(mode = 'snapshot') {
    return JSON.parse(
        execFileSync('php', ['tests/Support/a13-evidence.php', mode], {
            env: { ...process.env, A13_BROWSER_CAPTURE: '1' },
            encoding: 'utf8',
        }),
    );
}
async function confirm(page: Page, title: string) {
    await page
        .getByRole('button', { name: '核对并' + title, exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
}

test('registered mobile Member travels through booking, payment, dated VIP and Suns, Activity and queued notification', async ({
    page,
    browser,
}) => {
    const meta = JSON.parse(
        readFileSync(join(directory, 'metadata.json'), 'utf8'),
    );
    const timings: Record<string, number> = {};
    const errors: string[] = [];
    page.on('pageerror', (e) => errors.push(e.message));
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/register');
    await page.getByLabel('姓名', { exact: true }).fill('A13 Journey Member');
    await page.getByLabel('新西兰手机号码').fill('+64217654321');
    await page.getByLabel('出生日期').fill('1958-12-04');
    await page.getByRole('button', { name: '继续', exact: true }).click();
    await page.getByRole('button', { name: '获取或重新发送验证码' }).click();
    await expect(
        page.getByRole('button', { name: '获取或重新发送验证码' }),
    ).toBeEnabled();
    const code = execFileSync(
        'php',
        ['tests/Support/read-a13-code.php', '+64217654321'],
        {
            env: { ...process.env, A13_BROWSER_CAPTURE: '1' },
            encoding: 'utf8',
        },
    );
    await page.getByLabel('8位验证码').fill(code);
    await page.getByRole('button', { name: '继续', exact: true }).click();
    await page.getByLabel('设置密码').fill('a13-member-password');
    await page.getByLabel('确认密码').fill('a13-member-password');
    await page.getByRole('button', { name: '完成注册', exact: true }).click();
    await expect(page).toHaveURL(/\/member$/);
    expect(evidence()).toMatchObject({
        registered: true,
        active: 'Active',
        accounts: 1,
        facts: 0,
    });
    // Trusted historical setup only. All three new days below use actual Admin UI.
    expect(evidence('history').facts).toBe(10);
    await page.getByRole('button', { name: '退出登录', exact: true }).click();
    await page.goto('/login');
    await page.getByLabel('姓名', { exact: true }).fill('A13 Journey Member');
    await page.getByLabel('出生日期').fill('1958-12-04');
    await page.getByLabel('密码', { exact: true }).fill('a13-member-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/member$/);
    await page.goto('/tours');
    await page.getByRole('link', { name: '了解行程' }).click();
    await expect(
        page.getByRole('link', { name: '填写预订资料', exact: true }),
    ).toHaveCount(1);
    await page.getByRole('link', { name: '填写预订资料', exact: true }).click();
    await page.getByRole('button', { name: '开始填写' }).click();
    await page.getByRole('button', { name: '检查并保存资料' }).click();
    let started = Date.now();
    await page.getByRole('button', { name: '查看价格', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: '核对价格并预订' }),
    ).toBeVisible();
    timings.review_ms = Date.now() - started;
    await expect(
        page.getByText('会员状态：普通', { exact: true }),
    ).toBeVisible();
    await expect(
        page.getByText('预订总额：NZ$380.00', { exact: true }),
    ).toBeVisible();
    await page.getByRole('checkbox').check();
    started = Date.now();
    await page.getByRole('button', { name: '确认预订', exact: true }).click();
    await expect(page.getByRole('status')).toContainText('预订已收到');
    timings.booking_ms = Date.now() - started;
    const booked = evidence();
    expect(booked.booking_status).toBe('Pending');
    expect(booked.price).toMatchObject({
        tour_fee_amount: '300.00',
        ticket_fee_amount: '50.00',
        boat_ferry_amount: '30.00',
        cash_amount: '380.00',
    });
    await page
        .getByRole('link', { name: '查看此预订详情', exact: true })
        .click();
    await expect(page.getByText('报名时总额（NZD）：380.00')).toBeVisible();

    const adminContext = await browser.newContext();
    const admin = await adminContext.newPage();
    await admin.goto('/admin/login');
    await admin.getByLabel('操作员邮箱').fill('a13@example.test');
    await admin
        .getByLabel('密码', { exact: true })
        .fill('a13-browser-password');
    await admin.getByRole('button', { name: '登录', exact: true }).click();
    await expect(admin).toHaveURL(/\/admin$/);
    await admin.goto('/admin/bookings/' + booked.booking);
    await admin.getByLabel('确认预订原因').fill('核对实际预订');
    await confirm(admin, '确认预订');
    await admin.getByRole('link', { name: '财务明细与记录收款' }).click();
    await admin.getByLabel('到账金额（NZD）', { exact: true }).fill('380');
    await admin
        .getByLabel('付款人说明', { exact: true })
        .fill('测试银行流水核实');
    await admin
        .getByLabel('银行交易标识', { exact: true })
        .fill('a13-isolated-receipt');
    await admin
        .getByLabel('实际到账时间（含时区）')
        .fill(new Date().toISOString().slice(0, 19) + '+00:00');
    await admin.getByLabel('核实说明').fill('专用测试凭证，无真实银行交易');
    started = Date.now();
    await confirm(admin, '记录已核实收款');
    await expect(
        admin.getByRole('heading', { name: '收款历史（1 笔）' }),
    ).toBeVisible();
    timings.payment_ms = Date.now() - started;
    expect(evidence().payments).toBe(1);
    await page.reload();
    await expect(
        page.getByText('380.00', { exact: false }).first(),
    ).toBeVisible();

    // Advance only the injected domain clock after booking; no database facts are edited.
    writeFileSync(join(directory, 'clock'), meta.after);
    await admin.goto('/admin/departures/' + meta.departure + '/travel');
    await admin.getByLabel('实际开始时间', { exact: false }).fill(meta.start);
    await admin.getByLabel('核实依据编号').fill('a13-driver');
    await admin.getByLabel('记录说明').fill('司机核实实际开始');
    await confirm(admin, '记录实际出发');
    await admin
        .getByLabel('实际出行日期', { exact: false })
        .fill(meta.dates.join('\n'));
    await admin.getByLabel('核实依据编号').fill('a13-attendance');
    await admin.getByLabel('记录说明').first().fill('逐日名单核实');
    await confirm(admin, '记录出席情况');
    await admin.getByLabel('记录说明').first().fill('核实三日后续结果');
    started = Date.now();
    await confirm(admin, '处理已核实出行记录');
    await expect(
        admin.getByText('本日达到 12 天资格门槛', { exact: false }),
    ).toBeVisible();
    timings.settlement_ms = Date.now() - started;
    await expect(
        admin.getByText('此来源 Own 小太阳：+2', { exact: false }),
    ).toHaveCount(1);
    await expect(
        admin.getByText('此来源 Own 小太阳：+4', { exact: false }),
    ).toHaveCount(2);
    await admin.getByLabel('记录说明').fill('核实所有旅客后结束');
    await confirm(admin, '结束班次出行记录');
    await expect(admin.getByText('已完成', { exact: true })).toBeVisible();
    const settled = evidence();
    expect(settled.facts).toBe(13);
    expect(settled.departure_status).toBe('Completed');
    expect(
        settled.daily_membership.map(
            (h: { qualifying_days: number }) => h.qualifying_days,
        ),
    ).toEqual([11, 12, 13]);
    expect(
        settled.rewards.map((r: { signed_suns: number }) => r.signed_suns),
    ).toEqual([2, 4, 4]);
    expect(
        settled.rewards.map(
            (r: { membership_level_snapshot: string }) =>
                r.membership_level_snapshot,
        ),
    ).toEqual(['Normal', 'VIP', 'VIP']);
    expect(
        settled.rewards.map((r: { business_date: string }) => r.business_date),
    ).toEqual(meta.dates);
    for (const reward of settled.rewards) {
        expect(reward.source_travel_day_fact_id).toBeTruthy();
        expect(reward.membership_history_id).toBeTruthy();
    }
    expect(settled.price).toEqual(booked.price);
    started = Date.now();
    await page.goto('/member/membership');
    await expect(page.getByText('13 天', { exact: true })).toBeVisible();
    await page.goto('/member/suns');
    await expect(page.getByText('10', { exact: true })).toBeVisible();
    await expect(page.getByText('旅行获得', { exact: true })).toHaveCount(3);
    timings.member_reads_ms = Date.now() - started;
    await admin.goto('/admin/activities');
    await admin.getByRole('link', { name: '创建活动', exact: true }).click();
    await admin.getByLabel('活动名称').fill('A13 VIP 聚会');
    await admin
        .getByLabel('开始时间（奥克兰）', { exact: true })
        .fill(meta.activity);
    await admin.getByLabel('容量', { exact: true }).fill('1');
    await confirm(admin, '创建活动');
    await expect(
        admin.getByText('结束：未设置', { exact: true }),
    ).toBeVisible();
    await admin.getByRole('link', { name: '发布活动', exact: true }).click();
    await confirm(admin, '发布活动');
    await expect(admin.getByText('已发布', { exact: true })).toBeVisible();
    const activityAdmin = admin.url();
    await page.goto('/member/activities');
    await page.getByRole('link', { name: '查看活动详情' }).click();
    started = Date.now();
    await page
        .getByRole('button', { name: '确认我的报名', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByText('您已确认报名。确认记录已保存。', { exact: true }),
    ).toBeVisible();
    timings.activity_ms = Date.now() - started;
    await expect(page.getByRole('button', { name: /取消报名/ })).toHaveCount(0);
    await expect(page.getByText('剩余名额：0 / 1')).toBeVisible();
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth,
        ),
    ).toBe(true);
    await page.screenshot({
        path: test.info().outputPath('member-earned-vip-activity.png'),
        fullPage: true,
    });
    await admin.goto(activityAdmin);
    await expect(
        admin.getByText('容量 1 · 已确认 1 · 剩余 0', { exact: true }),
    ).toBeVisible();
    expect(evidence().registrations).toEqual(['Confirmed']);
    const before = evidence();
    expect(before.notifications.length).toBeGreaterThan(0);
    expect(
        before.notifications.some(
            (n: { notification_type: string }) =>
                n.notification_type === 'activity.registration-confirmed',
        ),
    ).toBe(true);
    expect(
        before.notifications.every(
            (n: { delivery_status: string }) => n.delivery_status === 'Pending',
        ),
    ).toBe(true);
    started = Date.now();
    const delivered = evidence('deliver');
    timings.delivery_ms = Date.now() - started;
    expect(new Set(delivered.recipient_counts).size).toBe(1);
    expect(delivered.processes[0].queued).toBe(before.notifications.length);
    expect(delivered.processes[2].queued).toBe(0);
    const after = evidence();
    expect(after.notifications).toHaveLength(before.notifications.length);
    expect(
        after.notifications.every(
            (n: { delivery_status: string }) =>
                n.delivery_status === 'Delivered',
        ),
    ).toBe(true);
    expect(after.rewards).toEqual(settled.rewards);
    expect(after.payments).toBe(1);
    expect(after.pending_jobs).toBe(0);
    expect(after.failed_jobs).toBe(0);
    await page.goto('/member/notifications');
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    for (const notification of after.notifications) {
        await expect(
            page.locator(
                'a[href="/member/notifications/' + notification.id + '"]',
            ),
        ).toBeVisible();
    }
    await admin.goto('/admin/inbox');
    await expect(admin.getByRole('heading', { level: 1 })).toBeVisible();
    expect(errors).toEqual([]);
    await test.info().attach('persisted-evidence-and-timings', {
        body: JSON.stringify(
            { ...after, timings, delivery: delivered },
            null,
            2,
        ),
        contentType: 'application/json',
    });
    await test.info().attach('http-query-metrics', {
        path: join(directory, 'http-metrics.jsonl'),
        contentType: 'application/x-ndjson',
    });
    await adminContext.close();
});
