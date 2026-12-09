<?php

declare(strict_types=1);

namespace Ipsocode\Scribe\Commands;

use Hypervel\Console\Command;
use Hypervel\Context\CoroutineContext;
use Hypervel\Routing\UrlGenerator;
use Hypervel\Support\Arr;
use Hypervel\Support\Facades\URL;
use Hypervel\Support\Str;
use InvalidArgumentException;
use Ipsocode\Camel\Camel;
use Ipsocode\Scribe\GroupedEndpoints\GroupedEndpointsFactory;
use Ipsocode\Scribe\Matching\RouteMatcherInterface;
use Ipsocode\Scribe\Tools\ConsoleOutputUtils as c;
use Ipsocode\Scribe\Tools\DocumentationConfig;
use Ipsocode\Scribe\Tools\Globals;
use Ipsocode\Scribe\Tools\PathConfig;
use Ipsocode\Scribe\Tools\RunState;
use Ipsocode\Scribe\Tools\Utils;
use Ipsocode\Scribe\Writing\Writer;
use ReflectionClassConstant;

class GenerateDocumentation extends Command
{
    protected ?string $signature = "scribe:generate
                            {--force : Discard any changes you've made to the YAML or Markdown files}
                            {--no-extraction : Skip extraction of route and API info and just transform the YAML and Markdown files into HTML}
                            {--config=scribe : Choose which config file to use}
                            {--scribe-dir= : Specify the directory where Scribe stores its intermediate output and cache. Defaults to `.<config_file>`}
    ";

    protected string $description = 'Generate API documentation from your Hypervel routes.';

    protected DocumentationConfig $docConfig;

    protected bool $shouldExtract;

    protected bool $forcing;

    protected PathConfig $paths;

    /**
     * Whether a run is under way in this worker. Its state is worker-global,
     * so a second run starting while the first yields would reset it.
     */
    protected static bool $running = false;

    public static function flushState(): void
    {
        static::$running = false;
    }

    public function handle(RouteMatcherInterface $routeMatcher, GroupedEndpointsFactory $groupedEndpointsFactory): int
    {
        // Checked and set with no yield in between, so two coroutines cannot both pass.
        if (static::$running) {
            $this->error('Another scribe:generate run is under way in this worker, and its state is shared. Dispatch Ipsocode\Scribe\Jobs\RegenerateDocumentation instead, which runs one at a time.');

            return self::FAILURE;
        }

        // The command forces the origin below, in the caller's coroutine, so keep
        // the caller's own to put back.
        // UrlGenerator has no getter, so read its context key off the class. Read
        // before the worker is claimed: a throw here must not leave it claimed.
        $previousOrigin = CoroutineContext::get(
            (new ReflectionClassConstant(UrlGenerator::class, 'FORCED_ROOT_CONTEXT_KEY'))->getValue()
        );

        // Run in-process (Artisan::call from a job, a schedule or a request), the
        // command shares a worker whose statics outlive it, so it starts clean.
        RunState::flush();
        static::$running = true;

        try {
            $this->bootstrap();

            // Extraction stage: from the app, or from previously extracted Camel files.
            $groupedEndpointsInstance = $groupedEndpointsFactory->make($this, $routeMatcher, $this->paths);
            $extractedEndpoints = $groupedEndpointsInstance->get();
            $userDefinedEndpoints = Camel::loadUserDefinedEndpoints(Camel::camelDir($this->paths));
            $groupedEndpoints = $this->mergeUserDefinedEndpoints($extractedEndpoints, $userDefinedEndpoints);

            // Output stage
            $configFileOrder = $this->docConfig->get('groups.order', []);
            $groupedEndpoints = Camel::prepareGroupedEndpointsForOutput($groupedEndpoints, $configFileOrder);

            if (! count($userDefinedEndpoints)) {
                $this->writeExampleCustomEndpoint();
            }

            /** @var Writer $writer */
            $writer = app(Writer::class, ['config' => $this->docConfig, 'paths' => $this->paths]);
            $writer->writeDocs($groupedEndpoints);

            $errored = $groupedEndpointsInstance->hasEncounteredErrors();
            $this->sayGoodbye(errored: $errored);

            return $errored ? self::INVALID : self::SUCCESS;
        } finally {
            // The forced origin is coroutine-scoped, but an in-process run shares
            // the caller's coroutine, so put the caller's back before returning.
            URL::useOrigin($previousOrigin);

            // Leave none of this run's caches behind for the rest of the worker.
            RunState::flush();

            // `examples.faker_seed` seeds PHP's process-wide Mersenne Twister
            // through Faker, so the worker's mt_rand(), shuffle() and the like
            // would carry on from a seed anyone can read in the config. Hand it
            // back a random one.
            mt_srand();
        }
    }

    public function isForcing(): bool
    {
        return $this->forcing;
    }

    public function shouldExtract(): bool
    {
        return $this->shouldExtract;
    }

    public function getDocConfig(): DocumentationConfig
    {
        return $this->docConfig;
    }

    public function bootstrap(): void
    {
        // --verbose is built into every console command.
        Globals::$shouldBeVerbose = $this->option('verbose');

        // @phpstan-ignore argument.type (the output is set before handle() runs)
        c::bootstrapOutput($this->output);
        c::setCommand($this);

        $configName = (string) $this->option('config');
        // @phpstan-ignore hypervel.untypedConfigRead (only whether the config exists is tested)
        if (! config($configName)) {
            throw new InvalidArgumentException("The specified config (config/{$configName}.php) doesn't exist.");
        }

        // Relative to the app root, not the working directory; resolved once
        // here so every reader and writer gets an absolute path.
        $scribeDir = $this->hasOption('scribe-dir') && ! empty($this->option('scribe-dir'))
            ? $this->option('scribe-dir')
            : ".{$configName}";
        $this->paths = new PathConfig($configName, scribeDir: Utils::resolvePath($scribeDir));

        $this->docConfig = new DocumentationConfig(config()->array($this->paths->configName));

        // Also checked in the Writer, but extraction can take minutes, so a typo
        // in `type` is reported before it starts.
        $this->docConfig->assertTypeIsSupported();

        // Force the root URL so generated URLs, such as the Postman collection's, use it.
        $baseUrl = $this->docConfig->get('base_url') ?? config()->nullableString('app.url', null);
        URL::useOrigin($baseUrl);

        $this->forcing = $this->option('force');
        $this->shouldExtract = ! $this->option('no-extraction');

        if ($this->forcing && ! $this->shouldExtract) {
            throw new InvalidArgumentException("Can't use --force and --no-extraction together.");
        }

        $this->runBootstrapHook();
    }

    protected function runBootstrapHook(): void
    {
        if (Globals::$__bootstrap !== null) {
            call_user_func_array(Globals::$__bootstrap, [$this]);
        }
    }

    /**
     * @param array<string, array<string, mixed>> $groupedEndpoints
     * @param array<int, array<string, mixed>> $userDefinedEndpoints
     * @return array<string, array<string, mixed>>
     */
    protected function mergeUserDefinedEndpoints(array $groupedEndpoints, array $userDefinedEndpoints): array
    {
        foreach ($userDefinedEndpoints as $endpoint) {
            $indexOfGroupWhereThisEndpointShouldBeAdded = Arr::first(array_keys($groupedEndpoints), function ($key) use ($groupedEndpoints, $endpoint) {
                $group = $groupedEndpoints[$key];

                return $group['name'] === ($endpoint['metadata']['groupName'] ?? $this->docConfig->get('groups.default', ''));
            });

            if ($indexOfGroupWhereThisEndpointShouldBeAdded !== null) {
                $groupedEndpoints[$indexOfGroupWhereThisEndpointShouldBeAdded]['endpoints'][] = $endpoint;
            } else {
                $newGroup = [
                    'name' => $endpoint['metadata']['groupName'] ?? $this->docConfig->get('groups.default', ''),
                    'description' => $endpoint['metadata']['groupDescription'] ?? null,
                    'endpoints' => [$endpoint],
                ];

                $groupedEndpoints[$newGroup['name']] = $newGroup;
            }
        }

        return $groupedEndpoints;
    }

    protected function writeExampleCustomEndpoint(): void
    {
        // An example to follow when adding a custom endpoint.
        copy(__DIR__ . '/../../resources/example_custom_endpoint.yaml', Camel::camelDir($this->paths) . '/custom.0.yaml');
    }

    protected function sayGoodbye(bool $errored = false): void
    {
        $message = 'All done.';
        $url = null;

        if ($this->docConfig->outputRoutedThroughApp()) {
            if ($this->docConfig->get('hypervel.add_routes')) {
                /** @var string $url */
                $url = url($this->docConfig->get('hypervel.docs_url'));
            }
        } elseif (Str::endsWith(base_path('public'), 'public') && Str::startsWith($this->docConfig->get('static.output_path'), 'public/')) {
            /** @var string $url */
            $url = url(str_replace('public/', '', $this->docConfig->get('static.output_path'))); // @phpstan-ignore argument.type (static.output_path is a string)
        }

        $this->newLine();
        if ($url) {
            // @phpstan-ignore method.nonObject (the console components exist once the command is running)
            $this->components->twoColumnDetail($message, $url);
        } else {
            // @phpstan-ignore method.nonObject (the console components exist once the command is running)
            $this->components->info($message);
        }

        if ($errored) {
            // @phpstan-ignore method.nonObject (the console components exist once the command is running)
            $this->components->warn('Generated docs, but encountered some errors while processing routes.');
            // @phpstan-ignore method.nonObject (the console components exist once the command is running)
            $this->components->warn('Check the output above for details.');
        }
    }
}
