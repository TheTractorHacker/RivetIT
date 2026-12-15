#!/usr/bin/env python3
"""Render the guide's flow charts from small JSON files, in one house style.

    python3 docs/user-guide/tools/build-diagrams.py [name ...]      # default: every concepts/diagrams/*.json
    requires: graphviz (`dot`) and the fonts-liberation package.

Each diagram is `concepts/diagrams/<name>.json`:
    {
      "title": "Signing in: what is checked, in order",
      "direction": "TB",                      # TB (top to bottom, default) or LR
      "nodes": [
        {"id": "a", "kind": "start",    "who": "You",    "text": "Open the sign-in page"},
        {"id": "b", "kind": "security", "who": "RivetIT", "text": "Is the address throttled?", "decision": true},
        ...
      ],
      "edges": [ {"from": "a", "to": "b"}, {"from": "b", "to": "c", "label": "no"} ],
      "notes": "Optional sentence shown under the title in the steps text."
    }
Kinds: start, end, action, decision (amber), security (red: a security check, may also be a decision), store (cylinder),
external (dashed: a service outside RivetIT), ok (green outcome), fail (red outcome), note (grey, unnumbered).
Nodes are numbered 1.. in the order they are listed (notes are not numbered).

Output next to the JSON: <name>.png (2x), <name>.svg and <name>.steps.md (the same flow as numbered plain text, to paste under the picture).
"""
import glob, html, json, os, subprocess, sys, textwrap

HERE = os.path.dirname(os.path.abspath(__file__))
DIAG = os.path.abspath(os.path.join(HERE, '..', 'concepts', 'diagrams'))
FONT = 'Liberation Sans'

STYLE = {  # fill, border, text, shape
    'start':    ('#1F2D3D', '#1F2D3D', '#FFFFFF', 'box'),
    'end':      ('#1F2D3D', '#1F2D3D', '#FFFFFF', 'box'),
    'action':   ('#EEF3F9', '#5B6B7F', '#1B2733', 'box'),
    'decision': ('#FFF4DB', '#B7791F', '#3D2A00', 'hexagon'),
    'security': ('#FDECEC', '#B42318', '#4A0F0A', 'box'),
    'store':    ('#F1F3F5', '#6B7785', '#1B2733', 'cylinder'),
    'external': ('#FFFFFF', '#5B6B7F', '#1B2733', 'box'),
    'ok':       ('#E7F5EC', '#1E7B3A', '#0F3D1C', 'box'),
    'fail':     ('#FDECEC', '#B42318', '#4A0F0A', 'box'),
    'note':     ('#F7F7F7', '#9AA5B1', '#44515F', 'note'),
}
LEGEND = [('security', 'Security check'), ('decision', 'Decision'), ('action', 'Step'), ('store', 'Stored data'),
          ('external', 'Outside service'), ('ok', 'Allowed / done'), ('fail', 'Refused')]


def esc(s):
    return html.escape(s, quote=False).replace('\n', '<BR/>')


def label(n, num):
    fill, border, text, _ = STYLE[n['kind']]
    who = n.get('who', '')
    wrap = 26 if n.get('decision') else 40
    wrapped = '\n'.join(textwrap.fill(line, wrap) for line in n['text'].split('\n'))
    body = f'<FONT POINT-SIZE="15" COLOR="{text}">{esc(wrapped)}</FONT>'
    rows = ''
    if who:
        rows += f'<TR><TD ALIGN="LEFT"><FONT POINT-SIZE="10" COLOR="#6B7785"><B>{esc(who.upper())}</B></FONT></TD></TR>'
    if n['kind'] == 'security':
        rows += '<TR><TD ALIGN="LEFT"><FONT POINT-SIZE="10" COLOR="#B42318"><B>SECURITY CHECK</B></FONT></TD></TR>'
    rows += f'<TR><TD ALIGN="LEFT">{body}</TD></TR>'
    inner = f'<TABLE BORDER="0" CELLBORDER="0" CELLSPACING="0" CELLPADDING="1">{rows}</TABLE>'
    if num is None:
        return f'<{inner}>'
    badge = (f'<TD BGCOLOR="{border}" WIDTH="26" HEIGHT="26" FIXEDSIZE="TRUE" ALIGN="CENTER"><FONT POINT-SIZE="13" COLOR="#FFFFFF"><B>{num}</B></FONT></TD>')
    return (f'<<TABLE BORDER="0" CELLBORDER="0" CELLSPACING="6" CELLPADDING="0"><TR>{badge}<TD ALIGN="LEFT">{inner}</TD></TR></TABLE>>')


def to_dot(d):
    direction = d.get('direction', 'TB')
    out = [f'digraph G {{',
           f'  graph [rankdir={direction}, fontname="{FONT}", labelloc=t, labeljust=l, pad=0.35, nodesep=0.55, ranksep=0.6, splines=spline, bgcolor="white", '
           f'label=<<FONT POINT-SIZE="24"><B>{esc(d["title"])}</B></FONT>>];',
           f'  node [fontname="{FONT}", style="rounded,filled", penwidth=1.6, margin="0.14,0.1"];',
           f'  edge [fontname="{FONT}", fontsize=12, color="#44546A", fontcolor="#1B2733", penwidth=1.6, arrowsize=0.9];']
    num = 0
    for n in d['nodes']:
        kind = n['kind']
        fill, border, _, shape = STYLE[kind]
        if n.get('decision') and kind in ('decision', 'security'):
            shape = 'hexagon'
        elif kind == 'security':
            shape = 'box'
        style = 'filled' if shape in ('hexagon', 'cylinder', 'note') else 'rounded,filled'
        if kind == 'external':
            style = 'rounded,filled,dashed'
        n_num = None
        if kind != 'note':
            num += 1
            n_num = num
            n['_num'] = num
        extra = ', margin="0.05,0.05"' if shape == 'hexagon' else ''
        out.append(f'  {n["id"]} [label={label(n, n_num)}, shape={shape}, style="{style}", fillcolor="{fill}", color="{border}"{extra}];')
    for e in d['edges']:
        attrs = []
        if e.get('label'):
            attrs.append(f'label=<<TABLE BORDER="0" CELLBORDER="0" CELLPADDING="3" BGCOLOR="white"><TR><TD><FONT POINT-SIZE="12" COLOR="#1B2733"><B>{esc(e["label"])}</B></FONT></TD></TR></TABLE>>')
        if e.get('dashed'):
            attrs.append('style=dashed')
        out.append(f'  {e["from"]} -> {e["to"]} [{", ".join(attrs)}];')
    # legend
    used = {n['kind'] for n in d['nodes']}
    cells = ''
    for k, txt in LEGEND:
        if k in used or k == 'security' and 'security' in used:
            fill, border, _, _ = STYLE[k]
            cells += (f'<TD BGCOLOR="{fill}" BORDER="2" COLOR="{border}" WIDTH="22" HEIGHT="16" FIXEDSIZE="TRUE"></TD>'
                      f'<TD ALIGN="LEFT"><FONT POINT-SIZE="11" COLOR="#44515F">{esc(txt)}</FONT></TD><TD WIDTH="10"></TD>')
    out.append(f'  legend [shape=plaintext, style="", label=<<TABLE BORDER="0" CELLBORDER="0" CELLSPACING="2"><TR>{cells}</TR></TABLE>>];')
    out.append('  { rank=sink; legend }' if direction == 'TB' else '')
    out.append('}')
    return '\n'.join(out)


def steps(d):
    byid = {n['id']: n for n in d['nodes']}
    lines = []
    if d.get('notes'):
        lines += [d['notes'], '']
    for n in d['nodes']:
        if n['kind'] == 'note':
            continue
        outs = [e for e in d['edges'] if e['from'] == n['id']]
        who = f"**{n['who']}:** " if n.get('who') else ''
        tag = {'security': ' (security check)', 'store': ' (stored data)', 'external': ' (outside service)'}.get(n['kind'], '')
        text = f"{n['_num']}. {who}{n['text'].replace(chr(10), ' ')}{tag}"
        targets = []
        for e in outs:
            t = byid[e['to']]
            if t['kind'] == 'note':
                continue
            lab = f"{e['label']}: " if e.get('label') else ''
            targets.append(f"{lab}go to step {t['_num']}")
        if targets and n['kind'] not in ('end',):
            text += ' → ' + '; '.join(targets) + '.'
        lines.append(text)
    notes = [n for n in d['nodes'] if n['kind'] == 'note']
    if notes:
        lines.append('')
        lines += [f"*Note: {n['text'].replace(chr(10), ' ')}*" for n in notes]
    return '\n'.join(lines) + '\n'


def build(path):
    d = json.load(open(path, encoding='utf-8'))
    ids = {n['id'] for n in d['nodes']}
    for e in d['edges']:
        assert e['from'] in ids and e['to'] in ids, f'{path}: edge {e} names an unknown node'
    base = os.path.splitext(path)[0]
    dot = to_dot(d)
    open(base + '.dot', 'w', encoding='utf-8').write(dot)
    for fmt, extra in (('png', ['-Gdpi=144']), ('svg', [])):
        subprocess.run(['dot', f'-T{fmt}', *extra, base + '.dot', '-o', f'{base}.{fmt}'], check=True)
    open(base + '.steps.md', 'w', encoding='utf-8').write(steps(d))
    os.remove(base + '.dot')
    print('built', os.path.relpath(base, DIAG))


if __name__ == '__main__':
    names = sys.argv[1:] or [os.path.splitext(os.path.basename(p))[0] for p in sorted(glob.glob(os.path.join(DIAG, '*.json')))]
    for nm in names:
        build(os.path.join(DIAG, nm + '.json'))
