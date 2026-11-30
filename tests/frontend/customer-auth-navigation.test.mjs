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
    directory = await mkdtemp(
        join(tmpdir(), 'customer-auth-navigation-render-'),
    );
    const bundle = await rolldown({
        input: 'virtual:entry',
        plugins: [
            {
                name: 'isolated-customer-auth-navigation',
                resolveId(source) {
                    if (source.startsWith('virtual:')) return source;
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
                        return `import React from 'react'; import {renderToStaticMarkup} from 'react-dom/server'; import Login from '@/pages/Auth/customer-login'; import Registration from '@/pages/Auth/register'; export const render=(registration,props={})=>renderToStaticMarkup(React.createElement(registration?Registration:Login,{continuation:null,stage:'details',locale:'zh',today:'2026-11-17',operation_key:null,...props}));`;
                    if (id === 'virtual:inertia')
                        return `import React from 'react'; export const Link=({href,children,...props})=>React.createElement('a',{href,...props},children); export const router={on:()=>()=>{}}; export const Head=()=>null; export const useForm=(data)=>({data,errors:{},processing:false,post:()=>{}}); export const usePage=()=>({props:{name:'CRM',errors:{},auth:{authenticated:false,principal:null}}});`;
                },
            },
        ],
    });
    const result = await bundle.generate({
        format: 'esm',
        banner: "import { createRequire } from 'node:module'; const require = createRequire(import.meta.url);",
    });
    await bundle.close();
    const file = join(directory, 'page.mjs');
    await writeFile(file, result.output[0].code);
    ({ render } = await import(pathToFileURL(file).href));
});
after(async () => {
    if (directory) await rm(directory, { recursive: true });
});

test('login includes registration after the form in both login stages', () => {
    for (const continuation of [null, 'fictional']) {
        const html = render(false, { continuation });
        assert.ok(html.includes('href="/register"'));
        assert.ok(html.indexOf('href="/register"') > html.indexOf('</form>'));
        assert.ok(html.includes('还不是会员？立即注册'));
        assert.ok(html.includes('Not a member yet? Register now'));
        assert.ok(html.includes('min-h-12'));
    }
});
test('all registration stages include a bilingual return to login', () => {
    for (const stage of ['details', 'otp', 'complete']) {
        const html = render(true, { stage });
        assert.ok(html.includes('href="/login"'));
        assert.ok(html.includes('已经是会员？返回登录'));
        assert.ok(html.includes('Already a member? Log in'));
    }
});
test('links use supplied named-route destinations', () => {
    assert.ok(
        render(false, { register_url: '/register?locale=en' }).includes(
            'href="/register?locale=en"',
        ),
    );
    assert.ok(
        render(true, { login_url: '/login?locale=en' }).includes(
            'href="/login?locale=en"',
        ),
    );
});
