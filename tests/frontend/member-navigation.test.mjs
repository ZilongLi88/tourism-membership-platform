import test, { before, after } from 'node:test';
import assert from 'node:assert/strict';
import { rolldown } from 'rolldown';
import { existsSync } from 'node:fs';
import { mkdtemp, writeFile, rm } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { resolve, join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
let directory;
let render;
before(async () => {
    directory = await mkdtemp(join(tmpdir(), 'member-navigation-render-'));
    const bundle = await rolldown({
        input: 'virtual:entry',
        plugins: [
            {
                name: 'isolated-member-navigation',
                resolveId(source) {
                    if (source.startsWith('virtual:')) return source;
                    if (source.endsWith('.css')) return 'virtual:style';
                    if (source === '@inertiajs/react') return 'virtual:inertia';
                    if (source.startsWith('@/')) {
                        const base = resolve('resources/js', source.slice(2));
                        return ['', '.ts', '.tsx']
                            .map((ext) => base + ext)
                            .find(existsSync);
                    }
                    if (source === 'react' || source.startsWith('react/'))
                        return { id: require.resolve(source), external: true };
                    if (source === 'react-dom/server')
                        return { id: require.resolve(source), external: true };
                },
                load(id) {
                    if (id === 'virtual:style') return '';
                    if (id === 'virtual:entry')
                        return `import React from 'react'; import {renderToStaticMarkup} from 'react-dom/server'; import Home from '@/pages/Member/home'; import {setLocale} from 'virtual:inertia'; export const render=(dashboard,locale='zh')=>{setLocale(locale);return renderToStaticMarkup(React.createElement(Home,{dashboard}));};`;
                    if (id === 'virtual:inertia')
                        return `import React from 'react'; export const Link=({href,children,...props})=>React.createElement('a',{href,...props},children); export const router={on:()=>()=>{}}; export const Head=()=>null; export const useForm=()=>({processing:false,post:()=>{}}); let locale='zh';export const setLocale=(value)=>{locale=value};export const usePage=()=>({url:'/member',props:{locale,errors:{},name:'旅程会员平台',auth:{authenticated:true,principal:{type:'customer'}}}});`;
                },
            },
        ],
    });
    const result = await bundle.generate({ format: 'esm' });
    await bundle.close();
    const file = join(directory, 'page.mjs');
    await writeFile(file, result.output[0].code);
    ({ render } = await import(pathToFileURL(file).href));
});
after(async () => {
    if (directory) await rm(directory, { recursive: true });
});

const dashboard = {
    membership: { effective_level: 'Normal', qualifying_days: 0 },
    suns: { balance: '0' },
    upcoming_trip_count: 0,
    next_trip: null,
    unread_notification_count: 0,
};
test('empty homepage exposes catalogue navigation and CTA while preserving My Trips', () => {
    const html = render(dashboard);
    assert.equal(html.split('href="/tours"').length - 1, 3);
    assert.ok(html.includes('探索旅程'));
    assert.ok(html.includes('我的旅程'));
    assert.ok(html.includes('href="/member/trips"'));
    assert.ok(html.includes('flex flex-wrap gap-1'));
    assert.ok(html.includes('max-w-[1200px]'));
    assert.ok(html.includes('bg-[#11766D]'));
});
test('booked homepage retains tour navigation without the empty-state CTA', () => {
    const html = render({
        ...dashboard,
        upcoming_trip_count: 1,
        next_trip: {
            id: 'fictional-booking',
            reference: 'TEST',
            tour_title: 'Fictional tour',
            booking_status: 'Confirmed',
            departure_status: 'Published',
            starts_at: { iso: '2027-01-01', label: '2027年1月1日' },
            ends_at: { iso: '2027-01-02', label: '2027年1月2日' },
            own_participants: [],
        },
    });
    assert.equal(html.split('href="/tours"').length - 1, 2);
    assert.ok(html.includes('href="/member/trips/fictional-booking"'));
    assert.ok(!html.includes('暂无即将出发的旅程'));
});

test('homepage displays one selected language at a time', () => {
    const zh = render(dashboard, 'zh');
    const en = render(dashboard, 'en');
    assert.ok(zh.includes('剩余小太阳'));
    assert.ok(!zh.includes('Remaining Suns'));
    assert.ok(en.includes('Remaining Suns'));
    assert.ok(!en.includes('剩余小太阳'));
    assert.ok(en.includes('Explore Tours'));
    assert.ok(en.includes('Regular Member'));
});
