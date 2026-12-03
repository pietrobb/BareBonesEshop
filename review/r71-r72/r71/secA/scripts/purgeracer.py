# purgeracer.py SECONDS: staging account keeps its db file and flips /mnt/stg/private/db <-> symlink to live's db dir
import ctypes, os, sys, time
libc = ctypes.CDLL(None, use_errno=True)
R = '/mnt/stg/private/db'; A = '/mnt/stg/private/.alt'
if not os.path.lexists(A): os.symlink('/mnt/live/private/db', A)
end = time.time() + float(sys.argv[1]); n = 0
while time.time() < end:
    real = A if os.path.islink(R) else R
    if not os.path.exists(real + '/shop.sqlite'):
        try: open(real + '/shop.sqlite', 'w').write('STG')
        except OSError: pass
    if libc.renameat2(-100, R.encode(), -100, A.encode(), 2) == 0: n += 1
if os.path.islink(R): libc.renameat2(-100, R.encode(), -100, A.encode(), 2)
print('swaps', n)
