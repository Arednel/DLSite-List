<?php

namespace Tests\Feature;

use App\Enums\DlsiteLanguage;
use App\Enums\LibraryImportDecision;
use App\Enums\LibraryImportItemStatus;
use App\Enums\LibraryTransferAction;
use App\Enums\LibraryTransferPartStatus;
use App\Enums\LibraryTransferRunStatus;
use App\Livewire\OptionsTransferRun;
use App\Models\Genre;
use App\Models\GenreGroup;
use App\Models\LibraryImportItem;
use App\Models\LibraryTransferRun;
use App\Models\Option;
use App\Models\Product;
use App\Support\LibraryMutationLock;
use App\Support\OptionStylesheet;
use App\Support\ProductContributorSync;
use App\Support\ProductImagePromotion;
use App\Support\ProductGenreSync;
use App\Support\Transfers\ImportReview;
use App\Support\Transfers\ImportValue;
use App\Support\Transfers\LibraryData;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use RuntimeException;
use Tests\Feature\Concerns\InteractsWithLibraryTransfers;
use Tests\TestCase;
use ZipArchive;

class LibraryTransferReviewTest extends TestCase
{
    use InteractsWithLibraryTransfers;

    public function test_existing_work_metadata_headings_follow_the_ui_language(): void
    {
        $product = Product::factory()
            ->withTitles('Stored JP title', 'Stored EN title')
            ->withEnglishDescription('Stored EN description')
            ->create(['description' => 'Stored JP description']);
        $record = app(LibraryData::class)->work($product);
        $record['titles'] = ['ja' => 'Imported JP title', 'en' => 'Imported EN title'];
        $record['descriptions'] = ['ja' => 'Imported JP description', 'en' => 'Imported EN description'];
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $this->review()->stage($run, 'works', $record, []);

        foreach (
            [
                'en' => ['Japanese Title', 'Localized titles', 'English', 'Japanese Description', 'Localized descriptions'],
                'ja' => ['日本語タイトル', 'ローカライズ済みタイトル', '英語', '日本語の説明', 'ローカライズ済み説明'],
                'zh_TW' => ['日文標題', '本地化標題', '英文', '日文說明', '本地化說明'],
            ] as $locale => [$japaneseTitle, $localizedTitles, $english, $japaneseDescription, $localizedDescriptions]
        ) {
            Option::setUiLanguage($locale);
            app()->setLocale($locale);

            Livewire::test(OptionsTransferRun::class, ['run' => $run])
                ->call('tab', 'works', 'titles')
                ->assertSee($japaneseTitle)
                ->assertSee($localizedTitles)
                ->assertSee($english)
                ->assertSee('Imported JP title')
                ->assertSee('Imported EN title')
                ->call('tab', 'works', 'descriptions')
                ->assertSee($japaneseDescription)
                ->assertSee($localizedDescriptions)
                ->assertSee($english)
                ->assertSee('Imported JP description')
                ->assertSee('Imported EN description');
        }
    }

    public function test_review_values_and_natural_fields_are_not_duplicated_in_json(): void
    {
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $item = $this->review()->item(
            $run,
            'tag-library',
            'groups',
            'group-key',
            ['title' => 'Current'],
            ['title' => 'Imported'],
            ['collection' => true, 'record_identity' => str_repeat('a', 64), 'archive_order' => 2],
        )->fresh();

        $this->assertSame(['title' => 'Current'], $item->baseline);
        $this->assertSame(['title' => 'Imported'], $item->incoming);
        $this->assertTrue($item->collection);
        $this->assertSame(str_repeat('a', 64), $item->record_identity);
        $this->assertSame(['archive_order' => 2], $item->metadata);
        $this->assertFalse(Schema::hasColumn('library_transfer_entries', 'metadata'));
    }

    public function test_custom_css_review_offers_only_ignore_or_overwrite(): void
    {
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $item = $this->review()->item(
            $run,
            'user_css',
            'user_css',
            'user.css',
            ['css' => 'body { color: green; }'],
            ['css' => 'body { color: blue; }'],
        );

        $component = Livewire::test(OptionsTransferRun::class, ['run' => $run])
            ->call('mainTab', 'user_css')
            ->assertViewHas('tabDecisionOptions', [
                'ignore' => 'Ignore',
                'overwrite' => 'Overwrite',
            ]);

        $component->call('decideMany', 'merge');
        $this->assertSame(LibraryImportDecision::Ignore, $item->fresh()->decision);

        $component->call('decideMany', 'overwrite');
        $this->assertSame(LibraryImportDecision::Overwrite, $item->fresh()->decision);
    }

    public function test_group_membership_review_uses_the_clear_ui_label(): void
    {
        $this->assertSame('Tags in Groups', ImportValue::label('memberships'));
        $this->assertSame('Parent Tags', ImportValue::label('relationships'));
    }

    public function test_existing_work_review_loads_all_tag_buckets_with_one_query(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123455']);
        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::Japanese->value => Genre::resolveIdsFromTitles(['Japanese fetched']),
            DlsiteLanguage::English->value => Genre::resolveIdsFromTitles(['English fetched']),
            DlsiteLanguage::TraditionalChinese->value => Genre::resolveIdsFromTitles(['Traditional Chinese fetched']),
            DlsiteLanguage::German->value => Genre::resolveIdsFromTitles(['German fetched']),
            DlsiteLanguage::Vietnamese->value => Genre::resolveIdsFromTitles(['Vietnamese fetched']),
        ], Genre::resolveIdsFromTitles(['Custom tag']));

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $data = app(LibraryData::class)->work($product);
            $tagQueries = collect(DB::getQueryLog())
                ->filter(function (array $query): bool {
                    $sql = strtolower($query['query']);

                    return str_starts_with($sql, 'select')
                        && str_contains($sql, 'genre_product');
                })
                ->values();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertCount(1, $tagQueries);
        $this->assertSame(['Custom tag'], $data['tags']['custom']);
        foreach (DlsiteLanguage::cases() as $language) {
            $this->assertArrayHasKey($language->value, $data['tags']);
        }
        $this->assertSame(['Japanese fetched'], $data['tags'][DlsiteLanguage::Japanese->value]);
        $this->assertSame(['English fetched'], $data['tags'][DlsiteLanguage::English->value]);
        $this->assertSame(['Traditional Chinese fetched'], $data['tags'][DlsiteLanguage::TraditionalChinese->value]);
        $this->assertSame(['German fetched'], $data['tags'][DlsiteLanguage::German->value]);
        $this->assertSame(['Vietnamese fetched'], $data['tags'][DlsiteLanguage::Vietnamese->value]);
    }

    public function test_dlsite_rating_review_formats_vote_count_before_rendering(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456']);
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $this->review()->item(
            $run,
            'works',
            'dlsite_rating',
            $product->id,
            [
                'dlsite_rating_5' => '4.50',
                'dlsite_rating_10' => '9.00',
                'dlsite_rating_count' => 100,
            ],
            [
                'dlsite_rating_5' => '4.97',
                'dlsite_rating_10' => '9.93',
                'dlsite_rating_count' => 1330,
            ],
            ['title' => $product->work_name, 'domain' => 'details'],
        );

        Livewire::test(OptionsTransferRun::class, ['run' => $run])
            ->call('tab', 'works', 'dlsite_rating')
            ->assertSee('Vote count')
            ->assertSee('(100 votes)')
            ->assertSee('(1,330 votes)');
    }

    public function test_new_work_dlsite_rating_counts_distinguish_absent_null_and_zero_fields(): void
    {
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        Livewire::test(OptionsTransferRun::class, ['run' => $run])
            ->assertViewHas('newWorkCounts', fn(array $counts): bool => $counts === array_fill_keys(
                array_slice(ImportReview::CATEGORIES['works'], 1),
                0,
            ));

        foreach (
            [
                ['product_code' => 'RJ123456', 'titles' => ['ja' => 'Absent rating']],
                [
                    'product_code' => 'RJ123457',
                    'titles' => ['ja' => 'Explicit null rating'],
                    'details' => ['dlsite_rating_5' => null, 'dlsite_rating_10' => null, 'dlsite_rating_count' => null],
                ],
                [
                    'product_code' => 'RJ123458',
                    'titles' => ['ja' => 'Zero vote count'],
                    'details' => ['dlsite_rating_count' => 0],
                ],
            ] as $record
        ) {
            $this->review()->stage($run, 'works', $record, []);
        }

        Livewire::test(OptionsTransferRun::class, ['run' => $run])
            ->assertViewHas('newWorkCounts', fn(array $counts): bool => $counts['titles'] === 3
                && $counts['dlsite_rating'] === 2
                && $counts['score'] === 0)
            ->call('newWorkTab', 'dlsite_rating')
            ->assertViewHas('items', fn($items): bool => $items->pluck('entity_key')->all() === ['RJ123457', 'RJ123458']);
    }

    public function test_import_review_compares_announcement_dates_using_the_archive_format(): void
    {
        $date = '2026-09-24 00:00:00';
        $product = Product::factory()->create(['id' => 'RJ123456', 'announce_date' => $date]);
        $run = $this->imported($this->exported());
        $item = $run->items()->where('category', 'announce_date')->firstOrFail();

        $this->assertSame($date, $item->baseline);
        $this->assertSame($date, $item->incoming);
        $this->assertSame($date, $this->review()->current($item, $product->fresh()));

        $this->apply($run);
        $this->assertSame(LibraryImportItemStatus::Applied, $item->fresh()->status);
        $this->assertSame($date, $product->fresh()->announce_date?->format('Y-m-d H:i:s'));
    }

    public function test_stale_category_blocks_the_selected_work_batch_and_refreshes_its_choices(): void
    {
        $product = Product::factory()->create(['work_name' => 'Archive title', 'id' => 'RJ123456', 'notes' => 'Archive notes']);
        $export = $this->exported();
        $product->update(['notes' => null]);
        $product->update(['work_name' => 'Local title']);
        $run = $this->imported($export);
        $product->update(['work_name' => 'Newer local title']);
        $this->apply($run);
        $this->assertSame('Newer local title', $product->fresh()->work_name);
        $this->assertNull($product->fresh()->notes);
        $conflicts = $run->items()->where('status', 'conflict')->count();
        $this->assertGreaterThan(1, $conflicts);
        $staleError = 'transfer.review.stale_work_change';
        $this->assertSame(
            $staleError,
            $run->items()->where('status', 'conflict')->firstOrFail()->error,
        );
        Option::setUiLanguage('ja');
        app()->setLocale('ja');
        Livewire::test(OptionsTransferRun::class, ['run' => $run->fresh()])
            ->assertSee('この作品で選択した別の変更が古くなりました。適用する前にこの作品を再確認してください。');
        $this->service()->action($run->fresh(), LibraryTransferAction::Refresh);
        $this->assertSame($conflicts, $run->items()->where('status', 'pending')->where('decision', 'ignore')->count());
    }

    public function test_data_and_images_are_separate_and_missing_image_parts_can_be_permanently_skipped(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456', 'work_image' => 'storage/Works/RJ123456/cover.png']);
        $image = UploadedFile::fake()->image('cover.png');
        Storage::disk('public')->put('Works/RJ123456/cover.png', file_get_contents($image->getRealPath()));
        $export = $this->exported(['works', 'images']);
        $this->assertSame(['data' => 1, 'images' => 1], $export->settings['parts']);
        $run = $this->service()->startImport();
        $data = $export->parts()->where('kind', 'data')->first();
        $part = $this->service()->upload($run, new UploadedFile(Storage::disk('local')->path($data->path), $data->filename, null, null, true));
        $duplicate = $this->service()->upload($run->fresh(), new UploadedFile(Storage::disk('local')->path($data->path), $data->filename, null, null, true));
        $this->assertSame($part->id, $duplicate->id);
        $this->service()->inspect($run->fresh(), $part->id);
        $this->assertSame(LibraryTransferRunStatus::WaitingForParts, $run->fresh()->status);
        $this->service()->action($run->fresh(), LibraryTransferAction::WithoutImages);
        $this->service()->analyze($run->fresh());
        $this->assertFalse($run->items()->whereIn('category', ['cover', 'sample_images'])->exists());
        $this->apply($run);
        $this->assertSame('storage/Works/RJ123456/cover.png', $product->fresh()->work_image);
    }

    public function test_complete_empty_images_can_clear_but_incomplete_empty_categories_never_clear(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456', 'work_image' => null]);
        $export = $this->exported(['works', 'images']);
        $product->refresh()->update(['work_image' => 'storage/Works/RJ123456/missing.jpg']);
        $run = $this->imported($export);
        $this->apply($run);
        $this->assertNull($product->fresh()->work_image);
        $product->refresh()->update(['work_image' => 'storage/Works/RJ123456/missing.jpg']);
        $export = $this->exported(['works', 'images']);
        $run = $this->imported($export);
        $item = $run->items()->where('category', 'cover')->firstOrFail();
        $this->assertSame(LibraryImportItemStatus::Pending, $item->status);
        $this->assertNull($item->error);
        $this->assertFalse($item->incoming['complete']);
        $this->assertSame([], $item->incoming['files']);
        $this->assertSame(
            'transfer.import.images_incomplete',
            $item->metadata['warning'] ?? null,
        );
        $this->apply($run);
        $this->assertSame('storage/Works/RJ123456/missing.jpg', $product->fresh()->work_image);
    }

    public function test_tag_library_overwrite_deletes_missing_groups_not_tags_and_propagates_parents(): void
    {
        $child = Genre::create(['title' => 'Child']);
        $parent = Genre::create(['title' => 'Parent']);
        $group = GenreGroup::create(['title' => 'Included']);
        $group->genres()->attach($child->id, ['order' => 1]);
        $child->parents()->attach($parent->id);
        $export = $this->exported(['tag-library']);
        $child->parents()->detach();
        $absent = GenreGroup::create(['title' => 'Local only']);
        $absent->genres()->attach($parent->id, ['order' => 1]);
        $product = Product::factory()->create();
        $product->genres()->attach($child->id, ['source' => Genre::PIVOT_SOURCE_CUSTOM]);
        $run = $this->imported($export);
        $this->apply($run);
        $this->assertDatabaseMissing('genre_groups', ['id' => $absent->id]);
        $this->assertDatabaseHas('genres', ['id' => $parent->id]);
        $this->assertTrue($product->genres()->whereKey($parent->id)->exists());
        $this->assertFalse($run->items()->whereIn('status', ['failed', 'conflict', 'unavailable'])->exists(), $run->items()->pluck('error')->toJson());
    }

    public function test_group_collection_stales_if_a_group_is_added_after_analysis(): void
    {
        $export = $this->exported(['tag-library']);
        $run = $this->imported($export);
        $group = GenreGroup::create(['title' => 'New local group']);
        $this->apply($run);
        $this->assertNotNull($group->fresh());
        $item = $run->items()->where('category', 'groups')->where('collection', true)->firstOrFail();
        $this->assertSame(LibraryImportItemStatus::Conflict, $item->status);
        $this->assertSame(
            'transfer.review.local_data_changed',
            $item->error,
        );
        Option::setUiLanguage('ja');
        app()->setLocale('ja');
        Livewire::test(OptionsTransferRun::class, ['run' => $run->fresh()])
            ->call('tab', 'tag-library', 'groups')
            ->assertSee('レビュー後にローカルデータが変更されました。「競合を再確認」をクリックして最新の変更内容を確認してください。');
    }

    public function test_options_merge_preserves_absent_subkeys_and_overwrite_resets_absent_portable_keys(): void
    {
        $export = $this->exported(['options']);
        $this->rewriteData($export->parts()->first(), fn($records) => [['key' => Option::OPTIONAL_PRODUCT_STATUSES, 'value' => ['on_hold' => true]]]);
        Option::setOptionalProductStatuses(['on_hold' => false, 'dropped' => true]);
        Option::setIndexImageViewerEnabled(true);
        Option::setIndexTableWidth(['mode' => 'wide']);
        Option::setExportPartMib(8192);
        $run = $this->imported($export);
        $this->apply($run, 'merge');
        $this->assertSame(['on_hold' => true, 'dropped' => true], Option::optionalProductStatuses());
        $this->assertTrue(Option::indexImageViewerEnabled());
        $this->assertStringContainsString('1400px', file_get_contents(app(OptionStylesheet::class)->path()));
        $run = $this->imported($export);
        $this->apply($run, 'overwrite');
        $this->assertFalse(Option::indexImageViewerEnabled());
        $this->assertStringNotContainsString('1400px', file_get_contents(app(OptionStylesheet::class)->path()));
        $this->assertSame(8192, Option::exportPartMib());
        $this->assertSame(['on_hold' => true, 'dropped' => Option::DEFAULT_OPTIONAL_PRODUCT_STATUSES['dropped']], Option::optionalProductStatuses());
    }

    public function test_applying_imported_dimensions_regenerates_the_options_stylesheet(): void
    {
        Option::setIndexTableWidth(['mode' => 'custom', 'custom' => '72vw', 'side_margin' => '3rem']);
        Option::setIndexContentOverflow(['tags' => ['enabled' => true, 'height' => '20vh']]);
        $export = $this->exported(['options']);
        Option::resetIndexTableWidthToDefault();
        Option::resetIndexContentOverflowToDefault();

        $run = $this->imported($export);
        $this->apply($run);

        $css = file_get_contents(app(OptionStylesheet::class)->path());
        $this->assertStringContainsString('--index-table-width: 72vw;', $css);
        $this->assertStringContainsString('--index-table-side-margin: 3rem;', $css);
        $this->assertStringContainsString('--index-content-overflow-height: 20vh;', $css);
        $this->assertSame(0, $run->items()->whereIn('status', ['conflict', 'failed'])->count());
    }

    public function test_work_merge_keeps_zero_and_existing_scalars_and_fills_null(): void
    {
        $product = Product::factory()->create(['notes' => 'Incoming', 'series' => 'Incoming series', 'num_re_listen_times' => 5]);
        $export = $this->exported();
        $product->update(['notes' => 'Local', 'series' => null, 'num_re_listen_times' => 0]);
        $run = $this->imported($export);
        $this->apply($run, 'merge');
        $this->assertSame('Local', $product->fresh()->notes);
        $this->assertSame('Incoming series', $product->fresh()->series);
        $this->assertSame(0, $product->fresh()->num_re_listen_times);
    }

    public function test_exact_overwrite_restores_timestamps_but_mixed_choices_do_not(): void
    {
        $product = Product::factory()->create(['created_at' => '2020-01-01', 'updated_at' => '2020-02-02']);
        $export = $this->exported();
        $product->forceFill(['created_at' => '2024-01-01', 'notes' => 'Local'])->save();
        $run = $this->imported($export);
        $this->apply($run);
        $this->assertSame('2020-01-01', $product->fresh()->created_at->toDateString());
        $this->assertSame('2020-02-02', $product->fresh()->updated_at->toDateString());
        $product->refresh()->forceFill(['created_at' => '2024-01-01', 'notes' => 'Local'])->save();
        $run = $this->imported($export);
        $run->items()->where('status', 'pending')->update(['decision' => 'overwrite']);
        $run->items()->where('category', 'titles')->update(['decision' => 'ignore']);
        $this->service()->action($run, LibraryTransferAction::Apply);
        $this->service()->apply($run->fresh());
        $this->assertSame('2024-01-01', $product->fresh()->created_at->toDateString());
        $this->assertSame(now()->toDateString(), $product->fresh()->updated_at->toDateString());
    }

    public function test_importing_a_new_work_with_empty_translations_skips_localization_queries(): void
    {
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $review = $this->review();
        $review->stage($run, 'works', [
            'product_code' => 'RJ123456',
            'titles' => ['ja' => 'Japanese title', 'en' => null],
            'descriptions' => ['en' => ''],
        ], []);
        $item = $run->items()->sole();
        $item->update(['decision' => LibraryImportDecision::Merge]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $review->applyWorkItems(collect([$item]));
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame(LibraryImportItemStatus::Applied, $item->fresh()->status);
        $this->assertDatabaseHas('products', ['id' => 'RJ123456', 'work_name' => 'Japanese title']);
        $this->assertStringNotContainsString('product_localizations', implode("\n", array_column($queries, 'query')));
    }

    public function test_new_work_tag_dependencies_do_not_make_its_tag_metadata_stale(): void
    {
        $tag = Genre::create(['title' => 'Archive tag', 'description' => 'Metadata']);
        $product = Product::factory()->create();
        $product->genres()->attach($tag->id, ['source' => Genre::PIVOT_SOURCE_CUSTOM]);
        $export = $this->exported(['works', 'tag-library']);
        $product->delete();
        $tag->delete();
        $run = $this->imported($export);
        $this->apply($run);
        $this->assertDatabaseHas('genres', ['title' => 'Archive tag', 'description' => 'Metadata']);
        $this->assertSame(0, $run->items()->whereIn('status', ['conflict', 'failed'])->count(), $run->items()->pluck('error')->toJson());
    }

    public function test_group_merge_appends_in_archive_order_and_preserves_existing_memberships(): void
    {
        $tag = Genre::create(['title' => 'Archive']);
        $one = GenreGroup::create(['title' => 'One']);
        $two = GenreGroup::create(['title' => 'Two']);
        $one->genres()->attach($tag->id, ['order' => 1]);
        $export = $this->exported(['tag-library']);
        $one->delete();
        $two->delete();
        GenreGroup::create(['title' => 'Local first']);
        $run = $this->imported($export);
        $this->apply($run, 'merge');
        $this->assertSame(['Local first', 'One', 'Two'], GenreGroup::query()->ordered()->pluck('title')->all());
        $this->assertSame(['Archive'], GenreGroup::where('title', 'One')->first()->genres->pluck('title')->all());
    }

    public function test_cycle_in_resulting_graph_is_rejected_atomically(): void
    {
        $a = Genre::create(['title' => 'A']);
        $b = Genre::create(['title' => 'B']);
        $b->parents()->attach($a->id);
        $export = $this->exported(['tag-library']);
        $b->parents()->detach();
        $a->parents()->attach($b->id);
        $run = $this->imported($export);
        $this->apply($run, 'merge');
        $this->assertSame(LibraryImportItemStatus::Failed, $run->items()->where('category', 'relationships')->first()->status);
        $this->assertSame([$b->id], $a->parents()->pluck('genres.id')->all());
        $this->assertSame([], $b->parents()->pluck('genres.id')->all());
    }

    public function test_image_file_edit_after_analysis_is_stale_even_when_database_paths_match(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456', 'work_image' => 'storage/Works/RJ123456/cover.png']);
        $this->saveImage('Works/RJ123456/cover.png');
        $export = $this->exported(['works', 'images']);
        $run = $this->imported($export);
        $hash = $this->saveImage('Works/RJ123456/cover.png', 20);
        $this->apply($run);
        $this->assertSame(LibraryImportItemStatus::Conflict, $run->items()->where('category', 'cover')->first()->status);
        $this->assertSame($hash, hash_file('sha256', Storage::disk('public')->path('Works/RJ123456/cover.png')));
    }

    public function test_new_work_failure_after_image_promotion_rolls_back_database_and_files(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456', 'work_image' => 'storage/Works/RJ123456/cover.png']);
        $hash = $this->saveImage('Works/RJ123456/cover.png');
        $export = $this->exported(['works', 'images']);
        $product->delete();
        $run = $this->imported($export);
        $thrown = false;
        LibraryImportItem::updating(function ($item) use (&$thrown) {
            if (! $thrown && $item->status === LibraryImportItemStatus::Applied) {
                $thrown = true;
                throw new RuntimeException('Simulated result write failure');
            }
        });
        try {
            $this->apply($run);
            $this->fail('Operational write failures must remain retryable.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated result write failure', $exception->getMessage());
        } finally {
            LibraryImportItem::flushEventListeners();
        }
        $this->assertDatabaseMissing('products', ['id' => 'RJ123456']);
        $this->assertSame($hash, hash_file('sha256', Storage::disk('public')->path('Works/RJ123456/cover.png')));
        $this->assertSame(LibraryImportItemStatus::Pending, $run->items()->first()->status);
    }

    public function test_merge_samples_deduplicates_hashes_and_overwrite_preserves_order(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456', 'work_image' => null, 'sample_images' => ['storage/Works/RJ123456/sample_1.png', 'storage/Works/RJ123456/sample_2.png']]);
        $one = $this->saveImage('Works/RJ123456/sample_1.png');
        $two = $this->saveImage('Works/RJ123456/sample_2.png', 20);
        $export = $this->exported(['works', 'images']);
        $product->update(['sample_images' => ['storage/Works/RJ123456/sample_2.png']]);
        $run = $this->imported($export);
        $this->apply($run, 'merge');
        $files = app(LibraryData::class)->imageCategory($product->fresh(), 'sample_images')['files'];
        $this->assertSame([$two, $one], array_column($files, 'sha256'));
        $run = $this->imported($export);
        $this->apply($run);
        $files = app(LibraryData::class)->imageCategory($product->fresh(), 'sample_images')['files'];
        $this->assertSame([$one, $two], array_column($files, 'sha256'));
    }

    public function test_corrupt_image_part_allows_only_explicit_data_only_continuation(): void
    {
        Product::factory()->create(['id' => 'RJ123456', 'work_image' => 'storage/Works/RJ123456/cover.png']);
        $this->saveImage('Works/RJ123456/cover.png');
        $export = $this->exported(['works', 'images']);
        $image = $export->parts()->where('kind', 'images')->first();
        $zip = new ZipArchive;
        $zip->open(Storage::disk('local')->path($image->path));
        $manifest = json_decode($zip->getFromName('manifest.json'), true);
        $manifest['entries'][0]['sha256'] = str_repeat('0', 64);
        $zip->addFromString('manifest.json', json_encode($manifest));
        $zip->close();
        $run = $this->service()->startImport();
        foreach ($export->parts()->get() as $part) {
            $upload = $this->service()->upload($run->fresh(), new UploadedFile(Storage::disk('local')->path($part->path), $part->filename, null, null, true));
            $this->service()->inspect($run->fresh(), $upload->id);
        }
        $this->assertSame(LibraryTransferRunStatus::WaitingForParts, $run->fresh()->status);
        $this->assertSame(LibraryTransferPartStatus::Invalid, $run->parts()->where('kind', 'images')->first()->status);
        $this->service()->action($run->fresh(), LibraryTransferAction::WithoutImages);
        $this->service()->analyze($run->fresh());
        $this->assertSame(LibraryTransferRunStatus::Review, $run->fresh()->status);
        $this->assertFalse($run->items()->whereIn('category', ['cover', 'sample_images'])->exists());
    }

    public function test_large_reviews_show_complete_values_and_change_json_remains_available(): void
    {
        $description = str_repeat('Detailed text. ', 3000);
        Product::factory()->create(['description' => $description]);
        $run = $this->imported($this->exported());
        Livewire::test(OptionsTransferRun::class, ['run' => $run])->call('tab', 'works', 'descriptions')
            ->assertDontSee('Preview truncated.')
            ->assertDontSee('Download complete change JSON before approving.')
            ->assertSee($description);
        $item = $run->items()->where('metadata->field', 'description')->first();
        $response = $this->get(route('options.transfers.change', [$run, $item]))->assertOk();
        $this->assertSame($description, $response->json('incoming'));
        $other = $this->service()->startImport();
        $this->get(route('options.transfers.change', [$other, $item]))->assertNotFound();
    }

    public function test_tab_defaults_preserve_explicit_choices_and_refresh_forces_ignore(): void
    {
        Product::factory()->create(['work_name' => 'Before', 'id' => 'RJ123456']);
        $run = $this->imported($this->exported());
        $title = $run->items()->where('metadata->field', 'work_name')->first();
        $english = $run->items()->where('metadata->field', 'localization:en:title')->first();
        $view = Livewire::test(OptionsTransferRun::class, ['run' => $run])->call('tab', 'works', 'titles')
            ->call('decide', $title->id, 'ignore')->call('decideMany', 'overwrite', true)->assertHasNoErrors();
        $this->assertSame(LibraryImportDecision::Ignore, $title->fresh()->decision);
        $this->assertTrue($title->fresh()->decision_override);
        $this->assertSame(LibraryImportDecision::Overwrite, $english->fresh()->decision);
        $view->call('decide', $title->id, 'inherit');
        $this->assertSame(LibraryImportDecision::Overwrite, $title->fresh()->decision);
        $title->update(['status' => 'conflict']);
        $this->service()->action($run->fresh(), LibraryTransferAction::Refresh);
        $this->assertSame(LibraryImportDecision::Ignore, $title->fresh()->decision);
        $this->assertTrue($title->fresh()->decision_override);
        $view->call('decideMany', 'merge');
        $this->assertSame(LibraryImportDecision::Ignore, $title->fresh()->decision);
    }

    public function test_translated_title_overwrite_avoids_redundant_pre_write_read(): void
    {
        $product = Product::factory()->withEnglishTitle('Original EN')->create(['id' => 'RJ123458']);
        $run = $this->service()->startImport();
        $review = $this->review();
        $record = app(LibraryData::class)->work($product);
        $record['titles']['en'] = 'Imported EN';
        $review->stage($run, 'works', $record, []);
        $item = $run->items()->where('metadata->field', 'localization:en:title')->firstOrFail();
        $item->update(['decision' => 'overwrite']);

        $item = $item->fresh();
        $product = $product->fresh();
        DB::flushQueryLog();
        DB::enableQueryLog();

        $method = new \ReflectionMethod(ImportReview::class, 'applyWork');
        $method->invoke($review, $item, $product);

        $localizationReads = collect(DB::getQueryLog())
            ->filter(function (array $query): bool {
                $sql = strtolower($query['query']);

                return str_starts_with($sql, 'select')
                    && str_contains($sql, 'product_localizations');
            })
            ->values();
        DB::disableQueryLog();

        $this->assertCount(1, $localizationReads);
        $this->assertSame(
            'Imported EN',
            $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('title'),
        );
    }

    public function test_translated_description_merge_and_overwrite_preserve_the_sibling_title(): void
    {
        $product = Product::factory()
            ->withTitles('Japanese Title', 'Existing English Title')
            ->withEnglishDescription('Local English Description')
            ->create(['id' => 'RJ123459']);
        $review = $this->review();

        $mergeRun = LibraryTransferRun::create([
            'direction' => 'import',
            'status' => 'review',
            'settings' => [],
        ]);
        $mergeRecord = app(LibraryData::class)->work($product);
        $mergeRecord['descriptions']['en'] = 'Imported English Description';
        $review->stage($mergeRun, 'works', $mergeRecord, []);
        $mergeItem = $mergeRun->items()->where('metadata->field', 'localization:en:description')->firstOrFail();
        $mergeItem->update(['decision' => 'merge']);

        $review->applyWorkItems(collect([$mergeItem->fresh()]));

        $product = $product->fresh();
        $this->assertSame(
            'Local English Description',
            $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('description'),
        );
        $this->assertSame(
            'Existing English Title',
            $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('title'),
        );

        $overwriteRun = LibraryTransferRun::create([
            'direction' => 'import',
            'status' => 'review',
            'settings' => [],
        ]);
        $overwriteRecord = app(LibraryData::class)->work($product);
        $overwriteRecord['descriptions']['en'] = 'Imported English Description';
        $review->stage($overwriteRun, 'works', $overwriteRecord, []);
        $overwriteItem = $overwriteRun->items()->where('metadata->field', 'localization:en:description')->firstOrFail();
        $overwriteItem->update(['decision' => 'overwrite']);

        $review->applyWorkItems(collect([$overwriteItem->fresh()]));

        $product = $product->fresh();
        $this->assertSame(
            'Imported English Description',
            $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('description'),
        );
        $this->assertSame(
            'Existing English Title',
            $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('title'),
        );
    }

    public function test_title_review_rejects_a_localized_description_field_before_writing(): void
    {
        $product = Product::factory()
            ->withTitles('Stored JP title', 'Stored EN title')
            ->withEnglishDescription('Stored EN description')
            ->create([
                'id' => 'RJ123460',
                'description' => 'Stored JP description',
            ]);
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $item = $this->review()->item(
            $run,
            'works',
            'titles',
            $product->id,
            'Stored EN title',
            'Should not become a description',
            ['field' => 'localization:en:description'],
        );
        $item->update(['decision' => LibraryImportDecision::Overwrite]);

        $this->review()->applyWorkItems(collect([$item->fresh()]));

        $product->refresh();
        $this->assertSame(LibraryImportItemStatus::Failed, $item->fresh()->status);
        $this->assertSame('transfer.review.invalid_localized_field', $item->fresh()->error);
        $this->assertSame('Stored EN title', $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('title'));
        $this->assertSame('Stored EN description', $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('description'));
    }

    public function test_description_review_rejects_a_japanese_title_field_before_writing(): void
    {
        $product = Product::factory()->create([
            'id' => 'RJ123461',
            'work_name' => 'Stored JP title',
            'description' => 'Stored JP description',
        ]);
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $item = $this->review()->item(
            $run,
            'works',
            'descriptions',
            $product->id,
            'Stored JP description',
            'Should not become a title',
            ['field' => 'work_name'],
        );
        $item->update(['decision' => LibraryImportDecision::Overwrite]);

        $this->review()->applyWorkItems(collect([$item->fresh()]));

        $product->refresh();
        $this->assertSame(LibraryImportItemStatus::Failed, $item->fresh()->status);
        $this->assertSame('transfer.review.invalid_localized_field', $item->fresh()->error);
        $this->assertSame('Stored JP title', $product->work_name);
        $this->assertSame('Stored JP description', $product->description);
    }

    public function test_localized_review_pagination_counts_works_instead_of_language_rows(): void
    {
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $review = $this->review();

        for ($index = 1; $index <= 60; $index++) {
            $key = sprintf('RJ%06d', $index);
            $review->item($run, 'works', 'titles', $key, 'Current JP', 'Imported JP', [
                'field' => 'work_name',
                'title' => $key,
            ]);
            $review->item($run, 'works', 'titles', $key, 'Current EN', 'Imported EN', [
                'field' => 'localization:en:title',
                'title' => $key,
            ]);
        }

        Livewire::test(OptionsTransferRun::class, ['run' => $run])
            ->call('tab', 'works', 'titles')
            ->assertViewHas('pagination', fn($pagination): bool => $pagination->total() === 60 && $pagination->lastPage() === 1)
            ->assertViewHas('items', fn($items): bool => $items->count() === 120)
            ->assertViewHas('reviewGroups', fn(array $groups): bool => count($groups) === 60)
            ->assertSee('Showing 1-60 of 60');
    }

    public function test_localized_review_pagination_keeps_every_locale_for_the_work_on_page_two(): void
    {
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $review = $this->review();

        for ($index = 1; $index <= 101; $index++) {
            $key = sprintf('RJ%06d', $index);
            $review->item($run, 'works', 'titles', $key, 'Current JP', 'Imported JP', [
                'field' => 'work_name',
                'title' => $key,
            ]);
            $review->item($run, 'works', 'titles', $key, 'Current EN', 'Imported EN', [
                'field' => 'localization:en:title',
                'title' => $key,
            ]);
        }

        Livewire::test(OptionsTransferRun::class, ['run' => $run])
            ->call('tab', 'works', 'titles')
            ->assertViewHas('pagination', fn($pagination): bool => $pagination->total() === 101 && $pagination->currentPage() === 1)
            ->assertViewHas('items', fn($items): bool => $items->count() === 200)
            ->assertSee('Showing 1-100 of 101')
            ->call('nextPage')
            ->assertViewHas('pagination', fn($pagination): bool => $pagination->currentPage() === 2 && $pagination->total() === 101)
            ->assertViewHas('items', fn($items): bool => $items->count() === 2)
            ->assertSee('Showing 101-101 of 101')
            ->assertViewHas('reviewGroups', function (array $groups): bool {
                if (count($groups) !== 1) {
                    return false;
                }

                return $groups[0]['japanese'] !== null
                    && count($groups[0]['localized']) === 1
                    && $groups[0]['localized'][0]['locale'] === DlsiteLanguage::English->value;
            });
    }

    public function test_tag_preview_diff_normalizes_case_skips_blank_and_preserves_zero_and_duplicate_display_values(): void
    {
        $run = LibraryTransferRun::create([
            'direction' => 'import',
            'status' => 'review',
            'settings' => [],
        ]);
        $this->review()->item(
            $run,
            'works',
            'tags',
            'RJ123459',
            ['Case Shared', 'Current only', '0', 'Duplicate Current', 'duplicate current', '   '],
            ['case shared', 'Added', '0', 'Duplicate Incoming', 'duplicate incoming', ''],
            [
                'domain' => 'tags',
                'bucket' => DlsiteLanguage::Japanese->value,
                'title' => 'RJ123459',
            ],
        );

        Livewire::test(OptionsTransferRun::class, ['run' => $run])
            ->call('tab', 'works', 'tags')
            ->assertViewHas('reviewGroups', function (array $groups): bool {
                $japanese = $groups[0]['japanese'] ?? null;
                if (! is_array($japanese)) {
                    return false;
                }

                return collect($japanese['added'] ?? [])->pluck('value')->all() === ['Added', 'duplicate incoming']
                    && collect($japanese['current_only'] ?? [])->pluck('value')->all() === ['Current only', 'duplicate current'];
            });
    }

    public function test_fetched_tag_import_decisions_apply_independently_per_locale(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123460']);
        $oldJapanese = Genre::resolveByTitle('Old Japanese fetched');
        $oldEnglish = Genre::resolveByTitle('Old English fetched');
        $zero = Genre::resolveByTitle('0');
        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::Japanese->value => [$oldJapanese->id, $zero->id],
            DlsiteLanguage::English->value => [$oldEnglish->id],
        ], []);

        $record = app(LibraryData::class)->work($product);
        $record['tags'] = [
            DlsiteLanguage::Japanese->value => ['Imported Japanese fetched', '0'],
            DlsiteLanguage::English->value => ['Imported English fetched'],
        ];

        $run = LibraryTransferRun::create([
            'direction' => 'import',
            'status' => 'review',
            'settings' => [],
        ]);
        $review = $this->review();
        $review->stage($run, 'works', $record, []);

        $tagItemIds = $run->items()->where('category', 'tags')->orderBy('id')->pluck('id')->all();

        $review->stage($run, 'works', $record, []);
        $tagItems = $run->items()
            ->where('category', 'tags')
            ->orderBy('id')
            ->get();
        $this->assertSame($tagItemIds, $tagItems->modelKeys());
        $this->assertEqualsCanonicalizing(array_keys($record['tags']), $tagItems->pluck('metadata.bucket')->all());
        $tagItems = $tagItems->keyBy('metadata.bucket');

        Livewire::test(OptionsTransferRun::class, ['run' => $run->fresh()])
            ->call('tab', 'works', 'tags')
            ->assertSee(DlsiteLanguage::Japanese->label())
            ->assertSee(DlsiteLanguage::English->label())
            ->assertSee('Added from archive')
            ->assertSee('Current-only')
            ->assertSee('Old Japanese fetched')
            ->assertSee('Imported Japanese fetched')
            ->assertSee('Old English fetched')
            ->assertSee('Imported English fetched')
            ->assertViewHas('reviewGroups', function (array $groups): bool {
                $japanese = $groups[0]['japanese'] ?? null;
                if (! is_array($japanese)) {
                    return false;
                }

                $added = collect($japanese['added'] ?? [])->pluck('value')->all();
                $currentOnly = collect($japanese['current_only'] ?? [])->pluck('value')->all();

                return ! in_array('0', $added, true)
                    && ! in_array('0', $currentOnly, true);
            });

        foreach (
            [
                'ja' => ['アーカイブから追加', '現在のみ', '1言語'],
                'zh_TW' => ['從封存檔新增', '僅目前資料', '1 種語言'],
            ] as $locale => [$addedLabel, $currentOnlyLabel, $languageCount]
        ) {
            Option::setUiLanguage($locale);
            app()->setLocale($locale);

            Livewire::test(OptionsTransferRun::class, ['run' => $run->fresh()])
                ->call('tab', 'works', 'tags')
                ->assertSee($addedLabel)
                ->assertSee($currentOnlyLabel)
                ->assertSee($languageCount)
                ->assertSee('Imported English fetched');
        }

        Option::setUiLanguage('en');
        app()->setLocale('en');

        $japaneseItem = $tagItems->get(DlsiteLanguage::Japanese->value);
        $englishItem = $tagItems->get(DlsiteLanguage::English->value);
        $this->assertNotNull($japaneseItem);
        $this->assertNotNull($englishItem);

        $japaneseItem->update(['decision' => LibraryImportDecision::Ignore]);
        $englishItem->update(['decision' => LibraryImportDecision::Overwrite]);

        $review->applyWorkItems(collect([$japaneseItem->fresh(), $englishItem->fresh()]));

        $product->refresh();
        $this->assertEqualsCanonicalizing(
            ['Old Japanese fetched', '0'],
            $product->fetchedGenresForLanguage(DlsiteLanguage::Japanese)->pluck('title')->all(),
        );
        $this->assertSame(
            ['Imported English fetched'],
            $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('title')->all(),
        );
        $this->assertSame(LibraryImportItemStatus::Ignored, $japaneseItem->fresh()->status);
        $this->assertSame(LibraryImportItemStatus::Applied, $englishItem->fresh()->status);
    }

    public function test_work_review_uses_refetch_tabs_and_separate_dlsite_list_fields(): void
    {
        Product::factory()->create(['id' => 'RJ123456']);
        $this->saveImage('Works/RJ123456/cover.jpg');
        $run = $this->imported($this->exported(['works', 'images']));
        $expectedCategories = [
            'titles',
            'descriptions',
            'series',
            'age',
            'site_id',
            'product_format',
            'announce_date',
            'circle',
            'publisher',
            'brand',
            'maker',
            'scenario',
            'voice_actor',
            'illustration',
            'author',
            'tags',
            'cover',
            'sample_images',
            'notes',
            'score',
            'dlsite_rating',
            'progress',
            'start_date',
            'end_date',
            'num_re_listen_times',
            're_listen_value',
            'priority',
            'custom_tags',
        ];
        $actualCategories = $run->items()->where('section', 'works')->distinct()->pluck('category')->all();

        $this->assertEqualsCanonicalizing($expectedCategories, $actualCategories);
        $this->get(route('options.transfers.show', $run))
            ->assertOk()
            ->assertSeeInOrder(array_map(
                fn(string $category): string => 'id="transfer-category-tab-works-' . $category . '"',
                $expectedCategories,
            ), false);

        $component = Livewire::test(OptionsTransferRun::class, ['run' => $run]);
        foreach (['num_re_listen_times', 're_listen_value'] as $category) {
            $component->call('tab', 'works', $category)
                ->assertSet('section', 'works')
                ->assertSet('category', $category)
                ->assertViewHas('items', fn($items): bool => $items instanceof \Illuminate\Support\Collection
                    && $items->isNotEmpty()
                    && $items->every(fn($item): bool => $item->section === 'works' && $item->category === $category));
        }
    }

    public function test_applying_one_contributor_tab_preserves_other_roles(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456']);
        $contributors = app(ProductContributorSync::class);
        $contributors->sync($product, [
            'scenario' => ['Archive Scenario'],
            'voice_actor' => ['Archive Voice'],
        ]);
        $export = $this->exported();
        $contributors->sync($product, [
            'scenario' => ['Local Scenario'],
            'voice_actor' => ['Local Voice'],
        ]);
        $run = $this->imported($export);
        $run->items()->where('category', 'scenario')->update(['decision' => 'overwrite']);

        $this->service()->action($run, LibraryTransferAction::Apply, 'works', 'scenario');
        $this->service()->apply($run->fresh());
        $saved = $contributors->namesByRole($product->fresh());

        $this->assertSame(['Archive Scenario'], $saved['scenario']);
        $this->assertSame(['Local Voice'], $saved['voice_actor']);
    }

    public function test_partial_contributor_document_preserves_omitted_roles_and_can_clear_explicit_roles(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456']);
        $contributors = app(ProductContributorSync::class);
        $original = [
            'circle' => ['Local Circle'],
            'scenario' => ['Local Scenario'],
            'voice_actor' => ['Local Voice'],
            'illustration' => ['Local Illustrator'],
            'author' => ['Local Author'],
        ];
        $contributors->sync($product, $original);
        foreach ([['Incoming Voice'], []] as $voices) {
            $export = $this->exported();
            $this->rewriteWorkData($export->parts()->first(), fn() => [
                'locales' => [
                    'ja' => ['product_id' => $product->id, 'work_name' => $product->work_name, 'voice_actor' => $voices],
                    'en' => [],
                ],
            ]);
            $run = $this->imported($export);
            $this->assertSame(['voice_actor'], $run->items()->whereIn('category', array_keys($original))->pluck('category')->all());
            $this->apply($run);
            $saved = $contributors->namesByRole($product->fresh());
            foreach (array_replace($original, ['voice_actor' => $voices]) as $role => $names) {
                $this->assertSame($names, $saved[$role] ?? []);
            }
        }
    }

    public function test_english_only_canonical_metadata_is_ignored_in_partial_work_documents(): void
    {
        $product = Product::factory()->create([
            'id' => 'RJ123456',
            'work_name' => 'Local Title',
            'site_id' => 'home',
            'maker_id' => 'RG123',
            'publisher' => 'Local Publisher',
            'brand' => 'Local Brand',
            'series' => 'Local Series',
            'age_category' => 'R18',
            'product_format' => ['SND'],
            'announce_date' => '2026-09-01 00:00:00',
        ]);
        app(ProductContributorSync::class)->sync($product, [
            'circle' => ['Local Circle'],
            'voice_actor' => ['Local Voice'],
        ]);

        $export = $this->exported();
        $this->rewriteWorkData($export->parts()->firstOrFail(), fn() => [
            'locales' => [
                'ja' => [
                    'product_id' => $product->id,
                    'work_name' => $product->work_name,
                ],
                'en' => [
                    'site_id' => 'maniax',
                    'maker_id' => 'RG999',
                    'publisher' => 'English Publisher',
                    'brand' => 'English Brand',
                    'title_name' => 'English Series',
                    'age_category' => ['_value_' => 1, '_name_' => 'ALL_AGES'],
                    'product_format' => ['INVALID'],
                    'announce_date' => [],
                    'circle' => 'English Circle',
                    'voice_actor' => ['English Voice'],
                ],
            ],
        ]);

        $run = $this->imported($export);

        $this->assertSame(0, $run->items()->where('status', 'unavailable')->count());
        $this->assertSame([], $run->items()->whereIn('category', [
            'site_id',
            'maker',
            'publisher',
            'brand',
            'series',
            'age',
            'product_format',
            'announce_date',
            'circle',
            'voice_actor',
        ])->pluck('category')->all());
    }

    public function test_relationship_choices_are_individual_but_cycle_failure_is_atomic(): void
    {
        $a = Genre::resolveByTitle('A');
        $b = Genre::resolveByTitle('B');
        $c = Genre::resolveByTitle('C');
        $run = $this->service()->startImport();
        $run->update(['status' => 'review']);
        $this->review()->stageRelationships($run, ['a', 'b', 'c'], [['a', 'b'], ['b', 'a'], ['a', 'c']]);
        $this->assertSame(3, $run->items()->where('category', 'relationships')->count());
        $this->apply($run);
        $this->assertSame(3, $run->items()->where('status', 'failed')->count());
        $this->assertSame(0, DB::table('genre_relations')->count());
        $this->service()->action($run->fresh(), LibraryTransferAction::Refresh);
        $selected = $run->items()->where('entity_key', 'a → b')->first();
        $selected->update(['decision' => 'overwrite', 'decision_override' => true]);
        $this->service()->action($run->fresh(), LibraryTransferAction::Apply, 'tag-library', 'relationships');
        $this->service()->apply($run->fresh());
        $this->assertDatabaseHas('genre_relations', ['parent_genre_id' => $a->id, 'child_genre_id' => $b->id]);
        $this->assertDatabaseMissing('genre_relations', ['parent_genre_id' => $a->id, 'child_genre_id' => $c->id]);
    }

    public function test_relationship_scope_conflict_refresh_adds_new_removal_choices(): void
    {
        $a = Genre::resolveByTitle('A');
        $b = Genre::resolveByTitle('B');
        $c = Genre::resolveByTitle('C');
        $run = $this->service()->startImport();
        $run->update(['status' => 'review']);
        $this->review()->stageRelationships($run, ['a', 'b'], [['a', 'b']]);
        $b->children()->attach($c->id);
        $this->apply($run);
        $this->assertSame(LibraryImportItemStatus::Conflict, $run->items()->first()->status);
        $this->assertDatabaseMissing('genre_relations', ['parent_genre_id' => $a->id, 'child_genre_id' => $b->id]);
        $this->service()->action($run->fresh(), LibraryTransferAction::Refresh);
        $this->assertSame(2, $run->items()->where('category', 'relationships')->count());
        $this->assertFalse($run->items()->where('decision', '<>', 'ignore')->exists());
        $this->assertFalse($run->items()->where('entity_key', 'b → c')->first()->incoming);
    }

    public function test_real_tag_library_titles_are_verbatim_while_the_collection_label_is_localized(): void
    {
        GenreGroup::create(['title' => 'Group order and missing groups', 'description' => 'Imported']);
        Genre::create(['title' => 'Errors', 'description' => 'Imported']);
        $export = $this->exported(['tag-library']);
        GenreGroup::first()->update(['description' => 'Local']);
        Genre::where('title', 'Errors')->firstOrFail()->update(['description' => 'Local']);
        $run = $this->imported($export);
        $this->assertSame(2, $run->items()->where('category', 'groups')->count());
        Option::setUiLanguage('ja');
        app()->setLocale('ja');
        Livewire::test(OptionsTransferRun::class, ['run' => $run->fresh()])
            ->call('tab', 'tag-library', 'groups')
            ->assertSee('>Group order and missing groups</strong>', false)
            ->assertSee('>グループ順序と不足しているグループ</strong>', false)
            ->call('tab', 'tag-library', 'tags')
            ->assertSee('>Errors</strong>', false);
        $this->apply($run);
        $this->assertSame(0, $run->items()->where('status', 'conflict')->count());
        $this->assertSame('Imported', GenreGroup::first()->description);
        $this->assertSame('Imported', Genre::where('title', 'Errors')->firstOrFail()->description);
    }

    public function test_later_options_apply_never_restores_already_finalized_work_timestamps(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456', 'created_at' => '2020-01-01', 'updated_at' => '2021-01-01']);
        $run = $this->imported($this->exported(['works', 'options']));
        $run->items()->where('section', 'works')->update(['decision' => 'overwrite']);
        $this->service()->action($run->fresh(), LibraryTransferAction::Apply, 'works');
        $this->service()->apply($run->fresh());
        $this->assertSame('2021-01-01', $product->fresh()->updated_at->toDateString());
        $this->travel(1)->hours();
        $product->refresh()->update(['notes' => 'New local edit']);
        $localTime = $product->fresh()->updated_at;
        $run->items()->where('section', 'options')->update(['decision' => 'overwrite']);
        $this->service()->action($run->fresh(), LibraryTransferAction::Apply, 'options');
        $this->service()->apply($run->fresh());
        $this->assertTrue($localTime->equalTo($product->fresh()->updated_at));
        $this->travelBack();
    }

    public function test_image_recovery_restores_uncommitted_replacement_and_keeps_committed_replacement(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456', 'work_image' => 'storage/Works/RJ123456/cover.png']);
        $run = $this->service()->startImport();
        $item = $this->review()->item($run, 'works', 'cover', $product->id, null, null);
        foreach ([false, true] as $committed) {
            $token = bin2hex(random_bytes(16));
            $destination = 'Works/RJ123456/cover.png';
            $backup = 'ImagePromotions/' . $token . '/' . $destination;
            Storage::disk('local')->put($backup, 'old image');
            Storage::disk('public')->put($destination, 'new image');
            Storage::disk('local')->put('ImagePromotions/active.json', json_encode([
                'token' => $token,
                'owner' => 'import',
                'id' => $item->id,
                'entries' => [['destination' => $destination, 'backup' => $backup]],
                'products' => [$product->id],
            ], JSON_THROW_ON_ERROR));
            $item->update(['result' => $committed ? ['_image_promotion' => $token] : []]);
            app(LibraryMutationLock::class)->run(fn() => app(ProductImagePromotion::class)->recover());
            $this->assertSame($committed ? 'new image' : 'old image', Storage::disk('public')->get($destination));
            $this->assertFalse(Storage::disk('local')->exists('ImagePromotions/active.json'));
        }
    }

    public function test_failed_image_recovery_blocks_mutation_and_retains_journal(): void
    {
        $token = bin2hex(random_bytes(16));
        $destination = 'Works/RJ123456/cover.png';
        Storage::disk('local')->put('ImagePromotions/active.json', json_encode([
            'token' => $token,
            'owner' => 'import',
            'id' => 0,
            'products' => ['RJ123456'],
            'entries' => [['destination' => $destination, 'backup' => 'ImagePromotions/' . $token . '/' . $destination]],
        ], JSON_THROW_ON_ERROR));
        $mutated = false;
        try {
            app(LibraryMutationLock::class)->run(function () use (&$mutated): void {
                app(ProductImagePromotion::class)->recover();
                $mutated = true;
            });
            $this->fail('Recovery must block unsafe mutation.');
        } catch (RuntimeException $exception) {
            $this->assertSame('image.promotion.read_staged_failed', $exception->getMessage());
        }
        $this->assertFalse($mutated);
        $this->assertTrue(Storage::disk('local')->exists('ImagePromotions/active.json'));
    }

    public function test_data_only_continuation_skips_even_invalid_work_image_references(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123456', 'work_image' => 'storage/Works/RJ123456/cover.png']);
        $hash = $this->saveImage('Works/RJ123456/cover.png');
        $export = $this->exported(['works', 'images']);
        $data = $export->parts()->where('kind', 'data')->firstOrFail();
        $this->rewriteWorkData($data, function ($work) {
            $work['dlsite_list']['cover'] = 'invalid image inventory';
            $work['dlsite_list']['sample_images'] = ['files' => [['path' => ['invalid path']]]];

            return $work;
        });
        $run = $this->service()->startImport();
        $part = $this->service()->upload($run, new UploadedFile(Storage::disk('local')->path($data->path), $data->filename, null, null, true));
        $this->service()->inspect($run->fresh(), $part->id);
        $this->service()->action($run->fresh(), LibraryTransferAction::WithoutImages);
        $this->service()->analyze($run->fresh());
        $this->assertSame(LibraryTransferRunStatus::Review, $run->fresh()->status);
        $this->assertFalse($run->items()->where('status', 'unavailable')->exists());
        $this->apply($run);
        $this->assertSame($hash, hash_file('sha256', Storage::disk('public')->path('Works/RJ123456/cover.png')));
    }

    public function test_apply_tab_does_not_apply_or_ignore_relationships_from_another_tab(): void
    {
        Product::factory()->create(['id' => 'RJ123456']);
        $a = Genre::resolveByTitle('A');
        $b = Genre::resolveByTitle('B');
        $run = $this->imported($this->exported());
        $this->review()->stageRelationships($run, ['a', 'b'], [['a', 'b']]);
        $edge = $run->items()->where('category', 'relationships')->firstOrFail();
        $edge->update(['decision' => 'overwrite']);
        $run->items()->where('category', 'titles')->update(['decision' => 'overwrite']);
        $this->service()->action($run->fresh(), LibraryTransferAction::Apply, 'works', 'titles');
        while ($run->fresh()->status === LibraryTransferRunStatus::Applying) {
            $this->service()->apply($run->fresh());
        }
        $this->assertSame(LibraryImportItemStatus::Pending, $edge->fresh()->status);
        $this->assertDatabaseMissing('genre_relations', ['parent_genre_id' => $a->id, 'child_genre_id' => $b->id]);
        $this->service()->action($run->fresh(), LibraryTransferAction::Apply, 'tag-library', 'relationships');
        $this->service()->apply($run->fresh());
        $this->assertSame(LibraryImportItemStatus::Applied, $edge->fresh()->status);
        $this->assertDatabaseHas('genre_relations', ['parent_genre_id' => $a->id, 'child_genre_id' => $b->id]);
    }

    public function test_malformed_option_layout_is_quarantined_instead_of_crashing_analysis(): void
    {
        $export = $this->exported(['options']);
        $this->rewriteData($export->parts()->firstOrFail(), fn($records) => [
            ['key' => Option::INDEX_FIELD_LAYOUT, 'value' => [['field' => ['invalid']]]],
            ['key' => Option::UI_LANGUAGE, 'value' => 'en'],
        ]);
        $run = $this->imported($export);
        $this->assertSame(LibraryTransferRunStatus::Review, $run->status);
        $this->assertSame(LibraryImportItemStatus::Unavailable, $run->items()->where('entity_key', Option::INDEX_FIELD_LAYOUT)->firstOrFail()->status);
        $this->assertSame(LibraryImportItemStatus::Pending, $run->items()->where('entity_key', Option::UI_LANGUAGE)->firstOrFail()->status);
    }

    public function test_completed_import_review_is_visible_but_permanently_read_only(): void
    {
        $run = LibraryTransferRun::create([
            'direction' => 'import',
            'status' => 'completed',
            'settings' => [],
        ]);
        $item = $this->review()->item($run, 'options', 'options', Option::INDEX_PER_PAGE, 100, 50);
        $item->update(['status' => 'applied', 'decision' => 'overwrite']);

        Livewire::test(OptionsTransferRun::class, ['run' => $run])
            ->assertSee('Review changes')
            ->assertSee('Current')
            ->assertSee('Imported')
            ->assertDontSee('Tab choice')
            ->assertDontSee('Apply Tab')
            ->assertDontSee('Apply All')
            ->assertDontSee('Refresh conflicts')
            ->call('decide', $item->id, 'ignore')
            ->assertHasErrors('transfer');

        $this->assertSame(LibraryImportDecision::Overwrite, $item->fresh()->decision);
        $this->expectExceptionMessage('transfer.state.action_unavailable');
        $this->service()->action($run->fresh(), LibraryTransferAction::Apply);
    }

    public function test_parent_relationship_identity_does_not_depend_on_ambiguous_display_label(): void
    {
        foreach (['A → B', 'C', 'A', 'B → C'] as $title) {
            Genre::resolveByTitle($title);
        }
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);

        $this->review()->stageRelationships($run, ['a → b', 'c', 'a', 'b → c'], [
            ['a → b', 'c'],
            ['a', 'b → c'],
        ]);

        $items = $run->items()->where('category', 'relationships')->get();
        $this->assertCount(2, $items);
        $this->assertSame(1, $items->pluck('entity_key')->unique()->count());
        $this->assertSame(2, $items->pluck('identity_hash')->unique()->count());
    }

    public function test_bucketed_tag_current_read_only_loads_the_reviewed_bucket(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123497']);
        app(ProductGenreSync::class)->sync($product, [
            'ja' => Genre::resolveIdsFromTitles(['Japanese Existing']),
            'en' => Genre::resolveIdsFromTitles(['English Existing']),
        ], Genre::resolveIdsFromTitles(['Custom Existing']));
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $item = $this->review()->item(
            $run,
            'works',
            'tags',
            $product->id,
            ['English Existing'],
            ['English Incoming'],
            ['domain' => 'tags', 'bucket' => 'en'],
        );

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame(['English Existing'], $this->review()->current($item, $product->fresh()));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $bindings = collect($queries)->flatMap(fn(array $query): array => $query['bindings'] ?? [])->all();
        $this->assertContains(Genre::PIVOT_SOURCE_FETCHED, $bindings);
        $this->assertContains(DlsiteLanguage::English->value, $bindings);
        $this->assertNotContains(DlsiteLanguage::Japanese->value, $bindings);
        $this->assertNotContains(Genre::PIVOT_SOURCE_CUSTOM, $bindings);
    }

    public function test_bucketed_tag_overwrite_apply_does_not_pre_read_the_reviewed_tag_titles(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123495']);
        app(ProductGenreSync::class)->sync($product, [
            'ja' => Genre::resolveIdsFromTitles(['Japanese Existing']),
            'en' => Genre::resolveIdsFromTitles(['English Existing']),
        ], Genre::resolveIdsFromTitles(['Custom Existing']));
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $review = $this->review();
        $item = $review->item(
            $run,
            'works',
            'tags',
            $product->id,
            ['English Existing'],
            ['English Incoming'],
            ['domain' => 'tags', 'bucket' => 'en'],
        );
        $item->update(['decision' => LibraryImportDecision::Overwrite]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $method = new \ReflectionMethod(ImportReview::class, 'applyWork');
        $method->invoke($review, $item->fresh(), $product->fresh());
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $reviewedBucketReads = collect($queries)->filter(function (array $query): bool {
            $sql = strtolower($query['query']);
            $bindings = array_map('strval', $query['bindings'] ?? []);

            return str_starts_with($sql, 'select')
                && str_contains($sql, 'genre_product_languages')
                && in_array(DlsiteLanguage::English->value, $bindings, true);
        });

        $this->assertCount(0, $reviewedBucketReads);
        $this->assertSame(
            ['English Incoming'],
            $product->fresh()->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all(),
        );
        $this->assertSame(
            ['Japanese Existing'],
            $product->fresh()->fetchedGenresForLanguage(DlsiteLanguage::Japanese)->pluck('genres.title')->all(),
        );
        $this->assertSame(['Custom Existing'], $product->fresh()->customGenres()->pluck('genres.title')->all());
    }

    public function test_bucketed_tag_stale_change_conflicts_before_apply(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123498']);
        app(ProductGenreSync::class)->sync($product, [
            'ja' => [],
            'en' => Genre::resolveIdsFromTitles(['English Baseline']),
        ], []);
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $item = $this->review()->item(
            $run,
            'works',
            'tags',
            $product->id,
            ['English Baseline'],
            ['English Incoming'],
            ['domain' => 'tags', 'bucket' => 'en'],
        );
        app(ProductGenreSync::class)->syncEditableTagBuckets(
            $product,
            DlsiteLanguage::English,
            Genre::resolveIdsFromTitles(['English Changed After Review']),
            null,
        );
        $item->update(['decision' => LibraryImportDecision::Overwrite]);

        $this->review()->applyWorkItems(collect([$item->fresh()]));

        $this->assertSame(LibraryImportItemStatus::Conflict, $item->fresh()->status);
        $this->assertSame(
            ['English Changed After Review'],
            $product->fresh()->fetchedGenresForLanguage('en')->pluck('genres.title')->all(),
        );
    }

    public function test_bucket_merge_reads_fresh_state_after_an_aggregate_tag_row_and_aggregate_rows_remain_supported(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123496']);
        app(ProductGenreSync::class)->sync($product, [
            'ja' => Genre::resolveIdsFromTitles(['Japanese Existing']),
            'en' => Genre::resolveIdsFromTitles(['English Existing']),
        ], Genre::resolveIdsFromTitles(['Custom Existing']));
        $run = LibraryTransferRun::create(['direction' => 'import', 'status' => 'review', 'settings' => []]);
        $review = $this->review();
        $current = app(LibraryData::class)->category($product, 'tags');
        $aggregate = $review->item(
            $run,
            'works',
            'tags',
            $product->id,
            Arr::only($current, ['en']),
            ['en' => ['Aggregate English']],
            ['domain' => 'tags'],
        );
        $bucket = $review->item(
            $run,
            'works',
            'tags',
            $product->id,
            ['English Existing'],
            ['Bucket English'],
            ['domain' => 'tags', 'bucket' => 'en'],
        );
        $custom = $review->item(
            $run,
            'works',
            'custom_tags',
            $product->id,
            ['Custom Existing'],
            ['Custom Incoming'],
            ['domain' => 'tags', 'bucket' => 'custom'],
        );
        $aggregate->update(['decision' => LibraryImportDecision::Overwrite]);
        $bucket->update(['decision' => LibraryImportDecision::Merge]);
        $custom->update(['decision' => LibraryImportDecision::Overwrite]);

        $review->applyWorkItems(collect([$aggregate->fresh(), $bucket->fresh(), $custom->fresh()]));

        $this->assertSame(
            ['Aggregate English', 'Bucket English'],
            $product->fresh()->fetchedGenresForLanguage('en')->pluck('genres.title')->all(),
        );
        $this->assertSame(
            ['Japanese Existing'],
            $product->fresh()->fetchedGenresForLanguage('ja')->pluck('genres.title')->all(),
        );
        $this->assertSame(['Custom Incoming'], $product->fresh()->customGenres()->pluck('genres.title')->all());
        $this->assertSame(LibraryImportItemStatus::Applied, $aggregate->fresh()->status);
        $this->assertSame(LibraryImportItemStatus::Applied, $bucket->fresh()->status);
        $this->assertSame(LibraryImportItemStatus::Applied, $custom->fresh()->status);
    }

    public function test_existing_work_tag_import_updates_only_the_reviewed_bucket_and_preserves_unregistered_locales(): void
    {
        $product = Product::factory()->create(['id' => 'RJ123499']);
        $japanese = Genre::resolveByTitle('Japanese Existing');
        $english = Genre::resolveByTitle('English Existing');
        $shared = Genre::resolveByTitle('Shared across locales');
        $unregistered = Genre::resolveByTitle('Unregistered locale tag');
        $custom = Genre::resolveByTitle('Custom Existing');
        app(ProductGenreSync::class)->sync($product, [
            'ja' => [$japanese->id],
            'en' => [$english->id, $shared->id],
            'x-test' => [$unregistered->id, $shared->id],
        ], [$custom->id]);

        $applyBucket = function (string $category, string $bucket, array $incoming, LibraryImportDecision $decision) use ($product): void {
            $run = LibraryTransferRun::create([
                'direction' => 'import',
                'status' => 'review',
                'settings' => [],
            ]);
            $current = app(LibraryData::class)->category($product->fresh(), 'tags');
            $item = $this->review()->item(
                $run,
                'works',
                $category,
                $product->id,
                $current[$bucket] ?? [],
                $incoming,
                ['domain' => 'tags', 'bucket' => $bucket],
            );
            $item->update(['decision' => $decision]);

            $this->review()->applyWorkItems(collect([$item->fresh()]));
            $this->assertSame(LibraryImportItemStatus::Applied, $item->fresh()->status);
        };

        $applyBucket('custom_tags', 'custom', ['0'], LibraryImportDecision::Overwrite);
        $this->assertSame(['0'], $product->fresh()->customGenres()->pluck('genres.title')->all());
        $this->assertEqualsCanonicalizing(
            ['Shared across locales', 'Unregistered locale tag'],
            $product->fresh()->fetchedGenresForLanguage('x-test')->pluck('genres.title')->all(),
        );

        $applyBucket('tags', 'en', ['English Added'], LibraryImportDecision::Merge);
        $this->assertEqualsCanonicalizing(
            ['English Existing', 'Shared across locales', 'English Added'],
            $product->fresh()->fetchedGenresForLanguage('en')->pluck('genres.title')->all(),
        );
        $this->assertEqualsCanonicalizing(
            ['Shared across locales', 'Unregistered locale tag'],
            $product->fresh()->fetchedGenresForLanguage('x-test')->pluck('genres.title')->all(),
        );

        $applyBucket('tags', 'en', [], LibraryImportDecision::Overwrite);
        $this->assertSame([], $product->fresh()->fetchedGenresForLanguage('en')->pluck('genres.title')->all());
        $this->assertEqualsCanonicalizing(
            ['Shared across locales', 'Unregistered locale tag'],
            $product->fresh()->fetchedGenresForLanguage('x-test')->pluck('genres.title')->all(),
        );
        $this->assertDatabaseHas('genres', ['title' => 'Shared across locales']);
    }

    public function test_switching_review_tabs_dispatches_scroll_event_matching_panel_aria_labelledby(): void
    {
        $run = LibraryTransferRun::create([
            'direction' => 'import',
            'status' => 'review',
            'settings' => [],
        ]);
        $this->review()->item($run, 'works', 'new_works', 'RJ999001', null, [
            'product_code' => 'RJ999001',
            'titles' => ['ja' => 'New Title'],
            'details' => ['series' => 'New Series'],
        ]);
        $this->review()->item($run, 'works', 'series', 'RJ999002', 'Old', 'New', ['title' => 'Work 2', 'field' => 'series']);
        $this->review()->item($run, 'options', 'options', Option::INDEX_PER_PAGE, 100, 50);

        Livewire::test(OptionsTransferRun::class, ['run' => $run])
            ->assertSee('aria-labelledby="new-work-tab-titles"', false)
            ->call('newWorkTab', 'series')
            ->assertDispatched('transfer-scroll-tab', targetId: 'new-work-tab-series')
            ->assertSee('aria-labelledby="new-work-tab-series"', false)
            ->call('tab', 'works', 'series')
            ->assertDispatched('transfer-scroll-tab', targetId: 'transfer-category-tab-works-series')
            ->assertSee('aria-labelledby="transfer-category-tab-works-series"', false)
            ->call('mainTab', 'options')
            ->assertDispatched('transfer-scroll-tab', targetId: 'transfer-main-tab-options')
            ->assertSee('aria-labelledby="transfer-main-tab-options"', false);
    }

    public function test_import_review_omits_empty_non_japanese_localized_metadata_regardless_of_fetch_languages(): void
    {
        Option::setDlsiteMetadataFetchLanguages([DlsiteLanguage::English]);

        $product = Product::factory()
            ->withTitles('Stored JP title', 'Stored EN title')
            ->withEnglishDescription(null)
            ->create(['description' => null]);
        $product->localizations()->create([
            'locale' => DlsiteLanguage::German->value,
            'title' => 'Stored DE title',
            'description' => 'Stored DE description',
        ]);
        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::English->value => Genre::resolveIdsFromTitles(['Stored EN tag']),
            DlsiteLanguage::German->value => Genre::resolveIdsFromTitles(['Stored DE tag']),
        ], []);

        $existingRecord = app(LibraryData::class)->work($product);
        $existingRecord['titles'][DlsiteLanguage::German->value] = null;
        $existingRecord['descriptions'][DlsiteLanguage::German->value] = null;
        $existingRecord['titles'][DlsiteLanguage::TraditionalChinese->value] = 'Imported ZH_TW title';
        $existingRecord['descriptions'][DlsiteLanguage::TraditionalChinese->value] = '0';
        $existingRecord['tags'][DlsiteLanguage::German->value] = [];
        $existingRecord['tags'][DlsiteLanguage::TraditionalChinese->value] = ['0'];

        $newWorkRecord = $existingRecord;
        $newWorkRecord['product_code'] = 'RJ999999';
        $newWorkRecord['titles'][DlsiteLanguage::Japanese->value] = 'New JP title';
        $newWorkRecord['titles'][DlsiteLanguage::English->value] = 'New EN title';
        $newWorkRecord['titles'][DlsiteLanguage::German->value] = null;
        $newWorkRecord['descriptions'][DlsiteLanguage::Japanese->value] = null;
        $newWorkRecord['descriptions'][DlsiteLanguage::English->value] = null;
        $newWorkRecord['descriptions'][DlsiteLanguage::TraditionalChinese->value] = 'New ZH_TW description';
        $newWorkRecord['tags'][DlsiteLanguage::Japanese->value] = [];
        $newWorkRecord['tags'][DlsiteLanguage::English->value] = ['New EN tag'];
        $newWorkRecord['tags'][DlsiteLanguage::TraditionalChinese->value] = ['New ZH_TW tag'];
        $newWorkRecord['tags'][DlsiteLanguage::German->value] = [];

        $run = LibraryTransferRun::create([
            'direction' => 'import',
            'status' => 'review',
            'settings' => [],
        ]);
        $this->review()->stage($run, 'works', $existingRecord, []);
        $this->review()->stage($run, 'works', $newWorkRecord, []);

        $titleFields = $run->items()
            ->where('section', 'works')
            ->where('category', 'titles')
            ->where('entity_key', $product->id)
            ->get()
            ->map(fn(LibraryImportItem $item): string => (string) ($item->metadata['field'] ?? ''))
            ->all();
        $descriptionFields = $run->items()
            ->where('section', 'works')
            ->where('category', 'descriptions')
            ->where('entity_key', $product->id)
            ->get()
            ->map(fn(LibraryImportItem $item): string => (string) ($item->metadata['field'] ?? ''))
            ->all();
        $tagBuckets = $run->items()
            ->where('section', 'works')
            ->where('category', 'tags')
            ->where('entity_key', $product->id)
            ->get()
            ->map(fn(LibraryImportItem $item): string => (string) ($item->metadata['bucket'] ?? ''))
            ->all();

        $this->assertEqualsCanonicalizing([
            'work_name',
            'localization:en:title',
            'localization:zh_TW:title',
            'localization:de:title',
        ], $titleFields);
        $this->assertEqualsCanonicalizing([
            'description',
            'localization:zh_TW:description',
            'localization:de:description',
        ], $descriptionFields);
        $this->assertEqualsCanonicalizing([
            'ja',
            'en',
            'zh_TW',
            'de',
        ], $tagBuckets);

        $newWorkItem = $run->items()
            ->where('section', 'works')
            ->where('category', 'new_works')
            ->where('entity_key', 'RJ999999')
            ->firstOrFail();

        $this->assertSame(
            ['ja', 'en', 'zh_TW'],
            array_column($newWorkItem->incoming_preview['new_work']['titles'], 'key'),
        );
        $this->assertSame(
            ['ja', 'zh_TW'],
            array_column($newWorkItem->incoming_preview['new_work']['descriptions'], 'key'),
        );
        $this->assertEqualsCanonicalizing(
            ['Japanese', 'English', 'Traditional Chinese'],
            array_keys($newWorkItem->incoming_preview['new_work']['tags'][0]['preview']['value']),
        );

        Livewire::test(OptionsTransferRun::class, ['run' => $run])
            ->call('tab', 'works', 'titles')
            ->assertSee('Japanese Title')
            ->assertSee('English')
            ->assertSee('Traditional Chinese')
            ->assertSee('German')
            ->assertDontSee('Korean')
            ->assertDontSee('French')
            ->assertDontSee('Vietnamese')
            ->call('tab', 'works', 'descriptions')
            ->assertSee('Japanese Description')
            ->assertSee('Traditional Chinese')
            ->assertSee('German')
            ->assertDontSee('English')
            ->assertDontSee('Korean')
            ->assertDontSee('Vietnamese')
            ->call('tab', 'works', 'tags')
            ->assertSee('Japanese')
            ->assertSee('English')
            ->assertSee('Traditional Chinese')
            ->assertSee('German')
            ->assertDontSee('Korean')
            ->assertDontSee('French')
            ->assertDontSee('Vietnamese');
    }
}
