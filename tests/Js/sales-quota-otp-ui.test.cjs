const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.join(__dirname, '../..');
const list = fs.readFileSync(path.join(root, 'resources/views/commercial/sales-activity/quota-requests.blade.php'), 'utf8');
const assets = fs.readFileSync(path.join(root, 'resources/views/commercial/sales-activity/assets.blade.php'), 'utf8');
const detail = fs.readFileSync(path.join(root, 'resources/views/commercial/sales-activity/quota-request-detail.blade.php'), 'utf8');
const client = fs.readFileSync(path.join(root, 'public/js/sales-activity.js'), 'utf8');
const styles = fs.readFileSync(path.join(root, 'public/css/sales-activity.css'), 'utf8');
const config = fs.readFileSync(path.join(root, 'config/sales-quota.php'), 'utf8');
const messenger = fs.readFileSync(path.join(root, 'app/Services/SalesQuotaOtpMessenger.php'), 'utf8');
const controller = fs.readFileSync(path.join(root, 'app/Http/Controllers/SalesQuotaApprovalController.php'), 'utf8');
const approvalService = fs.readFileSync(path.join(root, 'app/Services/SalesQuotaApprovalService.php'), 'utf8');

test('manager OTP drawer exposes the exact data contract consumed by sales-activity.js', () => {
    assert.match(detail, /data-sq-request/);
    assert.match(detail, /data-sq-send-url=/);
    assert.match(detail, /data-sq-approve-url=/);
    assert.match(detail, /data-sq-reject-url=/);
    assert.match(detail, /data-sq-reject-reason/);
    assert.match(detail, /data-sq-feedback/);
});

test('OTP decision controls use the existing responsive sales activity components', () => {
    assert.match(detail, /class="[^"]*sf-quota-actions/);
    assert.match(detail, /class="[^"]*sf-quota-otp-box/);
    assert.match(detail, /class="[^"]*sf-quota-reject-box/);
    assert.match(styles, /\.sf-quota-actions/);
    assert.match(styles, /\.sf-quota-otp-box/);
    assert.match(styles, /\.sf-quota-reject-box/);
});

test('OTP AJAX requests include the approval version and only enable approval after send success', () => {
    assert.match(client, /request\.dataset\.sqSendUrl/);
    assert.match(client, /request\.dataset\.sqApproveUrl/);
    assert.match(client, /request\.dataset\.sqRejectUrl/);
    assert.match(client, /const version = Number\(request\.dataset\.sqVersion/);
    assert.match(client, /JSON\.stringify\(\{\.\.\.payload, version\}\)/);
    assert.match(client, /data-sq-otp-status/);
});

test('dedicated OTP pattern is configured separately from login/customer-sale OTP', () => {
    assert.match(config, /otp_pattern'\s*=>\s*env\('SALES_QUOTA_OTP_SMS_PATTERN'\)/);
    assert.match(messenger, /config\('sales-quota\.otp_pattern'/);
    assert.match(messenger, /sendPattern\(\$phone,\s*\$pattern,\s*\[\$preinvoiceNumber,\s*\$code\]\)/);
    assert.match(messenger, /ctype_digit\(\$pattern\)/);
    assert.doesNotMatch(messenger, /CustomerSaleAuthorization/);
});


test('manager drawer includes weekly period, assigned approver and live stock review data', () => {
    assert.match(controller, /'approver:id,name'/);
    assert.match(controller, /warehouse_sales_limit_periods/);
    assert.match(controller, /assessmentForApproval\(\$approval,\s*\$approval->order,\s*\$rule,\s*false\)/);
    assert.match(approvalService, /function assessmentForApproval\([\s\S]*?assessWeeklyOrder\(/);
    assert.match(detail, /document_snapshot\[0\]\['proposed'\]/);
    assert.match(detail, /زمان ثبت مبنای موجودی/);
    assert.match(detail, /موجودی فعلی/);
    assert.match(detail, /sf-quota-item-metrics/);
    assert.match(detail, /سوابق درخواست/);
    assert.match(controller, /ActivityLog::query/);
});

test('manager OTP rejects reuse of login, customer-sale and notification patterns', () => {
    assert.match(messenger, /'services\.melipayamak\.body_id',\s*'sales-approval\.sms_pattern'/);
    assert.match(messenger, /'sales-quota\.request_pattern',\s*'sales-quota\.result_pattern'/);
    assert.match(config, /request_pattern'\s*=>\s*env\('SALES_QUOTA_REQUEST_SMS_PATTERN'\)/);
    assert.match(config, /result_pattern'\s*=>\s*env\('SALES_QUOTA_RESULT_SMS_PATTERN'\)/);
    assert.match(approvalService, /sales_quota_override\|otp/);
});


// Execute the real delegated handlers in isolation. No network, UI libraries or SMS provider.
const pendingPath = '/erp/preinvoice/sales-review?filter=quota';
function harness(responses, deepLink = false, mode = 'otp') {
    const listeners = {};
    const calls = [];
    let closed = false;
    let now = Date.now();
    const timers = [];
    function advance(seconds) {
        now += seconds * 1000;
        for (const tick of timers.splice(0)) tick();
    }
    class El {
        constructor(name, attrs = {}) {
            this.name = name;
            this.dataset = attrs;
            this.disabled = false;
            this.isConnected = true;
            this.children = [];
        }
        matches(selectors) { return selectors.split(',').includes('[data-sq-' + this.name + ']'); }
        closest(selectors) { return selectors === '[data-sq-request]' ? request : this.matches(selectors) ? this : null; }
        setAttribute() {}
        removeAttribute() {}
        focus() {}
        append(...nodes) { this.children.push(...nodes); }
        querySelectorAll() { return []; }
        replaceChildren(...nodes) { this.children = nodes; }
        remove() { this.isConnected = false; }
    }
    const request = new El('request', { sqUuid:'test-id', sqVersion:'3', sqSendUrl:'/otp', sqApproveUrl:'/approve', sqRejectUrl:'/reject', sqOtpSent:'0' });
    const nodes = Object.fromEntries(['code','send-otp','check-code','resend-hint','feedback','otp-status','approve','reject','reject-reason','actions','retry-sms','reload','status'].map(k => [k, new El(k)]));
    nodes.approve.disabled = true;
    nodes.code.disabled = true;
    nodes['retry-sms'].dataset.url = '/retry';
    if (mode !== 'otp') {
        for (const key of ['code','send-otp','check-code','resend-hint','otp-status','approve']) delete nodes[key];
        if (mode === 'forward') {
            nodes.forward = new El('forward', {url:'/special-sales/test-id'});
            nodes['forward-reason'] = new El('forward-reason');
        } else nodes['system-approve'] = new El('system-approve');
    }
    request.querySelector = s => nodes[s.slice(9, -1)] ?? null;
    request.querySelectorAll = () => ['code','send-otp','approve','system-approve','forward','forward-reason','reject','retry-sms','reject-reason'].map(key => nodes[key]).filter(Boolean);
    const body = new El('drawer-body');
    const root = {
        addEventListener(type, cb) { (listeners[type] ??= []).push(cb); },
        querySelector(selector) {
            if (selector === '[data-sq-pending-url]') return {dataset:{sqPendingUrl: pendingPath}};
            if (selector === '[data-sq-direct-url]' && deepLink) return {dataset:{sqDirectUrl:'/erp/quota-requests/old'}};
            return null;
        },
        querySelectorAll() { return []; }
    };
    const dialog = { open:true, close(){closed = true;}, addEventListener() {} };
    const context = {
        Element:El, Intl, URL, AbortController, location:new URL('https://erp.invalid/activity?quota_request=old&quota_seller=1'),
        Date:class extends Date { static now() { return now; } },
        DOMParser: class {
            parseFromString(text) {
                if (!text?.startsWith('fixture:')) return {querySelector:() => null};
                const detail = new El('request', {sqUuid:'test-id', sqVersion:'3', ...JSON.parse(text.slice(8))});
                detail.querySelector = s => s === '[data-sq-otp-status]' ? {textContent:'وضعیت فعلی'} : request.querySelector(s);
                return {querySelector:() => detail};
            }
        },
        document:{
            getElementById: id => id === 'sf-drawer' ? dialog : id === 'sf-drawer-body' ? body : null,
            createElement: tag => new El(tag),
            querySelector: s => s === '[data-sf-root]' ? root : {content:'session-token'},
            addEventListener() {},
        },
        window:{addEventListener() {}, setTimeout(fn) { timers.push(fn); }},
        fetch: async (url, opts) => {
            calls.push([url.pathname, opts.body ? JSON.parse(opts.body) : null]);
            const result = responses.shift();
            return {status:200, ok:true, text:async () => result.textBody ?? JSON.stringify(result.body), ...result};
        },
    };
    require('node:vm').runInNewContext(client, context);
    const fire = async (type, key, props = {}) => {
        for (const handler of listeners[type]) await handler({target:nodes[key], preventDefault() {}, button:0, ...props});
    };
    return {nodes, calls, request, fire, body, advance, closed:() => closed};
}

test('system approval posts only one explicit versioned decision without an OTP', async () => {
    for (const status of ['approved', 'consumed']) {
        const h = harness([{body:{ok:true, status, version:4}}], false, 'system');
        await Promise.all([h.fire('click', 'system-approve'), h.fire('click', 'system-approve')]);
        assert.deepEqual(h.calls, [['/approve', {system_approve:1, version:3}]]);
        assert.equal(h.closed(), true);
        assert.equal(h.request.dataset.sqLocked, '1');
    }
});

test('a concurrent decision locks the system approval drawer without submitting again', async () => {
    const h = harness([{ok:false, status:409, body:{message:'وضعیت درخواست تغییر کرده است.'}}], false, 'system');
    await h.fire('click', 'system-approve');
    await h.fire('click', 'system-approve');
    assert.equal(h.calls.length, 1);
    assert.equal(h.request.dataset.sqLocked, '1');
    assert.equal(h.closed(), false);
});

test('referral sends one versioned decision with an optional note, without approving or rejecting', async () => {
    for (const reason of ['', 'فروش یکجای موجودی']) {
        const h = harness([{body:{ok:true, status:'pending', stage:'executive', uuid:'test-id', version:4}}], false, 'forward');
        h.nodes['forward-reason'].value = ' ' + reason + ' ';
        h.nodes['reject-reason'].value = 'متن جداگانه برای رد';
        await Promise.all([h.fire('click', 'forward'), h.fire('click', 'reject'), h.fire('click', 'forward')]);
        assert.deepEqual(h.calls, [['/special-sales/test-id', {action:'forward', reason, version:3}]]);
        assert.equal(h.closed(), true);
        assert.equal(h.request.dataset.sqLocked, '1');
    }
});

test('stale, concurrent, revoked and mismatched referrals cannot show success or be replayed', async () => {
    for (const response of [
        {ok:false, status:403, body:{}},
        {ok:false, status:409, body:{status:'stale', message:'درخواست تغییر کرد.'}},
        {body:{ok:true, status:'approved', version:4}},
        {body:{ok:true, status:'pending', stage:'executive', uuid:'other-id', version:4}},
        {body:{ok:true, status:'pending', stage:'executive', uuid:'test-id', version:3}},
    ]) {
        const h = harness([response], false, 'forward');
        await h.fire('click', 'forward');
        await h.fire('click', 'forward');
        assert.equal(h.calls.length, 1);
        assert.equal(h.closed(), false);
        assert.equal(h.nodes.feedback.dataset.state, 'error');
        assert.equal(h.nodes.reject.disabled, true);
        assert.equal(h.request.dataset.sqLocked, '1');
    }
});

test('login redirects, HTML and failed JSON never unlock approval or echo raw provider errors', async () => {
    for (const response of [
        {redirected:true, body:{ok:true, version:3}},
        {textBody:'<html>bad HTML</html>'},
        {body:{ok:false}},
        {ok:false, status:500, body:{message:'internal-error'}},
        {body:{ok:true, version:4}},
    ]) {
        const h = harness([response]);
        await h.fire('click', 'send-otp');
        assert.equal(h.request.dataset.sqOtpSent, '0');
        assert.equal(h.nodes.approve.disabled, true);
        assert.equal(h.nodes.feedback.dataset.state, 'error');
        assert.doesNotMatch(h.nodes.feedback.textContent, /internal-error|bad HTML/);
    }
});

test('OTP send and approval retain version, normalize Persian digits, and clear the input', async () => {
    const h = harness([{body:{ok:true,version:3}}, {body:{ok:true,status:'approved',version:4}}]);
    await h.fire('click', 'send-otp');
    assert.equal(h.nodes['send-otp'].disabled, true);
    assert.equal(h.nodes.approve.disabled, true);
    h.nodes.code.value = '۱۲۳۴۵۶';
    await h.fire('input', 'code');
    assert.equal(h.nodes.approve.disabled, false);
    await h.fire('click', 'approve');
    assert.deepEqual(h.calls, [['/otp',{version:3}], ['/approve',{code:'123456',version:3}]]);
    assert.equal(h.nodes.code.value, '');
    assert.equal(h.closed(), true);
});

test('a stale rejection keeps the manager informed and retry feedback remains visible', async () => {
    const h = harness([{body:{ok:true,status:'stale'}}]);
    h.nodes['reject-reason'].value = 'دلیل بررسی';
    await h.fire('click', 'reject');
    assert.equal(h.nodes.actions.isConnected, false);
    assert.equal(h.closed(), false);
    assert.match(h.nodes.feedback.textContent, /تصمیمی ثبت نشد/);
    assert.equal(h.nodes['retry-sms'].disabled, true);
    assert.equal(h.request.children.at(-1).href, 'https://erp.invalid' + pendingPath);
    const retry = harness([{ok:false,status:409,body:{message:'این پیامک دیگر قابل ارسال نیست.'}}]);
    await retry.fire('click','retry-sms');
    assert.equal(retry.nodes.feedback.hidden,false);
    assert.match(retry.nodes.feedback.textContent, /دیگر قابل ارسال نیست/);
});

test('third OTP starts a longer cooldown and a wrong code cannot be submitted twice unchanged', async () => {
    const h = harness([{body:{ok:true, version:3}}, {ok:false,status:422,body:{errors:{otp:['کد نادرست است.']}}}]);
    h.request.dataset.sqSendCount = '2';
    h.request.dataset.sqBurstEnd = String(Date.now() + 600000);
    await h.fire('click', 'send-otp');
    assert.equal(h.request.dataset.sqSendCount, '3');
    assert.equal(h.nodes['send-otp'].disabled, true);
    assert.match(h.nodes['send-otp'].textContent, /۹۰۰|۸۹۹/);
    h.nodes.code.value = '٠١٢٣٤٥';
    await h.fire('input', 'code');
    await h.fire('click', 'approve');
    assert.equal(h.nodes.code.value, '');
    assert.equal(h.nodes.approve.disabled, true);
    assert.equal(h.nodes.feedback.textContent, 'کد نادرست است.');
    assert.equal(h.closed(), false);
});

test('server-side snapshot or version changes invalidate OTP controls and expose a fresh review link', async () => {
    for (const response of [
        {ok:false,status:409,body:{message:'نسخه درخواست تغییر کرد.'}},
        {ok:false,status:422,body:{errors:{request:['موجودی تغییر کرده است.']}}},
    ]) {
        const h = harness([{body:{ok:true,version:3}}, response]);
        await h.fire('click', 'send-otp');
        h.nodes.code.value = '123456';
        await h.fire('input', 'code');
        await h.fire('click', 'approve');
        assert.equal(h.nodes.code.value, '');
        assert.equal(h.nodes.actions.isConnected, false);
        assert.equal(h.nodes.reload.hidden, false);
        assert.equal(h.nodes.status.textContent, 'نیازمند بازبینی');
        assert.equal(h.closed(), false);
    }
});

test('OTP input starts disabled and only an accepted send unlocks it', async () => {
    assert.match(detail, /data-sq-code\s+@disabled\(!\$otpSent\)/);
    assert.match(list, /data-sq-pending-url="\{\{\s*\$pendingUrl\s*\}\}"/);
    assert.match(list, /'sales-workflow\.index'/);
    assert.doesNotMatch(list, /'commercial\.sales-activity\.index'/);
    assert.match(client, /\.sf-quota-requests details\[open\]/);
    assert.match(assets, /hash_file\('sha256', public_path\('js\/sales-activity\.js'\)\)/);
    const h = harness([{status:422,ok:false,body:{errors:{otp:['ارسال پیامک انجام نشد.']}}}, {body:{ok:true,version:3}}]);
    h.nodes.code.value = '123456';
    await h.fire('input','code');
    assert.equal(h.nodes.code.value, '');
    await h.fire('click','send-otp');
    assert.equal(h.nodes.code.disabled, true);
    assert.equal(h.nodes['send-otp'].disabled, false);
    await h.fire('click','send-otp');
    assert.equal(h.nodes.code.disabled, false);
    assert.equal(h.nodes.approve.disabled, true);
});

const rawLookup = 'No query results for model [App\\Models\\SalesQuotaApproval] old-id';
const unavailableResponses = [
    {status:403,ok:false,body:{message:'Forbidden'}},
    {status:404,ok:false,body:{message:rawLookup}},
    {status:422,ok:false,body:{errors:{otp:['خطا ' + rawLookup]}}},
    {status:500,ok:false,body:{exception:'Illuminate\\Database\\Eloquent\\ModelNotFoundException'}},
    {textBody:rawLookup},
    {body:{ok:true,version:3,message:'App\\Models\\SalesQuotaApproval'}},
];

test('unavailable quota actions clear the OTP, lock every action and provide a clean pending-list URL', async () => {
    for (const action of ['send-otp', 'approve', 'reject', 'retry-sms']) {
        for (const response of unavailableResponses) {
            const h = harness([response]);
            h.request.dataset.sqOtpSent = '1';
            h.nodes.code.disabled = false;
            h.nodes.code.value = '۱۲۳۴۵۶';
            h.nodes['reject-reason'].value = 'نیاز به بازبینی';
            await h.fire('input','code');
            await h.fire('click',action);
            assert.equal(h.request.dataset.sqOtpSent, '0', action);
            assert.equal(h.nodes.code.value, '');
            assert.equal(h.nodes.actions.isConnected, false);
            assert.equal(h.nodes.feedback.hidden, false);
            assert.match(h.nodes.feedback.textContent, /منتظر اقدام/);
            assert.match(h.nodes.feedback.textContent, /عضویت فروشنده در تیم/);
            assert.equal(h.nodes.feedback.className, 'sf-quota-note');
            assert.doesNotMatch(h.nodes.feedback.textContent, /[A-Za-z]/);
            assert.equal(h.request.children.length, 2);
            assert.equal(h.request.children[0], h.nodes.feedback);
            assert.equal(h.request.children[1].href, 'https://erp.invalid' + pendingPath);
            for (const key of ['send-otp','code','approve','reject','retry-sms']) assert.equal(h.nodes[key].disabled, true, key);
            h.nodes['send-otp'].disabled = false;
            await h.fire('click','send-otp');
            assert.equal(h.calls.length, 1);
        }
    }
});

test('a stale notification deep link displays Persian guidance and a link without the old UUID', async () => {
    for (const response of unavailableResponses) {
        const h = harness([response], true);
        await new Promise(resolve => setImmediate(resolve));
        assert.deepEqual(h.calls, [['/erp/quota-requests/old', null]]);
        assert.match(h.body.children[0].textContent, /منتظر اقدام/);
        assert.doesNotMatch(h.body.children[0].textContent, /[A-Za-z]/);
        assert.equal(h.body.children[1].href, 'https://erp.invalid' + pendingPath);
    }
});


const detailFixture = data => ({textBody:'fixture:' + JSON.stringify(data)});
test('failed cooldown never implies a usable code, including on drawer reopen', async () => {
    const h = harness([detailFixture({sqOtpSent:'0', sqOtpLeft:'0', sqResendIn:'1'})], true);
    await new Promise(resolve => setImmediate(resolve));
    const section = h.body.children[0];
    assert.equal(section.dataset.sqOtpSent, '0');
    assert.equal(h.nodes['send-otp'].disabled, true);
    h.advance(2);
    assert.equal(h.nodes['send-otp'].disabled, false);
    assert.equal(h.nodes['send-otp'].textContent, 'ارسال کد یک‌بارمصرف');
    assert.equal(h.nodes['resend-hint'].hidden, true);
    assert.equal(h.nodes.code.disabled, true);
    assert.equal(h.nodes.approve.disabled, true);
    assert.ok(detail.indexOf('data-sq-otp-status') < detail.indexOf('data-sq-code'));
});

test('retry becomes available while code is still editable, then expiry locks both controls', async () => {
    const h = harness([{body:{ok:true,version:3}}]);
    await h.fire('click','send-otp');
    h.advance(61);
    assert.equal(h.nodes['send-otp'].textContent, 'ارسال مجدد کد');
    assert.equal(h.nodes.code.disabled, false);
    h.nodes.code.value = '۰١2۳٤۵';
    await h.fire('change','code');
    assert.equal(h.nodes.approve.disabled, false);
    h.advance(240);
    assert.equal(h.nodes.approve.disabled, true);
    assert.equal(h.nodes.code.disabled, true);
    assert.equal(h.nodes.code.value, '');
    assert.equal(h.nodes['resend-hint'].hidden, true);
    assert.match(h.nodes['otp-status'].textContent, /مهلت/);
    assert.equal(h.calls.length, 1);
});

test('status check restores only the authorized same-version session without sending another SMS', async () => {
    const h = harness([detailFixture({sqOtpSent:'1', sqOtpLeft:'15', sqResendIn:'30'}),
        detailFixture({sqOtpSent:'1', sqOtpLeft:'15', sqVersion:'4'})]);
    h.nodes['check-code'].dataset.url = '/detail';
    h.nodes['reject-reason'].value = 'یادداشت مدیر';
    await h.fire('click','check-code');
    assert.equal(h.nodes.code.disabled,false);
    assert.equal(h.nodes['send-otp'].disabled,true);
    assert.equal(h.nodes['reject-reason'].value,'یادداشت مدیر');
    await h.fire('paste','code',{clipboardData:{getData:()=> '۰۱۲ ٣٤٥'}});
    assert.equal(h.nodes.code.value, '012345');
    assert.equal(h.nodes.approve.disabled,false);
    await h.fire('paste','code',{clipboardData:{getData:()=> '03101 123456'}});
    assert.equal(h.nodes.approve.disabled,true);
    await h.fire('paste','code',{clipboardData:{getData:()=> '٠١٢٣٤٥'}});
    assert.doesNotMatch(h.nodes['otp-status'].textContent,/کپی کنید/);
    assert.equal(h.nodes.approve.disabled,false);
    await h.fire('click','check-code');
    assert.deepEqual(h.calls,[['/detail',null],['/detail',null]]);
    assert.equal(h.nodes.code.disabled,true);
    assert.equal(h.nodes.actions.isConnected,false);
});

test('failed resend reconciles the active session and retry wait with a read-only check', async () => {
    for (const usable of ['0','1']) {
        const h = harness([{body:{ok:true,version:3}},
            {ok:false,status:422,body:{errors:{otp:['ارسال ناموفق بود.']}}},
            detailFixture({sqOtpSent:usable, sqOtpLeft:usable === '1' ? '90' : '0', sqResendIn:'60'})]);
        h.nodes['check-code'].dataset.url = '/detail';
        await h.fire('click','send-otp');
        h.advance(61);
        h.nodes.code.value = '۱۲۳۴۵۶';
        await h.fire('input','code');
        await h.fire('click','send-otp');
        assert.equal(h.nodes.code.value, '');
        assert.equal(h.nodes.approve.disabled,true);
        assert.equal(h.nodes.code.disabled,usable !== '1');
        assert.equal(h.nodes['send-otp'].disabled,true);
        assert.deepEqual(h.calls.map(row=>row[0]),['/otp','/otp','/detail']);
        h.advance(61);
        assert.equal(h.nodes['resend-hint'].hidden,usable !== '1');
        assert.equal(h.nodes['send-otp'].disabled,false);
    }
});

test('failed resend cannot restore a previous label on network loss or an unconfirmed response', async () => {
    const h = harness([{body:{ok:true,version:3}},{ok:false,status:500,body:{}},{ok:false,status:500,body:{}}]);
    h.nodes['check-code'].dataset.url = '/detail';
    await h.fire('click','send-otp');
    h.advance(61);
    await h.fire('click','send-otp');
    assert.equal(h.nodes['resend-hint'].textContent,'');
    assert.equal(h.nodes['send-otp'].textContent,'ارسال کد یک‌بارمصرف');
    assert.equal(h.nodes.approve.disabled,true);
    assert.equal(h.nodes.code.disabled,true);
});

test('server lockout and short-lived requests override the OTP and resend timers', async () => {
    const h = harness([detailFixture({sqOtpSent:'1',sqOtpLeft:'300',sqRequestLeft:'2'}),
        detailFixture({sqOtpSent:'0',sqOtpLeft:'0',sqOtpBlocked:'1'})]);
    h.nodes['check-code'].dataset.url='/detail';
    await h.fire('click','check-code');
    assert.equal(h.nodes.code.disabled,false);
    h.advance(3);
    assert.equal(h.nodes.code.disabled,true);
    assert.equal(h.nodes['send-otp'].disabled,true);
    await h.fire('click','check-code');
    assert.equal(h.nodes.code.disabled,true);
    assert.equal(h.nodes['send-otp'].disabled,true);
});
