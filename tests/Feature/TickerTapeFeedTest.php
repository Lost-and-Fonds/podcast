<?php

declare(strict_types=1);

use Podcast\Experiment\Experiment;
use Symfony\Component\Process\Process;
use TickerTape\Feed;
use TickerTape\ParseException;
use TickerTape\Validity;

require_once dirname(__DIR__, 2) . '/experiments/feed/Experiment.php';

/**
 * Load one of the feed experiment's retained synthetic cases.
 */
function tickerTapeFixture(string $name): string
{
    return Experiment::read(dirname(__DIR__) . "/Fixtures/feed/$name.xml");
}

it('keeps source identity and order on each traversal', function (): void {
    $feed = Feed::parse(tickerTapeFixture('inconsistent-order'));

    foreach ($feed->items as $item) {
        expect($item->guid->value)->toBe('episode-one');

        break;
    }
    $getIds = static fn(): array => array_map(static fn($item) => $item->guid->value, iterator_to_array($feed->items));
    expect($getIds())->toBe(['episode-one', 'episode-two'])->and($getIds())->toBe(['episode-one', 'episode-two']);
    $duplicates = Feed::parse(tickerTapeFixture('duplicate-guid'));
    expect(array_map(static fn($item) => $item->guid->value, iterator_to_array($duplicates->items)))
        ->toBe(['episode-one', 'episode-one']);
});

it('keeps missing identities distinct from duplicate declarations', function (): void {
    $missing = iterator_to_array(Feed::parse(tickerTapeFixture('missing-guid'))->items)[0];
    expect($missing->guid->validity)->toBe(Validity::Absent)
        ->and($missing->guid->raw)->toBeNull()->and($missing->guid->value)->toBeNull();
    $default = iterator_to_array(Feed::parse(tickerTapeFixture('guid-default'))->items)[0];
    expect($default->guidIsPermaLink->validity)->toBe(Validity::Absent);
    $xml = str_replace('</item>', '<guid isPermaLink="false">another</guid></item>', tickerTapeFixture('ordinary'));
    $repeated = iterator_to_array(Feed::parse($xml)->items)[0];
    expect($repeated->guid->validity)->toBe(Validity::Ambiguous)
        ->and($repeated->guid->raw)->toBeNull()->and($repeated->guid->value)->toBeNull()
        ->and(array_column($repeated->guid->issues, 'code'))->toBe(['field.repeated', 'field.repeated'])
        ->and(array_map(static fn($element) => $element->text(), $repeated->source->elements('guid')))
        ->toBe(['episode-one', 'another']);
});

it('keeps all enclosure declarations and distinguishes missing attributes from valid claims', function (): void {
    $item = iterator_to_array(Feed::parse(tickerTapeFixture('multiple-enclosures'))->items)[0];
    expect(array_map(static fn($enclosure) => $enclosure->url->value, $item->enclosures))
        ->toBe(['https://example.org/one.mp3', 'https://example.org/two.mp3'])
        ->and($item->enclosures[0]->length->raw)->toBe('123')
        ->and($item->enclosures[0]->length->value)->toBe(123);
    $enclosure = iterator_to_array(Feed::parse(tickerTapeFixture('missing-enclosure-metadata'))->items)[0]->enclosures[0];
    expect($enclosure->url->isValid())->toBeTrue()
        ->and($enclosure->length->validity)->toBe(Validity::Absent)
        ->and($enclosure->type->validity)->toBe(Validity::Absent)
        ->and($enclosure->length->issues[0]->code)->toBe('field.required');
    $enclosure = iterator_to_array(Feed::parse(tickerTapeFixture('wrong-mime'))->items)[0]->enclosures[0];
    expect($enclosure->type->isValid())->toBeTrue()->and($enclosure->type->value)->toBe('text/html');
});

it('keeps description and full content independent and reads extensions by namespace URI', function (): void {
    $item = iterator_to_array(Feed::parse(tickerTapeFixture('distinct-content'))->items)[0];
    expect($item->description->value)->toBe('<p>Hello &amp; goodbye</p>')
        ->and($item->content->value)->toBe('<p>Full content &amp; detail</p>');
    $item = iterator_to_array(Feed::parse(tickerTapeFixture('ordinary'))->items)[0];
    expect($item->content->validity)->toBe(Validity::Absent);
    $xml = str_replace('<item>', '<item xmlns:itunes="urn:wrong">', tickerTapeFixture('namespace-alias'));
    $item = iterator_to_array(Feed::parse($xml)->items)[0];
    expect($item->source->elements('episode', Experiment::ITUNES)[0]->text())->toBe('1')
        ->and($item->source->elements('episode', 'urn:wrong'))->toBe([]);
    $item = iterator_to_array(Feed::parse(tickerTapeFixture('unexpected-namespace'))->items)[0];
    $rating = $item->source->elements('rating', 'urn:unexpected')[0];
    expect($rating->attribute('scale')?->value)->toBe('5')->and($rating->elements('value', 'urn:unexpected'))->toHaveCount(1);
    $item = iterator_to_array(Feed::parse(tickerTapeFixture('repeated-extensions'))->items)[0];
    expect($item->source->elements('person', 'https://podcastindex.org/namespace/1.0'))->toHaveCount(2);
});

it('preserves date validity and warnings without dropping items', function (?string $date, Validity $validity, ?string $issue): void {
    $xml = preg_replace('~<pubDate>.*?</pubDate>~', $date === null ? '' : "<pubDate>$date</pubDate>", tickerTapeFixture('ordinary'));
    $items = iterator_to_array(Feed::parse($xml)->items);
    expect($items)->toHaveCount(1);
    $publishedAt = $items[0]->publishedAt;
    expect($publishedAt->raw)->toBe($date)
        ->and($publishedAt->validity)->toBe($validity)
        ->and($publishedAt->issues[0]->code ?? null)->toBe($issue)
        ->and($publishedAt->value?->format(DATE_ATOM))->toBe($validity === Validity::Valid ? '2019-01-01T12:00:00+13:00' : null);
})->with([
    'absent' => [null, Validity::Absent, null],
    'invalid calendar' => ['Fri, 31 Feb 2023 12:00:00 GMT', Validity::Invalid, 'date.invalid-calendar-date'],
    'ambiguous zone' => ['Tue, 01 Jan 2019 12:00:00', Validity::Ambiguous, 'date.missing-zone'],
    'unsupported ISO' => ['2019-01-01T12:00:00Z', Validity::Unsupported, 'date.unsupported-format'],
    'valid with warning' => ['Mon, 01 Jan 2019 12:00:00 +1300', Validity::Valid, 'date.weekday-mismatch'],
]);

it('reads or rejects each retained synthetic capture at the expected boundary', function (string $name): void {
    $xml = tickerTapeFixture($name);
    $codes = match ($name) {
        'invalid' => ['xml.malformed'],
        // This fixture also has a misplaced XML declaration; either failure is fatal.
        'dtd' => ['xml.malformed', 'xml.dtd-disallowed'],
        'safe-internal-entity' => ['xml.dtd-disallowed'],
        default => [],
    };

    if ($codes !== []) {
        expect(fn() => Feed::parse($xml))->toThrow(function (ParseException $exception) use ($codes): void {
            expect($exception->issues[0]->code)->toBeIn($codes);
        });

        return;
    }

    expect(iterator_to_array(Feed::parse($xml)->items))->toHaveCount(match ($name) {
        'wrapped-items' => 0,
        'duplicate-guid', 'inconsistent-order' => 2,
        default => 1,
    });
})->with(array_map(static fn(string $path): string => basename($path, '.xml'), glob(dirname(__DIR__) . '/Fixtures/feed/*.xml')));

it('never promotes wrapped entries and accepts a genuinely empty feed', function (): void {
    $feed = Feed::parse(tickerTapeFixture('wrapped-items'));
    expect(iterator_to_array($feed->items))->toBe([])
        ->and($feed->source->elements('items')[0]->elements('item'))->toHaveCount(1);
    $empty = preg_replace('~<items>.*?</items>~s', '', tickerTapeFixture('wrapped-items'));
    $feed = Feed::parse($empty);
    expect(iterator_to_array($feed->items))->toBe([])->and($feed->issues)->toBe([]);
});

it('writes structured evidence for accepted and rejected captures and refuses altered bytes', function (): void {
    $root = sys_get_temp_dir() . '/podcast-ticker-tape-' . bin2hex(random_bytes(6));
    Experiment::directory($root);
    $cli = dirname(__DIR__, 2) . '/experiments/feed/inspect-ticker-tape.php';

    try {
        foreach (['missing-enclosure-metadata' => 0, 'invalid' => 1] as $fixture => $exit) {
            $xml = tickerTapeFixture($fixture);
            Experiment::write($root . '/source.xml', $xml);
            Experiment::write($root . '/capture.json', Experiment::json(['complete' => true, 'status' => 200, 'sha256' => hash('sha256', $xml)]));
            $process = new Process([PHP_BINARY, $cli, $root, "$root/$fixture"]);
            expect($process->run())->toBe($exit)
                ->and(Experiment::read($root . '/source.xml'))->toBe($xml);
            $report = json_decode(Experiment::read("$root/$fixture/ticker-tape.json"), true, flags: JSON_THROW_ON_ERROR);
            expect($report['source_sha256'])->toBe(hash('sha256', $xml));

            if ($exit === 0) {
                $item = $report['items'][0];
                expect($report['status'])->toBe('accepted')
                    ->and($item['guid']['value'])->toBe('episode-one')
                    ->and($item['enclosures'][0]['length']['raw'])->toBeNull()
                    ->and($item['enclosures'][0]['length']['validity'])->toBe('Absent')
                    ->and($item['enclosures'][0]['length']['issues'][0]['path'])->toStartWith('/*[')
                    ->and($report['source']['name'])->toBe('rss');
            } else {
                expect($report['status'])->toBe('rejected')
                    ->and($report)->not->toHaveKey('items')
                    ->and($report['issues'][0]['code'])->toBe('xml.malformed')
                    ->and($report['issues'][0]['line'])->toBeInt();
            }
        }
        Experiment::write($root . '/source.xml', 'tampered');
        $process = new Process([PHP_BINARY, $cli, $root, "$root/bad"]);
        expect($process->run())->toBe(1)
            ->and($process->getErrorOutput())->toContain('digest-mismatched')
            ->and(file_exists("$root/bad"))->toBeFalse();
    } finally {
        foreach (glob($root . '/*/ticker-tape.json') as $path) {
            unlink($path);
            rmdir(dirname($path));
        }
        unlink($root . '/capture.json');
        unlink($root . '/source.xml');
        rmdir($root);
    }
});
