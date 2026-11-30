import { execFileSync } from 'node:child_process';
import { expect, test, type Page } from '@playwright/test';
async function admin(page: Page, name: string, kind: string) {
    await page.goto('/admin/login');
    await page.getByLabel('操作员邮箱').fill('a6-browser@example.test');
    await page
        .getByLabel('密码', { exact: true })
        .fill('a6-browser-fixture-password');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/admin$/);
    await page.goto('/admin/customers');
    await page.getByRole('link', { name, exact: true }).click();
    await page.getByRole('link', { name: kind, exact: true }).click();
}
async function evidence(page: Page) {
    await page
        .getByLabel('已完成的核实方法')
        .fill('Attended fixture identity review');
    await page.getByLabel('受控证据参考').fill('approved-test-fixture');
    await page.getByLabel('审核原因').fill('Verified same person');
    await page.getByRole('checkbox').check();
}
test('reviewed Guest handoff is consumed by A3 in the Customer browser', async ({
    page,
    browser,
}) => {
    await admin(page, 'Legacy Guest', '注册身份审核');
    await page.getByLabel('新西兰手机', { exact: true }).fill('0211234567');
    await page.getByLabel('出生日期').fill('1958-12-04');
    await evidence(page);
    await page.getByRole('button', { name: '核对并批准注册交接' }).click();
    await page.getByRole('button', { name: '取消', exact: true }).click();
    await expect(page.getByLabel('注册交接凭据', { exact: true })).toHaveCount(
        0,
    );
    await page.getByRole('button', { name: '核对并批准注册交接' }).click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    const handoff = await page
        .getByLabel('注册交接凭据', { exact: true })
        .inputValue();
    expect(handoff).not.toContain('Legacy Guest');
    const customer = await browser.newContext();
    const member = await customer.newPage();
    await member.goto('http://127.0.0.1:8019/register');
    await member.getByLabel('姓名', { exact: true }).fill('Legacy Guest');
    await member.getByLabel('新西兰手机号码').fill('0211234567');
    await member.getByLabel('出生日期').fill('1958-12-04');
    await member.getByLabel('工作人员提供的注册交接凭据（选填）').fill(handoff);
    await member.getByRole('button', { name: '继续', exact: true }).click();
    await member.getByRole('button', { name: '获取或重新发送验证码' }).click();
    await expect(
        member.getByRole('button', { name: '获取或重新发送验证码' }),
    ).toBeEnabled();
    const code = execFileSync(
        'php',
        ['tests/Support/read-a6-review-code.php', '+64211234567'],
        {
            env: { ...process.env, A6_REVIEW_BROWSER_CAPTURE: '1' },
            encoding: 'utf8',
        },
    );
    await member.getByLabel('8位验证码').fill(code);
    await member.getByRole('button', { name: '继续', exact: true }).click();
    await member
        .getByLabel('设置密码', { exact: true })
        .fill('guest-new-password');
    await member
        .getByLabel('确认密码', { exact: true })
        .fill('guest-new-password');
    await member.getByRole('button', { name: '完成注册', exact: true }).click();
    await expect(member).toHaveURL(/\/member$/);
    await expect(member.getByRole('heading', { level: 1 })).toBeVisible();
    await customer.close();
});
test('assisted recovery transfers no reset secret to Admin and lets only paired Customer set password', async ({
    page,
    browser,
}) => {
    const customer = await browser.newContext();
    const member = await customer.newPage();
    await member.goto('http://127.0.0.1:8019/recovery/assisted');
    await member.getByRole('button', { name: '开始安全配对' }).click();
    const pair = await member.getByLabel('浏览器配对码').inputValue();
    await admin(page, 'Assisted Recovery Customer', '账户恢复审核');
    await page.getByLabel('客户浏览器配对码').fill(pair);
    await evidence(page);
    await expect(page.locator('input[type=password]')).toHaveCount(0);
    await page.getByRole('button', { name: '核对并批准一次恢复授权' }).click();
    await page.getByRole('button', { name: '确认', exact: true }).click();
    await expect(
        page.getByText(
            '恢复授权已发送至已核实的客户浏览器。请客户刷新恢复页面，自行设置密码。',
        ),
    ).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    await page.screenshot({
        path: 'test-results/a6-recovery-review-mobile.png',
        fullPage: true,
    });
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= window.innerWidth,
        ),
    ).toBe(true);
    await member.getByRole('button', { name: '检查审核结果' }).click();
    await member
        .getByLabel('新密码', { exact: true })
        .fill('assisted-new-password');
    await member
        .getByLabel('确认新密码', { exact: true })
        .fill('assisted-new-password');
    await member.getByRole('button', { name: '保存新密码并返回登录' }).click();
    await expect(member).toHaveURL(/\/login$/);
    await member
        .getByLabel('姓名', { exact: true })
        .fill('Assisted Recovery Customer');
    await member.getByLabel('出生日期').fill('1990-02-03');
    await member
        .getByLabel('密码', { exact: true })
        .fill('assisted-new-password');
    await member.getByRole('button', { name: '登录', exact: true }).click();
    await expect(member).toHaveURL(/\/member$/);
    await customer.close();
});
