const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../public/js/learning.js'), 'utf8');
function harness({initialError=false} = {}) {
    const el = props => ({dataset:{}, listeners:{}, addEventListener(type, cb){(this.listeners[type] ||= []).push(cb);}, emit(type){for(const fn of this.listeners[type] || []) fn();}, ...props});
    const status = el({}), retry = el({hidden:true}), loads = [];
    const video = el({dataset:{learningFallbackSrc:'/learning/media/8/stream'}, src:'https://storage.example.test/a.mp4?signature=example', currentTime:0, readyState:0, duration:0, paused:true, error:initialError?{code:4}:null, load(){loads.push(this.src); this.error=null;}, play(){return Promise.resolve();}});
    const root=el({querySelector(s){return {'[data-learning-video]':video,'[data-learning-video-feedback]':status,'[data-learning-retry]':retry}[s]||null;},querySelectorAll(){return [];}});
    const document=el({readyState:'complete',querySelector(){return null;},querySelectorAll(s){return s==='[data-learning-player]'?[root]:[];}});
    const window=el({setTimeout:()=>1,clearTimeout(){},location:{origin:'https://inventory.local'}});
    vm.runInNewContext(source,{document,window,console,URL});
    return {video,status,retry,loads};
}
test('already-failed direct video switches to authenticated relay once',()=>{const h=harness({initialError:true});assert.equal(h.video.src,'/learning/media/8/stream');assert.equal(h.loads.length,1);});
test('a failed relay stops retry loop and explains playback error',()=>{const h=harness();h.video.error={code:4};h.video.emit('error');h.video.error={code:4};h.video.emit('error');assert.equal(h.loads.length,1);assert.equal(h.retry.hidden,false);assert.match(h.status.textContent,/فرمت/);});
test('manual retry uses the local fallback, not the expired direct URL',()=>{const h=harness();h.retry.emit('click');assert.equal(h.video.src,'/learning/media/8/stream');assert.equal(h.loads.length,1);});
test('both native video elements specify an authenticated fallback URL',()=>{for(const f of ['lesson.blade.php','mini-player.blade.php']){const s=fs.readFileSync(path.join(__dirname,'../../resources/views/learning',f),'utf8');assert.match(s,/data-learning-fallback-src=/);assert.match(s,/learning\.media\.stream/);}});
