"""Run only against a disposable, freshly migrated database named arenaos_test.
The mysql CLI must be configured locally with access to that schema.
"""
import subprocess, os, uuid
from concurrent.futures import ThreadPoolExecutor

def sql(statement, success=True):
    command=['mysql','-u',os.environ.get('MYSQL_USER','root'),'--batch','--skip-column-names','arenaos_test']
    result=subprocess.run(command,input="SET time_zone='+08:00';"+statement,text=True,capture_output=True)
    if success and result.returncode: raise AssertionError(result.stderr)
    if not success: assert result.returncode and '45000' in result.stderr, result
    return result.stdout.strip()

def ref():
    return 'Q-'+uuid.uuid4().hex

def game(hour, spots=1, limit=4, court=1, fmt=1, sport=1, minimum=2, price='20.00', unit=1000, user=1, key=None):
    return (f"CALL sp_create_booking({user},{court},{fmt},'community',"
            f"TIMESTAMP(CURDATE()+INTERVAL 1 DAY,'{hour:02}:00'),TIMESTAMP(CURDATE()+INTERVAL 1 DAY,'{hour+1:02}:00'),"
            f"{spots},{price},{unit*spots/100:.2f},'{key or ref()}',{sport},{limit},{minimum})")

def join(b,user,n=1,price=1000,key=None):
    return f"CALL sp_join_session({b},{user},{n},{price*n/100:.2f},'{key or ref()}')"

def close(b):
    return (f"SELECT UNIX_TIMESTAMP(start_datetime - INTERVAL 89 MINUTE) INTO @clock FROM bookings WHERE booking_id={b};"
            "SET timestamp=@clock;CALL sp_settle_due()")

def new(call): return int(sql(call).split()[0])
def race(calls):
    def attempt(c):
        try: return new(c)
        except AssertionError as err:
            assert '45000' in str(err),err
            return None
    with ThreadPoolExecutor(max_workers=2) as pool: result=list(pool.map(attempt,calls))
    assert result.count(None)==1,result

def check(b,status,net):
    actual=sql(f"SELECT b.status,net_payment FROM bookings b JOIN vw_payment_summary USING(booking_id) WHERE booking_id={b}")
    assert actual==f'{status}\t{net}',actual

def run():
    assert sql('SELECT COUNT(*) FROM users')=='0'
    sql("INSERT INTO users(full_name,email,password_hash) VALUES "+','.join(f"('Fixture {i}','test{i}@example.invalid','!')" for i in range(1,8)))
    sql(game(8,limit=2),False)
    sql(game(8,limit=5),False)
    sql(game(8,price='19.99'),False)
    sql("UPDATE facilities SET booking_mode='private' WHERE facility_id=1")
    sql(game(8),False)
    sql("UPDATE facilities SET booking_mode='both' WHERE facility_id=1")
    private="CALL sp_create_booking(1,1,NULL,'private',CURDATE()+INTERVAL 1 DAY+INTERVAL 17 HOUR,CURDATE()+INTERVAL 1 DAY+INTERVAL 19 HOUR,1,50,50,'"+ref()+"',1,1,NULL)"
    race([private,private.replace('(1,1,','(2,1,').replace(private.split("'")[3],ref())])
    sql(game(17),False)
    print('PASS eligibility, stale price, mixed peak, concurrent private booking and cross-mode clash')
    k=ref()
    b=new(game(8,key=k))
    assert new(game(8,key=k))==b
    race([join(b,2,3),join(b,3,3)])
    check(b,'forming','40.00')
    sql('CALL sp_settle_due()')
    check(b,'forming','40.00')
    sql(close(b))
    check(b,'confirmed','20.00')
    sql(f"CALL sp_cancel_booking({b},1,1,'{ref()}',1,10)",False)
    print('PASS last spots race, payment replay, full game waits, settled withdrawal blocked')
    for hour,n in [(9,1),(10,2),(11,3)]:
        b=new(game(hour))
        if n>1:
            k=ref()
            assert new(join(b,2,n-1,key=k))==new(join(b,2,n-1,key=k))==b
            sql(join(b,2),False)
        job=close(b)
        sql(job)
        check(b,'confirmed' if n>=2 else 'cancelled','20.00' if n>=2 else '0.00')
        if n==3: assert sql(f'SELECT participant_fee FROM participants WHERE booking_id={b} ORDER BY participant_id')=='6.67\n13.33'
        before=sql('SELECT COUNT(*) FROM payments')
        sql(job)
        assert sql('SELECT COUNT(*) FROM payments')==before
    print('PASS below minimum, exact minimum, partial fill, multi-spot remainder and worker replay')
    b=new(game(12,3))
    last=sql(f'SELECT MAX(payment_id) FROM payments WHERE booking_id={b}')
    cancel=f"CALL sp_cancel_booking({b},1,1,'{ref()}',{last},10)"
    sql(cancel);sql(cancel)
    check(b,'forming','20.00')
    sql(f"CALL sp_cancel_booking({b},1,1,'{ref()}',{last},10)",False)
    new(join(b,2))
    last=sql(f'SELECT MAX(payment_id) FROM payments WHERE booking_id={b} AND user_id=1')
    sql(f"CALL sp_cancel_booking({b},1,2,'{ref()}',{last},20)")
    check(b,'forming','10.00')
    new(join(b,1))
    print('PASS partial cancellation, stale refund, host withdrawal, guest retained, rejoin')
    b=new(game(13))
    job=close(b)
    sql(f"""INSERT INTO payments(booking_id,user_id,amount,transaction_type,payment_status,original_payment_id,transaction_reference)
        SELECT booking_id,user_id,amount,'refund','pending',payment_id,'{ref()}' FROM payments WHERE booking_id={b}""")
    sql(job,False);check(b,'forming','10.00')
    sql(f"UPDATE payments SET payment_status='failed' WHERE booking_id={b} AND payment_status='pending'")
    sql(job);check(b,'cancelled','0.00')
    assert sql("SELECT COUNT(*) FROM payments r JOIN payments p ON p.payment_id=r.original_payment_id WHERE r.user_id<>p.user_id OR r.booking_id<>p.booking_id")=='0'
    print('PASS uncertain refund blocks confirmation, failed transfer retried, original payer links')
    # Eligibility at both ends of the fixed-size exception.
    sql(game(14,4,4,13,2,1,4,'24.00',600),False)
    fixed=new(game(14,4,4,1,2,1,4,'20.00',500))
    sql(close(fixed));check(fixed,'confirmed','20.00')
    sql(game(15,limit=10,court=6,fmt=3,sport=2,minimum=10,price='80.00',unit=800),False)
    sql(game(15,limit=16,court=5,fmt=3,sport=2,minimum=10,price='70.00',unit=700),False)
    for hour,n in [(18,15),(19,20)]:
        b=new(game(hour,1,20,6,3,2,10,'120.00',1200))
        new(join(b,2,n-1,1200))
        sql(close(b));check(b,'confirmed','120.00')
        assert sql(f"SELECT amount FROM payments WHERE booking_id={b} AND user_id=1 AND transaction_type='refund'")==('4.00' if n==15 else '6.00')
    print('PASS minimum-only court exception, physical capacity, RM120 at 15 and 20 spots')
    assert sql("CALL sp_allocate_facility(1,CURDATE()+INTERVAL 1 DAY+INTERVAL 9 HOUR,CURDATE()+INTERVAL 1 DAY+INTERVAL 10 HOUR,NULL,100)").endswith('20.00')
    sql("CALL sp_create_booking(1,2,NULL,'private',CURDATE()+INTERVAL 1 DAY+INTERVAL 2 HOUR,CURDATE()+INTERVAL 1 DAY+INTERVAL 4 HOUR,1,40,40,'"+ref()+"',1,1,NULL)",False)
    b=new(game(16))
    last=sql(f'SELECT MAX(payment_id) FROM payments WHERE booking_id={b}')
    sql(f"SET timestamp=UNIX_TIMESTAMP(CURDATE()+INTERVAL 1 DAY+INTERVAL 14 HOUR);CALL sp_cancel_booking({b},1,1,'{ref()}',{last},10)",False)
    sql(f"SET timestamp=UNIX_TIMESTAMP(CURDATE()+INTERVAL 1 DAY+INTERVAL 870 MINUTE);"+join(b,3),False)
    sql("INSERT INTO bookings (user_id,facility_id,booking_type,start_datetime,end_datetime,player_count,total_amount,status,payment_expiry_at) VALUES (1,2,'private',CURDATE()+INTERVAL 1 DAY+INTERVAL 9 HOUR,CURDATE()+INTERVAL 1 DAY+INTERVAL 10 HOUR,1,20,'pending_payment',NOW()-INTERVAL 1 MINUTE); CALL sp_expire_bookings()")
    assert sql("SELECT COUNT(*) FROM bookings WHERE status='expired'")=='1'
    sql("SET timestamp=UNIX_TIMESTAMP(CURDATE()+INTERVAL 2 DAY); CALL sp_settle_due(); CALL sp_complete_bookings()")
    check(fixed,'completed','20.00')
    print('PASS allocator, opening hours, cancellation and registration cutoffs, expiry and completion')
if __name__=='__main__': run()
