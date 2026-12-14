<?php

declare(strict_types=1);

namespace Nidirect\Security;

/** Load only the reviewed manifest inputs; never execute repository content. */
final class PrivateContext
{
    public static function load(string $directory, string $expectedRepository): array
    {
        $root = realpath($directory);
        $fail = static function (): never {
            throw new \RuntimeException('Private context validation failed; check the approved manifest and checkout');
        };
        if ($root === false || !is_dir($root) || is_link($directory)) {
            $fail();
        }
        $read = static function (string $path) use ($root, $fail): string {
            if (!preg_match('~^[a-zA-Z0-9_-]+(?:/[a-zA-Z0-9_.-]+)*$~D', $path)) {
                $fail();
            }
            $current = $root;
            foreach (explode('/', $path) as $part) {
                if ($part === '.' || $part === '..' || is_link($current .= '/' . $part)) {
                    $fail();
                }
            }
            if (!is_file($current) || !is_readable($current) || filesize($current) > 65536) {
                $fail();
            }
            $text = file_get_contents($current);
            if ($text === false || !mb_check_encoding($text, 'UTF-8') || str_contains($text, "\0")) {
                $fail();
            }
            return $text;
        };
        $manifest = json_decode($read('projects/nidirect/manifest.json'), true);
        if (!is_array($manifest)
            || array_diff(array_keys($manifest), ['schema_version', 'project_id', 'repository', 'reviewed_at', 'owner', 'inputs'])
            || ($manifest['schema_version'] ?? null) !== 1 || ($manifest['project_id'] ?? null) !== 'nidirect'
            || ($manifest['repository'] ?? null) !== $expectedRepository
            || !is_string($manifest['reviewed_at'] ?? null)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $manifest['reviewed_at'])
            || !array_key_exists('owner', $manifest)
            || !(is_null($manifest['owner']) || is_string($manifest['owner']))
            || !is_array($manifest['inputs'] ?? null) || !array_is_list($manifest['inputs'])
            || count($manifest['inputs']) < 1 || count($manifest['inputs']) > 10) {
            $fail();
        }
        $result = ['instructions' => [], 'evidence' => [], 'provenance' => [
            'reviewed_at' => $manifest['reviewed_at'], 'inputs' => $manifest['inputs'],
        ]];
        $seen = [];
        $total = 0;
        foreach ($manifest['inputs'] as $item) {
            if (!is_array($item) || count($item) !== 2 || !is_string($item['path'] ?? null)
                || !in_array($item['role'] ?? null, ['instructions', 'evidence'], true)
                || isset($seen[$item['path']]) || !str_ends_with($item['path'], '.md')
                || ($item['role'] === 'instructions' && !str_starts_with($item['path'], 'shared/'))
                || ($item['role'] === 'evidence' && !str_starts_with($item['path'], 'projects/nidirect/'))
                || basename($item['path']) === 'AGENTS.md') {
                $fail();
            }
            $seen[$item['path']] = true;
            $text = $read($item['path']);
            $total += strlen($text);
            if ($total > 100000) {
                $fail();
            }
            $result[$item['role']][] = $text;
        }
        if (!$result['evidence']) {
            $fail();
        }
        return $result;
    }
}
