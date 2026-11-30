import { expect, test } from '@playwright/test';
import { existsSync } from 'node:fs';
import { resolve } from 'node:path';
import { createRequire } from 'node:module';
import { rolldown } from 'rolldown';

const require = createRequire(import.meta.url);
let script: string;

test.beforeAll(async () => {
    // Render the real Create page, including its actual lookup handler. Only Inertia
    // navigation/forms and the surrounding layout are replaced; no business API runs.
    const bundle = await rolldown({
        input: 'virtual:password-entry',
        plugins: [
            {
                name: 'isolated-password',
                resolveId(source) {
                    if (source.startsWith('virtual:')) return source;
                    if (source === '@inertiajs/react') return 'virtual:inertia';
                    if (source === '@/layouts/public-layout')
                        return 'virtual:shell';
                    if (source.startsWith('@/')) {
                        const base = resolve('resources/js', source.slice(2));
                        return ['', '.ts', '.tsx']
                            .map((ext) => base + ext)
                            .find(existsSync);
                    }
                    if (['react', 'react-dom/client'].includes(source))
                        return require.resolve(source);
                },
                load(id) {
                    if (id === 'virtual:password-entry')
                        return `
                    import React from 'react';
                    import {createRoot} from 'react-dom/client';
                    import Registration from '@/pages/Auth/register';
                    const locale=new URLSearchParams(location.search).has('en')?'en':'zh';
                    const intent=location.search.includes('intent-expired');
                    const proof=location.search.includes('proof-expired');
                    createRoot(document.getElementById('root')).render(React.createElement(Registration,{stage:intent?'details':proof?'otp':'complete',continuation:'fictional-continuation',operation_key:'fictional-operation',locale,today:'2026-11-16',restart_reason:intent?'intent_unavailable':proof?'proof_expired':null,password_requirements:{minimum:8,en:['At least 8 characters.','Enter exactly the same password again to confirm.'],zh:['至少8个字符。','再次输入完全相同的密码进行确认。']}}));`;
                    if (id === 'virtual:shell')
                        return `export default ({children})=>children;`;
                    if (id === 'virtual:inertia')
                        return `
                    import React,{useState} from 'react'; export const Link=({href,children,...props})=>React.createElement('a',{href,...props},children);
                    export function useForm(initial){const [data,set]=useState(initial);const [errors,setErrors]=useState({});return {
                        data, errors, processing:false, clearErrors:()=>setErrors({}),
                        reset:(...fields)=>set(old=>({...old,...Object.fromEntries(fields.map(f=>[f,'']))})),
                        transform:()=>{}, setData:(key,value)=>set(old=>({...old,[key]:value})),
                        post:(url,options)=>{window.submission={url};if(!location.search.includes('success')){const message=new URLSearchParams(location.search).has('en')?'The passwords do not match. Enter both passwords again.':'两次输入的密码不一致，请重新输入并确认。';setErrors({password_confirmation:message});options?.onError?.({password_confirmation:message});}options?.onFinish?.();}
                    };}`;
                },
            },
        ],
    });
    const result = await bundle.generate({ format: 'iife' });
    script =
        'var process={env:{NODE_ENV:"development"}};' + result.output[0].code;
    await bundle.close();
});

for (const locale of ['zh', 'en']) {
    test(`password failure remains on Step 3 with localized error and cleared fields (${locale})`, async ({
        page,
    }) => {
        await page.route('**/*', (route) =>
            route.fulfill({
                contentType: 'text/html',
                body: '<div id="root"></div>',
            }),
        );
        await page.goto(`https://registration.test/?${locale}`);
        await page.addScriptTag({ content: script });
        await expect(
            page.getByRole('heading', {
                name: locale === 'en' ? 'Password requirements' : '密码要求',
            }),
        ).toBeVisible();
        await page
            .locator('#registration-password')
            .fill('fictional-password-A');
        await page
            .locator('#registration-password_confirmation')
            .fill('fictional-password-B');
        await page
            .getByRole('button', {
                name: locale === 'en' ? 'Complete registration' : '完成注册',
                exact: true,
            })
            .click();
        await expect(page.locator('#password_confirmation-error')).toHaveText(
            locale === 'en'
                ? 'The passwords do not match. Enter both passwords again.'
                : '两次输入的密码不一致，请重新输入并确认。',
        );
        await expect(page.locator('#registration-password')).toHaveValue('');
        await expect(
            page.locator('#registration-password_confirmation'),
        ).toHaveValue('');
        await expect(
            page.getByRole('alert').filter({
                hasText:
                    locale === 'en'
                        ? 'Registration was not completed'
                        : '注册尚未完成',
            }),
        ).toBeVisible();
        await expect(page.getByRole('status').first()).toContainText(
            locale === 'en' ? 'Step 3' : '第 3',
        );
    });
    for (const expiry of ['intent-expired', 'proof-expired']) {
        test(`expired flow explains recovery (${locale}, ${expiry})`, async ({
            page,
        }) => {
            await page.route('**/*', (route) =>
                route.fulfill({
                    contentType: 'text/html',
                    body: '<div id="root"></div>',
                }),
            );
            await page.goto(`https://registration.test/?${locale}&${expiry}`);
            await page.addScriptTag({ content: script });
            await expect(page.getByRole('alert')).toContainText(
                locale === 'en' ? 'expired' : '过期',
            );
            await expect(page.locator('#registration-password')).toHaveCount(0);
            if (expiry === 'proof-expired')
                await expect(
                    page.getByRole('button', {
                        name:
                            locale === 'en'
                                ? 'Restart registration'
                                : '重新开始注册',
                    }),
                ).toBeVisible();
            else await expect(page.locator('#registration-name')).toBeVisible();
        });
    }
}
test('successful submission retains password clearing without an error notice', async ({
    page,
}) => {
    await page.route('**/*', (route) =>
        route.fulfill({
            contentType: 'text/html',
            body: '<div id="root"></div>',
        }),
    );
    await page.goto('https://registration.test/?en&success');
    await page.addScriptTag({ content: script });
    await page
        .locator('#registration-password')
        .fill('fictional-valid-password');
    await page
        .locator('#registration-password_confirmation')
        .fill('fictional-valid-password');
    await page
        .getByRole('button', { name: 'Complete registration', exact: true })
        .click();
    await expect(page.locator('#registration-password')).toHaveValue('');
    await expect(
        page.locator('#registration-password_confirmation'),
    ).toHaveValue('');
    await expect(page.getByRole('alert')).toHaveCount(0);
    expect(
        await page.evaluate(
            () => (window as unknown as { submission: unknown }).submission,
        ),
    ).toEqual({ url: '/register/complete' });
});
