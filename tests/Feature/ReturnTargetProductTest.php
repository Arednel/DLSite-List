<?php

namespace Tests\Feature;

use App\Enums\DlsiteLanguage;
use App\Enums\RatingScale;
use App\Enums\RatingVisualStyle;
use App\Enums\UiLanguage;
use App\Models\Genre;
use App\Models\Option;
use App\Models\Product;
use App\Support\ProductGenreSync;
use App\Support\ProductIndexFilters;
use App\Support\ProductIndexResults;
use App\Support\ReturnTarget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class ReturnTargetProductTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_for_product_locates_a_moved_work_in_one_random_order_lookup(bool $visibilityMayHaveChanged): void
    {
        foreach (range(1, 5) as $number) {
            Product::factory()->create([
                'id' => 'RJ' . str_pad((string) $number, 9, '0', STR_PAD_LEFT),
            ]);
        }

        $filters = ProductIndexFilters::fromQuery([
            'sort_first_field' => 'random_order',
            'random_order_seed' => '12345',
        ]);
        $results = app(ProductIndexResults::class);
        $orderedIds = $results->getProducts(
            $filters,
            Option::INDEX_PER_PAGE_UNLIMITED,
            [],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
        )->modelKeys();
        $product = Product::query()->findOrFail($orderedIds[2]);
        $this->expectsDatabaseQueryCount(1);

        $target = ReturnTarget::fromRequest(Request::create('/update/' . $product->id, 'POST', [
            'return_query' => [
                ...$filters->toQuery(),
                'page' => '1',
            ],
        ]))->forProduct($product, perPage: 2, visibilityMayHaveChanged: $visibilityMayHaveChanged);

        $this->assertSame(
            '/?sort_first_field=random_order&random_order_seed=12345&page=2#' . $product->id,
            $target->toUrl(),
        );
    }

    public function test_for_product_discards_unseeded_random_order_return_state_before_page_lookup(): void
    {
        Product::factory()->create(['id' => 'RJ000000001']);
        $product = Product::factory()->create(['id' => 'RJ000000002']);
        Product::factory()->create(['id' => 'RJ000000003']);
        Product::factory()->create(['id' => 'RJ000000004']);

        $target = ReturnTarget::fromRequest(Request::create('/update/' . $product->id, 'POST', [
            'return_query' => [
                'sort_first_field' => 'random_order',
                'page' => '2',
            ],
        ]));

        $this->assertSame(['page' => '2'], $target->query);

        $target = $target->forProduct($product, perPage: 2);

        $this->assertSame('/?page=2#RJ000000002', $target->toUrl());
        $this->assertArrayNotHasKey('sort_first_field', $target->query);
        $this->assertArrayNotHasKey('random_order_seed', $target->query);
    }

    public function test_for_product_omits_page_for_unlimited_pagination(): void
    {
        Product::factory()->create(['id' => 'RJ000000001', 'score' => 1]);
        Product::factory()->create(['id' => 'RJ000000002', 'score' => 3]);
        $product = Product::factory()->create(['id' => 'RJ000000003', 'score' => 5]);

        $target = ReturnTarget::fromRequest(Request::create('/store/custom', 'POST', [
            'return_query' => [
                'sort_first_field' => 'score',
                'sort_first_direction' => 'asc',
                'page' => '9',
            ],
        ]))->forProduct($product, perPage: Option::INDEX_PER_PAGE_UNLIMITED);

        $this->assertSame('/?sort_first_field=score&sort_first_direction=asc#RJ000000003', $target->toUrl());
    }

    public function test_for_product_omits_first_page_from_index_url(): void
    {
        $product = Product::factory()->create(['id' => 'RJ000000001', 'score' => 1]);
        Product::factory()->create(['id' => 'RJ000000002', 'score' => 3]);

        $target = ReturnTarget::fromRequest(Request::create('/store/custom', 'POST', [
            'return_query' => [
                'sort_first_field' => 'score',
                'sort_first_direction' => 'asc',
                'page' => '9',
            ],
        ]))->forProduct($product, perPage: 2);

        $this->assertSame('/?sort_first_field=score&sort_first_direction=asc#RJ000000001', $target->toUrl());
    }

    public function test_for_product_keeps_saved_page_when_target_is_already_visible_on_it(): void
    {
        Product::factory()->create(['id' => 'RJ000000001', 'score' => 1]);
        Product::factory()->create(['id' => 'RJ000000002', 'score' => 3]);
        $product = Product::factory()->create(['id' => 'RJ000000003', 'score' => 5]);
        Product::factory()->create(['id' => 'RJ000000004', 'score' => 7]);

        DB::enableQueryLog();

        $target = ReturnTarget::fromRequest(Request::create('/update/RJ000000003', 'POST', [
            'return_query' => [
                'sort_first_field' => 'score',
                'sort_first_direction' => 'asc',
                'page' => '2',
            ],
        ]))->forProduct($product, perPage: 2);

        $queryLog = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame('/?sort_first_field=score&sort_first_direction=asc&page=2#RJ000000003', $target->toUrl());
        $this->assertCount(1, $queryLog);
    }

    public function test_for_product_uses_full_query_visibility_fast_path_before_group_cleanup(): void
    {
        $product = Product::factory()->create([
            'id' => 'RJ000000003',
            'progress' => 'Listening',
            'series' => 'VISIBLE_SERIES',
            'score' => 5,
        ]);

        DB::enableQueryLog();

        $target = ReturnTarget::fromRequest(Request::create('/update/RJ000000003', 'POST', [
            'return_query' => [
                'series' => 'VISIBLE_SERIES',
                'progress' => 'Listening',
                'sort_first_field' => 'score',
                'sort_first_direction' => 'asc',
                'page' => '9',
            ],
        ]))->forProduct($product, perPage: 2);

        $queryLog = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame('/?series=VISIBLE_SERIES&progress=Listening&sort_first_field=score&sort_first_direction=asc#RJ000000003', $target->toUrl());
        $this->assertCount(3, $queryLog);
    }

    public function test_for_product_only_reads_rating_scale_when_dlsite_rating_affects_the_return_query(): void
    {
        Product::factory()->create([
            'id' => 'RJ000000001',
            'dlsite_rating_5' => '4.96',
            'dlsite_rating_10' => '9.94',
        ]);
        $product = Product::factory()->create([
            'id' => 'RJ000000002',
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
        ]);

        Option::setRatingScale(RatingScale::Five);
        DB::flushQueryLog();
        DB::enableQueryLog();

        $target = ReturnTarget::fromRequest(Request::create('/update/RJ000000002', 'POST', [
            'return_query' => [
                'sort_first_field' => 'dlsite_rating',
                'sort_first_direction' => 'asc',
                'page' => '2',
            ],
        ]))->forProduct($product, perPage: 1);

        $queryLog = DB::getQueryLog();
        DB::disableQueryLog();

        $this->assertSame('/?sort_first_field=dlsite_rating&sort_first_direction=asc&page=2#RJ000000002', $target->toUrl());
        $this->assertCount(2, $queryLog);

        Option::setRatingScale(RatingScale::Ten);

        $target = ReturnTarget::fromRequest(Request::create('/update/RJ000000002', 'POST', [
            'return_query' => [
                'sort_first_field' => 'dlsite_rating',
                'sort_first_direction' => 'asc',
                'page' => '2',
            ],
        ]))->forProduct($product, perPage: 1);

        $this->assertSame('/?sort_first_field=dlsite_rating&sort_first_direction=asc#RJ000000002', $target->toUrl());
    }

    public function test_for_product_still_cleans_hidden_filters_when_visibility_is_marked_unchanged(): void
    {
        $product = Product::factory()->create([
            'id' => 'RJ000000001',
            'progress' => 'Listening',
            'series' => 'VISIBLE_SERIES',
        ]);

        $target = ReturnTarget::fromRequest(Request::create('/update/RJ000000001', 'POST', [
            'return_query' => [
                'series' => 'HIDDEN_SERIES',
                'progress' => 'Listening',
                'page' => '2',
            ],
        ]))->forProduct($product, perPage: 2, visibilityMayHaveChanged: false);

        $this->assertSame('/?progress=Listening#RJ000000001', $target->toUrl());
    }

    #[TestWith([
        ['progress' => 'Listening'],
        ['progress' => 'Completed'],
    ], 'progress')]
    #[TestWith([
        ['start_date' => ['year' => 2026, 'month' => 1, 'day' => 1]],
        ['start_date_from' => '2026-02-01', 'start_date_to' => '2026-02-28'],
    ], 'date range')]
    public function test_for_product_drops_a_single_hiding_filter_group_without_rechecking_it(
        array $attributes,
        array $returnQuery,
    ): void {
        $product = Product::factory()->create([
            'id' => 'RJ000000001',
            ...$attributes,
        ]);

        // The page and combined-filter checks are enough to identify the sole hiding group.
        $this->expectsDatabaseQueryCount(2);

        $target = ReturnTarget::fromRequest(Request::create('/update/RJ000000001', 'POST', [
            'return_query' => $returnQuery,
        ]))->forProduct($product, perPage: Option::INDEX_PER_PAGE_UNLIMITED);

        $this->assertSame('/#RJ000000001', $target->toUrl());
    }

    public function test_for_product_drops_multiple_hiding_filter_groups(): void
    {
        $product = Product::factory()->create([
            'id' => 'RJ000000001',
            'work_name' => 'VISIBLE_RETURN_TARGET',
            'progress' => 'Listening',
            'series' => 'VISIBLE_SERIES',
            'score' => 8,
        ]);

        $target = ReturnTarget::fromRequest(Request::create('/update/RJ000000001', 'POST', [
            'return_query' => [
                'search' => 'HIDDEN_SEARCH',
                'series' => 'HIDDEN_SERIES',
                'progress' => 'Listening',
                'score' => '1',
                'sort_first_field' => 'score',
                'sort_first_direction' => 'asc',
            ],
        ]))->forProduct($product, perPage: 2);

        $this->assertSame('/?progress=Listening&sort_first_field=score&sort_first_direction=asc#RJ000000001', $target->toUrl());
    }

    public function test_for_product_keeps_current_language_genre_filters_and_drops_other_language_filters(): void
    {
        $product = Product::factory()->create(['id' => 'RJ000000001']);
        $customGenre = Genre::resolveByTitle('Return Target Custom Tag');
        $englishGenre = Genre::resolveByTitle('Return Target English Tag');
        $japaneseGenre = Genre::resolveByTitle('Return Target Japanese Tag');
        $sharedGenre = Genre::resolveByTitle('Return Target Shared Tag');

        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::English->value => [$englishGenre->getKey(), $sharedGenre->getKey()],
            DlsiteLanguage::Japanese->value => [$japaneseGenre->getKey(), $sharedGenre->getKey()],
        ], [$customGenre->getKey()]);

        $targetForGenre = function (Genre $genre) use ($product): string {
            return ReturnTarget::fromRequest(Request::create('/update/RJ000000001', 'POST', [
                'return_query' => ['genre' => (string) $genre->getKey()],
            ]))->forProduct($product, perPage: Option::INDEX_PER_PAGE_UNLIMITED)->toUrl();
        };
        $keptUrl = fn(Genre $genre): string => '/?genre=' . $genre->getKey() . '#RJ000000001';

        App::setLocale(UiLanguage::English->value);
        Option::setUiLanguage(UiLanguage::English);

        $this->assertSame($keptUrl($customGenre), $targetForGenre($customGenre));
        $this->assertSame($keptUrl($englishGenre), $targetForGenre($englishGenre));
        $this->assertSame($keptUrl($sharedGenre), $targetForGenre($sharedGenre));
        $this->assertSame('/#RJ000000001', $targetForGenre($japaneseGenre));

        App::setLocale(UiLanguage::Japanese->value);
        Option::setUiLanguage(UiLanguage::Japanese);

        $this->assertSame($keptUrl($customGenre), $targetForGenre($customGenre));
        $this->assertSame($keptUrl($japaneseGenre), $targetForGenre($japaneseGenre));
        $this->assertSame($keptUrl($sharedGenre), $targetForGenre($sharedGenre));
        $this->assertSame('/#RJ000000001', $targetForGenre($englishGenre));
    }
}
