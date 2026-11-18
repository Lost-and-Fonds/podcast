<?php

declare(strict_types=1);

use Podcast\Experiment\Comparison;
use Podcast\Experiment\Experiment;
use Symfony\Component\Process\Process;

require_once dirname(__DIR__, 2) . '/experiments/feed/comparison/bootstrap.php';

function comparisonFixture(string $name): string
{
    return Experiment::read(dirname(__DIR__) . '/Fixtures/feed/' . $name . '.xml');
}

$comparisonCases = [];

foreach (glob(dirname(__DIR__) . '/Fixtures/feed/*.xml') as $fixture) {
    foreach (['simplepie', 'feedio'] as $library) {
        $comparisonCases[] = [basename($fixture, '.xml'), $library];
    }
}

it('records native acceptance and item retention for every hostile fixture', function (string $fixture, string $library): void {
    $result = Comparison::observe($library, comparisonFixture($fixture));
    $status = match ($fixture) {
        'dtd' => 'blocked_by_harness',
        'invalid' => 'rejected',
        default => 'accepted',
    };
    expect($result['status'])->toBe($status);

    if ($status === 'accepted') {
        $count = match ($fixture) {
            'duplicate-guid', 'inconsistent-order' => 2,
            'wrapped-items' => 0,
            default => 1,
        };
        expect($result['items'])->toHaveCount($count);
    }
})->with($comparisonCases);

it('exposes multiple enclosures and leaves incorrect MIME declarations visible', function (string $library): void {
    $multiple = Comparison::observe($library, comparisonFixture('multiple-enclosures'));
    $wrong = Comparison::observe($library, comparisonFixture('wrong-mime'));
    expect(array_column($multiple['items'][0]['enclosures'], 'url'))->toBe(['https://example.org/one.mp3', 'https://example.org/two.mp3'])
        ->and($wrong['items'][0]['enclosures'][0]['type'])->toBe('text/html');
})->with(['simplepie', 'feedio']);

it('distinguishes SimplePie fallback IDs and dates from the safer source APIs', function (): void {
    $missing = Comparison::observe('simplepie', comparisonFixture('missing-guid'))['items'][0];
    expect($missing['id'])->toMatch('/^[a-f0-9]{32}$/')->and($missing['id_without_fallback'])->toBeNull();
    $started = time();
    $invalid = Comparison::observe('simplepie', comparisonFixture('malformed-date'))['items'][0];
    expect($invalid['date_timestamp'])->toBeNull()
        ->and(strtotime($invalid['published_at']))->toBeGreaterThanOrEqual($started)
        ->and(strtotime($invalid['published_at']))->toBeLessThanOrEqual(time());
});

it('shows FeedIO default ID correction and invalid-date substitution', function (): void {
    expect(Comparison::observe('feedio', comparisonFixture('missing-guid'))['items'][0]['id'])->toBe('https://youlooknicetoday.fireside.fm/first');
    $started = time();
    $invalid = Comparison::observe('feedio', comparisonFixture('malformed-date'))['items'][0];
    expect(strtotime($invalid['published_at']))->toBeGreaterThanOrEqual($started)
        ->and(strtotime($invalid['published_at']))->toBeLessThanOrEqual(time());
    $feed = Comparison::feedioModel(comparisonFixture('missing-date'), ['Last-Modified' => 'Mon, 01 Jan 2024 00:00:00 +0000']);
    $feed->rewind();
    expect($feed->current()->getLastModified()->format('Y'))->toBe('2024');
});

it('records missing enclosure metadata without confusing it with complete source data', function (): void {
    $simple = Comparison::observe('simplepie', comparisonFixture('missing-enclosure'))['items'][0];
    expect($simple['enclosures'])->toHaveCount(1)->and($simple['enclosures'][0]['url'])->toBeNull();
    $simple = Comparison::observe('simplepie', comparisonFixture('missing-enclosure-metadata'))['items'][0];
    $feedio = Comparison::observe('feedio', comparisonFixture('missing-enclosure-metadata'))['items'][0];
    expect($simple['enclosures'][0]['length'])->toBeNull()
        ->and($feedio['enclosures'][0]['length'])->toBe('0')
        ->and($feedio['enclosures'][0]['type'])->toBeNull();
});

it('records SimplePie default sorting separately from source order', function (): void {
    $data = Comparison::observe('simplepie', comparisonFixture('inconsistent-order'));
    expect($data['default_order_ids'])->toBe(['episode-two', 'episode-one'])
        ->and(array_column($data['items'], 'id'))->toBe(['episode-one', 'episode-two']);
});

it('retains raw namespace metadata and repeated values through the appropriate APIs', function (): void {
    $simple = Comparison::observe('simplepie', comparisonFixture('repeated-extensions'))['items'][0];
    $feedio = Comparison::observe('feedio', comparisonFixture('repeated-extensions'))['items'][0];
    $key = 'https://podcastindex.org/namespace/1.0#person';
    expect($simple['tags'][$key])->toHaveCount(2)
        ->and($simple['tags'][$key][1]['attribs']['']['role'])->toBe('guest')
        ->and($feedio['native_array']['elements']['podcast:person'])->toBe('Bob')
        ->and(array_values(array_filter($feedio['elements'], static fn(array $field): bool => $field['name'] === 'podcast:person')))->toHaveCount(2);
    $simple = Comparison::observe('simplepie', comparisonFixture('namespace-alias'))['items'][0];
    expect($simple['tags'][Experiment::ITUNES . '#episode'][0]['data'])->toBe('1');
    $feedio = Comparison::observe('feedio', comparisonFixture('namespace-alias'));
    expect($feedio['feed']['namespaces'])->toBe([])
        ->and($feedio['items'][0]['native_array']['elements']['apple:episode'])->toBe('1');
});

it('separates native HTML convenience fields from retained source tags', function (): void {
    $simple = Comparison::observe('simplepie', comparisonFixture('distinct-content'))['items'][0];
    $feedio = Comparison::observe('feedio', comparisonFixture('distinct-content'))['items'][0];
    expect($simple['content'])->toContain('Full content')
        ->and($simple['tags']['#description'][0]['data'])->toContain('Hello &amp; goodbye')
        ->and($feedio['description'])->toBeNull()
        ->and($feedio['content'])->toContain('Hello & goodbye')
        ->and($feedio['native_array']['elements']['content:encoded'])->toContain('Full content');
});

it('publishes the same complete catalogue through FeedIO optional metadata APIs', function (string $fixture): void {
    $source = Experiment::parse(comparisonFixture($fixture));
    $generated = Comparison::publishFeedio($source, true);
    $audit = Comparison::auditPublication($source, $generated);
    expect($audit['status'])->toBe('valid_xml')->and($audit['semantic_differences'])->toBe([]);
})->with(['ordinary', 'distinct-content', 'repeated-extensions', 'namespace-alias', 'unexpected-namespace', 'html-entities', 'multiple-enclosures', 'missing-itunes', 'wrapped-items']);

it('demonstrates FeedIO unescaped optional values can generate invalid XML', function (): void {
    $source = Experiment::parse(comparisonFixture('html-entities'));
    $audit = Comparison::auditPublication($source, Comparison::publishFeedio($source));
    expect($audit['status'])->toBe('invalid_xml')->and(implode(';', $audit['errors']))->toContain('mdash');
});

it('demonstrates native FeedIO reading and writing does not restore namespace declarations', function (): void {
    $xml = comparisonFixture('ordinary');
    $generated = (new \FeedIo\FeedIo())->toRss(Comparison::feedioModel($xml));
    $audit = Comparison::auditPublication(Experiment::parse($xml), $generated);
    expect($audit['status'])->toBe('invalid_xml')->and(implode(';', $audit['errors']))->toContain('Namespace prefix');
});

it('reports FeedIO invented dates when generating from incomplete catalogue data', function (): void {
    $source = Experiment::parse(comparisonFixture('missing-date'));
    $audit = Comparison::auditPublication($source, Comparison::publishFeedio($source, true));
    expect($audit['status'])->toBe('valid_xml')->and($audit['semantic_differences'])->toContain('item.1.published_at');
});

it('runs the complete comparison CLI offline and saves separate ingest and publishing results', function (): void {
    $root = sys_get_temp_dir() . '/podcast-comparison-' . bin2hex(random_bytes(6));
    Experiment::directory($root);
    $xml = comparisonFixture('ordinary');
    Experiment::write($root . '/source.xml', $xml);
    Experiment::write($root . '/capture.json', Experiment::json(['complete' => true, 'status' => 200, 'sha256' => hash('sha256', $xml)]));

    try {
        $process = new Process([PHP_BINARY, dirname(__DIR__, 2) . '/experiments/feed/comparison/run.php', $root, $root . '/output']);
        $process->mustRun();
        $ingest = json_decode(Experiment::read($root . '/output/ingestion.json'), true, flags: JSON_THROW_ON_ERROR);
        $publish = json_decode(Experiment::read($root . '/output/publishing.json'), true, flags: JSON_THROW_ON_ERROR);
        expect($ingest['source_sha256'])->toBe(hash('sha256', $xml))
            ->and($ingest['live']['simplepie']['audit']['same_source_id_order'])->toBeTrue()
            ->and($ingest['live']['feedio']['audit']['same_source_id_order'])->toBeTrue()
            ->and($ingest['fixtures']['multiple-enclosures']['simplepie']['items'][0]['enclosures'])->toHaveCount(2)
            ->and($ingest['live']['poddle']['audit']['same_source_id_order'])->toBeTrue()
            ->and($ingest['live']['ceus']['audit']['same_source_id_order'])->toBeTrue()
            ->and($publish['poddle']['status'])->toBe('unsupported')
            ->and($publish['ceus']['catalogue-builtins']['status'])->toBe('valid_xml')
            ->and(Experiment::parse(Experiment::read($root . '/output/ceus-catalogue.xml'))['items'][0]['normalized']['enclosures'][0]['url'])->toBe('https://example.org/one.mp3')
            ->and($publish['simplepie']['status'])->toBe('unsupported')
            ->and($publish['feedio']['catalogue-escaped']['semantic_differences'])->toBe([])
            ->and($publish['feedio']['native-roundtrip']['status'])->toBe('invalid_xml')
            ->and(Experiment::read($root . '/source.xml'))->toBe($xml);
    } finally {
        foreach (glob($root . '/output/*') as $path) {
            unlink($path);
        }
        rmdir($root . '/output');
        unlink($root . '/source.xml');
        unlink($root . '/capture.json');
        rmdir($root);
    }
});

it('retains unexpected namespace attributes and nested values through native low-level APIs', function (): void {
    $simple = Comparison::observe('simplepie', comparisonFixture('unexpected-namespace'))['items'][0];
    $feedio = Comparison::observe('feedio', comparisonFixture('unexpected-namespace'))['items'][0];
    $rating = array_values(array_filter($feedio['elements'], static fn(array $field): bool => $field['name'] === 'odd:rating'))[0];
    expect($simple['tags']['urn:unexpected#rating'][0]['attribs']['']['scale'])->toBe('5')
        ->and($simple['tags']['urn:unexpected#rating'][0]['child']['urn:unexpected']['value'][0]['data'])->toBe('4')
        ->and($rating['attributes']['scale'])->toBe('5')
        ->and($rating['children'][0]['value'])->toBe('4');
});

it('shows FeedIO writer does not reject missing mandatory RSS channel metadata', function (): void {
    $generated = (new \FeedIo\FeedIo())->toRss(new \FeedIo\Feed());
    $audit = Comparison::auditPublication(Experiment::parse(comparisonFixture('ordinary')), $generated);
    expect($audit['rss_structure_issues'])->toContain('missing_channel_title', 'missing_channel_description');
    $document = new DOMDocument();
    expect($document->loadXML($generated))->toBeTrue()
        ->and($document->getElementsByTagName('title')->length)->toBe(0)
        ->and($document->getElementsByTagName('description')->length)->toBe(0);
});

it('distinguishes lossless enclosure serialization from podcast RSS validity', function (): void {
    $source = Experiment::parse(comparisonFixture('multiple-enclosures'));
    $audit = Comparison::auditPublication($source, Comparison::publishFeedio($source, true));
    expect($audit['semantic_differences'])->toBe([])->and($audit['podcast_issues'])->toContain('item.1.multiple_enclosures');
});

$additionalCases = [];

foreach (glob(dirname(__DIR__) . '/Fixtures/feed/*.xml') as $fixture) {
    foreach (['poddle', 'poddle-lenient', 'ceus'] as $library) {
        $additionalCases[] = [basename($fixture, '.xml'), $library];
    }
}

it('records Poddle strict, Poddle lenient and CeusMedia against the same fixture matrix', function (string $fixture, string $library): void {
    $invalidEpisode = in_array($fixture, ['missing-guid', 'missing-enclosure', 'missing-enclosure-metadata', 'malformed-date', 'unexpected-date', 'multiple-enclosures'], true);
    $status = match (true) {
        $fixture === 'dtd' => 'blocked_by_harness',
        $fixture === 'invalid', $library === 'poddle' && $invalidEpisode => 'rejected',
        default => 'accepted',
    };
    $data = Comparison::observe($library, comparisonFixture($fixture));
    expect($data['status'])->toBe($status);

    if ($status === 'accepted') {
        $count = match (true) {
            $library === 'poddle-lenient' && $invalidEpisode => 0,
            $fixture === 'wrapped-items' && $library === 'ceus' => 0,
            in_array($fixture, ['duplicate-guid', 'inconsistent-order'], true) => 2,
            default => 1,
        };
        expect($data['items'])->toHaveCount($count);
    }
})->with($additionalCases);

it('exposes Poddle boolean, optional-field and GUID-default interpretation differences', function (): void {
    $data = Comparison::observe('poddle', comparisonFixture('explicit-values'));
    expect($data['feed']['explicit'])->toBeFalse()
        ->and($data['items'][0]['native_array']['metadata']['explicit'])->toBeFalse();
    $data = Comparison::observe('poddle', comparisonFixture('guid-default'));
    expect($data['items'][0]['guid_is_permalink'])->toBeFalse();
    $data = Comparison::observe('poddle', comparisonFixture('missing-itunes'));
    $poddle = \PhanAn\Poddle\Poddle::fromXml(comparisonFixture('distinct-content'));
    expect($poddle->xmlReader->value('rss.channel.item.content:encoded')->sole())->toContain('Full content');
    expect($data['items'][0]['native_array']['metadata']['explicit'])->toBeFalse()
        ->and($data['preserved_xml_sha256'])->toBe(hash('sha256', comparisonFixture('missing-itunes')));
});

it('exposes CeusMedia native single-enclosure and lenient date/default metadata behaviour', function (): void {
    $data = Comparison::observe('ceus', comparisonFixture('multiple-enclosures'));
    expect($data['items'][0]['enclosures'])->toHaveCount(1)
        ->and($data['items'][0]['enclosures'][0]['url'])->toBe('https://example.org/two.mp3');
    $data = Comparison::observe('ceus', comparisonFixture('missing-enclosure-metadata'));
    expect($data['items'][0]['enclosures'][0]['length'])->toBe(0)
        ->and($data['items'][0]['enclosures'][0]['type'])->toBe('application/octet-stream');
    $data = Comparison::observe('ceus', comparisonFixture('malformed-date'));
    expect($data['items'][0]['published_at'])->toBeNull();
    $data = Comparison::observe('ceus', comparisonFixture('explicit-values'));
    expect($data['feed']['explicit'])->toBeTrue()->and($data['items'][0]['itunes']['explicit'])->toBeTrue();
    $alias = Comparison::observe('poddle', comparisonFixture('namespace-alias'));
    expect($alias['items'][0]['native_array']['metadata']['episode'])->toBeNull();
    $data = Comparison::observe('ceus', comparisonFixture('namespace-alias'));
    expect($data['items'][0]['itunes']['episode'])->toBe(1);
});

it('generates CeusMedia RSS with correct identities, descriptions, content and enclosure metadata', function (): void {
    $source = Experiment::parse(comparisonFixture('distinct-content'));
    $generated = \Podcast\Experiment\AdditionalLibraries::publishCeus($source);
    $after = Experiment::parse($generated);
    $audit = Comparison::auditPublication($source, $generated);
    expect($audit['status'])->toBe('valid_xml')->and($audit['rss_structure_issues'])->toBe([])
        ->and($after['items'][0]['normalized']['guid'])->toBe($source['items'][0]['normalized']['guid'])
        ->and($after['items'][0]['normalized']['description'])->toBe($source['items'][0]['normalized']['description'])
        ->and($after['items'][0]['normalized']['content'])->toBe($source['items'][0]['normalized']['content'])
        ->and($after['items'][0]['normalized']['enclosures'])->toBe($source['items'][0]['normalized']['enclosures'])
        ->and($audit['semantic_differences'])->toContain('item.1.extensions')
        ->and($generated)->not->toContain('podcast:person');
});

it('shows CeusMedia writer escapes entities and validates mandatory channel data', function (): void {
    $source = Experiment::parse(comparisonFixture('html-entities'));
    $generated = \Podcast\Experiment\AdditionalLibraries::publishCeus($source);
    expect(Comparison::auditPublication($source, $generated)['status'])->toBe('valid_xml');
    expect(fn() => \CeusMedia\RSS\Renderer::render(new \CeusMedia\RSS\Model\Channel()))->toThrow(\CeusMedia\RSS\Exception\RenderException::class);
    $source = Experiment::parse(comparisonFixture('multiple-enclosures'));
    expect(fn() => \Podcast\Experiment\AdditionalLibraries::publishCeus($source))->toThrow(RuntimeException::class, 'one enclosure');
});

it('blocks external declarations before candidate parsers even in UTF-16 source bytes', function (string $library): void {
    $xml = str_replace('<!ENTITY example "safe marker">', '<!ENTITY example SYSTEM "file:///nonexistent-podcast-fixture">', comparisonFixture('safe-internal-entity'));
    $xml = str_replace('encoding="UTF-8"', 'encoding="UTF-16"', $xml);
    $xml = "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
    expect(Comparison::observe($library, $xml)['status'])->toBe('blocked_by_harness');
})->with(['simplepie', 'feedio', 'poddle', 'ceus']);
