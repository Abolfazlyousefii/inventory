const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../public/js/learning.js'), 'utf8');
const event = () => ({ prevented:false, preventDefault(){this.prevented=true;}, stopImmediatePropagation(){} });
const element = (props={}) => ({dataset:{},textContent:'',listeners:{},addEventListener(type,fn){this.listeners[type]=fn;},...props});
function notesHarness() {
    const status = element(), field = element({value:'', focus(){}}), submit = element({disabled:true}), label=element(), cancel=element(), empty=element();
    let notes=[], fail=false, nextId=1, requests=[];
    const list=element({querySelectorAll(s){return s==='button'?notes.flatMap(n=>[n.edit,n.del]):notes;},prepend(entry){notes=[entry,...notes.filter(n=>n!==entry)];}});
    function entry() {
        const content=element(), date=element();
        const n=element({querySelector(s){return s.includes('content')?content:date;},remove(){notes=notes.filter(item=>item!==this);}});
        const action=(kind)=>element({hasAttribute(name){return name===`data-learning-note-${kind}`;},closest(s){return s.startsWith('button')?this:n;}});
        n.edit=action('edit');n.del=action('delete');return n;
    }
    const template={content:{firstElementChild:{cloneNode:entry}}};
    const form=element({dataset:{noteUrl:'/notes'},querySelector(s){return {'button[type="submit"]':submit,'[data-learning-note-status]':status,'textarea[name="content"]':field,'[data-learning-note-label]':label,'[data-learning-note-cancel]':cancel}[s];}});
    const document={readyState:'complete',querySelector(s){return {'[data-learning-note-form]':form,'[data-learning-notes-list]':list,'[data-learning-notes-empty]':empty,'[data-learning-note-template]':template}[s]||null;},querySelectorAll(){return [];},addEventListener(){}};
    const window={confirm:()=>true};
    const fetch=async(url,opts)=>{
        requests.push({url,method:opts.method,body:opts.body?JSON.parse(opts.body):null});
        const result=fail?{ok:false,message:'retry'}:opts.method==='DELETE'?{ok:true,deleted:true}:{ok:true,note:{id:opts.method==='POST'?nextId++:Number(url.split('/').pop()),content:JSON.parse(opts.body).content,updated_at:'10:00'}};
        return {ok:result.ok,headers:{get:()=> 'application/json'},json:async()=>result};
    };
    vm.runInNewContext(source,{document,window,fetch,console});
    return {field,submit,status,empty,cancel,requests,notes:()=>notes,fail:()=>{fail=true;},recover:()=>{fail=false;},async save(text){field.value=text;const e=event();await form.listeners.submit(e);assert.equal(e.prevented,true);},async edit(id){await list.listeners.click({target:notes.find(n=>n.dataset.learningNoteId===String(id)).edit});},async del(id){await list.listeners.click({target:notes.find(n=>n.dataset.learningNoteId===String(id)).del});}};
}
test('late initialization enables note and saves independent entries without navigation',async()=>{
    const c=notesHarness();assert.equal(c.submit.disabled,false);assert.equal(c.empty.hidden,false);
    await c.save('First note');assert.equal(c.field.value,'');assert.equal(c.empty.hidden,true);assert.match(c.status.textContent,/ذخیره شد/);
    await c.save('<b>Second note</b>');assert.equal(c.notes().length,2);assert.equal(c.notes()[0].querySelector('content').textContent,'<b>Second note</b>');
    assert.deepEqual(c.requests.map(r=>[r.url,r.method]),[['/notes','POST'],['/notes','POST']]);
});
test('editing updates only that note and deletion removes only that note, without navigation',async()=>{
    const c=notesHarness();await c.save('One');await c.save('Two');await c.edit(1);assert.equal(c.field.value,'One');await c.save('Updated one');
    assert.equal(c.notes().length,2);assert.equal(c.notes()[0].querySelector('content').textContent,'Updated one');assert.equal(c.requests.at(-1).method,'PUT');assert.equal(c.requests.at(-1).url,'/notes/1');
    await c.del(2);assert.equal(c.requests.at(-1).method,'DELETE');assert.equal(c.notes().length,1);await c.del(1);assert.equal(c.empty.hidden,false);
});
test('server rejects note, preserves draft and lets user retry',async()=>{
    const c=notesHarness();c.fail();await c.save('Keep this');assert.equal(c.status.textContent,'retry');assert.equal(c.field.value,'Keep this');assert.equal(c.submit.disabled,false);assert.equal(c.notes().length,0);
    c.recover();await c.save(c.field.value);assert.equal(c.notes().length,1);c.fail();await c.del(1);assert.equal(c.notes().length,1);assert.equal(c.status.textContent,'retry');
});
test('rating updates visible summary without navigation',async()=>{
    let handler,sent;const status=element(),submit=element({disabled:true}),text=element({value:'My feedback'}),value=element({value:'4'}),summary={},average={};
    const form=element({dataset:{ratingUrl:'/rating'},querySelector(s){return {'button[type="submit"]':submit,'[data-learning-rating-status]':status,'[data-learning-rating-value]':value,'[name="comment"]':text}[s];},querySelectorAll(){return [];},closest(){return {querySelector(s){return s.endsWith('span')?summary:average;}};}});
    const document={readyState:'complete',querySelector:s=>s==='[data-learning-rating-form]'?form:null,querySelectorAll:()=>[],addEventListener(){}};
    const fetch=async(url,opts)=>{sent={url,opts};return {ok:true,headers:{get:()=> 'application/json'},json:async()=>({ok:true,average:4,count:2})};};
    vm.runInNewContext(source,{document,window:{},fetch,console});handler=form.listeners.submit;const e=event();await handler(e);assert.equal(e.prevented,true);assert.equal(JSON.parse(sent.opts.body).rating,4);assert.equal(average.textContent,4);assert.match(summary.textContent,/2/);
});
