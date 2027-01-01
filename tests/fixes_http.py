# Run against a FRESH copy: php -S 127.0.0.1:8011 router.php, then python tests/fixes_http.py
import requests, uuid, re
B='http://127.0.0.1:8011/api.php?action='
def client(u,p):
    s=requests.Session(); r=s.post(B+'login',json={'username':u,'password':p}).json()
    s.headers['X-CSRF-Token']=r.get('csrf',''); return s,r
def post(s,a,**d): return s.post(B+a,json=d)
def check(n,ok): print('PASS' if ok else 'FAIL', n); assert ok
def account(u,p,new):
    s,_=client(u,p); post(s,'change_password',current_password=p,new_password=new,confirm_password=new); return client(u,new)[0]
a=account('admin','admin123','Testing-pass-123')
post(a,'save_product',name='Hammer',selling_price=500,buying_price=300,quantity=10,vat_rate=0.16,category='General')
mk=lambda u,role: post(a,'create_user',username=u,full_name='E',password='Temp-pass-12345',role=role)
check('create user', mk('emp','EMPLOYEE').status_code==200)
r=mk('EMP','EMPLOYEE'); check('duplicate named', r.status_code==409 and 'taken' in r.text)
r=mk('x','BOSS'); check('bad role named', r.status_code==400 and 'Role' in r.text)
def sale(): return post(a,'checkout',cart=[{'id':1,'qty':1}],payment_method='Cash',amount_paid=1000,idempotency_key=uuid.uuid4().hex).json()
n=[sale()['receipt_no'] for _ in range(3)]
check('receipts sequential '+str(n), all(re.fullmatch(r'\w{1,4}-\d{8}-\d{6}',x) for x in n) and [int(x[-6:]) for x in n]==[1,2,3])
e=account('emp','Temp-pass-12345','Emp-pass-123456')
void=lambda p: post(e,'void_sale',sale_id=1,supervisor_username='admin',supervisor_password=p)
codes=[void('wrong').status_code for _ in range(5)]
check('five wrong guesses rejected', codes==[403]*5)
check('then locked, even with right password', void('Testing-pass-123').status_code==429)
check('admin can still log in', 'user' in client('admin','Testing-pass-123')[1])
h=requests.get('http://127.0.0.1:8011/')
check('local QR script, no outside host', 'assets/qrcode.js' in h.text and 'qrserver' not in h.headers['Content-Security-Policy'] and requests.get('http://127.0.0.1:8011/assets/qrcode.js').ok)
