import os, sys, time, signal, json
path, pid = sys.argv[1], int(sys.argv[2]); t0 = time.time()
while time.time() - t0 < 60:
    try:
        d = open(path).read()
        if '"failed":true' in d.replace(' ', ''):
            os.kill(pid, signal.SIGKILL); print('KILLED at', time.time() - t0, d[:300]); sys.exit(0)
    except FileNotFoundError: pass
    time.sleep(0.0005)
print('timeout')
