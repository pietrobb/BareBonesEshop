import sys, email, re, html
from email import policy
for fn in sys.argv[1:]:
    m = email.message_from_binary_file(open(fn,'rb'), policy=policy.default)
    print('==', fn, '|', m['Subject'], '| to', m['To'])
    for part in m.walk():
        ct = part.get_content_type()
        if ct == 'text/html':
            t = part.get_content(); t = re.sub(r'<(style|head)[^>]*>.*?</\1>', '', t, flags=re.S); t = re.sub(r'</(tr|p|div|h\d|li)>', '\n', t); t = re.sub(r'<t[dh][^>]*>', ' | ', t)
            t = html.unescape(re.sub(r'<[^>]+>', '', t)); print(re.sub(r'\n\s*\n+', '\n', t)[:int(sys.argv[0] and 3000)])
        elif part.get_filename(): print('ATTACHMENT', part.get_filename())
