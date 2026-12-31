const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../public/js/learning.js'), 'utf8');
const blade = fs.readFileSync(path.join(__dirname, '../../resources/views/learning/lesson.blade.php'), 'utf8');
const wait = () => new Promise(resolve => setImmediate(resolve));
function preferencesHarness(respond) {
    const input = (name, value, checked=false) => ({name,value,checked,type:name==='playback_rate'?'select-one':'checkbox',listeners:{},addEventListener(type,fn){this.listeners[type]=fn;}});
    const mini = input('mini_player_enabled','1'); const pip = input('pip_enabled','1'); const rate = input('playback_rate','1');
    const status = {dataset:{},textContent:''}; const miniButton={hidden:true}, pipButton={hidden:true};
    const inputs = [mini,pip,rate]; const sent=[];
    const form={dataset:{preferencesUrl:'/preferences'},querySelector(s){return inputs.find(i=>s===`[name="${i.name}"]`) || (s.includes('status')?status:null);},querySelectorAll(){return inputs;},addEventListener(){}};
    // No video: this also verifies settings bind independently of video initialization.
    const root={dataset:{},querySelector(s){if(s==='[data-learning-lesson-preferences]')return form;if(s==='[data-learning-mini-open]')return miniButton;if(s==='[data-learning-pip]')return pipButton;return null;}};
    const document={readyState:'complete',querySelector(){return null;},querySelectorAll(s){return s==='[data-learning-player]'?[root]:[];},addEventListener(){}};
    const fetch=async(url,opts)=>{const body=JSON.parse(opts.body);sent.push(body);const result=await respond(body);return {ok:result.ok,headers:{get:()=> 'application/json'},json:async()=>result};};
    vm.runInNewContext(source,{document,window:{},fetch,console});
    return {mini,pip,rate,status,miniButton,pipButton,sent,change(el,val){if(el.type==='checkbox')el.checked=val;else el.value=String(val);assert.equal(typeof el.listeners.change,'function');el.listeners.change();}};
}
test('gear menu contains playback speed, no manual save and no default link',()=>{
    const menu=blade.split('<details class="learning-video-settings">')[1].split('</details>')[0];
    assert.match(menu,/name="playback_rate"/);assert.doesNotMatch(menu,/type="submit"|سرعت پیش‌فرض/);
});
test('settings autosave only changed fields, in order, even when changes happen during a request',async()=>{
    let resolveFirst; const state={mini_player_enabled:false,pip_enabled:false,playback_rate:1};let n=0;
    const h=preferencesHarness(async(body)=>{if(++n===1)await new Promise(r=>resolveFirst=r);Object.assign(state,body);return {ok:true,...state};});
    h.change(h.mini,true);await wait();h.change(h.rate,1.5);h.change(h.pip,true);assert.equal(h.sent.length,1);resolveFirst();await wait();await wait();
    assert.deepEqual(h.sent,[{mini_player_enabled:true},{playback_rate:1.5},{pip_enabled:true}]);assert.equal(h.mini.checked,true);assert.equal(h.pip.checked,true);assert.equal(h.rate.value,'1.5');
});
test('failed autosave restores prior field and permits another attempt',async()=>{
    let n=0;const h=preferencesHarness(async(body)=>++n===1?{ok:false,message:'retry'}:{ok:true,mini_player_enabled:false,pip_enabled:false,playback_rate:body.playback_rate});
    h.change(h.rate,2);await wait();assert.equal(h.rate.value,'1');assert.match(h.status.textContent,/retry/);h.change(h.rate,1.25);await wait();assert.equal(h.rate.value,'1.25');assert.equal(h.sent.length,2);
});
test('notes use an independent list and empty composer',()=>{assert.match(blade,/data-learning-notes-list/);assert.match(blade,/data-learning-note-template/);assert.doesNotMatch(blade,/\$note\?->content/);});
