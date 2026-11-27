<?php

declare(strict_types=1);

// Development fixture only. Production Composer requirements remain untouched.
function run(array $command, string $directory, bool $capture = false): string
{
    $pipes = [];
    $process = proc_open($command, [0 => STDIN, 1 => $capture ? ['pipe', 'w'] : STDOUT, 2 => STDERR], $pipes, $directory);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the dependency preparation command.');
    }
    $output = $capture ? stream_get_contents($pipes[1]) : '';
    if ($capture) {
        fclose($pipes[1]);
    }
    if (proc_close($process) !== 0 || $output === false) {
        throw new RuntimeException('Dependency preparation command failed: ' . $command[0]);
    }
    return trim($output);
}

$root = dirname(__DIR__);
$refs = json_decode(file_get_contents($root . '/tests/dependency-refs.json'), true, flags: JSON_THROW_ON_ERROR);
$repositories = [];
foreach ($refs as $package => $specification) {
    if (preg_match('/\Acomponenta\/[a-z-]+\z/', $package) !== 1 || preg_match('/\A[0-9a-f]{40}\z/', $specification['ref']) !== 1) {
        throw new RuntimeException('Invalid development dependency reference.');
    }
    $directory = $root . '/' . $specification['directory'];
    if (!is_dir($directory)) {
        mkdir($directory, 0755, true);
        run(['git', 'init', '--quiet'], $directory);
        run(['git', 'remote', 'add', 'origin', 'https://github.com/' . $package . '.git'], $directory);
        run(['git', 'fetch', '--depth=1', 'origin', $specification['ref']], $directory);
        run(['git', 'checkout', '--detach', 'FETCH_HEAD'], $directory);
    }
    if (run(['git', 'rev-parse', 'HEAD'], $directory, true) !== $specification['ref']) {
        throw new RuntimeException('Existing dependency checkout does not match the reviewed ref: ' . $package . '. Select that ref explicitly; this script never resets existing work.');
    }
    if (run(['git', 'status', '--porcelain', '--untracked-files=no'], $directory, true) !== '') {
        throw new RuntimeException('Existing dependency checkout has tracked changes: ' . $package);
    }
    $manifest = json_decode(file_get_contents($directory . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
    if (($manifest['name'] ?? null) !== $package || !in_array($specification['version'], $manifest['extra']['branch-alias'] ?? [], true)) {
        throw new RuntimeException('Development version must match a branch alias declared by its own reviewed package: ' . $package);
    }
    $repositories[] = ['type' => 'path', 'url' => $specification['directory'], 'options' => ['symlink' => true, 'versions' => [$package => $specification['version']]]];
    fwrite(STDOUT, $package . ' ' . $specification['ref'] . ' ' . $specification['version'] . PHP_EOL);
}
$composer = json_decode(file_get_contents($root . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
$composer['minimum-stability'] = 'stable';
$composer['prefer-stable'] = true;
foreach ($refs as $package => $specification) {
    $section = array_key_exists($package, $composer['require']) ? 'require' : 'require-dev';
    $constraint = $composer[$section][$package] ?? '^' . str_replace('.x-dev', '', $specification['version']);
    $composer[$section][$package] = $constraint . '@dev';
}
$composer['repositories'] = $repositories;
file_put_contents($root . '/composer.dev.json', json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL);
