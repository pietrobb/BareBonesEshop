#!/usr/bin/env python3
# dockwrap.py: mysql/mysqldump in container bbe-mysql; turns --defaults-extra-file into args, writes --result-file on host
import os, sys, subprocess, configparser
tool = os.path.basename(sys.argv[0])
args = []; result = None
for a in sys.argv[1:]:
    if a.startswith('--defaults-extra-file='):
        cp = configparser.ConfigParser(allow_no_value=True, strict=False)
        cp.read(a.split('=', 1)[1])
        for sec in cp.sections():
            for k, v in cp.items(sec):
                if v is None: continue
                v = v.strip().strip('"').strip("'")
                k = k.replace('_', '-')
                if k == 'host': v = '127.0.0.1'
                args.append(f'--{k}={v}')
    elif a.startswith('--result-file='):
        result = a.split('=', 1)[1]
    else:
        args.append(a)
cmd = ['docker', 'exec', '-i', 'bbe-mysql', tool] + args
if result:
    with open(result, 'wb') as out:
        sys.exit(subprocess.call(cmd, stdout=out))
os.execvp(cmd[0], cmd)
