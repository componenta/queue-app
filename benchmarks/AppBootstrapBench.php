<?php

declare(strict_types=1);

namespace Componenta\Queue\App\Benchmarks;

use Componenta\App\Build\ApplicationBuildRunner;
use Componenta\App\Config\ConfigDefinition;
use Componenta\App\Config\ConfigFactory;
use Componenta\App\Config\DiscoveryDefinition;
use Componenta\Config\Environment;
use Componenta\DI\ContainerFactory;
use Componenta\Queue\App\ConfigKey;
use Componenta\Queue\App\ConfigProvider;
use Componenta\Queue\App\HandlerMap;
use Componenta\Queue\MessageType;
use Componenta\Stdlib\PathResolver;
use PhpBench\Attributes as Bench;

#[Bench\BeforeMethods('setUp')]
#[Bench\AfterMethods('tearDown')]
#[Bench\Revs(50)]
#[Bench\Iterations(5)]
final class AppBootstrapBench
{
    private string $directory;
    /** @var \Closure(string):void */
    private \Closure $loader;
    private PathResolver $paths;
    private ConfigDefinition $definition;
    private Environment $environment;
    private HandlerMap $warmMap;
    private MessageType $type;
    private string $expectedHandler;
    private int $calls = 0;

    public function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/queue-audit6-' . bin2hex(random_bytes(8));
        mkdir($this->directory . '/src', 0700, true);
        $namespace = 'QueueAuditGenerated\\N' . bin2hex(random_bytes(8));
        for ($index = 0; $index < 100; ++$index) {
            $code = '<?php declare(strict_types=1); namespace ' . $namespace . ';'
                . '#[\\Componenta\\Queue\\App\\AsQueueHandler("audit.work.' . $index . '", 1)]'
                . 'final class Handler' . $index . ' implements \\Componenta\\Queue\\MessageHandlerInterface {'
                . 'public function handle(\\Componenta\\Queue\\Message $message, \\Componenta\\Queue\\ProcessingContext $context): void {}}';
            file_put_contents($this->directory . '/src/Handler' . $index . '.php', $code);
        }
        $directory = $this->directory;
        $this->loader = static function (string $class) use ($namespace, $directory): void {
            if (str_starts_with($class, $namespace . '\\')) {
                $name = substr($class, strlen($namespace) + 1);
                if (preg_match('/\AHandler[0-9]+\z/', $name) === 1) {
                    require $directory . '/src/' . $name . '.php';
                }
            }
        };
        spl_autoload_register($this->loader);
        $this->paths = new PathResolver($this->directory);
        $this->environment = new Environment(['APP_BUILD_ID' => 'audit6']);
        $this->definition = new ConfigDefinition([
            new \Componenta\App\ConfigProvider(),
            new ConfigProvider(),
            static fn (): array => [ConfigKey::DISCOVER_HANDLERS => true],
        ], new DiscoveryDefinition(['src']));
        $this->type = new MessageType('audit.work.99', 1);
        $this->expectedHandler = $namespace . '\\Handler99';
        // Prepare once outside the timed region; both paths use already loaded PHP classes.
        ApplicationBuildRunner::build($this->paths, $this->definition, $this->environment);
        $this->warmMap = $this->runtimeMap(false);
        if (count($this->warmMap->bindings) !== 100) {
            throw new \RuntimeException('The workload must register all 100 discovered handlers.');
        }
        $this->calls = 0;
    }

    public function benchFreshSourceBootstrap(): void
    {
        $this->check($this->runtimeMap(true));
    }

    public function benchFreshPreparedBootstrap(): void
    {
        $this->check($this->runtimeMap(false));
    }

    #[Bench\Revs(10000)]
    public function benchResolvedMapLookup(): void
    {
        $this->check($this->warmMap);
    }

    public function tearDown(): void
    {
        if ($this->calls === 0) {
            throw new \RuntimeException('The workload did not execute.');
        }
        spl_autoload_unregister($this->loader);
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                throw new \RuntimeException('Unexpected entry while removing the benchmark directory.');
            }
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    private function runtimeMap(bool $source): HandlerMap
    {
        $composed = ConfigFactory::create($this->paths, $this->definition, $this->environment, source: $source);
        return (new ContainerFactory())->create($composed->config, $composed->dependencies)->get(HandlerMap::class, HandlerMap::class);
    }

    private function check(HandlerMap $map): void
    {
        if ($map->handlerFor($this->type) !== $this->expectedHandler) {
            throw new \RuntimeException('Source, prepared and warm routes must agree.');
        }
        ++$this->calls;
    }
}
