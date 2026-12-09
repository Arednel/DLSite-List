<?php

namespace Tests\Feature;

use App\Enums\DlsiteLanguage;
use App\Enums\LibraryTransferAction;
use App\Enums\LibraryTransferOperation;
use App\Enums\LibraryTransferRunStatus;
use App\Enums\UiLanguage;
use App\Jobs\LibraryTransferJob;
use App\Livewire\OptionsTransferRun;
use App\Livewire\OptionsTransfers;
use App\Models\Contributor;
use App\Models\Genre;
use App\Models\LibraryTransferRun;
use App\Models\Option;
use App\Models\Product;
use App\Support\ProductContributorSync;
use App\Support\ProductGenreSync;
use App\Support\Transfers\LibraryData;
use App\Support\Transfers\SourceChanged;
use App\Support\Transfers\TransferArchive;
use App\Support\Transfers\WorkArchiveData;
use App\Support\UserStylesheet;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithLibraryTransfers;
use Tests\TestCase;
use ZipArchive;

class LibraryTransferExportTest extends TestCase
{
    use InteractsWithLibraryTransfers;

    public static function planningPhases(): array
    {
        return array_map(fn($phase) => [$phase], ['works', 'tag-library', 'options', 'user_css', 'pack-data', 'pack-images', 'normalize-fragments', 'finalize']);
    }

    public static function emptyExportMessages(): array
    {
        return [
            'English selection' => ['en', 'selected', 'Select at least one work.'],
            'Japanese selection' => ['ja', 'selected', '作品を1件以上選択してください。'],
            'English library' => ['en', 'all', 'There are no works to export.'],
            'Japanese library' => ['ja', 'all', 'エクスポートできる作品がありません。'],
        ];
    }

    #[DataProvider('emptyExportMessages')]
    public function test_empty_export_errors_use_the_ui_language(string $locale, string $mode, string $message): void
    {
        Option::setUiLanguage($locale);
        app()->setLocale($locale);
        if ($mode === 'selected') {
            Product::factory()->create(['id' => 'RJ123456']);
        }

        Livewire::test(OptionsTransfers::class)
            ->set('scopes', ['works'])
            ->set('mode', $mode)
            ->call('export')
            ->assertHasErrors('transfer')
            ->assertSee($message);

        $this->assertDatabaseCount('library_transfer_runs', 0);
        Bus::assertNothingDispatched();
    }

    public function test_progress_stages_are_stored_in_canonical_english_regardless_of_locale(): void
    {
        Product::factory()->create(['id' => 'RJ123456']);
        app()->setLocale('ja');

        $run = $this->service()->export(['works'], 'selected', ['RJ123456']);
        $this->archive()->plan($run->fresh());

        $this->assertSame('Preparing RJ123456 for export', $run->fresh()->stage);
    }

    #[DataProvider('planningPhases')]
    public function test_planning_phase_and_successor_roll_back_together_and_retry(string $phase): void
    {
        Product::factory()->create(['id' => 'RJ123456', 'work_image' => 'storage/Works/RJ123456/cover.jpg']);
        Product::factory()->create(['id' => 'RJ123457']);
        Genre::resolveByTitle('Exported tag');
        $this->saveImage('Works/RJ123456/cover.jpg');
        config(['transfers.database_batch_records' => 1]);
        $run = $this->service()->export(['works', 'images', 'tag-library', 'options', 'user_css'], 'all', []);
        $this->archive()->plan($run->fresh());
        while ($run->fresh()->settings['planning']['phase'] !== $phase) {
            $this->assertSame(LibraryTransferRunStatus::Planning, $run->fresh()->status);
            $this->archive()->plan($run->fresh());
        }
        $snapshot = fn() => [
            $run->fresh()->getAttributes(),
            $run->entries()->orderBy('id')->get()->map->getAttributes()->all(),
            $run->parts()->orderBy('id')->get()->map->getAttributes()->all(),
            DB::table('jobs')->count(),
        ];
        $before = $snapshot();
        Bus::swap(Bus::getFacadeRoot()->dispatcher);
        $fail = true;
        DB::listen(function ($query) use (&$fail): void {
            if ($fail && str_starts_with(strtolower($query->sql), 'insert into `jobs`')) {
                $fail = false;
                throw new RuntimeException('Interrupted after successor insertion');
            }
        });
        try {
            $this->archive()->plan($run->fresh());
            $this->fail('The planning batch must be interrupted.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Interrupted after successor insertion', $exception->getMessage());
        } finally {
            $fail = false;
        }
        $this->assertSame($before, $snapshot());
        $this->planExport($run);
        $this->assertSame(2, $run->entries()->where('section', 'works')->count());
        $this->assertSame($run->entries()->count(), $run->entries()->distinct()->count('path'));
        foreach ($run->parts()->get() as $part) {
            $this->archive()->build($part);
        }
        $this->assertSame(LibraryTransferRunStatus::Ready, $run->fresh()->status);
    }

    public function test_stale_planning_calls_cannot_mutate_cancelled_or_superseded_runs(): void
    {
        foreach (['cancelled', 'superseded'] as $case) {
            $run = $this->service()->export(['options'], 'all', []);
            $stale = $run->fresh();
            $run->update($case === 'cancelled'
                ? ['status' => LibraryTransferRunStatus::Cancelled]
                : ['generation' => $run->generation + 1]);
            $before = $run->fresh()->getAttributes();
            $this->archive()->plan($stale);
            $this->assertSame($before, $run->fresh()->getAttributes());
            $this->assertSame(0, $run->entries()->count());
            $this->assertSame(0, $run->parts()->count());
        }
    }

    public function test_work_planning_batch_loads_snapshot_relations_once_and_preserves_contents(): void
    {
        config(['transfers.database_batch_records' => 3]);
        $products = Product::factory()->count(3)->create();
        $first = $products->first();
        // Create identities in the opposite order to their attachments so that
        // primary-key ordering cannot accidentally satisfy the archive contract.
        $customA = Genre::resolveByTitle('Custom A');
        $customZ = Genre::resolveByTitle('Custom Z');
        $shared = Genre::resolveByTitle('Shared fetched tag');
        $japanese = Genre::resolveByTitle('Japanese only');
        $english = Genre::resolveByTitle('English only');
        app(ProductGenreSync::class)->sync($first, [
            DlsiteLanguage::Japanese->value => [$shared->id, $japanese->id],
            DlsiteLanguage::English->value => [$shared->id, $english->id],
        ], [$customZ->id, $customA->id]);
        $first->customGenres()->detach();
        $first->customGenres()->attach([
            $customZ->id => ['source' => Genre::PIVOT_SOURCE_CUSTOM],
            $customA->id => ['source' => Genre::PIVOT_SOURCE_CUSTOM],
        ]);
        app(ProductGenreSync::class)->sync($products[1], [
            DlsiteLanguage::English->value => [$shared->id],
        ], []);
        $unsupported = Genre::resolveByTitle('Unsupported locale only');
        $unclassified = Genre::resolveByTitle('Fetched without membership');
        $first->genres()->attach([
            $unsupported->id => ['source' => Genre::PIVOT_SOURCE_FETCHED],
            $unclassified->id => ['source' => Genre::PIVOT_SOURCE_FETCHED],
        ]);
        $attachmentIds = DB::table('genre_product')->where('product_id', $first->id)->pluck('id', 'genre_id');
        DB::table('genre_product_languages')->insert([
            ['genre_product_id' => $attachmentIds[$unsupported->id], 'language' => 'x-test'],
            ['genre_product_id' => $attachmentIds[$customZ->id], 'language' => 'ja'],
            ['genre_product_id' => $attachmentIds[$customZ->id], 'language' => 'en'],
        ]);

        $data = app(LibraryData::class);
        $this->assertSame([], $data->tagBucketsForProducts([]));
        $tagBuckets = $data->tagBucketsForProducts($products->modelKeys());
        $emptyBuckets = array_fill_keys(['custom', ...DlsiteLanguage::values()], []);
        $this->assertSame([
            ...$emptyBuckets,
            'custom' => ['Custom Z', 'Custom A'],
            'ja' => ['Shared fetched tag', 'Japanese only'],
            'en' => ['Shared fetched tag', 'English only'],
        ], $tagBuckets[$first->id]);
        $this->assertSame([...$emptyBuckets, 'en' => ['Shared fetched tag']], $tagBuckets[$products[1]->id]);
        $this->assertSame($emptyBuckets, $tagBuckets[$products[2]->id]);
        $this->assertSame(
            [$products[1]->id => $tagBuckets[$products[1]->id]],
            $data->tagBucketsForProducts([$products[1]->id]),
        );
        foreach ($products as $product) {
            $this->assertSame($data->category($product, 'tags'), $tagBuckets[$product->id]);
        }
        Contributor::resolveByName('Voice A');
        Contributor::resolveByName('Voice Z');
        app(ProductContributorSync::class)->sync($first, [
            'voice_actor' => ['Voice Z', 'Voice A'],
            'scenario' => ['Voice A'],
        ]);
        $run = $this->service()->export(['works'], 'all', []);
        $queries = [];

        DB::listen(function ($query) use (&$queries): void {
            $sql = strtolower($query->sql);
            if (
                str_contains($sql, 'from `products`')
                || str_contains($sql, 'from "products"')
                || str_contains($sql, 'from `product_localizations`')
                || str_contains($sql, 'from "product_localizations"')
                || str_contains($sql, 'from `contributors`')
                || str_contains($sql, 'from `genres`')
                || str_contains($sql, 'from `genre_product`')
                || str_contains($sql, 'from "genre_product"')
            ) {
                $queries[] = $sql;
            }
        });

        $this->archive()->plan($run->fresh());

        $productQueries = array_filter(
            $queries,
            fn(string $sql): bool => str_contains($sql, 'from `products`') || str_contains($sql, 'from "products"'),
        );
        $localizationQueries = array_filter(
            $queries,
            fn(string $sql): bool => str_contains($sql, 'from `product_localizations`') || str_contains($sql, 'from "product_localizations"'),
        );

        $this->assertCount(1, $productQueries);
        $this->assertCount(1, $localizationQueries);
        $this->assertCount(4, $queries, implode("\n", $queries));
        $this->assertCount(1, array_filter($queries, fn(string $sql): bool => str_contains($sql, 'genre_product_languages')));

        $entries = $run->entries()->where('section', 'works')->get()->keyBy('logical_key');
        $this->assertEqualsCanonicalizing($products->modelKeys(), $entries->keys()->all());
        foreach ($products as $product) {
            $entry = $entries[$product->id];
            $work = json_decode(Storage::disk('local')->get($entry->source_path), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($product->work_name, $work['locales']['ja']['work_name']);
            $this->assertSame('WORK_EN_' . $product->id, $work['locales']['en']['work_name']);
            $this->assertSame($tagBuckets[$product->id]['ja'], $work['locales']['ja']['genre']);
            $this->assertSame($tagBuckets[$product->id]['en'], $work['locales']['en']['genre']);
            $this->assertSame($tagBuckets[$product->id]['custom'], $work['dlsite_list']['custom_tags']);
            if ($product->is($first)) {
                $this->assertSame(['Voice Z', 'Voice A'], $work['locales']['ja']['voice_actor']);
            }
        }
    }

    public function test_prepared_export_snapshot_requires_localizations_and_contributors_to_be_loaded(): void
    {
        $product = Product::factory()->create();
        $archive = app(WorkArchiveData::class);
        $requiredRelations = [
            'localizations' => 'Preordered localization export relation is not loaded.',
            'contributors' => 'Preordered contributor export relation is not loaded.',
        ];

        foreach ($requiredRelations as $missingRelation => $expectedMessage) {
            $candidate = $product->fresh();
            $candidate->load(array_values(array_diff(array_keys($requiredRelations), [$missingRelation])));

            try {
                $archive->exportSnapshotFromLoadedData($candidate, ['custom' => []]);
                $this->fail("Preordered export should require the {$missingRelation} relation.");
            } catch (\LogicException $exception) {
                $this->assertSame($expectedMessage, $exception->getMessage());
            }
        }
    }

    public function test_transfer_internals_and_work_exports_use_canonical_tag_locale_keys(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456']);
        $japanese = Genre::resolveByTitle('Japanese fetched');
        $english = Genre::resolveByTitle('English fetched');
        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::Japanese->value => [$japanese->id],
            DlsiteLanguage::English->value => [$english->id],
        ], []);

        $tags = app(LibraryData::class)->category($product, 'tags');
        $this->assertSame(['Japanese fetched'], $tags['ja']);
        $this->assertSame(['English fetched'], $tags['en']);
        $this->assertArrayNotHasKey('jp', $tags);

        $work = $this->exportedWorkDocument($this->exported(), $product->id);
        $this->assertSame(['Japanese fetched'], $work['locales']['ja']['genre']);
        $this->assertSame(['English fetched'], $work['locales']['en']['genre']);
        $this->assertSame(DlsiteLanguage::values(), array_keys($work['locales']));
        $this->assertArrayNotHasKey('japanese', $work);
        $this->assertArrayNotHasKey('english', $work);
    }

    public function test_transfer_reads_current_metadata_after_relations_were_loaded(): void
    {
        $product = Product::factory()->withEnglishTitle('Original English')->create();
        $sync = app(ProductContributorSync::class);
        $sync->syncRole($product, 'voice_actor', ['Original voice']);
        $product->load('localizations', 'contributors', 'customGenres');
        $sync->syncRole($product, 'voice_actor', ['Updated voice']);
        $tag = Genre::resolveByTitle('New custom tag');
        $product->customGenres()->attach($tag->id, ['source' => Genre::PIVOT_SOURCE_CUSTOM]);
        $product->syncLocalization(DlsiteLanguage::English->value, ['title' => 'Updated English']);
        $data = app(LibraryData::class);
        $work = $this->exportedWorkDocument($this->exported(), $product->id);

        $this->assertSame('Updated English', $work['locales']['en']['work_name']);
        $this->assertSame(['Updated voice'], $data->category($product, 'contributors')['voice_actor']);
        $this->assertSame(['New custom tag'], $data->category($product, 'tags')['custom']);
        $this->assertSame(['Updated voice'], $data->category($product, 'contributors', lock: true)['voice_actor']);
        $this->assertSame(['New custom tag'], $data->category($product, 'tags', lock: true)['custom']);
    }

    public function test_export_planning_persists_bounded_inventory_before_packing_parts(): void
    {
        config(['transfers.database_batch_records' => 1]);
        Product::factory()->count(2)->create();
        $run = $this->service()->export(['works'], 'all', []);

        $this->archive()->plan($run->fresh());
        $this->assertSame(LibraryTransferRunStatus::Planning, $run->fresh()->status);
        $this->assertSame('works', $run->fresh()->settings['planning']['phase']);
        $this->assertSame(1, $run->entries()->count());
        $this->assertSame(0, $run->parts()->count());

        $this->planExport($run);
        $this->assertNull($run->fresh()->settings['planning']);
        $this->assertSame(2, $run->entries()->where('section', 'works')->count());
        $this->assertGreaterThan(0, $run->parts()->count());
    }

    public function test_simple_work_search_preserves_hidden_selections_and_snapshots_exact_product_codes(): void
    {
        $alpha = Product::factory()->withEnglishTitle('Alpha English')->create(['id' => 'RJ111111', 'work_name' => 'Alpha']);
        $alpha->localizations()->updateOrCreate(
            ['locale' => 'zh_TW'],
            ['title' => 'Traditional Chinese transfer token'],
        );
        Product::factory()->create(['id' => 'RJ222222', 'work_name' => 'Beta']);
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::English);

        Livewire::test(OptionsTransfers::class)
            ->set('mode', 'selected')
            ->set('search', 'Traditional Chinese transfer')
            ->assertDontSee('RJ111111')
            ->assertDontSee('RJ222222')
            ->set('search', 'Alpha')
            ->assertSee('RJ111111')
            ->assertDontSee('RJ222222')
            ->set('search', 'Alpha English')
            ->assertSee('RJ111111')
            ->assertDontSee('RJ222222')
            ->set('selectedIds', ['RJ111111'])
            ->set('search', 'Beta')
            ->assertSet('selectedIds', ['RJ111111'])
            ->assertDontSee('RJ111111')
            ->assertSee('RJ222222')
            ->call('export')->assertHasNoErrors();
        $this->assertSame(['RJ111111'], LibraryTransferRun::first()->settings['product_ids']);
    }

    public function test_export_work_inventory_progress_mentions_images_only_when_selected(): void
    {
        Product::factory()->count(2)->create();
        config(['transfers.analysis_batch_records' => 1]);

        $withoutImages = $this->service()->export(['works'], 'all', []);
        $response = $this->get(route('options.transfers.show', $withoutImages))->assertOk();
        $this->assertMatchesRegularExpression(
            '/<div class="progress-summary">\s*<span role="status">0 of 2 works exported<\/span>/',
            $response->getContent(),
        );
        $this->archive()->plan($withoutImages->fresh());
        $this->assertStringStartsWith('Preparing ', $withoutImages->fresh()->stage);
        $this->assertStringEndsWith(' for export', $withoutImages->fresh()->stage);
        $this->assertStringNotContainsString('images', $withoutImages->fresh()->stage);

        $withImages = $this->service()->export(['works', 'images'], 'all', []);
        $this->archive()->plan($withImages->fresh());
        $this->assertStringContainsString('and its images for export', $withImages->fresh()->stage);
    }

    public function test_export_confirmation_uses_locale_pluralization(): void
    {
        Option::setUiLanguage(UiLanguage::Belarusian);
        App::setLocale(UiLanguage::Belarusian->value);

        $run = LibraryTransferRun::create([
            'direction' => 'export',
            'status' => 'awaiting_confirmation',
            'settings' => ['parts' => ['data' => 5, 'images' => 0]],
            'total' => 5,
        ]);

        Livewire::test(OptionsTransferRun::class, ['run' => $run])
            ->call('ask', LibraryTransferAction::ContinueExport->value)
            ->assertSee('Стварыць 5 асобных ZIP-файлаў?')
            ->assertDontSee('Стварыць 5 асобны ZIP-файл?|Стварыць 5 асобныя ZIP-файлы?|Стварыць 5 асобных ZIP-файлаў?');
    }

    public function test_data_only_export_confirmation_omits_image_counts(): void
    {
        $run = LibraryTransferRun::create([
            'direction' => 'export',
            'status' => 'awaiting_confirmation',
            'settings' => ['parts' => ['data' => 11, 'images' => 0]],
            'total' => 11,
        ]);
        foreach (range(1, 11) as $number) {
            $run->parts()->create([
                'kind' => 'data',
                'number' => $number,
                'status' => 'pending',
                'path' => $run->directory() . '/' . $number . '.zip',
                'filename' => $number . '.zip',
                'manifest' => [],
            ]);
        }

        $this->get(route('options.transfers.show', $run))
            ->assertOk()
            ->assertSee('This export needs 11 data files')
            ->assertDontSee('11 data, 0 images')
            ->assertDontSee('Images: 0 / 0');
    }

    public function test_export_warnings_identify_the_incomplete_image_position(): void
    {
        Product::factory()->create([
            'id' => 'RJ123456',
            'work_image' => 'storage/Works/RJ123456/missing-cover.png',
            'sample_images' => [
                'storage/Works/RJ123456/sample_1.png',
                'storage/Works/RJ123456/missing-sample.png',
            ],
        ]);
        $this->saveImage('Works/RJ123456/sample_1.png');

        $export = $this->exported(['works', 'images']);

        $this->assertSame([
            'RJ123456: cover image is incomplete.',
            'RJ123456: sample image 2 is incomplete.',
        ], $export->warnings);
    }

    public function test_fragment_boundaries_part_numbering_and_more_than_ten_confirmation(): void
    {
        $archive = $this->archive();
        $file = ['path' => 'works.json', 'bytes' => 100];
        $limit = $archive->bound([$file]);
        $this->assertGreaterThan(100, $limit);
        $this->assertSame('dlsite-list_20260909_154327Z.data.part001-of-100.zip', TransferArchive::filename('2026-09-09T15:43:27Z', 'data', 1, 100));
        config(['transfers.fragment_bytes' => 600]);
        Product::factory()->count(11)->create();
        $run = $this->service()->export(['works'], 'all', []);
        $this->limitExportToOneWorkPerPart($run);
        do {
            $archive->plan($run->fresh());
        } while ($run->fresh()->status === LibraryTransferRunStatus::Planning);
        $this->assertSame(LibraryTransferRunStatus::AwaitingConfirmation, $run->fresh()->status);
        $this->assertGreaterThan(10, $run->fresh()->total);
    }

    public function test_changed_export_source_invalidates_plan_before_publishing(): void
    {
        Product::factory()->create(['id' => 'RJ123456', 'work_image' => 'storage/Works/RJ123456/cover.png']);
        $this->saveImage('Works/RJ123456/cover.png');
        $run = $this->service()->export(['works', 'images'], 'all', []);
        $this->planExport($run);
        $this->saveImage('Works/RJ123456/cover.png', 30);
        $part = $run->parts()->where('kind', 'images')->first();
        $run->refresh();
        $job = new LibraryTransferJob($run->id, LibraryTransferOperation::Build, $part->id, $run->generation, token: $run->job_token);
        $this->executeJob($job);
        $this->assertSame(LibraryTransferRunStatus::Queued, $run->fresh()->status);
        $this->assertSame(1, $run->fresh()->settings['replans']);
        $this->assertFalse(Storage::disk('local')->exists((string) $part->path));
    }

    public function test_ready_export_can_start_every_part_download_from_one_button(): void
    {
        Product::factory()->create(['id' => 'RJ123456', 'work_image' => 'storage/Works/RJ123456/cover.png']);
        $this->saveImage('Works/RJ123456/cover.png');
        $export = $this->exported(['works', 'images']);

        $response = $this->get(route('options.transfers.show', $export))->assertOk()
            ->assertSee('Download all')
            ->assertSee('data-transfer-downloads', false)
            ->assertSee('data-started="Choose a folder for the archive files."', false)
            ->assertSee('data-cancelled="Download cancelled."', false)
            ->assertSee('data-failed="Unable to save every archive file."', false)
            ->assertSee('data-download-all', false)
            ->assertSee('class="transfer-parts__heading"', false);

        $this->assertSame(
            $export->parts()->count(),
            substr_count($response->getContent(), 'data-download-part'),
        );

        Option::setUiLanguage('ja');
        $this->get(route('options.transfers.show', $export))->assertOk()
            ->assertSee('data-cancelled="ダウンロードをキャンセルしました。"', false)
            ->assertSee('data-failed="すべてのアーカイブファイルを保存できませんでした。"', false);

        $export->update(['status' => 'building']);
        $this->get(route('options.transfers.show', $export->fresh()))
            ->assertOk()
            ->assertDontSee('data-download-all', false);
    }

    public function test_export_progress_reports_completed_works_instead_of_the_current_archive_part(): void
    {
        $run = LibraryTransferRun::create([
            'direction' => 'export',
            'status' => 'building',
            'stage' => 'Building data part 2',
            'settings' => [
                'scopes' => ['works'],
                'product_ids' => ['RJ111111', 'RJ222222'],
                'planning' => null,
                'parts' => ['data' => 2, 'images' => 0],
            ],
            'processed' => 1,
            'total' => 2,
        ]);
        $ready = $run->parts()->create([
            'kind' => 'data',
            'number' => 1,
            'status' => 'ready',
            'filename' => 'part-1.zip',
            'bytes' => 1,
            'manifest' => [],
        ]);
        $pending = $run->parts()->create([
            'kind' => 'data',
            'number' => 2,
            'status' => 'pending',
            'filename' => 'part-2.zip',
            'bytes' => 1,
            'manifest' => [],
        ]);
        foreach ([[$ready, 'RJ111111'], [$pending, 'RJ222222']] as $position => [$part, $code]) {
            $run->entries()->create([
                'library_transfer_part_id' => $part->id,
                'generation' => 1,
                'kind' => 'data',
                'section' => 'works',
                'logical_key' => $code,
                'position' => $position,
                'path' => 'works/' . $code . '/work.json',
                'source_disk' => 'local',
                'source_path' => 'Transfers/' . $run->id . '/' . $code . '.json',
                'bytes' => 1,
                'sha256' => str_repeat('a', 64),
                'media_type' => 'application/json',
            ]);
        }

        $this->get(route('options.transfers.show', $run))
            ->assertOk()
            ->assertSee('1 of 2 works exported')
            ->assertSee('aria-valuenow="50"', false);
    }

    public function test_work_export_progress_excludes_partially_ready_works_via_sql_subquery(): void
    {
        $run = LibraryTransferRun::create([
            'direction' => 'export',
            'status' => 'building',
            'settings' => ['scopes' => ['works', 'images']],
            'processed' => 0,
            'total' => 3,
        ]);
        $readyData = $run->parts()->create([
            'kind' => 'data',
            'number' => 1,
            'status' => 'ready',
            'filename' => 'data-1.zip',
            'bytes' => 1,
            'manifest' => [],
        ]);
        $readyImages = $run->parts()->create([
            'kind' => 'images',
            'number' => 1,
            'status' => 'ready',
            'filename' => 'images-1.zip',
            'bytes' => 1,
            'manifest' => [],
        ]);
        $pendingImages = $run->parts()->create([
            'kind' => 'images',
            'number' => 2,
            'status' => 'pending',
            'filename' => 'images-2.zip',
            'bytes' => 1,
            'manifest' => [],
        ]);

        $entries = [
            [$readyData->id, 'data', 'works', 'RJ111111', 'works/RJ111111/work.json'],
            [$readyImages->id, 'images', 'images', 'RJ111111', 'images/RJ111111/cover.jpg'],
            [$readyData->id, 'data', 'works', 'RJ222222', 'works/RJ222222/work.json'],
            [$pendingImages->id, 'images', 'images', 'RJ222222', 'images/RJ222222/cover.jpg'],
            [$readyData->id, 'data', 'works', 'RJ333333', 'works/RJ333333/work.json'],
            [null, 'images', 'images', 'RJ333333', 'images/RJ333333/cover.jpg'],
        ];

        foreach ($entries as $position => [$partId, $kind, $section, $code, $path]) {
            $run->entries()->create([
                'library_transfer_part_id' => $partId,
                'generation' => 1,
                'kind' => $kind,
                'section' => $section,
                'logical_key' => $code,
                'position' => $position,
                'path' => $path,
                'source_disk' => 'local',
                'source_path' => 'Transfers/' . $run->id . '/' . $position,
                'bytes' => 1,
                'sha256' => str_repeat('a', 64),
                'media_type' => $kind === 'data' ? 'application/json' : 'image/jpeg',
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $component = Livewire::test(OptionsTransferRun::class, ['run' => $run]);
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        $component
            ->assertSee('1 of 3 works exported')
            ->assertSee('aria-valuenow="33"', false);

        $this->assertTrue(
            $queries->contains(fn(string $query): bool => str_contains($query, 'library_transfer_entries') && str_contains(strtolower($query), 'not in (select')),
            'Export progress should exclude incomplete works in a SQL subquery instead of binding keys from PHP.',
        );
    }

    public function test_ready_export_loads_archive_parts_in_a_single_query(): void
    {
        $run = LibraryTransferRun::create([
            'direction' => 'export',
            'status' => 'ready',
            'settings' => [
                'scopes' => ['works', 'images'],
                'parts' => ['data' => 1, 'images' => 2],
            ],
            'processed' => 3,
            'total' => 3,
        ]);

        foreach (
            [
                ['data', 1, 'dlsite-data-1.zip', 1024],
                ['images', 1, 'dlsite-images-1.zip', 2048],
                ['images', 2, 'dlsite-images-2.zip', 4096],
            ] as [$kind, $number, $filename, $bytes]
        ) {
            $run->parts()->create([
                'kind' => $kind,
                'number' => $number,
                'status' => 'ready',
                'filename' => $filename,
                'bytes' => $bytes,
                'manifest' => [],
            ]);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();
        $component = Livewire::test(OptionsTransferRun::class, ['run' => $run]);
        $partQueries = collect(DB::getQueryLog())
            ->pluck('query')
            ->filter(fn(string $query): bool => str_contains($query, 'library_transfer_parts'))
            ->values();
        DB::disableQueryLog();

        $component
            ->assertSee('dlsite-data-1.zip')
            ->assertSee('dlsite-images-1.zip')
            ->assertSee('dlsite-images-2.zip')
            ->assertSee('Download all');

        $this->assertCount(1, $partQueries);
    }

    public function test_non_work_export_stage_is_shown_in_the_progress_summary(): void
    {
        $run = LibraryTransferRun::create([
            'direction' => 'export',
            'status' => 'planning',
            'stage' => 'Preparing options inventory',
            'settings' => ['scopes' => ['options']],
            'processed' => 1,
            'total' => 3,
        ]);

        $response = $this->get(route('options.transfers.show', $run))->assertOk();
        $this->assertMatchesRegularExpression(
            '/<div class="progress-summary">\s*<span role="status">Preparing options inventory<\/span>/',
            $response->getContent(),
        );
    }

    public function test_custom_css_exports_as_declared_raw_user_css_entry(): void
    {
        $stylesheet = app(UserStylesheet::class);
        $original = $stylesheet->contents();
        $css = "body { color: rebeccapurple; }\n";

        try {
            $stylesheet->save($css);
            $export = $this->exported(['user_css']);
            $part = $export->parts()->where('kind', 'data')->firstOrFail();

            $this->assertSame(4, $part->manifest['schema_version']);
            $this->assertSame(['user_css'], $part->manifest['scopes']);
            $entry = $part->manifest['entries'][0];
            $this->assertSame('user.css', $entry['path']);
            $this->assertSame('user_css', $entry['section']);
            $this->assertSame(strlen($css), $entry['bytes']);
            $this->assertSame(hash('sha256', $css), $entry['sha256']);
            $this->assertSame('text/css', $entry['media_type']);

            $zip = new ZipArchive;
            $this->assertTrue($zip->open(Storage::disk('local')->path($part->path)));
            $this->assertSame($css, $zip->getFromName('user.css'));
            $zip->close();
        } finally {
            $stylesheet->save($original);
        }
    }

    public function test_empty_custom_css_exports_as_an_empty_raw_user_css_entry(): void
    {
        $stylesheet = app(UserStylesheet::class);
        $original = $stylesheet->contents();

        try {
            $stylesheet->save('');
            $export = $this->exported(['user_css']);
            $part = $export->parts()->where('kind', 'data')->firstOrFail();
            $entry = $part->manifest['entries'][0];

            $this->assertSame(0, $entry['bytes']);
            $this->assertSame(hash('sha256', ''), $entry['sha256']);

            $zip = new ZipArchive;
            $this->assertTrue($zip->open(Storage::disk('local')->path($part->path)));
            $this->assertSame('', $zip->getFromName('user.css'));
            $zip->close();
        } finally {
            $stylesheet->save($original);
        }
    }

    public function test_export_size_resets_to_default(): void
    {
        Option::setExportPartMib(8192);

        Option::resetVisibleSettingsToDefault();

        $this->assertSame(256, Option::exportPartMib());
    }

    public function test_irrelevant_deleted_selections_do_not_block_export(): void
    {
        $this->assertSame([], $this->service()->export(['options'], 'selected', ['RJ999999'])->settings['product_ids']);
        Product::factory()->create(['id' => 'RJ123456']);
        $this->assertSame(['RJ123456'], $this->service()->export(['works'], 'all', ['RJ999999'])->settings['product_ids']);
    }

    public function test_new_exports_and_saved_images_use_standard_names(): void
    {
        $product = Product::factory()->create([
            'id' => 'RJ123456',
            'work_image' => 'storage/Works/RJ123456/cover.png',
            'sample_images' => ['storage/Works/RJ123456/sample_2.jpeg'],
            'age_category' => 'R18',
            'site_id' => 'home', // Actual section must not be reconstructed from the age rating.
            'publisher' => 'Independent Publisher',
            'brand' => 'Independent Brand',
            'product_format' => ['MOV', 'MV2', 'SND', 'MS2', 'custom:Audiobook'],
            'announce_date' => '2026-09-24 00:00:00',
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 1330,
        ]);
        Product::factory()->create(['id' => 'RJ000002']);
        $this->saveImage('Works/RJ123456/cover.png');
        $this->saveImage('Works/RJ123456/sample_2.jpeg');
        $export = $this->exported(['works', 'images']);
        $data = $export->parts()->where('kind', 'data')->firstOrFail();
        $this->assertSame(4, $data->manifest['schema_version']);
        foreach ($data->manifest['entries'] as $entry) {
            $this->assertSame(explode('/', $entry['path'])[1], $entry['product_code']);
            $this->assertArrayNotHasKey('rj_code', $entry);
        }
        $this->assertSame('dlsite-async-locales+dlsite-list', $data->manifest['work_entry_format']);
        $this->assertSame(
            ['works/RJ123456/work.json', 'works/RJ000002/work.json'],
            array_column($data->manifest['entries'], 'path'),
        );
        $zip = new ZipArchive;
        $this->assertTrue($zip->open(Storage::disk('local')->path($data->path)));
        $work = json_decode($zip->getFromName('works/RJ123456/work.json'), true);
        $zip->close();
        $this->assertSame(['locales', 'dlsite_list'], array_keys($work));
        $this->assertSame([
            'product_id',
            'site_id',
            'maker_id',
            'work_name',
            'age_category',
            'circle',
            'brand',
            'publisher',
            'work_image',
            'regist_date',
            'work_type',
            'product_format',
            'book_type',
            'announce_date',
            'modified_date',
            'scenario',
            'illustration',
            'voice_actor',
            'author',
            'music',
            'writer',
            'genre',
            'label',
            'event',
            'file_format',
            'file_size',
            'language',
            'page_count',
            'description',
            'sample_images',
            'work_name_masked',
            'title_name',
            'title_name_masked',
        ], array_keys($work['locales']['ja']));
        $this->assertSame(array_keys($work['locales']['ja']), array_keys($work['locales']['en']));
        $this->assertSame([
            'notes',
            'score',
            'dlsite_rating_5',
            'dlsite_rating_10',
            'dlsite_rating_count',
            'progress',
            'start_date',
            'end_date',
            'num_re_listen_times',
            're_listen_value',
            'priority',
            'custom_tags',
            'site_id',
            'cover',
            'sample_images',
            'created_at',
            'updated_at',
        ], array_keys($work['dlsite_list']));
        $this->assertSame(['_value_', '_name_'], array_keys($work['locales']['ja']['age_category']));
        $this->assertSame([3, 'R18'], array_values($work['locales']['ja']['age_category']));
        $this->assertSame('home', $work['locales']['ja']['site_id']);
        $this->assertSame('home', $work['locales']['en']['site_id']);
        foreach (DlsiteLanguage::cases() as $language) {
            $this->assertSame('Independent Publisher', $work['locales'][$language->value]['publisher']);
            $this->assertSame('Independent Brand', $work['locales'][$language->value]['brand']);
        }
        $this->assertSame('home', $work['dlsite_list']['site_id']);
        $this->assertSame('4.97', $work['dlsite_list']['dlsite_rating_5']);
        $this->assertSame('9.93', $work['dlsite_list']['dlsite_rating_10']);
        $this->assertSame(1330, $work['dlsite_list']['dlsite_rating_count']);
        $this->assertSame(['MOV', 'MV2', 'SND', 'MS2', 'custom:Audiobook'], $work['locales']['ja']['product_format']);
        $this->assertSame(['MOV', 'MV2', 'SND', 'MS2', 'custom:Audiobook'], $work['locales']['en']['product_format']);
        $this->assertSame('2026-09-24 00:00:00', $work['locales']['ja']['announce_date']);
        $this->assertSame('2026-09-24 00:00:00', $work['locales']['en']['announce_date']);
        $this->assertSame('works/RJ123456/images/cover.png', $work['locales']['ja']['work_image']);
        $this->assertSame(['works/RJ123456/images/sample_1.jpeg'], $work['locales']['ja']['sample_images']);
        $this->assertStringNotContainsString('storage/', json_encode($work, JSON_THROW_ON_ERROR));
        $paths = array_column($export->parts()->where('kind', 'images')->first()->manifest['entries'], 'path');
        $this->assertSame(['works/RJ123456/images/cover.png', 'works/RJ123456/images/sample_1.jpeg'], $paths);
        $product->update([
            'work_image' => null,
            'sample_images' => [],
            'product_format' => null,
            'announce_date' => null,
            'publisher' => null,
            'brand' => null,
            'dlsite_rating_5' => null,
            'dlsite_rating_10' => null,
            'dlsite_rating_count' => null,
        ]);
        $run = $this->imported($export);
        $this->apply($run);
        $this->assertSame('storage/Works/RJ123456/cover.png', $product->fresh()->work_image);
        $this->assertSame('Independent Publisher', $product->fresh()->publisher);
        $this->assertSame('Independent Brand', $product->fresh()->brand);
        $this->assertSame(['storage/Works/RJ123456/sample_1.jpeg'], $product->fresh()->sample_images);
        $this->assertSame(['MOV', 'MV2', 'SND', 'MS2', 'custom:Audiobook'], $product->fresh()->product_format);
        $this->assertSame('2026-09-24 00:00:00', $product->fresh()->announce_date?->format('Y-m-d H:i:s'));
        $this->assertSame('4.97', $product->fresh()->dlsite_rating_5);
        $this->assertSame('9.93', $product->fresh()->dlsite_rating_10);
        $this->assertSame(1330, $product->fresh()->dlsite_rating_count);
    }

    public function test_merge_fills_missing_dlsite_rating_count_without_overwriting_existing_ratings(): void
    {
        $product = Product::factory()->create([
            'id' => 'RJ123456',
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 100,
        ]);
        $export = $this->exported(['works']);

        $product->update([
            'dlsite_rating_5' => '4.50',
            'dlsite_rating_10' => '9.00',
            'dlsite_rating_count' => null,
        ]);
        $run = $this->imported($export);

        $ratingItem = $run->items()->where('category', 'dlsite_rating')->firstOrFail();
        $this->assertSame('4.97', $ratingItem->incoming['dlsite_rating_5']);
        $this->assertSame('9.93', $ratingItem->incoming['dlsite_rating_10']);
        $this->assertSame(100, $ratingItem->incoming['dlsite_rating_count']);

        $this->apply($run, 'merge');

        $product->refresh();
        $this->assertSame('4.50', $product->dlsite_rating_5);
        $this->assertSame('9.00', $product->dlsite_rating_10);
        $this->assertSame(100, $product->dlsite_rating_count);
    }

    public function test_retry_after_repeated_source_changes_restarts_planning_from_current_images(): void
    {
        Product::factory()->create(['id' => 'RJ123456', 'work_image' => 'storage/Works/RJ123456/cover.png']);
        $this->saveImage('Works/RJ123456/cover.png');
        $run = $this->service()->export(['works', 'images'], 'all', []);
        $this->planExport($run);
        $run->refresh()->update(['settings' => [...$run->settings, 'replans' => 2]]);
        $part = $run->parts()->where('kind', 'images')->firstOrFail();
        $expectedHash = $this->saveImage('Works/RJ123456/cover.png', 25);
        $run->refresh();
        $job = new LibraryTransferJob($run->id, LibraryTransferOperation::Build, $part->id, $run->generation, token: $run->job_token);
        try {
            $this->executeJob($job);
            $this->fail('Repeated source changes should pause for a manual retry.');
        } catch (SourceChanged $exception) {
            $job->failed($exception);
        }
        $this->assertSame('plan', $run->fresh()->settings['retry_operation']);
        $this->service()->action($run->fresh(), LibraryTransferAction::Retry);
        $this->assertSame(LibraryTransferRunStatus::Queued, $run->fresh()->status);
        $this->planExport($run);
        $newPart = $run->parts()->where('kind', 'images')->firstOrFail();
        $this->assertSame($expectedHash, $newPart->manifest['entries'][0]['sha256']);
    }
}
