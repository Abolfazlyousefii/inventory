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
runtime_match = re.search(r'@verbatim\s*<script id="erp-messenger-runtime">(.*?)</script>\s*@endverbatim', widget, re.S)
assert runtime_match, 'Missing bundled messenger runtime'
runtime = runtime_match.group(1)
widget = widget[:runtime_match.start()] + widget[runtime_match.end():]
widget = re.sub(r'\{\{--.*?--\}\}', '', widget, flags=re.S)
layout = (ROOT / 'resources/views/layouts/app.blade.php').read_text()
assert 'js/messenger.js' not in layout and 'js/messenger-v19.js' not in layout, 'Legacy external script still included'
for name, path in {'sync':'/messenger/sync','people':'/messenger/people','send':'/messenger/0/send','read':'/messenger/0/read','groups.create':'/messenger/groups','profile':'/messenger/profile','edit':'/messenger/messages/0/edit','delete':'/messenger/messages/0/delete','forward':'/messenger/messages/0/forward','pin':'/messenger/messages/0/pin','conversation.delete':'/messenger/0/delete-chat'}.items():
    widget = re.sub(r'\{\{ route\(\'messenger\.' + name + r"'.*?\) \}\}", path, widget)
widget = re.sub(r"\{\{ route\('profile.edit'.*?\) \}\}", '/profile', widget)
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
hidden_ids = set()
group = {'id':-7,'group_id':7,'name':'Warehouse','position':'Group','admin':True,'can_send':True,'allow_forward':True,'members_can_pin':False,'can_pin':True}
group_members = []
group_rows = []
pins = {}
forward_jobs = {}
profile = {'id':1,'name':'Official User','official_name':'Official User','avatar':None}


def unread(): return sum(not m['mine'] and not m['read_at'] for m in rows if m['id'] not in hidden_ids and not m.get('deleted'))

def deadline(source):
    active = [m for m in source if m['id'] not in hidden_ids and not m.get('deleted')]
    return min((m.get('delete_until','2099-01-01T00:00:00Z') for m in active),default=None)

def conversation_list():
    active = [m for m in rows if m['id'] not in hidden_ids and not m.get('deleted')]
    return ([dict(peer,last_message=active[-1]['body'],last_at=active[-1]['created_at'],unread=unread())] if active else []) + ([dict(group,last_message='گروه جدید',unread=0,hidden_chat=bool(group_rows) and deadline(group_rows) is None)] if group_members else [])

def handle(raw_url, options):
    url = urlparse(raw_url); query = parse_qs(url.query); path = url.path
    def response(data, status=200): return {'data':data, 'status':status}
    if path == '/messenger/sync':
        if fail_sync[0]: return response({},503)
        result = {'count':unread()}
        if 'list' in query: result['conversations'] = conversation_list()
        if 'peer' in query:
            is_group = query['peer'][0] == '-7'; source = [m for m in (group_rows if is_group else rows) if m['id'] not in hidden_ids]
            after = int(query.get('after',['0'])[0]); before = int(query.get('before',['100000'])[0]); matching = [m for m in source if after<m['id']<before and not m.get('deleted')]; result.update(peer=dict(group if is_group else peer,chat_delete_until=deadline(source)),messages=matching[:50] if 'after' in query else matching[-50:],has_more=len(matching)>50,receipts={})
            pin = next((m for m in source if m['id'] == pins.get(-7 if is_group else 2) and not m.get('deleted')),None)
            result['pinned'] = dict(id=pin['id'],body=pin['body'],image=bool(pin.get('image'))) if pin else None
            known_reads = {int(x.split(':')[0]):bool(int(x.split(':')[2])) for x in query.get('known',[''])[0].split(',') if x}
            known = {int(x.split(':')[0]):int(x.split(':')[1]) for x in query.get('known',[''])[0].split(',') if x}
            result['hidden_ids'] = sorted(set(known) & hidden_ids)
            result['updates'] = [m for m in source if m['id'] in known and (m.get('revision',0)>known[m['id']] or bool(m['read_at']) != known_reads[m['id']])]
            if is_group: result['sender_updates'] = {str(m['sender']['id']):m['sender'] for m in source if m['id'] in known and m.get('sender')}
            if not is_group: result['receipts'] = {str(m['id']):m['read_at'] for m in source if m['mine'] and m['read_at']}
        return response(result)
    if path.endswith('/delete-chat'):
        source = group_rows if path == '/messenger/-7/delete-chat' else rows
        until = deadline(source)
        if until and until < '2026-11-29': return response({},403)
        hidden_ids.update(m['id'] for m in source if not m.get('deleted'))
        return response({'count':unread(),'conversations':conversation_list()})
    if path == '/messenger/groups':
        data = json.loads(options['body']); group['name'] = data['name']; group_members.extend([dict(profile,self=True,admin=True,active=True)] + [dict(person,self=False,admin=False,active=True) for person in directory if person['id'] in data['members']]); return response({'group':group},201)
    if path == '/messenger/groups/7':
        if options.get('body'):
            data = json.loads(options['body']); action = data['action']; uid = data.get('user_id')
            if action == 'settings': group.update(allow_forward=data['allow_forward'],members_can_pin=data['members_can_pin'])
            elif action == 'rename': group['name'] = data['name']
            elif action == 'add': group_members.append(dict(next(p for p in directory if p['id']==uid),admin=False,self=False,active=True))
            elif action == 'remove': group_members[:] = [m for m in group_members if m['id']!=uid]
            else: next(m for m in group_members if m['id']==uid)['admin'] = action=='promote'
            return response({'ok':True})
        return response({'group':group,'members':group_members})
    if path == '/messenger/-7/send':
        data = json.loads(options['body']); message = dict(id=1000+len(group_rows),body=data['body'],mine=True,group=True,read_at=None,revision=0,created_at='2026-11-28T07:06:00Z'); group_rows.append(message); return response({'message':message},201)
    if path == '/messenger/profile':
        assert not options.get('body'), 'Messenger profile must be read-only in the widget'
        return response({'profile':profile})
    if path.startswith('/messenger/messages/'):
        _,_,_,raw_id,action = path.split('/'); message = next(m for m in rows+group_rows if m['id']==int(raw_id)); data = json.loads(options['body']);
        if action == 'pin':
            conversation = -7 if message.get('group') else 2
            if data['pinned']: pins[conversation] = message['id']
            elif pins.get(conversation) == message['id']: pins.pop(conversation,None)
            pinned = next((m for m in rows+group_rows if m['id']==pins.get(conversation)),None)
            return response({'pinned':dict(id=pinned['id'],body=pinned['body'],image=bool(pinned.get('image'))) if pinned else None})
        if action == 'forward':
            if (message.get('group') or data['peer']==-7) and not group['allow_forward']: return response({},403)
            if data['client_id'] in forward_jobs: return response({'message':forward_jobs[data['client_id']]})
            destination = group_rows if data['peer']==-7 else rows
            copy = dict(id=max([m['id'] for m in rows+group_rows]+[1000])+1,body=message['body'],mine=True,group=data['peer']==-7,forwarded=True,forwarded_from_name=message.get('forwarded_from_name') if message.get('forwarded') else (profile['name'] if message['mine'] else message.get('sender',peer)['name']),revision=0,read_at=None,created_at='2026-11-28T07:08:00Z')
            destination.append(copy); forward_jobs[data['client_id']]=copy
            return response({'message':copy},201)
        if action == 'delete' and data.get('scope') == 'me':
            hidden_ids.add(message['id']); return response({'hidden_id':message['id'],'count':unread()})
        message['revision'] = message.get('revision',0)+1
        if action == 'edit': message['body'] = data['body']; message['edited'] = True
        else: message.update(body='',deleted=True,image=None)
        return response({'message':message,'count':unread()})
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
        if data.get('reply_to_id'):
            original = next(m for m in rows if m['id']==int(data['reply_to_id'])); reply = next(m for m in rows if m.get('client_id')==data['client_id']); reply['reply'] = {'id':original['id'],'available':True,'name':peer['name'],'body':original['body'],'image':bool(original.get('image'))}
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
    page.route('http://localhost:8000/messenger/profile/*/image*',lambda route:route.fulfill(body=photo,content_type='image/png'))
    page.expose_function('mockMessengerFetch',handle)
    page.evaluate("""(() => { window.fetch = async (url, options) => { let body = options.body; if (body instanceof FormData) { const form = Object.fromEntries(body); if(form.image) form.image = {name:form.image.name,bytes:Array.from(new Uint8Array(await form.image.arrayBuffer()))}; body = form; } const result = await window.mockMessengerFetch(url, {headers:options.headers,body}); if (url.endsWith('/send') && window.sendDelay) await new Promise(resolve => setTimeout(resolve,window.sendDelay)); return new Response(JSON.stringify(result.data), {status:result.status,headers:{'Content-Type':'application/json'}}); }; })()""")
    page.evaluate("""(() => { window.messageAnimations = []; document.addEventListener('animationstart', e => { if (e.target.matches('.em-message')) window.messageAnimations.push(Number(e.target.dataset.messageId)); }); })()""")
    # Simulate a broken/stale static asset path: the messenger must never request it.
    legacy_requests = []
    page.route('**/js/messenger*.js*', lambda route: (legacy_requests.append(route.request.url), route.abort()))
    page.set_content(html.replace('</body>', '<script id="erp-messenger-runtime">'+runtime+'</script></body>'))
    page.evaluate("document.addEventListener('animationstart', e => { if (e.target.matches('.em-message')) window.messageAnimations.push(Number(e.target.dataset.messageId)); })")
    expect(page.locator('#erp-messenger')).to_have_attribute('data-em-version','23')
    assert not legacy_requests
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
    sent = page.locator('[data-message-id="2"] .em-receipt')
    expect(sent).to_have_attribute('aria-label','ارسال شد')
    expect(sent.locator('path')).to_have_count(1)
    rows[1]['read_at'] = '2026-11-28T07:02:05Z'
    page.evaluate("window.dispatchEvent(new Event('online'))")
    expect(sent).to_have_attribute('aria-label','خوانده شد')
    expect(sent.locator('path')).to_have_count(2)
    assert sent.evaluate('(e) => getComputedStyle(e).color') == 'rgb(114, 223, 178)'
    expect(page.locator('[data-message-id="1"] .em-receipt')).to_be_hidden()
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
    loc('back').click(); loc('new').click(); expect(page.locator('.em-row')).to_have_count(50)
    page.locator('.em-more').click(); expect(page.locator('.em-row')).to_have_count(55)
    expect(page.locator('.em-row').last).to_contain_text('کارمند 56')
    loc('search').fill('کارمند 56'); expect(page.locator('.em-row')).to_have_count(1); expect(page.locator('.em-row')).to_contain_text('کارمند 56')
    loc('search').fill(''); expect(page.locator('.em-row')).to_have_count(50)
    loc('back').click(); expect(page.locator('.em-row')).to_have_count(1)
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
    # New actions, groups and profile flows; reset mobile keyboard simulation.
    page.evaluate("delete window.visualViewport.height"); page.set_viewport_size({'width':1366,'height':768}); page.evaluate("window.dispatchEvent(new Event('resize'))")
    loc('launch').click(); page.locator('.em-row').first.click(); expect(loc('body')).to_be_focused()
    own = page.locator('.em-message.is-mine').last
    own.scroll_into_view_if_needed(); page.wait_for_timeout(400)
    bubble=own.bounding_box(); area=loc('messages').bounding_box()
    x=area['x']+area['width']-20 if bubble['x']+bubble['width'] < area['x']+area['width']-24 else area['x']+20
    assert not (bubble['x'] <= x <= bubble['x']+bubble['width'])
    page.mouse.click(x,bubble['y']+bubble['height']/2)
    popup=page.locator('.em-message-menu'); expect(popup).to_be_visible(); expect(loc('sheet')).to_be_hidden(); expect(own).to_be_visible()
    # Repeated background, bubble and trigger clicks dismiss instead of reopening.
    page.mouse.click(x,bubble['y']+bubble['height']/2); expect(popup).to_have_count(0)
    page.mouse.click(x,bubble['y']+bubble['height']/2); expect(popup).to_be_visible()
    own.locator('p').click(); expect(popup).to_have_count(0)
    own.locator('p').click(); expect(popup).to_be_visible()
    page.mouse.click(x,bubble['y']+bubble['height']/2); expect(popup).to_have_count(0)
    own.locator('.em-message-action').click(); expect(popup).to_be_visible()
    own.locator('.em-message-action').click(); expect(popup).to_have_count(0)
    own.locator('.em-message-action').click(button='right'); expect(popup).to_be_visible()
    own.locator('.em-message-action').click(button='right'); expect(popup).to_have_count(0)
    own.locator('.em-message-action').click(); expect(popup).to_be_visible()
    page.keyboard.press('Escape'); expect(popup).to_be_hidden(); expect(loc('panel')).to_be_visible()
    own.locator('.em-message-action').click(button='right'); expect(popup).to_be_visible()
    page.get_by_role('button',name='ویرایش متن پیام').click()
    popup.locator('textarea').fill('edited in browser'); page.get_by_role('button',name='ذخیره تغییرات').click()
    expect(own.locator('p')).to_have_text('edited in browser'); expect(own.locator('small')).to_contain_text('ویرایش‌شده'); expect(loc('body')).to_be_focused()
    own_id = own.get_attribute('data-message-id'); own = page.locator(f'[data-message-id="{own_id}"]')
    own.locator('.em-message-action').click(); expect(popup).to_be_visible(); page.get_by_role('button',name='حذف برای همه').click(); page.get_by_role('button',name='تأیید حذف پیام').click(); expect(own).to_have_count(0); expect(popup).to_be_hidden(); expect(loc('body')).to_be_focused()
    # Reply preserves the composer focus and renders a quoted reference.
    original = page.locator('.em-message:not(.is-mine)').first
    original.locator('.em-message-action').click(); popup.get_by_role('button',name='پاسخ به پیام').click(); expect(loc('reply-draft')).to_be_visible(); expect(loc('body')).to_be_focused()
    loc('body').fill('quoted reply'); page.keyboard.press('Enter'); expect(page.locator('.em-message:has(p:text-is("quoted reply")) .em-quote')).to_be_visible(); expect(loc('reply-draft')).to_be_hidden()
    original.locator('.em-message-action').click(); popup.get_by_role('button',name='پاسخ به پیام').click(); loc('cancel-reply').click(); expect(loc('reply-draft')).to_be_hidden()
    # Images open in the same tab from both thumbnail and contextual menu.
    picture = page.locator('.em-message.is-mine:has(.em-chat-image)').last
    picture_id = int(picture.get_attribute('data-message-id')); picture = page.locator(f'[data-message-id="{picture_id}"]')
    picture.locator('.em-image-link').click(); viewer = page.locator('.em-image-viewer'); expect(viewer).to_be_visible(); expect(viewer.locator('img')).to_be_visible(); assert len(page.context.pages)==1
    page.keyboard.press('Escape'); expect(viewer).to_be_hidden(); expect(loc('panel')).to_be_visible()
    picture.locator('.em-message-action').click(); expect(popup.locator('.em-menu-choice')).to_have_count(7)
    popup.get_by_role('button',name='نمایش تصویر').click(); expect(viewer).to_be_visible(); assert len(page.context.pages)==1
    viewer.get_by_role('button',name='بستن تصویر').click(); expect(viewer).to_be_hidden()
    picture.locator('.em-message-action').click(); popup.get_by_role('button',name='حذف برای من',exact=True).click(); popup.get_by_role('button',name='تأیید حذف پیام').click(); expect(picture).to_have_count(0); assert picture_id in hidden_ids
    page.evaluate("window.dispatchEvent(new Event('online'))"); page.wait_for_timeout(250); expect(picture).to_have_count(0)
    # An independently hidden message must disappear on the next sync.
    other = page.locator('.em-message:not(.is-mine)').first; other_id = int(other.get_attribute('data-message-id')); other = page.locator(f'[data-message-id="{other_id}"]'); hidden_ids.add(other_id)
    page.evaluate("window.dispatchEvent(new Event('online'))"); expect(other).to_have_count(0); expect(page.locator('.em-message:has(p:text-is("quoted reply")) .em-quote')).to_contain_text('پیام در دسترس نیست')
    # Received messages expose only non-mutating actions; popup remains inside mobile panel.
    page.set_viewport_size({'width':320,'height':568})
    incoming=page.locator('.em-message:not(.is-mine)').last
    incoming.locator('.em-message-action').click(); expect(popup).to_be_visible()
    expect(popup.get_by_role('button',name='ویرایش متن پیام')).to_have_count(0)
    expect(popup.get_by_role('button',name='حذف برای همه')).to_have_count(0)
    expect(popup.get_by_role('button',name='حذف برای من',exact=True)).to_be_visible()
    page.wait_for_timeout(220); pop=popup.bounding_box(); frame=loc('panel').bounding_box()
    assert pop['x'] >= frame['x'] and pop['x']+pop['width'] <= frame['x']+frame['width']+1 and pop['y'] >= frame['y'] and pop['y']+pop['height'] <= frame['y']+frame['height']+1
    loc('body').click(); expect(popup).to_be_hidden(); expect(loc('body')).to_be_focused()
    page.set_viewport_size({'width':1366,'height':768})
    # Simulate another client updating a received message; existing DOM stays mounted.
    remote = rows[-1]; remote.update(body='remote edit',image=None,revision=1,edited=True)
    page.evaluate("window.dispatchEvent(new Event('online'))"); expect(page.locator(f'[data-message-id="{remote["id"]}"] p')).to_have_text('remote edit')
    remote.update(body='',revision=2,deleted=True); page.evaluate("window.dispatchEvent(new Event('online'))"); expect(page.locator(f'[data-message-id="{remote["id"]}"]')).to_have_count(0)
    loc('back').click(); expect(loc('profile-link')).to_have_attribute('href','/profile'); expect(loc('profile-link')).to_be_visible()
    expect(loc('my-profile')).to_have_count(0); expect(loc('tab-people')).to_have_count(0)
    expect(loc('new')).to_have_text('گفتگوی جدید')
    loc('create-group').click(); loc('sheet-content').locator('input[type=text]').fill('Warehouse Team'); page.locator('.em-picker-row').first.click(); page.get_by_role('button',name='ساخت گروه',exact=True).click(); expect(loc('title')).to_have_text('Warehouse Team'); expect(loc('group-info')).to_be_visible(); expect(loc('body')).to_be_focused()
    page.keyboard.type('group chat'); page.keyboard.press('Enter'); expect(page.locator('.em-receipt:visible')).to_have_attribute('aria-label','ارسال شد'); expect(page.locator('.em-message p')).to_have_text('group chat')
    peer['avatar'] = '/messenger/profile/2/image?v=photo'
    group_rows.append(dict(id=1001,body='group reply',mine=False,group=True,read_at='2026-11-28T07:06:00Z',revision=0,created_at='2026-11-28T07:06:00Z',sender=peer)); page.evaluate("window.dispatchEvent(new Event('online'))"); expect(page.locator('.em-message p').last).to_have_text('group reply'); expect(page.locator('.em-message .em-sender').last).to_have_text(peer['name'])
    group_message = page.locator('[data-message-id="1001"]')
    expect(group_message.locator('.em-sender-avatar img')).to_be_visible()
    expect(group_message.locator('.em-sender-avatar img')).to_have_attribute('src',peer['avatar'])
    page.wait_for_function("document.querySelector('[data-message-id=\"1001\"] .em-sender-avatar img')?.naturalWidth === 1")
    peer['avatar'] = '/messenger/profile/2/image?v=changed'
    page.evaluate("window.dispatchEvent(new Event('online'))")
    expect(group_message.locator('.em-sender-avatar img')).to_have_attribute('src',peer['avatar'])

    page.wait_for_timeout(400)
    bubble = group_message.bounding_box(); photo_box = group_message.locator('.em-sender-avatar').bounding_box()
    assert abs(photo_box['y']+photo_box['height']-bubble['y']-bubble['height']) <= 3, (bubble,photo_box)
    assert photo_box['x'] >= bubble['x']+bubble['width']-1, (bubble,photo_box)
    group_rows.append(dict(id=1002,body='no photo',mine=False,group=True,read_at=None,revision=0,created_at='2026-11-28T07:07:00Z',sender=directory[1]))
    page.evaluate("window.dispatchEvent(new Event('online'))")
    fallback = page.locator('[data-message-id="1002"] .em-sender-avatar')
    expect(fallback).to_be_visible(); expect(fallback).to_have_text(directory[1]['name'][0]); expect(fallback.locator('img')).to_have_count(0)
    loc('group-info').click(); expect(page.locator('.em-member-row')).to_have_count(2); page.get_by_role('button',name='مدیر شود').click(); expect(page.locator('.em-member-row').last).to_contain_text('مدیر گروه'); page.locator('.em-picker-row').first.click(); expect(page.locator('.em-member-row')).to_have_count(3)
    page.locator('.em-member-row').last.get_by_role('button',name='حذف عضو').click(); page.get_by_role('button',name='تأیید حذف').click(); expect(page.locator('.em-member-row')).to_have_count(2)
    page.set_viewport_size({'width':390,'height':844}); expect(loc('sheet-close')).to_be_visible(); page.keyboard.press('Escape'); expect(loc('sheet')).to_be_hidden(); expect(loc('body')).to_be_focused()
    # Pin/unpin from the compact message menu and the conversation banner.
    group_message.locator('.em-message-action').click(); page.get_by_role('button',name='سنجاق کردن پیام',exact=True).click(); expect(loc('pinned-bar')).to_be_visible(); expect(loc('pinned-text')).to_have_text('group reply')
    loc('pinned-jump').click(); expect(group_message).to_have_class(re.compile('em-pin-highlight')); loc('pinned-remove').click(); expect(loc('pinned-bar')).to_be_hidden()
    group_message.locator('.em-message-action').click(); page.get_by_role('button',name='ارسال مجدد پیام',exact=True).click(); page.get_by_role('searchbox',name='مقصد ارسال مجدد').fill(peer['name']); page.locator('.em-forward-list .em-picker-row').filter(has_text=peer['name']).click(); page.locator('.em-message-menu').get_by_role('button',name='ارسال',exact=True).click(); expect(page.locator('.em-message-menu')).to_have_count(0); assert rows[-1]['forwarded']
    # Group admin settings disable forwarding, without disabling regular messages.
    loc('group-info').click(); expect(page.get_by_text('ممنوعیت ارسال مجدد',exact=True)).to_be_visible(); page.locator('.em-rule-toggle').first.check(); page.locator('.em-rule-toggle').last.check(); page.get_by_role('button',name='ذخیره مجوزهای گروه').click(); expect(page.locator('.em-rule-toggle').first).to_be_checked(); assert group['allow_forward'] is False and group['members_can_pin'] is True
    loc('sheet-close').click(); group_message.locator('.em-message-action').click(); expect(page.get_by_role('button',name='ارسال مجدد پیام',exact=True)).to_have_count(0); page.keyboard.press('Escape')
    loc('group-info').click(); page.locator('.em-rule-toggle').first.uncheck(); page.get_by_role('button',name='ذخیره مجوزهای گروه').click(); expect(page.locator('.em-rule-toggle').first).not_to_be_checked(); loc('sheet-close').click()
    loc('back').click(); page.locator('.em-row').filter(has_text=peer['name']).first.click(); expect(page.locator('.em-forward-label:visible')).to_have_text('ارسال‌شده از '+peer['name'])
    copied = page.locator(f'[data-message-id="{rows[-1]["id"]}"]'); copied.locator('.em-message-action').click(); page.get_by_role('button',name='ارسال مجدد پیام',exact=True).click(); page.get_by_role('searchbox',name='مقصد ارسال مجدد').fill(group['name']); page.locator('.em-forward-list .em-picker-row').filter(has_text=group['name']).click(); page.locator('.em-message-menu').get_by_role('button',name='ارسال',exact=True).click(); expect(page.locator('.em-message-menu')).to_have_count(0); assert group_rows[-1]['forwarded'] and group_rows[-1]['forwarded_from_name'] == peer['name']
    # All group recipients have now read the sent message; polling must update the existing tick.
    loc('back').click(); page.locator('.em-row').filter(has_text=group['name']).first.click()
    group_sent = page.locator('[data-message-id="1000"] .em-receipt')
    expect(group_sent).to_have_attribute('data-state','sent')
    group_rows[0]['read_at'] = '2026-11-28T07:09:00Z'
    page.evaluate("window.dispatchEvent(new Event('online'))")
    expect(group_sent).to_have_attribute('data-state','read')
    expect(group_sent.locator('path')).to_have_count(2)
    assert group_sent.evaluate('(e) => getComputedStyle(e).color') == 'rgb(114, 223, 178)'
    group_rows[0]['read_at'] = None
    page.evaluate("window.dispatchEvent(new Event('online'))")
    expect(group_sent).to_have_attribute('data-state','sent')
    # Expired messages keep normal actions but cannot be deleted in either scope.
    group_rows.append(dict(id=9000,body='old group message',mine=True,group=True,revision=0,read_at=None,created_at='2026-10-01T07:00:00Z',delete_until='2026-10-08T07:00:00Z'))
    loc('back').click(); page.locator('.em-row').filter(has_text=group['name']).first.click(); old=page.locator('[data-message-id="9000"]'); expect(old).to_be_visible(); old.locator('.em-message-action').click(); expect(popup.get_by_role('button',name='حذف برای من',exact=True)).to_have_count(0); expect(popup.get_by_role('button',name='حذف برای همه',exact=True)).to_have_count(0); expect(popup.get_by_role('button',name='ویرایش متن پیام',exact=True)).to_have_count(0); expect(popup.get_by_role('button',name='پاسخ به پیام')).to_be_visible(); page.keyboard.press('Escape')
    expect(loc('delete-chat')).to_be_disabled()
    # Personal conversation removal, confirmation, and reappearance with new activity.
    loc('back').click(); page.locator('.em-row').filter(has_text=peer['name']).first.click()
    # Remove expiry from the synthetic private fixture to exercise the eligible branch.
    for m in rows: m['delete_until'] = '2099-01-01T00:00:00Z'
    page.evaluate("window.dispatchEvent(new Event('online'))"); expect(loc('delete-chat')).to_be_enabled()
    loc('delete-chat').click(); expect(loc('sheet-title')).to_have_text('حذف گفتگو برای من'); expect(loc('sheet')).to_have_class(re.compile('em-sheet-compact'))
    page.get_by_role('button',name='انصراف',exact=True).click(); expect(loc('chat-view')).to_be_visible()
    loc('delete-chat').click(); page.get_by_role('button',name='حذف گفتگو',exact=True).click(); expect(loc('list-view')).to_be_visible(); expect(page.locator('.em-row').filter(has_text=peer['name'])).to_have_count(0)
    rows.append(dict(id=99999,body='after clear',mine=False,read_at=None,created_at='2026-11-29T07:00:00Z'))
    page.evaluate("window.dispatchEvent(new Event('online'))"); expect(page.locator('.em-row').filter(has_text=peer['name'])).to_be_visible()
    page.locator('.em-row').filter(has_text=peer['name']).click(); expect(page.locator('.em-message p')).to_have_text('after clear')
    # A cleared group remains discoverable in the directory and returns on new activity.
    loc('back').click(); page.locator('.em-row').filter(has_text=group['name']).click()
    for m in group_rows: m['delete_until'] = '2099-01-01T00:00:00Z'
    page.evaluate("window.dispatchEvent(new Event('online'))"); expect(loc('delete-chat')).to_be_enabled()
    loc('delete-chat').click(); page.get_by_role('button',name='حذف گفتگو',exact=True).click(); expect(loc('list-view')).to_be_visible(); expect(page.locator('.em-row').filter(has_text=group['name'])).to_have_count(0)
    loc('new').click(); expect(page.locator('.em-row').filter(has_text=group['name'])).to_be_visible()
    page.locator('.em-row').filter(has_text=group['name']).click(); expect(loc('group-info')).to_be_visible(); expect(page.locator('.em-message')).to_have_count(0)
    loc('back').click(); group_rows.append(dict(id=100000,body='group after clear',mine=False,group=True,read_at=None,revision=0,created_at='2026-11-29T07:00:00Z',sender=peer))
    page.evaluate("window.dispatchEvent(new Event('online'))"); expect(page.locator('.em-row').filter(has_text=group['name'])).to_be_visible()
    assert not errors,errors
    browser.close()
print('Messenger browser smoke test passed (mock API).')
