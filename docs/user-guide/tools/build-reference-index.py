#!/usr/bin/env python3
"""Regenerate docs/user-guide/reference/README.md (the settings reference index) from the chapters.
    python3 docs/user-guide/tools/build-reference-index.py {RivetIT|RivetMSP}"""
import glob, os, re, sys
product = sys.argv[1] if len(sys.argv) > 1 else 'RivetIT'
ref = os.path.abspath(os.path.join(os.path.dirname(__file__), '..', 'reference'))
rows, words, rollout = [], 0, None
for f in sorted(glob.glob(os.path.join(ref, '[0-9][0-9]-*.md'))):
    s = open(f, encoding='utf-8').read(); name = os.path.basename(f)
    title = re.match(r'#\s+(.+)', s).group(1).strip()
    fields = len(set(re.findall(r'<!--f:[^>]+?-->', s))); blocks = len(re.findall(r'^####\s', s, re.M))
    intro = next((l.strip() for l in s.split('\n')[1:] if l.strip() and not l.startswith(('#', '|', '!', '<'))), '')
    intro = re.split(r'(?<=[.!?])\s', intro)[0][:200]
    rows.append((name, title, fields, blocks, intro)); words += len(s.split())
    if rollout is None:
        m = re.search(r'^####\s+(.*rollout.*)$', s, re.M | re.I)
        if m:
            slug = re.sub(r'\s', '-', re.sub(r'[^\w\s-]', '', m.group(1).lower().strip()))
            rollout = f'{name}#{slug}'
out = [f'# {product} settings reference', '',
 f'Every setting in the {product} administration area, one line each, with a longer entry for the settings that matter or can cause trouble. '
 'The task guides explain how to do things; this reference answers "what does this setting do, and should I change it?".', '',
 '## How to read an entry', '',
 '- **Brief row:** every setting has one: its name as shown on screen, its default, and what it does and when to change it.',
 '- **Detailed block:** settings that affect security, data, mail, money, SLA clocks, updates or integrations also get a block with what it affects, the default, an example and what goes wrong if it is set badly.',
 '- **Notes** flag behaviour that is surprising, and **not verified** marks things that need an outside service the demo does not have.',
 '- Screenshots show the settings page once; the task guides show the workflows.', '',
 '## Chapters', '', '| Chapter | Settings | Detailed blocks | What it covers |', '|---|---|---|---|']
for name, title, fields, blocks, intro in rows:
    out.append(f'| [{title}]({name}) | {fields} | {blocks} | {intro} |')
out += ['', '## Worked example: staged agent updates', '',
 'The release **Rollout %** is a fixed per-device bucket, so a pilot ring at 10% leaves most test devices outside the rollout. '
 f'See [Agent updates and rings]({rollout}) in the endpoints chapter.', '',
 '## Keeping the reference complete', '',
 '`python3 docs/user-guide/tools/check-reference.py` lists every settings field found in `admin/` that is not documented here. '
 'Settings that need no entry are listed with a reason in [coverage-exclusions.txt](coverage-exclusions.txt).', '']
open(os.path.join(ref, 'README.md'), 'w', encoding='utf-8').write('\n'.join(out))
print(f'wrote reference/README.md: {len(rows)} chapter files, about {words} words')
