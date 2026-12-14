#!/usr/bin/env bash
# IT-DS-cronmgr: strict argument validation of deploy/cron_schedule.py and the single argument-free sudoers rule.
# Runs the REAL helper module against temp dirs owned by the current user (owner_uid parameter); nothing live is touched.
set -uo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
export ROOT T
python3 -I - <<'PY'
import hashlib, importlib.util, os, pathlib, subprocess, sys
root = pathlib.Path(os.environ['ROOT']); tmp = pathlib.Path(os.environ['T'])
spec = importlib.util.spec_from_file_location('cron_schedule', root / 'deploy/cron_schedule.py')
m = importlib.util.module_from_spec(spec); spec.loader.exec_module(m)
uid = os.getuid()
fails = []
def ok(n):
    print('ok   ' + n); return True
def bad(n): print('FAIL ' + n); fails.append(n)

cfgdir = tmp / 'etc'; cfgdir.mkdir(mode=0o755); os.chmod(cfgdir, 0o755)
crondir = tmp / 'cron.d'; crondir.mkdir()
app = tmp / 'app'; (app / 'cron').mkdir(parents=True)
import json
def config(name, instance=None, mode=0o644, **extra):
    d = {'app_root': str(app.resolve())}
    if instance is not None: d['instance'] = instance
    d.update(extra)
    p = cfgdir / f'cron-manager-{name}.json'; p.write_text(json.dumps(d)); os.chmod(p, mode); return p
other_app = tmp / 'other-app'; (other_app / 'cron').mkdir(parents=True)
config('site-a', 'site-a'); config('site-b', 'site-b', app_root=str(other_app.resolve()))
config('noname'); config('mismatch', 'other'); config('wide', 'wide', mode=0o666); config('grp', 'grp', mode=0o664)
cmd = f'/usr/bin/php {app.resolve()}/cron/cron.php'
h = hashlib.sha256(cmd.encode()).hexdigest()
JOB = f'0 3 * * * www-data {cmd}\n'
cronfile = crondir / 'rivetit-site-a'
def reset():
    cronfile.write_text('# header\n' + JOB); os.chmod(cronfile, 0o644)
def call(*argv, cfg=cfgdir):
    before = cronfile.read_bytes(); files = sorted(os.listdir(crondir))
    try:
        r = ('ok', m.run(['x', *argv], config_dir=cfg, cron_dir=crondir, owner_uid=uid))
    except (ValueError, OSError, UnicodeError, json.JSONDecodeError) as e:
        r = ('err', str(e))
    return r, cronfile.read_bytes() != before or sorted(os.listdir(crondir)) != files
good = ['--set', 'site-a', 'rivetit-site-a', '2', h, '15 4 * * 1-5']

# valid calls
reset()
r, ch = call(*good)
(r[0] == 'ok' and r[1] == 'Cron schedule saved' and ch and '15 4 * * 1-5 www-data' in cronfile.read_text()) and ok('valid --set saves, output text unchanged') or bad(f'valid set {r}')
r, ch = call('--check', 'site-a', 'rivetit-site-a', '2', h, '30 5 * * *')
(r == ('ok', 'Cron schedule is ready') and not ch) and ok('valid --check prints ready, writes nothing') or bad(f'valid check {r}')
for sched in ('*/15 * * * *', '0 0 1,15 * *', '0 8-17/2 * * 1-5'):
    reset(); r, _ = call('--set', 'site-a', 'rivetit-site-a', '2', h, sched)
    r[0] == 'ok' and ok('valid schedule ' + sched) or bad('valid schedule ' + sched + str(r))

def refused(name, *argv, cfg=cfgdir):
    reset(); r, ch = call(*argv, cfg=cfg)
    (r[0] == 'err' and not ch) and ok('refused: ' + name) or bad(f'{name}: {r} changed={ch}')

refused('extra arg', *good, 'extra')
refused('missing schedule', *good[:-1])
refused('no args')
refused('only verb', '--set')
refused('unknown flag --apply', '--apply', *good[1:])
refused('combined flag', '--set --check', *good[1:])
refused('flag as instance', '--set', '-x', *good[2:])
refused('flag as file', '--set', 'site-a', '-rf', '2', h, '0 0 * * *')
refused('verb case', '--SET', *good[1:])
refused('verb with newline', '--set\n', *good[1:])
refused('different site', '--set', 'site-b', *good[2:])
refused('unregistered site', '--set', 'nope', *good[2:])
refused('registration lacks instance name', '--set', 'noname', *good[2:])
refused('registration instance mismatch', '--set', 'mismatch', *good[2:])
refused('config world-writable', '--set', 'wide', *good[2:])
refused('config group-writable', '--set', 'grp', *good[2:])
refused('instance ../', '--set', '../x', *good[2:])
refused('instance newline', '--set', 'site-a\n', *good[2:])
refused('file ../', '--set', 'site-a', '../rivetit-site-a', '2', h, '0 0 * * *')
refused('file /abs', '--set', 'site-a', '/etc/passwd', '2', h, '0 0 * * *')
refused('file dot', '--set', 'site-a', 'rivetit-site-a.bak', '2', h, '0 0 * * *')
refused('file newline', '--set', 'site-a', 'rivetit-site-a\n', '2', h, '0 0 * * *')
refused('file NUL', '--set', 'site-a', 'rivetit-site-a\0x', '2', h, '0 0 * * *')
refused('line 0', '--set', 'site-a', 'rivetit-site-a', '0', h, '0 0 * * *')
refused('line negative', '--set', 'site-a', 'rivetit-site-a', '-1', h, '0 0 * * *')
refused('line newline', '--set', 'site-a', 'rivetit-site-a', '2\n', h, '0 0 * * *')
refused('line huge', '--set', 'site-a', 'rivetit-site-a', '9' * 30, h, '0 0 * * *')
refused('line past end', '--set', 'site-a', 'rivetit-site-a', '99', h, '0 0 * * *')
refused('hash short', '--set', 'site-a', 'rivetit-site-a', '2', h[:-1], '0 0 * * *')
refused('hash uppercase', '--set', 'site-a', 'rivetit-site-a', '2', h.upper(), '0 0 * * *')
refused('hash trailing newline', '--set', 'site-a', 'rivetit-site-a', '2', h + '\n', '0 0 * * *')
refused('hash wrong', '--set', 'site-a', 'rivetit-site-a', '2', '0' * 64, '0 0 * * *')
refused('injected second line', *good[:-1], '0 0 * * *\n0 0 * * * root evil')
refused('injected line, root user', *good[:-1], '0 0 * * * root evil\n')
refused('schedule trailing newline', *good[:-1], '0 0 * * *\n')
refused('schedule NUL', *good[:-1], '0 0 * * *\0')
refused('schedule tab', *good[:-1], '0\t0 * * * *')
refused('schedule control char', *good[:-1], '0 0 * * *\x07')
refused('schedule CR', *good[:-1], '0 0 * * *\r')
refused('schedule semicolon', *good[:-1], '0 0 * * *; rm -rf /')
refused('schedule $(cmd)', *good[:-1], '0 0 * * $(id)')
refused('schedule backtick', *good[:-1], '0 0 * * `id`')
refused('schedule pipe/amp', *good[:-1], '0 0 * * * | id &')
refused('schedule redirect', *good[:-1], '0 0 * * >/etc/x')
refused('schedule quotes', *good[:-1], '"0" 0 * * *')
refused('schedule six fields', *good[:-1], '0 0 * * * *')
refused('schedule four fields', *good[:-1], '0 0 * *')
refused('schedule double space', *good[:-1], '0  0 * * *')
refused('schedule leading dash', *good[:-1], '-1 0 * * *')
refused('schedule names', *good[:-1], '0 0 * jan mon')
refused('schedule @reboot', *good[:-1], '@reboot')
refused('schedule out of range', *good[:-1], '60 0 * * *')
refused('schedule huge', *good[:-1], '*,' * 5000 + '* * * * *')
refused('schedule huge digits', *good[:-1], '1' * 100000 + ' * * * *')
refused('schedule unicode digits', *good[:-1], '٣ 0 * * *')
refused('schedule empty', *good[:-1], '')
# registration folder not protected
loose = tmp / 'loose'; loose.mkdir(); os.chmod(loose, 0o777)
(loose / 'cron-manager-site-a.json').write_text((cfgdir / 'cron-manager-site-a.json').read_text())
refused('config folder world-writable', *good, cfg=loose)
# symlinked registration is not followed
link = cfgdir / 'cron-manager-linked.json'; link.symlink_to(cfgdir / 'cron-manager-site-a.json')
refused('symlinked registration', '--set', 'linked', *good[2:])

# non-root invocation of the real script is refused, env ignored
reset()
env = {'PATH': '/usr/bin:/bin', 'SUDO_UID': str(uid), 'PYTHONPATH': str(tmp)}
p = subprocess.run([sys.executable, str(root / 'deploy/cron_schedule.py'), *good], env=env, capture_output=True, text=True)
(p.returncode != 0 and 'root through sudo' in p.stderr and cronfile.read_text() == '# header\n' + JOB) and ok('real script run as non-root: refused, nothing written') or bad('non-root run: ' + repr(p))
src = (root / 'deploy/cron_schedule.py').read_text()
('subprocess' not in src and 'os.system' not in src and 'import shutil' not in src) and ok('helper spawns no subprocess') or bad('helper uses subprocess')
src.startswith('#!/usr/bin/python3 -I\n') and ok('shebang uses isolated mode') or bad('shebang')

# sudoers text generated by install.sh
import re
inst = (root / 'deploy/lib/cron_manager.sh').read_text()
a = inst.index('    sudoers_temp="$(mktemp)"'); b = inst.index('} > "${sudoers_temp}"', a)
frag = inst[a:b + len('} > "${sudoers_temp}"')].replace('sudoers_temp="$(mktemp)"', 'sudoers_temp="$OUT"')
out = tmp / 'sudoers'
r = subprocess.run(['bash', '-c', 'set -e\nsafe_name=site-a\n' + frag], env={'OUT': str(out), 'PATH': '/usr/bin:/bin'}, capture_output=True, text=True)
text = out.read_text() if out.exists() else ''
lines = [l for l in text.splitlines() if l and not l.startswith('#')]
exp = ['Defaults!/usr/local/sbin/rivetit-cron-schedule env_reset, !setenv', 'www-data ALL=(root) NOPASSWD: /usr/local/sbin/rivetit-cron-schedule']
(r.returncode == 0 and lines == exp) and ok('install.sh writes exactly the single argument-free rule + env defaults') or bad('sudoers text: ' + repr(text) + r.stderr)
('*' not in text and '--set' not in text and '--check' not in text and 'Cmnd_Alias' not in text) and ok('sudoers text has no * and no arguments') or bad('wildcard/args in sudoers')
os.chmod(out, 0o440)
v = subprocess.run(['visudo', '-cf', str(out)], capture_output=True, text=True)
if v.returncode == 0: ok('visudo -cf accepts the sudoers text')
elif 'not found' in v.stderr or v.returncode == 127: print('SKIP visudo -cf (not available): ' + v.stderr)
else: bad('visudo -cf: ' + v.stdout + v.stderr)
sys.exit(1 if fails else 0)
PY
rc=$?
[[ $rc -eq 0 ]] && echo "PASS" || echo "FAILED"
exit $rc
