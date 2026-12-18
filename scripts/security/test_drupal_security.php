<?php

declare(strict_types=1);

/** Offline regression checks for the decisions that gate PR publication. */
require_once __DIR__ . '/drupal_security.php';

use Nidirect\Security\SecurityMaintenance;

function same(mixed $expected, mixed $actual): void
{
    if ($expected !== $actual) {
        throw new RuntimeException('Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

function truth(bool $condition, string $message = 'Condition was false'): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $operation, ?string $message = null): void
{
    try {
        $operation();
    } catch (Throwable $error) {
        if ($message !== null && !str_contains($error->getMessage(), $message)) {
            throw new RuntimeException('Unexpected exception: ' . $error->getMessage());
        }
        return;
    }
    throw new RuntimeException('Expected the operation to be rejected');
}

function package(string $version, string $reference = 'original'): array
{
    return ['version' => $version, 'source' => ['reference' => $reference]];
}

function temporary(callable $operation): void
{
    $directory = sys_get_temp_dir() . '/nidirect-security-test-' . bin2hex(random_bytes(8));
    if (!mkdir($directory, 0700)) {
        throw new RuntimeException('Could not create test directory');
    }
    $previous = getcwd();
    try {
        $operation($directory);
    } finally {
        chdir($previous);
        // Only remove entries created within this runner's unique test directory.
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) {
                rmdir($entry->getPathname());
            } else {
                unlink($entry->getPathname());
            }
        }
        rmdir($directory);
    }
}

function environment(array $values, callable $operation): void
{
    $previous = [];
    foreach ($values as $name => $value) {
        $previous[$name] = getenv($name);
        putenv($value === null ? $name : $name . '=' . $value);
    }
    try {
        $operation();
    } finally {
        foreach ($previous as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }
}

function feed(string $markup, string $title = 'Example advisory', string $url = 'https://www.drupal.org/sa-contrib-2026-001'): string
{
    return '<rss><channel><item><title>' . htmlspecialchars($title, ENT_XML1) . '</title><link>'
        . htmlspecialchars($url, ENT_XML1) . '</link><description><![CDATA[' . $markup
        . ']]></description></item></channel></rss>';
}

function fixtureProject(string $directory): void
{
    file_put_contents($directory . '/composer.json', '{"require":{"drupal/token":"^1"}}');
    file_put_contents($directory . '/composer.lock', json_encode([
        'packages' => [['name' => 'drupal/token', 'version' => '1.0.0']],
    ], JSON_THROW_ON_ERROR));
    mkdir($directory . '/artifacts');
    chdir($directory);
}

$security = new SecurityMaintenance();
$tests = [];

$tests['Drupal subdomains are permitted without accepting lookalike hosts'] = static function () use ($security): void {
    foreach (['https://www.drupal.org/test', 'https://classic.drupal.org/security/all/rss.xml',
        'https://a.b.drupal.org/test', 'https://CLASSIC.DRUPAL.ORG/test'] as $url) {
        $security->checkDrupalUrl($url);
    }
    foreach (['https://drupal.org.evil.example/test', 'https://notdrupal.org/test',
        'https://evil-drupal.org/test', 'http://classic.drupal.org/test',
        'https://user:pass@classic.drupal.org/test', 'https://classic.drupal.org:444/test',
        'https://drupal.org/test', 'https://.drupal.org/test'] as $url) {
        rejects(static fn() => $security->checkDrupalUrl($url));
    }
};

$tests['core targets include only present core requirements'] = static function () use ($security): void {
    same(['drupal/core', 'drupal/core-dev', 'drupal/core-recommended'], $security->targetsFor(
        [['package' => 'drupal/core']], ['drupal/core' => []],
        ['require' => ['drupal/core' => '^11.4', 'drupal/core-recommended' => '^11.4'],
         'require-dev' => ['drupal/core-dev' => '^11.4']],
    ));
};

$tests['simulation aligns core packages and rejects invalid baselines'] = static function () use ($security): void {
    $manifest = ['require' => ['drupal/core' => '^11.4', 'drupal/core-recommended' => '^11.4'],
        'require-dev' => ['drupal/core-dev' => '^11.4']];
    $locked = ['drupal/core' => ['version' => '11.4.14']];
    same(['drupal/core:11.4.13', 'drupal/core-recommended:11.4.13', 'drupal/core-dev:11.4.13'],
        $security->simulationConstraints('11.4.13', $manifest, $locked));
    foreach (['11.4.14', '11.4.15', '11.3.22', '11.4.13-beta1', '--help'] as $version) {
        rejects(static fn() => $security->simulationConstraints($version, $manifest, $locked));
    }
    rejects(static fn() => $security->simulationConstraints('11.4.13',
        ['require' => ['drupal/core' => '^11.4.14']], $locked));
};

$tests['diagnostic smoke test excludes context and retains only safe status'] = static function (): void {
    temporary(static function (string $directory): void {
        $client = static function (string $prompt, array $options): string {
            same('Reply with exactly SECURITY_SMOKE_OK. Do not use tools.', $prompt);
            same(true, $options['diagnostic']);
            same(30, $options['max_ai_credits']);
            return 'SECURITY_SMOKE_OK';
        };
        $runner = new SecurityMaintenance(null, null, $client, static function (string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN' => 'test-token', 'SECURITY_REVIEW_CONTEXT' => 'private-example'],
            static fn() => $runner->diagnose($directory));
        $status = file_get_contents($directory . '/copilot-diagnostics.json');
        truth(str_contains($status, 'passed'));
        truth(!str_contains($status, 'private-example'));
        truth(!str_contains($status, 'test-token'));
    });
};

$tests['diagnostic CLI validation fails before inference on unsupported options'] = static function (): void {
    temporary(static function (string $directory): void {
        $calls = 0;
        $commands = static function (array $args, string $input, ?array $environment) use (&$calls): array {
            $calls++;
            same(['copilot', '--help'], $args);
            same('', $input);
            truth(!isset($environment['COPILOT_GITHUB_TOKEN']));
            return ['code' => 0, 'stdout' => 'Usage: copilot', 'stderr' => ''];
        };
        $runner = new SecurityMaintenance(null, $commands, null, static function (string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN' => 'test-token'],
            static fn() => rejects(static fn() => $runner->diagnose($directory)));
        same(1, $calls);
        $status = file_get_contents($directory . '/copilot-diagnostics.json');
        truth(str_contains($status, 'required option'));
        truth(!str_contains($status, 'test-token'));
    });
};

$tests['diagnostic errors expose categories rather than raw messages'] = static function () use ($security): void {
    same('authentication or permission rejected (heuristic; raw diagnostics suppressed)',
        $security->diagnosticCategory('401 invalid token private-secret'));
    same('unclassified error (raw diagnostics suppressed)', $security->diagnosticCategory('private-secret'));
};

$tests['CLI minimum-credit validation is not classified as quota exhaustion'] = static function () use ($security): void {
    same('CLI argument rejected (heuristic; raw diagnostics suppressed)',
        $security->diagnosticCategory('Invalid value for --max-ai-credits: "1". Use at least 30 AI credits.'));
};

$tests['package simulation parses maps and rejects malformed input or conflicting core'] = static function () use ($security): void {
    same(['drupal/webform' => '6.3.0'], $security->simulationVersions('{"drupal/webform":"6.3.0"}'));
    same(['drupal/core' => '11.4.13'], $security->simulationVersions('', '11.4.13'));
    same([], $security->simulationVersions('{}'));
    foreach (['[]', 'null', '"version"', '{broken'] as $json) {
        rejects(static fn() => $security->simulationVersions($json));
    }
    rejects(static fn() => $security->simulationVersions('{"drupal/core":"11.4.12"}', '11.4.13'));
};

$tests['package simulation supports combined core and contrib and rejects unsafe targets'] = static function () use ($security): void {
    $manifest = ['require' => ['drupal/core' => '^11.4', 'drupal/core-recommended' => '^11.4', 'drupal/webform' => '^6.3']];
    $locked = ['drupal/core' => package('11.4.14'), 'drupal/webform' => package('6.3.1')];
    same(['drupal/core:11.4.13', 'drupal/core-recommended:11.4.13', 'drupal/webform:6.3.0'],
        $security->packageSimulationConstraints(['drupal/core' => '11.4.13', 'drupal/webform' => '6.3.0'], $manifest, $locked));
    foreach ([['drupal/absent' => '1.0.0'], ['--help' => '1.0.0'], ['drupal/core-dev' => '11.4.13'],
              ['drupal/webform' => '6.3.1'], ['drupal/webform' => '6.3.2'], ['drupal/webform' => '6.2.0'],
              ['drupal/webform' => '6.3.0-beta1'], ['drupal/webform' => ['6.3.0']]] as $versions) {
        rejects(static fn() => $security->packageSimulationConstraints($versions, $manifest, $locked));
    }
};

$tests['contrib simulation preserves baselines without installing vulnerable code'] = static function (): void {
    temporary(static function (string $directory): void {
        fixtureProject($directory);
        $lock = ['packages' => [['name' => 'drupal/token', 'version' => '1.2.0']]];
        file_put_contents('composer.lock', json_encode($lock));
        $manifest = file_get_contents('composer.json');
        $commands = static function (array $args) use ($lock): array {
            truth(!in_array('install', $args, true));
            if (in_array('update', $args, true)) {
                foreach (['drupal/token:1.1.0', '--no-plugins', '--no-scripts', '--no-install', '--no-security-blocking'] as $flag) {
                    truth(in_array($flag, $args, true));
                }
                $lock['packages'][0]['version'] = '1.1.0';
                file_put_contents('composer.lock', json_encode($lock));
            }
            return ['code' => 0, 'stdout' => '{"advisories":[]}', 'stderr' => ''];
        };
        $runner = new SecurityMaintenance(static fn(string $url): string => feed('<p>Project machine name: absent</p>'),
            $commands, null, static function (string $message): void {});
        environment(['SECURITY_TEST_PACKAGE_VERSIONS' => '{"drupal/token":"1.1.0"}', 'SECURITY_TEST_CORE_VERSION' => null],
            static fn() => $runner->prepare($directory . '/artifacts'));
        same($manifest, file_get_contents('composer.json'));
        $evidence = json_decode(file_get_contents($directory . '/artifacts/evidence.json'), true);
        same(['original' => '1.2.0', 'simulated' => '1.1.0'], $evidence['simulation']['packages']['drupal/token']);
        truth(is_file($directory . '/artifacts/original-composer.lock'));
        truth(is_file($directory . '/artifacts/simulated-composer.lock'));
    });
};

$tests['assessment leads the PR and terminal escapes are removed from expandable output'] = static function (): void {
    temporary(static function (string $directory): void {
        analysisEvidence($directory);
        $client = static function (string $prompt, array $options): string {
            truth(str_contains($prompt, 'within 300 words'));
            truth(str_contains($prompt, '## Applies to this project'));
            foreach (['Solr/search', 'Fastly', 'cache tags/contexts/max-age', 'ddev drush deploy -y',
                'verify hook success', 'never assert unaffected without proof'] as $instruction) {
                truth(str_contains($prompt, $instruction), 'Missing QA instruction: ' . $instruction);
            }
            return "## Overview\n\n\x1b[31mUpdate core\x1b[0m: \x1b]8;;https://www.drupal.org/sa-core-2026-019\x07Advisory\x1b]8;;\x07";
        };
        $runner = new SecurityMaintenance(null, null, $client, static function (string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN' => 'test-token', 'COPILOT_MAX_AI_CREDITS' => null],
            static fn() => $runner->analyse($directory));
        $body = file_get_contents($directory . '/pr-body.md');
        truth(str_starts_with($body, '**Outcome: update_prepared**'));
        truth(str_contains($body, '## Overview'));
        truth(str_contains($body, 'Update core: Advisory'));
        truth(!str_contains($body, "\x1b"));
        truth(!str_contains($body, "\x07"));
        truth(str_contains($body, '<details>'));
        truth(!str_contains($body, 'application tests, database updates, cache rebuilds'));
        truth(str_contains($body, 'ddev drush deploy -y'));
        truth(strpos($body, 'Dependency changes') > strpos($body, '## Overview'));
    });
};

$tests['unknown targets are rejected'] = static function () use ($security): void {
    rejects(static fn() => $security->targetsFor([['package' => 'drupal/unknown']], [], []));
};

$tests['audit accepts empty and sparse advisory collections'] = static function () use ($security): void {
    same([], $security->auditRecords(['advisories' => []]));
    $records = $security->auditRecords(['advisories' => ['drupal/token' => [
        3 => ['advisoryId' => 'PKSA-example', 'title' => 'Example'],
    ]]]);
    same('drupal/token', $records[0]['package']);
    same('PKSA-example', $records[0]['advisoryId']);
};

$tests['invalid audit output is not considered clean'] = static function () use ($security): void {
    foreach ([[], ['advisories' => null], ['advisories' => [['error' => 'bad']]]] as $data) {
        rejects(static fn() => $security->auditRecords($data));
    }
};

$tests['package names cannot inject Composer flags'] = static function () use ($security): void {
    rejects(static fn() => $security->auditRecords(['advisories' => ['--ignore-platform-reqs' => []]]));
};

$tests['release policies preserve allowed release lines'] = static function () use ($security): void {
    foreach ([
        ['drupal/core', '11.4.1', '11.4.2', true],
        ['drupal/core-recommended', '11.4.1', '11.5.0', false],
        ['drupal/token', '1.0.0', '1.1.0', true],
        ['drupal/token', '1.0.0', '2.0.0', false],
        ['drupal/token', '1.0.0', '1.1.0-beta1', false],
        ['drupal/token', 'dev-main', '1.0.0', false],
    ] as [$name, $old, $new, $allowed]) {
        $operation = static fn() => $security->enforceReleaseLines([$name => package($old)], [$name => package($new)]);
        if ($allowed) {
            $operation();
        } else {
            rejects($operation);
        }
    }
};

$tests['reference-only development updates are rejected'] = static function () use ($security): void {
    rejects(static fn() => $security->enforceReleaseLines(
        ['drupal/feeds' => package('3.x-dev', 'a')], ['drupal/feeds' => package('3.x-dev', 'b')],
    ));
};

$tests['feeds identify installed projects'] = static function () use ($security): void {
    $entries = $security->parseFeed(feed('<p>Project machine name: token</p>'));
    same(['token'], $entries[0]['projects']);
    same(['drupal/token'], $security->feedMatches($entries, ['drupal/token' => []])[0]['installed_packages']);
    same([], $security->feedMatches($entries, ['drupal/other' => []]));
};

$tests['feeds identify core advisories'] = static function () use ($security): void {
    $entries = $security->parseFeed(feed('<a href="/project/drupal">Drupal</a>',
        'Drupal core - Example', 'https://www.drupal.org/sa-core-2026-001'));
    truth(in_array('core', $entries[0]['projects'], true));
};

$tests['authoritative project excludes related project links'] = static function () use ($security): void {
    $entries = $security->parseFeed(feed('<p>Project machine name: token</p><a href="/project/related">Related</a>'));
    same(['token'], $entries[0]['projects']);
};

$tests['ambiguous project links never receive guessed ranges'] = static function () use ($security): void {
    $entries = $security->parseFeed(feed('<a href="/project/token">Token</a><a href="/project/related">Related</a>'));
    same([], $entries[0]['projects']);
};

$tests['named advisory fields provide exact ranges and severity'] = static function () use ($security): void {
    $fields = $security->advisoryFields('<div class="field field-name-field-affected-versions">'
        . '<div>Affected versions:&nbsp;</div><div><div>&lt;2.0.15 || &gt;=3.0.0 &lt;3.0.1</div></div></div>'
        . '<div class="field-name-field-sa-criticality"><div>Security risk:</div>'
        . '<div><strong>Moderately critical</strong> 12/25</div></div>');
    same('<2.0.15 || >=3.0.0 <3.0.1', $fields['affectedVersions']);
    same('Moderately critical 12/25', $fields['severity']);
};

$tests['Composer Semver matches real version ranges offline'] = static function () use ($security): void {
    temporary(static function (string $directory) use ($security): void {
        $entry = ['url' => 'https://www.drupal.org/sa-contrib-2026-001',
                  'installed_packages' => ['drupal/token'], 'affectedVersions' => '<2.0.15 || >=3.0.0 <3.0.1'];
        foreach (['2.0.14' => true, '2.0.15' => false, '3.0.0' => true, '3.0.1' => false] as $version => $affected) {
            $results = $security->checkFeedRanges([$entry], ['drupal/token' => package($version)], $directory, 'test-rss');
            same($affected, $results[0]['affected']);
        }
    });
};

$tests['invalid RSS and XML entities are rejected'] = static function () use ($security): void {
    foreach (['<rss><channel/></rss>', '<html>Maintenance</html>', '<!DOCTYPE rss><rss/>',
              '<rss><channel><item><link>https://evil.example/</link></item></channel></rss>'] as $xml) {
        rejects(static fn() => $security->parseFeed($xml));
    }
};

$tests['Drupal URL allowlist rejects unsafe URLs'] = static function () use ($security): void {
    foreach (['http://www.drupal.org/a', 'https://www.drupal.org.evil.example/a',
              'https://user:pass@www.drupal.org/a', 'https://www.drupal.org:8443/a'] as $url) {
        rejects(static fn() => $security->checkDrupalUrl($url));
    }
};

$tests['Composer credentials are redacted from retained logs'] = static function () use ($security): void {
    environment(['COMPOSER_AUTH' => '{"github-oauth":{"github.com":"test-token-value"}}'], static function () use ($security): void {
        $value = $security->redactLog('test-token-value https://user:password@example.com/path');
        truth(!str_contains($value, 'test-token-value'));
        truth(!str_contains($value, 'password'));
    });
};

$tests['missing GitHub tokens stop analysis'] = static function () use ($security): void {
    temporary(static function (string $directory) use ($security): void {
        environment(['COPILOT_GITHUB_TOKEN' => null, 'GH_TOKEN' => null, 'GITHUB_TOKEN' => null],
            static function () use ($security, $directory): void {
                rejects(static fn() => $security->analyse($directory));
                truth(!is_file($directory . '/pr-body.md'));
            });
    });
};

function analysisEvidence(string $directory): void
{
    $evidence = ['advisories' => [['title' => 'Untrusted @/etc/passwd reference']], 'changes' => [],
        'checks' => ['install: passed'], 'remaining_advisories' => [], 'drupal_advisory_text' => [],
        'feeds' => [], 'feed_entries' => [], 'private_inventory' => 'must-not-leave'];
    file_put_contents($directory . '/evidence.json', json_encode($evidence, JSON_THROW_ON_ERROR));
}

$tests['Copilot receives only allowlisted evidence and output is defanged'] = static function (): void {
    temporary(static function (string $directory): void {
        analysisEvidence($directory);
        $sent = $options = null;
        $client = static function (string $prompt, array $configuration) use (&$sent, &$options): string {
            $sent = $prompt;
            $options = $configuration;
            return '<script> @team';
        };
        $runner = new SecurityMaintenance(null, null, $client, static function (string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN' => 'test-only-token', 'COPILOT_MODEL' => null,
                     'COPILOT_MAX_AI_CREDITS' => null], static fn() => $runner->analyse($directory));
        same('', $options['model']);
        same(30, $options['max_ai_credits']);
        truth(!str_contains($sent, 'must-not-leave'));
        truth(!str_contains($sent, 'test-only-token'));
        truth(!str_contains($sent, '@/etc/passwd'), 'CLI attachment syntax must not survive into the prompt');
        truth(str_contains($sent, '\u0040/etc/passwd'), 'Escaped JSON must preserve the advisory text');
        $body = file_get_contents($directory . '/pr-body.md');
        truth(str_contains($body, '&lt;script&gt;'));
        truth(!str_contains($body, '@team'));
    });
};

$tests['Copilot model and AI-credit options remain configurable'] = static function (): void {
    temporary(static function (string $directory): void {
        analysisEvidence($directory);
        $client = static function (string $prompt, array $options): string {
            same('test-approved-model', $options['model']);
            same(40, $options['max_ai_credits']);
            return 'Evidence-based assessment.';
        };
        $runner = new SecurityMaintenance(null, null, $client, static function (string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN' => 'test-only-token', 'COPILOT_MODEL' => 'test-approved-model',
                     'COPILOT_MAX_AI_CREDITS' => '40'], static fn() => $runner->analyse($directory));
        truth(is_file($directory . '/pr-body.md'));
    });
};

$tests['each supported GitHub token can authenticate analysis'] = static function (): void {
    foreach (['COPILOT_GITHUB_TOKEN', 'GH_TOKEN', 'GITHUB_TOKEN'] as $name) {
        temporary(static function (string $directory) use ($name): void {
            analysisEvidence($directory);
            $runner = new SecurityMaintenance(null, null,
                static fn(string $prompt, array $options): string => 'Assessment.', static function (string $message): void {});
            environment(['COPILOT_GITHUB_TOKEN' => null, 'GH_TOKEN' => null, 'GITHUB_TOKEN' => null,
                         $name => 'test-only-token', 'COPILOT_MAX_AI_CREDITS' => null],
                static fn() => $runner->analyse($directory));
            truth(is_file($directory . '/pr-body.md'));
        });
    }
};

$tests['invalid AI-credit budgets stop analysis before invocation'] = static function (): void {
    foreach (['1', '20', '29', '0', '-1', 'abc', '1.5', '1001'] as $value) {
        temporary(static function (string $directory) use ($value): void {
            analysisEvidence($directory);
            $called = false;
            $client = static function (string $prompt, array $options) use (&$called): string {
                $called = true;
                return 'Must not be called.';
            };
            $runner = new SecurityMaintenance(null, null, $client, static function (string $message): void {});
            environment(['COPILOT_GITHUB_TOKEN' => 'test-only-token', 'COPILOT_MAX_AI_CREDITS' => $value],
                static fn() => rejects(static fn() => $runner->analyse($directory)));
            same(false, $called);
            truth(!is_file($directory . '/pr-body.md'));
        });
    }
};

$tests['empty Copilot output never produces a PR description'] = static function (): void {
    temporary(static function (string $directory): void {
        analysisEvidence($directory);
        $runner = new SecurityMaintenance(null, null,
            static fn(string $prompt, array $options): string => " \n\t", static function (string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN' => 'test-only-token', 'COPILOT_MAX_AI_CREDITS' => null],
            static fn() => rejects(static fn() => $runner->analyse($directory)));
        truth(!is_file($directory . '/pr-body.md'));
    });
};

$tests['failed Copilot CLI never produces a PR description'] = static function (): void {
    temporary(static function (string $directory): void {
        analysisEvidence($directory);
        $called = false;
        $commands = static function (array $args, string $input = '', ?array $environment = null) use (&$called): array {
            $called = true;
            same('copilot', $args[0]);
            truth($input !== '', 'Evidence must arrive through standard input');
            truth(!in_array($input, $args, true), 'Evidence must not be passed as a large command argument');
            truth(isset($environment['COPILOT_HOME']), 'Copilot must use an isolated configuration directory');
            return ['code' => 1, 'stdout' => 'Partial assessment must not be published', 'stderr' => 'private failure'];
        };
        $runner = new SecurityMaintenance(null, $commands, null, static function (string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN' => 'test-only-token', 'COPILOT_MAX_AI_CREDITS' => null],
            static fn() => rejects(static fn() => $runner->analyse($directory)));
        truth($called, 'Expected the bounded CLI invocation');
        truth(!is_file($directory . '/pr-body.md'));
    });
};

function contextFixture(string $directory, string $text): string
{
    $root = $directory . '/private';
    mkdir($root . '/projects/nidirect', 0700, true);
    file_put_contents($root . '/projects/nidirect/context.md', $text);
    file_put_contents($root . '/projects/nidirect/manifest.json', json_encode([
        'schema_version' => 1, 'project_id' => 'nidirect', 'repository' => 'dof-dss/nidirect-drupal',
        'reviewed_at' => '2026-12-14', 'owner' => null,
        'inputs' => [['path' => 'projects/nidirect/context.md', 'role' => 'evidence']],
    ]));
    return $root;
}

$tests['private context reaches Copilot without being retained in evidence or echoed into the PR'] = static function (): void {
    temporary(static function (string $directory): void {
        analysisEvidence($directory);
        $before = file_get_contents($directory . '/evidence.json');
        $context = "Internal-host-9e47 is behind private routing.\nFeature-setting-f3a2 is enabled.";
        $client = static function (string $prompt, array $options) use ($context): string {
            truth(str_contains($prompt, '"private_context"'));
            truth(str_contains($prompt, 'Internal-host-9e47 is behind private routing.'));
            return "General risk implications inferred from supplied context.\n" . $context;
        };
        $runner = new SecurityMaintenance(null, null, $client, static function (string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN' => 'test-only-token', 'COPILOT_MAX_AI_CREDITS' => null,
                     'SECURITY_CONTEXT_DIRECTORY' => contextFixture($directory, $context),
                     'SECURITY_CONTEXT_EXPECTED_REPOSITORY' => 'dof-dss/nidirect-drupal'], static fn() => $runner->analyse($directory));
        same($before, file_get_contents($directory . '/evidence.json'));
        $body = file_get_contents($directory . '/pr-body.md');
        truth(!str_contains($body, 'Internal-host-9e47'));
        truth(!str_contains($body, 'Feature-setting-f3a2'));
        truth(str_contains($body, '[REDACTED]'));
    });
};

$tests['CLI permissions and ephemeral configuration contain private diagnostics'] = static function (): void {
    temporary(static function (string $directory): void {
        analysisEvidence($directory);
        $home = null;
        $context = 'private-context-e7b9';
        $commands = static function (array $args, string $input, ?array $environment) use (&$home, $context): array {
            foreach (['--agent=security-assessor', '--no-custom-instructions', '--disable-builtin-mcps',
                      '--sync-session=off', '--deny-tool=shell', '--deny-tool=write',
                      '--deny-tool=read', '--deny-tool=url'] as $flag) {
                truth(in_array($flag, $args, true), 'Missing bounded CLI option: ' . $flag);
            }
            truth(!isset($environment['SECURITY_REVIEW_CONTEXT']));
            $home = $environment['COPILOT_HOME'];
            truth(str_contains(file_get_contents($home . '/agents/security-assessor.agent.md'), 'tools: []'));
            truth(str_contains($input, $context));
            return ['code' => 1, 'stdout' => $context, 'stderr' => $context];
        };
        $runner = new SecurityMaintenance(null, $commands, null, static function (string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN' => 'test-only-token', 'COPILOT_MAX_AI_CREDITS' => null,
                     'SECURITY_CONTEXT_DIRECTORY' => contextFixture($directory, $context),
                     'SECURITY_CONTEXT_EXPECTED_REPOSITORY' => 'dof-dss/nidirect-drupal'],
            static fn() => rejects(static fn() => $runner->analyse($directory)));
        truth($home !== null);
        truth(!file_exists($home), 'Copilot ephemeral session files must be removed after failure');
        same(['ai-input-sizes.json', 'context-provenance.json', 'evidence.json', 'private'], array_values(array_diff(scandir($directory), ['.', '..'])));
        truth(!str_contains(file_get_contents($directory . '/evidence.json'), $context));
    });
};

$tests['JSON context values are redacted if echoed into an assessment'] = static function (): void {
    temporary(static function (string $directory): void {
        analysisEvidence($directory);
        $context = '{"internal_host":"node-private-4711","configuration":"Setting-private-9862"}';
        $runner = new SecurityMaintenance(null, null,
            static fn(string $prompt, array $options): string => 'node-private-4711 and Setting-private-9862',
            static function (string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN' => 'test-only-token', 'COPILOT_MAX_AI_CREDITS' => null,
                     'SECURITY_CONTEXT_DIRECTORY' => contextFixture($directory, $context),
                     'SECURITY_CONTEXT_EXPECTED_REPOSITORY' => 'dof-dss/nidirect-drupal'], static fn() => $runner->analyse($directory));
        $body = file_get_contents($directory . '/pr-body.md');
        truth(!str_contains($body, 'node-private-4711'));
        truth(!str_contains($body, 'Setting-private-9862'));
    });
};

$tests['context manifest rejects cross-project inputs, traversal, duplicate paths and unknown roles'] = static function (): void {
    temporary(static function (string $directory): void {
        $root = contextFixture($directory, 'private fixture');
        $path = $root . '/projects/nidirect/manifest.json';
        $original = json_decode(file_get_contents($path), true);
        foreach ([
            ['path' => '../outside.md', 'role' => 'evidence'],
            ['path' => 'projects/other/context.md', 'role' => 'evidence'],
            ['path' => 'projects/nidirect/context.md', 'role' => 'execute'],
            ['path' => 'AGENTS.md', 'role' => 'instructions'],
        ] as $input) {
            $manifest = $original;
            $manifest['inputs'] = [$input];
            file_put_contents($path, json_encode($manifest));
            rejects(static fn() => \Nidirect\Security\PrivateContext::load($root, 'dof-dss/nidirect-drupal'));
        }
        $original['inputs'][] = $original['inputs'][0];
        file_put_contents($path, json_encode($original));
        rejects(static fn() => \Nidirect\Security\PrivateContext::load($root, 'dof-dss/nidirect-drupal'));
    });
};

$tests['context loader rejects wrong identity, symlinks, missing and oversized files'] = static function (): void {
    temporary(static function (string $directory): void {
        $root = contextFixture($directory, 'private fixture');
        rejects(static fn() => \Nidirect\Security\PrivateContext::load($root, 'other/project'));
        $path = $root . '/projects/nidirect/context.md';
        unlink($path);
        rejects(static fn() => \Nidirect\Security\PrivateContext::load($root, 'dof-dss/nidirect-drupal'));
        file_put_contents($directory . '/outside.md', 'private');
        symlink($directory . '/outside.md', $path);
        rejects(static fn() => \Nidirect\Security\PrivateContext::load($root, 'dof-dss/nidirect-drupal'));
        unlink($path);
        file_put_contents($path, str_repeat('x', 65537));
        rejects(static fn() => \Nidirect\Security\PrivateContext::load($root, 'dof-dss/nidirect-drupal'));
    });
};

$tests['reviewed guidance is distinct from evidence and all private inputs are redacted'] = static function (): void {
    temporary(static function (string $directory): void {
        analysisEvidence($directory);
        $root = contextFixture($directory, 'Private-evidence-7324');
        mkdir($root . '/shared');
        file_put_contents($root . '/shared/security.md', 'Private-guidance-9274 @never-attach');
        $path = $root . '/projects/nidirect/manifest.json';
        $manifest = json_decode(file_get_contents($path), true);
        array_unshift($manifest['inputs'], ['path' => 'shared/security.md', 'role' => 'instructions']);
        file_put_contents($path, json_encode($manifest));
        $runner = new SecurityMaintenance(null, null, static function (string $prompt): string {
            truth(str_contains($prompt, 'Reviewed supplementary guidance'));
            truth(str_contains($prompt, 'Private-guidance-9274'));
            truth(str_contains($prompt, '\\u0040never-attach'));
            truth(str_contains($prompt, 'Private-evidence-7324'));
            return 'Private-evidence-7324 and Private-guidance-9274 @never-attach';
        }, static function (string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN' => 'test-only-token', 'SECURITY_CONTEXT_DIRECTORY' => $root,
            'SECURITY_CONTEXT_EXPECTED_REPOSITORY' => 'dof-dss/nidirect-drupal'],
            static fn() => $runner->analyse($directory));
        $body = file_get_contents($directory . '/pr-body.md');
        truth(!str_contains($body, 'Private-evidence-7324'));
        truth(!str_contains($body, 'Private-guidance-9274'));
        truth(!str_contains(file_get_contents($directory . '/context-provenance.json'), 'Private-evidence-7324'));
    });
};

$tests['feed failure prevents audit or dependency resolution'] = static function (): void {
    temporary(static function (string $directory): void {
        fixtureProject($directory);
        $commands = 0;
        $runner = new SecurityMaintenance(
            static function (string $url): string { throw new RuntimeException('offline'); },
            static function (array $args) use (&$commands): array {
                $commands++;
                throw new RuntimeException('Unexpected command');
            },
        );
        rejects(static fn() => $runner->prepare($directory . '/artifacts'), 'offline');
        same(0, $commands);
    });
};

$tests['RSS signals without ranges remain visible for review'] = static function (): void {
    temporary(static function (string $directory): void {
        fixtureProject($directory);
        $summaries = [];
        $runner = new SecurityMaintenance(
            static fn(string $url): string => feed('<p>Project machine name: token</p>'),
            static fn(array $args): array => ['code' => 0, 'stdout' => '{"advisories":[]}', 'stderr' => ''],
            null,
            static function (string $message) use (&$summaries): void { $summaries[] = $message; },
        );
        $runner->prepare($directory . '/artifacts');
        $evidence = json_decode(file_get_contents($directory . '/artifacts/evidence.json'), true, 512, JSON_THROW_ON_ERROR);
        same(1, count($evidence['rss_requires_review']));
        truth(str_contains(implode('\n', $summaries), 'version-range review'));
    });
};

$tests['RSS-only vulnerabilities drive updates and are rechecked'] = static function (): void {
    temporary(static function (string $directory): void {
        $summaries = [];
        fixtureProject($directory);
        $updated = false;
        $commands = static function (array $args) use ($directory, &$updated): array {
            if (in_array('update', $args, true)) {
                truth(in_array('drupal/token', $args, true));
                truth(!in_array('--ignore-platform-reqs', $args, true));
                file_put_contents($directory . '/composer.lock', json_encode([
                    'packages' => [['name' => 'drupal/token', 'version' => '1.0.1']],
                ], JSON_THROW_ON_ERROR));
                $updated = true;
            }
            $stdout = in_array('audit', $args, true) ? '{"advisories":[]}' : '';
            if (($args[0] ?? '') === 'git') {
                $stdout = "composer.lock\0";
            }
            return ['code' => 0, 'stdout' => $stdout, 'stderr' => ''];
        };
        $runner = new SecurityMaintenance(
            static fn(string $url): string => feed('<p>Project machine name: token</p>'
                . '<div class="field-name-field-affected-versions"><div>Affected versions:</div>'
                . '<div>&lt;1.0.1</div></div>'),
            $commands, null, static function (string $message) use (&$summaries): void { $summaries[] = $message; },
        );
        environment(['GITHUB_OUTPUT' => $directory . '/outputs'], static fn() => $runner->prepare($directory . '/artifacts'));
        truth($updated);
        $evidence = json_decode(file_get_contents($directory . '/artifacts/evidence.json'), true, 512, JSON_THROW_ON_ERROR);
        same('SA-CONTRIB-2026-001', $evidence['advisories'][0]['advisoryId']);
        same('1.0.1', $evidence['changes'][0]['after']);
        same(false, $evidence['rss_after'][0]['affected']);
        truth(str_contains(file_get_contents($directory . '/outputs'), 'changed=true'));
        truth(is_file($directory . '/artifacts/composer.lock'));
        $summary = implode("\n", $summaries);
        truth(str_contains($summary, '<summary>Dependency changes and check results</summary>'));
        truth(!str_contains($summary, '### Remaining review'));
        truth(str_contains($summary, '**1 packages updated.**'));
    });
};

$tests['subprocesses preserve exit codes and drain both output streams'] = static function (): void {
    $method = new ReflectionMethod(SecurityMaintenance::class, 'runCommand');
    $result = $method->invoke(new SecurityMaintenance(), [PHP_BINARY, '-r',
        'fwrite(STDOUT, str_repeat("a", 100000)); fwrite(STDERR, str_repeat("b", 100000)); exit(7);']);
    same(7, $result['code']);
    same(str_repeat('a', 100000), $result['stdout']);
    same(str_repeat('b', 100000), $result['stderr']);
};

$tests['subprocess input over 128 KiB is streamed without shell or argv expansion'] = static function (): void {
    $input = str_repeat('bounded evidence @/does-not-exist; ', 6000);
    truth(strlen($input) > 131072);
    $method = new ReflectionMethod(SecurityMaintenance::class, 'runCommand');
    $result = $method->invoke(new SecurityMaintenance(), [PHP_BINARY, '-r',
        '$input = stream_get_contents(STDIN); fwrite(STDOUT, $input); fwrite(STDERR, "complete");'], $input);
    same(0, $result['code']);
    same($input, $result['stdout']);
    same('complete', $result['stderr']);
};

putenv('GITHUB_STEP_SUMMARY');

$tests['AI evidence removes duplicate prose but preserves fallback text and all advisory pages'] = static function () use ($security): void {
    temporary(static function (string $directory) use ($security): void {
        analysisEvidence($directory);
        $evidence = json_decode(file_get_contents($directory . '/evidence.json'), true);
        $evidence['drupal_advisory_text'] = [['url' => 'https://www.drupal.org/sa-core-2026-019', 'text' => 'Full advisory and mitigation']];
        $evidence['feed_entries'] = [
            ['url' => 'https://www.drupal.org/sa-core-2026-019', 'description' => 'Duplicated prose', 'severity' => 'critical', 'affectedVersions' => '<11.4.14'],
            ['url' => 'https://www.drupal.org/sa-core-2026-018', 'description' => 'Only available prose'],
        ];
        $public = $security->analysisEvidence($evidence);
        truth(!isset($public['feed_entries'][0]['description']));
        same('critical', $public['feed_entries'][0]['severity']);
        same('<11.4.14', $public['feed_entries'][0]['affectedVersions']);
        same('Only available prose', $public['feed_entries'][1]['description']);
        same($evidence['drupal_advisory_text'], $public['drupal_advisory_text']);
        same('Duplicated prose', $evidence['feed_entries'][0]['description']);
    });
};

$tests['AI compaction retains source and distribution changes and identifies metadata churn'] = static function () use ($security): void {
    $old = ['meta' => package('1.0.0'), 'source' => package('1.0.0'), 'dist' => package('1.0.0'), 'upgrade' => package('1.0.0')];
    $new = $old;
    $new['meta']['description'] = 'New metadata';
    $new['source']['source']['url'] = 'https://example.org/new-source';
    $new['dist']['dist'] = ['reference' => 'new-dist'];
    $new['upgrade']['version'] = '1.0.1';
    $changes = $security->packageChanges($old, $new);
    same(4, count($changes));
    $public = $security->analysisEvidence(['advisories'=>[], 'changes'=>$changes, 'checks'=>[],
        'remaining_advisories'=>[], 'drupal_advisory_text'=>[], 'feeds'=>[], 'feed_entries'=>[]]);
    same(['meta'], $public['metadata_only_packages']);
    same(3, count($public['changes']));
    $rows = array_map(static fn($row) => array_combine($public['change_fields'], $row), $public['changes']);
    $rows = array_column($rows, null, 'package');
    same(true, $rows['dist']['distribution_changed']);
    same(true, $rows['source']['reference_changed']);
    same('1.0.1', $rows['upgrade']['after']);
};

$tests['oversized AI evidence reports numeric sizes and stops before inference'] = static function (): void {
    temporary(static function (string $directory): void {
        analysisEvidence($directory);
        $evidence = json_decode(file_get_contents($directory . '/evidence.json'), true);
        $evidence['drupal_advisory_text'] = [['url'=>'https://www.drupal.org/sa-core-2026-019', 'text'=>str_repeat('x',180001)]];
        file_put_contents($directory . '/evidence.json', json_encode($evidence));
        $runner = new SecurityMaintenance(null, null,
            static function (): string { throw new RuntimeException('Inference must not run'); }, static function (): void {});
        environment(['COPILOT_GITHUB_TOKEN'=>'test', 'COPILOT_MAX_AI_CREDITS'=>null],
            static fn() => rejects(static fn() => $runner->analyse($directory), 'input budget'));
        $sizes = json_decode(file_get_contents($directory . '/ai-input-sizes.json'), true);
        truth($sizes['total'] > $sizes['limit']);
        foreach ($sizes as $size) { truth(is_int($size)); }
        truth(!is_file($directory . '/pr-body.md'));
    });
};

$tests['core resolution constraints use the core minor for every companion'] = static function () use ($security): void {
    $args = $security->coreReleaseConstraints(['drupal/core'=>package('11.4.14'),
        'drupal/core-dev'=>package('11.5.0-beta1'), 'drupal/core-recommended'=>package('11.4.14')]);
    same(['--with=drupal/core:~11.4.0', '--with=drupal/core-dev:~11.4.0',
        '--with=drupal/core-recommended:~11.4.0'], $args);
};

$tests['no confirmed findings still produce analysis-ready evidence'] = static function (): void {
    temporary(static function (string $directory): void {
        fixtureProject($directory);
        $runner = new SecurityMaintenance(static fn(string $url): string => feed('<p>Project machine name: absent</p>'),
            static fn(array $args): array => ['code'=>0,'stdout'=>'{"advisories":[]}','stderr'=>''],
            null, static function (string $message): void {});
        environment(['GITHUB_OUTPUT'=>$directory.'/outputs'], static fn() => $runner->prepare($directory.'/artifacts'));
        $e = json_decode(file_get_contents($directory.'/artifacts/evidence.json'),true);
        same('no_confirmed_updates',$e['outcome']);
        truth(str_contains(file_get_contents($directory.'/outputs'),"assessment_ready=true\nchanged=false"));
        truth(!is_file($directory.'/artifacts/composer.lock'));
        $client = new SecurityMaintenance(null,null,static function(string $prompt): string {
            truth(str_contains($prompt,'no_confirmed_updates'));
            return '## Overview\nNo affected versions confirmed.';
        },static function(string $message): void {});
        environment(['COPILOT_GITHUB_TOKEN'=>'test-only-token'],static fn() => $client->analyse($directory.'/artifacts'));
        truth(is_file($directory.'/artifacts/pr-body.md'));
    });
};

$tests['failed resolution becomes a blocked briefing with no publishable lockfile'] = static function (): void {
    temporary(static function (string $directory): void {
        fixtureProject($directory);
        $runner = new SecurityMaintenance(static fn(string $url): string => feed('<p>Project machine name: token</p>'
            .'<div class="field-name-field-affected-versions"><div>Affected versions:</div><div>&lt;1.0.1</div></div>'),
            static fn(array $args): array => ['code'=>in_array('update',$args,true)?2:0,
                'stdout'=>'{"advisories":[]}','stderr'=>''],null,static function(string $message): void {});
        environment(['GITHUB_OUTPUT'=>$directory.'/outputs'],static fn() => $runner->prepare($directory.'/artifacts'));
        $e=json_decode(file_get_contents($directory.'/artifacts/evidence.json'),true);
        same('blocked',$e['outcome']);
        truth(count($e['advisories'])>0);
        truth(str_contains($e['blocker'],'resolution failed'));
        truth(str_contains(file_get_contents($directory.'/outputs'),'changed=false'));
        truth(!is_file($directory.'/artifacts/composer.lock'));
    });
};

$tests['advisory selection never treats numeric URL prefixes as advisory IDs'] = static function () use ($security): void {
    truth(!$security->sameAdvisory('https://www.drupal.org/sa-contrib-2026-0ono5m_uqk', 'SA-CONTRIB-2026-0'));
    truth(!$security->sameAdvisory('SA-CONTRIB-2026-0385', 'SA-CONTRIB-2026-0'));
    truth(!$security->sameAdvisory('SA-CORE-2026-0201', 'SA-CORE-2026-020'));
    truth($security->sameAdvisory('SA-CONTRIB-2026-0352', 'SA-CONTRIB-2026-352'));
    truth($security->sameAdvisory('https://classic.drupal.org/sa-core-2026-020', 'SA-CORE-2026-020'));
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
