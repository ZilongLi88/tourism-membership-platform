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
    directory = await mkdtemp(join(tmpdir(), 'catalog-navigation-render-'));
    const bundle = await rolldown({
        input: 'virtual:entry',
        plugins: [
            {
                name: 'isolated-catalog-navigation',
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
                    if (source === 'react' || source.startsWith('react/'))
                        return { id: require.resolve(source), external: true };
                    if (source === 'react-dom/server')
                        return { id: require.resolve(source), external: true };
                },
                load(id) {
                    if (id === 'virtual:css') return '';
                    if (id === 'virtual:entry')
                        return `import React from 'react'; import {renderToStaticMarkup} from 'react-dom/server'; import Index from '@/pages/Public/Tours/Index'; import Show from '@/pages/Public/Tours/Show'; import {setPage} from 'virtual:inertia'; export const render=(auth,detail=false)=>{setPage({url:detail?'/tours/test':'/tours',props:{errors:{},name:'CRM',auth,navigation:{catalog:'/tours',memberHome:auth.authenticated&&auth.principal.type==='customer'?'/member':null}}}); const page={items:[],pagination:{page:1,last_page:1,total:0,previous:null,next:null}}; return renderToStaticMarkup(React.createElement(detail?Show:Index,{catalog:page,departures:page,period:'all',tour:{id:'test',title:'Test'},booking_entries:{}}));};`;
                    if (id === 'virtual:inertia')
                        return `import React from 'react'; export const Link=({href,children,...props})=>React.createElement('a',{href,...props},children); export const router={on:()=>()=>{}}; export const Head=()=>null; export const useForm=()=>({processing:false,post:()=>{}}); let page; export const setPage=(value)=>{page=value}; export const usePage=()=>page;`;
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

for (const detail of [false, true]) {
    test(
        'customer return links on ' + (detail ? 'detail' : 'catalogue'),
        () => {
            const html = render(
                { authenticated: true, principal: { type: 'customer' } },
                detail,
            );
            assert.equal(html.split('href="/member"').length - 1, 3);
            assert.ok(html.includes('我的旅程'));
            assert.ok(html.includes('小太阳'));
            assert.equal(
                (html.split('</header>')[0].match(/aria-current="page"/g) || [])
                    .length,
                1,
            );
            assert.match(html, /href="\/tours"[^>]*aria-current="page"/);
            assert.ok(html.includes('返回会员中心'));
            assert.ok(html.includes('href="/tours"'));
            if (detail) assert.ok(html.includes('href="/tours?period=all"'));
            assert.ok(html.includes('flex flex-wrap gap-3'));
        },
    );
    for (const type of ['guest', 'operator']) {
        test(
            type +
                ' does not receive member links on ' +
                (detail ? 'detail' : 'catalogue'),
            () => {
                const html = render(
                    type === 'guest'
                        ? { authenticated: false, principal: null }
                        : { authenticated: true, principal: { type } },
                    detail,
                );
                assert.ok(!html.includes('href="/member"'));
                assert.ok(!html.includes('返回会员中心'));
                assert.ok(html.includes('href="/tours"'));
            },
        );
    }
}
