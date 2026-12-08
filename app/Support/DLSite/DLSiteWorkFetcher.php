<?php

namespace App\Support\DLSite;

use App\Enums\DlsiteLanguage;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Exception;
use RuntimeException;

final class DLSiteWorkFetcher
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly DLSitePythonRunner $runner,
        private readonly DLSiteImageFetcher $imageFetcher,
    ) {}

    /** @param list<string>|null $languages */
    public function fetch(
        string $workId,
        string $jsonPath,
        ?string $imageDirectory = null,
        ?int $processTimeoutSeconds = null,
        ?array $languages = null,
    ): DLSiteFetchResult {
        $localeConfig = $this->localeConfig($languages);
        $lastResult = null;
        $workData = null;
        $raw = null;

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $lastResult = $this->runner->fetchWork(
                $workId,
                $jsonPath,
                $localeConfig,
                $processTimeoutSeconds,
            );

            if ($lastResult->failed()) {
                continue;
            }

            $this->validateManifest($lastResult);

            if (! File::isFile($jsonPath)) {
                throw new RuntimeException('dlsite.fetch.json_missing');
            }

            $raw = File::json($jsonPath);

            if (! is_array($raw)) {
                throw new RuntimeException('dlsite.fetch.invalid_json');
            }

            $workData = DLSiteWorkData::fromArray($raw, $workId);
            break;
        }

        if ($workData !== null) {
            $failedImages = $imageDirectory !== null
                ? $this->imageFetcher->fetch($workData, $imageDirectory)
                : [];

            // Resolve once, after the translation's metadata and image downloads finish.
            $original = $this->fetchOriginal($workId, $raw, $jsonPath, $processTimeoutSeconds);

            return new DLSiteFetchResult(
                workData: $original === null ? $workData : DLSiteWorkData::fromArray($raw, $workId, $original),
                failedImages: $failedImages,
            );
        }

        $message = $this->failureMessage($lastResult);

        if ($lastResult?->exitCode() === 2) {
            throw new DLSiteWorkUnavailableException($message);
        }

        throw new RuntimeException($message);
    }

    private function fetchOriginal(
        string $workId,
        array $raw,
        string $jsonPath,
        ?int $timeout,
    ): ?array {
        // Prefer the Japanese language-edition group; fall back to the older translation reference.
        $originalId = DLSiteWorkData::originalWorkId($raw);

        if ($originalId === null) {
            $normalized = DLSiteWorkData::normalizePayload($raw);
            if (data_get($normalized, 'locales.ja.translation_info.is_original') === false) {
                Log::info('No original DLsite work reference found.', [
                    'work_id' => $workId,
                ]);
            }

            return null;
        }

        if ($originalId === $workId) {
            return null;
        }

        $outputPath = null;

        try {
            if (Validator::make(
                ['original_id' => $originalId],
                ['original_id' => ['required', 'string', 'max:191', 'regex:/\A(?:RJ|BJ|VJ)\d+\z/']],
            )->fails()) {
                throw new RuntimeException('Invalid original work ID.');
            }

            // A translation-specific filename cannot overwrite an independently saved original work.
            $destination = dirname($jsonPath) . DIRECTORY_SEPARATOR . "{$workId} - {$originalId}.json";
            // Fresh output prevents a missing response from reusing an older saved JSON.
            $outputPath = $destination . '.' . Str::uuid() . '.json';
            $result = $this->runner->fetchWork(
                $originalId,
                $outputPath,
                $this->localeConfig([DlsiteLanguage::Japanese->value]),
                $timeout,
            );
            if ($result->failed()) {
                throw new RuntimeException($this->failureMessage($result));
            }

            $this->validateManifest($result);
            if (! File::isFile($outputPath)) {
                throw new RuntimeException('Original fetch did not create JSON.');
            }
            $original = File::json($outputPath);
            if (! is_array($original)) {
                throw new RuntimeException('Original fetch returned invalid JSON.');
            }
            $normalizedOriginal = DLSiteWorkData::normalizePayload($original);
            if (data_get($normalizedOriginal, 'locales.ja.product_id') !== $originalId) {
                throw new RuntimeException('Original fetch returned a different product ID.');
            }
            if (DLSiteWorkData::originalMaker($original) === null) {
                throw new RuntimeException('Original work has no usable Circle maker.');
            }
            if (! File::move($outputPath, $destination)) {
                throw new RuntimeException('Could not save original work JSON.');
            }

            return $original;
        } catch (Exception $exception) {
            // A failed original lookup must not discard a successfully fetched translation.
            Log::warning('Could not resolve the original DLsite Circle.', [
                'work_id' => $workId,
                'original_work_id' => $originalId,
                'reason' => $exception->getMessage(),
            ]);

            return null;
        } finally {
            if ($outputPath !== null && File::isFile($outputPath)) {
                File::delete($outputPath);
            }
        }
    }

    /**
     * @param list<string>|null $languages
     * @return array{canonical: string, locales: array<string, ?string>}
     */
    private function localeConfig(?array $languages): array
    {
        $japanese = DlsiteLanguage::Japanese;
        $locales = [$japanese->value => $japanese->apiLocale()];

        foreach ($languages ?? [DlsiteLanguage::English->value] as $locale) {
            $language = DlsiteLanguage::from($locale);
            $locales[$language->value] = $language->apiLocale();
        }

        return [
            'canonical' => $japanese->value,
            'locales' => $locales,
        ];
    }

    private function validateManifest(ProcessResult $result): void
    {
        $manifest = json_decode(trim($result->output()), true);

        if (
            ! is_array($manifest)
            || ! is_string($manifest['product_id'] ?? null)
            || trim($manifest['product_id']) === ''
            || ! is_string($manifest['json_path'] ?? null)
            || trim($manifest['json_path']) === ''
        ) {
            throw new RuntimeException('dlsite.fetch.invalid_manifest');
        }
    }

    private function failureMessage(?ProcessResult $result): string
    {
        $message = trim((string) $result?->errorOutput());

        return $message === '' ? 'dlsite.fetch.failed' : $message;
    }
}
