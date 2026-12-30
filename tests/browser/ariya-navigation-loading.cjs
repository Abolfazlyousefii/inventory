const assert = require('node:assert/strict');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

const fixture = `<!doctype html><html dir="rtl" lang="fa"><head>
<meta charset="utf-8"><link rel="stylesheet" href="/css/page-loading.css">
<script async src="/js/page-loading.js"></script></head><body>
<h1>آریا</h1><a id="next" href="/next">next</a>
<a id="ajax" href="/ajax">ajax</a><a id="hash" href="#test">hash</a>
<a id="pdf" href="/print.pdf">pdf</a><a id="download" href="/download/data">download</a>
<form id="normal" action="/save"><button>save</button></form>
<form id="opted" action="/save" data-page-loading>
<button id="save">save</button><button id="print" name="format" value="print">print</button>
<button id="export" formaction="/export">export</button></form></body></html>`;

async function check(browser, width) {
    const page = await browser.newPage({viewport: {width, height: 800}});
    const errors = [];
    let release;
    page.on('pageerror', e => errors.push(e.message));
    await page.route('http://app.test/**', async route => {
        const path = new URL(route.request().url()).pathname;
        if (['/css/page-loading.css', '/js/page-loading.js', '/fonts/outfit/outfit-latin-variable.woff2'].includes(path)) {
            return route.fulfill({path: 'public'+path});
        }
        if (path === '/hold.js') {
            await new Promise(resolve => { release = resolve; });
            return route.fulfill({contentType:'application/javascript', body:''});
        }
        const hold = path === '/slow' ? '<script src="/hold.js"></script>' : '';
        const html = path === '/login' ? fixture.replace('<script async', '<script async data-guest') : fixture;
        return route.fulfill({body: html.replace('</body>',hold+'</body>'), contentType: 'text/html; charset=utf-8'});
    });
    const loader = page.locator('.app-page-loading');
    const rail = page.locator('.app-page-loading__rail');
    const noLoader = async label => assert.equal(await loader.count(), 0, label);
    const slowOpen = async () => {
        await page.goto('http://app.test/slow',{waitUntil:'commit'});
        await page.locator('#save').waitFor({state:'attached'});
        await noLoader('startup delay');
        await loader.waitFor({state:'visible', timeout:2000});
    };
    const finishOpen = async () => {
        release();
        await page.waitForLoadState('domcontentloaded');
        await noLoader('page is ready');
    };
    const signal = name => page.evaluate(name => window.dispatchEvent(new Event(name)), name);
    const nav = id => page.evaluate(id => {
        const e = new Event('click', {bubbles:true, cancelable:true});
        Object.defineProperty(e, 'button', {value:0});
        document.getElementById(id).dispatchEvent(e);
    }, id);
    const submit = id => page.evaluate(id => {
        const button = document.getElementById(id);
        const form = button.form || button;
        form.dispatchEvent(new SubmitEvent('submit', {bubbles:true, cancelable:true, submitter:button.form ? button : null}));
    },id);

    await page.goto('http://app.test/');
    await page.waitForTimeout(720);
    await noLoader('Fast pages must not flash');
    await page.evaluate(() => document.addEventListener('click',e => { if (e.target.id==='ajax') e.preventDefault(); }));
    await page.locator('#ajax').click();
    await page.locator('#hash').click();
    for (const id of ['pdf','download']) await nav(id);
    for (const id of ['normal','print','export']) await submit(id);
    await page.waitForTimeout(500);
    await noLoader('AJAX, hash, download, export, print and ordinary forms must not show a loader');

    await nav('next');
    await page.waitForTimeout(150);
    await noLoader('short navigation');
    await rail.waitFor({state:'visible', timeout:1400});
    assert.equal(await loader.count(),1);
    const bar = await loader.boundingBox();
    assert.equal(bar.y,0);
    assert.equal(bar.width,width);
    assert(bar.height>0 && bar.height<=4);
    assert.equal(await loader.evaluate(e=>getComputedStyle(e).pointerEvents),'none');
    await page.emulateMedia({reducedMotion:'reduce'});
    assert.equal(await rail.evaluate(e=>getComputedStyle(e,'::before').animationName),'none');
    await signal('pageshow');
    await noLoader('restored page');
    await submit('save');
    await rail.waitFor({state:'visible', timeout:1400});
    await signal('pagehide');
    await noLoader('page hidden');

    await page.emulateMedia({reducedMotion:'no-preference'});
    await slowOpen();
    assert.equal(await loader.locator('svg').count(),0,'No splash after a fast opening');
    assert.equal(await loader.evaluate(e=>getComputedStyle(e).pointerEvents),'none');
    assert((await loader.boundingBox()).height <= 4);
    await finishOpen();

    await page.goto('http://app.test/login');
    await slowOpen();
    assert.equal(await loader.getAttribute('role'),'status');
    await page.evaluate(()=>document.fonts.ready);
    assert(await page.evaluate(()=>[...document.fonts].some(f=>f.family.includes('Outfit Loading') && f.status==='loaded')));
    const name = loader.locator('.app-page-loading__name');
    assert.equal(await name.innerText(),'Aria Gostar');
    assert.equal(await name.evaluate(e=>getComputedStyle(e).direction),'ltr');
    const box = await page.locator('.app-page-loading__signature').boundingBox();
    assert(box.width>120 && box.width<300 && box.height<110);
    assert(Math.abs(box.x+box.width/2-width/2)<2 && Math.abs(box.y+box.height/2-400)<30);
    assert.equal(await loader.evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(255, 255, 255)');
    await page.evaluate(()=>document.documentElement.dataset.appTheme='dark');
    assert.equal(await loader.evaluate(e=>getComputedStyle(e).backgroundColor),'rgb(16, 28, 43)');
    await page.emulateMedia({media:'print'});
    assert.equal(await loader.isVisible(),false);
    await page.emulateMedia({media:'screen',reducedMotion:'reduce'});
    assert.equal(await loader.evaluate(e=>e.getAnimations({subtree:true}).length),0);
    await finishOpen();
    await slowOpen();
    assert.equal(await loader.locator('svg').count(),0,'Only one opening after login');
    await finishOpen();
    await page.addInitScript(() => Object.defineProperty(window, 'sessionStorage', {
        get() { throw new DOMException('Storage disabled', 'SecurityError'); },
    }));
    await slowOpen();
    assert.equal(await loader.evaluate(e=>getComputedStyle(e).pointerEvents),'none','Storage blocked');
    await finishOpen();
    assert.deepEqual(errors,[]);
    await page.close();
}

(async()=>{
    const browser = await chromium.launch({channel:'chrome',headless:true});
    try {
        for (const width of [390,1366]) await check(browser,width);
        console.log('PASS mobile/desktop splash, navigation, forms, exclusions, dark mode, print, reduced motion and cleanup');
    } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exit(1)});
