<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Experiment.php';
require __DIR__ . '/TickerTapeEvidence.php';

use Composer\InstalledVersions;
use Podcast\Experiment\Experiment;
use Podcast\Experiment\TickerTapeEvidence;
use TickerTape\Feed;
use TickerTape\ParseException;

try {
    if (! isset($argv[1], $argv[2]) || isset($argv[3])) {
        throw new RuntimeException('Usage: inspect-ticker-tape.php CAPTURE_DIRECTORY NEW_OUTPUT_DIRECTORY');
    }

    $capture = json_decode(Experiment::read($argv[1] . '/capture.json'), true, flags: JSON_THROW_ON_ERROR);
    $xml = Experiment::read($argv[1] . '/source.xml');
    $sha256 = hash('sha256', $xml);

    if (($capture['complete'] ?? null) !== true
        || ! is_int($capture['status'] ?? null) || $capture['status'] < 200 || $capture['status'] >= 300
        || ! is_string($capture['sha256'] ?? null) || ! hash_equals($capture['sha256'], $sha256)
    ) {
        throw new RuntimeException('Capture is unsuccessful, incomplete or digest-mismatched.');
    }

    $report = [
        'source_sha256' => $sha256,
        'php' => PHP_VERSION,
        'libxml' => LIBXML_LOADED_VERSION,
        'ticker_tape' => InstalledVersions::getPrettyVersion('lost-and-fonds/ticker-tape'),
    ];

    try {
        $feed = Feed::parse($xml);
        $report += ['status' => 'accepted', ...TickerTapeEvidence::fromFeed($feed)];
    } catch (ParseException $error) {
        $report += ['status' => 'rejected', 'issues' => array_map(TickerTapeEvidence::diagnostic(...), $error->issues)];
    }

    Experiment::directory($argv[2]);
    Experiment::write($argv[2] . '/ticker-tape.json', Experiment::json($report));

    if ($report['status'] === 'rejected') {
        fwrite(STDERR, 'Feed parse failed (' . $report['issues'][0]['code'] . '); see ticker-tape.json.' . PHP_EOL);
        exit(1);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
