<?php

declare(strict_types=1);

namespace Ipsocode\Scribe\Writing;

use Hypervel\Support\Facades\Route;
use Hypervel\Support\Facades\Storage;
use InvalidArgumentException;
use Ipsocode\Camel\Output\OutputEndpointData;
use Ipsocode\Scribe\Tools\ConsoleOutputUtils as c;
use Ipsocode\Scribe\Tools\DocumentationConfig;
use Ipsocode\Scribe\Tools\Globals;
use Ipsocode\Scribe\Tools\PathConfig;
use Ipsocode\Scribe\Tools\Utils;
use Symfony\Component\Yaml\Yaml;

class Writer
{
    protected bool $isStatic;

    protected bool $isExternal;

    protected string $staticTypeOutputPath;

    protected ?string $hypervelTypeOutputPath;

    /**
     * @var array{postman: null|false|string, openapi: null|false|string, html: null|false|string, blade: null|false|string, assets: array{js: null|false|string, css: null|false|string, images: null|false|string}}
     */
    protected array $generatedFiles = [
        'postman' => null,
        'openapi' => null,
        'html' => null,
        'blade' => null,
        'assets' => [
            'js' => null,
            'css' => null,
            'images' => null,
        ],
    ];

    protected string $hypervelAssetsPath;

    /**
     * Where the hypervel types render the page and assets before moving them.
     * A directory Scribe owns, under `.scribe/`, so nothing of the app's is emptied.
     */
    protected string $hypervelBuildPath;

    public function __construct(protected DocumentationConfig $config, public PathConfig $paths)
    {
        $this->config->assertTypeIsSupported();

        $this->isStatic = $this->config->outputIsStatic();
        $this->isExternal = $this->config->outputIsExternal();

        $this->hypervelTypeOutputPath = $this->getHypervelTypeOutputPath();
        $this->staticTypeOutputPath = Utils::resolvePath(mb_rtrim($this->config->get('static.output_path', 'public/docs'), '/'));

        $this->hypervelAssetsPath = $this->config->get('hypervel.assets_directory')
            ? '/' . mb_trim($this->config->get('hypervel.assets_directory'), '/')
            : '/vendor/' . $this->paths->outputPath();
        $this->hypervelBuildPath = $this->paths->intermediateOutputPath('build');

        if (! $this->isStatic) {
            $this->assertAssetsDirectoryIsNotTheBuildDirectory();
        }
    }

    /**
     * @param array<int, array{description: string, name: string, endpoints: array<int, OutputEndpointData>}> $groupedEndpoints
     */
    public function writeDocs(array $groupedEndpoints): void
    {
        // The page and the theme's assets (js/, css/, images/) are written to
        // `static.output_path` (public/docs/). The static types leave them there,
        // with collection.json and openapi.yaml (each when enabled) beside them.
        // The hypervel types turn the page into resources/views/scribe/index.blade.php,
        // move the assets to public/vendor/scribe/, and write the two files under
        // scribe/ on the 'local' disk.
        // For the 'external' types the page is only a shell around a client-side
        // viewer, so the spec it reads has to be written before it.
        if ($this->isExternal) {
            $this->writeOpenAPISpec($groupedEndpoints);
            $this->writePostmanCollection($groupedEndpoints);
            $this->writeExternalHtmlDocs();
        } else {
            $this->writeHtmlDocs($groupedEndpoints);
            $this->writePostmanCollection($groupedEndpoints);
            $this->writeOpenAPISpec($groupedEndpoints);
        }

        $this->runAfterGeneratingHook();
    }

    /**
     * @param array<int, array{description: string, name: string, endpoints: array<int, OutputEndpointData>}> $groupedEndpoints
     */
    public function generatePostmanCollection(array $groupedEndpoints): string
    {
        /** @var PostmanCollectionWriter $writer */
        $writer = app()->makeWith(PostmanCollectionWriter::class, ['config' => $this->config]);

        $collection = $writer->generatePostmanCollection($groupedEndpoints);
        $overrides = $this->config->get('postman.overrides', []);
        if (count($overrides)) {
            foreach ($overrides as $key => $value) {
                data_set($collection, $key, $value);
            }
        }

        // @phpstan-ignore return.type (invalid UTF-8 is substituted, so json_encode() fails only on non-finite floats, which a collection built from strings and config does not hold)
        return json_encode($collection, JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * @param array<int, array{description: string, name: string, endpoints: array<int, OutputEndpointData>}> $groupedEndpoints
     */
    public function generateOpenAPISpec(array $groupedEndpoints): string
    {
        /** @var OpenAPISpecWriter $writer */
        $writer = app()->makeWith(OpenAPISpecWriter::class, ['config' => $this->config]);
        $spec = $writer->generateSpecContent($groupedEndpoints);

        return Yaml::dump($spec, 20, 2, Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE | Yaml::DUMP_OBJECT_AS_MAP);
    }

    /**
     * @param array<int, array{description: string, name: string, endpoints: array<int, OutputEndpointData>}> $groupedEndpoints
     */
    public function writeHtmlDocs(array $groupedEndpoints): void
    {
        if ($this->isStatic) {
            $outputPath = mb_rtrim($this->staticTypeOutputPath, '/') . '/';
            $assetsOutputPath = $outputPath;
        } else {
            // @phpstan-ignore argument.type (the hypervel path is set whenever the output is not static)
            $outputPath = mb_rtrim($this->hypervelTypeOutputPath, '/') . '/';
            $assetsOutputPath = public_path() . $this->hypervelAssetsPath . '/';
        }
        c::task(
            'Writing ' . ($this->isStatic ? 'HTML' : 'Blade') . ' docs to ' . $this->makePathFriendly($outputPath) . ' and assets to ' . $this->makePathFriendly($assetsOutputPath),
            function () use ($assetsOutputPath, $outputPath, $groupedEndpoints) {
                /** @var HtmlWriter $writer */
                $writer = app()->makeWith(HtmlWriter::class, ['config' => $this->config]);
                $writer->generate($groupedEndpoints, $this->paths->intermediateOutputPath(), $this->prepareRenderPath());

                if (! $this->isStatic) {
                    $this->performFinalTasksForHypervelType();
                }

                if ($this->isStatic) {
                    $this->generatedFiles['html'] = realpath("{$outputPath}index.html");
                } else {
                    $this->generatedFiles['blade'] = realpath("{$outputPath}index.blade.php");
                }
                $this->generatedFiles['assets']['js'] = realpath("{$assetsOutputPath}js");
                $this->generatedFiles['assets']['css'] = realpath("{$assetsOutputPath}css");
                $this->generatedFiles['assets']['images'] = realpath("{$assetsOutputPath}images");

                return true;
            }
        );
    }

    /**
     * Write the shell page that hands the OpenAPI spec to a client-side viewer.
     *
     * No endpoints and no assets: the viewer fetches the spec in the browser and
     * loads its own CSS/JS from a CDN, so the only file written is the page.
     */
    public function writeExternalHtmlDocs(): void
    {
        // @phpstan-ignore argument.type (the hypervel path is set whenever the output is not static)
        $outputPath = mb_rtrim($this->isStatic ? $this->staticTypeOutputPath : $this->hypervelTypeOutputPath, '/') . '/';

        c::task(
            'Writing client-side HTML docs to ' . $this->makePathFriendly($outputPath),
            function () use ($outputPath) {
                /** @var ExternalHtmlWriter $writer */
                $writer = app()->makeWith(ExternalHtmlWriter::class, ['config' => $this->config]);
                $writer->generate([], $this->paths->intermediateOutputPath(), $this->prepareRenderPath());

                if ($this->isStatic) {
                    $this->generatedFiles['html'] = realpath("{$outputPath}index.html");

                    return true;
                }

                $this->performFinalTasksForHypervelType();
                $this->generatedFiles['blade'] = realpath("{$outputPath}index.blade.php");

                return true;
            }
        );

        // The spec lands in storage/ for the hypervel types, where the browser
        // cannot reach it, so the page links it by route name instead. The
        // package registers that route itself unless `hypervel.add_routes` is
        // off; without it the viewer loads and then has nothing to render, so
        // that case gets a warning.
        $routeName = $this->paths->outputPath('openapi', '.');
        if (! $this->isStatic && ! Route::has($routeName)) {
            c::warn(
                "The docs page fetches the OpenAPI spec over HTTP, but no route named '{$routeName}' is registered, "
                . 'so it points at a path that does not exist. Turn on `scribe.hypervel.add_routes`, register a '
                . 'route of your own serving '
                . Storage::disk('local')->path($this->paths->outputPath('openapi.yaml'))
                . " under that name, or use the 'external_static' type."
            );
        }
    }

    /**
     * @param array<int, array{description: string, name: string, endpoints: array<int, OutputEndpointData>}> $groups
     */
    protected function writePostmanCollection(array $groups): void
    {
        if ($this->config->get('postman.enabled', true)) {
            $outputPath = $this->isStatic ? $this->staticTypeOutputPath : Storage::disk('local')->path($this->paths->outputPath());
            c::task(
                'Generating Postman collection in ' . mb_rtrim($this->makePathFriendly($outputPath), '/') . '/',
                function () use ($groups) {
                    $collection = $this->generatePostmanCollection($groups);
                    if ($this->isStatic) {
                        $collectionPath = "{$this->staticTypeOutputPath}/collection.json";
                        file_put_contents($collectionPath, $collection);
                    } else {
                        $outputPath = $this->paths->outputPath('collection.json');
                        Storage::disk('local')->put($outputPath, $collection);
                        $collectionPath = Storage::disk('local')->path($outputPath);
                    }

                    $this->generatedFiles['postman'] = realpath($collectionPath);

                    return true;
                }
            );
        }
    }

    /**
     * @param array<int, array{description: string, name: string, endpoints: array<int, OutputEndpointData>}> $parsedRoutes
     */
    protected function writeOpenAPISpec(array $parsedRoutes): void
    {
        if ($this->config->get('openapi.enabled', false) || $this->isExternal) {
            $outputPath = $this->isStatic ? $this->staticTypeOutputPath : Storage::disk('local')->path($this->paths->outputPath());
            c::task(
                'Generating OpenAPI specification in ' . mb_rtrim($this->makePathFriendly($outputPath), '/') . '/',
                function () use ($parsedRoutes) {
                    $spec = $this->generateOpenAPISpec($parsedRoutes);
                    if ($this->isStatic) {
                        Utils::makeDirectoryRecursive($this->staticTypeOutputPath);
                        $specPath = "{$this->staticTypeOutputPath}/openapi.yaml";
                        file_put_contents($specPath, $spec);
                    } else {
                        $outputPath = $this->paths->outputPath('openapi.yaml');
                        Storage::disk('local')->put($outputPath, $spec);
                        $specPath = Storage::disk('local')->path($outputPath);
                    }

                    $this->generatedFiles['openapi'] = realpath($specPath);

                    return true;
                }
            );
        }
    }

    /**
     * Turn the rendered HTML into a Blade view and move the assets out of public/docs.
     *
     * The spec and collection links become `route(...)` calls only when
     * those routes are registered (`hypervel.add_routes`), because `route()`
     * throws for an unregistered name when the view renders. Routes register at
     * boot, in the same process that runs `scribe:generate`, so the check here
     * holds at render time.
     */
    protected function performFinalTasksForHypervelType(): void
    {
        if (! is_dir($this->hypervelTypeOutputPath)) { // @phpstan-ignore argument.type (the hypervel path is set whenever the output is not static)
            mkdir($this->hypervelTypeOutputPath, 0o777, true); // @phpstan-ignore argument.type (the hypervel path is set whenever the output is not static)
        }
        $publicDirectory = public_path();
        if (! is_dir($publicDirectory . $this->hypervelAssetsPath)) {
            mkdir($publicDirectory . $this->hypervelAssetsPath, 0o777, true);
        }

        rename("{$this->hypervelBuildPath}/index.html", "{$this->hypervelTypeOutputPath}/index.blade.php");

        // Move the assets to public/vendor/scribe or `hypervel.assets_directory`.
        // Only the theme files an earlier run wrote are removed first, so no stale
        // versioned file survives and the app's own files in that directory do
        // too. Copy-then-delete rather than rename(), because rename() cannot
        // move a directory across filesystems and `public` is not always on the
        // same one as the working directory.
        $assetsDirectory = $publicDirectory . $this->hypervelAssetsPath;
        HtmlWriter::pruneThemeAssets($assetsDirectory);
        Utils::copyDirectory($this->hypervelBuildPath, $assetsDirectory);
        Utils::deleteDirectoryAndContents($this->hypervelBuildPath);

        /** @var string $contents the file was just moved there, so it can be read */
        $contents = file_get_contents("{$this->hypervelTypeOutputPath}/index.blade.php");

        $marker = $this->nowdocMarkerFor($contents);
        $urls = [];

        // Rewrite asset links to go through the app. Closures rather than arrow
        // functions, which would collect the placeholders into a copy of $urls.
        /** @var string $contents preg_replace_callback() returns null only on a PCRE error, which these fixed patterns cannot raise */
        $contents = preg_replace_callback(
            '#href="\.\./docs/css/(.+?)"#',
            function (array $m) use (&$urls, $marker): string {
                return 'href="' . $this->urlPlaceholder($urls, $marker, 'asset', "{$this->hypervelAssetsPath}/css/{$m[1]}") . '"';
            },
            $contents
        );
        /** @var string $contents preg_replace_callback() returns null only on a PCRE error, which these fixed patterns cannot raise */
        $contents = preg_replace_callback(
            '#src="\.\./docs/(js|images)/(.+?)"#',
            function (array $m) use (&$urls, $marker): string {
                return 'src="' . $this->urlPlaceholder($urls, $marker, 'asset', "{$this->hypervelAssetsPath}/{$m[1]}/{$m[2]}") . '"';
            },
            $contents
        );

        foreach (['postman' => 'collection.json', 'openapi' => 'openapi.yaml'] as $name => $file) {
            $routeName = $this->paths->outputPath($name, '.');
            if (! Route::has($routeName)) {
                continue;
            }

            $route = $this->urlPlaceholder($urls, $marker, 'route', $routeName);
            // The theme links both files with an href. The external viewers take
            // the spec's URL as an attribute instead — `spec-url` (RapiDoc),
            // `apiDescriptionUrl` (Elements) — or inside Scalar's config, which
            // is JSON, so json_encode has escaped its slashes.
            $contents = str_replace([
                "href=\"../docs/{$file}\"",
                "url=\"../docs/{$file}\"",
                "Url=\"../docs/{$file}\"",
                '..\/docs\/' . $file,
            ], [
                "href=\"{$route}\"",
                "url=\"{$route}\"",
                "Url=\"{$route}\"",
                $route,
            ], $contents);
        }

        $view = "{$this->hypervelTypeOutputPath}/index.blade.php";
        file_put_contents($view, $this->wrapInNowdoc($contents, $marker, $urls));

        // A worker that has rendered the page once stops checking whether its
        // compiled copy is stale, so compile the new one now: every worker
        // includes the compiled file again on each render.
        app('blade.compiler')->compile($view);
    }

    /**
     * A nowdoc identifier that does not occur in the page.
     *
     * Derived from the page itself, so a value in it (an example response, say)
     * cannot know the identifier in advance and close the string early, and an
     * unchanged page regenerates to an unchanged view.
     */
    protected function nowdocMarkerFor(string $contents): string
    {
        $salt = 0;
        do {
            $marker = 'SCRIBE_PAGE_' . strtoupper(substr(hash('xxh128', $contents, false, ['seed' => $salt++]), 0, 24));
        } while (str_contains($contents, $marker));

        return $marker;
    }

    /**
     * Stand in for a URL the app resolves when the view renders.
     *
     * @param array<string, string> $urls placeholder => PHP expression, filled in here
     * @param 'asset'|'route' $helper
     */
    protected function urlPlaceholder(array &$urls, string $marker, string $helper, string $argument): string
    {
        $placeholder = $marker . ':' . count($urls);
        $urls[$placeholder] = 'e(' . $helper . '(' . var_export($argument, true) . '))';

        return $placeholder;
    }

    /**
     * Make the page a view that prints it verbatim.
     *
     * The page holds data from the application (example responses, headers,
     * descriptions), and as Blade source any `{{ }}`, `{!! !!}`, `@directive`
     * or `<?php` in that data would run on every request to the docs. Blade
     * compiles only the template text outside PHP tags, so the page goes into
     * a nowdoc, which PHP does not interpolate either, and the URL helpers are
     * the only code in the view. The few passes Blade makes over the whole file
     * first (`@verbatim`, `@php` blocks, comments, component tags) can still
     * rewrite text inside the string, but nothing there becomes code.
     *
     * @param array<string, string> $urls placeholder => PHP expression
     */
    protected function wrapInNowdoc(string $contents, string $marker, array $urls): string
    {
        $replacements = '';
        foreach ($urls as $placeholder => $expression) {
            $replacements .= '    ' . var_export($placeholder, true) . " => {$expression},\n";
        }

        return "<?php echo strtr(<<<'{$marker}'\n{$contents}\n{$marker}, [\n{$replacements}]); ?>\n";
    }

    protected function runAfterGeneratingHook(): void
    {
        if (Globals::$__afterGenerating !== null) {
            c::info('Running `afterGenerating()` hook...');
            call_user_func_array(Globals::$__afterGenerating, [$this->generatedFiles]);
        }
    }

    /**
     * Where the page and assets are rendered: `static.output_path` for the
     * static types, Scribe's own build directory for the hypervel ones.
     */
    protected function renderPath(): string
    {
        return $this->isStatic ? $this->staticTypeOutputPath : $this->hypervelBuildPath;
    }

    /**
     * The render path, with the build directory emptied first for the hypervel
     * types: a run that failed before its final tasks leaves files in it that
     * would otherwise be copied into the public assets directory.
     */
    protected function prepareRenderPath(): string
    {
        if (! $this->isStatic) {
            Utils::deleteDirectoryAndContents($this->hypervelBuildPath);
        }

        return $this->renderPath();
    }

    /**
     * The build directory is deleted after every run, so it must not be, hold
     * or sit inside the directory the assets are moved to.
     */
    protected function assertAssetsDirectoryIsNotTheBuildDirectory(): void
    {
        $this->assertDirectoriesDoNotOverlap(
            public_path() . $this->hypervelAssetsPath,
            Utils::resolvePath($this->hypervelBuildPath),
        );
    }

    protected function assertDirectoriesDoNotOverlap(string $assets, string $build): void
    {
        $assets = mb_rtrim($assets, '/') . '/';
        $build = mb_rtrim($build, '/') . '/';

        if (str_starts_with($assets, $build) || str_starts_with($build, $assets)) {
            throw new InvalidArgumentException(
                "`hypervel.assets_directory` resolves to {$assets}, which is or overlaps the directory "
                . "Scribe builds the page in ({$build}). Choose a directory within `public` that "
                . 'is not inside .scribe/.'
            );
        }
    }

    protected function getHypervelTypeOutputPath(): ?string
    {
        if ($this->isStatic) {
            return null;
        }

        return config()->string(
            'view.paths.0',
            function_exists('base_path') ? base_path('resources/views') : 'resources/views'
        ) . '/' . $this->paths->outputPath();
    }

    /**
     * Make a path relative to the app root, with forward slashes:
     * C:\projects\myapp\resources\views or /projects/myapp/resources/views
     * becomes resources/views.
     */
    protected function makePathFriendly(string $path): string
    {
        return str_replace('\\', '/', str_replace(base_path() . DIRECTORY_SEPARATOR, '', $path));
    }
}
