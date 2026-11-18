<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
require_once dirname(__DIR__) . '/Experiment.php';

if (! is_file(__DIR__ . '/vendor/autoload.php')) {
    throw new RuntimeException('Install comparison dependencies: lerd composer --working-dir=experiments/feed/comparison install');
}
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/Comparison.php';
require_once __DIR__ . '/AdditionalLibraries.php';
require_once dirname(__DIR__) . '/DomReader.php';
