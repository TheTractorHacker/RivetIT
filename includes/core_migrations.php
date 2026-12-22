<?php

/**
 * RivetCore migrations, run on every database update (issue #95).
 *
 * A RivetIT release that moves the pinned rivet/rivet-core version can bring new Core migrations. They used to run only inside a numbered
 * database step of admin/database_updates.php, so a Core bump without such a step left them unapplied until someone ran them by hand.
 * The runner records each migration it has applied and applies only the missing ones, so running it on every "Update Database" is safe and
 * a no-op when nothing is pending.
 */

if (!function_exists('rivetitCoreMigrationRunner')) {
    /** The runner for this install's database, or null when rivet/rivet-core is not installed (vendor/ not there yet). */
    function rivetitCoreMigrationRunner(mysqli $db): ?\RivetCore\Migration\MigrationRunner
    {
        if (!class_exists(\RivetCore\Migration\MigrationRunner::class) || !class_exists(\RivetCore\Migration\CoreMigrations::class)) {
            return null;
        }

        return new \RivetCore\Migration\MigrationRunner(
            new \ITFlow\Core\Adapter\Database\MysqliDatabaseAdapter($db),
            \RivetCore\Migration\CoreMigrations::all(),
            new \RivetCore\Support\SystemClock()
        );
    }

    /** @return ?list<string> ids of Core migrations not yet applied; null when Core is not installed or the question cannot be answered */
    function rivetitCoreMigrationsPending(mysqli $db): ?array
    {
        try {
            $runner = rivetitCoreMigrationRunner($db);

            return $runner === null ? null : $runner->pending();
        } catch (\Throwable $e) {
            error_log('Could not check for pending RivetCore migrations: ' . $e->getMessage());

            return null;
        }
    }

    /** @return array{ok:bool,applied:list<string>,message:string} */
    function rivetitRunCoreMigrations(mysqli $db): array
    {
        try {
            $runner = rivetitCoreMigrationRunner($db);
            if ($runner === null) {
                return ['ok' => false, 'applied' => [], 'message' => 'RivetCore is not installed (vendor/rivet/rivet-core is missing): run composer install --no-dev, then run Update Database again.'];
            }

            return ['ok' => true, 'applied' => $runner->run(), 'message' => ''];
        } catch (\Throwable $e) {
            return ['ok' => false, 'applied' => [], 'message' => 'RivetCore migrations stopped: ' . $e->getMessage()];
        }
    }
}
