import { expect, test } from '@playwright/test';

test('Admin bounded membership history and versioned settings mutations', async ({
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
    await page.goto('/admin/customers');
    await page
        .getByRole('link', { name: 'Admin Grant Customer', exact: true })
        .click();
    await page.getByRole('link', { name: '会员管理', exact: true }).click();
    await expect(
        page.getByRole('heading', { name: '当前 Normal', exact: true }),
    ).toBeVisible();
    await page
        .getByLabel('历史客户依据')
        .fill('Verified original archive reviewed by Admin');
    await page.getByLabel('授予原因').fill('First historical grant');
    await page.getByRole('button', { name: '核对并首次授予手动 VIP' }).click();
    await expect(page.getByRole('dialog')).toBeVisible();
    await expect(
        page.getByRole('button', { name: '取消', exact: true }),
    ).toBeFocused();
    await page.getByRole('button', { name: '取消', exact: true }).click();
    await expect(
        page.getByText('尚无手动 VIP 授权', { exact: true }),
    ).toBeVisible();
    await page.getByRole('button', { name: '核对并首次授予手动 VIP' }).click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByRole('button', { name: '核对并首次授予手动 VIP' }),
    ).toHaveCount(0);
    await expect(page.getByText('当前未覆盖', { exact: true })).toBeVisible();
    await expect(page.getByText(/保护开始：/)).toBeVisible();
    await page.screenshot({
        path: 'test-results/a6-membership.png',
        fullPage: true,
    });
    await page.getByLabel('评估原因').fill('Current evaluation');
    await page.getByRole('button', { name: '核对并重新评估当前会员' }).click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(page.getByLabel('评估原因')).toHaveValue('');

    await page.getByRole('link', { name: '核实历史导入', exact: true }).click();
    await page.getByLabel('来源档案名称').fill('browser-archive');
    await page.getByLabel('原始记录编号').fill('first-record');
    await page.getByLabel('出行日期', { exact: true }).fill('2020-01-02');
    await page
        .getByLabel('核实依据', { exact: true })
        .fill('Checked original register');
    await page.getByLabel('本次导入原因').fill('Verified import');
    await page.getByRole('button', { name: '核对并导入核实记录' }).click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(page).toHaveURL(/\/travel$/);
    await page.getByRole('link', { name: '查看记录', exact: true }).click();
    await page.getByRole('link', { name: '核实事实更正', exact: true }).click();
    await page.getByLabel('更正后的出行日期').fill('2020-01-03');
    await page.getByLabel('更正原因').fill('Verified clerical date correction');
    await page.getByRole('button', { name: '核对并保存核实更正' }).click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByText('2020-01-02 / Valid → 2020-01-03 / Valid'),
    ).toBeVisible();
    await page.screenshot({
        path: 'test-results/a6-correction.png',
        fullPage: true,
    });

    await page.getByRole('link', { name: '系统设置', exact: true }).click();
    await page
        .getByLabel('变更原因', { exact: true })
        .fill('Initial approved baseline');
    await page.getByRole('button', { name: '核对并新增单位值版本' }).click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(page.getByText(/当前值 NZ\$1.00 · 版本 1/)).toBeVisible();
    await page.getByLabel('单位值', { exact: true }).fill('1.25');
    await page
        .getByLabel('变更原因', { exact: true })
        .fill('Approved new version');
    await page.getByRole('button', { name: '核对并新增单位值版本' }).click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(page.getByText(/当前值 NZ\$1.25 · 版本 2/)).toBeVisible();
    await expect(
        page
            .getByRole('table', { name: '单位值版本历史', exact: true })
            .getByRole('row'),
    ).toHaveCount(3);
    // Real Laravel/Inertia POSTs, redirects and reloads; no mocked transport.
    const vip = page.getByRole('region', { name: 'VIP 团费折扣', exact: true });
    await expect(vip.getByLabel('团费折扣百分比（%）')).toHaveValue('10.0');
    await vip
        .getByLabel('VIP 折扣变更原因')
        .fill('Explicit isolated VIP baseline');
    await vip
        .getByRole('button', { name: '核对并初始化 VIP 折扣', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(vip.getByText(/当前折扣 10.0% · 版本 1/)).toBeVisible();
    await page.reload();
    await expect(vip.getByText(/当前折扣 10.0% · 版本 1/)).toBeVisible();
    await vip.getByLabel('团费折扣百分比（%）').fill('101');
    await vip.getByLabel('VIP 折扣变更原因').fill('Refused out-of-range value');
    await vip
        .getByRole('button', { name: '核对并新增 VIP 折扣版本', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        vip.getByText('请输入 0 至 100 的折扣百分比，最多一位小数。'),
    ).toBeVisible();
    await expect(vip.getByText(/当前折扣 10.0% · 版本 1/)).toBeVisible();
    await vip.getByLabel('团费折扣百分比（%）').fill('9.5');
    await vip
        .getByLabel('VIP 折扣变更原因')
        .fill('Approved isolated VIP update');
    await vip
        .getByRole('button', { name: '核对并新增 VIP 折扣版本', exact: true })
        .click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(vip.getByText(/当前折扣 9.5% · 版本 2/)).toBeVisible();
    await page.reload();
    await expect(vip.getByText(/当前折扣 9.5% · 版本 2/)).toBeVisible();
    const vipHistory = vip.getByRole('table', {
        name: 'VIP 折扣版本历史',
        exact: true,
    });
    await expect(vipHistory.getByRole('row')).toHaveCount(3);
    await expect(
        vipHistory.getByRole('cell', { name: '10.0%', exact: true }),
    ).toBeVisible();
    await expect(
        vipHistory.getByRole('cell', { name: '9.5%', exact: true }),
    ).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({
        path: 'test-results/a6-settings-mobile.png',
        fullPage: true,
    });
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await expect(
        page.getByRole('button', { name: /续期|撤回|删除|退款|调整余额/ }),
    ).toHaveCount(0);
    expect(errors).toEqual([]);
});
