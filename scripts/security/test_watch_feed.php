<?php

declare(strict_types=1);

/** Offline watcher regression checks; no network or credentials required. */
require_once __DIR__ . '/watch_feed.php';

use Nidirect\Security\FeedWatcher;

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function truth(bool $condition): void
{
    if (!$condition) {
        throw new RuntimeException('Condition was false');
    }
}
function rejects(callable $operation): void
{
    try {
        $operation();
    } catch (Throwable) {
        return;
    }
    throw new RuntimeException('Expected rejection');
}
function feed(array $items): string
{
    $xml = '<rss xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><lastBuildDate>ignored</lastBuildDate>';
    foreach ($items as [$url, $text]) {
        $xml .= '<item><title>Advisory</title><link>' . htmlspecialchars($url, ENT_XML1) . '</link><description>'
            . htmlspecialchars($text, ENT_XML1) . '</description></item>';
    }
    return $xml . '</channel></rss>';
}
const URL = 'https://www.drupal.org/sa-core-2026-019';
const NOW = '2026-12-14T00:00:00+00:00';
function state(?array $entries = null, int $age = 0): array
{
    return ['schema' => 1, 'repository' => 'owner/repo', 'branch' => 'main', 'entries' => $entries ?? [URL => 'hash'],
        'project' => 'project', 'evaluated_at' => (new DateTimeImmutable(NOW))->modify("-$age hours")->format(DATE_ATOM)];
}
function temporary(callable $operation): void
{
    $path = sys_get_temp_dir() . '/security-watch-test-' . bin2hex(random_bytes(8));
    mkdir($path, 0700);
    try {
        $operation($path);
    } finally {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($path);
    }
}
function archiveState(string $directory, array $state): string
{
    $path = $directory . '/state.zip';
    $archive = new PharData($path, 0, null, Phar::ZIP);
    $archive->addFromString('watch-state.json', FeedWatcher::json($state));
    unset($archive);
    return file_get_contents($path);
}
function project(string $root): void
{
    mkdir($root . '/scripts/security', 0700, true);
    mkdir($root . '/.github/workflows', 0700, true);
    file_put_contents($root . '/composer.json', '{}');
    file_put_contents($root . '/composer.lock', '{}');
    file_put_contents($root . '/.github/workflows/drupal-security.yml', 'workflow');
}

$tests = [];
$now = new DateTimeImmutable(NOW);
$tests['Drupal subdomains are permitted without accepting lookalike hosts'] = static function (): void {
    foreach (['https://www.drupal.org/test', 'https://classic.drupal.org/security/all/rss.xml',
        'https://a.b.drupal.org/test', 'https://CLASSIC.DRUPAL.ORG/test'] as $url) {
        FeedWatcher::checkUrl($url);
    }
    foreach (['https://drupal.org.evil.example/test', 'https://notdrupal.org/test',
        'https://evil-drupal.org/test', 'http://classic.drupal.org/test',
        'https://user:pass@classic.drupal.org/test', 'https://classic.drupal.org:444/test',
        'https://drupal.org/test', 'https://.drupal.org/test'] as $url) {
        rejects(static fn() => FeedWatcher::checkUrl($url));
    }
};

$tests['first run, unchanged state and manual override'] = static function () use ($now): void {
    truth(FeedWatcher::decide([URL => 'hash'], 'project', null, $now)[0]);
    same(false, FeedWatcher::decide([URL => 'hash'], 'project', state(), $now)[0]);
    truth(FeedWatcher::decide([URL => 'hash'], 'project', state(), $now, true)[0]);
};
$tests['new entries, revisions and rolloff trigger evaluation'] = static function () use ($now): void {
    foreach ([[URL => 'new'], [URL => 'hash', URL . 'x' => 'new'], []] as $entries) {
        truth(FeedWatcher::decide($entries, 'project', state(), $now)[0]);
    }
};
$tests['project changes and daily reconciliation'] = static function () use ($now): void {
    truth(FeedWatcher::decide([URL => 'hash'], 'new-project', state(), $now)[0]);
    truth(FeedWatcher::decide([URL => 'hash'], 'project', state(null, 24), $now)[0]);
    same(false, FeedWatcher::decide([URL => 'hash'], 'project', state(null, 23), $now)[0]);
    $invalid = state();
    $invalid['evaluated_at'] = '2026-12-14T00:00:00';
    rejects(static fn() => FeedWatcher::decide([URL => 'hash'], 'project', $invalid, $now));
};
$tests['feed order and channel dates are ignored, prose and namespaced content are not'] = static function (): void {
    $a = [URL, 'original'];
    $b = [URL . 'x', 'other'];
    $first = FeedWatcher::entries(feed([$a, $b]));
    truth($first == FeedWatcher::entries(str_replace('ignored', 'new-channel-date', feed([$b, $a]))));
    truth(FeedWatcher::entries(feed([$a])) !== FeedWatcher::entries(feed([[URL, 'revision']])));
    $withContent = str_replace('</item>', '<content:encoded>extra</content:encoded></item>', feed([$a]));
    truth(FeedWatcher::entries($withContent) !== FeedWatcher::entries(feed([$a])));
};
$tests['invalid feeds, entities, unsafe URLs and duplicate conflicts are rejected'] = static function (): void {
    foreach (['broken', '<rss><channel/></rss>', '<!DOCTYPE rss><rss/>',
        feed([['http://www.drupal.org/test', 'x']]), feed([['https://evil.example/test', 'x']]),
        feed([['https://user:pass@www.drupal.org/test', 'x']]), feed([['https://www.drupal.org:444/test', 'x']]),
        feed([[URL, 'a'], [URL, 'b']]), str_repeat('x', FeedWatcher::MAX_BYTES + 1), "<rss>\0</rss>"] as $raw) {
        rejects(static fn() => FeedWatcher::entries($raw));
    }
};
$tests['restore selects only latest unexpired default-branch state'] = static function (): void {
    temporary(static function (string $root): void {
        $bytes = archiveState($root, state());
        $artifacts = [];
        foreach ([[1, false, 'main'], [2, false, 'main'], [3, true, 'main'], [4, false, 'feature']] as [$id, $expired, $branch]) {
            $artifacts[] = ['id' => $id, 'expired' => $expired, 'name' => 'security-watch-state', 'workflow_run' => ['head_branch' => $branch]];
        }
        $calls = [];
        $watcher = new FeedWatcher(static function (string $path) use (&$calls, $artifacts, $bytes): string {
            $calls[] = $path;
            return count($calls) === 1 ? FeedWatcher::json(['artifacts' => $artifacts]) : $bytes;
        });
        same(state(), $watcher->restore('owner/repo', 'main'));
        truth(str_ends_with($calls[1], '/artifacts/2/zip'));
    });
};
$tests['missing checkpoints return null and API failures propagate'] = static function (): void {
    same(null, (new FeedWatcher(static fn() => '{"artifacts":[]}'))->restore('owner/repo', 'main'));
    rejects(static fn() => (new FeedWatcher(static fn() => throw new RuntimeException('unavailable')))->restore('owner/repo', 'main'));
};
$tests['checkpoint identity mismatch is rejected'] = static function (): void {
    temporary(static function (string $root): void {
        $bytes = archiveState($root, state());
        $watcher = new FeedWatcher(static fn($path) => str_ends_with($path, '/zip') ? $bytes
            : '{"artifacts":[{"id":1,"expired":false,"name":"security-watch-state","workflow_run":{"head_branch":"main"}}]}');
        rejects(static fn() => $watcher->restore('other/repo', 'main'));
    });
};
$tests['failed evaluation remains retryable until checkpoint acknowledged'] = static function () use ($now): void {
    foreach ([1, 2] as $_) {
        truth(FeedWatcher::decide([URL => 'revision'], 'project', state(), $now)[0]);
    }
    same(false, FeedWatcher::decide([URL => 'revision'], 'project', state([URL => 'revision']), $now)[0]);
};
$tests['dependency files and publication policy affect fingerprint'] = static function (): void {
    temporary(static function (string $root): void {
        project($root);
        $initial = FeedWatcher::projectFingerprint($root, ['WATCH_PR_ENABLED' => 'false']);
        truth($initial !== FeedWatcher::projectFingerprint($root, ['WATCH_PR_ENABLED' => 'true']));
        file_put_contents($root . '/composer.lock', '{"changed":true}');
        truth($initial !== FeedWatcher::projectFingerprint($root, ['WATCH_PR_ENABLED' => 'false']));
    });
};
$tests['candidate and output are written only when evaluation is due'] = static function () use ($now): void {
    temporary(static function (string $root) use ($now): void {
        project($root);
        $environment = ['GITHUB_REPOSITORY' => 'owner/repo', 'WATCH_DEFAULT_BRANCH' => 'main', 'GITHUB_WORKSPACE' => $root,
            'GITHUB_EVENT_NAME' => 'schedule', 'GITHUB_OUTPUT' => $root . '/outputs', 'GITHUB_STEP_SUMMARY' => $root . '/summary'];
        $raw = feed([[URL, 'original']]);
        $previous = state(FeedWatcher::entries($raw));
        $previous['project'] = FeedWatcher::projectFingerprint($root, $environment);
        $bytes = archiveState($root, $previous);
        $api = static fn($path) => str_ends_with($path, '/zip') ? $bytes
            : '{"artifacts":[{"id":1,"expired":false,"name":"security-watch-state","workflow_run":{"head_branch":"main"}}]}';
        $watcher = new FeedWatcher($api, static fn() => $raw);
        ob_start();
        try {
            same(false, $watcher->run($root . '/candidate', $environment, $now));
            truth(!is_file($root . '/candidate/watch-state.json'));
            truth(str_contains(file_get_contents($root . '/outputs'), 'evaluate=false'));
            $environment['GITHUB_EVENT_NAME'] = 'workflow_dispatch';
            truth($watcher->run($root . '/candidate', $environment, $now));
            truth(is_file($root . '/candidate/watch-state.json'));
            truth(str_contains(file_get_contents($root . '/outputs'), 'evaluate=true'));
        } finally {
            ob_end_clean();
        }
    });
};
$tests['canonical digest is independent of map key order'] = static function (): void {
    same(FeedWatcher::digest(['b' => 2, 'a' => 1]), FeedWatcher::digest(['a' => 1, 'b' => 2]));
    // sha256 of Python's json.dumps(value, sort_keys=True, separators=(',', ':')).
    same(hash('sha256', '{"a":1,"b":2}'), FeedWatcher::digest(['b' => 2, 'a' => 1]));
};

$failures = 0;
foreach ($tests as $name => $test) {
    try {
        $test();
        echo 'PASS ' . $name . PHP_EOL;
    } catch (Throwable $error) {
        $failures++;
        fwrite(STDERR, 'FAIL ' . $name . ': ' . $error->getMessage() . PHP_EOL);
    }
}
echo count($tests) . ' tests, ' . $failures . ' failures' . PHP_EOL;
exit($failures === 0 ? 0 : 1);
