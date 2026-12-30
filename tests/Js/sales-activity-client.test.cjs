const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const filename=path.join(__dirname,'../../public/js/sales-activity.js');
function load() {
  const context={window:{},document:{querySelector:()=>null,addEventListener:()=>{}},Intl,URL};
  vm.runInNewContext(fs.readFileSync(filename,'utf8'),context,{filename});
  return context.window.SalesActivityClient;
}
test('tooltip data hides zero counters and does not change the supplied counts',()=>{
  const api=load();
  const result=api.positive([{count:0,label:'منتظر'},{count:3,label:'ارتباط'},{count:0,label:'بدون سابقه'}]);
  assert.equal(result.length,1);assert.equal(result[0].count,3);assert.equal(result[0].label,'ارتباط');
});
test('tooltip share uses exactly the selected part and denominator',()=>{
  const api=load();
  assert.equal(api.percentage(3,10),30);assert.equal(api.percentage(1,3),33.3);assert.equal(api.percentage(0,0),null);
});

test('quota request list exposes a real drawer link and a fragment response target', () => {
  const root = path.join(__dirname, '../..');
  const list = fs.readFileSync(path.join(root, 'resources/views/commercial/sales-activity/quota-requests.blade.php'), 'utf8');
  const detail = fs.readFileSync(path.join(root, 'resources/views/commercial/sales-activity/quota-request-detail.blade.php'), 'utf8');

  assert.match(list, /<a\b[^>]*data-sf-open[^>]*data-sq-detail="\{\{\s*route\('commercial\.sales-activity\.quota-requests\.show'/s);
  assert.match(list, /href="\{\{\s*route\('commercial\.special-sales\.index'/);
  assert.match(fs.readFileSync(filename, 'utf8'), /link\.dataset\.sqDetail\|\|link\.getAttribute\('href'\)/);
  assert.match(detail, /data-sf-fragment/);
});

test('only the manager queue renders the quota tab and its filter form', () => {
  const root = path.join(__dirname, '../..');
  const panel = fs.readFileSync(path.join(root, 'resources/views/commercial/sales-activity/panel.blade.php'), 'utf8');
  const quota = fs.readFileSync(path.join(root, 'resources/views/commercial/sales-activity/quota-requests.blade.php'), 'utf8');

  const queue = fs.readFileSync(path.join(root, 'resources/views/sales-workflow/queue-tabs.blade.php'), 'utf8');
  assert.doesNotMatch(panel, /quota_requests|quota-requests|name="quota_status"|sf-quota-counter/);
  assert.match(queue, /sq-quota-tab.+sales-workflow\.index.+filter.+quota/);
  assert.equal((quota.match(/data-sf-filter/g) || []).length, 1);
  assert.match(quota, /درخواست فعالی در انتظار اقدام نیست/);
});

test('sidebar uses one hidden-at-zero quota badge for both counter refreshers', () => {
  const root = path.join(__dirname, '../..');
  const sidebar = fs.readFileSync(path.join(root, 'resources/views/layouts/sidebar.blade.php'), 'utf8');
  assert.equal((sidebar.match(/data-sales-quota-pending-count/g) || []).length, 1);
  assert.match(sidebar, /data-sales-quota-badge[\s\S]*data-sales-quota-pending-count[\s\S]*@if\(\$quotaPendingCount === 0\) hidden @endif/);
});

test('quota manager endpoints are registered once', () => {
  const root = path.join(__dirname, '../..');
  const routes = fs.readFileSync(path.join(root, 'routes/web.php'), 'utf8');
  assert.equal((routes.match(/Route::get\('\{uuid\}'/g) || []).length, 1);
  assert.equal((routes.match(/Route::get\('pending-count'/g) || []).length, 1);
  assert.equal((routes.match(/Route::post\('\{uuid\}\/sms\/\{outboxId\}\/retry'/g) || []).length, 1);
});

