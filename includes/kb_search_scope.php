<?php

declare(strict_types=1);

/*
 * IT-DS-18: department-scoped KB articles were listed and full-text searched for every KB reader. These helpers give the list and
 * both search endpoints the same department rule that opening an article (enforceClientAccess) and api/v1/kb.php already apply.
 */

/**
 * "AND (kb_article_client_id = 0 OR kb_article_client_id IN (allowed))" for a department-restricted agent, '' for an admin or an
 * unrestricted agent. Needs functions.php (clientAccessScopeSql).
 */
function kbArticleScopeSql(string $column = 'kb_articles.kb_article_client_id'): string
{
    return clientAccessScopeSql($column);
}

/**
 * A search term for LIKE '%...%' with the LIKE wildcards % and _ (and the escape character) taken literally, then made safe
 * for the SQL string. Use for content searches where a wildcard would turn the query into a pattern oracle.
 */
function kbLikeTerm(mysqli $mysqli, string $raw): string
{
    $raw = trim(strip_tags($raw));
    $raw = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $raw);
    return mysqli_real_escape_string($mysqli, $raw);
}
