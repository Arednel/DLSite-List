<?php

namespace Tests\Feature;

use App\Enums\BulkImportItemStatus;
use App\Enums\BulkImportRunStatus;
use App\Enums\DlsiteLanguage;
use App\Enums\ProductField;
use App\Enums\RatingScale;
use App\Enums\UiLanguage;
use App\Jobs\FinishBulkImportRunJob;
use App\Jobs\ImportBulkWorkJob;
use App\Models\BulkImportItem;
use App\Models\BulkImportRun;
use App\Models\Genre;
use App\Models\Option;
use App\Models\Product;
use App\Support\BulkImport\BulkImportService;
use App\Support\DLSite\DLSiteProductImporter;
use App\Support\DLSite\DLSiteProductImportInput;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\TimeoutExceededException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class BulkImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_modal_completion_uses_locale_pluralization_for_queued_works(): void
    {
        Bus::fake();
        Option::setUiLanguage(UiLanguage::Romanian);

        $this->post(route('products.store.bulk'), [
            'product_code_list' => "RJ000000101\nRJ000000102",
            'metadata_language' => DlsiteLanguage::English->value,
            'modal' => '1',
        ])
            ->assertOk()
            ->assertViewIs('WorkFormCompleted')
            ->assertSee('2 lucrări au fost adăugate în coadă. Importul continuă în fundal.')
            ->assertDontSee('2 lucrare a fost adăugată în coadă. Importul continuă în fundal.|2 lucrări au fost adăugate în coadă. Importul continuă în fundal.|2 de lucrări au fost adăugate în coadă. Importul continuă în fundal.');
    }

    public function test_current_fetch_language_snapshot_round_trips_without_repair(): void
    {
        $input = new DLSiteProductImportInput(
            values: [],
            visibleFields: [],
            submitted: [],
            autoSeriesFromTitleName: false,
            metadataLanguage: DlsiteLanguage::English,
            fetchLanguages: ['ja', 'en'],
        );

        $restored = DLSiteProductImportInput::fromSnapshot($input->toSnapshot());

        $this->assertSame(DlsiteLanguage::English, $restored->metadataLanguage);
        $this->assertSame(['ja', 'en'], $restored->fetchLanguages);
    }

    public function test_current_fetch_language_snapshot_rejects_an_incomplete_language_list(): void
    {
        $input = new DLSiteProductImportInput(
            values: [],
            visibleFields: [],
            submitted: [],
            autoSeriesFromTitleName: false,
            metadataLanguage: DlsiteLanguage::English,
            fetchLanguages: ['ja', 'en'],
        );
        $snapshot = $input->toSnapshot();
        $snapshot['fetch_languages'] = ['ja'];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Bulk Import snapshot has incomplete fetch_languages.');

        DLSiteProductImportInput::fromSnapshot($snapshot);
    }

    public function test_bulk_import_keeps_the_rendered_metadata_language_in_the_fetch_snapshot_after_options_change(): void
    {
        Bus::fake();
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::English);
        Option::setDlsiteMetadataFetchLanguages([]);

        $this->get(route('products.create.bulk'))
            ->assertOk()
            ->assertSeeInOrder([
                'name="metadata_language"',
                'value="en"',
            ], false);

        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);

        $this->post(route('products.store.bulk'), [
            'product_code_list' => 'RJ000000109',
            'metadata_language' => DlsiteLanguage::English->value,
        ])->assertRedirect();

        $run = BulkImportRun::query()->firstOrFail();
        $this->assertSame(DlsiteLanguage::English->value, data_get($run->input_snapshot, 'metadata_language'));
        $this->assertSame(['ja', 'en'], data_get($run->input_snapshot, 'fetch_languages'));
    }

    public function test_bulk_validation_retry_uses_current_configured_metadata_language(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);

        $this->from(route('products.create.bulk'))
            ->post(route('products.store.bulk'), [
                'product_code_list' => '',
                'metadata_language' => DlsiteLanguage::English->value,
            ])
            ->assertRedirect(route('products.create.bulk'))
            ->assertSessionHasErrors(['product_code_list']);

        $this->get(route('products.create.bulk'))
            ->assertOk()
            ->assertSeeInOrder([
                'name="metadata_language"',
                'value="ja"',
            ], false);
    }

    public function test_bulk_job_uses_fixed_timeout_and_shared_overlap_lock(): void
    {
        $job = new ImportBulkWorkJob(1);

        $this->assertSame(3500, ImportBulkWorkJob::TIMEOUT_SECONDS);
        $this->assertSame(ImportBulkWorkJob::TIMEOUT_SECONDS, $job->timeout);
        $this->assertTrue($job->failOnTimeout);
        $this->assertSame(1, $job->maxExceptions);

        $middleware = $job->middleware();

        $this->assertCount(1, $middleware);
        $this->assertInstanceOf(WithoutOverlapping::class, $middleware[0]);
        $this->assertSame('bulk-import-dlsite-work', $middleware[0]->key);
        $this->assertSame(5, $middleware[0]->releaseAfter);
        $this->assertSame(3600, $middleware[0]->expiresAfter);
        $this->assertTrue($middleware[0]->shareKey);
    }

    public function test_start_is_blocked_while_bulk_import_lifecycle_lock_is_held(): void
    {
        Bus::fake();
        $lock = Cache::lock(BulkImportRun::LIFECYCLE_LOCK, BulkImportRun::LIFECYCLE_LOCK_SECONDS);

        $this->assertTrue($lock->get());

        try {
            try {
                app(BulkImportService::class)->start(
                    ['RJ000000099'],
                    new DLSiteProductImportInput(
                        values: [],
                        visibleFields: [ProductField::ProductCode->value],
                        submitted: [],
                        autoSeriesFromTitleName: true,
                    ),
                );
                $this->fail('Expected the shared Bulk Import lifecycle lock to block run creation.');
            } catch (RuntimeException $exception) {
                $this->assertSame('bulk_import.busy', $exception->getMessage());
                $this->assertInstanceOf(LockTimeoutException::class, $exception->getPrevious());
            }
        } finally {
            $lock->release();
        }

        $this->assertDatabaseCount('bulk_import_runs', 0);
        Bus::assertNothingDispatched();
    }

    public function test_busy_start_error_is_localized_at_the_controller_boundary(): void
    {
        Bus::fake();
        Option::setUiLanguage(UiLanguage::Japanese);
        $lock = Cache::lock(BulkImportRun::LIFECYCLE_LOCK, BulkImportRun::LIFECYCLE_LOCK_SECONDS);

        $this->assertTrue($lock->get());

        try {
            $this->from(route('products.create.bulk'))
                ->post(route('products.store.bulk'), [
                    'product_code_list' => 'RJ000000099',
                    'metadata_language' => DlsiteLanguage::Japanese->value,
                ])
                ->assertRedirect(route('products.create.bulk'))
                ->assertSessionHasErrors([
                    'product_code_list' => '別の一括インポート操作が進行中のため、一括インポートを開始できません。',
                ]);
        } finally {
            $lock->release();
        }

        $this->assertDatabaseCount('bulk_import_runs', 0);
        Bus::assertNothingDispatched();
    }

    public function test_non_lock_exception_with_busy_message_is_not_reported_as_a_busy_import(): void
    {
        Bus::shouldReceive('chain')
            ->once()
            ->andThrow(new RuntimeException('bulk_import.busy'));

        $this->withoutExceptionHandling();

        try {
            $this->post(route('products.store.bulk'), [
                'product_code_list' => 'RJ000000099',
                'metadata_language' => DlsiteLanguage::English->value,
            ]);
            $this->fail('Expected the dispatch exception to propagate.');
        } catch (RuntimeException $exception) {
            $this->assertSame('bulk_import.busy', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertDatabaseHas('bulk_import_runs', [
            'status' => BulkImportRunStatus::Failed->value,
        ]);
    }

    public function test_bulk_import_validation_errors_use_the_operational_catalog_in_japanese(): void
    {
        Option::setUiLanguage(UiLanguage::Japanese);

        $this->from(route('products.create.bulk'))
            ->post(route('products.store.bulk'), [
                'product_code_list' => '',
                'metadata_language' => DlsiteLanguage::Japanese->value,
            ])
            ->assertRedirect(route('products.create.bulk'))
            ->assertSessionHasErrors([
                'product_code_list' => '作品コードを1つ以上含むテキストを入力してください。',
            ]);
    }

    public function test_bulk_import_page_reuses_quick_add_form_with_product_code_list_input(): void
    {
        $this->from('/tags')->get(route('products.create.bulk'))
            ->assertOk()
            ->assertSee('Bulk Import')
            ->assertSee('href="http://localhost/tags"', false)
            ->assertSee('name="product_code_list"', false)
            ->assertSee('fa-circle-question', false)
            ->assertSee('Product Codes or Links')
            ->assertSee('Paste product codes or links. All occurrences of RJ, BJ or VJ followed by numbers are imported, e.g. RJ123456, BJ123456 or VJ123456.')
            ->assertSee('Start Bulk Import')
            ->assertSee(route('products.create', [], false), false)
            ->assertSee(route('products.create.custom', [], false), false);
    }

    public function test_bulk_import_page_preloads_options_without_extra_rating_scale_queries(): void
    {
        Option::setRatingScale(RatingScale::Five);

        foreach ([false, true] as $visible) {
            Option::setBulkImportFieldLayout([
                ['field' => ProductField::DLSiteRating->value, 'visible' => $visible],
            ]);

            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $this->get(route('products.create.bulk'))->assertOk();
            $queries = collect(DB::getQueryLog());
            DB::disableQueryLog();

            $optionQueries = $queries->filter(
                static fn(array $entry): bool => str_contains(strtolower($entry['query']), 'options')
            );
            $ratingScaleQueries = $queries->filter(
                static fn(array $entry): bool => in_array(Option::RATING_SCALE, $entry['bindings'], true)
            );

            $this->assertCount(1, $optionQueries);
            $this->assertCount(0, $ratingScaleQueries);

            if ($visible) {
                $response->assertSee('name="dlsite_rating"', false)->assertSee('max="5"', false);
            } else {
                $response->assertDontSee('name="dlsite_rating"', false);
            }
        }
    }

    public function test_bulk_import_job_uses_snapshotted_rating_scale_after_option_changes(): void
    {
        Bus::fake();
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}'),
        ])->preventStrayProcesses();

        Option::setRatingScale(RatingScale::Five);
        Option::setBulkImportFieldLayout([
            ['field' => ProductField::DLSiteRating->value, 'visible' => true],
        ]);

        $productCode = 'RJ000000107';
        $this->post(route('products.store.bulk'), [
            'product_code_list' => $productCode,
            'metadata_language' => DlsiteLanguage::English->value,
            'dlsite_rating' => '4.75',
            'dlsite_rating_count' => '321',
        ])->assertRedirect();

        $run = BulkImportRun::query()->firstOrFail();
        $this->assertSame(RatingScale::Five->value, data_get($run->input_snapshot, 'rating_scale'));

        Option::setRatingScale(RatingScale::Ten);
        Storage::disk('local')->put(
            "Works/{$productCode}.json",
            json_encode($this->scrapedWorkPayload($productCode), JSON_THROW_ON_ERROR),
        );

        $item = $run->items()->firstOrFail();
        (new ImportBulkWorkJob($item->id))->handle(app(DLSiteProductImporter::class));

        $product = Product::query()->findOrFail($productCode);
        $this->assertSame('4.75', $product->dlsite_rating_5);
        $this->assertSame('9.50', $product->dlsite_rating_10);
        $this->assertSame(321, $product->dlsite_rating_count);
    }

    public function test_start_normalizes_deduplicates_snapshots_and_queues_product_codes_in_order(): void
    {
        Bus::fake();

        Option::setBulkImportFieldLayout([
            ['field' => ProductField::ProductFormat->value, 'visible' => true],
        ]);

        $this->get(route('products.create.bulk'))
            ->assertOk()
            ->assertSee('name="product_format"', false);

        $response = $this->post(route('products.store.bulk'), [
            'product_code_list' => implode("\n", [
                'First: rj000000101',
                'https://www.dlsite.com/books/work/=/product_id/bj000000102.html',
                'duplicate RJ000000101 and unrelated text',
                'Copied row [VJ000000103] title',
            ]),
            'metadata_language' => DlsiteLanguage::English->value,
            'progress' => 'Completed',
            'notes' => 'Shared bulk note',
            'product_format' => 'Simulation, Animation, Audiobook',
        ]);

        $run = BulkImportRun::query()->firstOrFail();

        $response->assertRedirect(route('options.index', [
            'tab' => 'bulk-imports',
            'bulk_import_run' => $run->getKey(),
        ]));

        $this->assertSame(BulkImportRunStatus::Queued, $run->status);
        $this->assertSame(3, $run->total_count);
        $this->assertSame(
            ['RJ000000101', 'BJ000000102', 'VJ000000103'],
            $run->items()->orderBy('position')->pluck('product_id')->all(),
        );
        $this->assertSame('Completed', data_get($run->input_snapshot, 'values.progress'));
        $this->assertSame('Shared bulk note', data_get($run->input_snapshot, 'values.notes'));
        $this->assertSame(
            ['SLN', 'MV2', 'custom:Audiobook'],
            data_get($run->input_snapshot, 'values.product_format'),
        );
        $this->assertTrue((bool) data_get($run->input_snapshot, 'submitted.progress'));
        $this->assertTrue((bool) data_get($run->input_snapshot, 'submitted.notes'));
        $this->assertTrue((bool) data_get($run->input_snapshot, 'submitted.product_format'));
        $this->assertSame(['ja', 'en'], data_get($run->input_snapshot, 'fetch_languages'));

        Bus::assertChained([
            ImportBulkWorkJob::class,
            ImportBulkWorkJob::class,
            ImportBulkWorkJob::class,
            FinishBulkImportRunJob::class,
        ]);
    }

    public function test_bulk_import_accepts_up_to_five_hundred_unique_product_codes(): void
    {
        Bus::fake();

        $codes = collect(range(1, 500))
            ->map(fn(int $number): string => sprintf('RJ%09d', $number))
            ->implode("\n");

        $this->post(route('products.store.bulk'), [
            'product_code_list' => $codes,
            'metadata_language' => DlsiteLanguage::English->value,
        ])->assertRedirect();

        $run = BulkImportRun::query()->firstOrFail();
        $this->assertSame(500, $run->total_count);
        $this->assertSame(500, $run->items()->count());
    }

    public function test_bulk_import_rejects_more_than_five_hundred_unique_product_codes(): void
    {
        Bus::fake();

        $codes = collect(range(1, 501))
            ->map(fn(int $number): string => sprintf('RJ%09d', $number))
            ->implode("\n");

        $this->from(route('products.create.bulk'))
            ->post(route('products.store.bulk'), [
                'product_code_list' => $codes,
                'metadata_language' => DlsiteLanguage::English->value,
            ])
            ->assertRedirect(route('products.create.bulk'))
            ->assertSessionHasErrors([
                'product_codes' => 'You can import up to 500 product codes at once.',
            ]);

        $this->assertDatabaseCount('bulk_import_runs', 0);
        Bus::assertNothingDispatched();
    }

    public function test_text_without_any_product_code_rejects_the_run_without_dispatching_jobs(): void
    {
        Bus::fake();

        $this->from(route('products.create.bulk'))
            ->post(route('products.store.bulk'), [
                'product_code_list' => "DLsite links and copied text, but no work code here.",
                'metadata_language' => DlsiteLanguage::English->value,
            ])
            ->assertRedirect(route('products.create.bulk'))
            ->assertSessionHasErrors([
                'product_code_list' => 'Could not find a product code (RJ, BJ or VJ followed by numbers) in your input.',
            ]);

        $this->assertDatabaseCount('bulk_import_runs', 0);
        Bus::assertNothingDispatched();
    }

    public function test_existing_product_is_skipped_without_fetching_dlsite(): void
    {
        app()->setLocale('ja');
        Process::fake()->preventStrayProcesses();
        $product = Product::factory()->create(['id' => 'RJ000000201']);
        [$run, $item] = $this->createRunItem($product->id);

        (new ImportBulkWorkJob($item->id))->handle(app(DLSiteProductImporter::class));

        $item->refresh();
        $run->refresh();

        $this->assertSame(BulkImportItemStatus::Skipped, $item->status);
        $this->assertSame($product->id, $item->product_id);
        $this->assertSame('bulk_import.already_in_library', $item->error);
        $this->assertSame(1, $run->processed_count);
        $this->assertSame(1, $run->skipped_count);
        $this->assertSame(0, $run->failed_count);
        Process::assertNothingRan();
    }

    public function test_expected_dlsite_failure_is_recorded_without_failing_the_run(): void
    {
        app()->setLocale('ja');
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(errorOutput: 'dlsite.work.geo_blocked', exitCode: 2),
        ])->preventStrayProcesses();
        [$run, $item] = $this->createRunItem('RJ000000301');

        (new ImportBulkWorkJob($item->id))->handle(app(DLSiteProductImporter::class));

        $item->refresh();
        $run->refresh();

        $this->assertSame(BulkImportItemStatus::Failed, $item->status);
        $this->assertSame('dlsite.work.geo_blocked', $item->error);
        $this->assertSame(BulkImportRunStatus::Running, $run->status);
        $this->assertSame(1, $run->processed_count);
        $this->assertSame(1, $run->failed_count);
        $this->assertNull($run->error);
        Process::assertRanTimes(fn(): bool => true, 5);
    }

    public function test_unexpected_scraper_failure_fails_the_queue_run_instead_of_becoming_a_work_failure(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(errorOutput: 'Python environment failure', exitCode: 1),
        ])->preventStrayProcesses();
        [$run, $item] = $this->createRunItem('RJ000000302');
        $job = new ImportBulkWorkJob($item->id);

        try {
            $job->handle(app(DLSiteProductImporter::class));
            $this->fail('Expected the scraper infrastructure failure to escape the job.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Python environment failure', $exception->getMessage());
            $job->failed($exception);
        }

        $item->refresh();
        $run->refresh();

        $this->assertSame(BulkImportItemStatus::Failed, $item->status);
        $this->assertSame(BulkImportRunStatus::Failed, $run->status);
        $this->assertSame('Python environment failure', $run->error);
        Process::assertRanTimes(fn(): bool => true, 5);
    }

    public function test_database_failure_during_genre_sync_rolls_back_product_and_fails_the_run(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}'),
        ])->preventStrayProcesses();

        $productCode = 'RJ000000303';
        $payload = $this->scrapedWorkPayload($productCode);
        $payload['japanese']['genre'] = ['ROLLBACK_TEST_GENRE'];
        Storage::disk('local')->put(
            "Works/{$productCode}.json",
            json_encode($payload, JSON_THROW_ON_ERROR),
        );
        [$run, $item] = $this->createRunItem($productCode);
        $job = new ImportBulkWorkJob($item->id);
        $event = 'eloquent.creating: ' . Genre::class;

        Event::listen($event, function (): void {
            DB::table('bulk_import_missing_table')->insert(['id' => 1]);
        });

        try {
            try {
                $job->handle(app(DLSiteProductImporter::class));
                $this->fail('Expected the forced database failure to escape the job.');
            } catch (QueryException $exception) {
                $job->failed($exception);
            }
        } finally {
            Event::forget($event);
        }

        $item->refresh();
        $run->refresh();

        $this->assertDatabaseMissing('products', ['id' => $productCode]);
        $this->assertSame(BulkImportItemStatus::Failed, $item->status);
        $this->assertSame(BulkImportRunStatus::Failed, $run->status);
        $this->assertNotSame('bulk_import.already_in_library', $item->error);
    }

    public function test_completion_database_failure_rolls_back_product_and_fails_the_run(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}'),
        ])->preventStrayProcesses();

        $productCode = 'RJ000000306';
        Storage::disk('local')->put(
            "Works/{$productCode}.json",
            json_encode($this->scrapedWorkPayload($productCode), JSON_THROW_ON_ERROR),
        );
        [$run, $item] = $this->createRunItem($productCode);
        $job = new ImportBulkWorkJob($item->id);
        $event = 'eloquent.updating: ' . BulkImportItem::class;

        Event::listen($event, function (BulkImportItem $updating): void {
            if ($updating->status === BulkImportItemStatus::Imported) {
                DB::table('bulk_import_missing_table')->insert(['id' => 1]);
            }
        });

        try {
            try {
                $job->handle(app(DLSiteProductImporter::class));
                $this->fail('Expected the completion write to fail.');
            } catch (QueryException $exception) {
                // With maxExceptions=1, the queue fails the job rather than retrying it.
                $job->failed($exception);
            }
        } finally {
            Event::forget($event);
        }

        $this->assertDatabaseMissing('products', ['id' => $productCode]);
        $this->assertSame(BulkImportItemStatus::Failed, $item->fresh()->status);
        $this->assertSame(BulkImportRunStatus::Failed, $run->fresh()->status);
        $this->assertSame(1, $run->fresh()->processed_count);
        $this->assertSame(1, $run->fresh()->failed_count);
        $this->assertSame(0, $run->fresh()->imported_count);
    }

    public function test_worker_interruption_before_commit_rolls_back_product_and_can_be_retried(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}'),
        ])->preventStrayProcesses();

        $productCode = 'RJ000000307';
        Storage::disk('local')->put(
            "Works/{$productCode}.json",
            json_encode($this->scrapedWorkPayload($productCode), JSON_THROW_ON_ERROR),
        );
        [$run, $item] = $this->createRunItem($productCode);
        $job = new ImportBulkWorkJob($item->id);
        $event = 'eloquent.updated: ' . BulkImportItem::class;

        Event::listen($event, function (BulkImportItem $updated): void {
            if ($updated->status === BulkImportItemStatus::Imported) {
                throw new RuntimeException('Simulated worker interruption before commit.');
            }
        });

        try {
            try {
                $job->handle(app(DLSiteProductImporter::class));
                $this->fail('Expected the simulated interruption.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Simulated worker interruption before commit.', $exception->getMessage());
                // A worker disappearing does not invoke the ordinary queue failure callback.
            }
        } finally {
            Event::forget($event);
        }

        $this->assertDatabaseMissing('products', ['id' => $productCode]);
        $this->assertSame(BulkImportItemStatus::Importing, $item->fresh()->status);
        $this->assertSame(BulkImportRunStatus::Running, $run->fresh()->status);
        $this->assertSame(0, $run->fresh()->processed_count);

        $job->handle(app(DLSiteProductImporter::class));

        $this->assertDatabaseHas('products', ['id' => $productCode]);
        $this->assertSame(BulkImportItemStatus::Imported, $item->fresh()->status);
        $this->assertSame(1, $run->fresh()->processed_count);
        $this->assertSame(1, $run->fresh()->imported_count);
        $this->assertSame(0, $run->fresh()->skipped_count);
    }

    public static function invalidSuccessfulCompletionStates(): array
    {
        return [
            'item already terminal' => ['item'],
            'run no longer active' => ['run'],
        ];
    }

    #[DataProvider('invalidSuccessfulCompletionStates')]
    public function test_successful_import_rolls_back_if_item_or_run_is_no_longer_active(string $changed): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}'),
        ])->preventStrayProcesses();

        $productCode = $changed === 'item' ? 'RJ000000308' : 'RJ000000309';
        Storage::disk('local')->put(
            "Works/{$productCode}.json",
            json_encode($this->scrapedWorkPayload($productCode), JSON_THROW_ON_ERROR),
        );
        [$run, $item] = $this->createRunItem($productCode);
        $job = new ImportBulkWorkJob($item->id);
        $event = 'eloquent.created: ' . Product::class;

        Event::listen($event, function () use ($changed, $run, $item): void {
            // Simulate another path changing the state after the initial eligibility check.
            if ($changed === 'item') {
                DB::table('bulk_import_items')->where('id', $item->id)
                    ->update(['status' => BulkImportItemStatus::Failed->value]);
            } else {
                DB::table('bulk_import_runs')->where('id', $run->id)
                    ->update(['status' => BulkImportRunStatus::Failed->value]);
            }
        });

        try {
            try {
                $job->handle(app(DLSiteProductImporter::class));
                $this->fail('Expected stale successful completion to fail.');
            } catch (RuntimeException $exception) {
                $expectedError = $changed === 'item'
                    ? 'bulk_import.item_not_importing'
                    : 'bulk_import.item_or_run_inactive';

                $this->assertSame($expectedError, $exception->getMessage());
            }
        } finally {
            Event::forget($event);
        }

        $this->assertDatabaseMissing('products', ['id' => $productCode]);
        $this->assertSame(BulkImportItemStatus::Importing, $item->fresh()->status);
        $this->assertSame(BulkImportRunStatus::Running, $run->fresh()->status);
        $this->assertSame(0, $run->fresh()->processed_count);
    }

    public function test_timeout_failure_marks_the_item_and_run_failed(): void
    {
        [$run, $item] = $this->createRunItem('RJ000000305');
        $run->forceFill([
            'status' => BulkImportRunStatus::Running,
            'started_at' => now(),
        ])->save();
        $item->forceFill([
            'status' => BulkImportItemStatus::Importing,
            'started_at' => now(),
        ])->save();

        (new ImportBulkWorkJob($item->id))->failed(new TimeoutExceededException('Bulk import timed out.'));

        $item->refresh();
        $run->refresh();

        $this->assertSame(BulkImportItemStatus::Failed, $item->status);
        $this->assertSame('Bulk import timed out.', $item->error);
        $this->assertNotNull($item->completed_at);
        $this->assertSame(BulkImportRunStatus::Failed, $run->status);
        $this->assertSame('Bulk import timed out.', $run->error);
        $this->assertNotNull($run->failed_at);
        $this->assertSame(1, $run->processed_count);
        $this->assertSame(1, $run->failed_count);
    }

    public function test_finalizer_failure_marks_an_active_run_failed(): void
    {
        [$run] = $this->createRunItem('RJ000000304');
        $run->forceFill([
            'status' => BulkImportRunStatus::Running,
        ])->save();

        (new FinishBulkImportRunJob($run->id))->failed(new RuntimeException('Finalizer failed.'));

        $run->refresh();

        $this->assertSame(BulkImportRunStatus::Failed, $run->status);
        $this->assertSame('Finalizer failed.', $run->error);
        $this->assertNotNull($run->failed_at);
    }

    public function test_successful_job_applies_shared_fields_and_finish_marks_run_completed(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}'),
        ])->preventStrayProcesses();

        $productCode = 'RJ000000401';
        Storage::disk('local')->put(
            "Works/{$productCode}.json",
            json_encode($this->scrapedWorkPayload($productCode), JSON_THROW_ON_ERROR),
        );

        $input = new DLSiteProductImportInput(
            values: [
                'progress' => 'Completed',
                'notes' => 'Shared bulk note',
            ],
            visibleFields: [
                ProductField::ProductCode->value,
                ProductField::Progress->value,
                ProductField::Notes->value,
            ],
            submitted: [
                'progress' => true,
                'notes' => true,
            ],
            autoSeriesFromTitleName: true,
        );
        [$run, $item] = $this->createRunItem($productCode, $input);

        (new ImportBulkWorkJob($item->id))->handle(app(DLSiteProductImporter::class));
        (new FinishBulkImportRunJob($run->id))->handle();

        $product = Product::query()->findOrFail($productCode);
        $item->refresh();
        $run->refresh();

        $this->assertSame('Completed', $product->progress);
        $this->assertSame('Shared bulk note', $product->notes);
        $this->assertSame('SCRAPED_JP_TITLE_TOKEN', $product->work_name);
        $this->assertSame(['MOV', 'SND', 'MS2'], $product->product_format);
        $this->assertSame(BulkImportItemStatus::Imported, $item->status);
        $this->assertSame(BulkImportRunStatus::Completed, $run->status);
        $this->assertSame(1, $run->processed_count);
        $this->assertSame(1, $run->imported_count);
        $this->assertNotNull($run->completed_at);
    }

    public function test_bulk_import_job_persists_fetched_announcement_date_and_site_id(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}'),
        ])->preventStrayProcesses();

        $productCode = 'RJ000000406';
        $payload = $this->scrapedWorkPayload($productCode);
        $payload['japanese']['announce_date'] = '2026-09-24 00:00:00';
        $payload['japanese']['site_id'] = 'home';
        $payload['japanese']['publisher'] = 'Bulk Publisher';
        $payload['japanese']['brand'] = 'Bulk Brand';
        $payload['japanese']['rate_count_detail'] = [
            '5' => 966,
            '4' => 34,
        ];
        Storage::disk('local')->put("Works/{$productCode}.json", json_encode($payload, JSON_THROW_ON_ERROR));
        [$run, $item] = $this->createRunItem($productCode);

        (new ImportBulkWorkJob($item->id))->handle(app(DLSiteProductImporter::class));
        (new FinishBulkImportRunJob($run->id))->handle();

        $this->assertSame(BulkImportItemStatus::Imported, $item->fresh()->status);
        $this->assertSame(BulkImportRunStatus::Completed, $run->fresh()->status);
        $this->assertSame(
            '2026-09-24 00:00:00',
            Product::query()->findOrFail($productCode)->announce_date?->format('Y-m-d H:i:s'),
        );
        $this->assertSame('home', Product::query()->findOrFail($productCode)->site_id);
        $product = Product::query()->findOrFail($productCode);
        $this->assertSame('Bulk Publisher', $product->publisher);
        $this->assertSame('Bulk Brand', $product->brand);
        $this->assertSame('4.97', $product->dlsite_rating_5);
        $this->assertSame('9.93', $product->dlsite_rating_10);
        $this->assertSame(1000, $product->dlsite_rating_count);
    }

    public function test_successful_job_uses_scraped_product_format_when_the_field_is_hidden(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}'),
        ])->preventStrayProcesses();

        $productCode = 'RJ000000403';
        Storage::disk('local')->put(
            "Works/{$productCode}.json",
            json_encode($this->scrapedWorkPayload($productCode), JSON_THROW_ON_ERROR),
        );

        $input = new DLSiteProductImportInput(
            values: ['product_format' => ['RPG', 'MS2']],
            visibleFields: [ProductField::ProductCode->value],
            submitted: ['product_format' => true],
            autoSeriesFromTitleName: true,
        );
        [$run, $item] = $this->createRunItem($productCode, $input);

        (new ImportBulkWorkJob($item->id))->handle(app(DLSiteProductImporter::class));
        (new FinishBulkImportRunJob($run->id))->handle();

        $this->assertSame(['MOV', 'SND', 'MS2'], Product::query()->findOrFail($productCode)->product_format);
    }

    public function test_successful_job_uses_scraped_product_format_when_visible_bulk_value_is_blank(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}'),
        ])->preventStrayProcesses();

        $productCode = 'RJ000000404';
        Storage::disk('local')->put(
            "Works/{$productCode}.json",
            json_encode($this->scrapedWorkPayload($productCode), JSON_THROW_ON_ERROR),
        );

        $input = new DLSiteProductImportInput(
            values: ['product_format' => []],
            visibleFields: [ProductField::ProductCode->value, ProductField::ProductFormat->value],
            submitted: ['product_format' => true],
            autoSeriesFromTitleName: true,
        );
        [$run, $item] = $this->createRunItem($productCode, $input);

        (new ImportBulkWorkJob($item->id))->handle(app(DLSiteProductImporter::class));
        (new FinishBulkImportRunJob($run->id))->handle();

        $this->assertSame(['MOV', 'SND', 'MS2'], Product::query()->findOrFail($productCode)->product_format);
    }

    public function test_successful_job_uses_visible_bulk_product_format_override(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}'),
        ])->preventStrayProcesses();

        $productCode = 'RJ000000405';
        Storage::disk('local')->put(
            "Works/{$productCode}.json",
            json_encode($this->scrapedWorkPayload($productCode), JSON_THROW_ON_ERROR),
        );

        $input = new DLSiteProductImportInput(
            values: ['product_format' => ['RPG', 'MV2', 'custom:Audiobook']],
            visibleFields: [ProductField::ProductCode->value, ProductField::ProductFormat->value],
            submitted: ['product_format' => true],
            autoSeriesFromTitleName: true,
        );
        [$run, $item] = $this->createRunItem($productCode, $input);

        (new ImportBulkWorkJob($item->id))->handle(app(DLSiteProductImporter::class));
        (new FinishBulkImportRunJob($run->id))->handle();

        $this->assertSame(
            ['RPG', 'MV2', 'custom:Audiobook'],
            Product::query()->findOrFail($productCode)->product_format,
        );
    }

    public function test_image_warning_is_stored_canonically_and_localized_when_displayed(): void
    {
        app()->setLocale('ja');
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000402","json_path":"work.json"}'),
        ])->preventStrayProcesses();
        $png = $this->validPngBytes();
        Http::fake([
            'https://img.dlsite.jp/cover.jpg' => Http::response('', 500),
            'https://img.dlsite.jp/sample-one.jpg' => Http::response('', 500),
            'https://img.dlsite.jp/sample-two.jpg' => Http::response($png, 200),
        ])->preventStrayRequests();
        $productCode = 'RJ000000402';
        $payload = $this->scrapedWorkPayload($productCode);
        $payload['japanese']['work_image'] = 'https://img.dlsite.jp/cover.jpg';
        $payload['japanese']['sample_images'] = [
            'https://img.dlsite.jp/sample-one.jpg',
            'https://img.dlsite.jp/sample-two.jpg',
        ];
        Storage::disk('local')->put(
            "Works/{$productCode}.json",
            json_encode($payload, JSON_THROW_ON_ERROR),
        );
        [, $item] = $this->createRunItem($productCode);

        (new ImportBulkWorkJob($item->id))->handle(app(DLSiteProductImporter::class));

        $item->refresh();
        $this->assertSame(BulkImportItemStatus::Imported, $item->status);
        $this->assertSame(
            'DLsite data was fetched, but these images could not be downloaded: cover.jpg, sample_1.jpg',
            $item->warning,
        );
        $this->assertSame(
            'DLsite情報は取得できましたが、次の画像をダウンロードできませんでした: cover.jpg, sample_1.jpg',
            $item->displayWarning(),
        );
        $product = Product::findOrFail($productCode);
        $this->assertNull($product->work_image);
        $this->assertSame(["storage/Works/{$productCode}/sample_2.jpg"], $product->sample_images);
    }

    private function validPngBytes(): string
    {
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** @return array{0: BulkImportRun, 1: \App\Models\BulkImportItem} */
    private function createRunItem(
        string $productCode,
        ?DLSiteProductImportInput $input = null,
    ): array {
        $input ??= new DLSiteProductImportInput(
            values: [],
            visibleFields: [ProductField::ProductCode->value],
            submitted: [],
            autoSeriesFromTitleName: true,
        );

        $run = BulkImportRun::create([
            'status' => BulkImportRunStatus::Queued,
            'input_snapshot' => $input->toSnapshot(),
            'total_count' => 1,
        ]);
        $item = $run->items()->create([
            'position' => 1,
            'product_id' => $productCode,
            'status' => BulkImportItemStatus::Pending,
        ]);

        return [$run, $item];
    }

    private function scrapedWorkPayload(string $workId): array
    {
        return [
            'japanese' => [
                'product_id' => $workId,
                'maker_id' => 'RG12345',
                'work_name' => 'SCRAPED_JP_TITLE_TOKEN',
                'age_category' => ['_name_' => 'R18'],
                'product_format' => ['MOV', 'MV2', 'SND', 'MS2'],
                'circle' => 'SCRAPED_CIRCLE_TOKEN',
                'sample_images' => [],
                'genre' => [],
                'scenario' => [],
                'voice_actor' => [],
                'illustration' => [],
                'author' => [],
                'description' => 'SCRAPED_JP_DESCRIPTION_TOKEN',
            ],
            'english' => [
                'work_name' => 'SCRAPED_EN_TITLE_TOKEN',
                'genre' => [],
                'description' => 'SCRAPED_EN_DESCRIPTION_TOKEN',
            ],
        ];
    }
}
