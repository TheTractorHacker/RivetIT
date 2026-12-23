#!/usr/bin/env python3
"""deploy/keys.sh: change the encryption key file. Root computes every new file itself; the app (web user) is only asked what it can open."""
import base64, datetime, fcntl, glob, hashlib, json, os, pwd, re, secrets, select, shutil, signal, stat, subprocess, sys, tempfile

KID = re.compile(r'[A-Za-z0-9][A-Za-z0-9_.-]{0,31}\Z')
KEEP = 5


class Stop(Exception):
    pass


def args():
    a = {'keyfile': '/etc/rivetit/keys.json', 'backup-dir': '/var/backups/rivetit/keys', 'fresh': False, 'no-activate': False, 'force': False}
    rest = []
    for x in sys.argv[1:]:
        if x.startswith('--') and '=' in x:
            k, v = x[2:].split('=', 1)
            if k not in ('app-dir', 'web-user', 'keyfile', 'backup-dir', 'from', 'fingerprint'):
                raise Stop('Unknown option --%s.' % k)
            a[k] = v
        elif x in ('--fresh', '--no-activate', '--force'):
            a[x[2:]] = True
        elif x.startswith('-'):
            raise Stop('Unknown option %s.' % x)
        else:
            rest.append(x)
    cmd = rest[0] if rest else ''
    want = {'status': 0, 'generate': 0, 'add-key': 0, 'set-active': 1, 'retire': 1, 'secure-folder': 0, 'restore-key': 1}
    if cmd not in want or len(rest) != 1 + want[cmd]:
        raise Stop('Commands: status, generate [--fresh], add-key [--no-activate], set-active <kid>, retire <kid> [--force], restore-key <kid> --from=<older copy>, secure-folder. See --help.')
    if (cmd == 'restore-key') != bool(a.get('from')) or (a.get('fingerprint') and cmd != 'restore-key'):
        raise Stop('--from=<older copy of the key file> goes with restore-key, and restore-key needs it.')
    a['cmd'], a['kid'] = cmd, (rest[1] if len(rest) > 1 else None)
    a['root'] = os.geteuid() == 0
    return a


def key_bytes(entry):
    enc = entry.get('key') if isinstance(entry, dict) else entry
    if not isinstance(enc, str):
        raise Stop('A key in the file is not a string.')
    enc = enc.strip()
    if re.fullmatch(r'[0-9a-fA-F]{64}', enc):
        return bytes.fromhex(enc)
    if enc.startswith('base64:'):
        try:
            return base64.b64decode(enc[7:], validate=True)
        except ValueError:
            pass
    raise Stop('A key in the file is neither 64 hex characters nor base64.')


def parse(data, need_active=True):
    """The same rules as RivetCore\\Crypto\\KeyRing: ids, 32 bytes, not trivial, no two the same, the active one exists."""
    try:
        d = json.loads(data.decode('utf-8'))
        keys = d['keys']
        assert isinstance(keys, dict) and keys
    except (ValueError, KeyError, TypeError, AssertionError):
        raise Stop('The key file is not a key ring (JSON with a "keys" object).')
    seen = set()
    for kid, entry in keys.items():
        raw = key_bytes(entry)
        if not KID.match(kid) or len(raw) != 32 or len(set(raw)) < 8 or raw in seen:
            raise Stop('The key file holds an unusable key id or key: %r.' % kid[:40])
        seen.add(raw)
    if need_active and d.get('active') is not None and d.get('active') not in keys:
        raise Stop('The active key id in the key file is not in the file.')
    return d


def encode(d):
    return (json.dumps(d, indent=4) + '\n').encode()


def fingerprint(entry):
    return hashlib.sha256(b'rivetit-settings-key-fingerprint|v1|' + key_bytes(entry).hex().encode()).hexdigest()[:16]


def read_file(path):
    fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    with os.fdopen(fd, 'rb') as f:
        if not stat.S_ISREG(os.fstat(f.fileno()).st_mode):
            raise Stop('%s is not a regular file.' % path)
        data = f.read(65537)
    if len(data) > 65536:
        raise Stop('%s is too large to be a key file.' % path)
    return data


def sync_dir(path):
    fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def put(path, data, mode, gid):
    """Complete new file in the same folder, synced, owner and mode set, then renamed over the old one."""
    folder = os.path.dirname(path)
    fd, tmp = tempfile.mkstemp(prefix='.keys.', dir=folder)
    try:
        with os.fdopen(fd, 'wb') as f:
            if gid is not None:
                os.fchown(f.fileno(), 0, gid)
            os.fchmod(f.fileno(), mode)
            f.write(data)
            f.flush()
            os.fsync(f.fileno())
        os.rename(tmp, path)
        tmp = None
        sync_dir(folder)
    finally:
        if tmp is not None:
            os.unlink(tmp)
    if read_file(path) != data:
        raise Stop('%s does not read back as written.' % path)


def real_key(path):
    """The path with its folder resolved: what is checked is what is used."""
    return os.path.join(os.path.realpath(os.path.dirname(path)), os.path.basename(path))


def take_lock(folder):
    """One key change at a time. Never waits: not for another run, and not on a pipe put in the lock's place."""
    lockfile = os.path.join(folder, '.keys.lock')
    try:
        fd = os.open(lockfile, os.O_WRONLY | os.O_CREAT | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600)
    except OSError as e:
        raise Stop('%s cannot be used as the lock file (%s). Remove it as root.' % (lockfile, e.strerror))
    if not stat.S_ISREG(os.fstat(fd).st_mode):
        raise Stop('%s is not a plain file. Remove it as root.' % lockfile)
    try:
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except OSError:
        raise Stop('Another key change is running.')
    return fd


def folder_of(a):
    """The key file's folder: only root may be able to change it, or root's writes there could be redirected.
    Returns the folder that was checked, and points --keyfile into it."""
    path = a['keyfile']
    if not os.path.isabs(path) or os.path.islink(path):
        raise Stop('--keyfile must be an absolute path to a file, not a link.')
    folder = os.path.dirname(path)
    make = not os.path.lexists(folder)
    if make and a['cmd'] != 'generate':
        raise Stop('%s does not exist. Run generate first.' % folder)
    if a['root']:
        own = os.path.realpath(os.path.dirname(folder) if make else folder)
        p = own
        while True:
            s = os.stat(p)
            # a sticky world-writable folder is tolerable above the key folder, never as the key folder or the one it is made in
            if s.st_uid != 0 or (s.st_mode & 0o022 and (p == own or not s.st_mode & stat.S_ISVTX)):
                extra = '' if path == '/etc/rivetit/keys.json' else ' --keyfile=%s' % path
                how = ('Run this first:\n  sudo %s/keys.sh --app-dir=%s%s secure-folder\n'
                       'The key panel in the app then shows the keys but cannot change them; use this tool for that.'
                       % (os.path.dirname(os.path.dirname(os.path.abspath(__file__))), a['app-dir'], extra)
                       if p == own and not make and not s.st_mode & stat.S_ISVTX and os.path.isfile(path)
                       else 'Keep the key file in a folder of its own under /etc that root alone can change.')
                raise Stop('%s can be changed by an account other than root, so the key file cannot be written safely. %s' % (p, how))
            if p == '/':
                break
            p = os.path.dirname(p)
    a['keyfile'] = path = os.path.join(os.path.realpath(os.path.dirname(folder)), os.path.basename(folder), os.path.basename(path)) if make else real_key(path)
    folder = os.path.dirname(path)
    if make:
        os.mkdir(folder, 0o755)
        fd = os.open(folder, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
        try:
            os.fchmod(fd, 0o755)
        finally:
            os.close(fd)
    return folder


SHARED = ('/', '/etc', '/tmp', '/var', '/var/tmp', '/var/www', '/var/lib', '/home', '/root', '/srv', '/opt', '/usr', '/usr/local')


def secure_folder(a):
    """Make the key file's folder root's alone. Nothing that already has a name there is changed or followed: the folder is locked through its
    own handle first, then the key file is written anew (a new file, root's) from its checked contents and renamed into place."""
    path = a['keyfile']
    if not os.path.isabs(path) or os.path.islink(path):
        raise Stop('--keyfile must be an absolute path to a file, not a link.')
    folder = os.path.realpath(os.path.dirname(path))
    app = os.path.realpath(a['app-dir'])
    if not os.path.isdir(folder) or folder in SHARED or folder == app or folder.startswith(app + os.sep) or os.stat(folder).st_mode & stat.S_ISVTX:
        raise Stop('%s is not a folder of the key file alone; keep the key file in a folder under /etc. Nothing was changed.' % folder)
    a['keyfile'] = path = os.path.join(folder, os.path.basename(path))
    me = os.geteuid()
    web = pwd.getpwnam(a['web-user']) if a['root'] else None
    if a['root']:
        p = os.path.dirname(folder)
        while True:
            s = os.stat(p)
            if s.st_uid != 0 or s.st_mode & 0o022:
                raise Stop('%s above the key folder can be changed by an account other than root; keep the key file in a folder under /etc.' % p)
            if p == '/':
                break
            p = os.path.dirname(p)
    allowed = {me, web.pw_uid} if web else {me}

    def plain_key(changed):
        """The key file's contents, only if it is a plain, valid key file."""
        if not os.path.lexists(path):
            raise Stop('There is no key file at %s, so there is nothing to protect. %s' % (path, changed))
        s = os.lstat(path)
        if not stat.S_ISREG(s.st_mode) or s.st_nlink != 1 or s.st_uid not in allowed:
            raise Stop('%s is not a plain key file (a link, a second name or another owner). %s Check it, and put the key file there from your '
                       'copy off the server.' % (path, changed))
        data = read_file(path)
        parse(data)
        return s, data

    plain_key('Nothing was changed.')   # before any owner or mode changes: only a folder that holds a key file is taken over
    fd = os.open(folder, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        if a['root']:
            os.fchown(fd, 0, 0)
        os.fchmod(fd, 0o755)
    finally:
        os.close(fd)
    lockfile = os.path.join(folder, '.keys.lock')
    if os.path.lexists(lockfile):
        st = os.lstat(lockfile)
        if not stat.S_ISREG(st.st_mode) or st.st_nlink != 1 or st.st_uid != me:
            os.unlink(lockfile)
    lock = take_lock(folder)
    print('%s now belongs to root alone.' % folder)
    st, data = plain_key('The key file was left as it is.')
    print('The file as it was is kept in %s' % keep_old(a, data))
    gid = None
    if web:
        gid = st.st_gid if st.st_uid == 0 and st.st_gid != 0 else web.pw_gid
    put(path, data, 0o640, gid)
    print('%s was written anew (root, readable by the web server), with the same keys.' % path)
    status(a, data)
    others = sorted(n for n in os.listdir(folder) if os.lstat(os.path.join(folder, n)).st_uid != me)
    if others:
        print('Also in %s and not owned by root, left as they are (check them): %s' % (folder, ', '.join(repr(n) for n in others)))


def run_apart(cmd, cwd, feed=None):
    """A command for the web user, in a session of its own (it gets no terminal of root's); the whole group goes when it is stopped."""
    with subprocess.Popen(cmd, stdin=subprocess.DEVNULL if feed is None else subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL, cwd=cwd, start_new_session=True,
                          env={'PATH': os.environ.get('PATH', '/usr/sbin:/usr/bin:/sbin:/bin'), 'LANG': 'C'}) as p:
        try:
            out, _ = p.communicate(feed, timeout=300)
        except BaseException:
            try:
                os.killpg(p.pid, signal.SIGKILL)
            except OSError:
                pass
            raise
    return p.returncode, out


def as_web(a, script, args, feed=None):
    """One of this tool's own scripts, run by the web user on the app. Its output, or None."""
    cmd = ['php', os.path.join(os.path.dirname(os.path.abspath(__file__)), script), a['app-dir']] + args
    if a['root']:
        cmd = ['runuser', '-u', a['web-user'], '--', 'sh', '-c', 'umask 022; exec "$@"', 'sh'] + cmd
    try:
        code, stdout = run_apart(cmd, '/', feed)
    except (OSError, subprocess.TimeoutExpired):
        return None
    return stdout[:2_000_000].decode('ascii', 'replace').splitlines() if code == 0 else None


def check(a, keyfile=None):
    """Ask the app, as the web user, what it can open. Its answer is text; nothing of it goes into the key file except (generate) its own config.php key."""
    lines = as_web(a, 'key_check.php', [keyfile] if keyfile else [])
    if not lines or lines[-1] != 'DONE':
        return None
    out = {'open': {}, 'use': {}, 'seal': None, 'source': None, 'path': None, 'legacy': '', 'vault': None}
    for line in lines:
        w = line.split(' ')
        if w[0] == 'OPEN' and len(w) == 4:
            out['open'][(w[1], w[2])] = w[3]
        elif w[0] == 'USE' and len(w) == 4 and w[2].isdigit():
            out['use'].setdefault(w[1], {})[re.sub(r'[^A-Za-z0-9_.:-]', '?', w[3])[:80]] = int(w[2])
        elif w[0] in ('SEAL', 'SOURCE', 'PATH', 'LEGACY', 'VAULT') and len(w) >= 2:
            out[w[0].lower()] = line[len(w[0]) + 1:]
    return out


def proves(a, before, after, ignore_kid=None):
    if after is None or after['source'] != 'file' or (after['seal'] != 'ok'):
        return 'the app cannot use the new key file'
    lost = [s for s, label in before['open'].items() if s not in after['open'] and label != 'v3:%s' % ignore_kid]
    if lost:
        return 'the app can no longer open %d stored secret(s), for example in %s' % (len(lost), re.sub(r'[^A-Za-z0-9_.]', '?', lost[0][0])[:80])
    return None


def check_copy(a, data, gid):
    """The same question with a copy of the new file, which is what the administrator keeps off the server."""
    for old in glob.glob(os.path.join(tempfile.gettempdir(), 'rivetit-keycheck-*')):
        if os.lstat(old).st_uid == os.geteuid():
            shutil.rmtree(old, ignore_errors=True)
    d = tempfile.mkdtemp(prefix='rivetit-keycheck-')
    try:
        os.chmod(d, 0o711)
        copy = os.path.join(d, 'keys.json')
        put(copy, data, 0o640, gid)
        return check(a, copy)
    finally:
        shutil.rmtree(d, ignore_errors=True)


def keep_old(a, data):
    """Copies are kept per key file: two sites on one server both start with a key called k1."""
    base = a['backup-dir']
    d = os.path.join(base, hashlib.sha256(os.fsencode(a['keyfile'])).hexdigest()[:16])
    for folder in (base, d):
        os.makedirs(folder, mode=0o700, exist_ok=True)
        os.chmod(folder, 0o700)
    put(os.path.join(d, 'key-file-path.txt'), os.fsencode(a['keyfile']) + b'\n', 0o600, None)
    name = os.path.join(d, 'keys-%s-%s.json' % (datetime.datetime.now(datetime.timezone.utc).strftime('%Y%m%d-%H%M%S-%f'), secrets.token_hex(2)))
    put(name, data, 0o600, None)
    prune(a, d)
    return name


def prune(a, d):
    """The newest KEEP copies stay, and for every key (id and key, not the id alone) that is in a copy but no longer in the key file, the newest
    copy that holds it. Only this key file's folder is touched."""
    def held(path):
        try:
            return {(kid, hashlib.sha256(key_bytes(entry)).digest()) for kid, entry in json.loads(read_file(path).decode())['keys'].items()}
        except (OSError, Stop, ValueError, KeyError, TypeError, AttributeError):
            return None
    copies = sorted(glob.glob(os.path.join(glob.escape(d), 'keys-*.json')), reverse=True)
    live = held(a['keyfile'])
    if live is None:
        return
    covered = set()
    for i, path in enumerate(copies):
        have = held(path)
        if have is None:
            continue
        only = have - live - covered
        covered |= have
        if i >= KEEP and not only:
            os.unlink(path)


def older_key(a):
    """The entry to put back, from the older copy, and only after it has shown that it is the right one."""
    kid = a['kid']
    source = os.path.abspath(a['from'])
    try:
        keys = json.loads(read_file(source).decode())['keys']
        if kid not in keys:
            raise Stop('Key "%s" is not in %s. Try another copy. Nothing was changed.' % (kid, source))
        entry = keys[kid]
        raw = key_bytes(entry)
    except (ValueError, KeyError, TypeError):
        raise Stop('%s is not a key file. Nothing was changed.' % source)
    if len(raw) != 32:
        raise Stop('Key "%s" in %s is not a 32 byte key. Nothing was changed.' % (kid, source))
    lines = as_web(a, 'key_probe.php', [kid], raw.hex().encode()) or []
    answer = lines[-1].split() if lines else []
    if len(answer) != 4 or answer[0] != 'TRIED' or answer[2] != 'OPENED' or not (answer[1].isdigit() and answer[3].isdigit()):
        raise Stop('The app could not try the key on the stored values. Nothing was changed.')
    tried, opened = int(answer[1]), int(answer[3])
    if tried and not opened:
        raise Stop('This is not the key: it opens none of the %d values tried that are sealed with "%s". Try another copy. Nothing was changed.' % (tried, kid))
    mine = fingerprint(entry)
    want = a.get('fingerprint')
    if want and want != mine:
        raise Stop('The key in this copy has fingerprint %s, not %s. Nothing was changed.' % (mine, re.sub(r'[^0-9a-f]', '?', want[:16])))
    if not tried and not want:
        raise Stop('No stored value uses "%s", so the key cannot be tried. If you know its fingerprint, add --fingerprint=<it>; this copy has %s. '
                   'Nothing was changed.' % (kid, mine))
    a['proof'] = 'It opened %d of %d stored values tried.' % (opened, tried) if tried else 'Its fingerprint matches.'
    return entry


def change(a, old, before):
    """The new ring, computed here. Existing entries are carried over untouched; only the asked-for change is made."""
    now = datetime.datetime.now(datetime.timezone.utc)
    stamp = now.strftime('%Y-%m-%dT%H:%M:%S+00:00')
    new_kid = 'k%s-%s' % (now.strftime('%Y%m%d'), secrets.token_hex(2))
    cmd, kid = a['cmd'], a['kid']
    if cmd == 'generate':
        legacy = b''
        if not a['fresh']:
            try:
                legacy = base64.b64decode(before['legacy'], validate=True)
            except ValueError:
                raise Stop('The app gave no readable key from config.php.')
        if legacy:
            raw = bytes.fromhex(legacy.decode()) if re.fullmatch(rb'[0-9a-fA-F]{64}', legacy) else hashlib.sha256(legacy).digest()
            new_kid = 'k1'
        else:
            raw = secrets.token_bytes(32)
        return {'version': 1, 'active': new_kid, 'keys': {new_kid: {'key': raw.hex(), 'created': stamp}}}, new_kid
    d = dict(old, keys=dict(old['keys']))
    if cmd == 'restore-key':
        if d.get('active') not in (None, kid) and d.get('active') not in d['keys']:
            raise Stop('The active key "%s" is missing too: restore that one first.' % re.sub(r'[^A-Za-z0-9_.-]', '?', str(d.get('active'))[:32]))
        d['keys'][kid] = older_key(a)
        return d, kid
    if cmd == 'add-key':
        if new_kid in d['keys']:
            raise Stop('Could not pick a free key id; run it again.')
        d['keys'][new_kid] = {'key': secrets.token_hex(32), 'created': stamp}
        if not a['no-activate']:
            d['active'] = new_kid
        return d, new_kid
    if kid not in d['keys']:
        raise Stop('There is no key "%s" in the file.' % kid)
    if cmd == 'set-active':
        d['active'] = kid
        return d, kid
    if kid == d.get('active'):
        raise Stop('The active key cannot be retired; make another key active and move the values first.')
    if before['vault'] is None:
        raise Stop('The app could not say which key the credential vault\'s data key is on, so nothing is retired.')
    if before['vault'] == kid:   # --force does not reach past this
        raise Stop('The credential vault\'s data key is on key "%s". Run scripts/rewrap_cli.php until it moves nothing, then retire it.' % kid)
    kinds = before['use'].get(kid, {})
    uses = sum(kinds.values())
    where = ', '.join('%s: %d' % (name, n) for name, n in sorted(kinds.items()))
    if uses and not a['force']:
        raise Stop('%d stored value(s) still use key "%s" (%s). Run scripts/rewrap_cli.php until it moves nothing, then retire it.' % (uses, kid, where))
    if uses:
        print('--force: %d stored value(s) still use key "%s" (%s). Without the key they cannot be opened.' % (uses, kid, where))
    print('Removing key "%s". An old database dump still needs it: keep a copy of the key file as long as your oldest backup.' % kid)
    print('Type the key id to remove it: ', end='', flush=True)
    # the lock is held while this waits, so it does not wait for ever
    if not select.select([sys.stdin], [], [], 120)[0] or sys.stdin.readline().strip() != kid:
        raise Stop('Not confirmed. Nothing was changed.')
    del d['keys'][kid]
    return d, kid


def status(a, data):
    d = parse(data)
    print('Key file: %s' % a['keyfile'])
    for kid, entry in d['keys'].items():
        created = entry.get('created') if isinstance(entry, dict) else None
        if not (isinstance(created, str) and re.fullmatch(r'[0-9T:+.Z -]{1,40}', created)):
            created = None
        print('  %-20s fingerprint %s  created %s%s' % (kid, fingerprint(entry), created or 'unknown', '  ACTIVE' if kid == d.get('active') else ''))


def run():
    a = args()
    path = a['keyfile']
    if a['cmd'] == 'status':
        if not os.path.exists(path):
            raise Stop('There is no key file at %s.' % path)
        status(a, read_file(path))
        return
    if a['cmd'] == 'secure-folder':
        secure_folder(a)
        return
    folder = folder_of(a)
    path = a['keyfile']
    gid = None
    if a['root']:
        gid = pwd.getpwnam(a['web-user']).pw_gid
    if a['root'] and run_apart(['runuser', '-u', a['web-user'], '--', 'test', '-x', folder], '/')[0] != 0:
        raise Stop('The web server cannot enter %s, so the app could not read a key file there. As root: chmod 755 %s' % (folder, folder))
    lock = take_lock(folder)
    exists = os.path.lexists(path)
    if a['cmd'] == 'generate' and exists:
        raise Stop('%s already exists; generate never replaces it.' % path)
    if a['cmd'] != 'generate' and not exists:
        raise Stop('There is no key file at %s. Run generate first.' % path)
    old_data = read_file(path) if exists else None
    restoring = a['cmd'] == 'restore-key'
    old = parse(old_data, need_active=not restoring) if exists else None
    if restoring:
        if not KID.match(a['kid']):
            raise Stop('That is not a key id.')
        if a['kid'] in old['keys']:
            print('Key "%s" is already in %s. Nothing to do.' % (a['kid'], path))
            return

    before = check(a)
    if before is None:
        raise Stop('The app could not be asked what it can open (database down, or the app does not start). Nothing was changed.')
    if real_key(before['path'] or '') != path and '--keyfile' not in ' '.join(sys.argv):
        raise Stop('This app uses the key file %r. Pass --keyfile= with that path.' % before['path'])
    new, kid = change(a, old, before)
    data = encode(new)
    parse(data)
    if old is not None:
        for k, entry in old['keys'].items():
            if not (a['cmd'] == 'retire' and k == a['kid']) and new['keys'].get(k) != entry:
                raise Stop('Internal check failed: an existing key would change. Nothing was changed.')
        kept = keep_old(a, old_data)
        print('The file as it was is kept in %s' % kept)

    def put_back():
        for s in (signal.SIGINT, signal.SIGTERM, signal.SIGHUP):
            signal.signal(s, signal.SIG_IGN)
        if old_data is None:
            if os.path.exists(path) and read_file(path) == data:
                os.unlink(path)
        else:
            put(path, old_data, 0o640, keep_gid)

    keep_gid = gid
    if a['root'] and exists and os.stat(path).st_uid == 0 and os.stat(path).st_gid != 0:
        keep_gid = os.stat(path).st_gid
    done = False
    try:
        put(path, data, 0o640, keep_gid)
        ignore = a['kid'] if a['cmd'] == 'retire' else None
        problem = proves(a, before, check(a), ignore)
        if problem is None:
            problem = proves(a, before, check_copy(a, data, gid), ignore)
        if problem is not None:
            raise Stop('%s. The previous state was put back.' % (problem[0].upper() + problem[1:]))
        done = True
    finally:
        if not done:
            try:
                put_back()
            except (OSError, Stop) as e:
                raise Stop('The change failed AND the previous key file could not be put back (%s). %s now holds the changed file. %s'
                           % (e, path, 'Copy %s over it as root.' % kept if old_data is not None else 'Remove it as root.'))

    what = {'generate': 'Created', 'add-key': 'Added key %s to' % kid, 'set-active': 'Made %s active in' % kid, 'retire': 'Removed key %s from' % kid,
            'restore-key': 'Put key %s back into' % kid}[a['cmd']]
    print('%s %s.' % (what, path))
    if restoring:
        print(a['proof'])
    status(a, data)
    n = len(before['open'])
    print('Checked (a sample, up to 5 of each kind): the app opens the %d stored secret(s) it opened before, with the file and with a copy of it.' % n if n
          else 'Checked: the app sealed and opened a test value with the file and with a copy of it%s.' % ('' if restoring else '; no stored secret to open yet'))
    print('\nSAVE A COPY OF %s OFF THIS SERVER NOW. Without it the stored secrets in a backup cannot be opened.' % path)
    print('It is as secret as the passwords it protects: move it over an encrypted connection only.')
    if a['cmd'] == 'add-key':
        print('Then move the stored values: sudo -u %s php %s/scripts/rewrap_cli.php' % (a['web-user'] or '<web user>', a['app-dir']))
    if restoring:
        print('Now check that every value opens: sudo -u %s php %s/scripts/rewrap_cli.php --dry-run must report 0 failed.'
              % (a['web-user'] or '<web user>', a['app-dir']))
    if a['cmd'] == 'retire':
        print('If other sites on this server share this file, only this one was checked.')


def interrupted(signum, frame):
    raise KeyboardInterrupt


for s in (signal.SIGTERM, signal.SIGHUP):
    signal.signal(s, interrupted)
try:
    run()
except Stop as e:
    print('Error: %s' % e, file=sys.stderr)
    sys.exit(1)
except OSError as e:
    print('Error: %s: %s. The key file is as it was.' % (e.filename or 'write', e.strerror), file=sys.stderr)
    sys.exit(1)
except KeyboardInterrupt:
    print('Stopped. The key file is as it was.', file=sys.stderr)
    sys.exit(130)
