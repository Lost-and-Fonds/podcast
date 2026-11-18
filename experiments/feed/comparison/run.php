<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

use Podcast\Experiment\Comparison;
use Podcast\Experiment\AdditionalLibraries;
use Podcast\Experiment\Experiment;

try {
    if (! isset($argv[1], $argv[2])) {
        throw new RuntimeException('Usage: comparison/run.php CAPTURE_DIRECTORY NEW_OUTPUT_DIRECTORY');
    }
    $capture = json_decode(Experiment::read($argv[1] . '/capture.json'), true, flags: JSON_THROW_ON_ERROR);
    $xml = Experiment::read($argv[1] . '/source.xml');

    if (! $capture['complete'] || $capture['status'] < 200 || $capture['status'] >= 300 || ! hash_equals($capture['sha256'], hash('sha256', $xml))) {
        throw new RuntimeException('Capture is unsuccessful, incomplete or digest-mismatched.');
    }
    Experiment::directory($argv[2]);
    $catalogue = Experiment::parse($xml);
    $ingestion = ['source_sha256' => hash('sha256', $xml), 'php' => PHP_VERSION, 'versions' => ['simplepie' => \SimplePie\SimplePie::VERSION, 'feedio' => \Composer\InstalledVersions::getPrettyVersion('php-feed-io/feed-io'), 'poddle' => \Composer\InstalledVersions::getPrettyVersion('phanan/poddle'), 'ceus' => \Composer\InstalledVersions::getPrettyVersion('ceus-media/rss')], 'live' => [], 'fixtures' => []];
    $publishing = ['source_sha256' => hash('sha256', $xml), 'versions' => $ingestion['versions'], 'simplepie' => ['status' => 'unsupported', 'reason' => 'Reader only; no RSS publishing API.'], 'poddle' => ['status' => 'unsupported', 'reason' => 'XML reader and JSON/array serialization, not an RSS writer.'], 'feedio' => [], 'ceus' => [], 'fixtures' => []];

    foreach (['simplepie', 'feedio', 'poddle', 'poddle-lenient', 'ceus'] as $library) {
        $result = Comparison::observe($library, $xml);
        $ingestion['live'][$library] = ['audit' => Comparison::auditIngestion($catalogue, $result), 'native' => $result];
    }

    foreach (['catalogue-raw' => false, 'catalogue-escaped' => true] as $mode => $escape) {
        $generated = Comparison::publishFeedio($catalogue, $escape);
        Experiment::write($argv[2] . '/feedio-' . $mode . '.xml', $generated);
        $publishing['feedio'][$mode] = Comparison::auditPublication($catalogue, $generated);
    }
    $generated = (new \FeedIo\FeedIo())->toRss(Comparison::feedioModel($xml));
    Experiment::write($argv[2] . '/feedio-native-roundtrip.xml', $generated);
    $publishing['feedio']['native-roundtrip'] = Comparison::auditPublication($catalogue, $generated);

    $generated = AdditionalLibraries::publishCeus($catalogue);
    Experiment::write($argv[2] . '/ceus-catalogue.xml', $generated);
    $publishing['ceus']['catalogue-builtins'] = Comparison::auditPublication($catalogue, $generated);
    $generated = \CeusMedia\RSS\Renderer::render(\CeusMedia\RSS\Parser::parse($xml));
    Experiment::write($argv[2] . '/ceus-native-roundtrip.xml', $generated);
    $publishing['ceus']['native-roundtrip'] = Comparison::auditPublication($catalogue, $generated);

    foreach (glob(dirname(__DIR__, 3) . '/tests/Fixtures/feed/*.xml') as $fixture) {
        $name = basename($fixture, '.xml');
        $bytes = Experiment::read($fixture);

        foreach (['simplepie', 'feedio', 'poddle', 'poddle-lenient', 'ceus'] as $library) {
            $ingestion['fixtures'][$name][$library] = Comparison::observe($library, $bytes);
        }

        try {
            $source = Experiment::parse($bytes);
            $publishing['fixtures'][$name]['feedio'] = Comparison::auditPublication($source, Comparison::publishFeedio($source, true));

            try {
                $publishing['fixtures'][$name]['ceus'] = Comparison::auditPublication($source, AdditionalLibraries::publishCeus($source));
            } catch (Throwable $error) {
                $publishing['fixtures'][$name]['ceus'] = ['status' => 'mapping_refused', 'reason' => $error->getMessage()];
            }
        } catch (Throwable $error) {
            $publishing['fixtures'][$name] = ['status' => 'source_catalogue_unavailable', 'reason' => $error->getMessage()];
        }
    }
    Experiment::write($argv[2] . '/ingestion.json', Experiment::json($ingestion));
    Experiment::write($argv[2] . '/publishing.json', Experiment::json($publishing));
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}
