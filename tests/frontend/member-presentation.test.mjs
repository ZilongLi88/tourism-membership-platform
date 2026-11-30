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
    directory = await mkdtemp(join(tmpdir(), 'member-presentation-render-'));
    const bundle = await rolldown({
        input: 'virtual:entry',
        plugins: [
            {
                name: 'isolated-member-presentation',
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
                        return `import React from 'react'; import {renderToStaticMarkup} from 'react-dom/server'; import Membership from '@/pages/Member/membership'; import Profile from '@/pages/Member/profile'; import Trips from '@/pages/Member/Trips/Index'; export const render=(kind,props)=>renderToStaticMarkup(React.createElement({Membership,Profile,Trips}[kind],props));`;
                    if (id === 'virtual:inertia')
                        return `import React from 'react'; export const Link=({href,children,...props})=>React.createElement('a',{href,...props},children); export const router={on:()=>()=>{}}; export const Head=()=>null; export const useForm=(data)=>({data,errors:{},processing:false,post:()=>{}}); export const usePage=()=>({url:'/member',props:{errors:{},name:'旅程会员平台',auth:{authenticated:true,principal:{type:'customer'}}}});`;
                },
            },
        ],
    });
    const result = await bundle.generate({
        format: 'esm',
        banner: "import {createRequire} from 'node:module';const require=createRequire(import.meta.url);",
    });
    await bundle.close();
    const file = join(directory, 'page.mjs');
    await writeFile(file, result.output[0].code);
    ({ render } = await import(pathToFileURL(file).href));
});
after(async () => {
    if (directory) await rm(directory, { recursive: true });
});

const membership = {
    effective_level: 'Normal',
    qualifying_days: 17,
    actual_days: 12,
    bonus_days: 5,
    as_of_date: '2026-11-17',
    window_start_exclusive: '2025-11-17',
    window_end_inclusive: '2026-11-17',
    qualification_source: 'rolling',
};
test('Regular and VIP keep eligibility dates and totals with distinct labels', () => {
    for (const level of ['Normal', 'VIP']) {
        const html = render('Membership', {
            membership: { ...membership, effective_level: level },
        });
        for (const text of [
            '17',
            '12',
            '5',
            '2025-11-17',
            '2026-11-17',
            level === 'VIP' ? 'VIP 会员' : '普通会员',
        ])
            assert.ok(html.includes(text));
        assert.ok(
            html.includes(level === 'VIP' ? 'text-[#755B2B]' : 'text-teal-800'),
        );
    }
});
test('member shell retains every existing destination and accessible structure', () => {
    const html = render('Membership', { membership });
    for (const path of [
        '/member',
        '/tours',
        '/member/trips',
        '/member/membership',
        '/member/suns',
        '/member/profile',
        '/member/activities',
        '/member/notifications',
    ])
        assert.ok(html.includes('href="' + path + '"'));
    assert.ok(html.includes('href="#member-content"'));
    assert.ok(html.includes('aria-current="page"'));
    assert.ok(html.includes('flex flex-wrap'));
});
test('trip categories and pagination remain reachable in empty states', () => {
    const html = render('Trips', {
        group: 'past',
        trips: {
            items: [],
            pagination: {
                page: 2,
                last_page: 3,
                total: 21,
                previous: '/member/trips?group=past&page=1',
                next: '/member/trips?group=past&page=3',
            },
        },
    });
    for (const text of [
        'group=upcoming',
        'group=past',
        'group=cancelled',
        'page=1',
        'page=3',
        '此分类暂无旅程',
    ])
        assert.ok(html.includes(text));
});
test('profile keeps every editable field and phone verification controls', () => {
    const html = render('Profile', {
        profile: {
            name: 'Fictional traveller',
            date_of_birth: null,
            phone: null,
            email: null,
            home_address: null,
            phone_verified: false,
        },
        operation_key: 'fictional',
        verification: { stage: 'otp', continuation: 'fictional' },
    });
    for (const field of [
        'name',
        'date_of_birth',
        'phone',
        'email',
        'home_address',
        'current_password',
        'code',
    ])
        assert.ok(html.includes('id="' + field + '"'));
    for (const text of [
        '保存资料',
        '手机验证',
        '请求手机验证码',
        '验证手机',
        'current-password',
        'one-time-code',
    ])
        assert.ok(html.includes(text));
});

test('member layout uses a light surface without forcing the global dark theme', () => {
    const html = render('Membership', { membership });
    assert.ok(html.includes('member-portal'));
    assert.ok(!html.includes('dark member-portal'));
    assert.ok(html.includes('bg-white'));
    assert.ok(html.includes('max-w-[1200px]'));
});
