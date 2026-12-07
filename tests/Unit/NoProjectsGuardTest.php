<?php

declare(strict_types=1);

/**
 * Y-18 (D-92): `projects`, `project_proposal` and `project_sector` are gone,
 * and so is the `Project` model. No application code, factory, seeder, view
 * or route may name them again; old ids and slugs are answered by
 * `project_redirects` (contracts §7). Comments may still tell the history.
 *
 * Migrations are not read: the ones that created and dropped the tables name
 * them by design. The stubs of retired backfills (RetiredBackfill) check the
 * table only to refuse an old database.
 */
it('leaves no reader of the projects tables or the Project model', function (): void {
    $root = dirname(__DIR__, 2);
    $directories = ['app', 'database/factories', 'database/seeders', 'resources/views', 'routes'];
    $allowed = ['app/Support/Locations/RetiredBackfill.php'];
    $patterns = [
        '/App\\\\Models\\\\Project\b/',
        '/\bProject::/',
        '/(table|from|join|leftJoin)\(\s*[\'"]projects\b/',
        '/project_proposal|project_sector/',
        '/proposal_locations\.project_id/',
    ];

    $offenders = [];

    foreach ($directories as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));

            if ($file->getExtension() !== 'php' || in_array($relative, $allowed, true)) {
                continue;
            }

            foreach (file($file->getPathname()) as $number => $line) {
                if (preg_match('#^\s*(\*|//|/\*)#', $line) === 1) {
                    continue;
                }

                foreach ($patterns as $pattern) {
                    if (preg_match($pattern, $line) === 1) {
                        $offenders[] = $relative.':'.($number + 1);
                    }
                }
            }
        }
    }

    expect($offenders)->toBe([]);
});
