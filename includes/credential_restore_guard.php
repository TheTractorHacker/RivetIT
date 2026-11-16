<?php

declare(strict_types=1);

/*
 * IT-DS-171: the Credential Restore tool replays INSERT lines from an uploaded db.sql into staging tables. Only a plain
 * `INSERT INTO `table` [(columns)] VALUES (...),(...);` of literal values is accepted: anything with a SELECT, subquery, UNION,
 * second statement or SQL comment outside the quoted literals is refused.
 */
if (!function_exists('credentialRestoreStripLiterals')) {
    /** The statement with every single-quoted string literal replaced by '' (handles \\ escapes and '' doubling); null if unterminated. */
    function credentialRestoreStripLiterals(string $sql): ?string
    {
        $out = '';
        $n = strlen($sql);
        for ($i = 0; $i < $n; $i++) {
            $c = $sql[$i];
            if ($c !== "'") {
                $out .= $c;
                continue;
            }
            $out .= "''";
            for ($i++; $i < $n; $i++) {
                if ($sql[$i] === '\\') {
                    $i++;
                    continue;
                }
                if ($sql[$i] === "'") {
                    if (($sql[$i + 1] ?? '') === "'") {
                        $i++;
                        continue;
                    }
                    continue 2;
                }
            }
            return null;   // unterminated string
        }
        return $out;
    }

    function credentialRestoreInsertIsPlain(string $line, string $table): bool
    {
        $line = rtrim($line, "\r\n");
        $skeleton = credentialRestoreStripLiterals($line);
        if ($skeleton === null) {
            return false;
        }
        $head = '/^INSERT INTO `' . preg_quote($table, '/') . '` (?:\((?:`[A-Za-z0-9_]+`,?\s*)+\) )?VALUES /';
        if (!preg_match($head, $skeleton)) {
            return false;
        }
        // After VALUES only tuples of literals / numbers / NULL / hex / functions-free values, commas, and one final ';'
        $rest = preg_replace($head, '', $skeleton) ?? '';
        if (!preg_match('/^(?:\((?:[\s,]|0x[0-9A-Fa-f]++|-?[0-9.eE+]++|NULL|current_timestamp\(\)|_binary|\'\')*+\)\s*,?\s*)+;?$/', $rest)) {
            return false;
        }
        return stripos($rest, 'select') === false && !str_contains($rest, '--') && !str_contains($rest, '/*');
    }

    function credentialRestoreCreateIsPlain(string $createSql): bool
    {
        $skeleton = credentialRestoreStripLiterals($createSql);
        if ($skeleton === null || !preg_match('/^\s*CREATE TABLE /i', $skeleton)) {
            return false;
        }
        return !preg_match('/\b(select|union|grant|call|load_file|outfile)\b/i', $skeleton) && substr_count($skeleton, ';') <= 1;
    }
}
