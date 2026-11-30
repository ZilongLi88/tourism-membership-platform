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
        input: 'virtual:registration-entry',
        plugins: [
            {
                name: 'isolated-registration',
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
                    if (id === 'virtual:registration-entry')
                        return `
                    import React from 'react';
                    import {createRoot} from 'react-dom/client';
                    import Registration from '@/pages/Auth/register';
                    const locale=location.search.includes('en')?'en':'zh';
                    window.fixtureErrors={phone:locale==='en'?'Enter a valid New Zealand mobile number in local or +64 format.':'请输入有效的新西兰手机号码，可使用本地或 +64 格式。'};
                    createRoot(document.getElementById('root')).render(React.createElement(Registration,{stage:'details',continuation:null,operation_key:null,locale,today:'2026-11-16'}));`;
                    if (id === 'virtual:shell')
                        return `export default ({children})=>children;`;
                    if (id === 'virtual:inertia')
                        return `
                    import React,{useState} from 'react';
                    export const Link=({children,href})=>React.createElement('a',{href},children);
                    export function useForm(initial){const [data,set]=useState(initial);return {
                        data, errors:window.fixtureErrors, processing:false, clearErrors:()=>{}, reset:()=>{}, transform:()=>{}, setData:(key,value)=>set(old=>({...old,[key]:value})),
                        post:(url,options)=>{window.submission={url,headers:options.headers};}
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
    test(`renders safe inline phone errors and constraints in ${locale}`, async ({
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
        const phone = page.locator('#registration-phone');
        await expect(phone).toHaveAttribute('aria-invalid', 'true');
        await expect(phone).toHaveAttribute('aria-describedby', 'phone-error');
        await expect(page.locator('#phone-error')).toHaveText(
            locale === 'en'
                ? 'Enter a valid New Zealand mobile number in local or +64 format.'
                : '请输入有效的新西兰手机号码，可使用本地或 +64 格式。',
        );
        await expect(
            page.locator('#registration-date_of_birth'),
        ).toHaveAttribute('max', '2026-11-16');
        for (const [field, length] of Object.entries({
            name: 512,
            phone: 64,
            email: 255,
            home_address: 1000,
            handoff: 4096,
        })) {
            await expect(
                page.locator(`#registration-${field}`),
            ).toHaveAttribute('maxlength', String(length));
        }
        for (const field of ['email', 'home_address', 'handoff'])
            await expect(
                page.locator(`#registration-${field}`),
            ).not.toHaveAttribute('required');
        await page.locator('#registration-name').fill('Fictional Example');
        await phone.fill('+64 (21) 123-4567');
        await page.locator('#registration-date_of_birth').fill('2999-01-01');
        expect(
            await page
                .locator('#registration-date_of_birth')
                .evaluate(
                    (node: HTMLInputElement) => node.validity.rangeOverflow,
                ),
        ).toBe(true);
        await page.locator('#registration-date_of_birth').fill('1990-12-31');
        expect(
            await phone.evaluate(
                (node: HTMLInputElement) => node.validity.patternMismatch,
            ),
        ).toBe(false);
        await page
            .getByRole('button', {
                name: locale === 'en' ? 'Continue' : '继续',
                exact: true,
            })
            .click();
        expect(
            await page.evaluate(
                () => (window as unknown as { submission: unknown }).submission,
            ),
        ).toEqual({
            url: '/register',
            headers: { 'X-Registration-Locale': locale },
        });
    });
}

for (const locale of ['zh', 'en']) {
    test(`native validation displays localized inline required and DOB errors in ${locale}`, async ({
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
        const submit = page.getByRole('button', {
            name: locale === 'en' ? 'Continue' : '继续',
            exact: true,
        });
        await submit.click();
        await expect(page.locator('#name-error')).toHaveText(
            locale === 'en' ? 'This field is required.' : '请填写此项。',
        );
        await expect(page.locator('#date_of_birth-error')).toHaveText(
            locale === 'en' ? 'This field is required.' : '请填写此项。',
        );
        await page.locator('#registration-name').fill('Fictional Example');
        await page.locator('#registration-phone').fill('0211234567');
        await page.locator('#registration-date_of_birth').fill('2999-01-01');
        await submit.click();
        await expect(page.locator('#date_of_birth-error')).toHaveText(
            locale === 'en'
                ? 'Enter a valid date of birth no later than today in Auckland.'
                : '请输入有效出生日期，不能晚于奥克兰今天的日期。',
        );
        expect(
            await page.evaluate(
                () => (window as unknown as { submission: unknown }).submission,
            ),
        ).toBeUndefined();
    });
}
