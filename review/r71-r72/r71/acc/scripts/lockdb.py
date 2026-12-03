import sqlite3, sys, time
c = sqlite3.connect(sys.argv[1], isolation_level=None, timeout=1); c.execute('BEGIN IMMEDIATE'); time.sleep(float(sys.argv[2])); c.execute('ROLLBACK')
