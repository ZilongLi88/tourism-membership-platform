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
        input: 'virtual:dob-entry',
        plugins: [
            {
                name: 'isolated-booking-dob',
                resolveId(source) {
                    if (source.startsWith('virtual:')) return source;
                    if (source === '@inertiajs/react') return 'virtual:inertia';
                    if (source === '@/components/admin/catalog')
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
                    if (id === 'virtual:dob-entry')
                        return `
                    import React from 'react';
                    import {createRoot} from 'react-dom/client';
                    import Create from '@/pages/Admin/Bookings/Create';
                    createRoot(document.getElementById('root')).render(React.createElement(Create, {
                        intent:'isolated-dob', operation_key:'isolated-key', input:null, preview:null, completed:false
                    }));`;
                    if (id === 'virtual:shell')
                        return `export const catalogLink=''; export const CatalogShell=({children})=>children;`;
                    if (id === 'virtual:inertia')
                        return `
                    import React,{useState} from 'react';
                    export const Link=({children,href})=>React.createElement('a',{href},children);
                    export function useForm(initial){const [data,set]=useState(initial);return {
                        data, errors:{}, processing:false, setData:(key,value)=>set(old=>({...old,[key]:value})),
                        post:()=>{throw Error('Business mutation is outside this isolated test');}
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

test.beforeEach(async ({ page }) => {
    await page.route('**/*', async (route) => {
        const url = new URL(route.request().url());
        if (url.origin !== 'https://dob.test') return route.abort();
        if (url.pathname === '/admin/bookings/options') {
            return route.fulfill({
                json: { items: [], page: 1, last_page: 1 },
            });
        }
        return route.fulfill({
            contentType: 'text/html',
            body: '<html><body><div id="root"></div></body></html>',
        });
    });
    await page.goto('https://dob.test');
    await page.addScriptTag({ content: script });
});

for (const year of ['1900', '1950', '1999', '2000']) {
    test(`types ${year} without rewriting partial years and searches using ISO date`, async ({
        page,
    }) => {
        const dob = page.getByLabel('出生日期（年/月/日）', { exact: true });
        await expect(dob).toHaveAttribute('type', 'text');
        for (let i = 0; i < year.length; i++) {
            await dob.pressSequentially(year[i]);
            await expect(dob).toHaveValue(year.slice(0, i + 1));
        }
        await dob.pressSequentially('/06/15');
        const sent = page.waitForRequest('**/admin/bookings/options?**');
        await page
            .getByRole('button', { name: '搜索客户', exact: true })
            .click();
        expect(
            new URL((await sent).url()).searchParams.get('date_of_birth'),
        ).toBe(`${year}-06-15`);
        await expect(dob).toHaveValue(`${year}/06/15`);
    });
}

for (const invalid of [
    '19',
    '1950/06',
    '50/06/15',
    '1950/6/15',
    '1950/02/30',
    '1900/02/29',
    '1999/02/29',
    '2000/13/01',
    '2000/00/15',
    '2000/01/00',
    '1950-06-15',
]) {
    test(`rejects ${invalid} inline without a lookup request`, async ({
        page,
    }) => {
        let requests = 0;
        page.on('request', (request) => {
            if (request.url().includes('/admin/bookings/options')) requests++;
        });
        const dob = page.getByLabel('出生日期（年/月/日）', { exact: true });
        await dob.fill(invalid);
        await page
            .getByRole('button', { name: '搜索客户', exact: true })
            .click();
        await expect(page.getByRole('alert')).toContainText(
            '请输入完整有效的出生日期',
        );
        await expect(dob).toHaveAttribute('aria-invalid', 'true');
        await expect(dob).toHaveValue(invalid);
        expect(requests).toBe(0);
    });
}

test('accepts leap day and clearing an invalid DOB restores optional lookup', async ({
    page,
}) => {
    const dob = page.getByLabel('出生日期（年/月/日）', { exact: true });
    await dob.fill('2000/02/29');
    let sent = page.waitForRequest('**/admin/bookings/options?**');
    await page.getByRole('button', { name: '搜索客户', exact: true }).click();
    expect(new URL((await sent).url()).searchParams.get('date_of_birth')).toBe(
        '2000-02-29',
    );
    await dob.fill('1900/02/29');
    await page.getByRole('button', { name: '搜索客户', exact: true }).click();
    await expect(page.getByRole('alert')).toBeVisible();
    await dob.clear();
    await expect(page.getByRole('alert')).toHaveCount(0);
    sent = page.waitForRequest('**/admin/bookings/options?**');
    await page.getByRole('button', { name: '搜索客户', exact: true }).click();
    expect(new URL((await sent).url()).searchParams.get('date_of_birth')).toBe(
        '',
    );
});

test('pastes a complete Chinese-format DOB unchanged', async ({
    page,
    context,
}) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write'], {
        origin: 'https://dob.test',
    });
    await page.evaluate(() => navigator.clipboard.writeText('1950/06/15'));
    const dob = page.getByLabel('出生日期（年/月/日）', { exact: true });
    await dob.focus();
    await page.keyboard.press('ControlOrMeta+V');
    await expect(dob).toHaveValue('1950/06/15');
    const sent = page.waitForRequest('**/admin/bookings/options?**');
    await page.getByRole('button', { name: '搜索客户', exact: true }).click();
    expect(new URL((await sent).url()).searchParams.get('date_of_birth')).toBe(
        '1950-06-15',
    );
});

test('adds separators during uninterrupted compact keyboard entry', async ({
    page,
}) => {
    const dob = page.getByLabel('出生日期（年/月/日）', { exact: true });
    await dob.focus();
    const expected = [
        '1',
        '19',
        '196',
        '1960',
        '1960/0',
        '1960/08',
        '1960/08/1',
        '1960/08/13',
    ];
    for (let i = 0; i < expected.length; i++) {
        await page.keyboard.type('19600813'[i]);
        await expect(dob).toHaveValue(expected[i]);
        expect(
            await dob.evaluate(
                (input: HTMLInputElement) => input.selectionStart,
            ),
        ).toBe(expected[i].length);
    }
    const sent = page.waitForRequest('**/admin/bookings/options?**');
    await page.getByRole('button', { name: '搜索客户', exact: true }).click();
    expect(new URL((await sent).url()).searchParams.get('date_of_birth')).toBe(
        '1960-08-13',
    );
});

test('edits year digits without shifting month/day and replaces selected digits', async ({
    page,
}) => {
    const dob = page.getByLabel('出生日期（年/月/日）', { exact: true });
    await dob.pressSequentially('19600813');
    await dob.press('Home');
    await page.keyboard.press('ArrowRight');
    await page.keyboard.press('Delete');
    await expect(dob).toHaveValue('160/08/13');
    await page.getByRole('button', { name: '搜索客户', exact: true }).click();
    await expect(page.getByRole('alert')).toBeVisible();
    await dob.focus();
    await page.keyboard.press('Home');
    await page.keyboard.press('ArrowRight');
    await page.keyboard.type('9');
    await expect(dob).toHaveValue('1960/08/13');
    await page.keyboard.press('Home');
    for (let i = 0; i < 4; i++) await page.keyboard.press('Shift+ArrowRight');
    await page.keyboard.type('1950');
    await expect(dob).toHaveValue('1950/08/13');
    expect(
        await dob.evaluate((input: HTMLInputElement) => input.selectionStart),
    ).toBe(4);
});

test('backspace and delete cross separators without moving digits between date segments', async ({
    page,
}) => {
    const dob = page.getByLabel('出生日期（年/月/日）', { exact: true });
    await dob.pressSequentially('19600813');
    await dob.press('Home');
    for (let i = 0; i < 5; i++) await page.keyboard.press('ArrowRight');
    await page.keyboard.press('Backspace');
    await expect(dob).toHaveValue('196/08/13');
    await page.keyboard.type('0');
    await expect(dob).toHaveValue('1960/08/13');
    await page.keyboard.press('Delete');
    await expect(dob).toHaveValue('1960/8/13');
    await page.keyboard.type('0');
    await expect(dob).toHaveValue('1960/08/13');
    for (let i = 0; i < 10; i++) await page.keyboard.press('ArrowRight');
    await page.keyboard.type('9');
    await expect(dob).toHaveValue('1960/08/139');
    await page.getByRole('button', { name: '搜索客户', exact: true }).click();
    await expect(page.getByRole('alert')).toBeVisible();
});

test('pastes compact dates and partial replacements without silently reinterpreting them', async ({
    page,
    context,
}) => {
    await context.grantPermissions(['clipboard-read', 'clipboard-write'], {
        origin: 'https://dob.test',
    });
    const dob = page.getByLabel('出生日期（年/月/日）', { exact: true });
    await dob.focus();
    await page.evaluate(() => navigator.clipboard.writeText('19600813'));
    await page.keyboard.press('ControlOrMeta+V');
    await expect(dob).toHaveValue('1960/08/13');
    await page.keyboard.press('Home');
    for (let i = 0; i < 4; i++) await page.keyboard.press('Shift+ArrowRight');
    await page.evaluate(() => navigator.clipboard.writeText('1999'));
    await page.keyboard.press('ControlOrMeta+V');
    await expect(dob).toHaveValue('1999/08/13');
    await page.keyboard.press('ControlOrMeta+A');
    await page.evaluate(() => navigator.clipboard.writeText('19000229'));
    await page.keyboard.press('ControlOrMeta+V');
    await expect(dob).toHaveValue('1900/02/29');
    await page.getByRole('button', { name: '搜索客户', exact: true }).click();
    await expect(page.getByRole('alert')).toBeVisible();
    await dob.press('ControlOrMeta+A');
    await page.keyboard.press('Backspace');
    await expect(dob).toHaveValue('');
});
