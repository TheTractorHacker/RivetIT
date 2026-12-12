<?php

/*
 * IT-RT2 (IT-DATA-1) / IT-RT3: rename uploads that still carry the old guessable names.
 *
 * Before IT-DATA-1 an upload was named md5(content) + two random base64url characters (12 bits), and uploads/tickets/ and uploads/clients/ are
 * served statically, so anyone who holds a file's exact bytes can compute the URL. New uploads are random 128-bit names; this renames the
 * files already on disk.
 *
 * What names a file, and is rewritten together with the rename:
 *   ticket_attachments  uploads/tickets/<ticket id>/<name>
 *   files               uploads/clients/<client id>/<name>  (and its thumbnail_ / preview_ copies)
 *   assets / contacts / locations / racks  their *_photo column, uploads/clients/<client id>/<name>
 *   ticket text         tickets.ticket_details and ticket_replies.ticket_reply (an inline image or pasted link, also a TinyMCE image that
 *                       has no attachment row): the reference is rewritten in the same transaction as the rename
 * Several rows that name the same file share ONE rename and are all updated. A reference in text is matched by its folder, so the same bytes
 * uploaded to two tickets (same legacy name in two folders) never rewrite each other's links. Every skipped file is reported with the reason:
 * missing file, a row without an owner, a target that already exists, a text reference to another ticket's folder (never rewritten), a failed update (the rename is undone), and a legacy-named file that
 * nothing references. Each file is renamed together with its database updates (a failure undoes that file only).
 * Dry run unless $apply is true. Old URLs stop working (the point), so tell people before running it.
 */

/** The legacy upload name: md5 hex + two base64url characters + extension. */
const RIVET_LEGACY_UPLOAD_NAME_RE = '[0-9a-f]{32}[A-Za-z0-9_-]{2}[.][A-Za-z0-9]{1,10}';

/** @return array{renamed:int, skipped:list<string>, planned:list<string>, mapping:list<string>} */
function rivetRenameLegacyUploads(\mysqli $db, string $uploadsDir, bool $apply): array
{
    $uploadsDir = rtrim($uploadsDir, '/');
    $out = ['renamed' => 0, 'skipped' => [], 'planned' => [], 'mapping' => []];
    $legacy = '/^' . RIVET_LEGACY_UPLOAD_NAME_RE . '$/';

    // ---- 1. rows that name a file: group by (folder, owner, old name)
    $jobs = [
        ['ticket_attachments', 'ticket_attachment_id', 'ticket_attachment_reference_name', 'ticket_attachment_ticket_id', 'tickets', []],
        ['files', 'file_id', 'file_reference_name', 'file_client_id', 'clients', ['thumbnail_', 'preview_']],
        ['assets', 'asset_id', 'asset_photo', 'asset_client_id', 'clients', []],
        ['contacts', 'contact_id', 'contact_photo', 'contact_client_id', 'clients', []],
        ['locations', 'location_id', 'location_photo', 'location_client_id', 'clients', []],
        ['racks', 'rack_id', 'rack_photo', 'rack_client_id', 'clients', []],
    ];
    /** @var array<string,array{folder:string,owner:int,old:string,ext:string,prefixes:list<string>,rows:list<array{string,string,string,int}>}> $groups */
    $groups = [];
    foreach ($jobs as [$table, $idCol, $refCol, $ownerCol, $folder, $prefixes]) {
        $res = $db->query("SELECT `$idCol` AS id, `$refCol` AS ref, `$ownerCol` AS owner FROM `$table` WHERE `$refCol` REGEXP '^" . RIVET_LEGACY_UPLOAD_NAME_RE . "$'");
        while ($res && ($row = $res->fetch_assoc())) {
            $old = (string) $row['ref'];
            $owner = (int) $row['owner'];
            $label = "$table#{$row['id']} $old";
            if (preg_match($legacy, $old) !== 1) {
                continue;
            }
            if ($owner <= 0) {
                $out['skipped'][] = "$label: skipped, the row has no owner ($ownerCol = 0), so its folder is unknown";
                continue;
            }
            $key = "$folder/$owner/$old";
            $groups[$key] ??= ['folder' => $folder, 'owner' => $owner, 'old' => $old, 'ext' => substr($old, strrpos($old, '.') + 1), 'prefixes' => [], 'rows' => []];
            $groups[$key]['prefixes'] = array_values(array_unique(array_merge($groups[$key]['prefixes'], $prefixes)));
            $groups[$key]['rows'][] = [$table, $idCol, $refCol, (int) $row['id']];
        }
    }

    // ---- 2. text that names a ticket file: ONE pass over the text columns (no LIKE scan per row)
    // textIndex["tickets/<ticket id>/<name>"] = [table#id => [table, idCol, textCol, id]]; the ticket id is the one in the path, else the row's own ticket
    $textIndex = [];
    // IT-RT4: a link may also name a client file (uploads/clients/<client id>/<name>); a bare name is a ticket attachment of that ticket
    $pattern = '~(?<![0-9A-Za-z_-])(?:uploads/(tickets|clients)/(\d+)/)?(' . RIVET_LEGACY_UPLOAD_NAME_RE . ')~';
    foreach ([['ticket_replies', 'ticket_reply_id', 'ticket_reply', 'ticket_reply_ticket_id'], ['tickets', 'ticket_id', 'ticket_details', 'ticket_id']] as [$t, $idCol, $col, $ticketCol]) {
        // IT-RT5: the owning ticket's client (department), so a clients/<id> link is only rewritten inside that client's own tickets
        $res = $db->query("SELECT `$idCol` AS id, `$ticketCol` AS tid, `$col` AS body, (SELECT tk.ticket_client_id FROM tickets tk WHERE tk.ticket_id = `$t`.`$ticketCol`) AS cid FROM `$t` WHERE `$col` REGEXP '" . RIVET_LEGACY_UPLOAD_NAME_RE . "'");
        while ($res && ($row = $res->fetch_assoc())) {
            if (preg_match_all($pattern, (string) $row['body'], $mm, PREG_SET_ORDER) < 1) {
                continue;
            }
            foreach ($mm as $hit) {
                $folder = ($hit[1] ?? '') !== '' ? $hit[1] : 'tickets';
                $name = $hit[3];
                $owner = ($hit[2] ?? '') !== '' ? (int) $hit[2] : (int) $row['tid'];
                if ($folder === 'clients') {
                    if ((int) ($row['cid'] ?? 0) !== $owner) {
                        // IT-RT5: another client's/department's file named in this ticket: rewriting would hand its new URL to this ticket's readers
                        $out['skipped'][] = "$t#{$row['id']} (ticket {$row['tid']}) names clients/$owner/$name: cross-client reference, not rewritten - review by hand";
                        continue;
                    }
                    // a client file is rewritten in place wherever it is linked from; a link to a client file no row names is reported
                    if (isset($groups["clients/$owner/$name"])) {
                        $textIndex["clients/$owner/$name"][$t . '#' . $row['id']] = [$t, $idCol, $col, (int) $row['id']];
                    } else {
                        $out['skipped'][] = "$t#{$row['id']} names clients/$owner/$name: no file row names it, not rewritten - review by hand";
                    }
                    continue;
                }
                if ($owner !== (int) $row['tid']) {
                    // IT-RT3: text of ticket A that names ticket B's folder is never rewritten (it is not this ticket's own file): report it
                    $out['skipped'][] = "$t#{$row['id']} (ticket {$row['tid']}) names tickets/$owner/$name: cross-ticket reference, not rewritten - review by hand";
                    continue;
                }
                $textIndex["tickets/$owner/$name"][$t . '#' . $row['id']] = [$t, $idCol, $col, (int) $row['id']];
            }
        }
    }
    // a text reference to a file that has no row at all (a TinyMCE note image): it still gets renamed, with its references
    foreach ($textIndex as $key => $refs) {
        if (isset($groups[$key]) || preg_match('~^tickets/(\d+)/(' . RIVET_LEGACY_UPLOAD_NAME_RE . ')$~', $key, $m) !== 1) {
            continue;
        }
        if ((int) $m[1] > 0 && is_file("$uploadsDir/$key")) {
            $groups[$key] = ['folder' => 'tickets', 'owner' => (int) $m[1], 'old' => $m[2], 'ext' => substr($m[2], strrpos($m[2], '.') + 1), 'prefixes' => [], 'rows' => []];
        }
    }

    // ---- 3. rename each group once
    foreach ($groups as $key => $g) {
        $dir = "$uploadsDir/{$g['folder']}/{$g['owner']}";
        $old = $g['old'];
        $label = "{$g['folder']}/{$g['owner']}/$old";
        $texts = array_values($textIndex[$key] ?? []);
        if (!is_file("$dir/$old") || is_link("$dir/$old")) {
            $out['skipped'][] = "$label: file not found (" . count($g['rows']) . ' row(s) left as they were)';
            continue;
        }
        $new = bin2hex(random_bytes(16)) . '.' . $g['ext'];
        $pairs = [["$dir/$old", "$dir/$new"]];
        foreach ($g['prefixes'] as $pre) {
            if (is_file("$dir/$pre$old") && !is_link("$dir/$pre$old")) {
                $pairs[] = ["$dir/$pre$old", "$dir/$pre$new"];
            }
        }
        $note = count($g['rows']) . ' row(s)' . (count($texts) ? ', ' . count($texts) . ' text reference(s)' : '') . (count($g['rows']) > 1 ? ', shared by several rows' : '');
        if (!$apply) {
            $out['planned'][] = "$label ($note; a new random name is chosen on --apply)";
            continue;
        }
        $done = [];
        $ok = true;
        foreach ($pairs as [$from, $to]) {
            if (file_exists($to) || !@rename($from, $to)) {
                $ok = false;
                break;
            }
            $done[] = [$from, $to];
        }
        if ($ok) {
            $ok = rivetLegacyRenameUpdateDb($db, $g, $new, $texts);
        }
        if (!$ok) {
            foreach (array_reverse($done) as [$from, $to]) {
                @rename($to, $from);
            }
            $out['skipped'][] = "$label: could not be renamed (left as it was)";
            continue;
        }
        $out['renamed']++;
        $out['mapping'][] = "$label -> {$g['folder']}/{$g['owner']}/$new";
    }

    // ---- 4. legacy-named files that nothing references: report, never touch
    foreach (['tickets', 'clients'] as $folder) {
        foreach (glob("$uploadsDir/$folder/*", GLOB_ONLYDIR) ?: [] as $d) {
            $owner = (int) basename($d);
            foreach (scandir($d) ?: [] as $f) {
                $base = (string) preg_replace('/^(thumbnail_|preview_)/', '', $f);
                if (preg_match($legacy, $base) !== 1 || is_link("$d/$f") || isset($groups["$folder/$owner/$base"])) {
                    continue;
                }
                $out['skipped'][] = "$folder/$owner/$f: legacy name, but no row or ticket text names it (left in place)";
            }
        }
    }

    return $out;
}

/**
 * Point every row and text reference of one renamed file at its new name, in one transaction. The rows must each still hold the old name
 * (a concurrent change makes this fail and the caller moves the file back).
 *
 * @param array{folder:string,owner:int,old:string,rows:list<array{string,string,string,int}>} $g
 * @param list<array{string,string,string,int}> $texts [table, idCol, textCol, id]
 */
function rivetLegacyRenameUpdateDb(\mysqli $db, array $g, string $new, array $texts): bool
{
    $old = $g['old'];
    $db->begin_transaction();
    try {
        foreach ($g['rows'] as [$table, $idCol, $refCol, $id]) {
            $stmt = $db->prepare("UPDATE `$table` SET `$refCol` = ? WHERE `$idCol` = ? AND `$refCol` = ?");
            $stmt->bind_param('sis', $new, $id, $old);
            if (!$stmt->execute() || $stmt->affected_rows !== 1) {
                throw new \RuntimeException('row update failed');
            }
        }
        // a bare name in a ticket's own text belongs to that ticket's folder; a path names its folder: only this folder's links are rewritten
        $pathRe = '~(?<![0-9A-Za-z_-])(uploads/(tickets|clients)/(\d+)/)?' . preg_quote($old, '~') . '(?![0-9A-Za-z_-])~';
        foreach ($texts as [$t, $idCol, $col, $id]) {
            $tidCol = $t === 'ticket_replies' ? 'ticket_reply_ticket_id' : 'ticket_id';
            $r = $db->query("SELECT `$col` AS body, `$tidCol` AS tid, (SELECT tk.ticket_client_id FROM tickets tk WHERE tk.ticket_id = `$t`.`$tidCol`) AS cid FROM `$t` WHERE `$idCol` = $id FOR UPDATE");
            $row = $r ? $r->fetch_assoc() : null;
            if (!$row) {
                continue;
            }
            $tid = (int) $row['tid'];
            $cid = (int) ($row['cid'] ?? 0);
            $body = (string) preg_replace_callback($pathRe, static function (array $m) use ($g, $new, $tid, $cid): string {
                if (($m[1] ?? '') === '') {
                    // a bare name is the ticket's own attachment: never a client file
                    return ($g['folder'] === 'tickets' && $tid === $g['owner']) ? $new : $m[0];
                }
                $same = $m[2] === $g['folder'] && (int) $m[3] === $g['owner'];

                // IT-RT5: a clients/<id> link is rewritten only inside a ticket of client <id>
                return ($same && ($g['folder'] === 'clients' ? $cid === $g['owner'] : $tid === $g['owner'])) ? $m[1] . $new : $m[0];
            }, (string) $row['body']);
            if ($body !== (string) $row['body']) {
                $stmt = $db->prepare("UPDATE `$t` SET `$col` = ? WHERE `$idCol` = ?");
                $stmt->bind_param('si', $body, $id);
                if (!$stmt->execute()) {
                    throw new \RuntimeException('text update failed');
                }
            }
        }
        $db->commit();

        return true;
    } catch (\Throwable $e) {
        $db->rollback();

        return false;
    }
}
