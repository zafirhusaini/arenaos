"""Only run against an empty, disposable local installation with snapshot seed courts."""
import os, secrets, subprocess, re
from pathlib import Path
from urllib.parse import urlsplit,parse_qs
from playwright.sync_api import sync_playwright

url=os.environ['ARENA_TEST_URL'].rstrip('/')
assert urlsplit(url).hostname in ('localhost','127.0.0.1')
password=secrets.token_hex(12)
second=secrets.token_hex(12)
errors=[]
axe=Path(os.environ['ARENA_TEST_AXE']).read_text() if 'ARENA_TEST_AXE' in os.environ else None
shots=os.getenv('ARENA_TEST_SHOTS')

def check(name):
    for width in (320,1366):
        page.set_viewport_size({'width':width,'height':820})
        assert page.evaluate('document.documentElement.scrollWidth<=innerWidth'),(name,width)
        if shots: page.screenshot(path=f'{shots}/{name}{width}.png')
        if axe:
            page.evaluate('() => {'+axe+'\n}')
            issues=page.evaluate("""async()=> (await axe.run({runOnly:['wcag2a','wcag2aa','wcag21a','wcag21aa','wcag22aa']})).violations.map(v=>[v.id,v.nodes[0].target,v.nodes[0].failureSummary])""")
            if issues: errors.append((name,width,issues));print(errors[-1])
    page.set_viewport_size({'width':320,'height':820})

def get(path):
    r=page.goto(url+'/'+path)
    assert r.status==200,(path,r.status,body())

def body(): return page.locator('main').inner_text()
def field(name): return page.locator(f'main [name="{name}"]').first
def fill(**fields):
    for name,value in fields.items(): field(name).fill(str(value))
def click(text):
    with page.expect_navigation(wait_until='load') as nav:
        page.locator('main a, main button').filter(has_text=text).first.click()
    assert nav.value.status==200,(text,page.url,body())
def auth(name,register=False,pwd=None):
    if register:
        fill(name=name,confirm_password=password)
    fill(email=name+'@example.invalid',password=pwd or password)
    click('Create account' if register else 'Sign in')
def logout():
    get('customer/profile.php')
    click('Sign out')
    assert page.request.get(url+'/api/bookings.php').status==401
def pay():
    field('consent').check()
    click('Pay RM')
    assert 'Payment successful' in body(),body()
    assert 'Payment successful' in page.request.get(page.url).text()
    click('View booking')
    return int(parse_qs(urlsplit(page.url).query)['id'][0])
def select_time(time):
    click('Show available times')
    page.locator('label').filter(has_text=time).first.click()
def api(path,status=200,post=None,csrf=None):
    addr=url+'/api/'+path
    r=page.request.get(addr) if post is None else page.request.post(addr,data=post,headers={'X-CSRF-Token':csrf or ''})
    assert r.status==status,(path,r.status,r.text()[:250])
    return r.json()

def run():
    assert fixture("echo row('SELECT COUNT(*) n FROM users')['n'];")=='0'
    get('');check('home')
    page.evaluate("Object.defineProperty(navigator,'onLine',{configurable:true,value:false});window.dispatchEvent(new Event('offline'))")
    assert page.locator('#connection').is_visible()
    get('help.php');check('help')
    get('facilities.php');check('courts')
    page.get_by_role('link',name='View details').first.click()
    check('facilityDetails')
    assert 'Hourly rates' in body()
    get('about.php');check('about')
    get('policies.php');check('policies')
    get('')
    page.keyboard.press('Tab')
    assert page.locator(':focus').inner_text()=='Skip to content'
    page.get_by_role('button',name='Toggle navigation').click()
    page.get_by_role('link',name='Play',exact=True).first.click()
    check('play');click('Book a court');click('Badminton')
    day=field('date').input_value()
    check('private')
    assert not field('spots').count()
    click('Show available times')
    assert field('spots').count()==0
    field('start').focus();page.keyboard.press('Space')
    assert field('start').is_checked()
    check('times');click('Compare courts');check('offers')
    click('Review booking')
    assert 'Sign in' in body()
    check('login');click('New to ArenaOS')
    page.locator('.secret button').first.click()
    assert field('password').get_attribute('type')=='text'
    check('register')
    fill(name='Host',email='host@example.invalid',password=password,confirm_password='different')
    page.get_by_role('button',name='Create account').click()
    assert field('confirm_password').get_attribute('aria-invalid')=='true'
    auth('host',True)
    assert 'Review and pay' in body(),body()
    check('checkout')
    # Interrupt a simulated payment before its insert. The booking must roll back too.
    fixture("""db()->exec("CREATE TRIGGER fixture_failure BEFORE INSERT ON payments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment interrupted. Try again.'");""")
    try:
        field('consent').check()
        with page.expect_navigation() as response:
            page.get_by_role('button',name=re.compile('Pay RM')).click()
        assert response.value.status==409 and 'Payment interrupted' in body()
        assert api('bookings.php')['data']==[]
    finally:
        fixture('db()->exec("DROP TRIGGER fixture_failure");')
    private=pay()
    check('privateDetail')
    page.locator('main a[href*="receipt.php"]').first.click()
    original=page.url
    check('receipt');click('View booking')
    page.locator('summary').click();click('Review refund');check('cancel')
    click('Confirm cancellation')
    assert 'Cancellation complete' in body() and 'Refund' in body()
    print('PASS 01 private · 04 registration return · 05 payment, receipt · 08 cancellation')
    get('play.php');click('Create a game');click('Badminton')
    select_time('12:00')
    fill(spots=1,limit=4)
    check('create')
    click('Compare courts');click('Review booking');check('sharedPay')
    game=pay()
    assert 'Finding players' in body()
    check('forming')
    get('customer/my-bookings.php');check('bookings')
    click('Past and cancelled')
    assert 'Cancelled' in body()
    get('customer/notifications.php');check('messages')
    click('Mark as read')
    assert 'Notification marked as read' in body()
    click('View booking')
    get('customer/profile.php');check('account')
    fill(name='Host Updated',password=password,new_password=second)
    click('Save profile')
    assert 'Profile updated' in body()
    logout()
    print('PASS 02 create · 07 upcoming/history · 09 read and follow · 10 update and logout')
    get('register.php')
    fill(name='Duplicate',email='host@example.invalid',password=password,confirm_password=password)
    page.get_by_role('button',name='Create account').click()
    assert field('email').get_attribute('aria-invalid')=='true'
    get('community.php')
    field('sport').select_option('1');fill(date=day);click('Show results')
    check('find');click('View game');check('join')
    fill(spots=3);click('Review booking');click('New to ArenaOS');auth('guest',True)
    assert pay()==game
    assert 'Full' in body()
    assert page.request.get(original).status==400
    api(f'join-session.php?id={game}&spots=1',409)
    page.locator('summary').click();fill(spots=1);click('Review refund');click('Confirm withdrawal')
    assert 'Your spots: 2' in body(),body()
    print('PASS 03 join · full game · duplicate join · payer isolation · partial refund')
    logout();get('login.php')
    fill(email='host@example.invalid',password=password)
    page.get_by_role('button',name='Sign in').click()
    assert field('password').get_attribute('aria-invalid')=='true'
    page.wait_for_timeout(3100)
    auth('host',pwd=second)
    get('customer/book.php?type=community&sport=5&format=9')
    select_time('13:00')
    assert 'Fixed game size' in body()
    fill(spots=4); click('Compare courts');click('Review booking')
    fixed=pay()
    assert 'Full' in body()
    print('PASS fixed-size tennis doubles and password sign-in')
    extra(day,game,fixed)
    assert not errors,errors
    print('PASS browser errors, layout and accessibility scans' if axe else 'PASS layout and browser errors (axe skipped)')

def fixture(code):
    source='require "includes/bootstrap.php"; if (row("SELECT COUNT(*) n FROM users")["n"]>3) exit(1); '+code
    return subprocess.run(['php','-r',source],check=True,text=True,capture_output=True).stdout

def extra(day,game,fixed):
    assert page.request.get(url+'/admin/index.php').status==403
    api('reports.php',403)
    assert page.request.get(url+'/customer/checkout.php?quote=expired').status==200
    assert 'expired' in page.request.get(url+'/customer/checkout.php?quote=expired').text()
    fixed_formats=[row for row in api('formats.php?sport=5')['data'] if row['format_name']=='Doubles']
    assert fixed_formats and all(row['maximum_spots']==row['minimum_limit']==4 for row in fixed_formats)
    alerts=api('notifications.php')
    csrf=alerts['csrf_token']
    aid=alerts['data']['items'][0]['notification_id']
    api('notifications.php',403,{'id':aid})
    api('notifications.php',200,{'id':aid},csrf)
    def reserve(path):
        offers=api(f'availability.php?date={day}&'+path)
        offer=offers['data'][0]
        post={'quote':offer['quote']}
        api('bookings.php',403,post)
        r=api('bookings.php',200,post,csrf)
        assert api('bookings.php',200,post,csrf)==r
        return r['data']['booking_id']
    bid=reserve('sport=3&start=10:00&end=11:00')
    for i in range(2):
        if not i: cancellation=api(f'cancellations.php?id={bid}')['data']
        assert api('cancellations.php',200,{'quote':cancellation['quote']},csrf)['data']['refund']==cancellation['refund']
    under=reserve('type=community&sport=2&format=3&limit=20&start=18:00&end=19:00&spots=2')
    session=next(s for s in api('community.php')['data'] if s['booking_id']==under)
    assert float(session['upfront_price_per_player'])==12 and float(session['estimated_price_per_player'])==6
    logout();get('login.php');auth('guest')
    api(f'cancellations.php?id={under}',400)
    r=api(f'join-session.php?id={under}&spots=3')
    assert float(r['data']['fee'])==36
    for i in range(2):
        assert api('join-session.php',200,{'quote':r['data']['quote']},r['csrf_token'])['data']['booking_id']==under
    print('PASS API private, create, join, refund, notification, CSRF, role, replay')
    # Advance only this isolated worker connection to the registration deadlines.
    fixture(f"""db()->exec("SET timestamp=UNIX_TIMESTAMP('{day} 16:30:00')");callRoutine('sp_settle_due',[]);callRoutine('sp_settle_due',[]);""")
    get(f'customer/booking.php?id={game}')
    assert 'Final cost for your spots: RM 13.33' in body() and 'Refund' in body(),body()
    assert not page.locator('summary').count()
    check('confirmed')
    get(f'customer/booking.php?id={under}')
    assert 'Cancelled' in body() and 'Refund · RM 36.00' in body()
    check('refunded')
    page.locator('main a[href*="receipt.php"]').first.click()
    assert 'Original charge' in body()
    api(f'cancellations.php?id={game}',400)
    assert all(s['booking_id']!=game for s in api('community.php')['data'])
    print('PASS 06 confirmed split, underfilled refund, original receipt, settled lockout')
    logout()
    subprocess.run(['php','bin/create-account.php','admin','operator@example.invalid','Operator'],input=password+'\n',text=True,check=True,capture_output=True)
    get('login.php');auth('operator')
    assert 'Overview' in body()
    assert page.request.get(url+'/customer/profile.php').status==403
    api('bookings.php',403)
    page.set_viewport_size({'width':1366,'height':900})
    for dest in ['customers','sports','facilities','formats','payments','bookings','danger']:
        get('admin/'+dest+'.php')
    assert page.locator('input[type=password]').count()
    get(f'admin/bookings.php?id={game}')
    assert 'Settled' in body() and 'Active share' in body()
    for report in ['booking','community','collection','payment','sport','facility','recovery']:
        path='admin/reports.php?report='+report
        get(path)
        csv=page.request.get(url+'/'+path+'&export=1')
        assert csv.status==200 and 'text/csv' in csv.headers['content-type']
        if report=='recovery': assert 'settled' in csv.text() and 'refunded' in csv.text()
    data=api('reports.php')['data']
    assert data['metrics']['Total bookings']==5 and data['metrics']['Net simulated RM']==45,data['metrics']
    assert api('reports.php?period=custom&from=2001-01-01&to=2001-01-02')['data']['metrics']['Total bookings']==0
    get('admin/facilities.php?id=5')
    modal=page.locator('#master-edit')
    modal.locator('[name=booking_mode]').select_option('private')
    modal.get_by_text('Save facility').click()
    assert 'saved' in body().lower(),body()[:180]
    assert next(f for f in api('facilities.php')['data'] if f['facility_id']==5)['booking_mode']=='private'
    get('admin/facilities.php?id=11')
    modal.locator('[name=booking_mode]').select_option('private')
    modal.get_by_text('Save facility').click()
    assert 'conflict' in body()
    get('admin/sports.php')
    page.locator('[data-dialog=master-new]').click()
    page.locator('#master-new input[name=sport_name]').fill('Fixture sport')
    page.locator('#master-new').get_by_text('Save sport').click()
    assert 'Fixture sport' in body()
    fixture_id=next(s for s in api('sports.php')['data'] if s['sport_name']=='Fixture sport')['sport_id']
    get('admin/sports.php?id='+str(fixture_id))
    modal.locator('[name=status]').select_option('inactive')
    modal.get_by_text('Save sport').click()
    assert all(s['sport_id']!=fixture_id for s in api('sports.php')['data'])
    get('admin/danger.php')
    fill(password=password)
    click('Verify password')
    get('admin/danger.php?kind=sports')
    page.get_by_role('button',name='Permanently delete Fixture sport').click()
    dialog=page.locator('.danger-confirm[open]')
    dialog.locator('[name=confirmation]').fill('DELETE '+str(fixture_id))
    dialog.get_by_role('button',name='Permanently delete',exact=True).click()
    assert 'Record permanently deleted' in body()
    click('Lock now')
    assert page.locator('input[type=password]').count()
    print('PASS admin overview, totals, reports/CSV, role boundaries, Danger Zone reauthentication, fixture CRUD and mode conflicts')


with sync_playwright() as p:
    chrome=os.getenv('ARENA_TEST_CHROME')
    b=p.chromium.launch(executable_path=chrome,args=['--disable-gpu','--single-process','--no-zygote','--disable-accelerated-2d-canvas','--disable-software-rasterizer','--disable-gpu-compositing'] if chrome else [])
    page=b.new_page()
    page.set_default_timeout(4500)
    page.on('pageerror',lambda e: errors.append(str(e)))
    try: run()
    except Exception:
        if not page.is_closed(): print(page.url.split('?')[0],body()[:350])
        raise
    finally: b.close()
