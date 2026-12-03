# R72 #2 verification: Admin -> Stores, the store's IBAN changed without / with the current password.
# usage: python3 -I iban_reauth.py JAR   (an owner session cookie jar, Netscape format)
import sys, re, http.cookiejar, urllib.request, urllib.parse, html
B = 'http://127.0.0.1:18500/admin.php'
cj = http.cookiejar.MozillaCookieJar(sys.argv[1]); cj.load(ignore_discard=True, ignore_expires=True)
op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj))
class NoRedir(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k): return None
op2 = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(cj), NoRedir)
def form():
    page = op.open(B + '?p=stores&store=default').read().decode()
    m = re.search(r'<form method="post" action="admin\.php\?p=stores&amp;action=save[^"]*">(.*?)</form>', page, re.S)
    f = m.group(1); fields = []
    for tag in re.findall(r'<(?:input|select|textarea)[^>]*>', f):
        name = re.search(r'name="([^"]+)"', tag)
        if not name: continue
        t = re.search(r'type="([^"]+)"', tag); t = t.group(1) if t else 'text'
        v = re.search(r'value="([^"]*)"', tag); v = html.unescape(v.group(1)) if v else ''
        if t in ('checkbox', 'radio') and 'checked' not in tag: continue
        if tag.startswith('<select'):
            sel = re.search(r'name="%s"[^>]*>(.*?)</select>' % re.escape(name.group(1)), f, re.S)
            o = re.search(r'<option[^>]*value="([^"]*)"[^>]*selected', sel.group(1)) if sel else None
            v = html.unescape(o.group(1)) if o else ''
        if tag.startswith('<textarea'):
            ta = re.search(r'name="%s"[^>]*>(.*?)</textarea>' % re.escape(name.group(1)), f, re.S); v = html.unescape(ta.group(1)) if ta else ''
        fields.append((name.group(1), v))
    return fields
def iban():
    page = op.open(B + '?p=stores&store=default').read().decode()
    return re.search(r'name="iban"[^>]*value="([^"]*)"', page).group(1)
print('IBAN before:', iban()); print('fields:', [k for k, v in form()])
for pw in ['', 'R73-owner-password']:
    fields = [(k, ('CZ65 0800 0000 1920 0014 5399' if k == 'iban' else ('Europe/Bratislava' if k == 'timezone' and not v else v))) for k, v in form() if k != 'current_password'] + [('current_password', pw)]
    page = op.open(B + '?p=stores&store=default&action=save', urllib.parse.urlencode(fields).encode()).read().decode()
    fl = re.findall(r'class="flash flash-[a-z]+"[^>]*>([^<]*)', page)
    print('password %-5s -> IBAN now %s | %s' % ('set' if pw else 'none', iban(), fl[:1]))
