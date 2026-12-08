<?php

namespace Tests\Unit\Support\DLSite;

use App\Models\Option;
use App\Support\DLSite\DLSiteImageFetcher;
use App\Support\DLSite\DLSiteWorkData;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DLSiteImageFetcherTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDirectory = storage_path('framework/testing/dlsite-image-fetcher-' . uniqid('', true));
        File::ensureDirectoryExists($this->tempDirectory);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDirectory);

        parent::tearDown();
    }

    public function test_protocol_relative_and_site_relative_urls_are_normalized_to_https(): void
    {
        $this->assertSame(
            'https://img.dlsite.jp/images/cover.jpg',
            DLSiteImageFetcher::normalizeImageUrl('//img.dlsite.jp/images/cover.jpg'),
        );
        $this->assertSame(
            'https://www.dlsite.com/images/cover.jpg',
            DLSiteImageFetcher::normalizeImageUrl('/images/cover.jpg'),
        );
        $this->assertSame(
            'https://img.dlsite.jp/has%20space/%E7%94%BB%E5%83%8F.jpg',
            DLSiteImageFetcher::normalizeImageUrl('  HTTPS://IMG.DLSITE.JP/has space/画像.jpg  '),
        );
    }

    #[DataProvider('unsafeImageUrlProvider')]
    public function test_unsafe_and_malformed_urls_are_rejected(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);

        DLSiteImageFetcher::normalizeImageUrl($url);
    }

    public static function unsafeImageUrlProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'protocol-relative empty' => ['//'];
        yield 'triple slash' => ['///evil.com/image.jpg'];
        yield 'ftp' => ['ftp://img.dlsite.jp/cover.jpg'];
        yield 'file' => ['file:///etc/passwd'];
        yield 'javascript' => ['javascript:alert(1)'];
    }

    public function test_https_urls_are_not_restricted_to_specific_hosts(): void
    {
        $this->assertSame(
            'https://example.com/image.jpg',
            DLSiteImageFetcher::normalizeImageUrl('https://example.com/image.jpg'),
        );
        $this->assertSame(
            'https://www.comipo.app/image.jpg',
            DLSiteImageFetcher::normalizeImageUrl('https://www.comipo.app/image.jpg'),
        );
    }

    public function test_https_url_without_hostname_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid image URL: https:///image.jpg');

        DLSiteImageFetcher::normalizeImageUrl('https:///image.jpg');
    }

    public function test_http_url_is_rejected_before_any_http_request_and_not_retried(): void
    {
        Http::fake()->preventStrayRequests();
        Log::spy();

        $unusedDirectory = $this->tempDirectory . '/not-created';

        $failed = app(DLSiteImageFetcher::class)->fetch(
            $this->workData('http://example.com/cover.jpg', []),
            $unusedDirectory,
        );

        $this->assertSame(['cover.jpg'], $failed);
        Http::assertNothingSent();
        $this->assertDirectoryDoesNotExist($unusedDirectory);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_https_to_http_redirect_is_rejected_by_guzzle_redirect_middleware(): void
    {
        $mock = new MockHandler(array_fill(0, DLSiteImageFetcher::MAX_ATTEMPTS, new Psr7Response(302, [
            'Location' => 'http://cdn.example/cover.jpg',
        ])));
        $stack = HandlerStack::create($mock);
        Http::globalMiddleware(static fn(callable $handler): callable => $stack);
        Log::spy();

        $failed = app(DLSiteImageFetcher::class)->fetch(
            $this->workData('https://img.dlsite.jp/cover.jpg', []),
            $this->tempDirectory,
            concurrency: 1,
        );

        $this->assertSame(['cover.jpg'], $failed);
        $this->assertSame(0, $mock->count());
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg');
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg.part');
    }

    public function test_https_to_https_redirect_across_hosts_succeeds(): void
    {
        $png = $this->validPngBytes();
        $mock = new MockHandler([
            new Psr7Response(302, ['Location' => 'https://cdn.example/cover.png']),
            new Psr7Response(200, ['Content-Length' => (string) strlen($png)], $png),
        ]);
        $stack = HandlerStack::create($mock);
        Http::globalMiddleware(static fn(callable $handler): callable => $stack);

        $failed = app(DLSiteImageFetcher::class)->fetch(
            $this->workData('https://img.dlsite.jp/cover.png', []),
            $this->tempDirectory,
            concurrency: 1,
        );

        $this->assertSame([], $failed);
        $this->assertSame(0, $mock->count());
        $this->assertFileExists($this->tempDirectory . '/cover.jpg');
        $this->assertSame($png, file_get_contents($this->tempDirectory . '/cover.jpg'));
    }

    public function test_second_hop_https_to_http_redirect_downgrade_is_rejected(): void
    {
        $mock = new MockHandler(array_merge(...array_fill(0, DLSiteImageFetcher::MAX_ATTEMPTS, [
            new Psr7Response(302, ['Location' => 'https://cdn2.example/step2.jpg']),
            new Psr7Response(302, ['Location' => 'http://insecure.example/cover.jpg']),
        ])));
        $stack = HandlerStack::create($mock);
        Http::globalMiddleware(static fn(callable $handler): callable => $stack);
        Log::spy();

        $failed = app(DLSiteImageFetcher::class)->fetch(
            $this->workData('https://img.dlsite.jp/cover.jpg', []),
            $this->tempDirectory,
            concurrency: 1,
        );

        $this->assertSame(['cover.jpg'], $failed);
        $this->assertSame(0, $mock->count());
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg');
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg.part');
    }

    public function test_redirect_chains_exceeding_max_redirects_are_rejected(): void
    {
        $tooManyRedirects = [];
        for ($hop = 1; $hop <= DLSiteImageFetcher::MAX_REDIRECTS + 1; $hop++) {
            $tooManyRedirects[] = new Psr7Response(302, ['Location' => "https://cdn.example/hop-{$hop}.jpg"]);
        }

        $mock = new MockHandler(array_merge(...array_fill(0, DLSiteImageFetcher::MAX_ATTEMPTS, $tooManyRedirects)));
        $stack = HandlerStack::create($mock);
        Http::globalMiddleware(static fn(callable $handler): callable => $stack);
        Log::spy();

        $failed = app(DLSiteImageFetcher::class)->fetch(
            $this->workData('https://img.dlsite.jp/cover.jpg', []),
            $this->tempDirectory,
            concurrency: 1,
        );

        $this->assertSame(['cover.jpg'], $failed);
        $this->assertSame(0, $mock->count());
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg');
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg.part');
    }

    public function test_connect_exception_retries_and_overwrites_existing_destination_with_progressive_jpeg(): void
    {
        $progressiveJpeg = $this->validProgressiveJpegBytes();
        file_put_contents($this->tempDirectory . '/cover.jpg', 'stale-bytes');

        $mock = new MockHandler([
            new ConnectException('Connection timed out', new Psr7Request('GET', 'https://img.dlsite.jp/cover.jpg')),
            new Psr7Response(200, ['Content-Length' => (string) strlen($progressiveJpeg)], $progressiveJpeg),
        ]);
        $stack = HandlerStack::create($mock);
        Http::globalMiddleware(static fn(callable $handler): callable => $stack);
        Log::spy();

        $failed = app(DLSiteImageFetcher::class)->fetch(
            $this->workData('https://img.dlsite.jp/cover.jpg', []),
            $this->tempDirectory,
            concurrency: 0,
        );

        $this->assertSame([], $failed);
        $this->assertSame(0, $mock->count());
        $this->assertSame($progressiveJpeg, file_get_contents($this->tempDirectory . '/cover.jpg'));
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg.part');
    }

    public function test_it_downloads_images_and_retries_only_the_failed_image(): void
    {
        $validJpeg = $this->validJpegBytes();
        $validPng = $this->validPngBytes();
        $requestsByUrl = [];

        Http::fake(function (Request $request) use (&$requestsByUrl, $validJpeg, $validPng) {
            $url = $request->url();
            $requestsByUrl[$url] = ($requestsByUrl[$url] ?? 0) + 1;

            if ($url === 'https://img.dlsite.jp/sample_1.jpg' && $requestsByUrl[$url] < 3) {
                return Http::response('', 503);
            }

            if ($url === 'https://img.dlsite.jp/cover.jpg') {
                return Http::response($validJpeg, 200, ['Content-Length' => (string) strlen($validJpeg)]);
            }

            return Http::response($validPng, 200, ['Content-Length' => (string) strlen($validPng)]);
        })->preventStrayRequests();

        Option::setDlsiteImageDownloadConcurrency(8);

        $failed = app(DLSiteImageFetcher::class)->fetch(
            $this->workData('//img.dlsite.jp/cover.jpg', [
                '//img.dlsite.jp/sample_1.jpg',
                '//img.dlsite.jp/sample_2.jpg',
            ]),
            $this->tempDirectory,
        );

        $this->assertSame([], $failed);
        $this->assertSame([
            'https://img.dlsite.jp/cover.jpg' => 1,
            'https://img.dlsite.jp/sample_1.jpg' => 3,
            'https://img.dlsite.jp/sample_2.jpg' => 1,
        ], $requestsByUrl);
        $this->assertFileExists($this->tempDirectory . '/cover.jpg');
        $this->assertFileExists($this->tempDirectory . '/sample_1.jpg');
        $this->assertFileExists($this->tempDirectory . '/sample_2.jpg');
    }

    public function test_it_returns_failed_images_in_deterministic_order_after_max_attempts(): void
    {
        $validPng = $this->validPngBytes();
        $counts = [];

        Http::fake(function (Request $request) use (&$counts, $validPng) {
            $url = $request->url();
            $counts[$url] = ($counts[$url] ?? 0) + 1;

            if ($url === 'https://img.dlsite.jp/sample_2.jpg') {
                return Http::response($validPng, 200);
            }

            return Http::response('', 500);
        })->preventStrayRequests();

        $failed = app(DLSiteImageFetcher::class)->fetch(
            $this->workData('https://img.dlsite.jp/cover.jpg', [
                'https://img.dlsite.jp/sample_1.jpg',
                'https://img.dlsite.jp/sample_2.jpg',
            ]),
            $this->tempDirectory,
            concurrency: 2,
        );

        $this->assertSame(['cover.jpg', 'sample_1.jpg'], $failed);
        $this->assertSame(DLSiteImageFetcher::MAX_ATTEMPTS, $counts['https://img.dlsite.jp/cover.jpg']);
        $this->assertSame(DLSiteImageFetcher::MAX_ATTEMPTS, $counts['https://img.dlsite.jp/sample_1.jpg']);
        $this->assertSame(1, $counts['https://img.dlsite.jp/sample_2.jpg']);
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg');
        $this->assertFileDoesNotExist($this->tempDirectory . '/sample_1.jpg');
        $this->assertFileExists($this->tempDirectory . '/sample_2.jpg');
    }

    #[DataProvider('corruptedImagePayloads')]
    public function test_it_rejects_empty_truncated_and_corrupted_images(callable $payloadFactory, array $headers = []): void
    {
        $payload = $payloadFactory($this);

        Http::fake([
            'https://img.dlsite.jp/cover.jpg' => Http::response($payload, 200, $headers),
        ])->preventStrayRequests();

        $failed = app(DLSiteImageFetcher::class)->fetch(
            $this->workData('https://img.dlsite.jp/cover.jpg', []),
            $this->tempDirectory,
            concurrency: 1,
        );

        $this->assertSame(['cover.jpg'], $failed);
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg');
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg.part');
    }

    public static function corruptedImagePayloads(): iterable
    {
        yield 'empty body' => [fn(): string => ''];
        yield 'non-image text' => [fn(): string => '<html><body>error</body></html>'];
        yield 'half-truncated jpeg' => [function (self $test): string {
            $jpeg = $test->validJpegBytes();

            return substr($jpeg, 0, intdiv(strlen($jpeg), 2));
        }];
        yield 'jpeg missing EOI trailer' => [fn(self $test): string => substr($test->validJpegBytes(), 0, -2)];
        yield 'truncated png' => [fn(self $test): string => substr($test->validPngBytes(), 0, -12)];
        yield 'truncated webp' => [fn(self $test): string => substr($test->validWebpBytes(), 0, -10)];
        yield 'gif missing trailer byte' => [fn(self $test): string => substr($test->validGifBytes(), 0, -1)];
        yield 'content length mismatch' => [
            fn(self $test): string => $test->validPngBytes(),
            ['Content-Length' => '999999'],
        ];
    }

    #[DataProvider('validImagePayloads')]
    public function test_it_accepts_valid_images_across_supported_formats(callable $payloadFactory): void
    {
        $payload = $payloadFactory($this);

        Http::fake([
            'https://img.dlsite.jp/cover.jpg' => Http::response($payload, 200, [
                'Content-Length' => (string) strlen($payload),
            ]),
        ])->preventStrayRequests();

        $failed = app(DLSiteImageFetcher::class)->fetch(
            $this->workData('https://img.dlsite.jp/cover.jpg', []),
            $this->tempDirectory,
            concurrency: 1,
        );

        $this->assertSame([], $failed);
        $this->assertFileExists($this->tempDirectory . '/cover.jpg');
        $this->assertSame($payload, file_get_contents($this->tempDirectory . '/cover.jpg'));
    }

    public static function validImagePayloads(): iterable
    {
        yield 'jpeg' => [fn(self $test): string => $test->validJpegBytes()];
        yield 'png' => [fn(self $test): string => $test->validPngBytes()];
        yield 'webp' => [fn(self $test): string => $test->validWebpBytes()];
        yield 'gif' => [fn(self $test): string => $test->validGifBytes()];
    }

    public function test_it_returns_empty_without_http_calls_when_work_has_no_image_urls(): void
    {
        Http::fake()->preventStrayRequests();

        $failed = app(DLSiteImageFetcher::class)->fetch(
            $this->workData(null, []),
            $this->tempDirectory,
        );

        $this->assertSame([], $failed);
        Http::assertNothingSent();
    }

    #[DataProvider('largeImageFormats')]
    public function test_it_falls_back_to_lightweight_validation_and_logs_when_image_exceeds_memory_limit(string $format): void
    {
        $payload = $this->largeImageBytes($format);

        Http::fake([
            'https://img.dlsite.jp/cover.jpg' => Http::response($payload, 200, [
                'Content-Length' => (string) strlen($payload),
            ]),
        ])->preventStrayRequests();

        Log::spy();

        $failed = $this->withTightMemoryLimit(fn(): array => app(DLSiteImageFetcher::class)->fetch(
            $this->workData('https://img.dlsite.jp/cover.jpg', []),
            $this->tempDirectory,
            concurrency: 1,
        ));

        $this->assertSame([], $failed);
        $this->assertFileExists($this->tempDirectory . '/cover.jpg');
        $this->assertSame($payload, file_get_contents($this->tempDirectory . '/cover.jpg'));

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(static fn(string $message): bool => str_contains($message, 'https://img.dlsite.jp/cover.jpg')
                && str_contains($message, '1024x1024')
                && str_contains($message, 'lightweight validation'));
    }

    #[DataProvider('truncatedLargeImageCases')]
    public function test_it_rejects_truncated_images_during_lightweight_validation_fallback(string $format, int $trimBytes): void
    {
        $truncated = substr($this->largeImageBytes($format), 0, -$trimBytes);

        Http::fake([
            'https://img.dlsite.jp/cover.jpg' => fn() => Http::response($truncated, 200, [
                'Content-Length' => (string) strlen($truncated),
            ]),
        ])->preventStrayRequests();

        Log::spy();

        $failed = $this->withTightMemoryLimit(fn(): array => app(DLSiteImageFetcher::class)->fetch(
            $this->workData('https://img.dlsite.jp/cover.jpg', []),
            $this->tempDirectory,
            concurrency: 1,
        ));

        $this->assertSame(['cover.jpg'], $failed);
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg');
        $this->assertFileDoesNotExist($this->tempDirectory . '/cover.jpg.part');

        Log::shouldHaveReceived('warning')
            ->atLeast()->once()
            ->withArgs(static fn(string $message): bool => str_contains($message, 'lightweight validation'));
    }

    public static function largeImageFormats(): iterable
    {
        yield 'jpeg' => ['jpeg'];
        yield 'png' => ['png'];
        yield 'webp' => ['webp'];
        yield 'gif' => ['gif'];
        yield 'bmp' => ['bmp'];
    }

    public static function truncatedLargeImageCases(): iterable
    {
        yield 'jpeg missing EOI trailer' => ['jpeg', 2];
        yield 'png missing IEND chunk' => ['png', 12];
        yield 'webp shorter than RIFF length' => ['webp', 10];
        yield 'gif missing trailer byte' => ['gif', 1];
        yield 'bmp shorter than declared size' => ['bmp', 16];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function withTightMemoryLimit(callable $callback): mixed
    {
        $previous = ini_get('memory_limit');
        $tightLimit = memory_get_usage(true) + (18 * 1024 * 1024);

        $this->assertNotFalse(ini_set('memory_limit', (string) $tightLimit));

        try {
            return $callback();
        } finally {
            if ($previous !== false) {
                ini_set('memory_limit', $previous);
            }
        }
    }

    private function largeImageBytes(string $format): string
    {
        $image = imagecreatetruecolor(1024, 1024);
        imagefill($image, 0, 0, imagecolorallocate($image, 32, 64, 96));

        ob_start();
        match ($format) {
            'jpeg' => imagejpeg($image, null, 75),
            'png' => imagepng($image),
            'webp' => imagewebp($image),
            'gif' => imagegif($image),
            'bmp' => imagebmp($image),
        };
        $bytes = (string) ob_get_clean();

        unset($image);

        return $bytes;
    }

    /**
     * @param  list<string>  $sampleImages
     */
    private function workData(?string $coverUrl, array $sampleImages): DLSiteWorkData
    {
        return DLSiteWorkData::fromArray([
            'locales' => [
                'ja' => [
                    'product_id' => 'RJ123456',
                    'work_name' => 'Title',
                    'work_image' => $coverUrl,
                    'sample_images' => $sampleImages,
                ],
            ],
        ], 'RJ123456');
    }

    private function sampleGdImage(): \GdImage
    {
        $image = imagecreatetruecolor(64, 64);

        for ($y = 0; $y < 64; $y++) {
            for ($x = 0; $x < 64; $x++) {
                imagesetpixel(
                    $image,
                    $x,
                    $y,
                    imagecolorallocate($image, ($x * 7) % 256, ($y * 11) % 256, (($x + $y) * 5) % 256),
                );
            }
        }

        return $image;
    }

    public function validJpegBytes(): string
    {
        $image = $this->sampleGdImage();
        ob_start();
        imagejpeg($image, null, 90);

        return (string) ob_get_clean();
    }

    public function validProgressiveJpegBytes(): string
    {
        $image = $this->sampleGdImage();
        imageinterlace($image, true);
        ob_start();
        imagejpeg($image, null, 90);

        return (string) ob_get_clean();
    }

    public function validPngBytes(): string
    {
        $image = $this->sampleGdImage();
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function validWebpBytes(): string
    {
        $image = $this->sampleGdImage();
        ob_start();
        imagewebp($image);

        return (string) ob_get_clean();
    }

    public function validGifBytes(): string
    {
        $image = $this->sampleGdImage();
        ob_start();
        imagegif($image);

        return (string) ob_get_clean();
    }
}
