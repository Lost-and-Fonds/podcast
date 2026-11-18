<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Experiment.php';
require __DIR__ . '/DomReader.php';
require __DIR__ . '/comparison/Comparison.php';

use Podcast\Experiment\Comparison;
use Podcast\Experiment\Experiment;

try {
    if (! isset($argv[1], $argv[2])) {
        throw new RuntimeException('Usage: compare-dom.php CAPTURE_DIRECTORY NEW_OUTPUT_DIRECTORY');
    }
    $capture = json_decode(Experiment::read($argv[1] . '/capture.json'), true, flags: JSON_THROW_ON_ERROR);
    $xml = Experiment::read($argv[1] . '/source.xml');

    if (! $capture['complete'] || $capture['status'] < 200 || $capture['status'] >= 300 || ! hash_equals($capture['sha256'], hash('sha256', $xml))) {
        throw new RuntimeException('Capture is unsuccessful, incomplete or digest-mismatched.');
    }
    Experiment::directory($argv[2]);
    $reference = Experiment::parse($xml);
    Experiment::write($argv[2] . '/laminas-adapted.json', Experiment::json($reference));
    $report = ['source_sha256' => hash('sha256', $xml), 'capture' => $capture, 'php' => PHP_VERSION, 'libxml' => LIBXML_DOTTED_VERSION, 'laminas' => \Composer\InstalledVersions::getPrettyVersion('laminas/laminas-feed'), 'live' => [], 'fixtures' => []];

    foreach (['dom', 'laminas'] as $reader) {
        $native = Comparison::observe($reader, $xml);
        Experiment::write($argv[2] . '/' . $reader . '.json', Experiment::json($native));
        $report['live'][$reader] = Comparison::auditIngestion($reference, $native);

        if ($reader === 'dom' && $native['status'] === 'accepted') {
            $report['live']['dom']['source_item_fields_equal_adapter'] = array_column(array_column($native['items'], 'source'), 'fields') === array_column(array_column($reference['items'], 'source'), 'fields');
            $report['live']['dom']['source_channel_fields_equal_adapter'] = $native['feed']['source_fields'] === $reference['feed']['source_fields'];
            $report['live']['dom']['issue_totals'] = array_count_values(array_merge([], ...array_column($native['items'], 'issues')));
        }
    }

    foreach (glob(dirname(__DIR__, 2) . '/tests/Fixtures/feed/*.xml') as $fixture) {
        $bytes = Experiment::read($fixture);
        $case = [];

        foreach (['dom', 'laminas'] as $reader) {
            $case[$reader] = Comparison::observe($reader, $bytes);
        }

        try {
            $catalogue = Experiment::parse($bytes);
            $case['laminas_adapted'] = ['status' => 'accepted', 'item_count' => count($catalogue['items']), 'issues' => array_column($catalogue['items'], 'issues')];
        } catch (Throwable $error) {
            $case['laminas_adapted'] = ['status' => 'rejected', 'error' => $error->getMessage()];
        }
        $report['fixtures'][basename($fixture, '.xml')] = $case;
    }
    Experiment::write($argv[2] . '/comparison.json', Experiment::json($report));
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}
