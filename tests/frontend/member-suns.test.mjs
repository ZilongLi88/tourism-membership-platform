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
    directory = await mkdtemp(join(tmpdir(), 'member-suns-render-'));
    const bundle = await rolldown({
        input: 'virtual:entry',
        plugins: [
            {
                name: 'isolated-member-suns',
                resolveId(source) {
                    if (source.startsWith('virtual:')) return source;
                    if (
                        source === '@/components/member/portal' ||
                        source === '@/layouts/public-layout'
                    )
                        return 'virtual:shell';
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
                    if (id === 'virtual:entry')
                        return `import React from 'react'; import {renderToStaticMarkup} from 'react-dom/server'; import Suns from '@/pages/Member/suns'; export const render=(suns)=>renderToStaticMarkup(React.createElement(Suns,{suns}));`;
                    if (id === 'virtual:shell')
                        return `import React from 'react'; export const MemberShell=({children})=>React.createElement('main',{},children); export default MemberShell;`;
                    if (id === 'virtual:inertia')
                        return `import React from 'react'; export const Link=({href,children,...props})=>React.createElement('a',{href,...props},children); export const router={on:()=>()=>{}}; export const usePage=()=>({props:{auth:{authenticated:false,principal:null}}});`;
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

const pagination = {
    page: 1,
    last_page: 1,
    total: 0,
    previous: null,
    next: null,
};
test('empty state retains balance and bilingual labels without redemption actions', () => {
    const html = render({ balance: '0.000000', items: [], pagination });
    for (const text of [
        '剩余小太阳',
        '小太阳明细',
        '暂无小太阳明细',
        '0.000000',
    ])
        assert.ok(html.includes(text));
    assert.ok(!html.includes('已入账余额'));
    assert.ok(!html.includes('<button'));
    assert.ok(!html.includes('<form'));
});
test('preserves exact transaction values, dates and pagination destinations', () => {
    const html = render({
        balance: '123456789.123456',
        items: [
            {
                id: 'fictional',
                label: '已入账推荐奖励',
                signed_suns: '-2.500000',
                business_date: '2026-11-16',
                posted_at: {
                    iso: '2026-11-16T10:00:00+13:00',
                    label: '2026/11/16 10:00',
                },
            },
        ],
        pagination: {
            page: 2,
            last_page: 3,
            total: 21,
            previous: '/member/suns?page=1',
            next: '/member/suns?page=3',
        },
    });
    for (const text of [
        '123456789.123456',
        '-2.500000',
        '已入账推荐奖励',
        '2026-11-16',
        '2026/11/16 10:00',
        '2026-11-16T10:00:00+13:00',
        '/member/suns?page=1',
        '/member/suns?page=3',
    ])
        assert.ok(html.includes(text));
    assert.ok(!html.includes('No Suns transactions yet'));
});
