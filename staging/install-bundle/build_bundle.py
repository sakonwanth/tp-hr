#!/usr/bin/env python3
"""Build deterministic derived deployment package from reviewed repo, no secrets."""
import hashlib, json, pathlib, subprocess, sys, zipfile
HERE=pathlib.Path(__file__).resolve().parent
ROOT=HERE.parents[1]
sys.path.insert(0,str(HERE))
from install import CORE_SHA, AUTH_SHA, FILES
def digest(b): return hashlib.sha256(b).hexdigest()
def build(output):
    schema=subprocess.check_output([sys.executable,str(ROOT/'staging/schema/render_core_v1.py')],cwd=ROOT)
    auth=(ROOT/'core/Auth.php').read_bytes()
    assert digest(schema)==CORE_SHA and digest(auth)==AUTH_SHA, 'Source hash changed'
    pilot=ROOT/'staging/limited-pilot'
    payload={
        'schema.sql':schema, 'private/Auth.php':auth,
        'README-TH.md':(HERE/'README-TH.md').read_bytes(),
        'install.py':(HERE/'install.py').read_bytes(),
    }
    for p in FILES:
        if p not in payload: payload[p]=(pilot/p).read_bytes()
    assert set(payload)==set(FILES)
    payload['SHA256SUMS.json']=(json.dumps({p:digest(payload[p]) for p in sorted(payload)},indent=2)+'\n').encode()
    with zipfile.ZipFile(output,'w',compression=zipfile.ZIP_DEFLATED,compresslevel=9) as z:
        for p,b in sorted(payload.items()):
            info=zipfile.ZipInfo(p,(2027,1,2,0,0,0))
            info.compress_type=zipfile.ZIP_DEFLATED
            info.create_system=3
            info.external_attr=(0o100644<<16)
            z.writestr(info,b)
if __name__=='__main__':
    if len(sys.argv)!=2: raise SystemExit('Usage: build_bundle.py OUTPUT.zip')
    build(pathlib.Path(sys.argv[1]))
