<?php

declare(strict_types=1);

use Stashd\PluginRuntime\Capabilities\HelperGrant;
use Stashd\PluginRuntime\Capabilities\Invocation;
use Stashd\PluginRuntime\Package\PackageManager;
use Stashd\PluginRuntime\Package\Umoci;
use Stashd\PluginRuntime\Runner\PluginRunner;

[$script, $core, $umociPath, $layout, $digest, $root, $provider, $media, $kind] = $argv;
require $core . '/vendor/autoload.php';

$packages = new PackageManager($root . '/packages', umoci: new Umoci($umociPath));
$manifest = $packages->installOciLayout($layout, $digest);
if ($manifest->id !== $provider) {
    throw new RuntimeException('Unexpected provider identity.');
}
$packages->activate($manifest->id, $manifest->version);
$package = $packages->activePath($provider);
$staging = $root . '/staging';
mkdir($staging, 0700);

if ($provider === 'podcast') {
    copy($media, $staging . '/input.mp4');
    $method = 'broadcast.prepare';
    $parameters = [
        'reference' => 'podcast-smoke',
        'items' => [['id' => 'test', 'title' => 'Fixture', 'resources' => [
            ['kind' => 'video', 'reference' => 'input.mp4', 'media-type' => 'video/mp4', 'size-bytes' => filesize($media)],
        ]]],
    ];
    $helper = new HelperGrant('ffmpeg', 'stashd-plugin/helpers/ffmpeg');
} else {
    $method = 'input.acquire';
    $parameters = [
        'item' => ['id' => 'test', 'title' => 'Fixture', 'reference' => $media],
        'media_kind' => $kind,
        'requested_roles' => ['primary'],
    ];
    $helper = new HelperGrant('yt-dlp', 'stashd-plugin/helpers/yt-dlp', true);
}

$invocation = new Invocation($package, $staging, [], helpers: [$helper], removeStagingRoot: false);
$process = (new PluginRunner($packages))->start($provider, $staging);
$helperCalls = 0;
try {
    $result = $process->invoke($method, $parameters, function (array $message) use ($invocation, &$helperCalls): array {
        $params = $message['params'];

        return match ($message['method']) {
            'event.log', 'event.progress' => ['accepted' => true],
            'helper.run' => (function () use ($invocation, $params, &$helperCalls): array {
                $helperCalls++;
                $result = $invocation->runHelper($params['name'], $params['arguments']);
                if ($result->exitCode !== 0) {
                    fwrite(STDERR, $result->stderr);
                }

                return ['exit_code' => $result->exitCode, 'stdout' => $result->stdout, 'stderr' => $result->stderr];
            })(),
            'staging.stage' => (function () use ($invocation, $params): array {
                $artifact = $invocation->staging()->stage($params['relative_path'], $params['media_type'] ?? null);

                return ['reference' => $artifact->reference, 'media_type' => $artifact->mediaType, 'size_bytes' => $artifact->sizeBytes];
            })(),
            default => throw new RuntimeException('Unexpected capability: ' . $message['method']),
        };
    });
    if ($helperCalls !== 1 || isset($result['error']) || count($result['artifacts'] ?? []) !== 1) {
        throw new RuntimeException(json_encode($result, JSON_THROW_ON_ERROR) . ' ' . $process->stderr());
    }
    $artifact = $result['artifacts'][0];
    $path = $staging . '/' . $artifact['reference'];
    if (! is_file($path) || filesize($path) !== $artifact['size-bytes']) {
        throw new RuntimeException('Staged media does not match the plugin result.');
    }
    echo json_encode(['path' => $path, 'result' => $result], JSON_THROW_ON_ERROR), "\n";
} finally {
    $process->close();
    $invocation->close();
}
