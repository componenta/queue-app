<?php

declare(strict_types=1);

use Composer\InstalledVersions;

require __DIR__ . '/vendor/autoload.php';

$workspace = dirname(__DIR__, 3);
$manifest = json_decode(file_get_contents(__DIR__ . '/composer.local.json'), true, flags: JSON_THROW_ON_ERROR);
$expected = [];
foreach ($manifest['repositories'] as $repository) {
    [$name] = $repository['only'];
    $expected[$name] = $repository['options']['versions'][$name];
}
foreach (InstalledVersions::getInstalledPackages() as $name) {
    if (!str_starts_with($name, 'componenta/')) {
        continue;
    }
    $source = realpath($workspace . '/' . substr($name, strlen('componenta/')));
    $installed = InstalledVersions::getInstallPath($name);
    if (!isset($expected[$name]) || $source === false || $installed === null || realpath($installed) !== $source
        || InstalledVersions::getPrettyVersion($name) !== $expected[$name]) {
        throw new RuntimeException("Expected the local sibling and projected version for $name.");
    }
    unset($expected[$name]);
}
if ($expected !== []) {
    throw new RuntimeException('Missing local packages: ' . implode(', ', array_keys($expected)));
}
