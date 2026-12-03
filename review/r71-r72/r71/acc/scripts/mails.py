import sys, os, email, re, html
from email import policy
d = sys.argv[1]; since = float(sys.argv[2]) if len(sys.argv) > 2 else 0; full = len(sys.argv) > 3
for fn in sorted(os.listdir(d)):
    p = os.path.join(d, fn)
    if os.path.getmtime(p) < since: continue
    m = email.message_from_binary_file(open(p, 'rb'), policy=policy.default)
    body = m.get_body(preferencelist=('plain', 'html'))
    t = body.get_content() if body else ''
    if body and body.get_content_type() == 'text/html': t = html.unescape(re.sub(r'<[^>]+>', ' ', re.sub(r'(?is)<(style|head).*?</\1>', '', t)))
    t = re.sub(r'[ \t]+', ' ', t); t = re.sub(r'\n\s*\n+', '\n', t).strip()
    atts = [a.get_filename() for a in m.iter_attachments()]
    print('=====', fn, '| To:', m['To'], '| Subj:', m['Subject'], '| att:', atts)
    print(t if full else t[:1500])
