<?php

declare(strict_types=1);

namespace Nidirect\Security;

/** Read-only feed detection; the workflow checkpoints only successful evaluations. */
final class FeedWatcher
{
    public const FEED = 'https://www.drupal.org/security/all/rss.xml';
    public const MAX_BYTES = 4 * 1024 * 1024;

    public function __construct(private readonly ?\Closure $api = null, private readonly ?\Closure $fetch = null)
    {
    }

    public static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
    }

    /** Canonical JSON keeps the existing Python checkpoint hashes compatible. */
    public static function digest(mixed $value): string
    {
        $sort = static function (mixed $item) use (&$sort): mixed {
            if (!is_array($item)) {
                return $item;
            }
            if (!array_is_list($item)) {
                ksort($item, SORT_STRING);
            }
            return array_map($sort, $item);
        };
        return hash('sha256', self::json($sort($value)));
    }

    public static function checkUrl(string $url): void
    {
        $parts = parse_url($url);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+drupal\.org$/iD', $parts['host'] ?? '')
            || isset($parts['user']) || isset($parts['pass']) || !in_array($parts['port'] ?? 443, [443], true)) {
            throw new \RuntimeException('Unexpected Drupal URL');
        }
    }

    public static function entries(string $raw): array
    {
        if (strlen($raw) > self::MAX_BYTES || str_contains($raw, "\0") || preg_match('//u', $raw) !== 1
            || preg_match('/<!DOCTYPE|<!ENTITY/i', $raw)) {
            throw new \RuntimeException('Invalid or oversized RSS input');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $root = simplexml_load_string($raw, \SimpleXMLElement::class, LIBXML_NONET);
            if ($root === false || $root->getName() !== 'rss' || !isset($root->channel->item)) {
                throw new \RuntimeException('Expected a non-empty RSS channel');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $entries = [];
        foreach ($root->channel->item as $item) {
            $link = trim((string) $item->link);
            self::checkUrl($link);
            // DOM exposes namespaced content:encoded as well as ordinary RSS children.
            $node = dom_import_simplexml($item);
            $fields = [];
            foreach ($node->childNodes as $child) {
                if ($child instanceof \DOMElement) {
                    $tag = $child->namespaceURI ? '{' . $child->namespaceURI . '}' . $child->localName : $child->tagName;
                    $fields[] = [$tag, trim($child->textContent)];
                }
            }
            usort($fields, static fn($a, $b) => strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]));
            $fingerprint = self::digest($fields);
            if (isset($entries[$link]) && $entries[$link] !== $fingerprint) {
                throw new \RuntimeException('Conflicting duplicate advisory URLs');
            }
            $entries[$link] = $fingerprint;
        }
        if (!$entries) {
            throw new \RuntimeException('Empty RSS channel');
        }
        return $entries;
    }

    private function fetchFeed(): string
    {
        if ($this->fetch !== null) {
            return ($this->fetch)();
        }
        $url = self::FEED;
        for ($redirects = 0; $redirects < 4; $redirects++) {
            self::checkUrl($url);
            $handle = curl_init($url);
            $body = '';
            curl_setopt_array($handle, [CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 25,
                CURLOPT_USERAGENT => 'DoF-Drupal-security-watcher/1.0',
                CURLOPT_HTTPHEADER => ['Accept: application/rss+xml, application/xml'],
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                        return 0;
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                }]);
            $ok = curl_exec($handle);
            $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $redirect = curl_getinfo($handle, CURLINFO_REDIRECT_URL);
            curl_close($handle);
            if ($ok === false) {
                throw new \RuntimeException('Could not fetch bounded Drupal feed');
            }
            if ($status >= 300 && $status < 400 && $redirect !== '') {
                $url = $redirect;
                continue;
            }
            if ($status !== 200) {
                throw new \RuntimeException('Drupal feed returned an unsuccessful response');
            }
            return $body;
        }
        throw new \RuntimeException('Drupal feed redirect limit exceeded');
    }

    private function ghApi(string $path): string
    {
        if ($this->api !== null) {
            return ($this->api)($path);
        }
        $process = proc_open(['gh', 'api', $path], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Could not start GitHub API request');
        }
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $body = '';
        $started = microtime(true);
        try {
            do {
                $body .= stream_get_contents($pipes[1]);
                // Drain diagnostics, but never print or persist their contents.
                stream_get_contents($pipes[2]);
                if (strlen($body) > 2 * self::MAX_BYTES || microtime(true) - $started > 45) {
                    throw new \RuntimeException('GitHub API request exceeded its budget');
                }
                $status = proc_get_status($process);
                if ($status['running']) {
                    usleep(10000);
                }
            } while ($status['running']);
            $body .= stream_get_contents($pipes[1]);
            if ($status['exitcode'] !== 0 || strlen($body) > 2 * self::MAX_BYTES) {
                throw new \RuntimeException('Could not read watcher checkpoint through GitHub API');
            }
            return $body;
        } finally {
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }

    public function restore(string $repository, string $branch): ?array
    {
        if (!preg_match('~^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$~D', $repository)) {
            throw new \RuntimeException('Invalid repository identity');
        }
        $response = json_decode($this->ghApi("repos/$repository/actions/artifacts?name=security-watch-state&per_page=100"), true, 512, JSON_THROW_ON_ERROR);
        $eligible = array_filter($response['artifacts'], static fn($a) => !$a['expired']
            && ($a['name'] ?? '') === 'security-watch-state' && ($a['workflow_run']['head_branch'] ?? '') === $branch);
        if (!$eligible) {
            return null;
        }
        usort($eligible, static fn($a, $b) => $b['id'] <=> $a['id']);
        $id = (int) $eligible[0]['id'];
        $bytes = $this->ghApi("repos/$repository/actions/artifacts/$id/zip");
        if (strlen($bytes) > 2 * self::MAX_BYTES) {
            throw new \RuntimeException('Checkpoint archive exceeds size limit');
        }
        $temporary = tempnam(sys_get_temp_dir(), 'security-watch-');
        if ($temporary === false) {
            throw new \RuntimeException('Could not create checkpoint temporary file');
        }
        $path = $temporary . '.zip';
        try {
            if (!rename($temporary, $path) || file_put_contents($path, $bytes) === false) {
                throw new \RuntimeException('Could not store temporary checkpoint');
            }
            // PharData can read ZIP files without the optional ZipArchive extension.
            $archive = new \PharData($path);
            $file = $archive['watch-state.json'];
            if (!$file->isFile() || $file->getSize() > self::MAX_BYTES) {
                throw new \RuntimeException('Checkpoint exceeds size limit');
            }
            $state = json_decode($file->getContent(), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
        if (($state['schema'] ?? null) !== 1 || ($state['repository'] ?? '') !== $repository || ($state['branch'] ?? '') !== $branch) {
            throw new \RuntimeException('Checkpoint identity mismatch');
        }
        return $state;
    }

    public static function decide(array $entries, string $project, ?array $previous, \DateTimeImmutable $now, bool $force = false): array
    {
        $reasons = $force ? ['manual run'] : [];
        $changed = count($entries);
        if ($previous === null) {
            $reasons[] = 'no successful checkpoint';
        } else {
            $changed = count(array_filter($entries, static fn($value, $url) => ($previous['entries'][$url] ?? null) !== $value, ARRAY_FILTER_USE_BOTH));
            if ($entries != $previous['entries']) {
                $reasons[] = 'feed changed';
            }
            if ($project !== $previous['project']) {
                $reasons[] = 'project inputs changed';
            }
            if (!preg_match('/(?:Z|[+-]\d{2}:\d{2})$/D', $previous['evaluated_at'])) {
                throw new \RuntimeException('Checkpoint time must have a timezone');
            }
            $evaluated = new \DateTimeImmutable($previous['evaluated_at']);
            if ($now->getTimestamp() - $evaluated->getTimestamp() >= 86400) {
                $reasons[] = 'daily reconciliation';
            }
        }
        return [(bool) $reasons, $reasons, $changed];
    }

    public static function projectFingerprint(string $root, array $environment): string
    {
        $paths = [$root . '/composer.json', $root . '/composer.lock', $root . '/.github/workflows/drupal-security.yml'];
        foreach (['php', 'md'] as $extension) {
            $paths = [...$paths, ...glob($root . '/scripts/security/*.' . $extension)];
        }
        $inputs = [];
        foreach ($paths as $path) {
            $hash = hash_file('sha256', $path);
            if ($hash === false) {
                throw new \RuntimeException('Could not fingerprint project inputs');
            }
            $inputs[substr($path, strlen($root) + 1)] = $hash;
        }
        $inputs['policy'] = [];
        foreach (['WATCH_PR_ENABLED', 'WATCH_MODEL', 'WATCH_AI_CREDITS'] as $name) {
            $inputs['policy'][$name] = $environment[$name] ?? '';
        }
        return self::digest($inputs);
    }

    public function run(string $output, array $environment, ?\DateTimeImmutable $now = null): bool
    {
        $repository = $environment['GITHUB_REPOSITORY'];
        $branch = $environment['WATCH_DEFAULT_BRANCH'];
        $previous = $this->restore($repository, $branch);
        $entries = self::entries($this->fetchFeed());
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $project = self::projectFingerprint($environment['GITHUB_WORKSPACE'], $environment);
        [$evaluate, $reasons, $changed] = self::decide($entries, $project, $previous, $now, ($environment['GITHUB_EVENT_NAME'] ?? '') === 'workflow_dispatch');
        if (!is_dir($output) && !mkdir($output, 0700, true)) {
            throw new \RuntimeException('Could not create watcher output directory');
        }
        if ($evaluate) {
            $state = ['schema' => 1, 'repository' => $repository, 'branch' => $branch, 'entries' => $entries,
                'project' => $project, 'evaluated_at' => $now->format('Y-m-d\TH:i:sP')];
            self::write($output . '/watch-state.json', self::json($state));
        }
        self::write($environment['GITHUB_OUTPUT'], 'evaluate=' . ($evaluate ? 'true' : 'false') . "\n", FILE_APPEND);
        $message = $evaluate ? 'Project evaluation required: ' . implode(', ', $reasons) . ". New or revised feed entries: $changed."
            : 'No feed or project changes; project evaluation and Copilot skipped.';
        echo $message, "\n";
        self::write($environment['GITHUB_STEP_SUMMARY'], "## Security feed watcher\n\n$message\n", FILE_APPEND);
        return $evaluate;
    }

    private static function write(string $path, string $text, int $flags = 0): void
    {
        if (file_put_contents($path, $text, $flags) === false) {
            throw new \RuntimeException('Could not write watcher output');
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        if ($argc !== 3 || $argv[1] !== '--output') {
            throw new \InvalidArgumentException('Usage: php watch_feed.php --output DIRECTORY');
        }
        (new FeedWatcher())->run($argv[2], getenv());
    } catch (\Throwable $error) {
        // Do not echo exception messages: parsers may include untrusted feed contents.
        fwrite(STDERR, '::error::Security feed watcher failed (' . get_class($error)
            . '); no checkpoint advanced. Check Drupal feed and Actions artifact access.' . PHP_EOL);
        exit(1);
    }
}
