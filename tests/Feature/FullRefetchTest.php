<?php

namespace Tests\Feature;

use App\Enums\DlsiteLanguage;
use App\Enums\ProductContributorRole;
use App\Enums\RefetchCategory;
use App\Enums\RatingScale;
use App\Jobs\FetchProductWorkJob;
use App\Livewire\OptionsRefetchReview;
use App\Models\Genre;
use App\Models\Option;
use App\Models\Product;
use App\Models\RefetchRun;
use App\Models\RefetchWorkResult;
use App\Support\ProductContributorSync;
use App\Support\ProductGenreSync;
use App\Support\Refetch\RefetchService;
use Illuminate\Bus\PendingBatch;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\UnableToCheckFileExistence;
use League\Flysystem\UnableToCopyFile;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithLocalizedWorks;
use Tests\LanguageCases;
use Tests\TestCase;

class FullRefetchTest extends TestCase
{
    use InteractsWithLocalizedWorks;
    use RefreshDatabase;

    public function test_start_creates_a_full_refetch_batch_for_custom_and_dlsite_works(): void
    {
        Bus::fake();
        $custom = Product::factory()->create([
            'id' => 'RJ000000002',
            'maker_id' => null,
        ]);
        $dlsite = Product::factory()->create([
            'id' => 'RJ000000010',
        ]);

        $response = $this->post(route('options.refetch.start'), [
            'scope' => 'all',
            'check_images' => '1',
        ]);

        $run = RefetchRun::query()->firstOrFail();

        $response->assertRedirect(route('options.refetch.show', $run));
        $this->assertTrue($run->check_images);
        $this->assertSame(
            [$dlsite->id, $custom->id],
            $run->results()->orderBy('id')->pluck('product_id')->all(),
        );

        Bus::assertBatched(function (PendingBatch $batch) use ($run, $dlsite, $custom): bool {
            return $batch->name === "Refetch works #{$run->id}"
                && $batch->allowsFailures()
                && $batch->jobs->map(
                    fn(FetchProductWorkJob $job): string => $job->productId
                )->all() === [$dlsite->id, $custom->id]
                && $batch->jobs->every(
                    fn(FetchProductWorkJob $job): bool => $job->languages === ['ja', 'en']
                );
        });
    }

    public function test_selected_start_validates_selection_and_queues_only_resolved_works(): void
    {
        Bus::fake();
        $first = Product::factory()->create(['id' => 'RJ000000002']);
        $second = Product::factory()->create(['id' => 'RJ000000010']);

        $this->from(route('options.index', ['tab' => 'refetch']))
            ->post(route('options.refetch.start'), [
                'scope' => 'selected',
                'product_ids' => [],
            ])
            ->assertRedirect(route('options.index', ['tab' => 'refetch']))
            ->assertSessionHasErrors('product_ids');

        $this->post(route('options.refetch.start'), [
            'scope' => 'selected',
            'product_ids' => [$first->id],
        ])->assertRedirect();

        $run = RefetchRun::query()->firstOrFail();
        $this->assertFalse($run->check_images);
        $this->assertSame([$first->id], $run->results()->pluck('product_id')->all());
        $this->assertDatabaseMissing('refetch_work_results', [
            'refetch_run_id' => $run->id,
            'product_id' => $second->id,
        ]);
        Bus::assertBatched(fn(PendingBatch $batch): bool => $batch->jobs->count() === 1
            && $batch->jobs->first()->productId === $first->id);
    }

    public function test_start_is_rejected_while_refetch_cleanup_holds_the_lifecycle_lock(): void
    {
        Bus::fake();
        Product::factory()->create();
        $lock = Cache::lock(
            RefetchRun::LIFECYCLE_LOCK,
            RefetchRun::LIFECYCLE_LOCK_SECONDS,
        );
        $this->assertTrue($lock->get());

        try {
            $this->post(route('options.refetch.start'), ['scope' => 'all'])
                ->assertRedirect(route('options.index', ['tab' => 'refetch']))
                ->assertSessionHasErrors([
                    'product_ids' => 'Refetch cannot start while another refetch action is in progress.',
                ]);
        } finally {
            $lock->release();
        }

        $this->assertDatabaseCount('refetch_runs', 0);
        Bus::assertNothingBatched();
    }

    public function test_starting_all_requires_an_existing_work(): void
    {
        Bus::fake();

        $this->post(route('options.refetch.start'), ['scope' => 'all'])
            ->assertRedirect(route('options.index', ['tab' => 'refetch']))
            ->assertSessionHasErrors('product_ids');

        $this->assertDatabaseCount('refetch_runs', 0);
        Bus::assertNothingBatched();
    }

    public function test_review_renders_role_specific_tabs_and_ignore_defaults(): void
    {
        [$run,, $result] = $this->reviewRun();

        $this->assertArrayHasKey(RefetchCategory::Titles->value, $result->fresh()->changes);
        $this->assertNotEmpty($result->fresh()->changesFor(RefetchCategory::Titles));

        $response = $this->get(route('options.refetch.show', $run));

        $response->assertOk()
            ->assertSeeInOrder([
                'Titles',
                'Descriptions',
                'Series',
                'Age',
                'Product Format',
                'Circle',
                'Maker ID',
                'Scenario Author',
                'Voice Actor',
                'Illustration Author',
                'Author',
                'Tags',
                'Cover',
                'Sample Images',
            ])
            ->assertSee('Set Overwrite for All')
            ->assertSee('Sets each unresolved tab that contains changes to Overwrite.')
            ->assertSee('Apply All Tabs')
            ->assertSee('Reject Run');
    }

    public function test_dlsite_rating_review_always_shows_both_scales_and_overwrites_cached_values_together(): void
    {
        Option::setRatingScale(RatingScale::Five);
        $product = Product::factory()->create([
            'dlsite_rating_5' => '4.50',
            'dlsite_rating_10' => '9.00',
            'dlsite_rating_count' => 100,
        ]);
        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                RefetchCategory::Rating->value => [
                    'dlsite_rating' => [
                        'label' => 'DLsite Rating',
                        'old' => [
                            'dlsite_rating_5' => '4.50',
                            'dlsite_rating_10' => '9.00',
                            'dlsite_rating_count' => 100,
                        ],
                        'new' => [
                            'dlsite_rating_5' => '4.97',
                            'dlsite_rating_10' => '9.93',
                            'dlsite_rating_count' => 1000,
                        ],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'completed_at' => now(),
            'resolved_tabs' => array_values(array_diff(
                RefetchCategory::values(),
                [RefetchCategory::Rating->value],
            )),
        ])->save();

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->call('showCategory', RefetchCategory::Rating->value)
            ->assertSee('Up to 5')
            ->assertSee('Up to 10')
            ->assertSee('Vote count')
            ->assertSee('4.5')
            ->assertSee('9.0')
            ->assertSee('100')
            ->assertSee('4.97')
            ->assertSee('9.93')
            ->assertSee('(1,000 votes)');

        Storage::disk('local')->put(
            "Refetch/{$run->id}/Works/{$product->id}.json",
            '{"rating":"fetched"}',
        );

        app(RefetchService::class)->applyTab(
            $run,
            RefetchCategory::Rating,
            RefetchService::ACTION_OVERWRITE,
        );

        $product->refresh();
        $this->assertSame('4.97', $product->dlsite_rating_5);
        $this->assertSame('9.93', $product->dlsite_rating_10);
        $this->assertSame(1000, $product->dlsite_rating_count);
    }

    public function test_product_format_review_overwrites_dlsite_values_and_preserves_custom_values(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'Product Format Work',
            'product_format' => ['MOV', 'SND', 'MS2', 'custom:Audiobook'],
        ]);
        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                RefetchCategory::ProductFormat->value => [
                    'product_format' => [
                        'label' => 'Product Format',
                        'old' => ['MOV', 'SND', 'MS2'],
                        'new' => ['SOU', 'MS2', 'MV2'],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'completed_at' => now(),
            'resolved_tabs' => array_values(array_diff(
                RefetchCategory::values(),
                [RefetchCategory::ProductFormat->value],
            )),
        ])->save();

        app()->setLocale('ja');
        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->call('showCategory', RefetchCategory::ProductFormat->value)
            ->assertSet('activeCategory', RefetchCategory::ProductFormat->value)
            ->assertSee('作品形式')
            ->assertSee('動画')
            ->assertSee('ボイス・ASMR')
            ->set(
                'globalActions.' . RefetchCategory::ProductFormat->value,
                RefetchService::ACTION_OVERWRITE,
            )
            ->call('askApplyTab', RefetchCategory::ProductFormat->value)
            ->call('applyTab');

        $this->assertSame(['SOU', 'MS2', 'MV2', 'custom:Audiobook'], $product->fresh()->product_format);
    }

    #[DataProvider('announcementDateReviewActions')]
    public function test_announcement_date_review_respects_overwrite_and_ignore(
        string $action,
        string $expectedDate,
        bool $expectedChanged,
    ): void {
        Storage::fake('local');
        Storage::fake('public');
        $product = Product::factory()->create([
            'announce_date' => '2026-09-01 00:00:00',
        ]);
        $run = app(RefetchService::class)->createRun([$product->id], false);
        // Accepted changes cause RefetchService to promote the staged scraper JSON when the last tab is resolved, just as a real fetched refetch does.
        Storage::disk('local')->put(
            "Refetch/{$run->id}/Works/{$product->id}.json",
            json_encode(['japanese' => ['product_id' => $product->id], 'english' => []], JSON_THROW_ON_ERROR),
        );
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                RefetchCategory::AnnouncementDate->value => [
                    'announce_date' => [
                        'label' => 'Scheduled release date',
                        'old' => '2026-09-01 00:00:00',
                        'new' => '2026-09-24 00:00:00',
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'completed_at' => now(),
            'resolved_tabs' => array_values(array_diff(
                RefetchCategory::values(),
                [RefetchCategory::AnnouncementDate->value],
            )),
        ])->save();

        app(RefetchService::class)->applyTab($run, RefetchCategory::AnnouncementDate, $action);

        $this->assertSame($expectedDate, $product->fresh()->announce_date?->format('Y-m-d H:i:s'));
        $this->assertSame($action, data_get($result->fresh()->decisions, 'announce_date.announce_date.action'));
        $this->assertSame($expectedChanged, data_get($result->fresh()->decisions, 'announce_date.announce_date.changed'));
        $this->assertTrue($run->fresh()->tabResolved(RefetchCategory::AnnouncementDate));
    }

    #[DataProvider('siteIdReviewActions')]
    public function test_site_id_refetch_respects_overwrite_and_ignore(string $action, string $expectedSite): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $product = Product::factory()->create(['site_id' => 'maniax']);
        $run = app(RefetchService::class)->createRun([$product->id], false);
        Storage::disk('local')->put(
            "Refetch/{$run->id}/Works/{$product->id}.json",
            json_encode(['japanese' => ['product_id' => $product->id, 'site_id' => 'home'], 'english' => []], JSON_THROW_ON_ERROR),
        );
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [RefetchCategory::SiteId->value => [
                'site_id' => ['label' => 'Site ID', 'old' => 'maniax', 'new' => 'home'],
            ]],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'completed_at' => now(),
            'resolved_tabs' => array_values(array_diff(RefetchCategory::values(), [RefetchCategory::SiteId->value])),
        ])->save();

        app(RefetchService::class)->applyTab($run, RefetchCategory::SiteId, $action);
        $this->assertSame($expectedSite, $product->fresh()->site_id);
    }

    public static function siteIdReviewActions(): array
    {
        return [
            'overwrite' => [RefetchService::ACTION_OVERWRITE, 'home'],
            'ignore' => [RefetchService::ACTION_IGNORE, 'maniax'],
        ];
    }

    public static function announcementDateReviewActions(): array
    {
        return [
            'accept new date' => [RefetchService::ACTION_OVERWRITE, '2026-09-24 00:00:00', true],
            'ignore new date' => [RefetchService::ACTION_IGNORE, '2026-09-01 00:00:00', false],
        ];
    }

    public function test_product_format_ignore_preserves_current_value(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'Product Format Ignore Work',
            'product_format' => ['MOV', 'custom:Audiobook'],
        ]);
        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                RefetchCategory::ProductFormat->value => [
                    'product_format' => [
                        'label' => 'Product Format',
                        'old' => ['MOV'],
                        'new' => ['SOU'],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'completed_at' => now(),
            'resolved_tabs' => array_values(array_diff(
                RefetchCategory::values(),
                [RefetchCategory::ProductFormat->value],
            )),
        ])->save();

        app(RefetchService::class)->applyTab(
            $run,
            RefetchCategory::ProductFormat,
            RefetchService::ACTION_IGNORE,
        );

        $this->assertSame(['MOV', 'custom:Audiobook'], $product->fresh()->product_format);
        $this->assertSame(
            RefetchService::ACTION_IGNORE,
            data_get($result->fresh()->decisions, 'product_format.product_format.action'),
        );
    }

    public function test_fetch_records_full_metadata_for_a_custom_created_work_without_overwriting_json(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $product = Product::factory()->create([
            'maker_id' => null,
            'work_name' => 'Custom Title',
        ]);
        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $stagedPath = "Refetch/{$run->id}/Works/{$product->id}.json";
        Storage::disk('local')->put($stagedPath, json_encode([
            'japanese' => [
                'product_id' => $product->id,
                'maker_id' => 'RGNEW',
                'work_name' => 'DLSite Title',
                'age_category' => ['_name_' => 'R18'],
                'circle' => 'DLSite Circle',
            ],
            'english' => [],
        ], JSON_THROW_ON_ERROR));
        Process::fake([
            '*' => Process::result(output: json_encode([
                'product_id' => $product->id,
                'json_path' => $stagedPath,
            ], JSON_THROW_ON_ERROR)),
        ])->preventStrayProcesses();

        app(RefetchService::class)->fetchAndRecordResult($result, ['ja', 'en']);

        $this->assertTrue($result->refresh()->isFetched());
        $this->assertArrayHasKey(RefetchCategory::Titles->value, $result->changes);
        $this->assertArrayHasKey(RefetchCategory::Maker->value, $result->changes);
        $this->assertSame(RefetchRun::STATUS_REVIEW, $run->refresh()->status);
        $this->assertFalse(
            Storage::disk('local')->exists("Works/{$product->id}.json")
        );
    }

    #[DataProviderExternal(LanguageCases::class, 'metadata')]
    public function test_refetch_applies_title_description_and_tags_only_for_the_selected_language(DlsiteLanguage $selected): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])->preventStrayProcesses();
        $stored = $this->workLocales('RJ123456', 'Stored');
        $product = $this->createLocalizedWork($stored);
        $incoming = $this->workLocales($product->id, 'Fetched');
        $service = app(RefetchService::class);
        $run = $service->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), json_encode(['locales' => $incoming], JSON_THROW_ON_ERROR));
        $service->fetchAndRecordResult($result, array_keys($incoming));
        $this->assertSame(RefetchRun::STATUS_REVIEW, $run->refresh()->status);

        $code = $selected->value;
        $title = $selected === DlsiteLanguage::Japanese ? 'work_name' : "localization:{$code}:title";
        $description = $selected === DlsiteLanguage::Japanese ? 'description' : "localization:{$code}:description";
        $service->applyAll($run, [], [
            'titles' => [$result->id => [$title => 'overwrite']],
            'descriptions' => [$result->id => [$description => 'overwrite']],
            'tags' => [$result->id => [$code => 'overwrite']],
        ]);

        $stored[$code] = $incoming[$code];
        $this->assertStoredWorkLocales($product, $stored);
        $this->assertSame(['Custom tag'], $product->customGenres()->pluck('title')->all());
    }

    public function test_image_failures_keep_metadata_reviewable_and_disable_only_failed_image_categories(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $product = Product::factory()->create(['work_name' => 'Old Title']);
        $run = app(RefetchService::class)->createRun([$product->id], true);
        $result = $run->results()->firstOrFail();
        $stagedPath = "Refetch/{$run->id}/Works/{$product->id}.json";
        Storage::disk('local')->put($stagedPath, json_encode([
            'japanese' => [
                'product_id' => $product->id,
                'work_name' => 'New Title',
                'work_image' => 'https://img.dlsite.jp/cover.jpg',
                'sample_images' => ['https://img.dlsite.jp/sample-1.jpg'],
            ],
            'english' => [],
        ], JSON_THROW_ON_ERROR));
        Process::fake([
            '*' => Process::result(output: json_encode([
                'product_id' => $product->id,
                'json_path' => $stagedPath,
            ], JSON_THROW_ON_ERROR)),
        ])->preventStrayProcesses();
        Http::fake([
            'https://img.dlsite.jp/*' => Http::response('', 500),
        ])->preventStrayRequests();

        app(RefetchService::class)->fetchAndRecordResult($result, ['ja', 'en']);

        $result->refresh();
        $this->assertTrue($result->isFetched());
        $this->assertArrayHasKey('titles', $result->changes);
        $this->assertArrayNotHasKey('cover', $result->changes);
        $this->assertArrayNotHasKey('sample_images', $result->changes);
        $this->assertSame([
            'refetch.image.cover_download_failed',
            'refetch.image.sample_download_failed',
        ], collect($result->warnings)->pluck('key')->all());
        Process::assertRanTimes(fn(): bool => true, 1);
        Http::assertSentCount(10);
    }

    public function test_tabs_apply_incrementally_and_json_is_promoted_only_when_finished(): void
    {
        Storage::fake('local');
        [$run, $product, $result] = $this->reviewRun();
        Storage::disk('local')->put("Works/{$product->id}.json", '{"version":"old"}');
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), '{"version":"new","japanese":{"language_editions":[{"workno":"RJ01647180","display_order":1}]}}');
        Storage::disk('local')->put("Refetch/{$run->id}/Works/{$product->id} - RJ01647180.json", '{"original":"fetched"}');

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->set(
                'globalActions.' . RefetchCategory::Titles->value,
                RefetchService::ACTION_OVERWRITE,
            )
            ->call('askApplyTab', RefetchCategory::Titles->value)
            ->call('applyTab')
            ->assertNoRedirect();

        $this->assertSame('New Title', $product->refresh()->work_name);
        $this->assertSame('Old Description', $product->description);
        $this->assertSame('{"version":"old"}', Storage::disk('local')->get("Works/{$product->id}.json"));
        $this->assertSame(RefetchRun::STATUS_REVIEW, $run->refresh()->status);
        Storage::disk('local')->assertMissing("Works/{$product->id} - RJ01647180.json");

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->call('askRejectOrFinish')
            ->call('rejectOrFinish')
            ->assertRedirectToRoute('options.refetch.show', $run);

        $this->assertSame('Old Description', $product->refresh()->description);
        $this->assertSame(RefetchRun::STATUS_APPLIED, $run->refresh()->status);
        $this->assertSame('{"version":"new","japanese":{"language_editions":[{"workno":"RJ01647180","display_order":1}]}}', Storage::disk('local')->get("Works/{$product->id}.json"));
        $this->assertSame('{"original":"fetched"}', Storage::disk('local')->get("Works/{$product->id} - RJ01647180.json"));
    }

    public function test_apply_does_not_overlap_refetch_cleanup(): void
    {
        [$run, $product] = $this->reviewRun();
        $lock = Cache::lock(
            RefetchRun::LIFECYCLE_LOCK,
            RefetchRun::LIFECYCLE_LOCK_SECONDS,
        );
        $this->assertTrue($lock->get());

        try {
            Livewire::test(OptionsRefetchReview::class, ['run' => $run])
                ->set('globalActions.titles', RefetchService::ACTION_OVERWRITE)
                ->call('askApplyTab', RefetchCategory::Titles->value)
                ->call('applyTab')
                ->assertHasErrors('run')
                ->assertSee('Refetch changes cannot be applied while another refetch action is in progress.')
                ->assertNoRedirect();
        } finally {
            $lock->release();
        }

        $this->assertSame('Old Title', $product->fresh()->work_name);
        $this->assertFalse($run->fresh()->tabResolved(RefetchCategory::Titles));
    }

    public function test_failed_json_promotion_keeps_the_run_retryable(): void
    {
        [$run, $product, $result] = $this->reviewRun();
        $run->forceFill([
            'resolved_tabs' => array_values(array_unique([
                ...$run->resolved_tabs,
                RefetchCategory::Descriptions->value,
            ])),
        ])->save();
        $localDisk = Mockery::mock(Filesystem::class);
        $localDisk->shouldReceive('exists')->with('ImagePromotions/active.json')->andReturnFalse();
        $localDisk->shouldReceive('exists')
            ->once()
            ->with($this->stagedJsonPath($run, $product))
            ->andReturnTrue();
        $localDisk->shouldReceive('copy')
            ->once()
            ->with($this->stagedJsonPath($run, $product), "Works/{$product->id}.json")
            ->andReturnFalse();
        Storage::shouldReceive('disk')
            ->with('local')
            ->andReturn($localDisk);

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->set('globalActions.titles', RefetchService::ACTION_OVERWRITE)
            ->call('askApplyTab', RefetchCategory::Titles->value)
            ->call('applyTab')
            ->assertHasErrors('run')
            ->assertSee('Failed to promote staged refetch file.')
            ->assertNoRedirect();

        $run->refresh();
        $this->assertSame(RefetchRun::STATUS_REVIEW, $run->status);
        $this->assertFalse($run->tabResolved(RefetchCategory::Titles));
    }

    public static function originalPromotionFailures(): array
    {
        return [
            'copy fails' => ['copy'],
            'existence check fails' => ['exists'],
            'original missing' => ['missing'],
        ];
    }

    #[DataProvider('originalPromotionFailures')]
    public function test_original_json_promotion_does_not_block_applied_metadata_or_other_works(string $failure): void
    {
        $disk = Storage::fake('local');
        [$run, $product, $result] = $this->reviewRun();
        $second = Product::factory()->create(['work_name' => 'Old Title', 'description' => 'Old Description']);
        $run->results()->create([
            'product_id' => $second->id,
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => $result->changes,
            'decisions' => [],
            'warnings' => [],
        ]);
        $run->forceFill(['processed_count' => 2, 'fetched_count' => 2])->save();

        $jsonPath = $this->stagedJsonPath($run, $product);
        $mainJson = json_encode(['japanese' => ['translation_info' => ['original_workno' => 'RJ01647180']]]);
        $disk->put($jsonPath, $mainJson);
        $disk->put($this->stagedJsonPath($run, $second), '{}');
        $originalPath = "Refetch/{$run->id}/Works/{$product->id} - RJ01647180.json";
        $destination = "Works/{$product->id} - RJ01647180.json";
        if ($failure !== 'missing') {
            $disk->put($originalPath, '{"original":"fetched"}');
        }

        $mock = Mockery::mock($disk);
        $mock->shouldReceive('exists')->andReturnUsing(fn(string $path): bool => $disk->exists($path))->byDefault();
        $mock->shouldReceive('copy')->andReturnUsing(fn(string $source, string $target): bool => $disk->copy($source, $target))->byDefault();
        if ($failure === 'exists') {
            $mock->shouldReceive('exists')->once()->with($originalPath)
                ->andThrow(UnableToCheckFileExistence::forLocation($originalPath));
        } elseif ($failure === 'copy') {
            $mock->shouldReceive('copy')->once()->with($originalPath, $destination)
                ->andThrow(UnableToCopyFile::fromLocationTo($originalPath, $destination));
        }
        Storage::shouldReceive('disk')->with('local')->andReturn($mock);
        Log::spy();

        app(RefetchService::class)->applyAll($run, ['titles' => RefetchService::ACTION_OVERWRITE]);

        $this->assertSame(RefetchRun::STATUS_APPLIED, $run->fresh()->status);
        $this->assertNotNull($run->fresh()->applied_at);
        $this->assertSame('New Title', $product->fresh()->work_name);
        $this->assertSame('New Title', $second->fresh()->work_name);
        $this->assertSame($mainJson, $disk->get("Works/{$product->id}.json"));
        $this->assertSame('{}', $disk->get("Works/{$second->id}.json"));
        $this->assertFalse($disk->exists($destination));
        if ($failure === 'missing') {
            Log::shouldNotHaveReceived('warning');
        } else {
            $this->assertSame('{"original":"fetched"}', $disk->get($originalPath));
            Log::shouldHaveReceived('warning')->once()->with(
                'Unable to promote original-work JSON after Refetch.',
                Mockery::on(fn(array $context): bool => $context['run_id'] === $run->id
                    && $context['product_id'] === $product->id
                    && $context['source'] === $originalPath
                    && $context['destination'] === $destination
                    && is_string($context['reason']) && $context['reason'] !== ''),
            );
        }
    }

    public function test_each_change_can_override_its_tab_global_choice(): void
    {
        [$run, $product, $result] = $this->reviewRun();
        $changes = $result->changes;
        $changes['titles']['localization:en:title'] = [
            'label' => 'English Title',
            'old' => $product->localizations()->where('locale', 'en')->value('title'),
            'new' => 'New English Title',
        ];
        $result->forceFill(['changes' => $changes])->save();

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->set('globalActions.titles', 'overwrite')
            ->set("actions.titles.{$result->id}.work_name", 'ignore')
            ->set("actions.titles.{$result->id}.localization:en:title", 'overwrite')
            ->call('askApplyTab', 'titles')
            ->call('applyTab')
            ->assertNoRedirect();

        $this->assertSame('Old Title', $product->refresh()->work_name);
        $this->assertSame('New English Title', $product->localizations()->where('locale', 'en')->value('title'));
        $result->refresh();
        $this->assertSame('ignore', data_get($result->decisions, 'titles.work_name.action'));
        $this->assertSame('overwrite', data_get($result->decisions, 'titles.localization:en:title.action'));
        $this->assertFalse(data_get($result->decisions, 'titles.work_name.changed'));
        $this->assertTrue(data_get($result->decisions, 'titles.localization:en:title.changed'));
    }

    public function test_refetch_can_apply_a_distinct_fetched_title_while_keeping_the_matching_stored_japanese_title(): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])->preventStrayProcesses();
        $product = Product::factory()->withTitles('Previous title', null)->create();
        $service = app(RefetchService::class);
        $run = $service->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), json_encode(['locales' => [
            'en' => ['work_name' => 'Previous title'],
            'ja' => ['product_id' => $product->id, 'work_name' => 'New Japanese title'],
        ]], JSON_THROW_ON_ERROR));

        $service->fetchAndRecordResult($result, ['ja', 'en']);
        $service->applyTab($run->refresh(), RefetchCategory::Titles, RefetchService::ACTION_IGNORE, [
            $result->id => ['localization:en:title' => RefetchService::ACTION_OVERWRITE],
        ]);
        $this->assertSame('Previous title', $product->fresh()->work_name);
        $this->assertSame('Previous title', $product->localizations()->where('locale', 'en')->value('title'));
    }

    public function test_refetch_clears_localized_fields_matching_japanese_when_approved(): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])->preventStrayProcesses();
        $product = Product::factory()->withTitles('Old Title', 'Optional English title')
            ->withEnglishDescription('Optional English description')->create(['description' => 'Old Description']);
        $fields = ['work_name' => 'Old Title', 'description' => 'Old Description'];
        $service = app(RefetchService::class);
        $run = $service->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), json_encode(['locales' => [
            'ja' => ['product_id' => $product->id] + $fields,
            'en' => $fields,
        ]], JSON_THROW_ON_ERROR));
        $service->fetchAndRecordResult($result, ['ja', 'en']);
        $run->refresh();
        $changes = $result->refresh()->changes;
        $this->assertNull($changes['titles']['localization:en:title']['new']);
        $this->assertNull($changes['descriptions']['localization:en:description']['new']);

        $service->applyTab($run, RefetchCategory::Titles, RefetchService::ACTION_IGNORE);
        $service->applyTab($run->fresh(), RefetchCategory::Descriptions, RefetchService::ACTION_OVERWRITE);
        $localization = $product->localizations()->where('locale', 'en')->sole();
        $this->assertSame('Optional English title', $localization->title);
        $this->assertNull($localization->description);
        $this->assertSame('Old Title', $product->fresh()->work_name);
        $this->assertSame('Old Description', $product->fresh()->description);
        $this->assertFalse(data_get($result->fresh()->decisions, 'titles.localization:en:title.changed'));
        $this->assertTrue(data_get($result->fresh()->decisions, 'descriptions.localization:en:description.changed'));
    }

    #[DataProvider('nonCircleContributorProvider')]
    public function test_applying_refetched_contributors_updates_the_work_timestamp(
        RefetchCategory $category,
        ProductContributorRole $role,
    ): void {
        Storage::fake('local');
        $product = Product::factory()->create();
        app(ProductContributorSync::class)->syncRole($product, $role, ['Old Contributor']);
        $updatedAt = $product->fresh()->updated_at;
        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                $category->value => [
                    $role->value => [
                        'label' => $role->label(),
                        'old' => ['Old Contributor'],
                        'new' => ['New Contributor'],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'completed_at' => now(),
            'resolved_tabs' => array_values(array_diff(
                RefetchCategory::values(),
                [$category->value],
            )),
        ])->save();
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), '{"version":"new"}');
        $this->travelTo($updatedAt->copy()->addMinute());

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->set("globalActions.{$category->value}", RefetchService::ACTION_OVERWRITE)
            ->call('askApplyTab', $category->value)
            ->call('applyTab')
            ->assertNoRedirect();

        $this->assertSame(
            ['New Contributor'],
            app(ProductContributorSync::class)->namesByRole($product->fresh())[$role->value],
        );
        $this->assertTrue($product->fresh()->updated_at->greaterThan($updatedAt));
        $this->assertTrue(data_get(
            $result->fresh()->decisions,
            "{$category->value}.{$role->value}.changed",
        ));
        $this->assertSame(
            '{"version":"new"}',
            Storage::disk('local')->get("Works/{$product->id}.json"),
        );

        $this->travelBack();
    }

    public function test_reject_before_any_tab_is_applied_keeps_product_and_json_unchanged(): void
    {
        Storage::fake('local');
        [$run, $product, $result] = $this->reviewRun();
        Storage::disk('local')->put("Works/{$product->id}.json", '{"version":"old"}');
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), '{"version":"new"}');

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->call('askRejectOrFinish')
            ->call('rejectOrFinish')
            ->assertRedirectToRoute('options.refetch.show', $run);

        $this->assertSame(RefetchRun::STATUS_REJECTED, $run->refresh()->status);
        $this->assertSame('Old Title', $product->refresh()->work_name);
        $this->assertSame('{"version":"old"}', Storage::disk('local')->get("Works/{$product->id}.json"));
    }

    public function test_json_is_not_promoted_when_all_refetch_changes_are_ignored(): void
    {
        Storage::fake('local');
        [$run, $product] = $this->reviewRun();
        Storage::disk('local')->put("Works/{$product->id}.json", '{"version":"old"}');
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), '{"version":"new"}');
        Storage::disk('local')->put("Refetch/{$run->id}/Works/{$product->id} - RJ01647180.json", '{"original":"fetched"}');

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->call('askApplyAll')
            ->call('applyAll')
            ->assertRedirectToRoute('options.refetch.show', $run);

        $this->assertSame(RefetchRun::STATUS_APPLIED, $run->refresh()->status);
        $this->assertFalse($run->results()->firstOrFail()->hasAppliedChanges());
        Storage::disk('local')->assertMissing("Works/{$product->id} - RJ01647180.json");
        $this->assertSame(
            '{"version":"old"}',
            Storage::disk('local')->get("Works/{$product->id}.json"),
        );
    }

    public function test_cancellation_settles_to_review_and_retains_failed_history(): void
    {
        $product = Product::factory()->create();
        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();

        $this->post(route('options.refetch.cancel', $run))
            ->assertRedirect(route('options.refetch.show', $run));

        $this->assertSame(RefetchRun::STATUS_CANCELLING, $run->refresh()->status);
        $this->assertNotNull($run->cancelled_at);

        app(RefetchService::class)->recordFailedResult(
            $result,
            'refetch.cancelled_before_fetch',
        );

        $run->refresh();
        $this->assertSame(RefetchRun::STATUS_REVIEW, $run->status);
        $this->assertSame(1, $run->total_count);
        $this->assertSame(1, $run->processed_count);
        $this->assertSame(0, $run->fetched_count);
        $this->assertSame(1, $run->failed_count);
        $this->assertTrue($run->hasReviewResults());

        $this->get(route('options.refetch.show', $run))
            ->assertOk()
            ->assertSee(__('errors.refetch.cancelled_before_fetch'));
    }

    public function test_starting_a_newer_run_makes_an_older_review_read_only(): void
    {
        [$olderRun, $product] = $this->reviewRun();
        app(RefetchService::class)->createRun([$product->id], false);

        $this->get(route('options.refetch.show', $olderRun))
            ->assertOk()
            ->assertSee('A newer refetch run exists. This run is read-only.')
            ->assertDontSee('Apply All Tabs');

        Livewire::test(OptionsRefetchReview::class, ['run' => $olderRun])
            ->set('globalActions.titles', 'overwrite')
            ->call('askApplyTab', 'titles')
            ->assertSet('confirmingApplyCategory', null)
            ->assertNoRedirect();

        $this->assertSame('Old Title', $product->refresh()->work_name);
        $this->assertSame(RefetchRun::STATUS_REVIEW, $olderRun->refresh()->status);
    }

    public function test_apply_all_overwrites_fetched_metadata_and_preserves_user_owned_fields_and_custom_tags(): void
    {
        Storage::fake('local');
        $product = Product::factory()
            ->withTitles('Old JP', 'Old EN')
            ->withEnglishDescription('Old English Description')
            ->create([
                'maker_id' => 'RGOLD',
                'description' => 'Old Description',
                'series' => 'Old Series',
                'age_category' => 'ALL_AGES',
                'circle' => 'Old Circle',
                'progress' => 'Completed',
                'score' => 9,
                'start_date' => ['year' => '2025', 'month' => '01', 'day' => '02'],
                'end_date' => ['year' => '2025', 'month' => '01', 'day' => '03'],
                'notes' => 'Keep my notes',
                'priority' => '2',
                'num_re_listen_times' => 4,
                're_listen_value' => 1,
            ]);
        app(ProductContributorSync::class)->sync($product, [
            ProductContributorRole::Circle->value => ['Old Circle'],
            ProductContributorRole::Scenario->value => ['Old Scenario'],
            ProductContributorRole::VoiceActor->value => ['Old Voice'],
            ProductContributorRole::Illustration->value => ['Old Artist'],
            ProductContributorRole::Author->value => ['Old Author'],
        ], 'RGOLD');
        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::Japanese->value => Genre::resolveIdsFromTitles(['Old JP Tag']),
            DlsiteLanguage::English->value => Genre::resolveIdsFromTitles(['Old EN Tag']),
        ], Genre::resolveIdsFromTitles(['Custom Tag']));
        $userOwnedFields = [
            'progress',
            'score',
            'start_date',
            'end_date',
            'notes',
            'priority',
            'num_re_listen_times',
            're_listen_value',
        ];
        $userOwnedValues = $product->fresh()->only($userOwnedFields);

        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                'titles' => [
                    'work_name' => ['label' => 'Japanese Title', 'old' => 'Old JP', 'new' => 'New JP'],
                    'localization:en:title' => ['label' => 'English Title', 'old' => 'Old EN', 'new' => 'New EN'],
                ],
                'descriptions' => [
                    'description' => ['label' => 'Japanese Description', 'old' => 'Old Description', 'new' => 'New Description'],
                    'localization:en:description' => ['label' => 'English Description', 'old' => 'Old English Description', 'new' => 'New English Description'],
                ],
                'series' => [
                    'series' => ['label' => 'Series', 'old' => 'Old Series', 'new' => 'New Series'],
                ],
                'age' => [
                    'age_category' => ['label' => 'Age', 'old' => 'ALL_AGES', 'new' => 'R18'],
                ],
                'circle' => [
                    'circle' => ['label' => 'Circle', 'old' => ['Old Circle'], 'new' => ['New Circle']],
                ],
                'maker' => [
                    'maker_id' => ['label' => 'Maker ID', 'old' => 'RGOLD', 'new' => 'RGNEW'],
                ],
                'scenario' => [
                    'scenario' => ['label' => 'Scenario Author', 'old' => ['Old Scenario'], 'new' => ['New Scenario']],
                ],
                'voice_actor' => [
                    'voice_actor' => ['label' => 'Voice Actor', 'old' => ['Old Voice'], 'new' => ['New Voice']],
                ],
                'illustration' => [
                    'illustration' => ['label' => 'Illustration Author', 'old' => ['Old Artist'], 'new' => ['New Artist']],
                ],
                'author' => [
                    'author' => ['label' => 'Author', 'old' => ['Old Author'], 'new' => ['New Author']],
                ],
                'tags' => [
                    'tags' => [
                        'label' => 'Fetched Tags',
                        'old' => [
                            'fetched' => ['ja' => ['Old JP Tag'], 'en' => ['Old EN Tag']],
                            'custom' => ['Custom Tag'],
                        ],
                        'new' => [
                            'fetched' => ['ja' => ['New JP Tag'], 'en' => ['New EN Tag']],
                            'custom' => ['Custom Tag'],
                        ],
                        'details' => [
                            'changed_locales' => ['ja', 'en'],
                            'added' => ['ja' => ['New JP Tag'], 'en' => ['New EN Tag']],
                            'stale' => ['ja' => ['Old JP Tag'], 'en' => ['Old EN Tag']],
                            'custom_to_fetched' => ['ja' => [], 'en' => []],
                        ],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'completed_at' => now(),
            'resolved_tabs' => ['cover', 'sample_images'],
        ])->save();
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), '{"version":"new"}');

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->set(
                'globalActions',
                collect(RefetchCategory::cases())
                    ->mapWithKeys(fn(RefetchCategory $category): array => [
                        $category->value => RefetchService::ACTION_OVERWRITE,
                    ])
                    ->all(),
            )
            ->call('askApplyAll')
            ->call('applyAll')
            ->assertRedirectToRoute('options.refetch.show', $run);

        $product->refresh();
        $this->assertSame([
            'maker_id' => 'RGNEW',
            'work_name' => 'New JP',
            'localized_title' => 'New EN',
            'description' => 'New Description',
            'description_localized' => 'New English Description',
            'series' => 'New Series',
            'age_category' => 'R18',
            'circle' => 'New Circle',
        ], [
            'maker_id' => $product->maker_id,
            'work_name' => $product->work_name,
            'localized_title' => $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('title'),
            'description' => $product->description,
            'description_localized' => $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('description'),
            'series' => $product->series,
            'age_category' => $product->age_category,
            'circle' => $product->circle,
        ]);
        $this->assertSame($userOwnedValues, $product->only($userOwnedFields));
        $this->assertSame(['New JP Tag'], $product->fetchedGenresForLanguage(DlsiteLanguage::Japanese)->pluck('genres.title')->all());
        $this->assertSame(['New EN Tag'], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame(['Custom Tag'], $product->customGenres()->pluck('genres.title')->all());
        $contributors = app(ProductContributorSync::class)->namesByRole($product);
        $this->assertSame(['New Circle'], $contributors['circle']);
        $this->assertSame(['New Scenario'], $contributors['scenario']);
        $this->assertSame(['New Voice'], $contributors['voice_actor']);
        $this->assertSame(['New Artist'], $contributors['illustration']);
        $this->assertSame(['New Author'], $contributors['author']);
        $this->assertSame(RefetchRun::STATUS_APPLIED, $run->refresh()->status);
        $this->assertSame('{"version":"new"}', Storage::disk('local')->get("Works/{$product->id}.json"));
    }

    public function test_cover_and_samples_are_applied_independently_and_reviewed_as_images(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $product = Product::factory()->create([
            'id' => 'RJ000000001',
            'work_image' => 'storage/Works/RJ000000001/cover.png',
            'sample_images' => [
                'storage/Works/RJ000000001/sample_1.jpg',
                'storage/Works/RJ000000001/sample_2.jpg',
            ],
        ]);
        $untouchedProduct = Product::factory()->create([
            'id' => 'RJ000000002',
            'sample_images' => [],
        ]);
        $run = app(RefetchService::class)->createRun([$product->id], true);
        $result = $run->results()->firstOrFail();
        $stage = "Refetch/{$run->id}/Works/{$product->id}";
        Storage::disk('public')->put("Works/{$product->id}/cover.png", 'old-cover');
        Storage::disk('public')->put("Works/{$product->id}/sample_1.jpg", 'old-sample');
        Storage::disk('public')->put("Works/{$product->id}/sample_2.jpg", 'old-extra-sample');
        Storage::disk('public')->put("Works/{$product->id}/reference.jpg", 'unrelated-image');
        Storage::disk('public')->put(
            "Works/{$untouchedProduct->id}/sample_1.jpg",
            'untouched-product-image',
        );
        Storage::disk('public')->put("{$stage}/cover.jpg", 'new-cover');
        Storage::disk('public')->put("{$stage}/sample_1.jpg", 'new-sample');
        Storage::disk('local')->put("Refetch/{$run->id}/Works/{$product->id}.json", '{"version":"new"}');
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                'cover' => [
                    'cover' => [
                        'label' => 'Cover',
                        'old' => "storage/Works/{$product->id}/cover.png",
                        'new' => "storage/{$stage}/cover.jpg",
                        'staged_path' => "{$stage}/cover.jpg",
                    ],
                ],
                'sample_images' => [
                    'sample_images' => [
                        'label' => 'Sample Images',
                        'old' => [
                            "storage/Works/{$product->id}/sample_1.jpg",
                            "storage/Works/{$product->id}/sample_2.jpg",
                        ],
                        'new' => ["storage/{$stage}/sample_1.jpg"],
                        'staged_paths' => ["{$stage}/sample_1.jpg"],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'resolved_tabs' => array_values(array_diff(
                RefetchCategory::values(),
                ['cover', 'sample_images'],
            )),
        ])->save();

        $this->get(route('options.refetch.show', $run))
            ->assertOk();

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->call('showCategory', RefetchCategory::SampleImages->value)
            ->assertSee('refetch-preview-images', false)
            ->assertSee(asset("storage/{$stage}/sample_1.jpg"), false);

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->set('globalActions.cover', 'overwrite')
            ->call('askApplyTab', 'cover')
            ->call('applyTab')
            ->assertNoRedirect();

        $this->assertSame('new-cover', Storage::disk('public')->get("Works/{$product->id}/cover.jpg"));
        $this->assertFileDoesNotExist(
            Storage::disk('public')->path("Works/{$product->id}/cover.png")
        );
        $this->assertSame('old-sample', Storage::disk('public')->get("Works/{$product->id}/sample_1.jpg"));
        $this->assertSame(
            'old-extra-sample',
            Storage::disk('public')->get("Works/{$product->id}/sample_2.jpg"),
        );
        $this->assertSame(RefetchRun::STATUS_REVIEW, $run->refresh()->status);

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->set('globalActions.sample_images', 'overwrite')
            ->call('askApplyTab', 'sample_images')
            ->call('applyTab')
            ->assertNoRedirect();

        $this->assertSame('new-sample', Storage::disk('public')->get("Works/{$product->id}/sample_1.jpg"));
        $this->assertFileDoesNotExist(
            Storage::disk('public')->path("Works/{$product->id}/sample_2.jpg")
        );
        $this->assertSame(
            'unrelated-image',
            Storage::disk('public')->get("Works/{$product->id}/reference.jpg"),
        );
        $this->assertSame(
            'untouched-product-image',
            Storage::disk('public')->get("Works/{$untouchedProduct->id}/sample_1.jpg"),
        );
        $this->assertSame(RefetchRun::STATUS_APPLIED, $run->refresh()->status);
    }

    public function test_failed_image_database_update_restores_the_previous_canonical_image(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $product = Product::factory()->create([
            'id' => 'RJ000000001',
            'work_image' => 'storage/Works/RJ000000001/cover.jpg',
            'sample_images' => [],
        ]);
        $run = app(RefetchService::class)->createRun([$product->id], true);
        $result = $run->results()->firstOrFail();
        $stage = "Refetch/{$run->id}/Works/{$product->id}";
        Storage::disk('public')->put("Works/{$product->id}/cover.jpg", 'old-cover');
        Storage::disk('public')->put("{$stage}/cover.jpg", 'new-cover');
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                'cover' => [
                    'cover' => [
                        'label' => 'Cover',
                        'old' => $product->work_image,
                        'new' => "storage/{$stage}/cover.jpg",
                        'staged_path' => "{$stage}/cover.jpg",
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'resolved_tabs' => array_values(array_diff(
                RefetchCategory::values(),
                ['cover'],
            )),
        ])->save();
        $this->travelTo($product->updated_at->copy()->addMinute());
        Event::listen(
            'eloquent.updating: ' . Product::class,
            function (Product $updatingProduct) use ($product): void {
                if ($updatingProduct->is($product)) {
                    throw new RuntimeException('Simulated product update failure.');
                }
            },
        );

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->set('globalActions.cover', RefetchService::ACTION_OVERWRITE)
            ->call('askApplyTab', 'cover')
            ->call('applyTab')
            ->assertHasErrors('run')
            ->assertNoRedirect();

        $this->assertSame(
            'old-cover',
            Storage::disk('public')->get("Works/{$product->id}/cover.jpg"),
        );
        $this->assertSame(
            [],
            Storage::disk('public')->allFiles(
                "Refetch/{$run->id}/Backups/Works/{$product->id}",
            ),
        );
        $this->assertFalse($run->fresh()->tabResolved(RefetchCategory::Cover));
        $this->assertSame([], $result->fresh()->decisions);
        $this->travelBack();
    }

    public function test_detailed_tag_choices_preserve_each_existing_tag_decision(): void
    {
        Storage::fake('local');
        $product = Product::factory()->create();
        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::Japanese->value => Genre::resolveIdsFromTitles(['Stale JP']),
            DlsiteLanguage::English->value => Genre::resolveIdsFromTitles(['Stale EN']),
        ], Genre::resolveIdsFromTitles(['Overlap', 'Keep Custom']));
        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                'tags' => [
                    'tags' => [
                        'label' => 'Fetched Tags',
                        'old' => [
                            'fetched' => ['ja' => ['Stale JP'], 'en' => ['Stale EN']],
                            'custom' => ['Keep Custom', 'Overlap'],
                        ],
                        'new' => [
                            'fetched' => ['ja' => ['Added JP', 'Overlap'], 'en' => ['Added EN']],
                            'custom' => ['Keep Custom', 'Overlap'],
                        ],
                        'details' => [
                            'changed_locales' => ['ja', 'en'],
                            'added' => ['ja' => ['Added JP'], 'en' => ['Added EN']],
                            'stale' => ['ja' => ['Stale JP'], 'en' => ['Stale EN']],
                            'custom_to_fetched' => ['ja' => ['Overlap'], 'en' => []],
                        ],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'resolved_tabs' => array_values(array_diff(RefetchCategory::values(), ['tags'])),
        ])->save();
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), '{"version":"new"}');
        $updatedAtBeforeApply = $product->fresh()->updated_at;
        $this->travelTo($updatedAtBeforeApply->copy()->addMinute());

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->set('globalActions.tags', 'ignore')
            ->set("actions.tags.{$result->id}.ja", 'detailed')
            ->set("actions.tags.{$result->id}.en", 'detailed')
            ->set(
                "tagActions.{$result->id}",
                [
                    'locales' => [
                        'ja' => ['added' => 'ignore', 'stale' => 'move_to_custom'],
                        'en' => ['added' => 'add_as_fetched', 'stale' => 'remove'],
                    ],
                    'custom_to_fetched' => 'keep_custom',
                ],
            )
            ->call('askApplyTab', 'tags')
            ->call('applyTab')
            ->assertNoRedirect();

        $product->refresh();
        $this->assertTrue($product->updated_at->greaterThan($updatedAtBeforeApply));
        $this->assertSame([], $product->fetchedGenresForLanguage(DlsiteLanguage::Japanese)->pluck('genres.title')->all());
        $this->assertSame(['Added EN'], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertEqualsCanonicalizing(
            ['Keep Custom', 'Overlap', 'Stale JP'],
            $product->customGenres()->pluck('genres.title')->all(),
        );
        $this->assertSame('detailed', data_get($result->fresh()->decisions, 'tags.tags.locales.ja.action'));
        $this->assertSame('detailed', data_get($result->fresh()->decisions, 'tags.tags.locales.en.action'));
        $this->assertSame(RefetchRun::STATUS_APPLIED, $run->refresh()->status);
        $this->travelBack();
    }


    public function test_detailed_tag_move_to_custom_ignores_tags_still_fetched_in_an_unrefreshed_language(): void
    {
        Storage::fake('local');
        $product = Product::factory()->create();
        $shared = Genre::resolveByTitle('Shared Fetched Tag');
        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::Japanese->value => [$shared->getKey()],
            DlsiteLanguage::English->value => [$shared->getKey()],
        ], []);

        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                'tags' => [
                    'tags' => [
                        'label' => 'Fetched Tags',
                        'old' => [
                            'fetched' => [
                                'ja' => ['Shared Fetched Tag'],
                            ],
                            'custom' => [],
                        ],
                        'new' => [
                            'fetched' => [
                                'ja' => [],
                            ],
                            'custom' => [],
                        ],
                        'details' => [
                            'changed_locales' => ['ja'],
                            'added' => ['ja' => []],
                            'stale' => ['ja' => ['Shared Fetched Tag']],
                            'custom_to_fetched' => ['ja' => []],
                        ],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'resolved_tabs' => array_values(array_diff(RefetchCategory::values(), ['tags'])),
        ])->save();
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), '{"version":"new"}');

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->set("actions.tags.{$result->id}.ja", RefetchService::ACTION_DETAILED)
            ->set("tagActions.{$result->id}.locales.ja.stale", RefetchService::TAG_STALE_MOVE_TO_CUSTOM)
            ->call('askApplyTab', 'tags')
            ->call('applyTab')
            ->assertNoRedirect();

        $product->refresh();
        $this->assertSame([], $product->fetchedGenresForLanguage(DlsiteLanguage::Japanese)->pluck('genres.title')->all());
        $this->assertSame(['Shared Fetched Tag'], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame([], $product->customGenres()->pluck('genres.title')->all());
    }

    public function test_invalid_tab_key_is_rejected_by_livewire_validation(): void
    {
        [$run] = $this->reviewRun();

        Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->call('askApplyTab', 'unexpected')
            ->assertHasErrors('category')
            ->assertNoRedirect();

        $this->assertSame(RefetchRun::STATUS_REVIEW, $run->refresh()->status);
    }

    public function test_refetch_tag_colors_remain_optional_on_the_review_surface(): void
    {
        $tag = Genre::query()->create([
            'title' => 'Colored Refetch Tag',
            'color' => '#aa3366',
            'text_color' => '#ffffff',
        ]);
        [$run,, $result] = $this->reviewRun();
        $result->forceFill([
            'changes' => [
                'tags' => [
                    'tags' => [
                        'label' => 'Fetched Tags',
                        'old' => ['fetched' => ['ja' => [], 'en' => []], 'custom' => []],
                        'new' => ['fetched' => ['ja' => [$tag->title], 'en' => []], 'custom' => []],
                        'details' => [
                            'changed_locales' => ['ja'],
                            'added' => ['ja' => [$tag->title], 'en' => []],
                            'stale' => ['ja' => [], 'en' => []],
                            'custom_to_fetched' => ['ja' => [], 'en' => []],
                        ],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'resolved_tabs' => array_values(array_diff(RefetchCategory::values(), ['tags'])),
        ])->save();

        $this->get(route('options.refetch.show', $run))
            ->assertOk()
            ->assertDontSee('--tag-color: #aa3366;', false);

        Option::setTagColorSurfaces([
            ...Option::tagColorSurfaces(),
            Option::TAG_COLOR_SURFACE_REFETCH => true,
        ]);

        $this->get(route('options.refetch.show', $run))
            ->assertOk()
            ->assertSee('--tag-color: #aa3366;', false)
            ->assertSee('--tag-text-color: #ffffff;', false);
    }

    /**
     * @return array{RefetchRun, Product, RefetchWorkResult}
     */
    private function reviewRun(): array
    {
        $product = Product::factory()->create([
            'work_name' => 'Old Title',
            'description' => 'Old Description',
        ]);
        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                RefetchCategory::Titles->value => [
                    'work_name' => [
                        'label' => 'Japanese Title',
                        'old' => 'Old Title',
                        'new' => 'New Title',
                    ],
                ],
                RefetchCategory::Descriptions->value => [
                    'description' => [
                        'label' => 'Japanese Description',
                        'old' => 'Old Description',
                        'new' => 'New Description',
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'completed_at' => now(),
            'resolved_tabs' => array_values(array_diff(
                RefetchCategory::values(),
                [RefetchCategory::Titles->value, RefetchCategory::Descriptions->value],
            )),
        ])->save();

        return [$run, $product, $result];
    }

    private function stagedJsonPath(RefetchRun $run, Product $product): string
    {
        return "Refetch/{$run->id}/Works/{$product->id}.json";
    }

    public static function nonCircleContributorProvider(): iterable
    {
        yield 'scenario author' => [
            RefetchCategory::Scenario,
            ProductContributorRole::Scenario,
        ];
        yield 'voice actor' => [
            RefetchCategory::VoiceActor,
            ProductContributorRole::VoiceActor,
        ];
        yield 'illustration author' => [
            RefetchCategory::Illustration,
            ProductContributorRole::Illustration,
        ];
        yield 'author' => [
            RefetchCategory::Author,
            ProductContributorRole::Author,
        ];
    }

    public function test_all_ignore_tag_review_is_a_true_no_op(): void
    {
        Storage::fake('local');
        $product = Product::factory()->create();
        app(ProductGenreSync::class)->sync($product, [
            'ja' => Genre::resolveIdsFromTitles(['Ignore Existing Fetched']),
        ], Genre::resolveIdsFromTitles(['Ignore Existing Custom']));
        $product = $product->fresh();
        $updatedAt = $product->updated_at;

        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                'tags' => [
                    'tags' => [
                        'label' => 'Fetched Tags',
                        'old' => ['fetched' => ['ja' => ['Ignore Existing Fetched']], 'custom' => ['Ignore Existing Custom']],
                        'new' => ['fetched' => ['ja' => ['Ignore Incoming Fetched']], 'custom' => ['Ignore Existing Custom']],
                        'details' => [
                            'changed_locales' => ['ja'],
                            'added' => ['ja' => ['Ignore Incoming Fetched']],
                            'stale' => ['ja' => ['Ignore Existing Fetched']],
                            'custom_to_fetched' => ['ja' => []],
                        ],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'resolved_tabs' => array_values(array_diff(RefetchCategory::values(), ['tags'])),
        ])->save();
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), '{"version":"ignored"}');

        $this->travelTo($updatedAt->copy()->addMinute());
        app(RefetchService::class)->applyTab($run->fresh(), RefetchCategory::Tags, RefetchService::ACTION_IGNORE);

        $product->refresh();
        $this->assertTrue($product->updated_at->equalTo($updatedAt));
        $this->assertSame(['Ignore Existing Fetched'], $product->fetchedGenresForLanguage('ja')->pluck('genres.title')->all());
        $this->assertSame(['Ignore Existing Custom'], $product->customGenres()->pluck('genres.title')->all());
        $this->assertFalse((bool) data_get($result->fresh()->decisions, 'tags.tags.changed'));
        $this->assertSame(RefetchService::ACTION_IGNORE, data_get($result->fresh()->decisions, 'tags.tags.locales.ja.action'));
        $this->travelBack();
    }

    public function test_custom_tag_promotion_uses_the_same_effective_locale_actions_in_review_and_apply(): void
    {
        Storage::fake('local');
        $product = Product::factory()->create();
        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::Japanese->value => Genre::resolveIdsFromTitles(['Old JP']),
            DlsiteLanguage::English->value => Genre::resolveIdsFromTitles(['Old EN']),
        ], Genre::resolveIdsFromTitles(['Shared Promotion Overlap']));
        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                'tags' => [
                    'tags' => [
                        'label' => 'Fetched Tags',
                        'old' => [
                            'fetched' => ['ja' => ['Old JP'], 'en' => ['Old EN']],
                            'custom' => ['Shared Promotion Overlap'],
                        ],
                        'new' => [
                            'fetched' => ['ja' => ['Shared Promotion Overlap'], 'en' => ['Shared Promotion Overlap']],
                            'custom' => ['Shared Promotion Overlap'],
                        ],
                        'details' => [
                            'changed_locales' => ['ja', 'en'],
                            'added' => ['ja' => [], 'en' => []],
                            'stale' => ['ja' => ['Old JP'], 'en' => ['Old EN']],
                            'custom_to_fetched' => [
                                'ja' => ['Shared Promotion Overlap'],
                                'en' => ['Shared Promotion Overlap'],
                            ],
                        ],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'resolved_tabs' => array_values(array_diff(RefetchCategory::values(), ['tags'])),
        ])->save();
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), '{"version":"new"}');

        $component = Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->call('showCategory', 'tags')
            ->set('globalActions.tags', RefetchService::ACTION_IGNORE)
            ->set("actions.tags.{$result->id}.en", RefetchService::ACTION_DETAILED)
            ->set("tagActions.{$result->id}.locales.en.stale", RefetchService::TAG_STALE_REMOVE)
            ->assertSet("actions.tags.{$result->id}.ja", RefetchService::ACTION_INHERIT);

        preg_match('/<section class="refetch-custom-to-fetched">(.*?)<\/section>/s', $component->html(), $matches);
        $this->assertNotEmpty($matches);
        $this->assertStringContainsString('Shared Promotion Overlap', $matches[1]);

        $component
            ->call('askApplyTab', 'tags')
            ->call('applyTab')
            ->assertNoRedirect();

        $this->assertSame(
            ['Old JP'],
            $product->fresh()->fetchedGenresForLanguage(DlsiteLanguage::Japanese)->pluck('genres.title')->all(),
        );
        $this->assertSame(
            ['Shared Promotion Overlap'],
            $product->fresh()->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all(),
        );
        $this->assertSame([], $product->fresh()->customGenres()->pluck('genres.title')->all());
        $this->assertSame(
            RefetchService::ACTION_IGNORE,
            data_get($result->fresh()->decisions, 'tags.tags.locales.ja.action'),
        );
        $this->assertSame(
            RefetchService::ACTION_DETAILED,
            data_get($result->fresh()->decisions, 'tags.tags.locales.en.action'),
        );
    }

    public function test_detailed_custom_promotion_does_not_leak_into_inherited_overwrite_locale(): void
    {
        Storage::fake('local');
        $product = Product::factory()->create();
        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::Japanese->value => Genre::resolveIdsFromTitles(['Old JP']),
            DlsiteLanguage::English->value => Genre::resolveIdsFromTitles(['Old EN']),
        ], Genre::resolveIdsFromTitles(['Shared Promotion Overlap']));
        $run = app(RefetchService::class)->createRun([$product->id], false);
        $result = $run->results()->firstOrFail();
        $result->forceFill([
            'status' => RefetchWorkResult::STATUS_FETCHED,
            'changes' => [
                'tags' => [
                    'tags' => [
                        'label' => 'Fetched Tags',
                        'old' => [
                            'fetched' => ['ja' => ['Old JP'], 'en' => ['Old EN']],
                            'custom' => ['Shared Promotion Overlap'],
                        ],
                        'new' => [
                            'fetched' => [
                                'ja' => ['Japanese Incoming', 'Shared Promotion Overlap'],
                                'en' => ['English Incoming', 'Shared Promotion Overlap'],
                            ],
                            'custom' => ['Shared Promotion Overlap'],
                        ],
                        'details' => [
                            'changed_locales' => ['ja', 'en'],
                            'added' => [
                                'ja' => ['Japanese Incoming'],
                                'en' => ['English Incoming'],
                            ],
                            'stale' => ['ja' => ['Old JP'], 'en' => ['Old EN']],
                            'custom_to_fetched' => [
                                'ja' => ['Shared Promotion Overlap'],
                                'en' => ['Shared Promotion Overlap'],
                            ],
                        ],
                    ],
                ],
            ],
        ])->save();
        $run->forceFill([
            'status' => RefetchRun::STATUS_REVIEW,
            'processed_count' => 1,
            'fetched_count' => 1,
            'resolved_tabs' => array_values(array_diff(RefetchCategory::values(), ['tags'])),
        ])->save();
        Storage::disk('local')->put($this->stagedJsonPath($run, $product), '{"version":"new"}');

        $component = Livewire::test(OptionsRefetchReview::class, ['run' => $run])
            ->call('showCategory', 'tags')
            ->set('globalActions.tags', RefetchService::ACTION_OVERWRITE)
            ->set("actions.tags.{$result->id}.en", RefetchService::ACTION_DETAILED)
            ->set("tagActions.{$result->id}.locales.en.stale", RefetchService::TAG_STALE_REMOVE)
            ->assertSet("actions.tags.{$result->id}.ja", RefetchService::ACTION_INHERIT);

        preg_match('/<section class="refetch-custom-to-fetched">(.*?)<\/section>/s', $component->html(), $matches);
        $this->assertNotEmpty($matches);
        $this->assertStringContainsString('Shared Promotion Overlap', $matches[1]);

        $component
            ->call('askApplyTab', 'tags')
            ->call('applyTab')
            ->assertNoRedirect();

        $product->refresh();
        $this->assertEqualsCanonicalizing(
            ['Japanese Incoming'],
            $product->fetchedGenresForLanguage(DlsiteLanguage::Japanese)->pluck('genres.title')->all(),
        );
        $this->assertEqualsCanonicalizing(
            ['English Incoming', 'Shared Promotion Overlap'],
            $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all(),
        );
        $this->assertSame([], $product->customGenres()->pluck('genres.title')->all());
        $this->assertSame(
            RefetchService::ACTION_OVERWRITE,
            data_get($result->fresh()->decisions, 'tags.tags.locales.ja.action'),
        );
        $this->assertSame(
            RefetchService::ACTION_DETAILED,
            data_get($result->fresh()->decisions, 'tags.tags.locales.en.action'),
        );
    }
}
