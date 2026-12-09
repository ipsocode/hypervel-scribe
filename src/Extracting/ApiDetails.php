<?php

declare(strict_types=1);

namespace Ipsocode\Scribe\Extracting;

use Ipsocode\Scribe\Tools\ConsoleOutputUtils as c;
use Ipsocode\Scribe\Tools\DocumentationConfig;
use Ipsocode\Scribe\Tools\PathConfig;
use Ipsocode\Scribe\Tools\Utils as u;

/**
 * Writes the intro and auth Markdown files, skipping any the user has edited
 * unless told to discard their changes.
 */
class ApiDetails
{
    private DocumentationConfig $config;

    private string $baseUrl;

    private bool $preserveUserChanges;

    private string $markdownOutputPath;

    private string $fileHashesTrackingFile;

    /**
     * @var array<string, string> file path => md5 hash
     */
    private array $lastKnownFileContentHashes = [];

    public function __construct(
        PathConfig $paths,
        ?DocumentationConfig $config = null,
        bool $preserveUserChanges = true,
    ) {
        $this->markdownOutputPath = $paths->intermediateOutputPath(); // .scribe by default
        $this->config = $config ?: new DocumentationConfig(config()->array($paths->configName));
        $this->baseUrl = $this->config->get('base_url') ?? config()->nullableString('app.url', null);
        $this->preserveUserChanges = $preserveUserChanges;

        $this->fileHashesTrackingFile = $this->markdownOutputPath . '/.filehashes';
        $this->lastKnownFileContentHashes = [];
    }

    public function writeMarkdownFiles(): void
    {
        c::task(
            'Extracting intro and auth Markdown files to: ' . $this->markdownOutputPath,
            function () {
                if (! is_dir($this->markdownOutputPath)) {
                    mkdir($this->markdownOutputPath, 0o777, true);
                }

                $this->fetchFileHashesFromTrackingFile();

                $this->writeIntroMarkdownFile();
                $this->writeAuthMarkdownFile();

                $this->writeContentsTrackingFile();

                return true;
            }
        );
    }

    public function writeIntroMarkdownFile(): void
    {
        $introMarkdownFile = $this->markdownOutputPath . '/intro.md';
        if ($this->hasFileBeenModified($introMarkdownFile)) {
            if ($this->preserveUserChanges) {
                c::warn("Skipping modified file {$introMarkdownFile}");

                return;
            }

            c::warn("Discarding manual changes for file {$introMarkdownFile} because you specified --force");
        }

        $introMarkdown = view('scribe::markdown.intro')
            ->with('description', $this->config->get('description', ''))
            ->with('introText', $this->config->get('intro_text', ''))
            ->with('baseUrl', $this->baseUrl)->render();
        $this->writeMarkdownFileAndRecordHash($introMarkdownFile, $introMarkdown);
    }

    public function writeAuthMarkdownFile(): void
    {
        $authMarkdownFile = $this->markdownOutputPath . '/auth.md';
        if ($this->hasFileBeenModified($authMarkdownFile)) {
            if ($this->preserveUserChanges) {
                c::warn("Skipping modified file {$authMarkdownFile}");

                return;
            }

            c::warn("Discarding manual changes for file {$authMarkdownFile} because you specified --force");
        }

        $isAuthed = $this->config->get('auth.enabled', false);
        $authDescription = '';
        $extraInfo = '';

        if ($isAuthed) {
            $strategy = $this->config->get('auth.in');
            $parameterName = $this->config->get('auth.name');
            $authDescription = u::trans(
                "scribe::scribe.auth.instruction.{$strategy}",
                [
                    'parameterName' => $parameterName,
                    'placeholder' => $this->config->get('auth.placeholder') ?: 'your-token']
            );
            $authDescription .= "\n\n" . u::trans('scribe::scribe.auth.details');
            $extraInfo = $this->config->get('auth.extra_info', '');
        }

        $authMarkdown = view('scribe::markdown.auth', [
            'isAuthed' => $isAuthed,
            'authDescription' => $authDescription,
            'extraAuthInfo' => $extraInfo,
        ])->render();
        $this->writeMarkdownFileAndRecordHash($authMarkdownFile, $authMarkdown);
    }

    protected function writeMarkdownFileAndRecordHash(string $filePath, string $markdown): void
    {
        file_put_contents($filePath, $markdown);
        $this->lastKnownFileContentHashes[$filePath] = hash_file('md5', $filePath); // @phpstan-ignore assign.propertyType (the file was just written, so it can be hashed)
    }

    protected function writeContentsTrackingFile(): void
    {
        $content = "# GENERATED. YOU SHOULDN'T MODIFY OR DELETE THIS FILE.\n";
        $content .= "# Scribe uses this file to know when you change something manually in your docs.\n";
        $content .= collect($this->lastKnownFileContentHashes)
            ->map(fn ($hash, $filePath) => "{$filePath}={$hash}")->implode("\n");
        file_put_contents($this->fileHashesTrackingFile, $content);
    }

    protected function hasFileBeenModified(string $filePath): bool
    {
        if (! file_exists($filePath)) {
            return false;
        }

        $oldFileHash = $this->lastKnownFileContentHashes[$filePath] ?? null;

        if ($oldFileHash) {
            $currentFileHash = hash_file('md5', $filePath);

            // No danger of a timing attack, so no need for hash_equals() comparison
            return $currentFileHash !== $oldFileHash;
        }

        return false;
    }

    protected function fetchFileHashesFromTrackingFile(): void
    {
        if (file_exists($this->fileHashesTrackingFile)) {
            /** @var string $trackingFile */
            $trackingFile = file_get_contents($this->fileHashesTrackingFile);
            $lastKnownFileHashes = explode("\n", mb_trim($trackingFile));
            // First two lines are comments
            array_shift($lastKnownFileHashes);
            array_shift($lastKnownFileHashes);
            $this->lastKnownFileContentHashes = collect($lastKnownFileHashes)
                ->mapWithKeys(function ($line) {
                    [$filePath, $hash] = explode('=', $line);

                    return [$filePath => $hash];
                })->all();
        }
    }
}
