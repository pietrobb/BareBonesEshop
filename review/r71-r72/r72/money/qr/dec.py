import json, sys, lzma, binascii, struct
data = json.load(open(sys.argv[1]))
alpha = '0123456789ABCDEFGHIJKLMNOPQRSTUV'
bad = 0
for d in data:
    s = d['qr']
    bits = ''.join(format(alpha.index(c), '05b') for c in s)
    bits = bits[:len(bits)//8*8]
    raw = bytes(int(bits[i:i+8], 2) for i in range(0, len(bits), 8))
    hdr, ln = raw[:2], struct.unpack('<H', raw[2:4])[0]
    body = raw[4:]
    dec = lzma.LZMADecompressor(format=lzma.FORMAT_RAW, filters=[{'id': lzma.FILTER_LZMA1, 'lc': 3, 'lp': 0, 'pb': 2, 'dict_size': 128*1024}])
    try:
        out = dec.decompress(body, max_length=ln)
    except Exception as e:
        print('ERR', e, d['in']); bad += 1; continue
    if len(out) != ln: print('LEN', len(out), ln); bad += 1; continue
    crc = struct.unpack('<I', out[:4])[0]; payload = out[4:]
    if binascii.crc32(payload) & 0xffffffff != crc: print('CRC'); bad += 1; continue
    f = payload.decode('ascii').split('\t')
    a = d['in']['amount']
    if abs(float(f[3]) * 100 - a) > 0.001 or f[10] != d['note']: print('FIELD', f[3], a, repr(f[10]), repr(d['note'])); bad += 1
print('checked', len(data), 'bad', bad, 'hdr', hdr.hex())
