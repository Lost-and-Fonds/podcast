<?php

declare(strict_types=1);

use Podcast\Experiment\Comparison;
use Podcast\Experiment\DomReader;
use Podcast\Experiment\Experiment;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2) . '/experiments/feed/comparison/bootstrap.php';

function domFeedFixture(string $name): string
{
    return Experiment::read(dirname(__DIR__) . '/Fixtures/feed/' . $name . '.xml');
}

$domCases = [];

foreach (glob(dirname(__DIR__) . '/Fixtures/feed/*.xml') as $fixture) {
    foreach (['dom', 'laminas'] as $reader) {
        $domCases[] = [basename($fixture, '.xml'), $reader];
    }
}

it('compares DOM and native Laminas across the existing hostile feed fixtures', function (string $fixture, string $reader): void {
    $result = Comparison::observe($reader, domFeedFixture($fixture));
    $status = match (true) {
        $fixture === 'dtd' => 'blocked_by_harness',
        in_array($fixture, ['invalid', 'safe-internal-entity'], true), $fixture === 'wrapped-items' && $reader === 'dom' => 'rejected',
        default => 'accepted',
    };
    expect($result['status'])->toBe($status);

    if ($status === 'accepted') {
        expect($result['items'])->toHaveCount(in_array($fixture, ['duplicate-guid', 'inconsistent-order'], true) ? 2 : 1);
    }
})->with($domCases);

it('preserves every enclosure and leaves missing source metadata absent', function (): void {
    $dom = DomReader::read(domFeedFixture('multiple-enclosures'))['items'][0];
    $library = Comparison::observe('laminas', domFeedFixture('multiple-enclosures'))['items'][0];
    expect($dom['enclosures'])->toHaveCount(2)->and($dom['issues'])->toContain('multiple_enclosures')
        ->and($library['enclosures'])->toHaveCount(1);
    $dom = DomReader::read(domFeedFixture('missing-enclosure-metadata'))['items'][0];
    expect($dom['enclosures'][0]['type'])->toBeNull()->and($dom['enclosures'][0]['length'])->toBeNull();
    $dom = DomReader::read(domFeedFixture('missing-guid'))['items'][0];
    $library = Comparison::observe('laminas', domFeedFixture('missing-guid'))['items'][0];
    expect($dom['id'])->toBeNull()->and($dom['issues'])->toContain('missing_guid')
        ->and($library['id'])->toBe('https://youlooknicetoday.fireside.fm/first');
});

it('keeps original HTML representations and does not fall back between description and full content', function (): void {
    $dom = DomReader::read(domFeedFixture('distinct-content'))['items'][0];
    expect($dom['description'])->toBe('<p>Hello &amp; goodbye</p>')
        ->and($dom['content'])->toBe('<p>Full content &amp; detail</p>');
    $dom = DomReader::read(domFeedFixture('ordinary'))['items'][0];
    $library = Comparison::observe('laminas', domFeedFixture('ordinary'))['items'][0];
    expect($dom['content'])->toBeNull()->and($library['content'])->toBe($dom['description']);
});

it('matches namespace URIs rather than publisher prefixes and retains unknown nested metadata', function (): void {
    $dom = DomReader::read(domFeedFixture('namespace-alias'))['items'][0];
    expect($dom['itunes']['episode'])->toBe('1')->and($dom['artwork'])->toBe('https://example.org/art.jpg?v=2');
    $rebound = str_replace('<item>', '<item xmlns:itunes="urn:wrong">', domFeedFixture('namespace-alias'));
    expect(DomReader::read($rebound)['items'][0]['itunes']['episode'])->toBe('1');
    $dom = DomReader::read(domFeedFixture('unexpected-namespace'))['items'][0];
    $fields = array_values(array_filter($dom['source']['fields'], static fn(array $field): bool => $field['namespace'] === 'urn:unexpected'));
    expect($fields[0]['name'])->toBe('rating')->and($fields[0]['attributes']['scale'])->toBe('5')
        ->and($fields[0]['xml'])->toContain('odd:value', 'urn:unexpected');
    $dom = DomReader::read(domFeedFixture('repeated-extensions'))['items'][0];
    expect(array_values(array_filter($dom['source']['fields'], static fn(array $field): bool => $field['name'] === 'person')))->toHaveCount(2);
});

it('preserves RSS GUID defaults and optional explicit-value spellings', function (): void {
    $item = DomReader::read(domFeedFixture('guid-default'))['items'][0];
    expect($item['source']['guid_is_permalink'])->toBeNull()->and($item['guid_is_permalink'])->toBeTrue();
    $item = DomReader::read(domFeedFixture('missing-itunes'))['items'][0];
    expect($item['itunes']['explicit'])->toBeNull()->and($item['itunes']['season'])->toBeNull();
    $item = DomReader::read(domFeedFixture('explicit-values'))['items'][0];
    expect($item['itunes']['explicit'])->toBe('yes');
});

it('does not invent dates or accept calendar rollovers', function (): void {
    foreach (['malformed-date', 'normalized-invalid-date', 'missing-date'] as $fixture) {
        $dom = DomReader::read(domFeedFixture($fixture))['items'][0];
        expect($dom['published_at'])->toBeNull()->and($dom['issues'])->not->toBe([]);
    }
    $library = Comparison::observe('laminas', domFeedFixture('normalized-invalid-date'))['items'][0];
    expect($library['published_at'])->toBe('2023-03-03T12:00:00+00:00');
    $iso = DomReader::read(domFeedFixture('unexpected-date'))['items'][0];
    expect($iso['published_at'])->toBe('2019-01-01T12:00:00+00:00')->and($iso['issues'])->toContain('non_rss_date_format');
});

it('handles numeric offsets and two-digit years without depending on the process timezone', function (): void {
    $xml = str_replace('Tue, 01 Jan 2019 12:00:00 +0000', 'Tue, 01 Jan 19 12:00:00 +1300', domFeedFixture('ordinary'));
    expect(DomReader::read($xml)['items'][0]['published_at'])->toBe('2018-12-31T23:00:00+00:00');
    $xml = str_replace('Tue, 01 Jan 2019', 'Mon, 01 Jan 2019', domFeedFixture('ordinary'));
    $item = DomReader::read($xml)['items'][0];
    expect($item['published_at'])->toBeNull()->and($item['issues'])->toContain('weekday_mismatch');
});

it('retains duplicate identities and source order while flagging them', function (): void {
    $dom = DomReader::read(domFeedFixture('duplicate-guid'));
    expect($dom['items'])->toHaveCount(2)->and($dom['items'][1]['issues'])->toContain('duplicate_guid: first item 1');
    $dom = DomReader::read(domFeedFixture('inconsistent-order'));
    expect(array_column($dom['items'], 'id'))->toBe(['episode-one', 'episode-two'])
        ->and($dom['items'][1]['issues'])->toContain('not_newest_first');
});

it('retains duplicate singleton fields without hiding the selection rule', function (): void {
    $xml = str_replace('</item>', '<guid isPermaLink="false">second-guid</guid></item>', domFeedFixture('ordinary'));
    $item = DomReader::read($xml)['items'][0];
    expect($item['id'])->toBe('episode-one')->and($item['issues'])->toContain('multiple_single_value_fields: guid')
        ->and(array_filter($item['source']['fields'], static fn(array $field): bool => $field['name'] === 'guid'))->toHaveCount(2);
});

it('rejects invalid structures, unbound namespaces, and DTDs including UTF-16', function (): void {
    foreach (['invalid', 'dtd', 'safe-internal-entity', 'wrapped-items'] as $fixture) {
        expect(fn() => DomReader::read(domFeedFixture($fixture)))->toThrow(RuntimeException::class);
    }
    $xml = str_replace('xmlns:itunes=', 'xmlns:unused=', domFeedFixture('ordinary'));
    expect(fn() => DomReader::read($xml))->toThrow(RuntimeException::class, 'Invalid XML');
    $xml = str_replace('encoding="UTF-8"', 'encoding="UTF-16"', domFeedFixture('safe-internal-entity'));
    $xml = "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
    expect(fn() => DomReader::read($xml))->toThrow(RuntimeException::class, 'DTDs');
    expect(fn() => DomReader::read(str_repeat('x', 8 * 1024 * 1024 + 1)))->toThrow(RuntimeException::class, '8 MiB');
    $xml = str_replace('version="2.0"', 'version="0.91"', domFeedFixture('ordinary'));
    expect(fn() => DomReader::read($xml))->toThrow(RuntimeException::class, 'RSS 2.0');
});

it('restores libxml error handling after both successful and failed reads', function (): void {
    $previous = libxml_use_internal_errors(false);

    try {
        DomReader::read(domFeedFixture('ordinary'));
        expect(libxml_use_internal_errors())->toBeFalse();
        expect(fn() => DomReader::read(domFeedFixture('invalid')))->toThrow(RuntimeException::class);
        expect(libxml_use_internal_errors())->toBeFalse();
    } finally {
        libxml_use_internal_errors($previous);
    }
});

it('runs the DOM reader without loading Composer or Laminas', function (): void {
    $reader = dirname(__DIR__, 2) . '/experiments/feed/DomReader.php';
    $fixture = dirname(__DIR__) . '/Fixtures/feed/ordinary.xml';
    $code = 'require $argv[1]; $data = \\Podcast\\Experiment\\DomReader::read(file_get_contents($argv[2])); echo json_encode([$data["items"][0]["id"], class_exists(\Laminas\Feed\Reader\Reader::class, false)]);';
    $process = new Process([PHP_BINARY, '-r', $code, $reader, $fixture]);
    $process->mustRun();
    expect(json_decode($process->getOutput(), true))->toBe(['episode-one', false]);
});

it('runs the public DOM comparison command offline with source integrity and separate reader output', function (): void {
    $root = sys_get_temp_dir() . '/podcast-dom-' . bin2hex(random_bytes(6));
    Experiment::directory($root);
    $xml = domFeedFixture('ordinary');
    Experiment::write($root . '/source.xml', $xml);
    Experiment::write($root . '/capture.json', Experiment::json(['complete' => true, 'status' => 200, 'sha256' => hash('sha256', $xml)]));
    $cli = dirname(__DIR__, 2) . '/experiments/feed/compare-dom.php';

    try {
        (new Process([PHP_BINARY, $cli, $root, $root . '/output']))->mustRun();
        $dom = json_decode(Experiment::read($root . '/output/dom.json'), true, flags: JSON_THROW_ON_ERROR);
        $native = json_decode(Experiment::read($root . '/output/laminas.json'), true, flags: JSON_THROW_ON_ERROR);
        $report = json_decode(Experiment::read($root . '/output/comparison.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($dom['items'][0]['id'])->toBe('episode-one')->and($dom['items'][0]['source']['pubDate'])->toBe('Tue, 01 Jan 2019 12:00:00 +0000')
            ->and($dom['items'][0]['enclosures'][0]['length'])->toBe('123')
            ->and($native['items'][0]['id'])->toBe('episode-one')
            ->and($report['live']['dom']['same_source_id_order'])->toBeTrue()
            ->and($report['fixtures']['multiple-enclosures']['dom']['items'][0]['enclosures'])->toHaveCount(2)
            ->and($report['fixtures']['multiple-enclosures']['laminas']['items'][0]['enclosures'])->toHaveCount(1)
            ->and(Experiment::read($root . '/source.xml'))->toBe($xml);
        Experiment::write($root . '/source.xml', $xml . 'tampered');
        $bad = new Process([PHP_BINARY, $cli, $root, $root . '/bad']);
        $bad->run();
        expect($bad->getExitCode())->toBe(1)->and($bad->getErrorOutput())->toContain('digest-mismatched');
    } finally {
        foreach (glob($root . '/output/*') as $path) {
            unlink($path);
        }
        rmdir($root . '/output');
        unlink($root . '/capture.json');
        unlink($root . '/source.xml');
        rmdir($root);
    }
});
