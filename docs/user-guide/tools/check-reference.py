#!/usr/bin/env python3
"""Coverage check for the settings reference (docs/user-guide/reference/).

Every settings form field found in admin/ (see scan-fields.py) must appear in the reference as a row or
block carrying the marker <!--f:admin-file.php#field_name-->, or be listed with a reason in
reference/coverage-exclusions.txt (one 'file#field|reason' per line; '#' starts a comment).

    python3 docs/user-guide/tools/check-reference.py [--list]      # run from the repository root
"""
import glob, json, os, re, subprocess, sys, tempfile
here = os.path.dirname(os.path.abspath(__file__)); guide = os.path.abspath(os.path.join(here, '..')); repo = os.path.abspath(os.path.join(guide, '..', '..'))
tmp = os.path.join(tempfile.mkdtemp(), 'f.json')
subprocess.run([sys.executable, os.path.join(here, 'scan-fields.py'), repo, tmp], check=True, stdout=subprocess.DEVNULL)
data = json.load(open(tmp))
want = {}
for path, v in data.items():
    rel = path.split('admin/', 1)[1]
    for f in v['fields']: want[rel + '#' + f['name']] = f['label']
have = set()
for md in glob.glob(os.path.join(guide, 'reference', '*.md')):
    have |= set(re.findall(r'<!--f:([^>]+?)-->', open(md, encoding='utf-8').read()))
excl = {}
ef = os.path.join(guide, 'reference', 'coverage-exclusions.txt')
if os.path.exists(ef):
    for line in open(ef, encoding='utf-8'):
        line = line.split('  #')[0].strip()
        if line and not line.startswith('#') and '|' in line:
            k, r = line.split('|', 1); excl[k.strip()] = r.strip()
missing = sorted(k for k in want if k not in have and k not in excl)
extra = sorted(k for k in have if k not in want)   # settings the scanner cannot see (fields built in PHP, includes): documented in addition
print(f'{len(want)} fields in admin/, {len(have & set(want))} documented, {len(excl)} excluded, {len(missing)} missing; {len(extra)} further markers (settings the scanner cannot see, or typos: check with --list)')
if '--list' in sys.argv or missing:
    for k in missing[:400]: print('  MISSING', k, '-', want[k])
if '--list' in sys.argv:
    for k in extra: print('  EXTRA MARKER', k)
sys.exit(1 if missing else 0)
