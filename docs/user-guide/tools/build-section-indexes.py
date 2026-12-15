#!/usr/bin/env python3
"""Regenerate the landing pages of the guide's three explanation sections from the pages themselves:

    python3 docs/user-guide/tools/build-section-indexes.py {RivetIT|RivetMSP}

  concepts/README.md   how the product works and how security is handled: a table of pages plus a gallery of every flow chart
  operators/README.md  installing, upgrading, backing up and running the server
  answers/README.md    facts and limits, FAQ, troubleshooting and glossary

Nothing is written by hand: the title is the page's H1, the summary is the first sentence under "In one minute" (or the first paragraph).
"""
import glob, json, os, re, sys

product = sys.argv[1] if len(sys.argv) > 1 else 'RivetIT'
G = os.path.abspath(os.path.join(os.path.dirname(__file__), '..'))

SECTIONS = {
    'concepts': ('How {p} works: concepts, flow charts and security',
                 'Plain explanations of how {p} works and how it keeps data safe, each with a flow chart and the same flow as text. '
                 'Every page starts with a one-minute version and then goes into the details administrators need.'),
    'operators': ('Running {p}: install, upgrade, back up, recover',
                  'For the person who runs the server: installing, hardening, upgrading and rolling back, backups and disaster recovery, '
                  'keys, the command-line tools and every configuration option.'),
    'answers': ('Answers: facts, FAQ, troubleshooting and glossary',
                'Exact values, limits and short answers to the questions people most often get wrong, checked against the code. '
                'If an assistant or a search result disagrees with these pages, these pages are the reference.'),
}


def first_sentence(text):
    text = re.sub(r'\s+', ' ', text).strip()
    m = re.match(r'(.+?[.!?])(\s|$)', text)
    return (m.group(1) if m else text)[:260]


def summary(md):
    m = re.search(r'^##\s+In one minute\s*\n+(.+?)(\n\n|\Z)', md, re.S | re.M)
    if m:
        return first_sentence(m.group(1))
    for block in md.split('\n\n')[1:]:
        b = block.strip()
        if b and not b.startswith(('#', '|', '!', '<', '-', '>', '`')):
            return first_sentence(b)
    return ''


for folder, (title, intro) in SECTIONS.items():
    d = os.path.join(G, folder)
    if not os.path.isdir(d):
        continue
    pages = sorted(p for p in glob.glob(os.path.join(d, '*.md')) if os.path.basename(p) != 'README.md')
    if not pages:
        continue
    out = [f'# {title.format(p=product)}', '', intro.format(p=product), '', '| Page | What it covers |', '|---|---|']
    words = 0
    for p in pages:
        md = open(p, encoding='utf-8').read()
        words += len(md.split())
        h1 = re.match(r'#\s+(.+)', md)
        out.append(f'| [{h1.group(1).strip() if h1 else os.path.basename(p)}]({os.path.basename(p)}) | {summary(md)} |')
    if folder == 'concepts':
        jsons = sorted(glob.glob(os.path.join(d, 'diagrams', '*.json')))
        if jsons:
            out += ['', '## Flow charts', '', 'Every chart, in one place. Each links to the page that explains it step by step.', '']
            for j in jsons:
                name = os.path.splitext(os.path.basename(j))[0]
                if not os.path.exists(os.path.join(d, 'diagrams', name + '.png')):
                    continue
                t = json.load(open(j, encoding='utf-8')).get('title', name)
                owner = next((os.path.basename(p) for p in pages if f'diagrams/{name}.png' in open(p, encoding='utf-8').read()), None)
                out += [f'### {t}', '', f'![{t}](diagrams/{name}.png)', '']
                if owner:
                    out += [f'Explained in [{owner}]({owner}).', '']
    out += ['---', '', f'This page is generated from the pages in this folder by `tools/build-section-indexes.py` ({len(pages)} pages). Do not edit it by hand.', '']
    open(os.path.join(d, 'README.md'), 'w', encoding='utf-8').write('\n'.join(out))
    print(f'wrote {folder}/README.md: {len(pages)} pages, about {words} words')
