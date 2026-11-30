import { execFileSync } from 'node:child_process';
import { expect, test } from '@playwright/test';
function code(phone: string) {
    return execFileSync('php', ['tests/Support/read-a4-code.php', phone], {
        env: { ...process.env, A4_BROWSER_CAPTURE: '1' },
        encoding: 'utf8',
    });
}
for (const ambiguous of [false, true]) {
    test(`recovery ${ambiguous ? 'disambiguates before OTP' : 'resets a unique identity'} and returns to login`, async ({
        page,
    }) => {
        await page.goto('/recovery');
        await page
            .getByLabel('姓名', { exact: true })
            .fill(ambiguous ? 'Shared Name' : 'Jane Smith');
        await page.getByLabel('出生日期').fill('1990-02-03');
        await page.getByRole('button', { name: '继续', exact: true }).click();
        const phone = ambiguous ? '+64217654321' : '+64211234567';
        if (ambiguous) {
            await expect(
                page.getByText('需要补充信息，请填写手机号码。'),
            ).toBeVisible();
            await page.getByLabel('手机号码', { exact: true }).fill(phone);
            await page
                .getByRole('button', { name: '继续', exact: true })
                .click();
        }
        await page.getByRole('button', { name: '请求／重发验证码' }).click();
        await expect(
            page.getByRole('button', { name: '请求／重发验证码' }),
        ).toBeEnabled();
        await page.getByLabel('验证码', { exact: true }).fill(code(phone));
        await page.getByRole('button', { name: '继续', exact: true }).click();
        await page
            .getByLabel('新密码', { exact: true })
            .fill('browser-new-password');
        await page.getByLabel('确认新密码').fill('browser-new-password');
        await page.getByRole('button', { name: '保存新密码' }).click();
        await expect(page).toHaveURL(/\/login$/);
        await page.goto('/member');
        await expect(page).toHaveURL(/\/login$/);
        await page
            .getByLabel('姓名', { exact: true })
            .fill(ambiguous ? 'Shared Name' : 'Jane Smith');
        await page.getByLabel('出生日期').fill('1990-02-03');
        await page
            .getByLabel('密码', { exact: true })
            .fill('browser-new-password');
        await page.getByRole('button', { name: '登录', exact: true }).click();
        if (ambiguous) {
            await page
                .getByLabel('完整电话号码（如需要）', { exact: true })
                .fill(phone);
            await page
                .getByLabel('密码', { exact: true })
                .fill('browser-new-password');
            await page
                .getByRole('button', { name: '登录', exact: true })
                .click();
        }
        await expect(page).toHaveURL(/\/member$/);
    });
}
test('own profile updates contact and confirms replacement phone separately', async ({
    page,
}) => {
    await page.goto('/login');
    await page.getByLabel('姓名', { exact: true }).fill('Profile Member');
    await page.getByLabel('出生日期').fill('1990-02-03');
    await page.getByLabel('密码', { exact: true }).fill(' exact-password ');
    await page.getByRole('button', { name: '登录', exact: true }).click();
    await expect(page).toHaveURL(/\/member$/);
    await page.goto('/member/profile');
    await page.getByLabel('电子邮箱（选填）').fill('profile@example.test');
    await page.getByRole('button', { name: '保存资料' }).click();
    await expect(page.getByText('操作已完成。')).toBeVisible();
    await expect(page.getByRole('button', { name: '保存资料' })).toBeEnabled();
    await expect(page.getByLabel('电子邮箱（选填）')).toHaveValue(
        'profile@example.test',
    );
    await page.getByLabel('手机号码', { exact: true }).fill('+64219876543');
    await page
        .getByLabel('当前密码（修改身份信息时必填）')
        .fill(' exact-password ');
    await page.getByRole('button', { name: '保存资料' }).click();
    await expect(
        page.getByText('手机尚未验证，暂时不能用于找回密码。'),
    ).toBeVisible();
    await page.getByRole('button', { name: '请求手机验证码' }).click();
    await expect(page.getByLabel('验证码', { exact: true })).toBeVisible();
    await page.getByLabel('验证码', { exact: true }).fill(code('+64219876543'));
    await page.getByRole('button', { name: '验证手机', exact: true }).click();
    await expect(page.getByText('手机已验证', { exact: true })).toBeVisible();
});
