"""Real messenger markup, CSS and JS with mocked endpoints. No ERP database.
Run: python tests/browser/messenger.py (Playwright and Chromium required).
"""
import os
import re
from pathlib import Path
from urllib.parse import urlparse, parse_qs
import json
import base64
from playwright.sync_api import expect, sync_playwright

ROOT = Path(__file__).resolve().parents[2]
widget = (ROOT / 'resources/views/messenger/widget.blade.php').read_text()
for name, path in {'sync':'/messenger/sync','people':'/messenger/people','send':'/messenger/0/send','read':'/messenger/0/read'}.items():
    widget = re.sub(r'\{\{ route\(\'messenger\.' + name + r"'.*?\) \}\}", path, widget)
styles = '\n'.join((ROOT / 'public/css' / name).read_text() for name in ['admin-theme.css','app-theme.css','messenger.css'])
html = f'''<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8"><base href="http://localhost:8000/"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="mock"><style>{styles}</style></head><body>{widget}</body></html>'''

peer = {'id':2,'name':'کاربر آزمایشی','position':'مالی','can_send':True}
directory = [peer] + [dict(id=i, name=f'کارمند {i:02}', position='انبار', can_send=True) for i in range(3,57)]
rows = [{'id':1,'body':'<img src=x onerror=alert(1)>','mine':False,'read_at':None,'created_at':'2026-11-28T07:00:00Z'}]
received_ids = []
fail_send = [True]
fail_sync = [False]
errors = []
photo = base64.b64decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1ioAAAAASUVORK5CYII=")
image_uploads = []

def unread(): return sum(not m['mine'] and not m['read_at'] for m in rows)

def handle(raw_url, options):
    url = urlparse(raw_url); query = parse_qs(url.query); path = url.path
    def response(data, status=200): return {'data':data, 'status':status}
    if path == '/messenger/sync':
        if fail_sync[0]: return response({},503)
        result = {'count':unread()}
        if 'list' in query: result['conversations'] = [dict(peer,last_message=rows[-1]['body'],last_at=rows[-1]['created_at'],unread=unread())]
        if 'peer' in query:
            after = int(query.get('after',['0'])[0]); before = int(query.get('before',['100000'])[0]); matching = [m for m in rows if after<m['id']<before]; result.update(peer=peer,messages=matching[:50] if 'after' in query else matching[-50:],has_more=len(matching)>50,receipts={})
        return response(result)
    if path == '/messenger/people':
        term = query.get('q',[''])[0]; number = int(query.get('page',['1'])[0]); filtered = [person for person in directory if term in person['name'] or term in person['position']]; start = (number-1)*50
        return response({'people':filtered[start:start+50], 'has_more':len(filtered)>start+50})
    if path == '/messenger/2/read':
        assert options['headers']['X-CSRF-TOKEN'] == 'mock'
        ids = json.loads(options['body'])['ids']; received_ids.extend(ids)
        for m in rows:
            if m['id'] in ids and not m['mine']: m['read_at'] = '2026-11-28T07:01:00Z'
        return response({'count':unread()})
    if path == '/messenger/2/send':
        assert options['headers']['X-CSRF-TOKEN'] == 'mock'
        data = options['body'] if isinstance(options['body'],dict) else json.loads(options['body'])
        if 'image' in data:
            assert options['headers'].get('Content-Type') is None
            image_uploads.append(data)
            assert bytes(data['image']['bytes']) == photo
        if not any(m.get('client_id') == data['client_id'] for m in rows): rows.append(dict(id=len(rows)+1,body=data['body'],mine=True,read_at=None,created_at='2026-11-28T07:02:00Z',client_id=data['client_id']))
        if 'image' in data:
            m = next(m for m in rows if m.get('client_id')==data['client_id']); m['image'] = {'url':f"/messenger/image/{m['id']}", 'width':1,'height':1}
        if fail_send[0]: fail_send[0] = False; return response({},503)
        return response({'message':next(m for m in rows if m.get('client_id')==data['client_id'])})
    return response({},404)

with sync_playwright() as p:
    browser = p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH','/usr/bin/chromium'),args=['--no-sandbox'])
    page = browser.new_page(viewport={'width':1366,'height':768})
    page.on('pageerror',lambda e:errors.append(str(e)))
    page.route('http://localhost:8000/messenger/image/**',lambda route:route.fulfill(body=photo,content_type='image/png'))
    page.set_content(html)
    page.expose_function('mockMessengerFetch',handle)
    page.evaluate("""() => { window.fetch = async (url, options) => { let body = options.body; if (body instanceof FormData) { const form = Object.fromEntries(body); form.image = {name:form.image.name,bytes:Array.from(new Uint8Array(await form.image.arrayBuffer()))}; body = form; } const result = await window.mockMessengerFetch(url, {headers:options.headers,body}); if (url.endsWith('/send') && window.sendDelay) await new Promise(resolve => setTimeout(resolve,window.sendDelay)); return new Response(JSON.stringify(result.data), {status:result.status,headers:{'Content-Type':'application/json'}}); }; }""")
    page.evaluate("""() => { window.messageAnimations = []; document.addEventListener('animationstart', e => { if (e.target.matches('.em-message')) window.messageAnimations.push(Number(e.target.dataset.messageId)); }); }""")
    page.add_script_tag(content=(ROOT / 'public/js/messenger.js').read_text())
    loc = lambda name: page.locator(f'[data-em="{name}"]')
    expect(loc('badge')).to_have_text('1')
    loc('launch').click(); expect(page.locator('.em-row')).to_have_count(1)
    assert not received_ids, 'Opening panel must not mark messages read'
    page.locator('.em-row').click(); expect(page.locator('.em-message p')).to_have_text(rows[0]['body']); expect(loc('badge')).to_be_hidden()
    assert page.locator('.em-message img').count() == 0
    expect(loc('body')).to_be_focused()
    page.keyboard.type('test message'); page.keyboard.press('Enter'); expect(loc('send')).to_have_text('تلاش مجدد')
    expect(loc('body')).to_be_focused()
    page.keyboard.type('next draft'); expect(loc('body')).to_have_value('next draft')
    loc('send').click(); expect(page.locator('.em-message')).to_have_count(2)
    expect(loc('body')).to_be_focused(); expect(loc('body')).to_have_value('next draft')
    page.keyboard.press('Shift+Enter'); page.keyboard.type('second line'); expect(loc('body')).to_have_value('next draft\nsecond line')
    loc('body').fill('')
    assert len(rows) == 2, 'Retry must use the same client ID'
    page.locator('[data-message-id="1"]').evaluate('(e) => e.dataset.retained = \"yes\"')
    rows.append(dict(id=3,body='live incoming',mine=False,read_at=None,created_at='2026-11-28T07:03:00Z'))
    expect(page.locator('.em-message p').last).to_have_text('live incoming',timeout=12000)
    expect(loc('badge')).to_be_hidden()
    expect(page.locator('[data-message-id="2"]')).to_have_css('background-color','rgb(22, 53, 79)')
    page.locator('html').evaluate('(e) => e.dataset.appTheme = "dark"')
    expect(page.locator('[data-message-id="2"]')).to_have_css('background-color','rgb(35, 90, 126)')
    page.locator('html').evaluate('(e) => delete e.dataset.appTheme')
    page.wait_for_function('window.messageAnimations.includes(3)',timeout=1500)
    expect(page.locator('[data-message-id="1"]')).to_have_attribute('data-retained','yes')
    page.evaluate("window.dispatchEvent(new Event('online'))")
    page.wait_for_timeout(400)
    assert page.evaluate('window.messageAnimations.filter(id => id === 3).length') == 1
    assert page.evaluate('window.messageAnimations.filter(id => id === 1).length') == 0
    assert page.evaluate('window.messageAnimations.filter(id => id === 2).length') == 1
    expect(page.locator('.em-arriving')).to_have_count(0)
    for width,height in [(390,844),(320,568),(844,390),(1366,768)]:
        page.set_viewport_size({'width':width,'height':height}); page.evaluate('() => new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))'); box=loc('panel').bounding_box(); composer=loc('compose').bounding_box()
        assert box['x']>=0 and box['x']+box['width']<=width+1 and box['y']>=0 and box['y']+box['height']<=height+1,box
        assert composer['y']+composer['height']<=height+1,composer
    loc('back').click(); loc('tab-people').click(); expect(page.locator('.em-row')).to_have_count(50)
    page.locator('.em-more').click(); expect(page.locator('.em-row')).to_have_count(55)
    expect(page.locator('.em-row').last).to_contain_text('کارمند 56')
    loc('search').fill('کارمند 56'); expect(page.locator('.em-row')).to_have_count(1); expect(page.locator('.em-row')).to_contain_text('کارمند 56')
    loc('search').fill(''); expect(page.locator('.em-row')).to_have_count(50)
    loc('tab-list').click(); expect(page.locator('.em-row')).to_have_count(1)
    loc('new').click(); expect(page.locator('.em-row')).to_have_count(50)
    # Theme contrast token for dark mode is a dark surface rather than light primary text.
    page.locator('html').evaluate('(e) => e.dataset.appTheme = "dark"')
    expect(loc('launch')).to_have_css('background-color', 'rgb(35, 90, 126)')
    page.locator('html').evaluate('(e) => delete e.dataset.appTheme')
    loc('close').click(); expect(loc('panel')).to_be_hidden()
    # Closed drawer only updates the server count; a large count is capped.
    rows.extend(dict(id=i,body=f'History message {i}',mine=False,read_at=None,created_at='2026-11-28T07:03:00Z') for i in range(4,114))
    page.evaluate("window.dispatchEvent(new Event('online'))")
    expect(loc('badge')).to_have_text('99+')
    loc('launch').click(); expect(page.locator('.em-row')).to_have_count(1); page.locator('.em-row').click()
    expect(page.locator('.em-message')).to_have_count(50)
    expect(loc('older')).to_be_visible()
    # Reading old messages must not force a scroll to new incoming ones.
    loc('messages').evaluate('(e) => e.scrollTop=0')
    loc('older').click(); expect(page.locator('.em-message')).to_have_count(100)
    loc('messages').evaluate('(e) => e.scrollTop=120')
    before = loc('messages').evaluate('(e) => e.scrollTop')
    rows.append(dict(id=114,body='new while reading history',mine=False,read_at=None,created_at='2026-11-28T07:04:00Z'))
    page.evaluate("window.dispatchEvent(new Event('online'))")
    expect(page.locator('.em-message p').last).to_have_text('new while reading history',timeout=12000)
    after = loc('messages').evaluate('(e) => e.scrollTop')
    assert abs(after-before) < 10, (before,after)
    assert 114 not in received_ids, 'Offscreen incoming message must remain unread'
    # Poll failure and recovery keep history and restore server synchronization.
    fail_sync[0] = True; page.evaluate("window.dispatchEvent(new Event('online'))")
    expect(loc('feedback')).to_be_visible()
    fail_sync[0] = False; loc('retry').click(); expect(loc('feedback')).to_be_hidden()
    # Reduced motion must not animate new messages.
    page.emulate_media(reduced_motion='reduce')
    rows.append(dict(id=115,body='reduced motion',mine=False,read_at=None,created_at='2026-11-28T07:05:00Z'))
    page.evaluate("window.dispatchEvent(new Event('online'))")
    expect(page.locator('[data-message-id="115"]')).to_have_css('animation-name','none')
    assert page.evaluate('!window.messageAnimations.includes(115)')
    # Simulate the visual viewport shrinking when a mobile keyboard appears.
    page.set_viewport_size({'width':390,'height':844})
    page.evaluate("""() => {const vv = window.visualViewport; Object.defineProperty(vv, 'height', {configurable:true,value:440}); vv.dispatchEvent(new Event('resize'));}""")
    box = loc('compose').bounding_box(); assert box['y']+box['height'] <= 441, box
    # After sending with Enter and the button, type the next message without clicking the composer.
    loc('back').click(); expect(page.locator('.em-row')).to_have_count(1); page.locator('.em-row').click()
    expect(loc('body')).to_be_focused()
    page.evaluate('window.sendDelay = 1000')
    page.keyboard.type('enter send'); page.keyboard.press('Enter')
    expect(loc('send')).to_be_disabled(); expect(loc('body')).to_be_focused()
    page.keyboard.type('button send'); expect(loc('body')).to_have_value('button send')
    expect(page.locator('.em-message p').last).to_have_text('enter send')
    expect(loc('body')).to_be_focused(); expect(loc('body')).to_have_value('button send')
    page.evaluate('window.sendDelay = 0'); loc('send').click()
    expect(page.locator('.em-message p').last).to_have_text('button send')
    expect(loc('body')).to_be_focused()
    page.keyboard.type('mobile draft'); expect(loc('body')).to_have_value('mobile draft')
    # Image-only, with a caption, retry and file removal; next draft remains focused.
    loc('body').fill('')
    file = {'name':'photo.png','mimeType':'image/png','buffer':photo}
    loc('image-input').set_input_files(file)
    expect(loc('attachment-preview')).to_be_visible()
    loc('remove-image').click(); expect(loc('attachment-preview')).to_be_hidden()
    loc('image-input').set_input_files(file); fail_send[0] = True
    page.keyboard.press('Enter'); expect(loc('send')).to_have_text('تلاش مجدد')
    expect(loc('body')).to_be_focused(); page.keyboard.type('caption for next image')
    loc('send').click(); expect(loc('send')).to_have_text('ارسال')
    expect(page.locator('.em-message img').last).to_be_visible()
    assert image_uploads[-1]['client_id'] == image_uploads[-2]['client_id']
    expect(loc('body')).to_have_value('caption for next image')
    loc('image-input').set_input_files(file); page.keyboard.press('Enter')
    expect(page.locator('.em-message p').last).to_have_text('caption for next image')
    expect(page.locator('.em-message img')).to_have_count(2)
    page.wait_for_function("Array.from(document.querySelectorAll('.em-message img')).every(img => img.complete && img.naturalWidth === 1)")
    rows.append(dict(id=len(rows)+1,body='',mine=False,read_at=None,created_at='2026-11-28T07:05:00Z',image={'url':'/messenger/image/incoming','width':1,'height':1}))
    page.evaluate("window.dispatchEvent(new Event('online'))")
    expect(page.locator('.em-message img')).to_have_count(3)
    page.wait_for_function("document.querySelector('.em-message:last-child img')?.naturalWidth === 1")
    expect(loc('body')).to_be_focused()
    # Polling must not pull focus away from the history or outside the messenger.
    loc('messages').focus(); page.evaluate("window.dispatchEvent(new Event('online'))")
    page.wait_for_timeout(400); expect(loc('messages')).to_be_focused()
    loc('close').click(); expect(loc('panel')).to_be_hidden(); expect(loc('launch')).to_be_focused(); assert not errors,errors
    browser.close()
print('Messenger browser smoke test passed (mock API).')
