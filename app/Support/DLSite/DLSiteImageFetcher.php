<?php

namespace App\Support\DLSite;

use App\Models\Option;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Uri;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class DLSiteImageFetcher
{
    public const MAX_ATTEMPTS = 5;

    public const CONNECT_TIMEOUT_SECONDS = 10;

    public const REQUEST_TIMEOUT_SECONDS = 15;

    public const MAX_REDIRECTS = 30;

    private const GD_ESTIMATED_BYTES_PER_PIXEL = 5;

    private const GD_MEMORY_RESERVE_BYTES = 16 * 1024 * 1024;

    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/115.0.0.0 Safari/537.36';

    /**
     * Download cover and sample images concurrently and retry only failed images.
     *
     * @return list<string> Failed image filenames in canonical target order.
     */
    public function fetch(
        DLSiteWorkData $workData,
        string $imageDirectory,
        ?int $concurrency = null,
    ): array {
        $targets = $this->imageTargets($workData);

        if ($targets === []) {
            return [];
        }

        $pending = [];
        $permanentlyFailed = [];

        foreach ($targets as $filename => $rawUrl) {
            try {
                $pending[$filename] = self::normalizeImageUrl($rawUrl);
            } catch (InvalidArgumentException $exception) {
                Log::warning("Download failed for {$rawUrl}: {$exception->getMessage()}");
                $permanentlyFailed[$filename] = true;
            }
        }

        if ($pending === []) {
            return array_keys($targets);
        }

        File::ensureDirectoryExists($imageDirectory);

        $effectiveConcurrency = max(1, $concurrency ?? Option::dlsiteImageDownloadConcurrency());

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS && $pending !== []; $attempt++) {
            $pending = $this->downloadBatch($pending, $imageDirectory, $effectiveConcurrency);
        }

        return array_keys(array_intersect_key($targets, $permanentlyFailed + $pending));
    }

    public static function normalizeImageUrl(string $url): string
    {
        $url = trim($url);

        if (str_starts_with($url, '//')) {
            $url = 'https:' . $url;
        } elseif (str_starts_with($url, '/')) {
            $url = 'https://www.dlsite.com' . $url;
        }

        try {
            $uri = Uri::of($url);
        } catch (Throwable $error) {
            throw new InvalidArgumentException("Invalid image URL: {$url}", previous: $error);
        }

        if (strtolower((string) $uri->scheme()) !== 'https') {
            throw new InvalidArgumentException("Image URL must use HTTPS: {$url}");
        }

        if (blank($uri->host())) {
            throw new InvalidArgumentException("Image URL must include a hostname: {$url}");
        }

        return (string) $uri;
    }

    /**
     * @return array<string, string>
     */
    private function imageTargets(DLSiteWorkData $workData): array
    {
        $targets = [];

        if ($workData->workImage !== null) {
            $targets['cover.jpg'] = $workData->workImage;
        }

        foreach (array_values($workData->sampleImages) as $index => $url) {
            $targets['sample_' . ($index + 1) . '.jpg'] = $url;
        }

        return $targets;
    }

    /**
     * @param  array<string, string>  $pending
     * @return array<string, string>
     */
    private function downloadBatch(array $pending, string $imageDirectory, int $concurrency): array
    {
        $temporaryPaths = [];

        foreach (array_keys($pending) as $filename) {
            $temporaryPath = $imageDirectory . DIRECTORY_SEPARATOR . $filename . '.part';
            $temporaryPaths[$filename] = $temporaryPath;

            File::delete($temporaryPath);
        }

        $responses = Http::pool(function (Pool $pool) use ($pending, $temporaryPaths): void {
            foreach ($pending as $filename => $url) {
                $pool->as($filename)
                    ->withUserAgent(self::USER_AGENT)
                    ->maxRedirects(self::MAX_REDIRECTS)
                    ->withOptions([
                        'allow_redirects' => [
                            'protocols' => ['https'],
                        ],
                    ])
                    ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                    ->timeout(self::REQUEST_TIMEOUT_SECONDS)
                    ->sink($temporaryPaths[$filename])
                    ->get($url);
            }
        }, concurrency: $concurrency);

        $remaining = [];

        foreach ($pending as $filename => $url) {
            $destinationPath = $imageDirectory . DIRECTORY_SEPARATOR . $filename;
            $temporaryPath = $temporaryPaths[$filename];
            $response = $responses[$filename] ?? null;

            try {
                if ($response instanceof Throwable) {
                    throw $response;
                }

                if (! $response instanceof Response) {
                    throw new RuntimeException('Missing HTTP response');
                }

                if (! $response->successful()) {
                    throw new RuntimeException("HTTP {$response->status()}");
                }

                $this->validateDownloadedImage($temporaryPath, $response, $url);

                if (! File::move($temporaryPath, $destinationPath)) {
                    throw new RuntimeException("Could not save image to {$destinationPath}");
                }
            } catch (Throwable $error) {
                File::delete($temporaryPath);

                Log::warning("Download failed for {$url}: {$error->getMessage()}");
                $remaining[$filename] = $url;
            }
        }

        return $remaining;
    }

    private function validateDownloadedImage(string $temporaryPath, Response $response, string $url): void
    {
        clearstatcache(true, $temporaryPath);

        if (! File::isFile($temporaryPath)) {
            throw new RuntimeException('Downloaded file is missing');
        }

        $fileSize = File::size($temporaryPath);

        if ($fileSize === 0) {
            throw new RuntimeException('Downloaded file is empty');
        }

        $contentEncoding = trim((string) $response->header('Content-Encoding'));
        $contentLength = trim((string) $response->header('Content-Length'));

        if ($contentEncoding === '' && $contentLength !== '' && ctype_digit($contentLength) && $fileSize !== (int) $contentLength) {
            throw new RuntimeException("Downloaded file is incomplete (expected {$contentLength} bytes, got {$fileSize} bytes)");
        }

        $this->verifyImageIntegrity($temporaryPath, $url, $fileSize);
    }

    private function verifyImageIntegrity(string $temporaryPath, string $url, int $fileSize): void
    {
        $info = @getimagesize($temporaryPath);

        if (! is_array($info) || ($info[0] ?? 0) <= 0 || ($info[1] ?? 0) <= 0) {
            throw new RuntimeException('Corrupted or unrecognized image');
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        $imageType = $info[2] ?? null;

        $decoder = match ($imageType) {
            IMAGETYPE_JPEG => 'imagecreatefromjpeg',
            IMAGETYPE_PNG => 'imagecreatefrompng',
            IMAGETYPE_WEBP => 'imagecreatefromwebp',
            IMAGETYPE_GIF => 'imagecreatefromgif',
            IMAGETYPE_BMP => 'imagecreatefrombmp',
            IMAGETYPE_AVIF => 'imagecreatefromavif',
            default => null,
        };

        if ($decoder === null) {
            throw new RuntimeException('Corrupted or unrecognized image');
        }

        if (! $this->canDecodeWithinMemoryLimit($width, $height)) {
            Log::warning(
                "Skipping full GD image verification for {$url} ({$width}x{$height}): exceeds available PHP memory limit, using lightweight validation",
            );

            $this->verifyLightweightIntegrity($temporaryPath, $imageType, $fileSize);

            return;
        }

        if (! extension_loaded('gd')) {
            throw new RuntimeException('PHP GD extension is required to verify downloaded images');
        }

        // PHP defaults gd.jpeg_ignore_warning=1, which silently accepts truncated JPEGs.
        $previousIgnoreWarning = ini_get('gd.jpeg_ignore_warning');
        $warning = null;

        ini_set('gd.jpeg_ignore_warning', '0');
        set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
            $warning ??= $message;

            return true;
        });

        try {
            $image = function_exists($decoder)
                ? $decoder($temporaryPath)
                : false;
        } finally {
            restore_error_handler();

            if ($previousIgnoreWarning !== false) {
                ini_set('gd.jpeg_ignore_warning', $previousIgnoreWarning);
            }
        }

        if ($image === false || $warning !== null) {
            throw new RuntimeException(
                'Corrupted or incomplete image' . ($warning !== null ? ": {$warning}" : ''),
            );
        }

        unset($image);

        if ($imageType === IMAGETYPE_GIF && $this->readTail($temporaryPath, 1) !== "\x3B") {
            throw new RuntimeException('Corrupted or incomplete image: missing GIF trailer');
        }
    }

    private function canDecodeWithinMemoryLimit(int $width, int $height): bool
    {
        $memoryLimit = ini_get('memory_limit');

        if ($memoryLimit === false || trim($memoryLimit) === '') {
            return true;
        }

        $limitBytes = @ini_parse_quantity($memoryLimit);

        if ($limitBytes <= 0) {
            return true;
        }

        $estimatedBytes = (float) $width * (float) $height * self::GD_ESTIMATED_BYTES_PER_PIXEL;
        $availableBytes = $limitBytes - memory_get_usage(true) - self::GD_MEMORY_RESERVE_BYTES;

        return $availableBytes > 0 && $estimatedBytes <= $availableBytes;
    }

    private function verifyLightweightIntegrity(string $path, int $imageType, int $fileSize): void
    {
        $valid = match ($imageType) {
            IMAGETYPE_JPEG => $this->hasValidJpegTrailer($path),
            IMAGETYPE_PNG => $this->readTail($path, 12) === "\x00\x00\x00\x00IEND\xAE\x42\x60\x82",
            IMAGETYPE_GIF => $this->readTail($path, 1) === "\x3B",
            IMAGETYPE_WEBP => $this->hasValidWebpSize($path, $fileSize),
            IMAGETYPE_BMP => $this->hasValidBmpSize($path, $fileSize),
            IMAGETYPE_AVIF => true,
            default => false,
        };

        if (! $valid) {
            throw new RuntimeException('Corrupted or incomplete image');
        }
    }

    private function hasValidJpegTrailer(string $path): bool
    {
        $tail = $this->readTail($path, 32);

        return $tail !== null && str_ends_with(rtrim($tail, "\x00"), "\xFF\xD9");
    }

    private function hasValidWebpSize(string $path, int $fileSize): bool
    {
        $head = $this->readHead($path, 12);

        if ($head === null || strlen($head) < 12 || ! str_starts_with($head, 'RIFF') || substr($head, 8, 4) !== 'WEBP') {
            return false;
        }

        $unpacked = unpack('Vsize', substr($head, 4, 4));
        $riffSize = $unpacked['size'] ?? 0;

        return $riffSize >= 4 && $fileSize >= $riffSize + 8;
    }

    private function hasValidBmpSize(string $path, int $fileSize): bool
    {
        $head = $this->readHead($path, 6);

        if ($head === null || strlen($head) < 6 || ! str_starts_with($head, 'BM')) {
            return false;
        }

        $unpacked = unpack('Vsize', substr($head, 2, 4));
        $declaredSize = $unpacked['size'] ?? 0;

        return $declaredSize > 0 && $fileSize >= $declaredSize;
    }

    private function readHead(string $path, int $length): ?string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        try {
            $bytes = fread($handle, $length);

            return $bytes === false ? null : $bytes;
        } finally {
            fclose($handle);
        }
    }

    private function readTail(string $path, int $length): ?string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return null;
        }

        try {
            if (fseek($handle, 0, SEEK_END) !== 0) {
                return null;
            }

            $size = ftell($handle);

            if ($size === false || $size <= 0) {
                return null;
            }

            $readLength = min($length, $size);

            if (fseek($handle, -$readLength, SEEK_END) !== 0) {
                return null;
            }

            $bytes = fread($handle, $readLength);

            return $bytes === false ? null : $bytes;
        } finally {
            fclose($handle);
        }
    }
}
