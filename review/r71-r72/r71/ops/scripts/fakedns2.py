import socket, struct, sys, threading, time
# fakedns2.py <port> <mode>: hang | ok | a_only | servfail_aaaa | nx | nodata_a_only (A NODATA, AAAA dropped)
#   tc (UDP TC no answers, TCP full) | tc_partial (UDP TC + 1 A, TCP full 2 A) | tc_notcp (no TCP listener) | tc_tcphang (TCP never answers)
#   tc_tcpbadid (TCP answer with wrong id) | tc_tcpslow (TCP answers byte by byte)
port, mode = int(sys.argv[1]), sys.argv[2]
def a(ip): return b'\xc0\x0c' + struct.pack('>HHIH', 1, 1, 60, 4) + socket.inet_aton(ip)
def aaaa(ip): return b'\xc0\x0c' + struct.pack('>HHIH', 28, 1, 60, 16) + socket.inet_pton(socket.AF_INET6, ip)
def reply(q, rcode=0, answers=(), tc=False, qid=None):
    flags = 0x8180 | rcode | (0x0200 if tc else 0)
    return (qid or q[:2]) + struct.pack('>HHHHH', flags, 1, len(answers), 0, 0) + q[12:] + b''.join(answers)
def full(q):
    qtype = struct.unpack('>H', q[-4:-2])[0]
    return reply(q, answers=[a('93.184.216.34'), a('93.184.216.35')] if qtype == 1 else [aaaa('2001:db8::1')])
def tcp():
    t = socket.socket(); t.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1); t.bind(('127.0.0.1', port)); t.listen(5)
    while True:
        c, _ = t.accept()
        def h(c):
            try:
                n = struct.unpack('>H', c.recv(2))[0]; q = b''
                while len(q) < n: q += c.recv(n - len(q))
                if mode == 'tc_tcphang': time.sleep(30); return
                r = full(q)
                if mode == 'tc_tcpbadid': r = b'\x00\x00' + r[2:]
                data = struct.pack('>H', len(r)) + r
                if mode == 'tc_tcpslow':
                    for i in range(len(data)): c.send(data[i:i+1]); time.sleep(0.005)
                else: c.sendall(data)
            finally: c.close()
        threading.Thread(target=h, args=(c,), daemon=True).start()
if mode.startswith('tc') and mode != 'tc_notcp': threading.Thread(target=tcp, daemon=True).start()
s = socket.socket(socket.AF_INET, socket.SOCK_DGRAM); s.bind(('127.0.0.1', port))
while True:
    q, addr = s.recvfrom(4096)
    qtype = struct.unpack('>H', q[-4:-2])[0]
    if mode == 'hang': continue
    if mode == 'nx': s.sendto(reply(q, 3), addr); continue
    if mode == 'tc_partial': s.sendto(reply(q, answers=[a('93.184.216.34')] if qtype == 1 else [], tc=True), addr); continue
    if mode.startswith('tc'): s.sendto(reply(q, tc=True), addr); continue
    if qtype == 28:
        if mode in ('a_only', 'nodata_a_only'): continue
        if mode == 'servfail_aaaa': s.sendto(reply(q, 2), addr); continue
        s.sendto(reply(q, answers=[aaaa('2001:db8::1')]), addr); continue
    if mode == 'nodata_a_only': s.sendto(reply(q), addr); continue
    s.sendto(reply(q, answers=[a('93.184.216.34')]), addr)
