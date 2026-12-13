const {test}=require('node:test');
const assert=require('node:assert/strict');
// Run the same classic scripts as the browser, regardless of the surrounding
// project's package type or Node's default .js module classification.
const {readFileSync}=require('node:fs');
const {resolve}=require('node:path');
const {compileFunction}=require('node:vm');
const browserWindow={};
for(const name of ['finance-payment-date-utils.js','sales-followup-demo-model.js']){
 const filename=resolve(__dirname,'../../public/js',name);
 compileFunction(readFileSync(filename,'utf8'),['window','module'],{filename})(browserWindow,undefined);
}
const demo=browserWindow.SalesFollowupDemo;
const {TODAY,seed,range,dashboard,reportList,taskList,current,reviewReport,reviseReport,createTask,createReport,updateTask,calendarDays,dateLabel,parseDate}=demo;
const manager='manager', seller='s1';
const week=range('week');
const filters={...week,seller:'all'};

test('weekly dashboard reconciles unique customers, communication outcomes, and independent due counts',()=>{
 const s=seed(),d=dashboard(s,manager,filters);
 assert.equal(d.customers,48);assert.equal(d.pending,12);assert.equal(d.overdue,7);assert.equal(d.orders,9);
 assert.equal(d.structured,80);assert.equal(d.legacy,3);assert.equal(d.days.reduce((n,x)=>n+x.total,0),83);
 assert.equal(Object.entries(d.outcomes).filter(([k])=>k!=='legacy').reduce((a,[,b])=>a+b,0),80);
 assert.equal(d.team.reduce((n,x)=>n+x.pending,0),12);
 assert.ok(d.oldOverdue.length>0);
 const a=dashboard(s,manager,{...filters,seller});assert.equal(a.customers,18);assert.equal(a.pending,4);
 assert.equal(a.reports.every(r=>r.authorId===seller),true);
});
test('outside branch and other sellers are excluded; historical author is not current owner',()=>{
 const s=seed();assert.ok(reportList(s,manager).every(r=>r.authorId!=='outside'));
 assert.ok(taskList(s,seller).every(t=>t.assignedTo===seller));
 assert.ok(reportList(s,seller).every(r=>r.authorId===seller));
 assert.throws(()=>reportList(s,manager,{seller:'outside'}));
 const r=reportList(s,manager).find(r=>r.customerId==='s1-c1');
 s.customers.find(c=>c.id===r.customerId).ownerId='s2';
 assert.ok(reportList(s,manager,{seller:'s1'}).some(x=>x.id===r.id));
});
test('review is version-specific, viewing is inert, clarification and revision preserve history',()=>{
 const s=seed(),r=reportList(s,manager).find(r=>r.authorId===seller&&current(r).review.status==='pending');
 assert.equal(current(r).review.status,'pending');
 assert.throws(()=>reviewReport(s,seller,r.id,1,'approved'));
 assert.throws(()=>reviewReport(s,manager,r.id,0,'approved'));
 assert.throws(()=>reviewReport(s,manager,r.id,1,'clarification','  '));
 reviewReport(s,manager,r.id,1,'clarification','جزئیات بیشتر');
 const prev=structuredClone(current(r));
 reviseReport(s,seller,r.id,1,{body:'گزارش اصلاح شد',outcome:'negotiation',nextAction:'تماس بعدی'});
 assert.deepEqual(r.versions[0],prev);assert.equal(current(r).version,2);assert.equal(current(r).review.status,'pending');
 assert.throws(()=>reviewReport(s,manager,r.id,1,'approved'));
 reviewReport(s,manager,r.id,2,'approved');assert.equal(current(r).review.actorId,manager);
 reviseReport(s,seller,r.id,2,{body:'نسخه سوم',outcome:'no_answer',nextAction:'تماس مجدد'});
 assert.equal(r.versions[1].review.status,'approved');assert.equal(current(r).review.status,'pending');
});
test('calendar uses Saturday-first Persian months and validates leap dates',()=>{
 assert.equal(dateLabel(TODAY),'۱۴۰۵/۰۹/۲۰');assert.equal(week.end-week.start,6);
 assert.equal(calendarDays(parseDate('1405/01/01'),'week')[0],parseDate('1405/01/01'));
 assert.equal(calendarDays(parseDate('1405/12/01'),'month').length%7,0);
 assert.throws(()=>parseDate('1405/12/30'));
 assert.equal(range('month').end-range('month').start+1,30);
 assert.throws(()=>range('custom','1405/09/20','1405/09/01'));
});
test('one followup per creation, no fabricated activity; completion creates one pending report',()=>{
 const s=seed(),reports=s.reports.length,tasks=s.tasks.length;
 const input={customerId:'s1-c1',title:'پیگیری جدید',kind:'call',day:TODAY+1,time:'10:00',priority:'high'};
 assert.throws(()=>createTask(s,manager,input));assert.throws(()=>createTask(s,seller,{...input,customerId:'s2-c1'}));
 const t=createTask(s,seller,input);assert.equal(s.tasks.length,tasks+1);assert.equal(s.reports.length,reports);
 assert.throws(()=>updateTask(s,manager,t.id,1,'reschedule',{day:TODAY+2,time:'11:00',reason:'تغییر'}));
 assert.throws(()=>updateTask(s,seller,t.id,1,'reschedule',{day:TODAY+2,time:'11:00',reason:''}));
 updateTask(s,seller,t.id,1,'reschedule',{day:TODAY+2,time:'11:00',reason:'تغییر زمان'});
 assert.equal(t.version,2);assert.equal(s.tasks.length,tasks+1);assert.equal(t.history.length,1);
 assert.throws(()=>updateTask(s,seller,t.id,1,'cancel',{reason:'قدیمی'}));
 assert.throws(()=>updateTask(s,seller,t.id,2,'complete',{body:'انجام',outcome:'negotiation',nextAction:''}));
 updateTask(s,seller,t.id,2,'complete',{body:'انجام',outcome:'negotiation',nextAction:'پیگیری بعدی'});
 assert.equal(t.status,'done');assert.equal(s.reports.length,reports+1);assert.equal(current(s.reports.at(-1)).review.status,'pending');
 assert.throws(()=>updateTask(s,seller,t.id,3,'complete',{body:'دوباره',outcome:'negotiation',nextAction:'هیچ'}));
 assert.equal(s.reports.length,reports+1);
});
test('cancelling requires a reason and does not add a communication report',()=>{
 const s=seed(),t=taskList(s,seller).find(t=>t.status==='open'),before=s.reports.length;
 assert.throws(()=>updateTask(s,seller,t.id,t.version,'cancel',{reason:' '}));
 updateTask(s,seller,t.id,t.version,'cancel',{reason:'مشتری درخواست لغو داد'});
 assert.equal(t.status,'cancelled');assert.equal(s.reports.length,before);
});

test('standalone contacts record actual and registered dates separately and retry safely',()=>{
 const s=seed(),n=s.reports.length;
 const data={customerId:'s1-c1',kind:'call',body:'نمونه تماس',outcome:'quote',nextAction:'ارسال قیمت',day:TODAY-1,time:'09:30',requestKey:'new-contact'};
 assert.throws(()=>createReport(s,seller,{...data,customerId:'s2-c1'}));
 assert.throws(()=>createReport(s,seller,{...data,day:TODAY+1}));
 const r=createReport(s,seller,data);assert.equal(current(r).activityDay,TODAY-1);assert.equal(current(r).recordedDay,TODAY);
 assert.equal(createReport(s,seller,data).id,r.id);assert.equal(s.reports.length,n+1);
 assert.throws(()=>createReport(s,seller,{...data,body:'تغییر'}));
});

test('calendar creation uses a stable request key and rejects changed duplicates',()=>{
 const s=seed(),initial=s.tasks.length;
 const input={customerId:'s1-c1',title:'یک پیگیری',kind:'call',day:TODAY,time:'18:00',priority:'normal',requestKey:'one-task'};
 const task=createTask(s,seller,input);
 assert.equal(createTask(s,seller,input).id,task.id);
 assert.equal(s.tasks.length,initial+1);
 assert.throws(()=>createTask(s,seller,{...input,time:'19:00'}));
 assert.throws(()=>createTask(s,'s2',{...input,customerId:'s2-c1'}));
});
test('report registration, actual activity, and task due date are separate filter bases',()=>{
 const s=seed(),today={...range('today'),seller};
 const before=dashboard(s,manager,today);
 createReport(s,seller,{customerId:'s1-c1',kind:'call',body:'ثبت با تأخیر',outcome:'quote',nextAction:'ارسال قیمت',day:TODAY-1,time:'10:00'});
 const t=createTask(s,seller,{customerId:'s1-c1',title:'پیگیری آینده',kind:'call',day:TODAY+1,time:'09:00',priority:'high'});
 const after=dashboard(s,manager,today);
 assert.equal(after.reports.length,before.reports.length);
 assert.equal(after.pending,before.pending+1);
 assert.equal(after.overdue,before.overdue);
 assert.ok(!after.tasks.some(x=>x.id===t.id));
 assert.equal(after.oldOverdue.length,before.oldOverdue.length);
});
test('only valid customer-linked orders count and duplicate reports do not inflate customers',()=>{
 const s=seed(),d=dashboard(s,manager,filters);
 assert.ok(d.reports.filter(r=>r.orderId===s.orders[0].id).length>1);
 s.orders[0].valid=false;
 assert.equal(dashboard(s,manager,filters).orders,d.orders-1);
});

test('chart report slices reconcile each day, outcome, and seller with their exact matching records',()=>{
 const s=seed(),d=dashboard(s,manager,filters), day=d.days[4];
 const full=demo.reportSlice(d.reports,{day:day.day});
 assert.equal(full.total,24);assert.equal(full.customers,day.customers);
 assert.deepEqual(full.reviews,day.reviews);
 for(const [key,count] of Object.entries(day.outcomes)){
  const part=demo.reportSlice(d.reports,{day:day.day,outcome:key});
  assert.equal(part.total,count);
  assert.equal(part.rows.every(r=>current(r).activityDay===day.day&&(current(r).outcome||'legacy')===key),true);
  assert.equal(Object.values(part.reviews).reduce((a,b)=>a+b,0),count);
  assert.equal(part.customers,new Set(part.rows.map(r=>r.customerId)).size);
 }
 for(const [key,count] of Object.entries(d.outcomes))assert.equal(demo.reportSlice(d.reports,{outcome:key}).total,count);
 const member=demo.reportSlice(d.reports,{seller});
 assert.equal(member.customers,18);
 assert.equal(member.customerGroups.length,18);
 assert.equal(new Set(member.customerGroups.map(g=>g.customerId)).size,18);
 assert.equal(member.customerGroups.flatMap(g=>g.rows).length,member.total);
 assert.ok(member.customerGroups.every(g=>g.rows.every(r=>r.authorId===seller&&r.customerId===g.customerId)));
 const scoped=dashboard(s,manager,{...filters,seller});
 assert.equal(demo.reportSlice(scoped.reports,{seller:'s2'}).total,0);
 const outside=demo.reportSlice(d.reports,{seller:'outside'});
 assert.equal(outside.total,0);
});

test('chart slices reflect outcome revisions, selected date range, and actual activity date',()=>{
 const s=seed(),r=reportList(s,manager).find(r=>r.authorId===seller&&current(r).outcome==='negotiation');
 const day=current(r).activityDay;
 const f={start:day,end:day,seller};
 const before=dashboard(s,manager,f);
 const n=demo.reportSlice(before.reports,{day,outcome:'negotiation'}).total;
 const q=demo.reportSlice(before.reports,{day,outcome:'quote'}).total;
 reviseReport(s,seller,r.id,current(r).version,{body:'اصلاح',outcome:'quote',nextAction:'ارسال قیمت'});
 const after=dashboard(s,manager,f);
 assert.equal(demo.reportSlice(after.reports,{day,outcome:'negotiation'}).total,n-1);
 assert.equal(demo.reportSlice(after.reports,{day,outcome:'quote'}).total,q+1);
 assert.equal(demo.reportSlice(after.reports,{day:day+1}).total,0);
 assert.ok(demo.reportSlice(after.reports,{day,outcome:'quote'}).rows.some(x=>x.id===r.id));
});
