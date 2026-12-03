import socket, struct, sys
# fakedns.py <port> <mode>: hang | ok | a_only (AAAA dropped) | servfail_aaaa | tc (truncated, no answers) | nx
port, mode = int(sys.argv[1]), sys.argv[2]
s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM); s.bind(('127.0.0.1', port))
def reply(q, rcode=0, answers=b'', an=0, tc=False):
    qid = q[:2]; flags = 0x8180 | rcode | (0x0200 if tc else 0)
    return qid + struct.pack('>HHHHH', flags, 1, an, 0, 0) + q[12:] + answers
while True:
    q, addr = s.recvfrom(4096)
    qtype = struct.unpack('>H', q[-4:-2])[0]
    if mode == 'hang': continue
    if mode == 'nx': s.sendto(reply(q, 3), addr); continue
    if mode == 'tc': s.sendto(reply(q, tc=True), addr); continue
    if qtype == 28:
        if mode == 'a_only': continue
        if mode == 'servfail_aaaa': s.sendto(reply(q, 2), addr); continue
        ans = b'\xc0\x0c' + struct.pack('>HHIH', 28, 1, 60, 16) + socket.inet_pton(socket.AF_INET6, '2001:db8::1')
    else:
        ans = b'\xc0\x0c' + struct.pack('>HHIH', 1, 1, 60, 4) + socket.inet_aton('93.184.216.34')
    s.sendto(reply(q, answers=ans, an=1), addr)
