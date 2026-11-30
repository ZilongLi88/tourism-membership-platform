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
        input: 'virtual:vip-entry',
        plugins: [
            {
                name: 'isolated-vip-settings',
                resolveId(source) {
                    if (source.startsWith('virtual:')) return source;
                    if (source === '@inertiajs/react') return 'virtual:inertia';
                    if (source === '@/components/admin/customers')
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
                    if (id === 'virtual:vip-entry')
                        return `
                    import React from 'react';
                    import {createRoot} from 'react-dom/client';
                    import Settings from '@/pages/Admin/Settings/Index';
                    import {settingDisplay,settingInput} from '@/components/admin/pricing-setting-format';
                    window.settingDisplay=settingDisplay; window.settingInput=settingInput;
                    const v={id:'v1',value:'10.000000',version:1,effective_from:{label:'2026/10/21'},operator_name:'Test Admin',reason:'Initial policy'};
                    const existing=location.search.includes('existing');
                    const legacy=location.search.includes('legacy');
                    if(legacy) v.value='9.550000';
                    const sun={...v,value:legacy?'0.123456':'2.500000'};
                    const pagination={page:1,last_page:1,total:1,previous:null,next:null};
                    createRoot(document.getElementById('root')).render(React.createElement(Settings, {current:existing?sun:null,versions:{items:existing?[sun]:[],pagination},operation_key:'sun-key',vip:{current:existing?v:null,has_versions:existing,operation_key:'scoped-key',versions:{items:existing?[v]:[],pagination:{page:1,last_page:1,total:existing?1:0,previous:null,next:null}}}}));`;
                    if (id === 'virtual:shell')
                        return `export const Pagination=()=>null; export const CustomerShell=({children})=>children;`;
                    if (id === 'virtual:inertia')
                        return `
                    import React,{useState} from 'react';
                    export const Link=({children,href})=>React.createElement('a',{href},children);
                    export function useForm(initial){const [data,set]=useState(initial);return {
                        data, errors:{}, processing:false, setData:(key,value)=>set(old=>({...old,[key]:value})),
                        post:(url)=>{window.submission={url,data};}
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

for (const existing of [false, true]) {
    test(
        existing
            ? 'edits exact percentage and confirms versioned update'
            : 'requires reason and confirmation for explicit ten percent initialization',
        async ({ page }) => {
            await page.route('**/*', (route) =>
                route.fulfill({
                    contentType: 'text/html',
                    body: '<html><body><div id="root"></div></body></html>',
                }),
            );
            await page.goto(
                'https://vip.test/' + (existing ? '?existing' : ''),
            );
            await page.addScriptTag({ content: script });
            const value = page.getByLabel('团费折扣百分比（%）');
            await expect(value).toHaveValue('10.0');
            expect(
                await page.evaluate(() => Reflect.get(window, 'submission')),
            ).toBeUndefined();
            if (existing) {
                await value.fill('9.5');
                await expect(
                    page.getByText('授权操作员：Test Admin', { exact: false }),
                ).toBeVisible();
            } else await expect(value).toHaveAttribute('readonly', '');
            await page.getByRole('button', { name: /核对并.*VIP/ }).click();
            await expect(page.getByRole('dialog')).toHaveCount(0);
            await page
                .getByLabel('VIP 折扣变更原因')
                .fill('Reviewed demonstration policy');
            await page.getByRole('button', { name: /核对并.*VIP/ }).click();
            await expect(page.getByRole('dialog')).toBeVisible();
            expect(
                await page.evaluate(() => Reflect.get(window, 'submission')),
            ).toBeUndefined();
            await page
                .getByRole('button', { name: '确认', exact: true })
                .click();
            expect(
                await page.evaluate(() => Reflect.get(window, 'submission')),
            ).toEqual({
                url: '/admin/settings/vip-discount',
                data: {
                    operation_key: 'scoped-key',
                    mode: existing ? 'update' : 'initialize',
                    value: existing ? '9.5' : '10.0',
                    reason: 'Reviewed demonstration policy',
                    confirmed: true,
                },
            });
        },
    );
}

async function openSettings(
    page: import('@playwright/test').Page,
    query = '?existing',
) {
    await page.route('**/*', (route) =>
        route.fulfill({
            contentType: 'text/html',
            body: '<html><body><div id="root"></div></body></html>',
        }),
    );
    await page.goto('https://vip.test/' + query);
    await page.addScriptTag({ content: script });
}

test('formats Sun current input confirmation and history to two decimal places', async ({
    page,
}) => {
    await openSettings(page);
    await expect(
        page.getByText('当前值 NZ$2.50', { exact: false }),
    ).toBeVisible();
    await expect(
        page.getByRole('cell', { name: 'NZ$2.50', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('cell', { name: '10.0%', exact: true }),
    ).toBeVisible();
    const input = page.getByLabel('单位值', { exact: true });
    await expect(input).toHaveValue('2.50');
    await input.fill('1');
    await input.press('Tab');
    await expect(input).toHaveValue('1.00');
    await page
        .getByLabel('变更原因', { exact: true })
        .fill('Reviewed Sun value');
    await page.getByRole('button', { name: '核对并新增单位值版本' }).click();
    await expect(page.getByRole('dialog')).toContainText('NZ$1.00');
    await page.getByRole('button', { name: '确认', exact: true }).click();
    expect(
        await page.evaluate(() => Reflect.get(window, 'submission')),
    ).toMatchObject({
        url: '/admin/settings/sun-value',
        data: { value: '1.00' },
    });
});

test('retains incompatible historical precision visibly and never pre-fills a rounded replacement', async ({
    page,
}) => {
    await openSettings(page, '?existing&legacy');
    await expect(
        page.getByText('当前折扣 9.550000%', { exact: false }),
    ).toBeVisible();
    await expect(
        page.getByText('当前值 NZ$0.123456', { exact: false }),
    ).toBeVisible();
    await expect(
        page.getByRole('cell', { name: '9.550000%（历史原值）', exact: true }),
    ).toBeVisible();
    await expect(
        page.getByRole('cell', {
            name: 'NZ$0.123456（历史原值）',
            exact: true,
        }),
    ).toBeVisible();
    await expect(page.getByLabel('团费折扣百分比（%）')).toBeEmpty();
    await expect(page.getByLabel('单位值', { exact: true })).toBeEmpty();
    expect(
        await page.evaluate(() => Reflect.get(window, 'submission')),
    ).toBeUndefined();
});

test('does not round excess input precision or open confirmation for it', async ({
    page,
}) => {
    await openSettings(page);
    for (const [label, value, button] of [
        ['团费折扣百分比（%）', '9.55', '核对并新增 VIP 折扣版本'],
        ['单位值', '1.001', '核对并新增单位值版本'],
    ]) {
        const input = page.getByLabel(label, { exact: true });
        await input.fill(value);
        await input.press('Tab');
        await expect(input).toHaveValue(value);
        await page
            .getByLabel(label === '单位值' ? '变更原因' : 'VIP 折扣变更原因', {
                exact: true,
            })
            .fill('Invalid precision');
        await page.getByRole('button', { name: button, exact: true }).click();
        await expect(page.getByRole('dialog')).toHaveCount(0);
    }
    expect(
        await page.evaluate(() => Reflect.get(window, 'submission')),
    ).toBeUndefined();
});

test('formats exact boundaries and flags out-of-range historical values without rounding', async ({
    page,
}) => {
    await openSettings(page);
    for (const [kind, raw, text, legacy] of [
        ['vip', '0.000000', '0.0', false],
        ['vip', '9.500000', '9.5', false],
        ['vip', '100.000000', '100.0', false],
        ['sun', '0.010000', '0.01', false],
        ['sun', '1.000000', '1.00', false],
        ['sun', '5.250000', '5.25', false],
        ['sun', '10.000000', '10.00', false],
        ['sun', '12.500000', '12.500000', true],
        ['sun', '0.001000', '0.001000', true],
        ['sun', '0.000000', '0.000000', true],
    ]) {
        expect(
            await page.evaluate(
                ({ kind, raw }) =>
                    Reflect.get(window, 'settingDisplay')(raw, kind),
                { kind, raw },
            ),
        ).toEqual({ text, legacy });
    }
});
