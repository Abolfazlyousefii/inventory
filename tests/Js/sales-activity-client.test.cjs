const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const filename=path.join(__dirname,'../../public/js/sales-activity.js');
function load() {
  const context={window:{},document:{querySelector:()=>null},Intl,URL};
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
