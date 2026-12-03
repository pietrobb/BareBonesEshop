import subprocess, sys, time, os
# killdrop.py <cwd> <db> <extra seconds> -- cmd: SIGKILL cmd <extra> s after the live DB lost its tables (dropped)
cwd, db, extra = sys.argv[1], sys.argv[2], float(sys.argv[3]); cmd = sys.argv[sys.argv.index('--') + 1:]
out = open(os.environ['TMPDIR'] + '/killdrop.out', 'w')
q = "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='%s'" % db
def n():
    r = subprocess.run(['docker', 'exec', 'bbe-mysql', 'mysql', '-N', '-ubbe_ci', '-pbbe-ci-pass', '-e', q], capture_output=True, text=True)
    return int(r.stdout.strip() or -1)
base = n(); p = subprocess.Popen(cmd, cwd=cwd, stdout=out, stderr=subprocess.STDOUT); t0 = time.time()
while p.poll() is None:
    c = n()
    if c < base:
        time.sleep(extra); p.kill(); print('killed %.1fs after start; tables %d -> %d at drop' % (time.time() - t0, base, c)); break
    time.sleep(0.2)
p.wait(); print('rc', p.returncode, 'elapsed %.1f' % (time.time() - t0))
