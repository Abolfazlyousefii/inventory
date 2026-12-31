const test = require('node:test');
const assert = require('node:assert/strict');
const vm = require('node:vm');
const fs = require('node:fs');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../../public/js/learning-admin.js'), 'utf8');
// Expose the internal preflight only in the test VM; no global hook in production.
function harness(mode){
    let revoked=0, probe;
    const document={addEventListener(){},querySelector(){return null;},createElement(){return probe={duration:10,readyState:0,videoWidth:1280,videoHeight:720,removeAttribute(){},load(){},set src(v){if(mode==='ok'){this.readyState=2;this.onloadeddata?.();}else if(mode==='unsupported'){this.error={code:4};this.onerror?.();}else if(mode==='audio'){this.readyState=2;this.videoWidth=0;this.onloadeddata?.();}}};}};
    const window={setTimeout(fn){if(mode==='timeout')queueMicrotask(fn);return 1;},clearTimeout(){}};
    const URL={createObjectURL(){return 'blob:local-video';},revokeObjectURL(){revoked++;}};
    const context={document,window,URL,queueMicrotask,console};
    vm.runInNewContext(source.replace(/\}\)\(\);\s*$/, 'globalThis.validateVideoFile = validateVideoFile; })();'),context);
    return {check:()=>context.validateVideoFile({name:'test.mp4'}),revoked:()=>revoked};
}
test('a locally decodable video returns its duration before upload',async()=>{const h=harness('ok');assert.equal(await h.check(),10);assert.equal(h.revoked(),1);});
test('unsupported local video is rejected before upload',async()=>{const h=harness('unsupported');await assert.rejects(h.check(),/فرمت|مرورگر/);assert.equal(h.revoked(),1);});
test('audio-only file with a video extension is rejected',async()=>{const h=harness('audio');await assert.rejects(h.check(),/تصویر|ویدئو/);});
test('timeout does not silently accept an unverified video',async()=>{const h=harness('timeout');await assert.rejects(h.check(),/بررسی|زمان/);});
test('both upload forms validate before any metadata requests',()=>{const create=source.slice(source.indexOf("createForm.addEventListener('submit'"));const edit=source.slice(source.indexOf("start.addEventListener('click', async"));assert.ok(create.indexOf('await validateVideoFile(file)')>=0&&create.indexOf('await validateVideoFile(file)')<create.indexOf('await requestJson'));assert.ok(edit.indexOf('await validateVideoFile(file)')>=0&&edit.indexOf('await validateVideoFile(file)')<edit.indexOf('await requestJson'));});
