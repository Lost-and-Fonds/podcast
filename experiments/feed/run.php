<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require __DIR__ . '/Experiment.php';

use Podcast\Experiment\Experiment;

try {
    $command = $argv[1] ?? '';

    if ($command === 'fetch' && isset($argv[2])) {
        Experiment::fetch($argv[3] ?? Experiment::YLNT, $argv[2]);
    } elseif ($command === 'derive' && isset($argv[2], $argv[3])) {
        $capture = json_decode(Experiment::read($argv[2] . '/capture.json'), true, flags: JSON_THROW_ON_ERROR);
        $xml = Experiment::read($argv[2] . '/source.xml');

        if (! $capture['complete'] || $capture['status'] < 200 || $capture['status'] >= 300 || ! hash_equals($capture['sha256'], hash('sha256', $xml))) {
            throw new RuntimeException('Capture is incomplete, unsuccessful or its digest does not match.');
        }
        Experiment::directory($argv[3]);
        $catalogue = Experiment::parse($xml);
        $catalogue['capture'] = $capture;
        Experiment::write($argv[3] . '/catalogue.json', Experiment::json($catalogue));
        Experiment::write($argv[3] . '/reconciliation.md', Experiment::report($catalogue));
        $generated = Experiment::generate($catalogue);
        Experiment::write($argv[3] . '/regenerated.xml', $generated);
        $comparison = Experiment::compare($catalogue, Experiment::parse($generated));
        Experiment::write($argv[3] . '/verification.json', Experiment::json($comparison));

        if ($comparison['semantic_differences'] !== []) {
            throw new RuntimeException('Regenerated feed differs; inspect verification.json.');
        }
    } else {
        throw new RuntimeException('Usage: run.php fetch NEW_CAPTURE_DIR [URL] | derive CAPTURE_DIR NEW_OUTPUT_DIR');
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . "\n");
    exit(1);
}
