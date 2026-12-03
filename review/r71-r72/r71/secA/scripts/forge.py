"""forge.py IN_BUNDLE OUT_BUNDLE NEWBASE(YYYY/MM/DD/eshop-YYYYMMDD-HHMMSS.db) SPEC_JSON [DBFILE]
SPEC: {"add": [[name, data]], "replace": {name: data}}"""
import sys, tarfile, io, json, hashlib
inb, outb, newbase, spec = sys.argv[1:5]; spec = json.loads(spec)
dbfile = sys.argv[5] if len(sys.argv) > 5 else None
b = tarfile.open(inb)
names = b.getnames(); main = [n for n in names if n.endswith('.db') or n.endswith('.sql')][0]
db = open(dbfile, 'rb').read() if dbfile else b.extractfile(main).read()
meta = json.loads(b.extractfile(main + '.meta.json').read())
ft = tarfile.open(fileobj=io.BytesIO(b.extractfile(main + '.files.tar').read()))
fmeta = json.loads(b.extractfile(main + '.files.tar.meta.json').read())
buf = io.BytesIO(); out = tarfile.open(fileobj=buf, mode='w', format=tarfile.USTAR_FORMAT)
n = 0
for m in ft.getmembers():
    data = ft.extractfile(m).read() if m.isfile() else None
    if m.name in spec.get('replace', {}):
        data = spec['replace'][m.name].encode(); m.size = len(data)
    out.addfile(m, io.BytesIO(data) if data is not None else None); n += 1
for name, data in spec.get('add', []):
    ti = tarfile.TarInfo(name); d = data.encode(); ti.size = len(d); ti.mode = 0o644; out.addfile(ti, io.BytesIO(d)); n += 1
out.close(); files = buf.getvalue()
fname = newbase + '.files.tar'
meta.update(spec.get("meta", {})); meta.update(filename=newbase.split('/')[-1], remote_path=newbase, size_bytes=len(db), sha256=hashlib.sha256(db).hexdigest(), files_archive=fname)
fmeta.update(filename=fname.split('/')[-1], remote_path=fname, backup=newbase, size_bytes=len(files), sha256=hashlib.sha256(files).hexdigest(), entries=n)
o = tarfile.open(outb, 'w', format=tarfile.USTAR_FORMAT)
for name, data in [(newbase, db), (newbase + '.meta.json', json.dumps(meta).encode()), (fname, files), (fname + '.meta.json', json.dumps(fmeta).encode())]:
    ti = tarfile.TarInfo(name); ti.size = len(data); ti.mode = 0o600; o.addfile(ti, io.BytesIO(data))
o.close()
