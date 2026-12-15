#!/usr/bin/env python3
"""Scan a RivetIT/RivetMSP checkout for settings form fields (admin/ pages and modals): name, type, label, default.
Usage: scan-fields.py REPO OUT.json"""
import re, sys, json, os, glob
repo, out = sys.argv[1], sys.argv[2]
tag = re.compile(r'<(input|select|textarea)\b([^>]*)>', re.I | re.S)
attr = lambda s, n: (re.search(r'\b'+n+r'\s*=\s*"([^"]*)"', s) or re.search(r"\b"+n+r"\s*=\s*'([^']*)'", s) or [None, None])[1]
def clean(t): return re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', re.sub(r'<\?(php|=).*?\?>', ' ', t, flags=re.S))).strip()
res = {}
files = sorted(glob.glob(f'{repo}/admin/*.php') + glob.glob(f'{repo}/admin/modals/**/*.php', recursive=True))
for f in files:
    src = open(f, encoding='utf-8', errors='replace').read()
    labels = {}
    for m in re.finditer(r'<label\b([^>]*)>(.*?)</label>', src, re.S | re.I):
        fo = attr(m.group(1), 'for')
        if fo: labels[fo] = clean(m.group(2))
    fields = []
    for m in tag.finditer(src):
        kind, a = m.group(1).lower(), m.group(2)
        name = attr(a, 'name')
        if not name or name in ('csrf_token', 'action', 'page', 'client_id') or attr(a, 'type') in ('hidden', 'submit', 'button'): continue
        idv = attr(a, 'id')
        lab = labels.get(idv) or clean(attr(a, 'aria-label') or '') or clean(attr(a, 'placeholder') or '')
        if not lab:
            before = src[max(0, m.start()-400):m.start()]
            ms = list(re.finditer(r'<label\b[^>]*>(.*?)</label>', before, re.S | re.I))
            lab = clean(ms[-1].group(1)) if ms else ''
        fields.append({'name': name, 'type': attr(a, 'type') or kind, 'label': lab[:120], 'default': (attr(a, 'value') or '')[:60]})
    # dedupe by name
    seen, uniq = set(), []
    for x in fields:
        if x['name'] in seen: continue
        seen.add(x['name']); uniq.append(x)
    if uniq:
        rel = os.path.relpath(f, repo)
        t = re.search(r'\$page_title\s*=\s*[\'"]([^\'"]+)', src)
        res[rel] = {'title': t.group(1) if t else '', 'fields': uniq}
json.dump(res, open(out, 'w'), indent=1)
tot = sum(len(v['fields']) for v in res.values())
print(f'{repo}: {len(res)} files with fields, {tot} fields')
