"""Real widget with mock API. Run: python tests/browser/messenger-group-photos.py"""
import os, re, base64, json
from pathlib import Path
from urllib.parse import urlparse, parse_qs
from playwright.sync_api import sync_playwright, expect
root=Path(__file__).resolve().parents[2]
widget=(root/'resources/views/messenger/widget.blade.php').read_text().replace('@verbatim','').replace('@endverbatim','')
paths={'sync':'/messenger/sync','people':'/messenger/people','send':'/messenger/0/send','read':'/messenger/0/read','groups.create':'/messenger/groups','conversation.delete':'/messenger/0/delete-chat','edit':'/messenger/messages/0/edit','delete':'/messenger/messages/0/delete','forward':'/messenger/messages/0/forward','pin':'/messenger/messages/0/pin'}
for name,path in paths.items(): widget=re.sub(r"\{\{ route\('messenger\."+re.escape(name)+r"'.*?\) \}\}",path,widget)
widget=re.sub(r'\{\{.*?\}\}', '1', widget)
css='\n'.join((root/'public/css'/name).read_text() for name in ['admin-theme.css','app-theme.css','messenger.css'])
photo=base64.b64decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1ioAAAAASUVORK5CYII=')
a=dict(id=2,name='Alice',avatar='/messenger/profile/2/image'); b=dict(id=3,name='Bob',avatar=None)
group=dict(id=-7,group_id=7,name='Warehouse',admin=True,can_send=True,avatar=None,unread=0)
rows=[dict(id=i,body='Message '+str(i)+'\n\nMore text',mine=False,group=True,sender=a if i<=12 else b,created_at='2026-11-30T05:00:00Z',revision=0,read_at='2026-11-30T05:01:00Z') for i in range(1,19)]
uploads=[]
def api(raw,body):
    url=urlparse(raw); q=parse_qs(url.query)
    if url.path=='/messenger/sync':
        result=dict(count=0,conversations=[group])
        if 'peer' in q: result.update(peer=group,messages=[m for m in rows if m['id']>int(q.get('after',['0'])[0])],has_more=False,updates=[],sender_updates={},pinned=None)
        return result
    if url.path=='/messenger/groups/7': return dict(group=group,members=[])
    if url.path=='/messenger/groups/7/image':
        uploads.append(body); group['avatar']=None if body.get('remove_image') else '/messenger/groups/7/image?v=updated'; return dict(group=group)
    return dict(count=0,peer_unread=0)
with sync_playwright() as p:
    browser=p.chromium.launch(executable_path=os.environ.get('CHROMIUM_PATH','/usr/bin/chromium'),args=['--no-sandbox'])
    for viewport in [{'width':1366,'height':768},{'width':390,'height':844}]:
        group.update(admin=True,avatar=None); uploads.clear(); page=browser.new_page(viewport=viewport,reduced_motion='reduce'); errors=[]
        page.on('pageerror',lambda e:errors.append(str(e)))
        page.route('**/messenger/**/image*',lambda route:route.fulfill(body=photo,content_type='image/png'))
        page.expose_function('mockAPI',api)
        page.evaluate("""(() => { window.fetch=async(url,opts)=>{let body=opts.body;if(body instanceof FormData){body=Object.fromEntries(body);if(body.image)body.image={name:body.image.name,bytes:Array.from(new Uint8Array(await body.image.arrayBuffer()))};}else if(body)body=JSON.parse(body);return new Response(JSON.stringify(await mockAPI(url,body)),{headers:{'Content-Type':'application/json'}});}; })()""")
        page.set_content(f'<html dir="rtl"><head><base href="http://localhost:8000/"><meta name="viewport" content="width=device-width, initial-scale=1"><style>{css}</style></head><body>{widget}</body></html>')
        loc=lambda n:page.locator(f'[data-em="{n}"]')
        loc('launch').click(); page.locator('.em-row').filter(has_text='Warehouse').click(); expect(page.locator('.em-message')).to_have_count(18)
        assert page.locator('.em-sender-avatar:visible').count()==2, 'Exactly one avatar per sender run'
        loc('messages').evaluate('(e)=>e.scrollTop=160'); page.wait_for_timeout(150)
        actual=page.locator('[data-message-id="12"] .em-sender-avatar').bounding_box(); bounds=loc('messages').bounding_box()
        assert abs(actual['y']+actual['height']-(bounds['y']+bounds['height']))<18,(actual,bounds)
        loc('messages').evaluate('(e)=>e.scrollTop=e.scrollHeight'); page.wait_for_timeout(150)
        last=page.locator('[data-message-id="18"]').bounding_box(); actual=page.locator('[data-message-id="18"] .em-sender-avatar').bounding_box()
        assert abs(actual['y']+actual['height']-last['y']-last['height'])<3,(actual,last)
        loc('group-info').click(); expect(page.get_by_role('button',name='تغییر تصویر گروه')).to_be_visible()
        page.locator('input[data-group-photo]').set_input_files({'name':'new.png','mimeType':'image/png','buffer':photo})
        expect(page.locator('.em-profile-head img')).to_have_attribute('src',re.compile('^data:image/png')); assert not uploads
        page.get_by_role('button',name='ذخیره تصویر گروه').click(); expect(page.locator('.em-profile-head img')).to_have_attribute('src',re.compile('/messenger/groups/7/image'))
        assert uploads[-1]['image']['bytes']==list(photo)
        expect(loc('avatar').locator('img')).to_have_attribute('src',re.compile('/messenger/groups/7/image'))
        page.get_by_role('button',name='حذف تصویر گروه').click(); page.get_by_role('button',name='تأیید حذف تصویر').click(); expect(page.locator('.em-profile-head img')).to_have_count(0)
        assert uploads[-1]['remove_image'] is True
        expect(loc('avatar').locator('img')).to_have_count(0)
        loc('sheet-close').click(); group['admin']=False; loc('group-info').click(); expect(page.locator('.em-profile-head')).to_be_visible(); expect(page.get_by_role('button',name='تغییر تصویر گروه')).to_have_count(0)
        assert not errors,errors; page.close()
    browser.close()
print('Group avatar scroll, preview, upload, removal and admin UI passed (mock API).')
