import { test, expect } from '@playwright/test';
import { readFileSync, existsSync } from 'node:fs';
import { resolve } from 'node:path';
import { createRequire } from 'node:module';
import { rolldown } from 'rolldown';
import { compile } from '@tailwindcss/node';
import { Scanner } from '@tailwindcss/oxide';
const require = createRequire(import.meta.url);
let script: string;
let css: string;
test.beforeAll(async () => {
    const compiled = await compile(
        readFileSync('resources/css/app.css', 'utf8'),
        { base: resolve('resources/css'), onDependency: () => {} },
    );
    const scanner = new Scanner({
        sources: [
            {
                base: resolve('resources/js'),
                pattern: '**/*.{tsx,ts}',
                negated: false,
            },
        ],
    });
    css =
        compiled.build(scanner.scan()) +
        '\n' +
        readFileSync('resources/js/styles/member-portal.css', 'utf8');
    const bundle = await rolldown({
        input: 'virtual:entry',
        plugins: [
            {
                name: 'member-fixtures',
                resolveId(source) {
                    if (source.startsWith('virtual:')) return source;
                    if (source.endsWith('.css')) return 'virtual:css';
                    if (source === '@inertiajs/react') return 'virtual:inertia';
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
                    if (id === 'virtual:css') return '';
                    if (id === 'virtual:inertia')
                        return `import React from 'react';export const Link=({children,...props})=>React.createElement('a',props,children);export const Head=()=>null;export const router={on:()=>()=>{}};export const useForm=()=>({processing:false,post:()=>{}});export const usePage=()=>{const role=new URLSearchParams(location.search).get('role');return {url:location.pathname,props:{errors:{},auth:role==='guest'?{authenticated:false,principal:null}:{authenticated:true,principal:{type:role}},navigation:{catalog:'/tours',memberHome:role==='customer'?'/member':null}}}};`;
                    if (id === 'virtual:entry')
                        return `import React from 'react';import {createRoot} from 'react-dom/client';import Index from '@/pages/Public/Tours/Index';import Show from '@/pages/Public/Tours/Show';const departure={id:'departure',start_date:'2026-12-10',end_date:'2026-12-10',starts_at:{iso:'2026-12-10T09:00:00+13:00',label:'2026-12-10 09:00 NZDT'},ends_at:{iso:'2026-12-10T18:00:00+13:00',label:'2026-12-10 18:00 NZDT'},indicative_prices:{tour_fee:'125.00',ticket_fee:'15.00'}};const tour={id:'fixture',title:'湖畔一日游 · Lake day trip',description:'Fictional itinerary for isolated visual checks.',departure};const pagination={page:1,last_page:1,total:1,previous:null,next:null};createRoot(document.getElementById('root')).render(React.createElement(location.pathname==='/tours'?Index:Show,{catalog:{items:[tour],pagination},tour,departures:{items:[departure],pagination},period:'all',booking_entries:{departure:'/booking/departures/departure'}}));`;
                },
            },
        ],
    });
    const out = await bundle.generate({ format: 'iife' });
    script = 'var process={env:{NODE_ENV:"development"}};' + out.output[0].code;
    await bundle.close();
});

for (const width of [1440, 768, 390])
    for (const path of ['/tours', '/tours/fixture'])
        for (const role of ['guest', 'customer', 'operator'])
            test(`${width} ${path} ${role}`, async ({ page }, info) => {
                await page.setViewportSize({ width, height: 1000 });
                await page.route('**/*', async (route) => {
                    const url = new URL(route.request().url());
                    if (url.pathname.startsWith('/images/'))
                        await route.fulfill({
                            body: readFileSync(
                                resolve('public', '.' + url.pathname),
                            ),
                            contentType: 'image/jpeg',
                        });
                    else
                        await route.fulfill({
                            contentType: 'text/html',
                            body: '<!doctype html><html class="dark"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root"></div></body></html>',
                        });
                });
                await page.goto(
                    'https://catalog.test' + path + '?role=' + role,
                );
                await page.addStyleTag({ content: css });
                await page.addScriptTag({ content: script });
                await expect(page.locator('.member-portal')).toHaveCSS(
                    'background-color',
                    'rgb(247, 248, 246)',
                );
                await expect(page.locator('.member-portal')).toHaveCSS(
                    'color',
                    'rgb(36, 49, 47)',
                );
                for (const card of await page.locator('article').all())
                    await expect(card).toHaveCSS(
                        'background-color',
                        'rgb(255, 255, 255)',
                    );
                await expect(page.locator('a[href="/member"]')).toHaveCount(
                    role === 'customer' ? 3 : 0,
                );
                await expect(page.locator('a[href="/login"]')).toHaveCount(
                    role === 'guest' ? 1 : 0,
                );
                await expect(
                    page.locator('header [aria-current="page"]'),
                ).toHaveCount(1);
                await expect(
                    page.locator('header [aria-current="page"]'),
                ).toHaveAttribute('href', '/tours');
                expect(
                    await page.evaluate(
                        () =>
                            document.documentElement.scrollWidth <=
                            window.innerWidth,
                    ),
                ).toBe(true);
                await expect(
                    page.locator('a[href="' + path + '?period=past"]'),
                ).toBeVisible();
                if (path !== '/tours') {
                    await expect(
                        page.locator('a[href="/tours?period=all"]'),
                    ).toBeVisible();
                    await expect(
                        page.locator('a[href="/booking/departures/departure"]'),
                    ).toBeVisible();
                }
                await expect(
                    page.getByText('125.00', { exact: true }),
                ).toBeVisible();
                await page.screenshot({
                    path: info.outputPath('zh.png'),
                    fullPage: true,
                });
                await page.getByRole('combobox').selectOption('en');
                await expect(
                    page.getByRole('link', {
                        name: 'All published',
                        exact: true,
                    }),
                ).toBeVisible();
                expect(
                    await page.evaluate(
                        () =>
                            document.documentElement.scrollWidth <=
                            window.innerWidth,
                    ),
                ).toBe(true);
                await page.screenshot({
                    path: info.outputPath('en.png'),
                    fullPage: true,
                });
            });
