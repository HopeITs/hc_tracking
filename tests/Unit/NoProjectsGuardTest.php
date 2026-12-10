<?php

declare(strict_types=1);
use Illuminate\Support\Arr;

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

/*
| The project removal (2026-12-09): the project page, its directory, its
| status enum and its routes are gone, and a center is a place inside its
| proposal. Nothing may name them again, not even in a comment. Migrations
| merged before 2026-12-09 are not read; of the newer ones only the table
| rename names the old table, by necessity.
*/
it('leaves nothing naming the project page, its status or its routes', function (): void {
    $root = dirname(__DIR__, 2);
    $directories = ['app', 'resources', 'routes', 'config', 'database/factories', 'database/seeders', 'database/migrations'];
    $allowed = ['database/migrations/2026_12_09_140300_rename_project_activity_statuses_table.php'];
    $patterns = [
        '/\bProjectStatus\b/',
        '/\bprojects\.(show|index)\b/',
        '/pages::projects\b/',
        '#Concerns[\\\\/]Projects\b#',
        '/\bProjectRedirects\b/',
        '/\bLocationFromSlug\b/',
        '/\bx-projects\./',
        '/\bcomponents[.\/]projects\b/',
        '/\bproject_activity_statuses\b/',
    ];

    $offenders = [];

    foreach ($directories as $directory) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS));

        foreach ($files as $file) {
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($root) + 1));
            $isMergedMigration = str_starts_with($relative, 'database/migrations/') && strcmp($file->getFilename(), '2026_12_09') < 0;

            if (! in_array($file->getExtension(), ['php', 'js', 'css', 'json'], true) || $isMergedMigration || in_array($relative, $allowed, true)) {
                continue;
            }

            foreach (file($file->getPathname()) as $number => $line) {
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

/*
| No lang value calls a center a "project" (مشروع). The keys below use the
| word on purpose for something else: the proposal's internal and external
| project numbers, the proposal kind "project" (as against payroll), the HR
| job title of the fundraising manager, and the product's name in the
| footer. The list is kept tight: a key that no longer says it must leave.
*/
it('leaves no lang value calling a center a project', function (): void {
    $intentional = [
        'activity.fields.external_project_number',
        'activity.fields.internal_project_number',
        'authentication.copyright_notice',
        'common.external_project_number',
        'common.internal_project_number',
        'common.no_external_project_number',
        'common.reference_donor_or_proposal',
        'enums.proposal_kind.project',
        'enums.reviewer_slot.fundraising_manager',
        'funding_agreements.external_project_number',
        'proposals.choose_the_proposal_kind',
        'proposals.internal_project_number_prefix_reserved',
        'validation.attributes.externalProjectNumber',
        'validation.attributes.internalProjectNumber',
    ];
    $word = '/project|مشروع|مشاريع/iu';
    $found = [];

    foreach (glob(dirname(__DIR__, 2).'/lang/*/*.php') as $path) {
        $group = basename($path, '.php');
        $locale = basename(dirname($path));

        foreach (Arr::dot(require $path) as $key => $value) {
            if (is_string($value) && preg_match($word, $value) === 1) {
                $found[$group.'.'.$key][] = $locale;
            }
        }
    }

    foreach (glob(dirname(__DIR__, 2).'/lang/*.json') as $path) {
        foreach (json_decode((string) file_get_contents($path), true) ?? [] as $key => $value) {
            if (is_string($value) && preg_match($word, $value) === 1) {
                $found[basename($path).' '.$key][] = 'json';
            }
        }
    }

    expect(array_values(array_diff(array_keys($found), $intentional)))->toBe([])
        ->and(array_values(array_diff($intentional, array_keys($found))))->toBe([]);
});
