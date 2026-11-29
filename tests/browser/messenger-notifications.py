"""Messenger notification integration: real Blade widget and app shell, mocked API.
Run: python tests/browser/messenger-notifications.py (Playwright + Chromium).
"""
import os
import re
from pathlib import Path
from urllib.parse import urlparse, parse_qs
from playwright.sync_api import sync_playwright, expect

ROOT = Path(__file__).resolve().parents[2]
layout = (ROOT / 'resources/views/layouts/app.blade.php').read_text()
widget = (ROOT / 'resources/views/messenger/widget.blade.php').read_text()
widget = re.sub(r'@verbatim|@endverbatim|\{\{--.*?--\}\}', '', widget, flags=re.S)
widget = widget.replace("{{ auth('web')->id() }}", '1')
for name, url in {'sync':'/messenger/sync','people':'/messenger/people','send':'/messenger/0/send','read':'/messenger/0/read','groups.create':'/messenger/groups','edit':'/messenger/messages/0/edit','delete':'/messenger/messages/0/delete','forward':'/messenger/messages/0/forward','pin':'/messenger/messages/0/pin','conversation.delete':'/messenger/0/delete-chat'}.items():
    widget = re.sub(r"\{\{ route\('messenger\." + name + r"'.*?\) \}\}", url, widget)
widget = re.sub(r"\{\{ route\('profile.edit'.*?\) \}\}", '/profile', widget)
bell = re.search(r'<button class="app-icon-btn app-notification-btn".*?</button>',layout,re.S).group()
panel = re.search(r'<section id="notifPanel".*?</section>',layout,re.S).group()
panel = re.sub(r'@if\([^\n]+\)|@endif|@csrf','',panel)
panel = panel.replace("{{ route('notifications.read-all', [], false) }}",'/notifications/read-all').replace("{{ route('notifications.index', [], false) }}",'/notifications')
styles = '\n'.join((ROOT / 'public' / x).read_text() for x in ['lib/bootstrap.rtl.min.css','css/admin-theme.css','css/admin.css','css/app-shell.css'])
# Reproduce the deployment where the browser still has the pre-notification messenger CSS.
messenger_css = (ROOT / 'public/css/messenger.css').read_text()
if not os.environ.get('MESSENGER_CURRENT_CSS'):
    messenger_css = messenger_css.split('/* Live chat notifications reuse the ERP notification palette.', 1)[0]
styles += '\n' + messenger_css + '\n' + (ROOT / 'public/css/app-theme.css').read_text()
# Chromium in restricted runners can block all HTTP navigation. Exercise the real shell
# with the fixture's synthetic origin in place of about:blank's opaque origin.
shell = (ROOT / 'public/js/app-shell.js').read_text().replace('window.location.href', 'document.baseURI').replace('window.location.origin', 'new URL(document.baseURI).origin')
html = f'''<!doctype html><html dir="rtl" lang="fa"><head><meta charset="utf-8"><base href="http://inventory.test/users"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="csrf-token" content="mock"><style>{styles}\n.d-none{{display:none!important}}</style></head><body data-notifications-count-url="/notifications/unread-count" data-notifications-latest-url="/notifications/latest"><div class="app-layout"><header style="height:64px">{bell}</header></div><div id="notificationBackdrop" class="notification-backdrop" hidden></div>{panel}<script>{shell}</script>{widget}</body></html>'''
private = dict(id=2,name='Alice',can_send=True,avatar='data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%221200%22 height=%221600%22%3E%3Crect width=%221200%22 height=%221600%22 fill=%22red%22/%3E%3C/svg%3E')
group = dict(id=-7,group_id=7,name='Warehouse',can_send=True,admin=True)
peers = {2:private,-7:group}
rows = {2:[], -7:[]}
reads = []
errors = []

def append(peer,id,text,mine=False,sender='Alice'):
    rows[peer].append(dict(id=id,body=text,mine=mine,read_at=None,created_at='2026-11-28T07:00:00Z',sender=dict(id=2,name=sender),group=peer<0,revision=0))

def summary():
    notices = []
    for id, messages in rows.items():
        unread = [m for m in messages if not m['mine'] and not m['read_at']]
        if unread:
            notices.append(dict(peer=peers[id],count=len(unread),latest_id=unread[-1]['id'],previews=[dict(sender=m['sender']['name'],text=m['body'][:50]) for m in unread] if len(unread)<=2 else []))
    return sorted(notices,key=lambda n:n['latest_id'],reverse=True)

def handler(raw_url, options):
    url = urlparse(raw_url); q = parse_qs(url.query); path = url.path
    def ok(data): return {'status':200,'data':data}
    if path == '/notifications/unread-count': return ok({'count':2})
    if path == '/notifications/latest': return ok(dict(count=2,items=[dict(id=99,type='warehouse',category='انبار',title='اعلان آزمایشی انبار',message='یک اعلان عادی',created_at='2026-11-28T07:00:00Z',created_at_human='اکنون',open_url='/notifications/99/open',read_url='/notifications/99/read',url='/users',read_at=None)],page=1,last_page=1))
    if path == '/messenger/sync':
        notices = summary(); result = dict(count=sum(x['count'] for x in notices),notifications=notices)
        if 'list' in q:
            result['conversations'] = [dict(p,unread=sum(not m['mine'] and not m['read_at'] for m in rows[id]),last_message=rows[id][-1]['body']) for id,p in peers.items() if rows[id]]
        if 'peer' in q:
            id = int(q['peer'][0]); after = int(q.get('after',['0'])[0]); matching=[m for m in rows[id] if m['id']>after]
            result.update(peer=dict(peers[id],unread=sum(not m['mine'] and not m['read_at'] for m in rows[id])),messages=matching,has_more=False,receipts={},updates=[])
        return ok(result)
    if path.endswith('/read') and path.startswith('/messenger/'):
        id = int(path.split('/')[2]); ids=__import__('json').loads(options['body'])['ids']; reads.extend(ids)
        for m in rows[id]:
            if m['id'] in ids and not m['mine']: m['read_at']='2026-11-28T07:01:00Z'
        return ok(dict(count=sum(x['count'] for x in summary()),peer_unread=sum(not m['mine'] and not m['read_at'] for m in rows[id])))
    if path.startswith('/js/messenger'): errors.append('Legacy JS requested')
    return {'status':404,'data':{}}

with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH','/usr/bin/chromium'),args=['--no-sandbox'])
    page=browser.new_page(viewport={'width':1366,'height':768})
    page.on('pageerror',lambda e:errors.append(str(e)))
    page.expose_function('mockFetch',handler)
    page.evaluate("(() => { window.fetch = async (url, options={}) => { const response = await window.mockFetch(String(url),{body: options.body}); return new Response(JSON.stringify(response.data),{status:response.status,headers:{'Content-Type':'application/json'}}); }; })()")
    page.set_content(html); original_url = page.url; expect(page.locator('#erp-messenger')).to_have_attribute('data-em-version','23')
    expect(page.locator('#notifBadge')).to_have_text('۲')
    def refresh(): page.evaluate("window.dispatchEvent(new Event('online'))")
    def toast(peer): return page.locator(f'.em-toast [data-notice-peer="{peer}"]')
    def card(peer): return page.locator(f'[data-messenger-notifications] [data-notice-peer="{peer}"]')
    append(2,1,'my own message',True); refresh(); page.wait_for_timeout(300); expect(page.locator('.em-toast')).to_have_count(0)
    append(2,2,'Incoming <img src=x onerror=alert(1)>'); refresh(); expect(toast(2)).to_contain_text('Incoming <img'); expect(toast(2).locator('img')).to_have_count(0)
    expect(toast(2)).to_have_class(re.compile(r'\bnotif-card\b'))
    expect(page.locator('#notifBadge')).to_have_text('۳'); assert not reads
    append(2,3,'second incoming'); refresh(); expect(toast(2).locator('.em-notice-preview')).to_have_count(2)
    append(2,4,'third incoming'); refresh(); expect(toast(2)).to_contain_text('۳ پیام جدید از Alice'); expect(toast(2).locator('.em-notice-preview')).to_have_count(1)
    append(-7,5,'group incoming',sender='Carol'); refresh(); expect(toast(-7)).to_contain_text('Carol: group incoming'); expect(page.locator('#notifBadge')).to_have_text('۶')
    # Dismiss a toast, then poll again: same unread ID must not replay the notification.
    page.locator('.em-toast').filter(has_text='Warehouse').locator('.em-toast-dismiss').click(); refresh(); page.wait_for_timeout(300); expect(toast(-7)).to_have_count(0)
    # The existing notification drawer is not history, and read-all isn't necessary to open a chat.
    page.locator('#notifBell').click(); expect(card(2)).to_contain_text('۳ پیام جدید از Alice'); expect(card(-7)).to_contain_text('group incoming'); assert not reads
    expect(card(2)).to_have_class(re.compile(r'\bnotif-card\b'))
    expect(card(2).locator('img')).to_have_count(0)
    normal = page.locator('#notifList .notif-card').first
    expect(normal).to_contain_text('اعلان آزمایشی انبار')
    expect(page.locator('#notifUnreadText')).to_contain_text('۴ پیام خوانده‌نشده')
    for key in ('display','borderRadius','padding','textAlign'):
        assert card(2).evaluate('(e,key) => getComputedStyle(e)[key]',key) == normal.evaluate('(e,key) => getComputedStyle(e)[key]',key),key
    for theme in ('light', 'dark'):
        page.evaluate('(theme) => document.documentElement.dataset.appTheme = theme', theme)
        for width, height in ((1366,768),(390,844),(320,568)):
            page.set_viewport_size({'width':width,'height':height})
            page.wait_for_timeout(250)
            for entry in (card(2),card(-7)):
                b=entry.bounding_box()
                assert b['height'] < 155 and b['width'] < 460, (theme,width,b)
                assert entry.evaluate('e => e.scrollWidth <= e.clientWidth + 1'), (theme,width,'card overflow')
                assert entry.evaluate('e => getComputedStyle(e).display') == 'block'
                assert entry.evaluate('e => getComputedStyle(e).backgroundImage') != 'none'
                assert entry.locator('.em-notice-preview').first.evaluate('e => getComputedStyle(e).whiteSpace') == 'nowrap'
            assert page.locator('#notifPanel').evaluate('e => e.scrollWidth <= e.clientWidth + 1')
    page.set_viewport_size({'width':1366,'height':768})
    page.evaluate("document.documentElement.dataset.appTheme = 'light'")
    if os.environ.get('MESSENGER_SCREENSHOT'):
        page.wait_for_timeout(250)
        page.locator('#notifPanel').screenshot(path=os.environ['MESSENGER_SCREENSHOT'])
    card(2).click(); expect(page.locator('#notifPanel')).to_have_attribute('aria-hidden','true'); expect(page.locator('[data-em="title"]')).to_have_text('Alice'); expect(page.locator('[data-em="chat-view"]')).to_be_visible(); expect(page.locator('[data-em="count"]')).not_to_contain_text('پیام خوانده‌نشده'); expect(page.locator('#notifBadge')).to_have_text('۳')
    assert page.url == original_url; assert set(reads)=={2,3,4}
    # New group toast opens the group in-place even while a private chat is open.
    append(-7,6,'second group message',sender='Bob'); refresh(); expect(toast(-7)).to_contain_text('Bob: second group message'); toast(-7).click(); expect(page.locator('[data-em="title"]')).to_have_text('Warehouse'); expect(page.locator('[data-em="chat-view"]')).to_be_visible(); expect(page.locator('#notifBadge')).to_have_text('۲'); assert page.url == original_url
    assert not errors,errors
    browser.close()
print('Messenger notifications browser test passed (mock API).')
