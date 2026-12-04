# python3 mlink.py EMLFILE regex -> decoded links matching
import sys, email, re, html
from email import policy
m = email.message_from_binary_file(open(sys.argv[1], 'rb'), policy=policy.default)
print('SUBJECT', m['subject'])
for part in m.walk():
    if part.get_content_type() in ('text/plain', 'text/html'):
        t = part.get_content()
        for u in sorted(set(re.findall(r'https?://[^\s"<>]+', t))):
            u = html.unescape(u)
            if re.search(sys.argv[2] if len(sys.argv) > 2 else '.', u): print(u)
