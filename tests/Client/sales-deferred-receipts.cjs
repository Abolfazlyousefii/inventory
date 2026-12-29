// Run from the repository root with PLAYWRIGHT_MODULE pointing to Playwright.
// Render the real Blade controls in memory, without booting the app or connecting to a database.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'playwright');

function fixture(scenario) {
    return execFileSync('php', ['-r', String.raw`
        require 'vendor/autoload.php';
        $files = new Illuminate\Filesystem\Filesystem;
        $blade = new Illuminate\View\Compilers\BladeCompiler($files, sys_get_temp_dir());
        $__env = new Illuminate\View\Factory(new Illuminate\View\Engines\EngineResolver,
            new Illuminate\View\FileViewFinder($files, []), new Illuminate\Events\Dispatcher);
        $open = $argv[1] === 'open';
        $canDefer = !$open;
        $deferred = $restore = $argv[1] === 'retry';
        $manager = $returnOnly = $noReceipts = false;
        $errors = new Illuminate\Support\MessageBag;
        $old = $restore ? ['cash_received'=>'2400','cheques'=>[['defer'=>1]],'follow_up_date'=>'1405/10/09',
            'allow_early_dispatch'=>1,'note'=>'پیگیری'] : [];
        $field = fn ($key) => data_get($old, $key, '');
        $fa = $num = fn ($value) => $value;
        $act = fn ($action) => '/'.$action;
        $prior = ['cash'=>[['id'=>1,'token'=>'old','date'=>'1405/10/01','available'=>6000,'reference'=>'']],
            'cheques'=>[[['id'=>2,'token'=>'prior-check','date'=>'1405/10/01','bank'=>'ملی','number'=>'110']]]];
        $plan = ['cash'=>6000,'total'=>10000,'cheques'=>[['amount'=>4000,'due_date'=>'1405/11/01']]];
        if ($argv[1] === 'cash') { $plan['cheques'] = []; $plan['total'] = 6000; }
        if ($open) { $plan['open_amount'] = 5000; $plan['total'] += 5000; }
        Illuminate\Support\Carbon::setTestNow('2026-12-29 12:00');
        $receipts = file_get_contents('resources/views/sales-workflow/finance-receipts.blade.php');
        $review = file_get_contents('resources/views/sales-workflow/review.blade.php');
        $decision = strstr($review, '<section class="sw-sheet sw-decision"');
        $view = strstr($receipts, '@if($canDefer)').strstr($decision, '</aside>', true);
        eval('?>'.$blade->compileString($view));
    `, scenario], {encoding:'utf8'});
}

(async () => {
    const browser = await chromium.launch({channel:'chrome',headless:true});
    const errors = [];
    async function review(scenario) {
        const page = await browser.newPage({viewport:{width:390,height:900}});
        page.setDefaultTimeout(5000);
        page.on('pageerror', e => errors.push(e.message));
        await page.setContent('<html dir="rtl"><form id="sw-review" class="sw-review sw-finance" data-stage="finance">' +
            '<input type="hidden" name="version" value="v1">' + fixture(scenario) + '</form></html>');
        await page.addStyleTag({content:'* {box-sizing:border-box} .form-control {width:100%}'});
        for (const css of ['sales-workflow','sales-finance-review']) await page.addStyleTag({path:'public/css/'+css+'.css'});
        for (const js of ['rial-inputs','finance-payment-date-utils','sales-prior-receipts','sales-workflow-review'])
            await page.addScriptTag({path:'public/js/'+js+'.js'});
        await page.evaluate(() => document.addEventListener('submit', event => {
            const allowed = !event.defaultPrevented;
            event.preventDefault();
            if (allowed) window.post = Object.fromEntries(new FormData(event.target));
        }));
        return page;
    }
    try {
        const page = await review('ordinary');
        const payload = () => page.evaluate(() => Object.fromEntries(new FormData(document.querySelector('form'))));
        assert.ok(!('defer_receipts' in await payload()));
        assert.ok(!('follow_up_date' in await payload()));
        await page.check('#sf-defer');
        assert.equal(await page.inputValue('#sf-cash'), '');
        assert.ok(!await page.isChecked('[name=allow_early_dispatch]'));
        await page.click('[data-defer-cheque]');
        await page.fill('#sw-note','واریز فردا');
        await page.fill('#sf-follow-up','1405/10/09');
        assert.ok(await page.isDisabled('#sw-accept'), 'inquiry remains mandatory when a cheque is skipped');
        await page.check('[name=inquiry]');
        assert.ok(await page.isEnabled('#sw-accept'));
        assert.equal((await payload()).cash_received, '0');
        assert.equal(await page.innerText('#sw-to-match'), '۱۰٬۰۰۰ ریال');
        await page.fill('#sf-follow-up','۱۴۰۵/۱۰/۰۷');
        assert.ok(await page.isDisabled('#sw-accept'));
        await page.fill('#sf-follow-up','۱۴۰۵/۱۲/۳۱');
        assert.ok(await page.isDisabled('#sw-accept'));
        await page.fill('#sf-follow-up','۱۴۰۵/۱۰/۰۸');
        await page.fill('#sf-cash','6001');
        assert.ok(await page.isDisabled('#sw-accept'));
        await page.fill('#sf-cash','۲۴۰۰');
        assert.equal(await page.innerText('#sw-to-match'), '۷٬۶۰۰ ریال');
        await page.selectOption('[name=cash_receipt]', 'old');
        assert.equal((await payload()).cash_received,'6000');
        await page.selectOption('[name=cash_receipt]', '');
        assert.equal((await payload()).cash_received,'2400');
        await page.check('[name=allow_early_dispatch]');
        await page.uncheck('#sf-defer');
        assert.ok(await page.isVisible('[data-bank]'));
        assert.ok(await page.isDisabled('#sw-accept'));
        assert.ok(!('cheques[0][defer]' in await payload()));
        await page.check('#sf-defer');
        assert.ok(!await page.isChecked('[name=allow_early_dispatch]'));
        await page.check('[name=allow_early_dispatch]');
        assert.ok(await page.isEnabled('#sw-accept'));
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1));
        await page.click('#sw-accept');
        const post = await page.evaluate(() => window.post);
        assert.equal(post.allow_early_dispatch,'1');
        assert.equal(post.follow_up_date,'1405/10/08');
        assert.equal(post.defer_receipts,'1');
        assert.equal(post['cheques[0][defer]'],'1');
        assert.deepEqual(Object.keys(post).filter(key => key.startsWith('cheques[')), ['cheques[0][defer]']);

        const retry = await review('retry');
        assert.ok(await retry.isChecked('#sf-defer'));
        assert.ok(await retry.isChecked('[name=allow_early_dispatch]'));
        assert.ok(await retry.isHidden('[data-bank]'));
        await retry.click('#sw-return');
        assert.deepEqual(await retry.evaluate(() => window.post), {version:'v1',note:'پیگیری'});

        const check = await review('ordinary');
        await check.check('#sf-defer');
        await check.fill('#sf-follow-up','۱۴۰۵/۱۰/۰۸');
        await check.fill('#sw-note','فقط چک تحویل شده است');
        await check.check('[name=inquiry]');
        await check.fill('[data-bank]','ملی');
        await check.fill('[data-number]','123');
        assert.ok(await check.isDisabled('#sw-accept'));
        await check.check('[name$="[registered]"]');
        assert.ok(await check.isEnabled('#sw-accept'));
        check.once('dialog', dialog => dialog.accept());
        await check.click('[data-defer-cheque]');
        assert.ok(await check.isHidden('[data-number]'));
        await check.uncheck('#sf-defer');
        assert.equal(await check.inputValue('[data-number]'), '۱۲۳');
        await check.fill('[data-number]','124');
        await check.check('#sf-defer');
        assert.ok(await check.isVisible('[data-number]'));
        await check.check('[name$="[registered]"]');
        assert.equal(await check.innerText('#sw-to-match'), '۶٬۰۰۰ ریال');
        await check.click('#sw-accept');
        const chequePost = await check.evaluate(() => window.post);
        assert.ok(!('allow_early_dispatch' in chequePost));
        assert.ok(!('cheques[0][defer]' in chequePost));
        assert.equal(chequePost['cheques[0][registered]'], '1');
        assert.equal(chequePost['cheques[0][number]'], '۱۲۴');

        const cash = await review('cash');
        await cash.fill('#sw-note','پرداخت بعدی');
        await cash.check('#sf-defer');
        await cash.fill('#sf-follow-up','۱۴۰۵/۱۰/۰۹');
        assert.ok(await cash.isEnabled('#sw-accept'));
        await cash.click('#sw-received');
        assert.ok(await cash.isDisabled('#sw-accept'));
        await cash.uncheck('#sf-defer');
        assert.ok(await cash.isDisabled('#sf-defer'));
        assert.ok(await cash.isEnabled('#sw-accept'));
        const open = await review('open');
        assert.equal(await open.locator('#sf-defer,[data-defer-cheque]').count(),0);
        await open.click('#sw-received');
        await open.check('[name=inquiry]');
        await open.selectOption('[data-prior-receipt=cheque]', 'prior-check');
        await open.check('[name$="[registered]"]');
        assert.ok(await open.isEnabled('#sw-accept'));
        assert.deepEqual(errors,[]);
        console.log('Deferred, standard, referral, open-account and restored finance forms passed.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
