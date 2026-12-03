import fcntl, os, sys, time
fs=[open(f'c{i}.lck','a+') for i in range(300)]
end=time.time()+float(sys.argv[1])
while time.time()<end:
    for f in fs: fcntl.lockf(f, fcntl.LOCK_EX)
    for f in fs: fcntl.lockf(f, fcntl.LOCK_UN)
