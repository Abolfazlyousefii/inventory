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

const view = name => fs.readFileSync(path.join(__dirname, '../../resources/views', name + '.blade.php'), 'utf8');

test('quota approvals no longer mount a second inbox in sales activity or the preinvoice queue', () => {
  for (const file of ['commercial/sales-activity/panel', 'sales-workflow/index', 'sales-workflow/queue-tabs']) {
    assert.doesNotMatch(view(file), /quota[_-](requests|status|panel|tab|counter)|manager-quota|data-sq-|filter.+['"]quota['"]/, file);
  }
  assert.doesNotMatch(view('sales-workflow/index'), /commercial\.sales-activity\.(assets|dialog)|data-sf-root/);
  assert.doesNotMatch(fs.readFileSync(filename, 'utf8'), /data-sq-|sqDetail|postQuota|data-sales-quota/);
});

test('the commercial menu links to one special-sales inbox with one live counter, hidden at zero', () => {
  const sidebar = view('layouts/sidebar');
  const sales = sidebar.split('data-accordion-section="sales"')[1].split('data-accordion-section=')[0];
  assert.equal((sidebar.match(/route\('commercial\.special-sales\.index'/g) || []).length, 1);
  assert.equal((sidebar.match(/data-sales-quota-pending-count/g) || []).length, 1);
  const link = sales.match(/<a\b[^>]*href="\{\{ route\('commercial\.special-sales\.index'\) \}\}"[^>]*>[\s\S]*?<\/a>/)?.[0];
  assert.ok(link, 'the inbox belongs in بازرگانی و فروش');
  assert.match(link, /فروش ویژه و سهمیه/);
  assert.match(link, /data-sales-quota-badge[\s\S]*data-sales-quota-pending-count/);
  assert.match(link, /data-endpoint=.*quota-requests\.pending-count/);
  assert.match(link, /@if\(\$quotaPendingCount === 0\) hidden @endif/);
});

test('normal links preserve search, history and page when opening a request and going back', () => {
  const inbox = view('commercial/special-sales');
  assert.match(inbox, /\$index = 'commercial\.special-sales\.index'/);
  assert.match(inbox, /\$params = request\(\)->only\('history', 'q', 'page'\)/);
  assert.match(inbox, /href="\{\{ route\(\$index, \['request' => \$row->uuid\] \+ \$params\) \}\}"/);
  assert.match(inbox, /href="\{\{ route\(\$index, \$params\) \}\}">بازگشت به فهرست/);
  assert.match(inbox, /<form method="get"[\s\S]*?name="history" value="1"[\s\S]*?name="q"[\s\S]*?<\/form>/);
  assert.doesNotMatch(inbox, /data-sf-(open|nav|filter)|sales-workflow\.index|sales-activity\.quota-requests\.show/);
});

test('quota manager endpoints are registered once', () => {
  const root = path.join(__dirname, '../..');
  const routes = fs.readFileSync(path.join(root, 'routes/web.php'), 'utf8');
  assert.equal((routes.match(/Route::get\('\{uuid\}'/g) || []).length, 1);
  assert.equal((routes.match(/Route::get\('pending-count'/g) || []).length, 1);
  assert.equal((routes.match(/Route::post\('\{uuid\}\/sms\/\{outboxId\}\/retry'/g) || []).length, 1);
});

