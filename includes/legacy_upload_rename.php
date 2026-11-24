<?php

/*
 * IT-RT2 (IT-DATA-1): rename uploads that still carry the old guessable names.
 *
 * Before IT-DATA-1 an upload was named md5(content) + two random base64url characters (12 bits), and uploads/tickets/ and uploads/clients/ are
 * served statically, so anyone who holds a file's exact bytes can compute the URL. New uploads are random 128-bit names; this renames the
 * files already on disk. It covers the two tables that name files in those folders:
 *   ticket_attachments  uploads/tickets/<ticket id>/<name>
 *   files               uploads/clients/<client id>/<name>  (and its thumbnail_ / preview_ copies)
 * A file whose name also appears inside ticket or reply text (an inline image, a pasted link) is SKIPPED and reported, because the text would
 * break; so is a file that is missing, a name that is not a legacy name, and a target that already exists. The rename and the row update are
 * paired: if the row update fails the file is moved back. Dry run unless $apply is true. Old URLs stop working (the point), so tell people
 * before running it.
 */

/** @return array{renamed:int, skipped:list<string>, planned:list<string>} */
function rivetRenameLegacyUploads(\mysqli $db, string $uploadsDir, bool $apply): array
{
    $uploadsDir = rtrim($uploadsDir, '/');
    $out = ['renamed' => 0, 'skipped' => [], 'planned' => []];
    $legacy = '/^[0-9a-f]{32}[A-Za-z0-9_-]{2}\.([A-Za-z0-9]{1,10})$/';
    $inlineText = static function (string $name) use ($db): bool {
        $like = '%' . $db->real_escape_string(addcslashes($name, '%_\\')) . '%';
        foreach ([['ticket_replies', 'ticket_reply'], ['tickets', 'ticket_details']] as [$t, $c]) {
            $r = $db->query("SELECT 1 FROM `$t` WHERE `$c` LIKE '$like' LIMIT 1");
            if ($r && $r->num_rows > 0) {
                return true;
            }
        }

        return false;
    };
    $jobs = [
        ['ticket_attachments', 'ticket_attachment_id', 'ticket_attachment_reference_name', 'ticket_attachment_ticket_id', 'tickets', []],
        ['files', 'file_id', 'file_reference_name', 'file_client_id', 'clients', ['thumbnail_', 'preview_']],
    ];
    foreach ($jobs as [$table, $idCol, $refCol, $ownerCol, $folder, $prefixes]) {
        $res = $db->query("SELECT `$idCol` AS id, `$refCol` AS ref, `$ownerCol` AS owner FROM `$table` WHERE `$refCol` REGEXP '^[0-9a-f]{32}[A-Za-z0-9_-]{2}[.][A-Za-z0-9]{1,10}$'");
        while ($res && ($row = $res->fetch_assoc())) {
            $old = (string) $row['ref'];
            $owner = (int) $row['owner'];
            $label = "$table#{$row['id']} $old";
            if (preg_match($legacy, $old, $m) !== 1 || $owner <= 0) {
                continue;
            }
            $dir = "$uploadsDir/$folder/$owner";
            if (!is_file("$dir/$old") || is_link("$dir/$old")) {
                $out['skipped'][] = "$label: file not found";
                continue;
            }
            if ($inlineText($old)) {
                $out['skipped'][] = "$label: the name is used inside ticket text";
                continue;
            }
            $new = bin2hex(random_bytes(16)) . '.' . $m[1];
            $pairs = [["$dir/$old", "$dir/$new"]];
            foreach ($prefixes as $pre) {
                if (is_file("$dir/$pre$old") && !is_link("$dir/$pre$old")) {
                    $pairs[] = ["$dir/$pre$old", "$dir/$pre$new"];
                }
            }
            if (!$apply) {
                $out['planned'][] = "$label -> $new";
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
                $stmt = $db->prepare("UPDATE `$table` SET `$refCol` = ? WHERE `$idCol` = ? AND `$refCol` = ?");
                $id = (int) $row['id'];
                $stmt->bind_param('sis', $new, $id, $old);
                $ok = $stmt->execute() && $stmt->affected_rows === 1;
            }
            if (!$ok) {
                foreach (array_reverse($done) as [$from, $to]) {
                    @rename($to, $from);
                }
                $out['skipped'][] = "$label: could not be renamed (left as it was)";
                continue;
            }
            $out['renamed']++;
        }
    }

    return $out;
}
