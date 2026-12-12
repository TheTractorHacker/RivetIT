#!/usr/bin/python3 -I
"""Root-owned, schedule-only editor for registered RivetIT cron jobs."""

import hashlib
import json
import os
import pwd
import re
import stat
import sys
import tempfile
from pathlib import Path

CRON_DIR = Path('/etc/cron.d')
CONFIG_DIR = Path('/etc/rivetit')
# Whole-string, ASCII-only grammars (fullmatch: a trailing newline never slips through).
NAME = re.compile(r'[A-Za-z0-9_][A-Za-z0-9_-]{0,63}', re.ASCII)
INSTANCE = re.compile(r'[A-Za-z0-9][A-Za-z0-9-]{0,63}', re.ASCII)
LINE_NUMBER = re.compile(r'[1-9][0-9]{0,5}', re.ASCII)
HASH = re.compile(r'[a-f0-9]{64}', re.ASCII)
SCHEDULE_GRAMMAR = re.compile(r'[0-9*,/-]{1,40}(?: [0-9*,/-]{1,40}){4}', re.ASCII)
MAX_SCHEDULE = 100
WEB_USER = 'www-data'
SAFE_PATH = '/usr/sbin:/usr/bin:/sbin:/bin'
USAGE = 'Usage: rivetit-cron-schedule --check|--set INSTANCE FILE LINE HASH "SCHEDULE"'
FIELD_LIMITS = ((0, 59), (0, 23), (1, 31), (1, 12), (0, 7))
JOB = re.compile(r'^(\s*)((?:\S+\s+){4}\S+)(\s+)(\S+)(\s+)(.+?)(\r?\n?)$')


def fail(message):
    raise ValueError(message)


def root_file(path, owner_uid=0):
    info = path.lstat()
    if not stat.S_ISREG(info.st_mode) or info.st_uid != owner_uid or info.st_mode & 0o022:
        fail('Refusing a cron or configuration file that is not root-owned and protected')
    return info


def validate_schedule(schedule):
    if len(schedule) > MAX_SCHEDULE or not SCHEDULE_GRAMMAR.fullmatch(schedule):
        fail('Enter exactly five cron timing fields separated by single spaces')
    if not schedule.isascii():
        fail('Cron timing fields must use ASCII characters only')
    fields = schedule.split()
    if len(fields) != 5 or schedule != ' '.join(fields):
        fail('Enter exactly five cron timing fields separated by spaces')
    for field, (minimum, maximum) in zip(fields, FIELD_LIMITS):
        for part in field.split(','):
            match = re.fullmatch(r'(\*|[0-9]+|[0-9]+-[0-9]+)(?:/([0-9]+))?', part, re.ASCII)
            if not match:
                fail('Invalid cron timing field')
            base, step = match.groups()
            if step is not None and int(step) == 0:
                fail('Cron step must be greater than zero')
            if base != '*':
                numbers = [int(number) for number in base.split('-')]
                if any(number < minimum or number > maximum for number in numbers):
                    fail('Cron timing value is out of range')
                if len(numbers) == 2 and numbers[0] > numbers[1]:
                    fail('Cron timing range is reversed')
                if step is not None and len(numbers) == 1:
                    fail('Cron steps require * or a range')
    return schedule


def read_registration(config, owner_uid=0):
    """Read a registration without following links; it must be a root-owned, non-group/other-writable regular file."""
    try:
        descriptor = os.open(config, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
    except OSError:
        fail('This installation is not registered for the Cron Manager helper')
    with os.fdopen(descriptor, 'rb') as handle:
        info = os.fstat(handle.fileno())
        if not stat.S_ISREG(info.st_mode) or info.st_uid != owner_uid or info.st_mode & 0o022:
            fail('Refusing a cron or configuration file that is not root-owned and protected')
        if info.st_size > 65536:
            fail('Invalid installation registration')
        return json.loads(handle.read().decode('utf-8'))


def registered_root(instance, config_dir=CONFIG_DIR, owner_uid=0):
    if not INSTANCE.fullmatch(instance):
        fail('Invalid installation name')
    directory = config_dir.lstat()
    if not stat.S_ISDIR(directory.st_mode) or directory.st_uid != owner_uid or directory.st_mode & 0o022:
        fail('Refusing a configuration folder that is not root-owned and protected')
    data = read_registration(config_dir / f'cron-manager-{instance}.json', owner_uid)
    if not isinstance(data, dict) or data.get('instance') != instance:
        fail('Installation registration is missing or does not match; re-run the installer step')
    app_root = data.get('app_root')
    if not isinstance(app_root, str) or not app_root.startswith('/') or Path(app_root).resolve() != Path(app_root):
        fail('Invalid installation registration')
    return app_root


def prepare_change(app_root, filename, line_number, command_hash, schedule, cron_dir=CRON_DIR, owner_uid=0):
    validate_schedule(schedule)
    if not NAME.fullmatch(filename) or not HASH.fullmatch(command_hash):
        fail('Invalid cron job identity')
    if line_number < 1:
        fail('Invalid cron line number')
    path = cron_dir / filename
    info = root_file(path, owner_uid)
    lines = path.read_text(encoding='utf-8').splitlines(keepends=True)
    if line_number > len(lines):
        fail('Cron job has changed; reload the page')
    line = lines[line_number - 1]
    match = JOB.fullmatch(line)
    if not match:
        fail('Cron job has changed; reload the page')
    spaces, old_schedule, between, user, after_user, command, ending = match.groups()
    if user != 'www-data' or hashlib.sha256(command.strip().encode()).hexdigest() != command_hash:
        fail('Cron job has changed; reload the page')
    prefix = re.escape(app_root.rstrip('/') + '/cron/')
    if not re.match(r'^/usr/bin/php(?:[0-9.]+)?\s+' + prefix + r'[A-Za-z0-9_.-]+\.php(?:\s|$)', command):
        fail('Cron job does not belong to this installation')
    lines[line_number - 1] = spaces + schedule + between + user + after_user + command + ending
    return path, info, ''.join(lines), old_schedule


def write_change(path, content, info):
    descriptor, temporary = tempfile.mkstemp(prefix='.rivetit-cron-', dir=path.parent)
    try:
        with os.fdopen(descriptor, 'w', encoding='utf-8') as output:
            output.write(content)
            output.flush()
            os.fchmod(output.fileno(), stat.S_IMODE(info.st_mode))
            os.fsync(output.fileno())
        if path.lstat().st_ino != info.st_ino:
            fail('Cron file changed during update; reload the page')
        os.replace(temporary, path)
        directory = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
        try:
            os.fsync(directory)
        finally:
            os.close(directory)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


def run(argv, config_dir=CONFIG_DIR, cron_dir=CRON_DIR, owner_uid=0):
    """Validate every argument strictly, then check or apply the change. Returns the message to print."""
    if len(argv) != 7 or argv[1] not in ('--check', '--set'):
        fail(USAGE)
    _, action, instance, filename, line, command_hash, schedule = argv
    for value in argv[2:]:
        if value.startswith('-'):
            fail(USAGE)
    if not INSTANCE.fullmatch(instance):
        fail('Invalid installation name')
    if not NAME.fullmatch(filename) or not HASH.fullmatch(command_hash):
        fail('Invalid cron job identity')
    if not LINE_NUMBER.fullmatch(line):
        fail('Invalid cron line number')
    validate_schedule(schedule)
    app_root = registered_root(instance, config_dir, owner_uid)
    path, info, content, old_schedule = prepare_change(
        app_root, filename, int(line), command_hash, schedule, cron_dir, owner_uid
    )
    if action == '--set' and schedule != old_schedule:
        write_change(path, content, info)
    return 'Cron schedule is ready' if action == '--check' else 'Cron schedule saved'


def require_sudo_from_web_user():
    """Run only as root, via sudo, on behalf of the web user. No override exists."""
    if os.geteuid() != 0 or os.getuid() != 0:
        fail('This helper must run as root through sudo')
    try:
        web_uid = pwd.getpwnam(WEB_USER).pw_uid
        caller = int(os.environ.get('SUDO_UID', ''))
    except (KeyError, ValueError):
        fail('This helper must be invoked through sudo by the web user')
    if caller != web_uid:
        fail('This helper must be invoked through sudo by the web user')


def main(argv):
    require_sudo_from_web_user()
    # Nothing from the caller's environment (PATH, PYTHONPATH, LD_*, ...) is trusted.
    os.environ.clear()
    os.environ['PATH'] = SAFE_PATH
    os.umask(0o022)
    print(run(argv))


if __name__ == '__main__':
    try:
        main(sys.argv)
    except (ValueError, OSError, UnicodeError, json.JSONDecodeError) as error:
        print(str(error), file=sys.stderr)
        sys.exit(1)
