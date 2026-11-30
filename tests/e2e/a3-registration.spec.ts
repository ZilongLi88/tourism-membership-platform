import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { expect, test } from '@playwright/test';

for (const guest of [false, true]) {
    test(`real ${guest ? 'trusted Guest' : 'new Customer'} registration verifies phone and signs in`, async ({
        page,
    }) => {
        const errors: string[] = [];
        page.on('pageerror', (error) => errors.push(error.message));
        await page.goto('/register');
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            '会员注册',
        );
        const phone = guest ? '+64211234567' : '+64217654321';
        if (guest) {
            // A6-equivalent persisted approval is supplied by host fixture; no Customer UUID in browser.
            const handoff = readFileSync(
                join(tmpdir(), 'tourism-a3-browser', 'guest.capture'),
                'utf8',
            );
            await page.evaluate(async (handoff) => {
                const xsrf = document.cookie
                    .split('; ')
                    .find((value) => value.startsWith('XSRF-TOKEN='));
                await fetch('/register', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-XSRF-TOKEN': decodeURIComponent(
                            xsrf?.split('=').slice(1).join('=') ?? '',
                        ),
                    },
                    body: JSON.stringify({
                        name: 'New Member',
                        phone: '0211234567',
                        date_of_birth: '1958-12-04',
                        handoff,
                    }),
                });
            }, handoff);
            await page.reload();
        } else {
            await page
                .getByLabel('姓名', { exact: true })
                .fill('Browser Registration');
            await page.getByLabel('新西兰手机号码').fill(phone);
            await page.getByLabel('出生日期').fill('1958-12-04');
            await page
                .getByRole('button', { name: '继续', exact: true })
                .click();
        }
        await expect(page.getByLabel('8位验证码')).toBeVisible();
        await page
            .getByRole('button', { name: '获取或重新发送验证码' })
            .click();
        await expect(
            page.getByRole('button', { name: '获取或重新发送验证码' }),
        ).toBeEnabled();
        const code = execFileSync(
            'php',
            ['tests/Support/read-a3-code.php', phone],
            {
                env: { ...process.env, A3_BROWSER_CAPTURE: '1' },
                encoding: 'utf8',
            },
        );
        await page.getByLabel('8位验证码').fill(code);
        await page.getByRole('button', { name: '继续', exact: true }).click();
        await expect(page.getByLabel('设置密码')).toHaveAttribute(
            'autocomplete',
            'new-password',
        );
        await page.getByLabel('设置密码').fill('browser-registration-password');
        await page.getByLabel('确认密码').fill('browser-registration-password');
        await page
            .getByRole('button', { name: '完成注册', exact: true })
            .click();
        await expect(page).toHaveURL(/\/member$/);
        await expect(page.getByRole('heading', { level: 1 })).toHaveText(
            '会员首页',
        );
        await expect(page.getByText('会员账户', { exact: true })).toBeVisible();
        await expect(page.locator('body')).not.toContainText(
            'browser-registration-password',
        );
        expect(errors).toEqual([]);
    });
}
