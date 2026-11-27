<?php

declare(strict_types=1);

use Componenta\Queue\App\Benchmarks\MessageScopeBench;

// Merely including benchmark files must never start the workload.
if (PHP_SAPI !== 'cli' || !isset($_SERVER['SCRIPT_FILENAME'])
    || !is_string($_SERVER['SCRIPT_FILENAME']) || realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) {
    return;
}

require dirname(__DIR__) . '/vendor/autoload.php';

$benchmark = new MessageScopeBench();
$parameters = ['services' => 100];
$benchmark->setUp($parameters);
for ($index = 0; $index < 200; ++$index) {
    $benchmark->benchHandleAndClean($parameters);
}
gc_collect_cycles();
$samples = [['completed' => 200, 'liveBytes' => memory_get_usage(false), 'allocatedBytes' => memory_get_usage(true)]];
for ($block = 1; $block <= 5; ++$block) {
    memory_reset_peak_usage();
    for ($index = 0; $index < 2000; ++$index) {
        $benchmark->benchHandleAndClean($parameters);
    }
    $collected = gc_collect_cycles();
    $samples[] = [
        'completed' => 200 + $block * 2000,
        'liveBytes' => memory_get_usage(false),
        'allocatedBytes' => memory_get_usage(true),
        'blockPeakBytes' => memory_get_peak_usage(false),
        'gcCollectedAtBoundary' => $collected,
    ];
}
$benchmark->tearDown();
echo json_encode(['php' => PHP_VERSION, 'extraBorrowedServices' => 100, 'samples' => $samples], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR), PHP_EOL;
