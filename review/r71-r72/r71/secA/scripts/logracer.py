# logracer.py STGDIR VICTIMDIR SECONDS : flips STGDIR/logs (real dir) <-> STGDIR/.alt (symlink to VICTIMDIR) with RENAME_EXCHANGE
import ctypes, os, sys, time
S, V = sys.argv[1], sys.argv[2]
libc = ctypes.CDLL(None, use_errno=True)
R = S + '/logs'; A = S + '/.alt'
if not os.path.lexists(A): os.symlink(V, A)
end = time.time() + float(sys.argv[3]); n = 0
while time.time() < end:
    if libc.renameat2(-100, R.encode(), -100, A.encode(), 2) == 0: n += 1
if os.path.islink(R): libc.renameat2(-100, R.encode(), -100, A.encode(), 2)
print('swaps', n)
