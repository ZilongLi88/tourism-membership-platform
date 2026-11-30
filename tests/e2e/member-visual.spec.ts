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
                        return `import React,{useState} from 'react';export const Link=({children,...props})=>React.createElement('a',props,children);export const Head=()=>null;export const router={on:()=>()=>{}};export const usePage=()=>({url:location.pathname,props:{locale:new URLSearchParams(location.search).get('locale')||'zh',errors:{},auth:{authenticated:true,principal:{type:'customer'}}}});export function useForm(initial){const [data,set]=useState(initial);return {data,errors:{},processing:false,setData:(key,value)=>set(old=>({...old,[key]:value})),post:(url)=>{window.lastPost=url},transform:()=>{},reset:()=>{}}}`;
                    if (id === 'virtual:entry')
                        return `import React from 'react';import {createRoot} from 'react-dom/client';import Home from '@/pages/Member/home';import Membership from '@/pages/Member/membership';import Suns from '@/pages/Member/suns';import Trips from '@/pages/Member/Trips/Index';import Profile from '@/pages/Member/profile';import Activities from '@/pages/Member/Activities/Index';
 const membership={effective_level:'VIP',qualifying_days:18,actual_days:12,bonus_days:6,as_of_date:'2026-11-17',window_start_exclusive:'2025-11-17',window_end_inclusive:'2026-11-17',qualification_source:'rolling'};
 const trip={id:'fictional',reference:'TEST-ONLY',tour_title:'测试行程 · Lake journey',booking_status:'Pending',departure_status:'Published',starts_at:{iso:'2026-12-10T09:00:00+13:00',label:'2026-12-10 09:00 NZDT'},ends_at:{iso:'2026-12-10T18:00:00+13:00',label:'2026-12-10 18:00 NZDT'},own_participants:[{travel_status:'Booked'}]};
 const pagination={page:1,last_page:1,total:0,previous:null,next:null};
 const props={activities:{items:[],pagination},dashboard:{membership,suns:{balance:'125'},upcoming_trip_count:1,next_trip:trip,unread_notification_count:2},membership,suns:{balance:'125',items:[],pagination},trips:{items:[trip],pagination},group:'upcoming',profile:{name:'Fictional fixture',date_of_birth:'1990-01-01',phone:'',email:'',home_address:'',phone_verified:false},operation_key:'fixture',verification:{stage:'none',continuation:null}};
 const component={'/member':Home,'/member/membership':Membership,'/member/suns':Suns,'/member/trips':Trips,'/member/profile':Profile,'/member/activities':Activities}[location.pathname];createRoot(document.getElementById('root')).render(React.createElement(component,props));`;
                },
            },
        ],
    });
    const out = await bundle.generate({ format: 'iife' });
    script = 'var process={env:{NODE_ENV:"development"}};' + out.output[0].code;
    await bundle.close();
});
for (const width of [1440, 768, 390])
    for (const path of [
        '/member',
        '/member/membership',
        '/member/suns',
        '/member/trips',
        '/member/profile',
        '/member/activities',
    ])
        test(`${width} ${path}`, async ({ page }, info) => {
            await page.setViewportSize({ width, height: 1000 });
            await page.route('**/*', async (route) => {
                const url = new URL(route.request().url());
                if (url.pathname.startsWith('/images/')) {
                    await route.fulfill({
                        body: readFileSync(
                            resolve('public', '.' + url.pathname),
                        ),
                        contentType: url.pathname.endsWith('.svg')
                            ? 'image/svg+xml'
                            : 'image/jpeg',
                    });
                } else
                    await route.fulfill({
                        contentType: 'text/html',
                        body: '<!doctype html><html class="dark"><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body><div id="root"></div></body></html>',
                    });
            });
            await page.goto('https://member.test' + path);
            await page.addStyleTag({ content: css });
            await page.addScriptTag({ content: script });
            const portal = page.locator('.member-portal');
            await expect(portal).toBeVisible();
            await expect(portal).toHaveCSS(
                'background-color',
                'rgb(247, 248, 246)',
            );
            await expect(portal).toHaveCSS('color', 'rgb(36, 49, 47)');
            await expect(page.locator('header')).toHaveCSS(
                'background-color',
                'rgb(255, 255, 255)',
            );
            for (const card of await page.locator('.bg-card').all())
                await expect(card).toHaveCSS(
                    'background-color',
                    'rgb(255, 255, 255)',
                );
            await expect(
                page.locator('header [aria-current="page"]'),
            ).toHaveCount(1);
            expect(
                await page.evaluate(
                    () =>
                        document.documentElement.scrollWidth <=
                        window.innerWidth,
                ),
            ).toBe(true);
            await expect(
                page.locator('header [aria-current="page"]'),
            ).toHaveAttribute('href', path);
            if (
                path === '/member/membership' ||
                path === '/member/activities'
            ) {
                const landscape = page.locator('img[src*="milford-sound"]');
                await expect(landscape).toBeVisible();
                await expect
                    .poll(() =>
                        landscape.evaluate(
                            (el: HTMLImageElement) => el.naturalWidth,
                        ),
                    )
                    .toBeGreaterThan(0);
            }
            if (path === '/member') {
                await expect(
                    page.locator('img[src*="lake-tekapo"]'),
                ).toBeVisible();
                expect(
                    await page
                        .locator('img[src*="lake-tekapo"]')
                        .evaluate((el: HTMLImageElement) => el.naturalWidth),
                ).toBeGreaterThan(0);
                await expect(page.locator('footer')).toContainText('2');
            }
            const inactive = page
                .locator('header nav a:not([aria-current])')
                .first();
            await expect(inactive).toHaveCSS('color', 'rgb(36, 49, 47)');
            await inactive.hover();
            await expect(inactive).toHaveCSS(
                'background-color',
                'rgba(0, 0, 0, 0)',
            );
            await inactive.focus();
            await expect(inactive).toHaveCSS('outline-style', 'solid');
            await expect(inactive).toHaveCSS('outline-width', '2px');
            await inactive.blur();
            await page.screenshot({
                path: info.outputPath('render.png'),
                fullPage: true,
            });
            await page.getByRole('combobox').selectOption('en');
            await expect(
                page.getByRole('navigation', { name: 'Member navigation' }),
            ).toBeVisible();
            expect(
                await page.evaluate(
                    () =>
                        document.documentElement.scrollWidth <=
                        window.innerWidth,
                ),
            ).toBe(true);
            await page.screenshot({
                path: info.outputPath('english.png'),
                fullPage: true,
            });
            if (
                path === '/member/membership' ||
                path === '/member/activities'
            ) {
                await page
                    .locator('img[src*="milford-sound"]')
                    .dispatchEvent('error');
                await expect(
                    page.locator('img[src*="milford-sound"]'),
                ).toHaveCount(0);
                await expect(
                    page.getByRole('heading', {
                        name:
                            path === '/member/membership'
                                ? 'Your membership'
                                : 'Discover more together',
                        exact: true,
                    }),
                ).toBeVisible();
            }
            if (path === '/member') {
                await page
                    .locator('img[src*="lake-tekapo"]')
                    .dispatchEvent('error');
                await expect(
                    page.getByRole('heading', {
                        name: 'Welcome back. Your next journey awaits.',
                    }),
                ).toBeVisible();
                await expect(
                    page.locator('img[src*="lake-tekapo"]'),
                ).toHaveCount(0);
                await page.getByRole('button', { name: 'Log out' }).click();
                expect(
                    await page.evaluate(() => Reflect.get(window, 'lastPost')),
                ).toBe('/logout');
            }
        });
