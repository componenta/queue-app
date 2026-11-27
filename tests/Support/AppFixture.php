<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Tests\Support;

use Componenta\App\Config\ConfigDefinition;
use Componenta\App\Config\ConfigFactory;
use Componenta\App\Config\DiscoveryDefinition;
use Componenta\Config\ContainerValue;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;
use Componenta\Queue\App\ConfigKey;
use Componenta\Queue\App\ConfigProvider;
use Componenta\Stdlib\PathResolver;

final class AppFixture
{
    public readonly string $directory;
    public readonly PathResolver $paths;
    public readonly Environment $environment;

    public function __construct(private array $settings = [], private bool $discovery = false)
    {
        $this->directory = sys_get_temp_dir() . '/queue_app_' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/src', 0700, true);
        $this->paths = new PathResolver($this->directory);
        $this->environment = new Environment(['APP_BUILD_ID' => 'queue-test-release']);
    }

    public function definition(array $overrides = []): ConfigDefinition
    {
        $settings = array_replace([ConfigKey::DISCOVER_HANDLERS => $this->discovery], $this->settings, $overrides);
        return new ConfigDefinition([
            new \Componenta\App\ConfigProvider(),
            new ConfigProvider(),
            static fn (): array => $settings,
        ], $this->discovery ? new DiscoveryDefinition(['src']) : null);
    }

    public function runtime(array $overrides = [], ?Environment $environment = null): ContainerValue
    {
        $composed = ConfigFactory::create($this->paths, $this->definition($overrides), $environment ?? $this->environment);
        return (new ContainerFactory())->create($composed->config, $composed->dependencies);
    }

    public function discover(string $file): void
    {
        copy(dirname(__DIR__) . '/Fixtures/' . $file, $this->directory . '/src/' . $file);
    }

    public function files(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS)) as $entry) {
            if ($entry->isFile()) {
                $files[$entry->getPathname()] = hash_file('sha256', $entry->getPathname());
            }
        }
        ksort($files);
        return $files;
    }

    public function close(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }
}
