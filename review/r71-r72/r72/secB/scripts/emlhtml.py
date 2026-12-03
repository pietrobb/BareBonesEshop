# print the text/html part of the newest .eml in the directory argv[1]
import sys, os, email
from email import policy
d = sys.argv[1]; f = max((os.path.join(d, n) for n in os.listdir(d) if n.endswith('.eml')), key=os.path.getmtime)
m = email.message_from_bytes(open(f, 'rb').read(), policy=policy.default)
part = m.get_body(preferencelist=('html',)); sys.stdout.write(part.get_content())
