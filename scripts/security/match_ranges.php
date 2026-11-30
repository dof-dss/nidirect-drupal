<?php

/** Composer's own Semver library; never load the project's autoloader or plugins. */
declare(strict_types=1);

namespace Nidirect\Security;

function loadComposerSemver(?string $executable = null): void
{
    if (class_exists(\Composer\Semver\Semver::class, false)) {
        return;
    }
    if ($executable === null) {
        foreach (explode(PATH_SEPARATOR, getenv('PATH') ?: '') as $directory) {
            $candidate = $directory . DIRECTORY_SEPARATOR . 'composer';
            if (is_file($candidate) && is_executable($candidate)) {
                $executable = $candidate;
                break;
            }
        }
    }
    $composer = $executable === null ? false : realpath($executable);
    if ($composer === false) {
        throw new \RuntimeException('Composer executable not found.');
    }
    // Official executables may lack a .phar extension. Register their alias first.
    \Phar::loadPhar($composer);
    require 'phar://composer.phar/vendor/autoload.php';
}

// Preserve the standalone range-checker interface as well as in-process use.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        if ($argc !== 3) {
            throw new \InvalidArgumentException('Usage: php match_ranges.php <composer executable> <ranges.json>');
        }
        loadComposerSemver($argv[1]);
        $requests = json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR);
        $results = [];
        foreach ($requests as $request) {
            $request['affected'] = \Composer\Semver\Semver::satisfies($request['version'], $request['constraint']);
            $results[] = $request;
        }
        echo json_encode($results, JSON_THROW_ON_ERROR), PHP_EOL;
    } catch (\Throwable $error) {
        fwrite(STDERR, 'RSS version-range evaluation failed: ' . $error->getMessage() . PHP_EOL);
        exit(1);
    }
}
