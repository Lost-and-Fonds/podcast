<?php

declare(strict_types=1);

use Podcast\Experiment\Experiment;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2) . '/experiments/feed/Experiment.php';

function feedFixture(string $name): string
{
    return Experiment::read(dirname(__DIR__) . '/Fixtures/feed/' . $name . '.xml');
}

function feedComparable(array $data): array
{
    usort($data['extensions'], static fn(array $a, array $b): int => strcmp($a['xml'], $b['xml']));

    return $data;
}

it('parses hostile feeds without inventing source fields', function (string $fixture, string $issue): void {
    $catalogue = Experiment::parse(feedFixture($fixture));
    $issues = array_merge(...array_column($catalogue['items'], 'issues'));
    expect(implode(';', $issues))->toContain($issue);
})->with([
    ['missing-guid', 'missing_guid'],
    ['duplicate-guid', 'duplicate_guid'],
    ['missing-enclosure', 'missing_enclosure'],
    ['missing-enclosure-metadata', 'missing_or_suspicious_enclosure_length'],
    ['wrong-mime', 'missing_or_unexpected_enclosure_mime'],
    ['malformed-date', 'missing_or_invalid_date'],
    ['unexpected-date', 'unexpected_date_format'],
    ['normalized-invalid-date', 'date_normalized_with_warnings'],
    ['multiple-enclosures', 'multiple_enclosures'],
    ['missing-itunes', 'missing_explicit_episode_number'],
    ['inconsistent-order', 'not_newest_first'],
]);

it('separates source identity from Laminas fallback identity', function (): void {
    $item = Experiment::parse(feedFixture('missing-guid'))['items'][0];
    expect($item['source']['guid'])->toBeNull()
        ->and($item['normalized']['guid'])->toBeNull()
        ->and($item['laminas']['id'])->toBe('https://youlooknicetoday.fireside.fm/first');
});

it('retains every enclosure while exposing the single Laminas enclosure', function (): void {
    $item = Experiment::parse(feedFixture('multiple-enclosures'))['items'][0];
    expect($item['normalized']['enclosures'])->toHaveCount(2)
        ->and($item['laminas']['enclosure']->url)->toBe('https://example.org/one.mp3');
    expect(fn() => Experiment::generate(Experiment::parse(feedFixture('multiple-enclosures'))))->toThrow(RuntimeException::class);
});

it('rejects invalid XML and DTDs', function (string $fixture): void {
    expect(fn() => Experiment::parse(feedFixture($fixture)))->toThrow(Exception::class);
})->with(['invalid', 'dtd']);

it('preserves optional and unexpected extensions across generation', function (string $fixture): void {
    $before = Experiment::parse(feedFixture($fixture));
    $after = Experiment::parse(Experiment::generate($before));
    expect(Experiment::compare($before, $after)['semantic_differences'])->toBe([]);
    expect(feedComparable($after['items'][0]['normalized']))->toEqual(feedComparable($before['items'][0]['normalized']));
})->with(['ordinary', 'unexpected-namespace', 'missing-itunes', 'unusual', 'wrapped-items']);

it('classifies from explicit evidence and reports ambiguity without forcing expected counts', function (): void {
    expect(Experiment::parse(feedFixture('announcement'))['items'][0]['inferred']['classification'])->toBe('california_king_announcement')
        ->and(Experiment::parse(feedFixture('ordinary'))['items'][0]['inferred']['classification'])->toBe('ylnt_episode')
        ->and(Experiment::parse(feedFixture('ambiguous'))['items'][0]['inferred']['classification'])->toBe('ambiguous')
        ->and(Experiment::report(Experiment::parse(feedFixture('ordinary'))))->toContain('DISCREPANCY');
});

it('refuses unsafe generation rather than silently omitting bad items', function (string $fixture): void {
    expect(fn() => Experiment::generate(Experiment::parse(feedFixture($fixture))))->toThrow(RuntimeException::class);
})->with(['missing-guid', 'duplicate-guid', 'missing-enclosure', 'missing-enclosure-metadata', 'wrong-mime', 'malformed-date', 'unexpected-date', 'normalized-invalid-date']);

it('runs the public derive command offline and checks evidence integrity', function (): void {
    $root = sys_get_temp_dir() . '/podcast-experiment-' . bin2hex(random_bytes(6));
    Experiment::directory($root);
    $xml = feedFixture('ordinary');
    Experiment::write($root . '/source.xml', $xml);
    Experiment::write($root . '/capture.json', Experiment::json(['complete' => true, 'status' => 200, 'sha256' => hash('sha256', $xml)]));
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/experiments/feed/run.php', 'derive', $root, $root . '/derived']);
    $process->mustRun();
    $catalogue = json_decode(Experiment::read($root . '/derived/catalogue.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($catalogue['source_sha256'])->toBe(hash('sha256', $xml))
        ->and($catalogue['items'][0]['normalized']['guid'])->toBe('episode-one')
        ->and(Experiment::read($root . '/derived/reconciliation.md'))->toContain('YLNT episodes: 1')
        ->and(feedComparable(Experiment::parse(Experiment::read($root . '/derived/regenerated.xml'))['items'][0]['normalized']))->toEqual(feedComparable($catalogue['items'][0]['normalized']))
        ->and(Experiment::read($root . '/source.xml'))->toBe($xml)
        ->and(json_decode(Experiment::read($root . '/derived/verification.json'), true)['semantic_differences'])->toBe([]);
    Experiment::write($root . '/source.xml', $xml . 'tampered');
    $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/experiments/feed/run.php', 'derive', $root, $root . '/tampered']);
    $process->run();
    expect($process->getExitCode())->toBe(1)->and($process->getErrorOutput())->toContain('digest does not match');

    foreach (glob($root . '/derived/*') as $path) {
        unlink($path);
    }
    rmdir($root . '/derived');
    unlink($root . '/source.xml');
    unlink($root . '/capture.json');
    rmdir($root);
});

it('acquires exact bytes and records redirects, HTTP errors and transport errors through the CLI', function (): void {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $root = sys_get_temp_dir() . '/podcast-http-' . bin2hex(random_bytes(6));
    Experiment::directory($root);
    $server = new Process([PHP_BINARY, '-S', $address, dirname(__DIR__) . '/Fixtures/feed/http-router.php']);
    $server->start();

    try {
        expect($server->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'Development Server')))->toBeTrue();
        $cli = dirname(__DIR__, 2) . '/experiments/feed/run.php';
        $capture = $root . '/ok';
        (new Process([PHP_BINARY, $cli, 'fetch', $capture, 'http://' . $address . '/redirect']))->mustRun();
        $metadata = json_decode(Experiment::read($capture . '/capture.json'), true, flags: JSON_THROW_ON_ERROR);
        expect(Experiment::read($capture . '/source.xml'))->toBe(feedFixture('ordinary'))
            ->and($metadata['sha256'])->toBe(hash('sha256', feedFixture('ordinary')))
            ->and($metadata['status'])->toBe(200)
            ->and($metadata['complete'])->toBeTrue()
            ->and($metadata['redirect_count'])->toBe(1)
            ->and($metadata['final_url'])->toBe('http://' . $address . '/feed')
            ->and($metadata['fetched_at'])->toMatch('/^\d{4}-\d{2}-\d{2}T/')
            ->and(Experiment::read($capture . '/headers.txt'))->toContain('ETag: "fixture-v1"', 'Last-Modified:');
        $derive = new Process([PHP_BINARY, $cli, 'derive', $capture, $root . '/derived']);
        $derive->mustRun();
        expect(Experiment::parse(Experiment::read($root . '/derived/regenerated.xml'))['items'][0]['normalized']['guid'])->toBe('episode-one');

        foreach (['unavailable' => 503, 'loop' => 302, 'oversize' => 200] as $endpoint => $status) {
            $process = new Process([PHP_BINARY, $cli, 'fetch', $root . '/' . $endpoint, 'http://' . $address . '/' . $endpoint]);
            $process->run();
            $metadata = json_decode(Experiment::read($root . '/' . $endpoint . '/capture.json'), true, flags: JSON_THROW_ON_ERROR);
            expect($process->getExitCode())->toBe(1)->and($metadata['status'])->toBe($status);
        }
        $oversize = json_decode(Experiment::read($root . '/oversize/capture.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($oversize['complete'])->toBeFalse()->and($oversize['bytes'])->toBeLessThanOrEqual(8 * 1024 * 1024);
        $process = new Process([PHP_BINARY, $cli, 'derive', $root . '/unavailable', $root . '/failed-output']);
        $process->run();
        expect($process->getExitCode())->toBe(1)->and(is_dir($root . '/failed-output'))->toBeFalse();
        expect(Experiment::read($root . '/unavailable/source.xml'))->toBe('temporarily unavailable');
        $server->stop();
        $process = new Process([PHP_BINARY, $cli, 'fetch', $root . '/offline', 'http://' . $address . '/feed']);
        $process->run();
        $metadata = json_decode(Experiment::read($root . '/offline/capture.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($process->getExitCode())->toBe(1)->and($metadata['complete'])->toBeFalse()->and($metadata['error'])->toBeString();
        $original = Experiment::read($capture . '/source.xml');
        $process = new Process([PHP_BINARY, $cli, 'fetch', $capture, 'http://' . $address . '/feed']);
        $process->run();
        expect($process->getExitCode())->toBe(1)->and(Experiment::read($capture . '/source.xml'))->toBe($original);
    } finally {
        $server->stop();

        foreach (glob($root . '/*') as $directory) {
            foreach (glob($directory . '/*') as $path) {
                unlink($path);
            }
            rmdir($directory);
        }
        rmdir($root);
    }
});
