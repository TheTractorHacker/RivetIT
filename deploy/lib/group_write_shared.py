# Used by deploy/lib/common.sh and includes/release_channel.php. Reads NUL-separated paths that have the group write bit and prints the
# first one where that bit lets someone other than argv[1] (the owner) or root write; nothing when none does.
# It counts when the group has another member (listed, or through their primary group), when a second group has the same id, when a
# running process or a service configuration gives another account the group, when the entry carries a POSIX ACL (the group bits then
# show only the mask), or when any of that cannot be checked.
import glob, grp, os, pwd, re, sys

owner = sys.argv[1]
allowed = {owner, "root"}


def configured(names):
    """A PHP-FPM pool or systemd service that runs another account with one of these groups."""
    for conf in glob.glob("/etc/php/*/fpm/pool.d/*.conf") + glob.glob("/opt/*/etc/php-fpm.d/*.conf"):
        user = group = ""
        for line in open(conf, errors="replace").read().splitlines() + ["[end]"]:
            if line.startswith("["):
                if group in names and user not in allowed:
                    return True
                user = group = ""
            m = re.match(r"\s*(user|group)\s*=\s*\"?([^\s\";]+)", line)
            if m and m.group(1) == "user":
                user = m.group(2)
            elif m:
                group = m.group(2)
    units = []
    for d in ("/etc/systemd/system", "/run/systemd/system", "/usr/lib/systemd/system"):
        units += glob.glob(d + "/*.service") + glob.glob(d + "/*.service.d/*.conf")
    for unit in units:
        if not os.path.isfile(unit):
            continue
        text = open(unit, errors="replace").read()
        user = re.findall(r"^\s*User\s*=\s*(\S+)", text, re.M)
        groups = []
        for value in re.findall(r"^\s*(?:Group|SupplementaryGroups)\s*=\s*(.*)$", text, re.M):
            groups += value.split()
        if names & set(groups) and (not user or user[-1] not in allowed):
            # a drop-in without User= belongs to a unit we do not resolve: counted
            return True
    return False


def running(gid):
    uids = {0, pwd.getpwnam(owner).pw_uid}
    for status in glob.glob("/proc/[0-9]*/status"):
        try:
            text = open(status, errors="replace").read()
        except (FileNotFoundError, ProcessLookupError):
            continue
        ids = dict(re.findall(r"^(Uid|Gid|Groups):[ \t]*(.*)$", text, re.M))
        groups = ids.get("Gid", "").split() + ids.get("Groups", "").split()
        if str(gid) in groups and int(ids["Uid"].split()[1]) not in uids:
            return True
    return False


def others(gid):
    entries = [g for g in grp.getgrall() if g.gr_gid == gid]
    names = {g.gr_name for g in entries} | {grp.getgrgid(gid).gr_name}
    if len(names) > 1:
        return True
    members = set(grp.getgrgid(gid).gr_mem)
    for g in entries:
        members |= set(g.gr_mem)
    members |= {u.pw_name for u in pwd.getpwall() if u.pw_gid == gid}
    return bool(members - allowed) or running(gid) or configured(names | {str(gid)})


def acl(path):
    return any(n.startswith("system.posix_acl_") for n in os.listxattr(path, follow_symlinks=False))


cache = {}
for p in [p for p in sys.stdin.buffer.read().split(b"\0") if p]:
    try:
        gid = os.lstat(p).st_gid
        if gid not in cache:
            cache[gid] = others(gid)
        shared = cache[gid] or acl(p)
    except Exception:
        shared = True
    if shared:
        sys.stdout.buffer.write(p)
        break
