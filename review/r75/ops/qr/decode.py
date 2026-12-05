#!/usr/bin/env python3
# python3 -I decode.py <file.jsonl>: independent QR model-2 decoder/validator (ISO/IEC 18004 tables written out here, not
# taken from src/QrCode.php): checks finder/timing/alignment/version/format patterns, format+version BCH codes, level M,
# Reed-Solomon syndromes of every block (all zero), and that the data decodes back to the payload byte for byte.
import json, sys, base64
EXP = [0]*512; LOG = [0]*256; x = 1
for i in range(255):
    EXP[i] = x; LOG[x] = i; x <<= 1
    if x & 0x100: x ^= 0x11D
for i in range(255, 512): EXP[i] = EXP[i-255]
def gmul(a, b): return 0 if a == 0 or b == 0 else EXP[LOG[a]+LOG[b]]
ALIGN = [None, [], [6,18],[6,22],[6,26],[6,30],[6,34],[6,22,38],[6,24,42],[6,26,46],[6,28,50],[6,30,54],[6,32,58],[6,34,62],
 [6,26,46,66],[6,26,48,70],[6,26,50,74],[6,30,54,78],[6,30,56,82],[6,30,58,86],[6,34,62,90],[6,28,50,72,94],[6,26,50,74,98],
 [6,30,54,78,102],[6,28,54,80,106],[6,32,58,84,110],[6,30,58,86,114],[6,34,62,90,118],[6,26,50,74,98,122],[6,30,54,78,102,126],
 [6,26,52,78,104,130],[6,30,56,82,108,134],[6,34,60,86,112,138],[6,30,58,86,114,142],[6,34,62,90,118,146],[6,30,54,78,102,126,150],
 [6,24,50,76,102,128,154],[6,28,54,80,106,132,158],[6,32,58,84,110,136,162],[6,26,54,82,110,138,166],[6,30,58,86,114,142,170]]
ECC_M = [None,10,16,26,18,24,16,18,22,22,26,30,22,22,24,24,28,28,26,26,26,26,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28,28]
BLK_M = [None,1,1,1,2,2,4,4,4,5,5,5,8,9,9,10,10,11,13,14,16,17,17,18,20,21,23,25,26,28,29,31,33,35,37,38,40,43,45,47,49]
ALNUM = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ $%*+-./:'
def bch(data, nbits, gen, glen):
    v = data << (glen-1)
    for i in range(nbits+glen-2, glen-2, -1):
        if v >> i & 1: v ^= gen << (i-(glen-1))
    return (data << (glen-1)) | v
FMT = {bch(d, 5, 0x537, 11) ^ 0x5412: d for d in range(32)}
def check(rows, payload):
    n = len(rows); m = [[c == '1' for c in r] for r in rows]
    if any(len(r) != n for r in rows) or (n-17) % 4: return 'not square/size'
    v = (n-17)//4
    fn = [[False]*n for _ in range(n)]; exp = {}
    def put(xx, yy, dark):
        if 0 <= xx < n and 0 <= yy < n: fn[yy][xx] = True; exp[(xx, yy)] = dark
    for cx, cy in ((3,3),(n-4,3),(3,n-4)):
        for dy in range(-4,5):
            for dx in range(-4,5):
                d = max(abs(dx),abs(dy)); put(cx+dx, cy+dy, d not in (2,4))
    for i in range(n):
        if not fn[6][i]: put(i, 6, i % 2 == 0)
        if not fn[i][6]: put(6, i, i % 2 == 0)
    a = ALIGN[v]
    for px in a:
        for py in a:
            if (px, py) in ((6,6),(6,a[-1]),(a[-1],6)): continue
            for dy in range(-2,3):
                for dx in range(-2,3): put(px+dx, py+dy, max(abs(dx),abs(dy)) != 1)
    for (xx, yy), dark in exp.items():
        if m[yy][xx] != dark: return 'function pattern module (%d,%d) wrong' % (xx, yy)
    # format areas
    f1 = [(8,i) for i in range(6)] + [(8,7),(8,8),(7,8)] + [(14-i,8) for i in range(9,15)]
    f2 = [(n-1-i,8) for i in range(8)] + [(8,n-15+i) for i in range(8,15)]
    b1 = sum(m[yy][xx] << i for i, (xx, yy) in enumerate(f1)); b2 = sum(m[yy][xx] << i for i, (xx, yy) in enumerate(f2))
    for xx, yy in f1 + f2 + [(8, n-8)]: fn[yy][xx] = True
    if not m[n-8][8]: return 'dark module missing'
    if b1 != b2 or b1 not in FMT: return 'format bits invalid %x %x' % (b1, b2)
    fd = FMT[b1]
    if fd >> 3 != 0: return 'EC level not M'
    mask = fd & 7
    if v >= 7:
        vb = bch(v, 6, 0x1F25, 13)
        for i in range(18):
            dark = bool(vb >> i & 1); A, B = n-11+i % 3, i // 3
            if m[B][A] != dark or m[A][B] != dark: return 'version info wrong'
            fn[B][A] = fn[A][B] = True
    MASKS = [lambda x,y:(x+y)%2==0, lambda x,y:y%2==0, lambda x,y:x%3==0, lambda x,y:(x+y)%3==0, lambda x,y:(x//3+y//2)%2==0,
             lambda x,y:x*y%2+x*y%3==0, lambda x,y:(x*y%2+x*y%3)%2==0, lambda x,y:((x+y)%2+x*y%3)%2==0]
    bits = []; right = n-1
    while right >= 1:
        if right == 6: right = 5
        for vert in range(n):
            for j in range(2):
                xx = right - j; up = ((right + 1) & 2) == 0; yy = n-1-vert if up else vert
                if not fn[yy][xx]: bits.append(m[yy][xx] ^ MASKS[mask](xx, yy))
        right -= 2
    total = len(bits)//8
    cw = [int(''.join('1' if b else '0' for b in bits[i*8:i*8+8]), 2) for i in range(total)]
    e, nb = ECC_M[v], BLK_M[v]; short = nb - total % nb; slen = total // nb
    dlens = [slen - e + (0 if k < short else 1) for k in range(nb)]
    blocks = [[] for _ in range(nb)]; p = 0
    for i in range(max(dlens)):
        for k in range(nb):
            if i < dlens[k]: blocks[k].append(cw[p]); p += 1
    for i in range(e):
        for k in range(nb): blocks[k].append(cw[p]); p += 1
    data = []
    for k, blk in enumerate(blocks):
        for j in range(e):
            s = 0
            for c in blk: s = gmul(s, EXP[j]) ^ c
            if s: return 'RS syndrome %d of block %d nonzero' % (j, k)
        data += blk[:dlens[k]]
    db = ''.join(format(c, '08b') for c in data); q = 0; out = b''
    def take(k):
        nonlocal q; val = int(db[q:q+k], 2); q += k; return val
    while q + 4 <= len(db):
        mode = take(4)
        if mode == 0: break
        if mode == 4:
            cnt = take(8 if v <= 9 else 16); out += bytes(take(8) for _ in range(cnt))
        elif mode == 2:
            cnt = take(9 if v <= 9 else (11 if v <= 26 else 13)); s = ''
            for _ in range(cnt // 2): val = take(11); s += ALNUM[val // 45] + ALNUM[val % 45]
            if cnt % 2: s += ALNUM[take(6)]
            out += s.encode()
        else: return 'unexpected mode %d' % mode
    if out != payload: return 'payload mismatch'
    return None
bad = 0; total = 0
for line in open(sys.argv[1]):
    r = json.loads(line); total += 1
    err = check(r['rows'], base64.b64decode(r['payload']))
    if err:
        bad += 1
        if bad <= 5: print('item', r['i'], r['kind'], 'v', (len(r['rows'])-17)//4, err)
print('%s: %d symbols, %d invalid' % (sys.argv[1].split('/')[-1], total, bad))
