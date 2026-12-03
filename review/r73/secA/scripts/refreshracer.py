# refreshracer.py SECONDS: flips /mnt/b/shop-private-staging/db <-> link to live's db dir (RENAME_EXCHANGE)
import ctypes, os, sys, time
libc = ctypes.CDLL(None, use_errno=True)
R = b'/mnt/b/shop-private-staging/db'; A = b'/mnt/b/shop-private-staging/.alt'
while not os.path.exists('/mnt/b/go'): time.sleep(0.01)
if not os.path.lexists(A): os.symlink('/mnt/b/shop-private/db', A)
end = time.time() + float(sys.argv[1]); n = 0
while time.time() < end:
    if libc.renameat2(-100, R, -100, A, 2) == 0: n += 1
if os.path.islink(R): libc.renameat2(-100, R, -100, A, 2)
print('swaps', n)
