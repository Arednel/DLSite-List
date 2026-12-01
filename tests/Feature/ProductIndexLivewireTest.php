<?php

namespace Tests\Feature;

use App\Enums\DlsiteLanguage;
use App\Enums\ProductContributorRole;
use App\Enums\ProductField;
use App\Enums\ProductIndexSortField;
use App\Enums\RatingScale;
use App\Enums\RatingVisualStyle;
use App\Enums\UiLanguage;
use App\Livewire\ProductIndex;
use App\Models\Genre;
use App\Models\GenreGroup;
use App\Models\Option;
use App\Models\Product;
use App\Support\ProductContributorSync;
use App\Support\ProductGenreSync;
use App\Support\ProductIndexFilters;
use App\Support\ProductIndexResults;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Concerns\InteractsWithLocalizedWorks;
use Tests\TestCase;

class ProductIndexLivewireTest extends TestCase
{
    use InteractsWithLocalizedWorks;
    use RefreshDatabase;

    public function test_index_uses_default_page_size_when_no_option_exists(): void
    {
        foreach (range(1, 101) as $number) {
            $this->createProduct($number);
        }

        Livewire::test(ProductIndex::class)
            ->assertSee('WORK_101')
            ->assertSee('WORK_002')
            ->assertDontSee('WORK_001')
            ->assertSee('Showing 1-100 of 101');
    }

    public function test_index_uses_fixed_custom_and_unlimited_page_size_options(): void
    {
        foreach (range(1, 5) as $number) {
            $this->createProduct($number);
        }

        Option::setIndexPerPage(2);

        Livewire::test(ProductIndex::class)
            ->assertSee('WORK_005')
            ->assertSee('WORK_004')
            ->assertDontSee('WORK_003')
            ->call('nextPage')
            ->assertSee('WORK_003')
            ->assertSee('WORK_002')
            ->assertDontSee('WORK_005');

        Option::setIndexPerPage(3);

        Livewire::test(ProductIndex::class)
            ->assertSee('WORK_005')
            ->assertSee('WORK_003')
            ->assertDontSee('WORK_002')
            ->assertSee('Showing 1-3 of 5');

        Option::setIndexPerPage(Option::INDEX_PER_PAGE_UNLIMITED);

        Livewire::test(ProductIndex::class)
            ->assertSee('WORK_005')
            ->assertSee('WORK_001')
            ->assertSee('Showing all 5 works')
            ->assertDontSee('Next');
    }

    public function test_header_product_code_sort_toggles_across_the_full_filtered_result_set(): void
    {
        Option::setIndexPerPage(2);

        foreach (range(1, 3) as $number) {
            $this->createProduct($number);
        }

        Livewire::test(ProductIndex::class)
            ->assertSeeInOrder(['WORK_003', 'WORK_002'])
            ->call('sortByHeader', 'product_code')
            ->assertSeeInOrder(['WORK_003', 'WORK_002'])
            ->call('sortByHeader', 'product_code')
            ->assertSeeInOrder(['WORK_001', 'WORK_002'])
            ->assertDontSee('WORK_003');
    }

    public function test_advanced_sort_applies_primary_and_secondary_sorting(): void
    {
        Option::setIndexPerPage(Option::INDEX_PER_PAGE_UNLIMITED);

        $this->createProduct(1, [
            'work_name' => 'SORT_ALPHA',
            'score' => 7,
            'priority' => 1,
        ]);
        $this->createProduct(2, [
            'work_name' => 'SORT_BETA',
            'score' => 9,
            'priority' => 2,
        ]);
        $this->createProduct(3, [
            'work_name' => 'SORT_GAMMA',
            'score' => 9,
            'priority' => 0,
        ]);

        Livewire::test(ProductIndex::class)
            ->set('draft.sort_first_field', 'score')
            ->set('draft.sort_first_direction', 'desc')
            ->set('draft.sort_second_field', 'priority')
            ->set('draft.sort_second_direction', 'asc')
            ->call('applyFilters')
            ->assertSet('sort_first_field', 'score')
            ->assertSet('sort_first_direction', 'desc')
            ->assertSet('sort_second_field', 'priority')
            ->assertSet('sort_second_direction', 'asc')
            ->assertSeeInOrder(['SORT_GAMMA', 'SORT_BETA', 'SORT_ALPHA']);
    }

    public function test_random_order_sort_is_primary_only_in_the_filter_modal_and_respects_layout_visibility(): void
    {
        $this->assertSame(0, substr_count(Livewire::test(ProductIndex::class)->html(), 'value="random_order"'));

        Option::setIndexSortFieldLayout([
            ['field' => ProductIndexSortField::RandomOrder->value, 'visible' => true],
        ]);

        $html = Livewire::test(ProductIndex::class)->html();

        $this->assertSame(1, substr_count($html, 'value="random_order"'));
        $this->assertStringContainsString("primarySort === 'random_order'", $html);

        Option::setIndexSortFieldLayout([
            ['field' => ProductIndexSortField::RandomOrder->value, 'visible' => false],
        ]);

        $this->assertSame(0, substr_count(Livewire::test(ProductIndex::class)->html(), 'value="random_order"'));
    }

    public function test_seeded_random_order_sort_is_stable_filtered_and_shared_by_pagination_and_page_lookup(): void
    {
        Option::setIndexPerPage(2);

        $matching = collect(range(1, 6))->map(fn(int $number): Product => $this->createProduct($number, [
            'series' => 'RANDOM_ORDER_MATCH',
        ]));
        $noise = $this->createProduct(7, ['series' => 'RANDOM_ORDER_OTHER']);
        $filters = ProductIndexFilters::fromQuery([
            'series' => 'RANDOM_ORDER_MATCH',
            'sort_first_field' => ProductIndexSortField::RandomOrder->value,
            'random_order_seed' => '12345',
        ]);
        $results = app(ProductIndexResults::class);

        $firstOrder = $results->getProducts(
            $filters,
            Option::INDEX_PER_PAGE_UNLIMITED,
            [],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
        )->pluck('id')->all();
        $secondOrder = $results->getProducts(
            $filters,
            Option::INDEX_PER_PAGE_UNLIMITED,
            [],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
        )->pluck('id')->all();

        $this->assertSame($firstOrder, $secondOrder);
        $otherSeed = ProductIndexFilters::fromQuery([...$filters->toQuery(), 'random_order_seed' => '67890']);
        $this->assertNotSame(
            $firstOrder,
            $results->getProducts($otherSeed, Option::INDEX_PER_PAGE_UNLIMITED, [], RatingScale::Ten, RatingVisualStyle::Simple)->modelKeys(),
        );
        $this->assertSame(
            $matching->pluck('id')->sort()->values()->all(),
            collect($firstOrder)->sort()->values()->all(),
        );
        $this->assertNotContains($noise->id, $firstOrder);

        $component = Livewire::withQueryParams($filters->toQuery())
            ->test(ProductIndex::class)
            ->assertSet('sort_first_field', ProductIndexSortField::RandomOrder->value)
            ->assertSet('sort_first_direction', '')
            ->assertSet('sort_second_field', '')
            ->assertSet('random_order_seed', '12345')
            ->assertDontSee($noise->work_name);

        $pageOne = $this->indexProductIds($component->html());

        DB::flushQueryLog();
        DB::enableQueryLog();
        $component->call('gotoPage', 2);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $pageTwo = $this->indexProductIds($component->html());
        $matchingIds = $matching->pluck('id')->map(fn(mixed $id): string => (string) $id);
        $maxBoundMatchingIds = collect($queries)->max(
            fn(array $query): int => collect($query['bindings'])
                ->map(fn(mixed $binding): string => (string) $binding)
                ->intersect($matchingIds)
                ->unique()
                ->count(),
        );
        $this->assertLessThanOrEqual(2, $maxBoundMatchingIds ?? 0);

        $component->call('gotoPage', 3);
        $pageThree = $this->indexProductIds($component->html());

        $this->assertCount(2, $pageOne);
        $this->assertCount(2, $pageTwo);
        $this->assertCount(2, $pageThree);
        $this->assertSame($firstOrder, [...$pageOne, ...$pageTwo, ...$pageThree]);
        $this->assertSame(
            $matching->pluck('id')->sort()->values()->all(),
            collect([...$pageOne, ...$pageTwo, ...$pageThree])->sort()->values()->all(),
        );
        $this->assertCount(6, array_unique([...$pageOne, ...$pageTwo, ...$pageThree]));

        $restored = Livewire::withQueryParams($filters->toQuery())
            ->test(ProductIndex::class)
            ->call('gotoPage', 2);
        $this->assertSame($pageTwo, $this->indexProductIds($restored->html()));

        $expectedPages = [];

        foreach ([$pageOne, $pageTwo, $pageThree] as $index => $productIds) {
            foreach ($productIds as $productId) {
                $expectedPages[$productId] = $index + 1;
            }
        }

        foreach ($matching as $product) {
            $expectedPage = $expectedPages[$product->id];

            $this->assertSame(
                $expectedPage,
                $results->pageForProduct($filters, $product, 2, RatingScale::Ten, []),
            );

            foreach (range(1, 3) as $page) {
                $this->assertSame(
                    $page === $expectedPage,
                    $results->pageContainsProduct($filters, $product, 2, $page, RatingScale::Ten, []),
                );
            }
        }

        $removed = $matching->firstWhere('id', $firstOrder[0]);
        $removed->update(['series' => 'RANDOM_ORDER_OTHER']);
        $remainingOrder = $results->getProducts($filters, Option::INDEX_PER_PAGE_UNLIMITED, [], RatingScale::Ten, RatingVisualStyle::Simple)->modelKeys();
        $this->assertEqualsCanonicalizing(array_slice($firstOrder, 1), $remainingOrder);
        $this->assertSame(
            array_slice($remainingOrder, 2, 2),
            $this->indexProductIds($restored->call('$refresh')->html()),
        );
    }

    public function test_large_custom_random_order_page_fetches_bounded_batches_in_display_order(): void
    {
        $rows = array_map(fn(int $number): array => [
            'id' => sprintf('RJ%09d', $number),
            'work_name' => "Work {$number}",
        ], range(1, 1003));
        Product::query()->insert($rows);

        $results = app(ProductIndexResults::class);
        $filters = ProductIndexFilters::fromQuery(['sort_first_field' => 'random_order', 'random_order_seed' => '12345']);
        $getProducts = fn(int|string $perPage) => $results->getProducts(
            $filters,
            $perPage,
            [],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
            metadataLanguage: 'ja',
        );
        $expected = $getProducts(Option::INDEX_PER_PAGE_UNLIMITED)->modelKeys();

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $page = $getProducts(1001);
            $productIds = collect($rows)->pluck('id');
            $maxBoundProductIds = collect(DB::getQueryLog())->max(
                fn(array $query): int => collect($query['bindings'])
                    ->map(fn(mixed $binding): string => (string) $binding)
                    ->intersect($productIds)
                    ->unique()
                    ->count(),
            );
        } finally {
            DB::disableQueryLog();
        }

        $this->assertSame(1003, $page->total());
        $this->assertSame(array_slice($expected, 0, 1001), $page->getCollection()->modelKeys());
        $this->assertLessThanOrEqual(1000, $maxBoundProductIds ?? 0);
    }

    public function test_applying_random_order_generates_and_regenerates_seed_and_normal_sorting_clears_it(): void
    {
        Option::setIndexSortFieldLayout([
            ['field' => ProductIndexSortField::RandomOrder->value, 'visible' => true],
        ]);

        $component = Livewire::test(ProductIndex::class)
            ->set('draft.sort_first_field', ProductIndexSortField::RandomOrder->value)
            ->set('draft.sort_first_direction', 'asc')
            ->set('draft.sort_second_field', ProductIndexSortField::Score->value)
            ->set('draft.sort_second_direction', 'asc')
            ->call('applyFilters')
            ->assertSet('sort_first_field', ProductIndexSortField::RandomOrder->value)
            ->assertSet('sort_first_direction', '')
            ->assertSet('sort_second_field', '')
            ->assertSet('sort_second_direction', '');

        $firstSeed = (int) $component->get('random_order_seed');
        $this->assertGreaterThanOrEqual(1, $firstSeed);
        $this->assertLessThanOrEqual(2147483647, $firstSeed);

        $component->call('applyFilters');
        $secondSeed = (int) $component->get('random_order_seed');

        $this->assertGreaterThanOrEqual(1, $secondSeed);
        $this->assertLessThanOrEqual(2147483647, $secondSeed);
        $this->assertNotSame($firstSeed, $secondSeed);

        $component
            ->set('searchInput', 'WORK')
            ->call('applySearch')
            ->assertSet('random_order_seed', (string) $secondSeed)
            ->set('draft.sort_first_field', ProductIndexSortField::Score->value)
            ->set('draft.sort_first_direction', 'asc')
            ->call('applyFilters')
            ->assertSet('sort_first_field', ProductIndexSortField::Score->value)
            ->assertSet('sort_first_direction', 'asc')
            ->assertSet('random_order_seed', '');
    }

    public function test_header_sort_rejects_random_order_and_clears_an_active_random_order_seed(): void
    {
        $component = Livewire::withQueryParams([
            'sort_first_field' => ProductIndexSortField::RandomOrder->value,
            'random_order_seed' => '12345',
        ])->test(ProductIndex::class);

        $this->assertSame('', data_get($component->effects, 'url.random_order_seed.except'));

        $component
            ->call('sortByHeader', ProductIndexSortField::RandomOrder->value)
            ->assertSet('sort_first_field', ProductIndexSortField::RandomOrder->value)
            ->assertSet('random_order_seed', '12345')
            ->call('sortByHeader', ProductIndexSortField::Score->value)
            ->assertSet('sort_first_field', ProductIndexSortField::Score->value)
            ->assertSet('sort_first_direction', 'desc')
            ->assertSet('random_order_seed', '');
    }

    public function test_dlsite_rating_sort_uses_the_selected_stored_scale_and_vote_count_sort(): void
    {
        Option::setIndexPerPage(Option::INDEX_PER_PAGE_UNLIMITED);
        $higherCode = $this->createProduct(20, [
            'work_name' => 'RATING_SCALE_HIGHER_CODE',
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 100,
        ]);
        $lowerCode = $this->createProduct(10, [
            'work_name' => 'RATING_SCALE_LOWER_CODE',
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.94',
            'dlsite_rating_count' => 200,
        ]);
        $withoutRating = $this->createProduct(30, [
            'work_name' => 'RATING_SCALE_NULL',
            'dlsite_rating_5' => null,
            'dlsite_rating_10' => null,
            'dlsite_rating_count' => null,
        ]);
        $ratingSort = fn(string $direction): ProductIndexFilters => ProductIndexFilters::fromQuery([
            'sort_first_field' => ProductIndexSortField::DLSiteRating->value,
            'sort_first_direction' => $direction,
        ]);
        $results = app(ProductIndexResults::class);

        $this->assertSame(
            [$higherCode->work_name, $lowerCode->work_name, $withoutRating->work_name],
            $results->getProducts($ratingSort('asc'), Option::INDEX_PER_PAGE_UNLIMITED, [], RatingScale::Five, RatingVisualStyle::Simple)
                ->pluck('work_name')->all(),
        );
        $this->assertSame(
            [$higherCode->work_name, $lowerCode->work_name, $withoutRating->work_name],
            $results->getProducts($ratingSort('desc'), Option::INDEX_PER_PAGE_UNLIMITED, [], RatingScale::Five, RatingVisualStyle::Simple)
                ->pluck('work_name')->all(),
        );
        $this->assertSame(
            [$higherCode->work_name, $lowerCode->work_name, $withoutRating->work_name],
            $results->getProducts($ratingSort('asc'), Option::INDEX_PER_PAGE_UNLIMITED, [], RatingScale::Ten, RatingVisualStyle::Simple)
                ->pluck('work_name')->all(),
        );
        $this->assertSame(
            [$lowerCode->work_name, $higherCode->work_name, $withoutRating->work_name],
            $results->getProducts($ratingSort('desc'), Option::INDEX_PER_PAGE_UNLIMITED, [], RatingScale::Ten, RatingVisualStyle::Simple)
                ->pluck('work_name')->all(),
        );
        $this->assertSame(1, $results->pageForProduct($ratingSort('desc'), $higherCode, 1, RatingScale::Five, []));
        $this->assertSame(2, $results->pageForProduct($ratingSort('desc'), $higherCode, 1, RatingScale::Ten, []));

        Option::setRatingScale(RatingScale::Five);
        Livewire::test(ProductIndex::class)
            ->set('draft.sort_first_field', ProductIndexSortField::DLSiteRating->value)
            ->set('draft.sort_first_direction', 'desc')
            ->call('applyFilters')
            ->assertSeeInOrder([$higherCode->work_name, $lowerCode->work_name]);

        Option::setRatingScale(RatingScale::Ten);
        Livewire::test(ProductIndex::class)
            ->set('draft.sort_first_field', ProductIndexSortField::DLSiteRating->value)
            ->set('draft.sort_first_direction', 'desc')
            ->call('applyFilters')
            ->assertSeeInOrder([$lowerCode->work_name, $higherCode->work_name]);

        Livewire::test(ProductIndex::class)
            ->set('draft.sort_first_field', ProductIndexSortField::DLSiteRatingCount->value)
            ->set('draft.sort_first_direction', 'asc')
            ->call('applyFilters')
            ->assertSeeInOrder([$higherCode->work_name, $lowerCode->work_name]);
    }

    public function test_dlsite_rating_filter_uses_selected_scale_and_exact_vote_count(): void
    {
        Option::setIndexPerPage(Option::INDEX_PER_PAGE_UNLIMITED);
        $first = $this->createProduct(1, [
            'work_name' => 'RATING_FILTER_FIRST',
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 1330,
        ]);
        $second = $this->createProduct(2, [
            'work_name' => 'RATING_FILTER_SECOND',
            'dlsite_rating_5' => '4.96',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 1400,
        ]);
        $results = app(ProductIndexResults::class);

        Option::setRatingScale(RatingScale::Ten);
        $this->assertSame(
            [$first->work_name],
            $results->getProducts(
                ProductIndexFilters::fromQuery(['dlsite_rating' => '4.97']),
                Option::INDEX_PER_PAGE_UNLIMITED,
                [],
                RatingScale::Five,
                RatingVisualStyle::Simple,
            )->pluck('work_name')->all(),
        );
        $this->assertSame(
            [$second->work_name, $first->work_name],
            $results->getProducts(
                ProductIndexFilters::fromQuery(['dlsite_rating' => '9.93']),
                Option::INDEX_PER_PAGE_UNLIMITED,
                [],
                RatingScale::Ten,
                RatingVisualStyle::Simple,
            )->pluck('work_name')->all(),
        );

        Option::setRatingScale(RatingScale::Five);
        Livewire::test(ProductIndex::class)
            ->set('draft.dlsite_rating', '4.97')
            ->call('applyFilters')
            ->assertSee($first->work_name)
            ->assertDontSee($second->work_name);

        Option::setRatingScale(RatingScale::Ten);
        Livewire::test(ProductIndex::class)
            ->set('draft.dlsite_rating', '9.93')
            ->call('applyFilters')
            ->assertSee($first->work_name)
            ->assertSee($second->work_name)
            ->set('draft.dlsite_rating_count', '1400')
            ->call('applyFilters')
            ->assertDontSee($first->work_name)
            ->assertSee($second->work_name);

        $filtered = $results->getProducts(
            ProductIndexFilters::fromQuery([
                'dlsite_rating' => '9.93',
                'dlsite_rating_count' => '1400',
                'sort_first_field' => ProductIndexSortField::DLSiteRatingCount->value,
                'sort_first_direction' => 'desc',
            ]),
            Option::INDEX_PER_PAGE_UNLIMITED,
            [ProductField::Rating->value],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
        );

        $this->assertSame([$second->id], $filtered->modelKeys());
        $this->assertArrayNotHasKey('dlsite_rating_count', $filtered->sole()->getAttributes());
        $this->assertArrayNotHasKey('dlsite_rating_5', $filtered->sole()->getAttributes());
    }

    public function test_dlsite_rating_stars_use_the_independently_rounded_five_point_value(): void
    {
        Option::setRatingScale(RatingScale::Ten);
        Option::setRatingVisualStyle(RatingVisualStyle::ExtendedDLSite);
        Option::setIndexFieldLayout([
            ['field' => ProductField::Rating->value, 'visible' => false],
            ['field' => ProductField::Score->value, 'visible' => false],
            ['field' => ProductField::DLSiteRating->value, 'visible' => true],
        ]);

        $this->createProduct(1, [
            'score' => 9,
            'dlsite_rating_5' => '4.73',
            'dlsite_rating_10' => '9.47',
        ]);

        $html = Livewire::test(ProductIndex::class)->html();

        $this->assertStringContainsString('>9.47<', $html);
        $this->assertStringContainsString('--rating-fill: 100%', $html);
        $this->assertSame(1, substr_count($html, 'class="rating-display__stars"'));
    }

    public function test_combined_rating_handles_missing_ratings_and_zero_or_absent_vote_counts(): void
    {
        Option::setRatingVisualStyle(RatingVisualStyle::ExtendedDLSite);
        Option::setIndexFieldLayout([
            ['field' => ProductField::Rating->value, 'visible' => true],
            ['field' => ProductField::Score->value, 'visible' => false],
            ['field' => ProductField::DLSiteRating->value, 'visible' => false],
        ]);
        $product = $this->createProduct(1, [
            'score' => null,
            'dlsite_rating_5' => null,
            'dlsite_rating_10' => null,
            'dlsite_rating_count' => 0,
        ]);
        $html = Livewire::test(ProductIndex::class)->html();

        $this->assertSame(2, substr_count($html, 'class="rating-display__value">-</span>'));
        $this->assertSame(2, substr_count($html, '--rating-fill: 0%'));
        $this->assertStringContainsString('class="rating-display__count">(0)</span>', $html);

        $product->update(['dlsite_rating_count' => null]);
        $html = Livewire::test(ProductIndex::class)->html();
        $this->assertStringNotContainsString('class="rating-display__count"', $html);
    }

    public function test_score_filter_labels_follow_the_scale_but_keep_canonical_values(): void
    {
        foreach (
            [
                [RatingScale::Five, '(4.5) Great', '(0.5) Appalling'],
                [RatingScale::Ten, '(9) Great', '(1) Appalling'],
            ] as [$scale, $nineLabel, $oneLabel]
        ) {
            Option::setRatingScale($scale);
            $document = new DOMDocument;
            @$document->loadHTML(Livewire::test(ProductIndex::class)->html());
            $xpath = new DOMXPath($document);

            $this->assertSame($nineLabel, $xpath->evaluate('normalize-space(//select[@id="filter_score"]/option[@value="9"])'));
            $this->assertSame($oneLabel, $xpath->evaluate('normalize-space(//select[@id="filter_score"]/option[@value="1"])'));
        }
    }

    public function test_individual_and_combined_rating_columns_preserve_each_style_and_scale(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Score->value, 'visible' => true],
            ['field' => ProductField::DLSiteRating->value, 'visible' => true],
            ['field' => ProductField::Rating->value, 'visible' => true],
        ]);
        $this->createProduct(1, [
            'score' => 9,
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 1330,
        ]);

        foreach (
            [
                [RatingScale::Five, '4.5', '4.97'],
                [RatingScale::Ten, '9', '9.93'],
            ] as [$scale, $scoreValue, $dlsiteValue]
        ) {
            Option::setRatingScale($scale);

            foreach (
                [
                    [RatingVisualStyle::Simple, 0, 0],
                    [RatingVisualStyle::DLSite, 1, 0],
                    [RatingVisualStyle::ExtendedDLSite, 1, 1],
                ] as [$style, $starTracksPerRating, $voteCounts]
            ) {
                Option::setRatingVisualStyle($style);
                $document = new DOMDocument;
                @$document->loadHTML(Livewire::test(ProductIndex::class)->html());
                $xpath = new DOMXPath($document);

                foreach (
                    [
                        [ProductField::Score, [$scoreValue], 0],
                        [ProductField::DLSiteRating, [$dlsiteValue], $voteCounts],
                        [ProductField::Rating, [$dlsiteValue, $scoreValue], $voteCounts],
                    ] as [$field, $expectedValues, $expectedCounts]
                ) {
                    $cells = $xpath->query('//td[@data-label="' . $field->label() . '"]');
                    $this->assertCount(1, $cells);
                    $cell = $cells->item(0);
                    $values = $xpath->query(
                        './/span[@class="rating-display__value" or @class="cell-value"]',
                        $cell,
                    );
                    $this->assertSame($expectedValues, array_map(
                        fn($node): string => $node->textContent,
                        iterator_to_array($values),
                    ));
                    $this->assertCount(
                        $starTracksPerRating * count($expectedValues),
                        $xpath->query('.//span[@class="rating-display__stars"]', $cell),
                    );
                    if ($style === RatingVisualStyle::Simple && $field !== ProductField::Rating) {
                        $this->assertCount(0, $xpath->query('.//span[contains(@class, "rating-display")]', $cell));
                    }
                    $counts = $xpath->query('.//span[@class="rating-display__count"]', $cell);
                    $this->assertCount($expectedCounts, $counts);
                    if ($expectedCounts > 0) {
                        $this->assertSame('(1,330)', $counts->item(0)->textContent);
                    }
                    $sources = $xpath->query('.//span[@class="rating-display__source"]', $cell);
                    $this->assertSame(
                        $field === ProductField::Rating ? ['DLsite', 'Your'] : [],
                        array_map(fn($node): string => $node->textContent, iterator_to_array($sources)),
                    );
                }
            }
        }
    }

    public function test_query_string_sort_is_selected_in_filter_modal(): void
    {
        Livewire::withQueryParams([
            'sort_first_field' => 'score',
            'sort_first_direction' => 'asc',
        ])
            ->test(ProductIndex::class)
            ->assertSet('draft.sort_first_field', 'score')
            ->assertSet('draft.sort_first_direction', 'asc');
    }

    public function test_header_sort_is_selected_in_filter_modal(): void
    {
        $component = Livewire::test(ProductIndex::class)
            ->call('sortByHeader', 'score')
            ->assertSet('draft.sort_first_field', 'score')
            ->assertSet('draft.sort_first_direction', 'desc');

        $component
            ->call('sortByHeader', 'score')
            ->assertSet('draft.sort_first_field', 'score')
            ->assertSet('draft.sort_first_direction', 'asc');
    }

    public function test_scalar_sort_uses_paginated_result_order_across_pages(): void
    {
        Option::setIndexPerPage(2);

        $this->createProduct(1, ['work_name' => 'SQL_SCORE_FOUR', 'score' => 4]);
        $this->createProduct(2, ['work_name' => 'SQL_SCORE_NINE', 'score' => 9]);
        $this->createProduct(3, ['work_name' => 'SQL_SCORE_SEVEN', 'score' => 7]);
        $this->createProduct(4, ['work_name' => 'SQL_SCORE_ONE', 'score' => 1]);

        Livewire::test(ProductIndex::class)
            ->set('draft.sort_first_field', 'score')
            ->set('draft.sort_first_direction', 'desc')
            ->call('applyFilters')
            ->assertSeeInOrder(['SQL_SCORE_NINE', 'SQL_SCORE_SEVEN'])
            ->assertDontSee('SQL_SCORE_FOUR')
            ->call('gotoPage', 2)
            ->assertSeeInOrder(['SQL_SCORE_FOUR', 'SQL_SCORE_ONE'])
            ->assertDontSee('SQL_SCORE_NINE');
    }

    public function test_nullable_scalar_sorts_keep_null_values_last(): void
    {
        $this->createProduct(1, [
            'work_name' => 'NULL_SORT_VALUE',
            'score' => null,
            'priority' => null,
            'num_re_listen_times' => null,
            're_listen_value' => null,
        ]);
        $this->createProduct(2, [
            'work_name' => 'LOW_SORT_VALUE',
            'score' => 1,
            'priority' => 0,
            'num_re_listen_times' => 1,
            're_listen_value' => 1,
        ]);
        $this->createProduct(3, [
            'work_name' => 'HIGH_SORT_VALUE',
            'score' => 9,
            'priority' => 2,
            'num_re_listen_times' => 3,
            're_listen_value' => 5,
        ]);

        $results = app(ProductIndexResults::class);
        $cases = [
            ['score', 'asc', ['LOW_SORT_VALUE', 'HIGH_SORT_VALUE', 'NULL_SORT_VALUE']],
            ['score', 'desc', ['HIGH_SORT_VALUE', 'LOW_SORT_VALUE', 'NULL_SORT_VALUE']],
            ['priority', 'asc', ['LOW_SORT_VALUE', 'HIGH_SORT_VALUE', 'NULL_SORT_VALUE']],
            ['num_re_listen_times', 'asc', ['LOW_SORT_VALUE', 'HIGH_SORT_VALUE', 'NULL_SORT_VALUE']],
            ['re_listen_value', 'asc', ['LOW_SORT_VALUE', 'HIGH_SORT_VALUE', 'NULL_SORT_VALUE']],
        ];

        foreach ($cases as [$field, $direction, $expectedNames]) {
            $products = $results->getProducts(
                ProductIndexFilters::fromQuery([
                    'sort_first_field' => $field,
                    'sort_first_direction' => $direction,
                ]),
                Option::INDEX_PER_PAGE_UNLIMITED,
                [],
                RatingScale::Ten,
                RatingVisualStyle::Simple,
            );

            $this->assertSame(
                $expectedNames,
                $products->pluck('work_name')->all(),
                "Failed asserting nullable {$field} {$direction} sort order.",
            );
        }
    }

    public function test_date_sort_uses_sql_sort_keys_across_paginated_results(): void
    {
        Option::setIndexPerPage(3);

        $this->createProduct(1, [
            'work_name' => 'DATE_SORT_YEAR_ONLY',
            'start_date' => ['year' => 2025, 'month' => null, 'day' => null],
        ]);
        $this->createProduct(2, [
            'work_name' => 'DATE_SORT_MONTH_ONLY',
            'start_date' => ['year' => 2025, 'month' => '03', 'day' => null],
        ]);
        $this->createProduct(3, [
            'work_name' => 'DATE_SORT_FULL',
            'start_date' => ['year' => 2025, 'month' => '03', 'day' => '04'],
        ]);
        $this->createProduct(4, [
            'work_name' => 'DATE_SORT_NULL',
            'start_date' => null,
        ]);

        Livewire::test(ProductIndex::class)
            ->set('draft.sort_first_field', 'start_date')
            ->set('draft.sort_first_direction', 'asc')
            ->call('applyFilters')
            ->assertSeeInOrder(['DATE_SORT_YEAR_ONLY', 'DATE_SORT_MONTH_ONLY', 'DATE_SORT_FULL'])
            ->assertDontSee('DATE_SORT_NULL')
            ->call('gotoPage', 2)
            ->assertSee('DATE_SORT_NULL')
            ->assertDontSee('DATE_SORT_YEAR_ONLY');
    }

    public function test_added_date_sort_uses_created_at_across_paginated_results(): void
    {
        Option::setIndexPerPage(2);

        $this->createProduct(1, [
            'work_name' => 'ADDED_DATE_OLD',
            'created_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        $this->createProduct(2, [
            'work_name' => 'ADDED_DATE_NEW',
            'created_at' => Carbon::parse('2026-03-01 00:00:00'),
        ]);
        $this->createProduct(3, [
            'work_name' => 'ADDED_DATE_MID',
            'created_at' => Carbon::parse('2026-02-01 00:00:00'),
        ]);

        Livewire::test(ProductIndex::class)
            ->set('draft.sort_first_field', 'created_at')
            ->set('draft.sort_first_direction', 'desc')
            ->call('applyFilters')
            ->assertSee('Added to the site Date')
            ->assertSeeInOrder(['ADDED_DATE_NEW', 'ADDED_DATE_MID'])
            ->assertDontSee('ADDED_DATE_OLD')
            ->call('gotoPage', 2)
            ->assertSee('ADDED_DATE_OLD')
            ->assertDontSee('ADDED_DATE_NEW');
    }

    public function test_index_results_project_titles_without_loading_localization_models(): void
    {
        $this->createProduct(1, [
            'work_name' => 'PROJECTED_INDEX_TITLE',
            'localized_title' => 'PROJECTED_INDEX_TITLE_EN',
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();

        $products = app(ProductIndexResults::class)->getProducts(
            new ProductIndexFilters,
            Option::INDEX_PER_PAGE_UNLIMITED,
            [],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
        );

        $queries = collect(DB::getQueryLog())
            ->pluck('query')
            ->map(fn(string $query): string => strtolower($query));
        DB::disableQueryLog();

        $product = $products->sole();
        $attributes = $product->getAttributes();

        $this->assertSame('PROJECTED_INDEX_TITLE', $attributes['work_name']);
        $this->assertSame('PROJECTED_INDEX_TITLE_EN', $attributes['localized_title']);
        $this->assertFalse($product->relationLoaded('localizations'));
        $this->assertTrue($queries->contains(
            fn(string $query): bool =>
            $this->isProductSelectQuery($query)
                && str_contains($query, 'localized_title')
                && str_contains($query, 'product_localizations')
        ));
        $this->assertFalse($queries->contains(function (string $query): bool {
            $fromLocalizations = str_contains($query, 'from "product_localizations"')
                || str_contains($query, 'from `product_localizations`');
            $fromProducts = str_contains($query, 'from "products"')
                || str_contains($query, 'from `products`');

            return $fromLocalizations && ! $fromProducts;
        }));
    }

    public function test_japanese_metadata_language_skips_localized_index_projection_and_ui(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);
        Option::setIndexFieldLayout([
            ['field' => ProductField::Title->value, 'visible' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true],
        ]);
        Option::setFilterFieldLayout([
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true],
        ]);

        $this->createProduct(1, [
            'work_name' => 'JAPANESE_METADATA_INDEX_TITLE',
            'localized_title' => 'HIDDEN_ENGLISH_INDEX_TITLE',
            'description_localized' => 'HIDDEN_ENGLISH_INDEX_DESCRIPTION',
        ]);

        $products = app(ProductIndexResults::class)->getProducts(
            new ProductIndexFilters,
            Option::INDEX_PER_PAGE_UNLIMITED,
            [ProductField::DescriptionLocalized->value],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
            metadataLanguage: DlsiteLanguage::Japanese->value,
        );
        $attributes = $products->sole()->getAttributes();
        $this->assertArrayNotHasKey('localized_title', $attributes);
        $this->assertArrayNotHasKey('localized_description', $attributes);

        Livewire::test(ProductIndex::class)
            ->assertSee('JAPANESE_METADATA_INDEX_TITLE')
            ->assertDontSee('HIDDEN_ENGLISH_INDEX_TITLE')
            ->assertDontSee('HIDDEN_ENGLISH_INDEX_DESCRIPTION')
            ->assertViewHas('indexColumns', fn(array $columns): bool => collect($columns)
                ->doesntContain(fn(array $column): bool => $column['field'] === ProductField::DescriptionLocalized->value))
            ->assertViewHas('filterFields', fn(array $fields): bool => collect($fields)
                ->doesntContain(fn(array $field): bool => $field['field'] === ProductField::DescriptionLocalized->value));
    }

    public function test_index_results_hydrate_only_base_columns_and_sort_without_hydrating_sort_fields(): void
    {
        $this->createProduct(1, [
            'work_name' => 'NARROW_PRIORITY_LOW',
            'localized_title' => 'NARROW_PRIORITY_LOW_EN',
            'notes' => 'NARROW_VISIBLE_NOTES',
            'work_image' => 'NARROW_HIDDEN_IMAGE',
            'score' => 9,
            'series' => 'NARROW_HIDDEN_SERIES',
            'age_category' => 'R18',
            'circle' => 'NARROW_HIDDEN_CIRCLE',
            'maker_id' => 'RG000000001',
            'description' => 'NARROW_COLUMNS_HIDDEN_DESCRIPTION',
            'description_localized' => 'NARROW_COLUMNS_HIDDEN_DESCRIPTION_EN',
            'progress' => 'Completed',
            'priority' => 1,
            'num_re_listen_times' => 4,
            're_listen_value' => 2,
            'start_date' => ['year' => 2024, 'month' => null, 'day' => null],
            'end_date' => ['year' => 2024, 'month' => '12', 'day' => null],
            'created_at' => Carbon::parse('2026-01-01 00:00:00'),
        ]);
        $this->createProduct(2, [
            'work_name' => 'NARROW_PRIORITY_HIGH',
            'priority' => 2,
            'created_at' => Carbon::parse('2026-02-01 00:00:00'),
        ]);

        $products = app(ProductIndexResults::class)->getProducts(
            ProductIndexFilters::fromQuery([
                'sort_first_field' => 'priority',
                'sort_first_direction' => 'asc',
            ]),
            Option::INDEX_PER_PAGE_UNLIMITED,
            [],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
        );

        $product = $products->first();

        $this->assertNotNull($product);
        $this->assertSame(['NARROW_PRIORITY_LOW', 'NARROW_PRIORITY_HIGH'], $products->pluck('work_name')->all());

        $attributes = $product->getAttributes();

        $this->assertArrayHasKey('id', $attributes);
        $this->assertArrayHasKey('work_name', $attributes);
        $this->assertFalse($product->relationLoaded('localizations'));
        $this->assertSame('NARROW_PRIORITY_LOW', $attributes['work_name']);
        $this->assertSame('NARROW_PRIORITY_LOW_EN', $attributes['localized_title']);
        $this->assertArrayHasKey('notes', $attributes);
        $this->assertArrayHasKey('progress', $attributes);
        $this->assertArrayHasKey('site_id', $attributes);
        $this->assertArrayNotHasKey('work_image', $attributes);
        $this->assertArrayNotHasKey('score', $attributes);
        $this->assertArrayNotHasKey('series', $attributes);
        $this->assertArrayNotHasKey('age_category', $attributes);
        $this->assertArrayNotHasKey('circle', $attributes);
        $this->assertArrayNotHasKey('maker_id', $attributes);
        $this->assertArrayNotHasKey('description', $attributes);
        $this->assertArrayNotHasKey('localized_description', $attributes);
        $this->assertArrayNotHasKey('priority', $attributes);
        $this->assertArrayNotHasKey('num_re_listen_times', $attributes);
        $this->assertArrayNotHasKey('re_listen_value', $attributes);
        $this->assertArrayNotHasKey('start_date', $attributes);
        $this->assertArrayNotHasKey('end_date', $attributes);
        $this->assertArrayNotHasKey('created_at', $attributes);
        $this->assertArrayNotHasKey('code_number', $attributes);
        $this->assertArrayNotHasKey('start_date_sort', $attributes);
        $this->assertArrayNotHasKey('end_date_sort', $attributes);

        Livewire::test(ProductIndex::class)
            ->assertSee('NARROW_PRIORITY_LOW')
            ->assertDontSee('NARROW_COLUMNS_HIDDEN_DESCRIPTION');
    }

    public function test_default_dlsite_links_use_maniax_without_hydrating_hidden_age(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::AgeCategory->value, 'visible' => false],
        ]);

        $product = $this->createProduct(1, [
            'age_category' => 'ALL_AGES',
        ]);

        DB::enableQueryLog();

        $html = Livewire::test(ProductIndex::class)->html();

        $productQuery = collect(DB::getQueryLog())
            ->pluck('query')
            ->first(fn(string $query): bool => str_contains($query, 'products')
                && str_contains($query, 'work_name'));

        DB::disableQueryLog();

        $maniaxUrl = "https://www.dlsite.com/maniax/work/=/product_id/{$product->id}.html";

        $this->assertProductLinksUseUrl($html, $product, $maniaxUrl);
        $this->assertStringNotContainsString('/home/work/', $html);
        $this->assertNotNull($productQuery);
        $this->assertStringNotContainsString('age_category', $productQuery);
    }

    public function test_site_id_generates_index_links_even_when_the_site_column_is_hidden(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::SiteId->value, 'visible' => false],
            ['field' => ProductField::AgeCategory->value, 'visible' => false],
        ]);
        $work = $this->createProduct(1, [
            'site_id' => 'comic',
            'age_category' => 'ALL_AGES',
        ]);

        $html = Livewire::test(ProductIndex::class)->html();
        $this->assertProductLinksUseUrl(
            $html,
            $work,
            "https://www.dlsite.com/comic/work/=/product_id/{$work->id}.html",
        );
        $this->assertStringNotContainsString('data-label="Site ID"', $html);
    }

    public function test_enabled_dlsite_links_load_hidden_age_and_reuse_the_age_appropriate_url(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::AgeCategory->value, 'visible' => false],
        ]);
        Option::setDlsiteAgeAppropriateLinksEnabled(true);

        $allAges = $this->createProduct(1, ['age_category' => 'ALL_AGES']);
        $r15 = $this->createProduct(2, ['age_category' => 'R15']);
        $r18 = $this->createProduct(3, ['age_category' => 'R18']);

        DB::enableQueryLog();

        $html = Livewire::test(ProductIndex::class)->html();

        $productQuery = collect(DB::getQueryLog())
            ->pluck('query')
            ->first(fn(string $query): bool => str_contains($query, 'products')
                && str_contains($query, 'work_name'));

        DB::disableQueryLog();

        $allAgesUrl = "https://www.dlsite.com/home/work/=/product_id/{$allAges->id}.html";
        $r15Url = "https://www.dlsite.com/maniax/work/=/product_id/{$r15->id}.html";
        $r18Url = "https://www.dlsite.com/maniax/work/=/product_id/{$r18->id}.html";

        $this->assertProductLinksUseUrl($html, $allAges, $allAgesUrl);
        $this->assertProductLinksUseUrl($html, $r15, $r15Url);
        $this->assertProductLinksUseUrl($html, $r18, $r18Url);
        $this->assertStringNotContainsString('data-label="Age"', $html);
        $this->assertNotNull($productQuery);
        $this->assertStringContainsString('age_category', $productQuery);
    }

    public function test_announcement_links_are_generated_from_hidden_announcement_date_and_setting(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::AgeCategory->value, 'visible' => false],
        ]);
        Option::setDlsiteAgeAppropriateLinksEnabled(true);

        $announced = $this->createProduct(1011, [
            'age_category' => 'ALL_AGES',
            'announce_date' => '2026-09-24 00:00:00',
        ]);
        $ordinary = $this->createProduct(1012, ['age_category' => 'R18']);

        $html = Livewire::test(ProductIndex::class)->html();
        $this->assertProductLinksUseUrl(
            $html,
            $announced,
            "https://www.dlsite.com/home/announce/=/product_id/{$announced->id}.html",
        );
        $this->assertProductLinksUseUrl(
            $html,
            $ordinary,
            "https://www.dlsite.com/maniax/work/=/product_id/{$ordinary->id}.html",
        );

        Option::setDlsiteAnnounceLinksEnabled(false);
        $disabledHtml = Livewire::test(ProductIndex::class)->html();
        $this->assertProductLinksUseUrl(
            $disabledHtml,
            $announced,
            "https://www.dlsite.com/home/work/=/product_id/{$announced->id}.html",
        );
        $this->assertStringNotContainsString("/announce/=/product_id/{$announced->id}.html", $disabledHtml);
    }

    public function test_index_results_skip_dlsite_rating_attributes_when_only_score_or_neither_is_visible(): void
    {
        $this->createProduct(1, ['score' => 9]);
        $results = app(ProductIndexResults::class);

        foreach ([[], ['score']] as $visibleFields) {
            $product = $results->getProducts(
                new ProductIndexFilters,
                Option::INDEX_PER_PAGE_UNLIMITED,
                $visibleFields,
                RatingScale::Ten,
                RatingVisualStyle::ExtendedDLSite,
            )->sole();

            $this->assertEqualsCanonicalizing(
                $visibleFields,
                array_intersect(array_keys($product->getAttributes()), ['score', 'dlsite_rating_5', 'dlsite_rating_10', 'dlsite_rating_count']),
            );
        }
    }

    public function test_index_results_hydrate_rating_attributes_for_visible_columns_scale_and_style(): void
    {
        $this->createProduct(1, [
            'score' => 9,
            'dlsite_rating_5' => '4.75',
            'dlsite_rating_10' => '9.49',
            'dlsite_rating_count' => 1330,
        ]);
        $results = app(ProductIndexResults::class);
        $ratingKeys = ['score', 'dlsite_rating_5', 'dlsite_rating_10', 'dlsite_rating_count'];

        foreach (
            [
                [RatingScale::Five, RatingVisualStyle::Simple, ['dlsite_rating_5']],
                [RatingScale::Ten, RatingVisualStyle::Simple, ['dlsite_rating_10']],
                [RatingScale::Five, RatingVisualStyle::DLSite, ['dlsite_rating_5']],
                [RatingScale::Ten, RatingVisualStyle::DLSite, ['dlsite_rating_5', 'dlsite_rating_10']],
                [RatingScale::Five, RatingVisualStyle::ExtendedDLSite, ['dlsite_rating_5', 'dlsite_rating_count']],
                [RatingScale::Ten, RatingVisualStyle::ExtendedDLSite, ['dlsite_rating_5', 'dlsite_rating_10', 'dlsite_rating_count']],
            ] as [$scale, $style, $dlsiteColumns]
        ) {
            foreach (
                [
                    [['dlsite_rating'], $dlsiteColumns],
                    [['score', 'dlsite_rating'], ['score', ...$dlsiteColumns]],
                    [['rating'], ['score', ...$dlsiteColumns]],
                    [['score', 'dlsite_rating', 'rating'], ['score', ...$dlsiteColumns]],
                ] as [$visibleFields, $expectedColumns]
            ) {
                $product = $results->getProducts(
                    new ProductIndexFilters,
                    Option::INDEX_PER_PAGE_UNLIMITED,
                    $visibleFields,
                    $scale,
                    $style,
                )->sole();

                $this->assertEqualsCanonicalizing(
                    $expectedColumns,
                    array_intersect(array_keys($product->getAttributes()), $ratingKeys),
                    $scale->value . '/' . $style->value . '/' . implode(',', $visibleFields),
                );
            }
        }
    }

    public function test_index_results_hydrate_columns_for_visible_index_fields(): void
    {
        $this->createProduct(1, [
            'work_name' => 'VISIBLE_COLUMNS_WORK',
            'localized_title' => 'VISIBLE_COLUMNS_WORK_EN',
            'notes' => 'VISIBLE_COLUMNS_NOTES',
            'work_image' => 'VISIBLE_COLUMNS_IMAGE',
            'score' => 8,
            'series' => 'VISIBLE_COLUMNS_SERIES',
            'age_category' => 'R18',
            'product_format' => ['MOV', 'SND', 'MS2'],
            'circle' => 'VISIBLE_COLUMNS_CIRCLE',
            'maker_id' => 'RG000000001',
            'description' => 'VISIBLE_COLUMNS_DESCRIPTION',
            'description_localized' => 'VISIBLE_COLUMNS_DESCRIPTION_EN',
            'progress' => 'Listening',
            'priority' => 2,
            'num_re_listen_times' => 3,
            're_listen_value' => 5,
            'start_date' => ['year' => 2025, 'month' => '03', 'day' => '01'],
            'end_date' => ['year' => 2025, 'month' => '03', 'day' => '02'],
            'created_at' => Carbon::parse('2026-03-01 00:00:00'),
        ]);

        $products = app(ProductIndexResults::class)->getProducts(
            new ProductIndexFilters,
            Option::INDEX_PER_PAGE_UNLIMITED,
            [
                ProductField::Image->value,
                ProductField::Title->value,
                ProductField::Score->value,
                ProductField::Series->value,
                ProductField::AgeCategory->value,
                ProductField::ProductFormat->value,
                ProductField::Progress->value,
                ProductField::Circle->value,
                ProductField::Scenario->value,
                ProductField::Illustration->value,
                ProductField::VoiceActor->value,
                ProductField::Author->value,
                ProductField::DescriptionJapanese->value,
                ProductField::DescriptionLocalized->value,
                ProductField::Tags->value,
            ],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
        );

        $product = $products->first();

        $this->assertNotNull($product);

        $attributes = $product->getAttributes();

        $this->assertArrayHasKey('id', $attributes);
        $this->assertArrayHasKey('work_name', $attributes);
        $this->assertFalse($product->relationLoaded('localizations'));
        $this->assertSame('VISIBLE_COLUMNS_WORK', $attributes['work_name']);
        $this->assertSame('VISIBLE_COLUMNS_WORK_EN', $attributes['localized_title']);
        $this->assertArrayHasKey('notes', $attributes);
        $this->assertArrayHasKey('progress', $attributes);
        $this->assertArrayHasKey('work_image', $attributes);
        $this->assertArrayHasKey('score', $attributes);
        $this->assertArrayHasKey('series', $attributes);
        $this->assertArrayHasKey('age_category', $attributes);
        $this->assertArrayHasKey('product_format', $attributes);
        $this->assertArrayHasKey('circle', $attributes);
        $this->assertArrayHasKey('maker_id', $attributes);
        $this->assertArrayHasKey('description', $attributes);
        $this->assertArrayHasKey('localized_description', $attributes);
        $this->assertArrayNotHasKey('priority', $attributes);
        $this->assertArrayNotHasKey('num_re_listen_times', $attributes);
        $this->assertArrayNotHasKey('re_listen_value', $attributes);
        $this->assertArrayNotHasKey('start_date', $attributes);
        $this->assertArrayNotHasKey('end_date', $attributes);
        $this->assertArrayNotHasKey('created_at', $attributes);
        $this->assertArrayNotHasKey('code_number', $attributes);
        $this->assertArrayNotHasKey('start_date_sort', $attributes);
        $this->assertArrayNotHasKey('end_date_sort', $attributes);
    }

    public function test_site_id_is_available_in_optional_index_column_filter_and_sort(): void
    {
        Option::setIndexPerPage(Option::INDEX_PER_PAGE_UNLIMITED);
        Option::setIndexFieldLayout([
            ['field' => ProductField::SiteId->value, 'visible' => true],
        ]);
        Option::setFilterFieldLayout([
            ['field' => ProductField::SiteId->value, 'visible' => true],
        ]);
        Option::setIndexSortFieldLayout([
            ['field' => ProductIndexSortField::SiteId->value, 'visible' => true],
        ]);

        $home = $this->createProduct(1, ['work_name' => 'SITE_HOME', 'site_id' => 'home']);
        $this->createProduct(2, ['work_name' => 'SITE_COMIC', 'site_id' => 'comic']);
        $unknown = $this->createProduct(3, ['work_name' => 'SITE_UNKNOWN', 'site_id' => null]);

        $results = app(ProductIndexResults::class);
        $products = $results->getProducts(ProductIndexFilters::fromQuery([]), Option::INDEX_PER_PAGE_UNLIMITED, [ProductField::SiteId->value], RatingScale::Ten, RatingVisualStyle::Simple);
        $displayValues = $results->displayValues($products, [ProductField::SiteId->value]);
        $this->assertSame('home', $displayValues->get($home->id)['site_id']);
        $this->assertSame('-', $displayValues->get($unknown->id)['site_id']);

        Livewire::test(ProductIndex::class)
            ->assertSee('data-label="Site ID"', false)
            ->assertSee('id="filter_site_id"', false)
            ->assertSee('value="site_id"', false)
            ->set('draft.site_id', ' COMIC ')
            ->call('applyFilters')
            ->assertSet('site_id', 'comic')
            ->assertSee('SITE_COMIC')
            ->assertDontSee('SITE_HOME')
            ->assertDontSee('SITE_UNKNOWN');

        Livewire::withQueryParams(['site_id' => 'hom'])
            ->test(ProductIndex::class)
            ->assertDontSee('SITE_HOME');

        Livewire::withQueryParams([
            'sort_first_field' => ProductIndexSortField::SiteId->value,
            'sort_first_direction' => 'asc',
        ])
            ->test(ProductIndex::class)
            ->assertSeeInOrder(['SITE_COMIC', 'SITE_HOME', 'SITE_UNKNOWN']);
    }

    public function test_individual_and_combined_maker_index_fields_filter_render_and_sort(): void
    {
        $this->createProduct(1, [
            'work_name' => 'MAKER_CIRCLE',
            'circle' => 'Zulu Circle',
            'publisher' => 'Zulu Publisher',
            'brand' => 'Zulu Brand',
        ]);
        $this->createProduct(2, [
            'work_name' => 'MAKER_PUBLISHER',
            'circle' => null,
            'publisher' => 'Alpha Publisher',
            'brand' => null,
        ]);
        $this->createProduct(3, [
            'work_name' => 'MAKER_BRAND',
            'circle' => null,
            'publisher' => null,
            'brand' => 'Beta Brand',
        ]);
        $this->createProduct(4, [
            'work_name' => 'MAKER_EMPTY',
            'circle' => null,
            'publisher' => null,
            'brand' => null,
        ]);
        $results = app(ProductIndexResults::class);
        $names = fn(array $filter): array => $results->getProducts(
            ProductIndexFilters::fromQuery($filter),
            Option::INDEX_PER_PAGE_UNLIMITED,
            [],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
        )->pluck('work_name')->all();

        $this->assertSame(['MAKER_CIRCLE'], $names(['maker_names' => 'Zulu']));
        $this->assertSame(['MAKER_PUBLISHER'], $names(['maker_names' => 'Alpha']));
        $this->assertSame(['MAKER_BRAND'], $names(['maker_names' => 'Beta']));
        $this->assertSame(['MAKER_PUBLISHER'], $names(['publisher' => 'Alpha']));
        $this->assertSame(['MAKER_BRAND'], $names(['brand' => 'Beta']));
        $this->assertSame(['MAKER_CIRCLE'], $names(['circle' => 'Zulu']));
        $this->assertSame([], $names(['maker_names' => 'Alpha', 'brand' => 'Beta']));

        $this->assertSame([
            'MAKER_PUBLISHER',
            'MAKER_BRAND',
            'MAKER_CIRCLE',
            'MAKER_EMPTY',
        ], $names(['sort_first_field' => 'maker_names', 'sort_first_direction' => 'asc']));
        $this->assertSame([
            'MAKER_CIRCLE',
            'MAKER_BRAND',
            'MAKER_PUBLISHER',
            'MAKER_EMPTY',
        ], $names(['sort_first_field' => 'maker_names', 'sort_first_direction' => 'desc']));

        // A combined-cell link must also find the same name stored under another maker field.
        $this->createProduct(5, ['work_name' => 'MAKER_CROSS', 'brand' => 'Zulu Circle']);
        $this->assertSame(['MAKER_CROSS', 'MAKER_CIRCLE'], $names(['maker_names' => 'Zulu Circle']));

        Option::setIndexFieldLayout([
            ['field' => ProductField::MakerNames->value, 'visible' => true],
            ['field' => ProductField::Publisher->value, 'visible' => true],
            ['field' => ProductField::Brand->value, 'visible' => true],
        ]);
        Option::setFilterFieldLayout([
            ['field' => ProductField::MakerNames->value, 'visible' => true],
            ['field' => ProductField::Publisher->value, 'visible' => true],
            ['field' => ProductField::Brand->value, 'visible' => true],
        ]);
        Option::setIndexSortFieldLayout([
            ['field' => ProductIndexSortField::MakerNames->value, 'visible' => true],
        ]);
        Option::setIndexPerPage(Option::INDEX_PER_PAGE_UNLIMITED);
        Livewire::test(ProductIndex::class)
            ->assertSee('data-column="Circle / Publisher / Brand"', false)
            ->assertDontSee('title="Combines the separate Circle, Publisher, and Brand fields into one Index column."', false)
            ->assertSee('href="/?publisher=Zulu%20Publisher"', false)
            ->assertSee('href="/?brand=Zulu%20Brand"', false)
            ->assertSee('href="/?maker_names=Zulu%20Circle"', false)
            ->assertSee('href="/?maker_names=Zulu%20Publisher"', false)
            ->assertSee('href="/?maker_names=Zulu%20Brand"', false)
            ->assertSee('>Zulu Circle</a>, ', false)
            ->assertSee('>Zulu Publisher</a>, ', false)
            ->assertSee('>Zulu Brand</a>', false)
            ->assertDontSee('Circle: Zulu Circle')
            ->assertDontSee('Publisher: Zulu Publisher')
            ->assertDontSee('Brand: Zulu Brand')
            ->assertSee('id="filter_maker_names"', false)
            ->assertSee('value="maker_names"', false)
            ->set('draft.maker_names', 'Alpha')
            ->call('applyFilters')
            ->assertSee('MAKER_PUBLISHER')
            ->assertDontSee('MAKER_BRAND');
    }

    public function test_combined_maker_sql_sort_preserves_primary_secondary_and_page_locations(): void
    {
        $betaHigh = $this->createProduct(1, [
            'work_name' => 'BETA_HIGH',
            'circle' => 'Beta',
            'score' => 9,
        ]);
        $alphaHigh = $this->createProduct(2, [
            'work_name' => 'ALPHA_HIGH',
            'circle' => null,
            'publisher' => 'Alpha',
            'score' => 9,
        ]);
        $alphaLow = $this->createProduct(3, [
            'work_name' => 'ALPHA_LOW',
            'circle' => null,
            'brand' => 'Alpha',
            'score' => 7,
        ]);
        $this->createProduct(4, [
            'work_name' => 'BETA_LOW',
            'circle' => 'Beta',
            'score' => 7,
        ]);
        $emptyHigh = $this->createProduct(5, [
            'work_name' => 'EMPTY_HIGH',
            'circle' => null,
            'score' => 9,
        ]);

        $results = app(ProductIndexResults::class);
        $names = fn(array $query): array => $results->getProducts(
            ProductIndexFilters::fromQuery($query),
            Option::INDEX_PER_PAGE_UNLIMITED,
            [],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
        )->pluck('work_name')->all();

        $makerPrimary = [
            'sort_first_field' => 'maker_names',
            'sort_first_direction' => 'asc',
            'sort_second_field' => 'score',
            'sort_second_direction' => 'desc',
        ];
        // Publisher and Brand must affect MakerNames sorting even when the corresponding columns are hidden.
        $this->assertSame([
            'ALPHA_HIGH',
            'ALPHA_LOW',
            'BETA_HIGH',
            'BETA_LOW',
            'EMPTY_HIGH',
        ], $names($makerPrimary));
        $this->assertSame([
            'BETA_LOW',
            'BETA_HIGH',
            'ALPHA_LOW',
            'ALPHA_HIGH',
            'EMPTY_HIGH',
        ], $names([
            ...$makerPrimary,
            'sort_first_direction' => 'desc',
            'sort_second_direction' => 'asc',
        ]));

        $scorePrimary = [
            'sort_first_field' => 'score',
            'sort_first_direction' => 'desc',
            'sort_second_field' => 'maker_names',
            'sort_second_direction' => 'asc',
        ];
        $this->assertSame([
            'ALPHA_HIGH',
            'BETA_HIGH',
            'EMPTY_HIGH',
            'ALPHA_LOW',
            'BETA_LOW',
        ], $names($scorePrimary));
        $this->assertSame([
            'BETA_HIGH',
            'ALPHA_HIGH',
            'EMPTY_HIGH',
            'BETA_LOW',
            'ALPHA_LOW',
        ], $names([...$scorePrimary, 'sort_second_direction' => 'desc']));

        $filters = ProductIndexFilters::fromQuery($makerPrimary);
        $this->assertSame(1, $results->pageForProduct($filters, $alphaHigh, 2, RatingScale::Ten, []));
        $this->assertSame(2, $results->pageForProduct($filters, $betaHigh, 2, RatingScale::Ten, []));
        $this->assertSame(3, $results->pageForProduct($filters, $emptyHigh, 2, RatingScale::Ten, []));
        $this->assertTrue($results->pageContainsProduct($filters, $emptyHigh, 2, 3, RatingScale::Ten, []));
        $this->assertFalse($results->pageContainsProduct($filters, $emptyHigh, 2, 2, RatingScale::Ten, []));
        $this->assertSame(1, $results->pageForProduct($filters, $alphaLow, 2, RatingScale::Ten, []));

        Option::setIndexPerPage(2);
        Livewire::withQueryParams($makerPrimary)
            ->test(ProductIndex::class)
            ->assertSeeInOrder(['ALPHA_HIGH', 'ALPHA_LOW'])
            ->assertDontSee('BETA_HIGH')
            ->call('nextPage')
            ->assertSeeInOrder(['BETA_HIGH', 'BETA_LOW'])
            ->assertDontSee('ALPHA_HIGH')
            ->call('nextPage')
            ->assertSee('EMPTY_HIGH')
            ->assertDontSee('BETA_HIGH');
    }

    public function test_combined_maker_sort_ignores_blank_names_and_uses_case_insensitive_sql_order(): void
    {
        $this->createProduct(1, [
            'work_name' => 'BETA_BRAND',
            'circle' => null,
            'publisher' => null,
            'brand' => 'Beta',
        ]);
        $this->createProduct(2, [
            'work_name' => 'ALPHA_PUBLISHER',
            'circle' => '   ',
            'publisher' => 'alpha',
        ]);
        $this->createProduct(3, [
            'work_name' => 'BLANK_ONLY',
            'circle' => '  ',
            'publisher' => null,
            'brand' => '',
        ]);
        $this->createProduct(4, [
            'work_name' => 'ZULU_CIRCLE',
            'circle' => 'Zulu',
            'publisher' => 'Aardvark',
        ]);

        $results = app(ProductIndexResults::class);
        $products = fn(string $direction) => $results->getProducts(
            ProductIndexFilters::fromQuery([
                'sort_first_field' => 'maker_names',
                'sort_first_direction' => $direction,
            ]),
            Option::INDEX_PER_PAGE_UNLIMITED,
            [],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
        );

        $this->assertSame([
            'ALPHA_PUBLISHER',
            'BETA_BRAND',
            'ZULU_CIRCLE',
            'BLANK_ONLY',
        ], $products('asc')->pluck('work_name')->all());
        $this->assertSame([
            'ZULU_CIRCLE',
            'BETA_BRAND',
            'ALPHA_PUBLISHER',
            'BLANK_ONLY',
        ], $products('desc')->pluck('work_name')->all());
        // Sorting must not hydrate hidden metadata columns into Index rows.
        $this->assertArrayNotHasKey('circle', $products('asc')->first()->getAttributes());
        $this->assertArrayNotHasKey('publisher', $products('asc')->first()->getAttributes());
        $this->assertArrayNotHasKey('brand', $products('asc')->first()->getAttributes());
    }

    public function test_optional_product_format_column_uses_localized_labels(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::ProductFormat->value, 'visible' => true],
        ]);

        $this->createProduct(1, [
            'product_format' => ['ADV', 'SND', 'MS2', 'MV2'],
        ]);

        app()->setLocale('en');

        Livewire::test(ProductIndex::class)
            ->assertSee('Adventure')
            ->assertSee('Voice')
            ->assertSee('Music')
            ->assertSee('Animation');

        app()->setLocale('ja');

        Livewire::test(ProductIndex::class)
            ->assertSee('アドベンチャー')
            ->assertSee('ボイス')
            ->assertSee('音楽')
            ->assertSee('動画');
    }

    public function test_product_format_filter_searches_canonical_and_custom_values(): void
    {
        Option::setFilterFieldLayout([
            ['field' => ProductField::ProductFormat->value, 'visible' => true],
        ]);

        $this->createProduct(1, [
            'work_name' => 'PRODUCT_FORMAT_PRIMARY_VOICE',
            'product_format' => ['SOU'],
        ]);
        $this->createProduct(2, [
            'work_name' => 'PRODUCT_FORMAT_ADDITIONAL_VOICE',
            'product_format' => ['ADV', 'SND'],
        ]);
        $this->createProduct(3, [
            'work_name' => 'PRODUCT_FORMAT_SIMULATION',
            'product_format' => ['SLN'],
        ]);
        $this->createProduct(4, [
            'work_name' => 'PRODUCT_FORMAT_CUSTOM_AUDIOBOOK',
            'product_format' => ['custom:Audiobook'],
        ]);
        $this->createProduct(5, [
            'work_name' => 'PRODUCT_FORMAT_CUSTOM_THEN_VOICE',
            'product_format' => ['custom:Audiobook', 'SND'],
        ]);
        $this->createProduct(6, [
            'work_name' => 'PRODUCT_FORMAT_CUSTOM_WILDCARDS',
            'product_format' => ['custom:100%_Exact'],
        ]);
        $this->createProduct(7, [
            'work_name' => 'PRODUCT_FORMAT_CUSTOM_WILDCARD_DECOY',
            'product_format' => ['custom:100XXExact'],
        ]);

        Livewire::withQueryParams(['product_format' => 'Voice'])
            ->test(ProductIndex::class)
            ->assertSet('product_format', 'Voice')
            ->assertSee('id="filter_product_format"', false)
            ->assertSee('PRODUCT_FORMAT_PRIMARY_VOICE')
            ->assertSee('PRODUCT_FORMAT_ADDITIONAL_VOICE');

        Livewire::withQueryParams(['product_format' => 'Sim'])
            ->test(ProductIndex::class)
            ->assertSee('PRODUCT_FORMAT_SIMULATION')
            ->assertDontSee('PRODUCT_FORMAT_PRIMARY_VOICE');

        Livewire::withQueryParams(['product_format' => 'book'])
            ->test(ProductIndex::class)
            ->assertSee('PRODUCT_FORMAT_CUSTOM_AUDIOBOOK')
            ->assertSee('PRODUCT_FORMAT_CUSTOM_THEN_VOICE');

        Livewire::withQueryParams(['product_format' => 'SN'])
            ->test(ProductIndex::class)
            ->assertDontSee('PRODUCT_FORMAT_ADDITIONAL_VOICE')
            ->assertDontSee('PRODUCT_FORMAT_CUSTOM_THEN_VOICE');

        Livewire::withQueryParams(['product_format' => '100%_'])
            ->test(ProductIndex::class)
            ->assertSee('PRODUCT_FORMAT_CUSTOM_WILDCARDS')
            ->assertDontSee('PRODUCT_FORMAT_CUSTOM_WILDCARD_DECOY');
    }

    public function test_product_format_sort_orders_by_primary_format_code(): void
    {
        Option::setIndexPerPage(Option::INDEX_PER_PAGE_UNLIMITED);
        Option::setIndexSortFieldLayout([
            ['field' => ProductIndexSortField::ProductFormat->value, 'visible' => true],
        ]);

        $this->createProduct(1, [
            'work_name' => 'PRODUCT_FORMAT_SORT_SOU',
            'product_format' => ['SOU'],
        ]);
        $this->createProduct(2, [
            'work_name' => 'PRODUCT_FORMAT_SORT_ADV',
            'product_format' => ['ADV', 'MS2'],
        ]);
        $this->createProduct(3, [
            'work_name' => 'PRODUCT_FORMAT_SORT_MOV',
            'product_format' => ['MOV'],
        ]);

        Livewire::withQueryParams([
            'sort_first_field' => ProductIndexSortField::ProductFormat->value,
            'sort_first_direction' => 'asc',
        ])
            ->test(ProductIndex::class)
            ->assertSee('value="' . ProductIndexSortField::ProductFormat->value . '"', false)
            ->assertSeeInOrder([
                'PRODUCT_FORMAT_SORT_ADV',
                'PRODUCT_FORMAT_SORT_MOV',
                'PRODUCT_FORMAT_SORT_SOU',
            ]);
    }

    public function test_index_field_layout_can_show_split_hidden_descriptions_and_reorder_columns(): void
    {
        $this->createProduct(1, [
            'work_name' => 'FIELD_LAYOUT_VISIBLE_WORK',
            'description' => 'FIELD_LAYOUT_VISIBLE_JP_DESCRIPTION',
            'description_localized' => 'FIELD_LAYOUT_VISIBLE_EN_DESCRIPTION',
        ]);

        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true],
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true],
            ['field' => ProductField::Score->value, 'visible' => false],
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $products = app(ProductIndexResults::class)->getProducts(
            new ProductIndexFilters,
            Option::INDEX_PER_PAGE_UNLIMITED,
            [ProductField::DescriptionJapanese->value, ProductField::DescriptionLocalized->value],
            RatingScale::Ten,
            RatingVisualStyle::Simple,
        );

        $this->assertArrayHasKey('description', $products->first()->getAttributes());
        $this->assertArrayHasKey('localized_description', $products->first()->getAttributes());

        Livewire::test(ProductIndex::class)
            ->assertSee('FIELD_LAYOUT_VISIBLE_JP_DESCRIPTION')
            ->assertSee('FIELD_LAYOUT_VISIBLE_EN_DESCRIPTION')
            ->assertSeeInOrder(['English Description', 'Japanese Description', 'Tags', 'Series']);
    }

    public function test_index_field_layout_can_show_sortable_created_and_updated_dates(): void
    {
        $this->createProduct(1, [
            'work_name' => 'VISIBLE_TIMESTAMP_COLUMNS',
            'created_at' => Carbon::parse('2026-04-05 06:07:00'),
            'updated_at' => Carbon::parse('2026-08-09 10:11:00'),
        ]);

        Livewire::test(ProductIndex::class)
            ->assertDontSee('2026-04-05 06:07')
            ->assertDontSee('2026-08-09 10:11');

        Option::setIndexFieldLayout([
            ['field' => ProductField::CreatedAt->value, 'visible' => true],
            ['field' => ProductField::UpdatedAt->value, 'visible' => true],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSee('data-column="Added to the site Date"', false)
            ->assertSee('data-column="Updated Date"', false)
            ->assertSee('2026-04-05 06:07')
            ->assertSee('2026-08-09 10:11');
    }

    public function test_announcement_date_index_column_is_hidden_by_default_and_can_be_enabled(): void
    {
        $this->createProduct(1, [
            'work_name' => 'ANNOUNCE_COLUMN_WORK',
            'announce_date' => Carbon::parse('2026-09-24 12:34:00'),
        ]);

        Livewire::test(ProductIndex::class)
            ->assertDontSee('data-column="Scheduled release date"', false)
            ->assertDontSee('2026-09-24 12:34');

        Option::setIndexFieldLayout([
            ['field' => ProductField::AnnouncementDate->value, 'visible' => true],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSee('data-column="Scheduled release date"', false)
            ->assertSee('2026-09-24 12:34');
    }

    public function test_announcement_date_filter_uses_inclusive_calendar_date_range(): void
    {
        $this->createProduct(1, [
            'work_name' => 'ANNOUNCE_BEFORE',
            'announce_date' => Carbon::parse('2026-09-23 23:59:00'),
        ]);
        $this->createProduct(2, [
            'work_name' => 'ANNOUNCE_WITHIN',
            'announce_date' => Carbon::parse('2026-09-24 23:59:00'),
        ]);
        $this->createProduct(3, [
            'work_name' => 'ANNOUNCE_AFTER',
            'announce_date' => Carbon::parse('2026-09-25 00:00:00'),
        ]);
        $this->createProduct(4, [
            'work_name' => 'ANNOUNCE_MISSING',
            'announce_date' => null,
        ]);

        Option::setFilterFieldLayout([
            ['field' => ProductField::AnnouncementDate->value, 'visible' => true],
        ]);

        Livewire::test(ProductIndex::class)
            ->set('draft.announce_date_from', '2026-09-24')
            ->set('draft.announce_date_to', '2026-09-24')
            ->call('applyFilters')
            ->assertSet('announce_date_from', '2026-09-24')
            ->assertSet('announce_date_to', '2026-09-24')
            ->assertSee('ANNOUNCE_WITHIN')
            ->assertDontSee('ANNOUNCE_BEFORE')
            ->assertDontSee('ANNOUNCE_AFTER')
            ->assertDontSee('ANNOUNCE_MISSING');
    }

    public function test_announcement_date_sort_is_optional_and_keeps_null_values_last(): void
    {
        $this->createProduct(1, ['work_name' => 'ANNOUNCE_SORT_EARLY', 'announce_date' => '2026-09-23 12:00:00']);
        $this->createProduct(2, ['work_name' => 'ANNOUNCE_SORT_LATE', 'announce_date' => '2026-09-25 12:00:00']);
        $this->createProduct(3, ['work_name' => 'ANNOUNCE_SORT_NONE', 'announce_date' => null]);

        $this->assertArrayNotHasKey(
            ProductIndexSortField::AnnouncementDate->value,
            Option::productIndexSettings()->indexSortFieldOptions,
        );

        Option::setIndexSortFieldLayout([
            ['field' => ProductIndexSortField::AnnouncementDate->value, 'visible' => true],
        ]);

        Livewire::test(ProductIndex::class)
            ->set('draft.sort_first_field', 'announce_date')
            ->set('draft.sort_first_direction', 'asc')
            ->call('applyFilters')
            ->assertSeeInOrder(['ANNOUNCE_SORT_EARLY', 'ANNOUNCE_SORT_LATE', 'ANNOUNCE_SORT_NONE']);
    }

    public function test_index_content_overflow_keeps_content_without_controls_when_disabled(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Notes->value, 'visible' => true],
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);
        $this->createProduct(1, ['notes' => 'NOTES_WITHOUT_OVERFLOW']);

        Livewire::test(ProductIndex::class)
            ->assertSee('NOTES_WITHOUT_OVERFLOW')
            ->assertDontSee('index-content-overflow__toggle', false);
    }

    public function test_index_title_notes_can_be_hidden_independently_from_the_notes_column(): void
    {
        $product = $this->createProduct(1, ['notes' => 'INDEPENDENT_TITLE_NOTES_SETTING']);

        Livewire::test(ProductIndex::class)
            ->assertSee('INDEPENDENT_TITLE_NOTES_SETTING');

        Option::setIndexFieldLayout([
            ['field' => ProductField::Title->value, 'notes_visible' => false],
            ['field' => ProductField::Notes->value, 'visible' => false],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertDontSee('INDEPENDENT_TITLE_NOTES_SETTING');

        Option::setIndexFieldLayout([
            ['field' => ProductField::Title->value, 'notes_visible' => false],
            ['field' => ProductField::Notes->value, 'visible' => true],
        ]);

        $html = Livewire::test(ProductIndex::class)
            ->assertSee('INDEPENDENT_TITLE_NOTES_SETTING')
            ->assertDontSee('id="index-inline-notes-' . $product->id . '"', false)
            ->html();

        $this->assertSame(1, substr_count($html, 'INDEPENDENT_TITLE_NOTES_SETTING'));
    }

    public function test_enabled_index_content_overflow_targets_render_their_controls_and_stylesheet_hooks(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Notes->value, 'visible' => true],
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);
        $product = $this->createProduct(1, ['notes' => 'INDEPENDENT_OVERFLOW_NOTES']);

        Option::setIndexContentOverflow([
            'inline_notes' => ['enabled' => true, 'height' => '41px'],
            'notes_column' => ['enabled' => true, 'height' => '5rem'],
            'tags' => ['enabled' => true, 'height' => '20vh'],
        ]);

        $html = Livewire::test(ProductIndex::class)->html();

        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new \DOMXPath($document);

        $this->assertSame(3, $xpath->query('//button[contains(@class, "index-content-overflow__toggle")]')->length);

        foreach (
            [
                'index-inline-notes-' . $product->id => 'inline_notes',
                'index-notes-column-' . $product->id => 'notes_column',
                'index-tags-' . $product->id => 'tags',
            ] as $id => $target
        ) {
            $content = $xpath->query('//*[@id="' . $id . '"]')->item(0);
            $this->assertNotNull($content);
            $this->assertSame($target, $content->parentNode->getAttribute('data-overflow-target'));
            $this->assertFalse($content->parentNode->hasAttribute('style'));
            $this->assertSame(1, $xpath->query('//button[@aria-controls="' . $id . '"]')->length);
        }

        $this->assertStringContainsString('Show all', $html);
        $this->assertStringContainsString('Show less', $html);
    }

    public function test_index_content_overflow_controls_only_render_for_enabled_targets(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Notes->value, 'visible' => true],
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);
        $product = $this->createProduct(1, ['notes' => 'NOTES_WITHOUT_HEIGHT_LIMIT']);
        Option::setIndexContentOverflow([
            'tags' => ['enabled' => true, 'height' => '80px'],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSee('NOTES_WITHOUT_HEIGHT_LIMIT')
            ->assertSee('aria-controls="index-tags-' . $product->id . '"', false)
            ->assertDontSee('aria-controls="index-inline-notes-' . $product->id . '"', false)
            ->assertDontSee('aria-controls="index-notes-column-' . $product->id . '"', false);
    }

    public function test_index_layout_can_hide_image_while_title_stays_locked_visible(): void
    {
        $this->createProduct(1, [
            'work_name' => 'LOCKED_TITLE_VISIBLE',
            'work_image' => 'HIDDEN_IMAGE_PATH',
        ]);

        Option::setIndexFieldLayout([
            ['field' => ProductField::Title->value, 'visible' => false],
            ['field' => ProductField::Image->value, 'visible' => false],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSee('LOCKED_TITLE_VISIBLE')
            ->assertSee('data-column="Title"', false)
            ->assertDontSee('data-column="Image"', false)
            ->assertDontSee('HIDDEN_IMAGE_PATH');
    }

    public function test_index_layout_can_reorder_image_before_locked_title(): void
    {
        $this->createProduct(1, ['work_name' => 'REORDERED_IMAGE_TITLE']);

        Option::setIndexFieldLayout([
            ['field' => ProductField::Image->value, 'visible' => true],
            ['field' => ProductField::Title->value, 'visible' => true],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSeeInOrder(['data-column="Image"', 'data-column="Title"'], false)
            ->assertSee('REORDERED_IMAGE_TITLE');
    }

    public function test_index_edit_column_can_be_reordered_and_hidden(): void
    {
        $this->createProduct(1, ['work_name' => 'EDIT_COLUMN_WORK']);

        Option::setIndexFieldLayout([
            ['field' => ProductField::Edit->value, 'visible' => true],
            ['field' => ProductField::Title->value, 'visible' => true],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSeeInOrder(['data-column="Image"', 'data-column="Edit"', 'data-column="Title"'], false)
            ->assertSee('class="product-edit-link"', false);

        Option::setIndexFieldLayout([
            ['field' => ProductField::Title->value, 'visible' => true],
            ['field' => ProductField::Edit->value, 'visible' => false],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertDontSee('data-column="Edit"', false)
            ->assertDontSee('class="product-edit-link"', false);
    }

    public function test_optional_index_columns_render_and_sort_from_visible_headers(): void
    {
        Option::setIndexPerPage(Option::INDEX_PER_PAGE_UNLIMITED);
        Option::setIndexFieldLayout([
            ['field' => ProductField::Notes->value, 'visible' => true],
            ['field' => ProductField::StartDate->value, 'visible' => true],
            ['field' => ProductField::FinishDate->value, 'visible' => true],
            ['field' => ProductField::TotalTimesReListened->value, 'visible' => true],
            ['field' => ProductField::ReListenValue->value, 'visible' => true],
            ['field' => ProductField::Priority->value, 'visible' => true],
        ]);

        $high = $this->createProduct(1, [
            'work_name' => 'OPTIONAL_COLUMNS_HIGH',
            'notes' => 'OPTIONAL_VISIBLE_NOTES',
            'start_date' => ['year' => 2026, 'month' => '01', 'day' => '02'],
            'end_date' => ['year' => 2026, 'month' => '02', 'day' => '03'],
            'num_re_listen_times' => 4,
            're_listen_value' => 5,
            'priority' => 2,
        ]);
        $low = $this->createProduct(2, [
            'work_name' => 'OPTIONAL_COLUMNS_LOW',
            'priority' => 0,
        ]);

        Livewire::test(ProductIndex::class)
            ->assertViewHas('indexColumns', function (array $columns): bool {
                $sortFields = array_column($columns, 'sort_field', 'field');
                $expected = [
                    'notes' => null,
                    'start_date' => 'start_date',
                    'end_date' => 'end_date',
                    'num_re_listen_times' => 'num_re_listen_times',
                    're_listen_value' => 're_listen_value',
                    'priority' => 'priority',
                ];

                $this->assertSame($expected, array_intersect_key($sortFields, $expected));

                return true;
            })
            ->assertViewHas('products', function ($products) use ($high, $low): bool {
                $this->assertSame([$low->id, $high->id], $products->modelKeys());
                $shown = $products->firstWhere('id', $high->id);
                foreach (['notes', 'start_date', 'end_date', 'num_re_listen_times', 're_listen_value', 'priority'] as $field) {
                    $this->assertEquals($high->$field, $shown->$field);
                }

                return true;
            })
            ->assertSee('OPTIONAL_VISIBLE_NOTES')
            ->assertSeeInOrder(['OPTIONAL_COLUMNS_LOW', 'OPTIONAL_COLUMNS_HIGH'])
            ->call('sortByHeader', ProductIndexSortField::Priority->value)
            ->assertViewHas('products', fn($products): bool => $products->modelKeys() === [$high->id, $low->id])
            ->assertSeeHtmlInOrder(['OPTIONAL_COLUMNS_HIGH', 'OPTIONAL_COLUMNS_LOW'])
            ->call('sortByHeader', ProductIndexSortField::Priority->value)
            ->assertViewHas('products', fn($products): bool => $products->modelKeys() === [$low->id, $high->id]);
    }

    public function test_contributor_and_circle_index_headers_are_sortable_when_visible(): void
    {
        Option::setIndexPerPage(Option::INDEX_PER_PAGE_UNLIMITED);
        Option::setIndexFieldLayout([
            ['field' => ProductField::Circle->value, 'visible' => true],
            ['field' => ProductField::Scenario->value, 'visible' => true],
        ]);

        $zeta = $this->createProduct(1, [
            'work_name' => 'CONTRIBUTOR_SORT_ZETA',
            'circle' => 'Fallback Zeta',
        ]);
        $alpha = $this->createProduct(2, [
            'work_name' => 'CONTRIBUTOR_SORT_ALPHA',
            'circle' => 'Fallback Alpha',
        ]);

        app(ProductContributorSync::class)->sync($zeta, [
            ProductContributorRole::Scenario->value => ['Zeta Scenario'],
        ]);
        app(ProductContributorSync::class)->sync($alpha, [
            ProductContributorRole::Scenario->value => ['Alpha Scenario'],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSeeInOrder(['CONTRIBUTOR_SORT_ALPHA', 'CONTRIBUTOR_SORT_ZETA'])
            ->call('sortByHeader', ProductIndexSortField::Scenario->value)
            ->assertSeeInOrder(['CONTRIBUTOR_SORT_ZETA', 'CONTRIBUTOR_SORT_ALPHA']);

        Livewire::test(ProductIndex::class)
            ->call('sortByHeader', ProductIndexSortField::Circle->value)
            ->assertSeeInOrder(['CONTRIBUTOR_SORT_ZETA', 'CONTRIBUTOR_SORT_ALPHA']);
    }

    public function test_index_row_data_renders_contributors_and_tags(): void
    {
        $product = $this->createProduct(1, [
            'work_name' => 'ROW_DATA_WORK',
        ]);
        $genre = Genre::query()->create([
            'title' => 'ROW_DATA_TAG',
            'description' => null,
        ]);

        app(ProductGenreSync::class)->syncCustom($product, [$genre->getKey()]);
        app(ProductContributorSync::class)->sync($product, [
            ProductContributorRole::VoiceActor->value => ['ROW_DATA_VOICE'],
        ]);

        Option::setIndexFieldLayout([
            ['field' => 'voice_actor', 'visible' => true],
            ['field' => 'tags', 'visible' => true],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSee('ROW_DATA_WORK')
            ->assertSee('ROW_DATA_VOICE')
            ->assertSee('ROW_DATA_TAG');
    }

    public function test_index_tags_column_renders_configured_tag_buckets(): void
    {
        $product = $this->createProduct(1, [
            'work_name' => 'SPLIT_INDEX_TAG_WORK',
        ]);
        $customGenre = Genre::query()->create([
            'title' => 'SPLIT_INDEX_CUSTOM_TAG',
            'description' => null,
        ]);
        $englishGenre = Genre::query()->create([
            'title' => 'SPLIT_INDEX_FETCHED_EN_TAG',
            'description' => null,
        ]);
        $japaneseGenre = Genre::query()->create([
            'title' => 'SPLIT_INDEX_FETCHED_JP_TAG',
            'description' => null,
        ]);
        $sharedGenre = Genre::query()->create([
            'title' => 'SPLIT_INDEX_FETCHED_SHARED_TAG',
            'description' => null,
        ]);

        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::English->value => [$englishGenre->getKey(), $sharedGenre->getKey()],
            DlsiteLanguage::Japanese->value => [$japaneseGenre->getKey(), $sharedGenre->getKey()],
        ], [$customGenre->getKey()]);

        Option::setIndexFieldLayout([
            [
                'field' => ProductField::Tags->value,
                'custom_visible' => true,
                'fetched_visible' => true,
            ],
        ]);

        $component = Livewire::test(ProductIndex::class)
            ->assertSee('SPLIT_INDEX_CUSTOM_TAG')
            ->assertSee('SPLIT_INDEX_FETCHED_EN_TAG')
            ->assertSee('SPLIT_INDEX_FETCHED_SHARED_TAG')
            ->assertDontSee('SPLIT_INDEX_FETCHED_JP_TAG');

        $this->assertSame(1, substr_count($component->html(), 'SPLIT_INDEX_FETCHED_SHARED_TAG'));

        Option::setIndexFieldLayout([
            [
                'field' => ProductField::Tags->value,
                'custom_visible' => true,
                'fetched_visible' => false,
            ],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSee('SPLIT_INDEX_CUSTOM_TAG')
            ->assertDontSee('SPLIT_INDEX_FETCHED_EN_TAG')
            ->assertDontSee('SPLIT_INDEX_FETCHED_SHARED_TAG');

        Option::setIndexFieldLayout([
            [
                'field' => ProductField::Tags->value,
                'custom_visible' => false,
                'fetched_visible' => true,
            ],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertDontSee('SPLIT_INDEX_CUSTOM_TAG')
            ->assertSee('SPLIT_INDEX_FETCHED_EN_TAG')
            ->assertSee('SPLIT_INDEX_FETCHED_SHARED_TAG')
            ->assertDontSee('SPLIT_INDEX_FETCHED_JP_TAG');

        Option::setIndexFieldLayout([
            [
                'field' => ProductField::Tags->value,
                'custom_visible' => false,
                'fetched_visible' => false,
            ],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertDontSee('SPLIT_INDEX_CUSTOM_TAG')
            ->assertDontSee('SPLIT_INDEX_FETCHED_EN_TAG');
    }

    public function test_index_can_use_a_manual_fetched_tag_language_independent_from_the_ui_language(): void
    {
        App::setLocale(UiLanguage::English->value);
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);

        $product = $this->createProduct(1, [
            'work_name' => 'SPLIT_JA_INDEX_TAG_WORK',
        ]);
        $customGenre = Genre::query()->create([
            'title' => 'SPLIT_JA_INDEX_CUSTOM_TAG',
            'description' => null,
        ]);
        $englishGenre = Genre::query()->create([
            'title' => 'SPLIT_JA_INDEX_FETCHED_EN_TAG',
            'description' => null,
        ]);
        $japaneseGenre = Genre::query()->create([
            'title' => 'SPLIT_JA_INDEX_FETCHED_JP_TAG',
            'description' => null,
        ]);
        $sharedGenre = Genre::query()->create([
            'title' => 'SPLIT_JA_INDEX_FETCHED_SHARED_TAG',
            'description' => null,
        ]);

        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::English->value => [$englishGenre->getKey(), $sharedGenre->getKey()],
            DlsiteLanguage::Japanese->value => [$japaneseGenre->getKey(), $sharedGenre->getKey()],
        ], [$customGenre->getKey()]);

        Option::setIndexFieldLayout([
            [
                'field' => ProductField::Tags->value,
                'custom_visible' => true,
                'fetched_visible' => true,
            ],
        ]);

        $component = Livewire::test(ProductIndex::class)
            ->assertSee('SPLIT_JA_INDEX_CUSTOM_TAG')
            ->assertSee('SPLIT_JA_INDEX_FETCHED_JP_TAG')
            ->assertSee('SPLIT_JA_INDEX_FETCHED_SHARED_TAG')
            ->assertDontSee('SPLIT_JA_INDEX_FETCHED_EN_TAG');

        $this->assertSame(1, substr_count($component->html(), 'SPLIT_JA_INDEX_FETCHED_SHARED_TAG'));

        Option::setIndexFieldLayout([
            [
                'field' => ProductField::Tags->value,
                'custom_visible' => false,
                'fetched_visible' => true,
            ],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertDontSee('SPLIT_JA_INDEX_CUSTOM_TAG')
            ->assertSee('SPLIT_JA_INDEX_FETCHED_JP_TAG')
            ->assertSee('SPLIT_JA_INDEX_FETCHED_SHARED_TAG')
            ->assertDontSee('SPLIT_JA_INDEX_FETCHED_EN_TAG');
    }

    public function test_general_search_uses_both_tag_buckets_when_any_index_tag_bucket_is_visible(): void
    {
        $customProduct = $this->createProduct(1, [
            'work_name' => 'SPLIT_SEARCH_CUSTOM_WORK',
        ]);
        $fetchedProduct = $this->createProduct(2, [
            'work_name' => 'SPLIT_SEARCH_FETCHED_WORK',
        ]);
        $customGenre = Genre::query()->create([
            'title' => 'SPLIT_SEARCH_CUSTOM_TAG',
            'description' => null,
        ]);
        $englishGenre = Genre::query()->create([
            'title' => 'SPLIT_SEARCH_FETCHED_EN_TAG',
            'description' => null,
        ]);

        app(ProductGenreSync::class)->syncCustom($customProduct, [$customGenre->getKey()]);
        app(ProductGenreSync::class)->sync($fetchedProduct, [
            DlsiteLanguage::English->value => [$englishGenre->getKey()],
        ], []);

        Option::setIndexFieldLayout([
            [
                'field' => ProductField::Tags->value,
                'custom_visible' => true,
                'fetched_visible' => false,
            ],
        ]);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', 'SPLIT_SEARCH_FETCHED_EN_TAG')
            ->call('applySearch')
            ->assertSee('SPLIT_SEARCH_FETCHED_WORK')
            ->assertDontSee('SPLIT_SEARCH_CUSTOM_WORK');

        Option::setIndexFieldLayout([
            [
                'field' => ProductField::Tags->value,
                'custom_visible' => false,
                'fetched_visible' => false,
            ],
        ]);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', 'SPLIT_SEARCH_CUSTOM_TAG')
            ->call('applySearch')
            ->assertDontSee('SPLIT_SEARCH_CUSTOM_WORK')
            ->assertDontSee('SPLIT_SEARCH_FETCHED_WORK');
    }

    public function test_index_search_filters_and_tag_links_use_the_current_fetched_language(): void
    {
        Option::setIndexFieldLayout([
            [
                'field' => ProductField::Tags->value,
                'custom_visible' => true,
                'fetched_visible' => true,
            ],
        ]);

        $customProduct = $this->createProduct(1, ['work_name' => 'LOCALE_CUSTOM_WORK']);
        $englishProduct = $this->createProduct(2, ['work_name' => 'LOCALE_EN_WORK']);
        $japaneseProduct = $this->createProduct(3, ['work_name' => 'LOCALE_JP_WORK']);
        $sharedProduct = $this->createProduct(4, ['work_name' => 'LOCALE_SHARED_WORK']);
        $customGenre = Genre::resolveByTitle('LOCALE_CUSTOM_TAG');
        $englishGenre = Genre::resolveByTitle('LOCALE_EN_TAG');
        $japaneseGenre = Genre::resolveByTitle('LOCALE_JP_TAG');
        $sharedGenre = Genre::resolveByTitle('LOCALE_SHARED_TAG');

        app(ProductGenreSync::class)->syncCustom($customProduct, [$customGenre->getKey()]);
        app(ProductGenreSync::class)->sync($englishProduct, [
            DlsiteLanguage::English->value => [$englishGenre->getKey()],
        ], []);
        app(ProductGenreSync::class)->sync($japaneseProduct, [
            DlsiteLanguage::Japanese->value => [$japaneseGenre->getKey()],
        ], []);
        app(ProductGenreSync::class)->sync($sharedProduct, [
            DlsiteLanguage::English->value => [$sharedGenre->getKey()],
            DlsiteLanguage::Japanese->value => [$sharedGenre->getKey()],
        ], []);

        $this->assertIndexUsesFetchedLanguage(
            UiLanguage::English,
            $customGenre,
            $englishGenre,
            $japaneseGenre,
            $sharedGenre,
            'LOCALE_EN_TAG',
            'LOCALE_JP_TAG',
            'LOCALE_EN_WORK',
            'LOCALE_JP_WORK',
        );
        $this->assertIndexUsesFetchedLanguage(
            UiLanguage::Japanese,
            $customGenre,
            $japaneseGenre,
            $englishGenre,
            $sharedGenre,
            'LOCALE_JP_TAG',
            'LOCALE_EN_TAG',
            'LOCALE_JP_WORK',
            'LOCALE_EN_WORK',
        );
    }

    public function test_index_tag_links_use_prepared_base_url_and_replace_current_genre_filter(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $emptyQueryProduct = $this->createProduct(1, [
            'work_name' => 'TAG_LINK_EMPTY_QUERY_WORK',
        ]);
        $emptyQueryGenre = Genre::query()->create([
            'title' => 'TAG_LINK_EMPTY_QUERY_GENRE',
            'description' => null,
        ]);

        app(ProductGenreSync::class)->syncCustom($emptyQueryProduct, [$emptyQueryGenre->getKey()]);

        Livewire::test(ProductIndex::class)
            ->assertSee('href="/?genre=' . $emptyQueryGenre->getKey() . '"', false);

        $currentGenre = Genre::query()->create([
            'title' => 'TAG_LINK_CURRENT_GENRE',
            'description' => null,
        ]);
        $linkedGenre = Genre::query()->create([
            'title' => 'TAG_LINK_LINKED_GENRE',
            'description' => null,
        ]);
        $filteredProduct = $this->createProduct(2, [
            'work_name' => 'rain TAG_LINK_FILTERED_WORK',
            'progress' => 'Listening',
            'series' => 'SERIES_ALPHA',
        ]);

        app(ProductGenreSync::class)->syncCustom($filteredProduct, [
            $currentGenre->getKey(),
            $linkedGenre->getKey(),
        ]);

        Livewire::withQueryParams([
            'genre' => (string) $currentGenre->getKey(),
            'search' => 'rain',
            'series' => 'SERIES_ALPHA',
            'progress' => 'Listening',
            'sort_first_field' => 'score',
            'sort_first_direction' => 'asc',
        ])
            ->test(ProductIndex::class)
            ->assertSee(
                'href="/?search=rain&amp;series=SERIES_ALPHA&amp;progress=Listening&amp;sort_first_field=score&amp;sort_first_direction=asc&amp;genre='
                    . $linkedGenre->getKey()
                    . '"',
                false,
            )
            ->assertDontSee('genre=' . $currentGenre->getKey() . '&amp;genre=', false);
    }

    public function test_index_tag_chips_default_to_alphabetical_order_without_group_ordering(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $product = $this->createProduct(1, ['work_name' => 'TAG_PLAIN_ORDER_WORK']);
        $firstGroup = GenreGroup::query()->create([
            'title' => 'Plain First Group',
            'description' => null,
            'order' => 1,
        ]);
        $secondGroup = GenreGroup::query()->create([
            'title' => 'Plain Second Group',
            'description' => null,
            'order' => 2,
        ]);
        $alphaGroupedTag = Genre::query()->create([
            'title' => 'TAG_PLAIN_ORDER_ALPHA_GROUPED',
            'description' => null,
        ]);
        $middleUngroupedTag = Genre::query()->create([
            'title' => 'TAG_PLAIN_ORDER_MIDDLE_UNGROUPED',
            'description' => null,
        ]);
        $zuluGroupedTag = Genre::query()->create([
            'title' => 'TAG_PLAIN_ORDER_ZZZ_GROUPED',
            'description' => null,
        ]);
        $this->attachTagToGroup($secondGroup, $alphaGroupedTag, 10);
        $this->attachTagToGroup($firstGroup, $zuluGroupedTag, 1);

        app(ProductGenreSync::class)->syncCustom($product, [
            $zuluGroupedTag->getKey(),
            $middleUngroupedTag->getKey(),
            $alphaGroupedTag->getKey(),
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSeeInOrder([
                'TAG_PLAIN_ORDER_WORK',
                'TAG_PLAIN_ORDER_ALPHA_GROUPED',
                'TAG_PLAIN_ORDER_MIDDLE_UNGROUPED',
                'TAG_PLAIN_ORDER_ZZZ_GROUPED',
            ]);
    }

    public function test_index_tag_chips_follow_group_order_and_tag_order_with_ungrouped_alphabetical_when_enabled(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);
        Option::setTagLibraryIndexGroupOrderingEnabled(true);

        $product = $this->createProduct(1, ['work_name' => 'TAG_ORDER_WORK']);
        $secondGroup = GenreGroup::query()->create([
            'title' => 'Second Group',
            'description' => null,
            'order' => 2,
        ]);
        $firstGroup = GenreGroup::query()->create([
            'title' => 'First Group',
            'description' => null,
            'order' => 1,
        ]);
        $alphaUngrouped = Genre::query()->create([
            'title' => 'TAG_ORDER_ALPHA_UNGROUPED',
            'description' => null,
        ]);
        $zuluUngrouped = Genre::query()->create([
            'title' => 'TAG_ORDER_ZZZ_UNGROUPED',
            'description' => null,
        ]);
        $firstGroupSecondTag = Genre::query()->create([
            'title' => 'TAG_ORDER_FIRST_GROUP_SECOND',
            'description' => null,
        ]);
        $firstGroupFirstTag = Genre::query()->create([
            'title' => 'TAG_ORDER_FIRST_GROUP_FIRST',
            'description' => null,
        ]);
        $secondGroupTag = Genre::query()->create([
            'title' => 'TAG_ORDER_SECOND_GROUP',
            'description' => null,
        ]);
        $multiGroupTag = Genre::query()->create([
            'title' => 'TAG_ORDER_MULTI_GROUP',
            'description' => null,
        ]);
        $this->attachTagToGroup($firstGroup, $firstGroupSecondTag, 2);
        $this->attachTagToGroup($firstGroup, $firstGroupFirstTag, 1);
        $this->attachTagToGroup($firstGroup, $multiGroupTag, 3);
        $this->attachTagToGroup($secondGroup, $secondGroupTag, 1);
        $this->attachTagToGroup($secondGroup, $multiGroupTag, 0);

        app(ProductGenreSync::class)->syncCustom($product, [
            $zuluUngrouped->getKey(),
            $alphaUngrouped->getKey(),
            $firstGroupSecondTag->getKey(),
            $firstGroupFirstTag->getKey(),
            $secondGroupTag->getKey(),
            $multiGroupTag->getKey(),
        ]);

        $component = Livewire::test(ProductIndex::class)
            ->assertSeeInOrder([
                'TAG_ORDER_WORK',
                'TAG_ORDER_FIRST_GROUP_FIRST',
                'TAG_ORDER_FIRST_GROUP_SECOND',
                'TAG_ORDER_MULTI_GROUP',
                'TAG_ORDER_SECOND_GROUP',
                'TAG_ORDER_ALPHA_UNGROUPED',
                'TAG_ORDER_ZZZ_UNGROUPED',
            ]);

        $this->assertSame(1, substr_count($component->html(), 'TAG_ORDER_MULTI_GROUP'));
    }

    public function test_index_group_ordering_keeps_saved_tag_order_within_group(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);
        Option::setTagLibraryIndexGroupOrderingEnabled(true);

        $product = $this->createProduct(1, ['work_name' => 'TAG_ALPHA_ORDER_WORK']);
        $group = GenreGroup::query()->create([
            'title' => 'Alphabetical Group',
            'description' => null,
            'order' => 1,
        ]);
        $firstTag = Genre::query()->create([
            'title' => 'Zzz Ordered First Tag',
            'description' => null,
        ]);
        $secondTag = Genre::query()->create([
            'title' => 'Alpha Ordered Second Tag',
            'description' => null,
        ]);

        $this->attachTagToGroup($group, $firstTag, 1);
        $this->attachTagToGroup($group, $secondTag, 2);

        app(ProductGenreSync::class)->syncCustom($product, [
            $secondTag->getKey(),
            $firstTag->getKey(),
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSeeInOrder([
                'TAG_ALPHA_ORDER_WORK',
                'Zzz Ordered First Tag',
                'Alpha Ordered Second Tag',
            ]);
    }

    public function test_index_tag_chips_use_group_title_to_break_equal_group_order_ties(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);
        Option::setTagLibraryIndexGroupOrderingEnabled(true);

        $product = $this->createProduct(1, ['work_name' => 'TAG_TIE_WORK']);
        $alphaGroup = GenreGroup::query()->create([
            'title' => 'Alpha Tie Group',
            'description' => null,
            'order' => 1,
        ]);
        $zuluGroup = GenreGroup::query()->create([
            'title' => 'Zulu Tie Group',
            'description' => null,
            'order' => 1,
        ]);
        $alphaTag = Genre::query()->create([
            'title' => 'TAG_TIE_ALPHA_OTHER',
            'description' => null,
        ]);
        $zuluTag = Genre::query()->create([
            'title' => 'TAG_TIE_AAA_ZULU_OTHER',
            'description' => null,
        ]);
        $multiGroupTag = Genre::query()->create([
            'title' => 'TAG_TIE_ZZZ_SHARED',
            'description' => null,
        ]);

        $this->attachTagToGroup($zuluGroup, $zuluTag, 1);
        $this->attachTagToGroup($zuluGroup, $multiGroupTag, 1);
        $this->attachTagToGroup($alphaGroup, $alphaTag, 1);
        $this->attachTagToGroup($alphaGroup, $multiGroupTag, 1);

        app(ProductGenreSync::class)->syncCustom($product, [
            $zuluTag->getKey(),
            $alphaTag->getKey(),
            $multiGroupTag->getKey(),
        ]);

        $component = Livewire::test(ProductIndex::class)
            ->assertSeeInOrder([
                'TAG_TIE_WORK',
                'TAG_TIE_ALPHA_OTHER',
                'TAG_TIE_ZZZ_SHARED',
                'TAG_TIE_AAA_ZULU_OTHER',
            ]);

        $this->assertSame(1, substr_count($component->html(), 'TAG_TIE_ZZZ_SHARED'));
    }

    public function test_index_tag_chips_support_a_group_created_with_a_null_order(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $product = $this->createProduct(1, ['work_name' => 'TAG_NULL_ORDER_WORK']);
        $group = GenreGroup::query()->create([
            'title' => 'Null Order Index Group',
            'description' => null,
            'order' => null,
        ]);
        $grouped = Genre::query()->create([
            'title' => 'TAG_NULL_ORDER_GROUPED',
            'description' => null,
        ]);
        $ungrouped = Genre::query()->create([
            'title' => 'TAG_NULL_ORDER_UNGROUPED',
            'description' => null,
        ]);
        $this->attachTagToGroup($group, $grouped, 1);

        app(ProductGenreSync::class)->syncCustom($product, [
            $ungrouped->getKey(),
            $grouped->getKey(),
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSeeInOrder([
                'TAG_NULL_ORDER_WORK',
                'TAG_NULL_ORDER_GROUPED',
                'TAG_NULL_ORDER_UNGROUPED',
            ]);

        $this->assertNotNull($group->refresh()->order);
    }

    public function test_index_tag_chips_respect_tag_and_group_hidden_settings(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $product = $this->createProduct(1, ['work_name' => 'TAG_HIDE_WORK']);
        $hiddenGroup = GenreGroup::query()->create([
            'title' => 'Hidden Group',
            'description' => null,
            'order' => 1,
            'hidden_on_index' => true,
        ]);
        $visibleGroup = GenreGroup::query()->create([
            'title' => 'Visible Group',
            'description' => null,
            'order' => 2,
            'hidden_on_index' => false,
        ]);
        $secondVisibleGroup = GenreGroup::query()->create([
            'title' => 'Second Visible Group',
            'description' => null,
            'order' => 3,
            'hidden_on_index' => false,
        ]);
        $visibleTag = Genre::query()->create([
            'title' => 'TAG_HIDE_VISIBLE',
            'description' => null,
            'hidden_on_index' => false,
        ]);
        $hiddenTag = Genre::query()->create([
            'title' => 'TAG_HIDE_BY_TAG',
            'description' => null,
            'hidden_on_index' => true,
        ]);
        $hiddenByGroup = Genre::query()->create([
            'title' => 'TAG_HIDE_BY_GROUP',
            'description' => null,
            'hidden_on_index' => false,
        ]);
        $visibleThroughSecondGroup = Genre::query()->create([
            'title' => 'TAG_HIDE_VISIBLE_THROUGH_SECOND_GROUP',
            'description' => null,
            'hidden_on_index' => false,
        ]);
        $duplicateGroupTag = Genre::query()->create([
            'title' => 'TAG_HIDE_DUPLICATE_GROUPS',
            'description' => null,
            'hidden_on_index' => false,
        ]);
        $duplicateVisibleGroupTag = Genre::query()->create([
            'title' => 'TAG_HIDE_DUPLICATE_VISIBLE_GROUPS',
            'description' => null,
            'hidden_on_index' => false,
        ]);
        $this->attachTagToGroup($hiddenGroup, $hiddenByGroup, 1);
        $this->attachTagToGroup($hiddenGroup, $visibleThroughSecondGroup, 2);
        $this->attachTagToGroup($visibleGroup, $visibleThroughSecondGroup, 1);
        $this->attachTagToGroup($visibleGroup, $duplicateGroupTag, 2);
        $this->attachTagToGroup($hiddenGroup, $duplicateGroupTag, 3);
        $this->attachTagToGroup($visibleGroup, $duplicateVisibleGroupTag, 4);
        $this->attachTagToGroup($secondVisibleGroup, $duplicateVisibleGroupTag, 1);

        app(ProductGenreSync::class)->syncCustom($product, [
            $visibleTag->getKey(),
            $hiddenTag->getKey(),
            $hiddenByGroup->getKey(),
            $visibleThroughSecondGroup->getKey(),
            $duplicateGroupTag->getKey(),
            $duplicateVisibleGroupTag->getKey(),
        ]);

        $component = Livewire::test(ProductIndex::class)
            ->assertSee('TAG_HIDE_VISIBLE')
            ->assertSee('TAG_HIDE_DUPLICATE_VISIBLE_GROUPS')
            ->assertDontSee('TAG_HIDE_BY_TAG')
            ->assertDontSee('TAG_HIDE_BY_GROUP')
            ->assertDontSee('TAG_HIDE_VISIBLE_THROUGH_SECOND_GROUP')
            ->assertDontSee('TAG_HIDE_DUPLICATE_GROUPS');

        $this->assertSame(1, substr_count($component->html(), 'TAG_HIDE_DUPLICATE_VISIBLE_GROUPS'));
    }

    public function test_index_tag_chips_render_tag_colors_when_surface_is_enabled(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $product = $this->createProduct(1, ['work_name' => 'INDEX_COLOR_WORK']);
        $genre = Genre::query()->create([
            'title' => 'INDEX_COLOR_TAG',
            'description' => null,
            'color' => '#aa3366',
            'text_color' => '#111111',
        ]);

        app(ProductGenreSync::class)->syncCustom($product, [$genre->getKey()]);

        Livewire::test(ProductIndex::class)
            ->assertSee('INDEX_COLOR_TAG')
            ->assertSee('index-tag-chip--background-colored', false)
            ->assertSee('index-tag-chip--text-colored', false)
            ->assertSee('--tag-color: #aa3366;', false)
            ->assertSee('--tag-text-color: #111111;', false);
    }

    public function test_index_tag_background_color_does_not_apply_font_color_class(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $product = $this->createProduct(1, ['work_name' => 'INDEX_BACKGROUND_ONLY_WORK']);
        $genre = Genre::query()->create([
            'title' => 'INDEX_BACKGROUND_ONLY_TAG',
            'description' => null,
            'color' => '#aa3366',
            'text_color' => null,
        ]);

        app(ProductGenreSync::class)->syncCustom($product, [$genre->getKey()]);

        Livewire::test(ProductIndex::class)
            ->assertSee('INDEX_BACKGROUND_ONLY_TAG')
            ->assertSee('index-tag-chip--background-colored', false)
            ->assertDontSee('index-tag-chip--text-colored', false)
            ->assertSee('--tag-color: #aa3366;', false)
            ->assertDontSee('--tag-text-color:', false);
    }

    public function test_index_tag_font_color_does_not_apply_background_color_class(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $product = $this->createProduct(1, ['work_name' => 'INDEX_FONT_ONLY_WORK']);
        $genre = Genre::query()->create([
            'title' => 'INDEX_FONT_ONLY_TAG',
            'description' => null,
            'color' => null,
            'text_color' => '#111111',
        ]);

        app(ProductGenreSync::class)->syncCustom($product, [$genre->getKey()]);

        Livewire::test(ProductIndex::class)
            ->assertSee('INDEX_FONT_ONLY_TAG')
            ->assertDontSee('index-tag-chip--background-colored', false)
            ->assertSee('index-tag-chip--text-colored', false)
            ->assertDontSee('--tag-color:', false)
            ->assertSee('--tag-text-color: #111111;', false);
    }

    public function test_index_tag_colors_can_be_disabled(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);
        Option::setTagColorSurfaces([Option::TAG_COLOR_SURFACE_INDEX => false]);

        $product = $this->createProduct(1, ['work_name' => 'INDEX_COLOR_DISABLED_WORK']);
        $genre = Genre::query()->create([
            'title' => 'INDEX_COLOR_DISABLED_TAG',
            'description' => null,
            'color' => '#aa3366',
            'text_color' => '#111111',
        ]);

        app(ProductGenreSync::class)->syncCustom($product, [$genre->getKey()]);

        Livewire::test(ProductIndex::class)
            ->assertSee('INDEX_COLOR_DISABLED_TAG')
            ->assertDontSee('index-tag-chip--background-colored', false)
            ->assertDontSee('index-tag-chip--text-colored', false)
            ->assertDontSee('--tag-color: #aa3366;', false)
            ->assertDontSee('--tag-text-color: #111111;', false);
    }

    public function test_index_tag_color_loading_is_skipped_when_no_colors_are_configured(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $product = $this->createProduct(1, ['work_name' => 'INDEX_NO_COLOR_FAST_PATH_WORK']);
        $genre = Genre::query()->create([
            'title' => 'INDEX_NO_COLOR_FAST_PATH_TAG',
            'description' => null,
            'color' => null,
            'text_color' => null,
        ]);

        app(ProductGenreSync::class)->syncCustom($product, [$genre->getKey()]);

        DB::enableQueryLog();

        Livewire::test(ProductIndex::class)
            ->assertSee('INDEX_NO_COLOR_FAST_PATH_TAG')
            ->assertDontSee('index-tag-chip--background-colored', false)
            ->assertDontSee('index-tag-chip--text-colored', false)
            ->assertDontSee('--tag-color:', false)
            ->assertDontSee('--tag-text-color:', false);

        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        $this->assertStringNotContainsString('tag_color', $queries);
        $this->assertStringNotContainsString('tag_text_color', $queries);
        $this->assertStringNotContainsString('genre_group_genre`.`genre_id` in', $queries);
    }

    public function test_index_tag_chips_use_first_ordered_group_color_over_tag_color(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $product = $this->createProduct(1, ['work_name' => 'INDEX_GROUP_COLOR_WORK']);
        $plainFirstGroup = GenreGroup::query()->create([
            'title' => 'Plain First Index Color Group',
            'description' => null,
            'order' => 1,
            'color' => null,
        ]);
        $laterGroup = GenreGroup::query()->create([
            'title' => 'Later Color Group',
            'description' => null,
            'order' => 3,
            'color' => '#445566',
        ]);
        $firstGroup = GenreGroup::query()->create([
            'title' => 'First Color Group',
            'description' => null,
            'order' => 2,
            'color' => '#112233',
            'text_color' => '#eeeeee',
        ]);
        $genre = Genre::query()->create([
            'title' => 'INDEX_GROUP_COLOR_TAG',
            'description' => null,
            'color' => '#aa3366',
            'text_color' => '#111111',
        ]);

        $this->attachTagToGroup($plainFirstGroup, $genre, 1);
        $this->attachTagToGroup($laterGroup, $genre, 1);
        $this->attachTagToGroup($firstGroup, $genre, 1);
        app(ProductGenreSync::class)->syncCustom($product, [$genre->getKey()]);

        Livewire::test(ProductIndex::class)
            ->assertSee('INDEX_GROUP_COLOR_TAG')
            ->assertSee('--tag-color: #112233;', false)
            ->assertSee('--tag-text-color: #eeeeee;', false)
            ->assertDontSee('--tag-color: #aa3366;', false)
            ->assertDontSee('--tag-text-color: #111111;', false);
    }

    public function test_index_tag_color_loading_does_not_use_correlated_group_color_subqueries(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $product = $this->createProduct(1, ['work_name' => 'INDEX_COLOR_QUERY_WORK']);
        $group = GenreGroup::query()->create([
            'title' => 'Index Color Query Group',
            'description' => null,
            'order' => 1,
            'color' => '#112233',
            'text_color' => '#eeeeee',
        ]);
        $genre = Genre::query()->create([
            'title' => 'INDEX_COLOR_QUERY_TAG',
            'description' => null,
            'color' => '#aa3366',
            'text_color' => '#111111',
        ]);

        $this->attachTagToGroup($group, $genre, 1);
        app(ProductGenreSync::class)->syncCustom($product, [$genre->getKey()]);

        DB::enableQueryLog();

        Livewire::test(ProductIndex::class)
            ->assertSee('--tag-color: #112233;', false)
            ->assertSee('--tag-text-color: #eeeeee;', false);

        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        $this->assertStringNotContainsString('color_genre_groups', $queries);
        $this->assertStringNotContainsString('color_genre_group_genre', $queries);
    }

    public function test_index_tag_loading_skips_hidden_group_exclusion_when_no_hidden_groups_exist(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::Tags->value, 'visible' => true],
        ]);

        $product = $this->createProduct(1, ['work_name' => 'INDEX_NO_HIDDEN_GROUP_WORK']);
        $genre = Genre::query()->create([
            'title' => 'INDEX_NO_HIDDEN_GROUP_TAG',
            'description' => null,
        ]);

        app(ProductGenreSync::class)->syncCustom($product, [$genre->getKey()]);

        DB::enableQueryLog();

        Livewire::test(ProductIndex::class)
            ->assertSee('INDEX_NO_HIDDEN_GROUP_TAG');

        $queries = collect(DB::getQueryLog())->pluck('query')->implode("\n");
        DB::disableQueryLog();

        $this->assertStringNotContainsString('hidden_genre_groups', $queries);
        $this->assertStringNotContainsString('hidden_genre_group_genre', $queries);
    }

    public function test_index_table_width_option_is_applied_to_table_container(): void
    {
        $this->createProduct(1, ['work_name' => 'WIDTH_VISIBLE_WORK']);
        Option::setIndexTableWidth([
            'mode' => Option::INDEX_TABLE_WIDTH_WIDE,
            'custom' => '',
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSee('WIDTH_VISIBLE_WORK')
            ->assertDontSee('--index-table-width:', false);
    }

    public function test_index_container_does_not_depend_on_table_width(): void
    {
        Option::setIndexTableWidth([
            'mode' => Option::INDEX_TABLE_WIDTH_FULL,
            'custom' => '',
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSee('class="product-index-layout"', false)
            ->assertDontSee('index-width-full', false);

        Option::setIndexTableWidth([
            'mode' => Option::INDEX_TABLE_WIDTH_CUSTOM,
            'custom' => '110%',
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSee('class="product-index-layout"', false)
            ->assertDontSee('index-width-full', false);
    }

    public function test_index_applies_custom_table_side_margin_without_changing_default_layout(): void
    {
        Livewire::test(ProductIndex::class)
            ->assertDontSee('index-table-side-margin', false)
            ->assertDontSee('--index-table-side-margin:', false);

        Option::setIndexTableWidth([
            'mode' => Option::INDEX_TABLE_WIDTH_WIDE,
            'custom' => '',
            'side_margin' => '60px',
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSee('class="product-index-layout"', false)
            ->assertDontSee('index-table-side-margin', false)
            ->assertDontSee('--index-table-side-margin:', false);
    }

    public function test_index_render_batches_option_settings_lookup(): void
    {
        $this->createProduct(1, [
            'work_name' => 'BATCHED_OPTION_WORK',
            'description' => 'BATCHED_OPTION_DESCRIPTION',
            'age_category' => 'ALL_AGES',
        ]);
        Option::setIndexPerPage(25);
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true],
        ]);
        Option::setFilterFieldLayout([
            ['field' => ProductField::Priority->value, 'visible' => true],
        ]);
        Option::setIndexTableWidth([
            'mode' => Option::INDEX_TABLE_WIDTH_WIDE,
            'custom' => '',
        ]);
        Option::setDlsiteAgeAppropriateLinksEnabled(true);
        Option::setIndexImageViewerEnabled(true);
        Option::setOptionalProductStatuses([
            'on_hold' => true,
            'dropped' => false,
        ]);

        $optionQueries = [];
        DB::listen(function ($query) use (&$optionQueries): void {
            if (str_contains(strtolower($query->sql), 'options')) {
                $optionQueries[] = $query->sql;
            }
        });

        Livewire::test(ProductIndex::class)
            ->assertSee('BATCHED_OPTION_DESCRIPTION')
            ->assertSee('id="filter_priority"', false)
            ->assertSee('index-image-viewer-trigger', false)
            ->assertSee('href="/?progress=On%20Hold"', false)
            ->assertSee('https://www.dlsite.com/home/work/', false);

        $this->assertCount(1, $optionQueries, implode("\n", $optionQueries));
    }

    public function test_index_renders_modal_configuration_without_changing_real_work_links(): void
    {
        Option::setProductFormModalEnabled(true);
        Option::setProductFormModalCompletionAction(Option::PRODUCT_FORM_MODAL_COMPLETION_REFRESH);
        $product = $this->createProduct(1, [
            'work_name' => 'MODAL_LINK_WORK',
            'progress' => 'Listening',
        ]);

        Livewire::withQueryParams(['progress' => 'Listening'])
            ->test(ProductIndex::class)
            ->assertSee('data-work-form-modal', false)
            ->assertSee('data-enabled="true"', false)
            ->assertSee('data-completion-action="refresh"', false)
            ->assertSee('data-work-form-default-title="Add/Edit form"', false)
            ->assertSee('href="/create?return_query%5Bprogress%5D=Listening"', false)
            ->assertDontSee('href="/create?modal=1', false)
            ->assertSee('href="/edit/' . $product->id . '?', false)
            ->assertSee('data-work-form-modal-title="Edit Details"', false)
            ->assertSee('scripts/work-form-modal.js', false);
    }

    public function test_index_request_scoped_settings_pick_up_metadata_language_changes_on_later_requests(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::English);
        Option::setIndexFieldLayout([
            ['field' => ProductField::Title->value, 'visible' => true],
        ]);
        $this->createProduct(1, [
            'work_name' => 'REQUEST_SCOPED_METADATA_JP_TITLE',
            'localized_title' => 'REQUEST_SCOPED_METADATA_EN_TITLE',
        ]);

        $component = Livewire::test(ProductIndex::class)
            ->assertSee('REQUEST_SCOPED_METADATA_EN_TITLE');

        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);

        $component
            ->call('applySearch')
            ->assertSee('REQUEST_SCOPED_METADATA_JP_TITLE')
            ->assertDontSee('REQUEST_SCOPED_METADATA_EN_TITLE');
    }

    public function test_search_results_paginate_across_pages(): void
    {
        Option::setIndexPerPage(2);

        $this->createProduct(1, ['work_name' => 'SEARCH_PAGE_MATCH_ONE']);
        $this->createProduct(2, ['work_name' => 'SEARCH_PAGE_MATCH_TWO']);
        $this->createProduct(3, ['work_name' => 'SEARCH_PAGE_MATCH_THREE']);
        $this->createProduct(4, ['work_name' => 'SEARCH_PAGE_OTHER']);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', 'SEARCH_PAGE_MATCH')
            ->call('applySearch')
            ->assertSee('SEARCH_PAGE_MATCH_THREE')
            ->assertSee('SEARCH_PAGE_MATCH_TWO')
            ->assertDontSee('SEARCH_PAGE_MATCH_ONE')
            ->assertDontSee('SEARCH_PAGE_OTHER')
            ->call('nextPage')
            ->assertSee('SEARCH_PAGE_MATCH_ONE')
            ->assertDontSee('SEARCH_PAGE_MATCH_THREE')
            ->assertDontSee('SEARCH_PAGE_OTHER');
    }

    public function test_general_search_matches_all_stored_titles_regardless_of_metadata_language(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);

        $locales = $this->workLocales('RJ123456', 'Search');
        $product = $this->createLocalizedWork($locales);
        foreach ($locales as $fields) {
            Livewire::test(ProductIndex::class)
                ->set('searchInput', $fields['work_name'])
                ->call('applySearch')
                ->assertViewHas('products', fn($rows): bool => $rows->modelKeys() === [$product->id]);
        }
    }

    public function test_title_filter_searches_only_japanese_and_the_preferred_language(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        $locales = $this->workLocales('RJ123456', 'Filter');
        $product = $this->createLocalizedWork($locales);
        foreach (DlsiteLanguage::cases() as $selected) {
            Option::setDlsiteMetadataLanguage($selected);
            $component = Livewire::test(ProductIndex::class);
            foreach ($locales as $code => $fields) {
                $expected = $code === 'ja' || $code === $selected->value ? [$product->id] : [];
                $component->set('draft.title', $fields['work_name'])
                    ->call('applyFilters')
                    ->assertViewHas('products', fn($rows): bool => $rows->modelKeys() === $expected);
            }
        }
    }

    public function test_general_search_ignores_hidden_descriptions_by_default(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => false],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);

        $hiddenDescription = $this->createProduct(1, [
            'work_name' => 'HIDDEN_DESCRIPTION_SEARCH_WORK',
            'description' => 'HIDDEN_DESCRIPTION_GENERAL_SEARCH_TOKEN',
        ]);
        $visibleTitle = $this->createProduct(2, [
            'work_name' => 'HIDDEN_DESCRIPTION_GENERAL_SEARCH_TOKEN_TITLE',
            'description' => 'Unrelated description',
        ]);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', 'HIDDEN_DESCRIPTION_GENERAL_SEARCH_TOKEN')
            ->call('applySearch')
            ->assertSee($visibleTitle->work_name)
            ->assertDontSee($hiddenDescription->work_name);
    }

    public function test_general_search_matches_only_visible_description_language_columns(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);

        $japaneseDescription = $this->createProduct(1, [
            'work_name' => 'VISIBLE_JP_DESCRIPTION_SEARCH_WORK',
            'description' => 'VISIBLE_JP_DESCRIPTION_GENERAL_SEARCH_TOKEN',
            'description_localized' => 'HIDDEN_EN_DESCRIPTION_GENERAL_SEARCH_TOKEN',
        ]);
        $englishDescription = $this->createProduct(2, [
            'work_name' => 'HIDDEN_EN_DESCRIPTION_SEARCH_WORK',
            'description' => 'Unrelated description',
            'description_localized' => 'VISIBLE_LANGUAGE_EN_ONLY_SEARCH_TOKEN',
        ]);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', 'VISIBLE_JP_DESCRIPTION_GENERAL_SEARCH_TOKEN')
            ->call('applySearch')
            ->assertSee($japaneseDescription->work_name);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', 'VISIBLE_LANGUAGE_EN_ONLY_SEARCH_TOKEN')
            ->call('applySearch')
            ->assertDontSee($englishDescription->work_name);
    }

    public function test_general_search_matches_hidden_descriptions_when_override_is_enabled(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => false],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);
        Option::setIndexSearchHiddenDescriptionsEnabled(true);

        $product = $this->createProduct(1, [
            'work_name' => 'OVERRIDE_DESCRIPTION_SEARCH_WORK',
            'description' => 'OVERRIDE_DESCRIPTION_GENERAL_SEARCH_TOKEN',
            'description_localized' => 'OVERRIDE_EN_DESCRIPTION_GENERAL_SEARCH_TOKEN',
        ]);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', 'OVERRIDE_DESCRIPTION_GENERAL_SEARCH_TOKEN')
            ->call('applySearch')
            ->assertSee($product->work_name);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', 'OVERRIDE_EN_DESCRIPTION_GENERAL_SEARCH_TOKEN')
            ->call('applySearch')
            ->assertSee($product->work_name);
    }

    public function test_hidden_description_search_matches_all_stored_localizations(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => false],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);
        Option::setIndexSearchHiddenDescriptionsEnabled(true);

        $product = $this->createProduct(1, [
            'work_name' => 'ALL_LOCALIZED_DESCRIPTIONS_SEARCH_WORK',
            'description' => 'Unrelated Japanese description',
            'description_localized' => 'Unrelated English description',
        ]);
        $product->syncLocalization('zh_TW', [
            'description' => 'ALL_LOCALIZED_DESCRIPTIONS_ZH_TOKEN',
        ]);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', 'ALL_LOCALIZED_DESCRIPTIONS_ZH_TOKEN')
            ->call('applySearch')
            ->assertSee($product->work_name);
    }

    public function test_hidden_description_search_matches_localizations_when_japanese_metadata_is_selected(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => false],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);
        Option::setIndexSearchHiddenDescriptionsEnabled(true);

        $product = $this->createProduct(1, [
            'work_name' => 'JAPANESE_METADATA_HIDDEN_LOCALIZED_SEARCH_WORK',
            'description' => 'Unrelated Japanese description',
            'description_localized' => 'JAPANESE_METADATA_HIDDEN_ENGLISH_TOKEN',
        ]);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', 'JAPANESE_METADATA_HIDDEN_ENGLISH_TOKEN')
            ->call('applySearch')
            ->assertSee($product->work_name);
    }

    public function test_visible_localized_description_search_remains_scoped_to_current_metadata_language(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => false],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true],
        ]);

        $product = $this->createProduct(1, [
            'work_name' => 'VISIBLE_LOCALIZED_DESCRIPTION_SCOPE_WORK',
            'description_localized' => 'Visible English description',
        ]);
        $product->syncLocalization('zh_TW', [
            'description' => 'HIDDEN_OTHER_LOCALE_VISIBLE_DESCRIPTION_TOKEN',
        ]);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', 'HIDDEN_OTHER_LOCALE_VISIBLE_DESCRIPTION_TOKEN')
            ->call('applySearch')
            ->assertDontSee($product->work_name);
    }

    public function test_description_filters_match_each_language_when_index_description_columns_are_hidden(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => false],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);

        $japaneseDescription = $this->createProduct(1, [
            'work_name' => 'JP_DESCRIPTION_FILTER_HIDDEN_COLUMN_WORK',
            'description' => 'DESCRIPTION_FILTER_HIDDEN_COLUMN_TOKEN',
            'description_localized' => 'Different English text',
        ]);
        $englishDescription = $this->createProduct(2, [
            'work_name' => 'EN_DESCRIPTION_FILTER_HIDDEN_COLUMN_WORK',
            'description' => 'Different Japanese text',
            'description_localized' => 'DESCRIPTION_EN_FILTER_HIDDEN_COLUMN_TOKEN',
        ]);

        Livewire::test(ProductIndex::class, ['description' => 'DESCRIPTION_FILTER_HIDDEN_COLUMN_TOKEN'])
            ->assertSee($japaneseDescription->work_name)
            ->assertDontSee($englishDescription->work_name);

        Livewire::test(ProductIndex::class, ['description_localized' => 'DESCRIPTION_EN_FILTER_HIDDEN_COLUMN_TOKEN'])
            ->assertSee($englishDescription->work_name)
            ->assertDontSee($japaneseDescription->work_name);
    }

    public function test_english_description_filter_does_not_match_other_localization_languages(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);

        $product = $this->createProduct(1, [
            'work_name' => 'NON_ENGLISH_DESCRIPTION_FILTER_WORK',
            'description_localized' => 'Different English text',
        ]);
        $product->syncLocalization('zh_TW', [
            'description' => 'SCOPED_ENGLISH_DESCRIPTION_FILTER_TOKEN',
        ]);

        Livewire::test(ProductIndex::class, ['description_localized' => 'SCOPED_ENGLISH_DESCRIPTION_FILTER_TOKEN'])
            ->assertDontSee($product->work_name);
    }

    public function test_japanese_metadata_mode_clears_the_hidden_localized_description_filter(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);

        Livewire::test(ProductIndex::class)
            ->set('description_localized', 'SHOULD_NOT_REMAIN_ACTIVE')
            ->assertSet('description_localized', '')
            ->assertViewHas('filterActive', false)
            ->assertViewHas(
                'filterFields',
                fn(array $fields): bool => ! collect($fields)
                    ->contains(fn(array $field): bool => $field['field'] === ProductField::DescriptionLocalized->value),
            );
    }

    public function test_traditional_chinese_ui_following_metadata_uses_traditional_chinese_description_fields(): void
    {
        Option::setUiLanguage(UiLanguage::TraditionalChinese);
        Option::setDlsiteMetadataLanguageFollowsUi(true);
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true],
        ]);
        Option::setFilterFieldLayout([
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertViewHas(
                'metadataLanguage',
                fn(DlsiteLanguage $language): bool => $language === DlsiteLanguage::TraditionalChinese,
            )
            ->assertViewHas(
                'indexColumns',
                fn(array $columns): bool => collect($columns)
                    ->contains(fn(array $column): bool => $column['field'] === ProductField::DescriptionLocalized->value),
            )
            ->assertViewHas(
                'filterFields',
                fn(array $fields): bool => collect($fields)
                    ->contains(fn(array $field): bool => $field['field'] === ProductField::DescriptionLocalized->value),
            );
    }

    public function test_filter_changes_reset_pagination_to_first_page(): void
    {
        Option::setIndexPerPage(1);

        $this->createProduct(1, ['work_name' => 'RESET_TARGET']);
        $this->createProduct(2, ['work_name' => 'RESET_OTHER']);

        Livewire::test(ProductIndex::class)
            ->call('nextPage')
            ->assertSee('RESET_TARGET')
            ->set('searchInput', 'RESET_OTHER')
            ->call('applySearch')
            ->assertSee('RESET_OTHER')
            ->assertDontSee('RESET_TARGET');
    }

    public function test_built_in_pagination_methods_change_visible_page(): void
    {
        Option::setIndexPerPage(2);

        foreach (range(1, 5) as $number) {
            $this->createProduct($number);
        }

        Livewire::test(ProductIndex::class)
            ->assertSee('WORK_005')
            ->assertDontSee('WORK_003')
            ->call('nextPage')
            ->assertSee('WORK_003')
            ->assertDontSee('WORK_005')
            ->call('previousPage')
            ->assertSee('WORK_005')
            ->assertDontSee('WORK_003')
            ->call('gotoPage', 2)
            ->assertSee('WORK_002')
            ->assertDontSee('WORK_005');
    }

    public function test_advanced_filter_defaults_are_selected_without_query_state(): void
    {
        Livewire::test(ProductIndex::class)
            ->assertSet('draft.tag_match', 'all')
            ->assertSet('draft.sort_first_direction', 'desc')
            ->assertSet('draft.sort_second_direction', 'desc')
            ->assertSet('tag_match', '')
            ->assertSet('sort_first_direction', '')
            ->assertSet('sort_second_direction', '')
            ->assertSee('All tags')
            ->assertSee('Desc')
            ->assertSeeInOrder([
                'id="filter_title"',
                'id="filter_score"',
                'id="filter_series"',
                'id="filter_age_category"',
                'id="filter_progress"',
                'id="filter_notes"',
                'id="filter_priority"',
                'id="filter_num_re_listen_times"',
                'id="filter_re_listen_value"',
                'id="filter_tags"',
            ], false)
            ->assertDontSee('id="filter_circle"', false)
            ->assertDontSee('id="filter_scenario"', false)
            ->assertDontSee('id="filter_illustration"', false)
            ->assertDontSee('id="filter_voice_actor"', false)
            ->assertDontSee('id="filter_author"', false)
            ->assertDontSee('id="filter_start_date_from"', false)
            ->assertDontSee('id="filter_end_date_from"', false)
            ->assertDontSee('id="filter_created_at_from"', false)
            ->assertDontSee('id="filter_updated_at_from"', false)
            ->assertDontSee('id="filter_description"', false);
    }

    public function test_query_string_values_initialize_livewire_index_state(): void
    {
        $this->createProduct(1, ['work_name' => 'QUERY_HIDDEN']);
        $this->createProduct(2, ['work_name' => 'QUERY_VISIBLE']);

        Livewire::withQueryParams(['search' => 'QUERY_VISIBLE'])
            ->test(ProductIndex::class)
            ->assertSet('search', 'QUERY_VISIBLE')
            ->assertSee('QUERY_VISIBLE')
            ->assertDontSee('QUERY_HIDDEN');
    }

    public function test_filter_layout_can_hide_fixed_filter_widgets_without_disabling_url_filters(): void
    {
        $this->createProduct(1, ['work_name' => 'FILTER_LAYOUT_HIDDEN']);
        $this->createProduct(2, ['work_name' => 'FILTER_LAYOUT_VISIBLE']);

        Option::setFilterFieldLayout([
            ['field' => ProductField::Title->value, 'visible' => false],
            ['field' => ProductField::Notes->value, 'visible' => false],
            ['field' => ProductField::Priority->value, 'visible' => false],
            ['field' => ProductField::TotalTimesReListened->value, 'visible' => false],
            ['field' => ProductField::ReListenValue->value, 'visible' => false],
        ]);

        Livewire::withQueryParams(['title' => 'FILTER_LAYOUT_VISIBLE'])
            ->test(ProductIndex::class)
            ->assertSee('FILTER_LAYOUT_VISIBLE')
            ->assertDontSee('FILTER_LAYOUT_HIDDEN')
            ->assertDontSee('id="filter_title"', false)
            ->assertDontSee('id="filter_notes"', false)
            ->assertDontSee('id="filter_priority"', false)
            ->assertDontSee('id="filter_num_re_listen_times"', false)
            ->assertDontSee('id="filter_re_listen_value"', false);
    }

    public function test_filter_layout_can_reorder_fixed_filter_widgets(): void
    {
        Option::setFilterFieldLayout([
            ['field' => ProductField::Priority->value, 'visible' => true],
            ['field' => ProductField::Title->value, 'visible' => true],
            ['field' => ProductField::Notes->value, 'visible' => true],
            ['field' => ProductField::TotalTimesReListened->value, 'visible' => true],
            ['field' => ProductField::ReListenValue->value, 'visible' => true],
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSeeInOrder([
                'id="filter_priority"',
                'id="filter_title"',
                'id="filter_notes"',
                'id="filter_num_re_listen_times"',
                'id="filter_re_listen_value"',
            ], false);
    }

    public function test_filter_layout_can_show_date_range_widgets_and_apply_ranges(): void
    {
        Option::setFilterFieldLayout([
            ['field' => ProductField::StartDate->value, 'visible' => true],
            ['field' => ProductField::FinishDate->value, 'visible' => true],
            ['field' => ProductField::CreatedAt->value, 'visible' => true],
            ['field' => ProductField::UpdatedAt->value, 'visible' => true],
        ]);

        $this->createProduct(1, [
            'work_name' => 'DATE_RANGE_VISIBLE',
            'start_date' => ['year' => 2026, 'month' => '02', 'day' => '15'],
            'end_date' => ['year' => 2026, 'month' => '03', 'day' => '15'],
            'created_at' => Carbon::parse('2026-04-15 12:00:00'),
            'updated_at' => Carbon::parse('2026-05-15 12:00:00'),
        ]);
        $this->createProduct(2, [
            'work_name' => 'DATE_RANGE_HIDDEN',
            'start_date' => ['year' => 2026, 'month' => '01', 'day' => '15'],
            'end_date' => ['year' => 2026, 'month' => '06', 'day' => '15'],
            'created_at' => Carbon::parse('2026-01-15 12:00:00'),
            'updated_at' => Carbon::parse('2026-07-15 12:00:00'),
        ]);

        Livewire::test(ProductIndex::class)
            ->assertSee('id="filter_start_date_from"', false)
            ->assertSee('id="filter_start_date_to"', false)
            ->assertSee('id="filter_end_date_from"', false)
            ->assertSee('id="filter_end_date_to"', false)
            ->assertSee('id="filter_created_at_from"', false)
            ->assertSee('id="filter_created_at_to"', false)
            ->assertSee('id="filter_updated_at_from"', false)
            ->assertSee('id="filter_updated_at_to"', false)
            ->set('draft.start_date_from', '2026-02-01')
            ->set('draft.start_date_to', '2026-02-28')
            ->set('draft.end_date_from', '2026-03-01')
            ->set('draft.end_date_to', '2026-03-31')
            ->set('draft.created_at_from', '2026-04-01')
            ->set('draft.created_at_to', '2026-04-30')
            ->set('draft.updated_at_from', '2026-05-01')
            ->set('draft.updated_at_to', '2026-05-31')
            ->call('applyFilters')
            ->assertSet('start_date_from', '2026-02-01')
            ->assertSet('updated_at_to', '2026-05-31')
            ->assertSee('DATE_RANGE_VISIBLE')
            ->assertDontSee('DATE_RANGE_HIDDEN');
    }

    public function test_sort_field_layout_controls_filter_dropdown_without_disabling_sorting(): void
    {
        Option::setIndexPerPage(Option::INDEX_PER_PAGE_UNLIMITED);
        Option::setIndexSortFieldLayout([
            ['field' => ProductIndexSortField::Series->value, 'visible' => true],
            ['field' => ProductIndexSortField::Score->value, 'visible' => false],
        ]);

        $this->createProduct(1, ['work_name' => 'SORT_LOW', 'score' => 1]);
        $this->createProduct(2, ['work_name' => 'SORT_HIGH', 'score' => 9]);

        Livewire::withQueryParams([
            'sort_first_field' => ProductIndexSortField::Score->value,
            'sort_first_direction' => 'asc',
        ])
            ->test(ProductIndex::class)
            ->assertSet('sort_first_field', ProductIndexSortField::Score->value)
            ->assertSet('draft.sort_first_field', ProductIndexSortField::Score->value)
            ->assertSeeInOrder(['SORT_LOW', 'SORT_HIGH'])
            ->assertSee('value="' . ProductIndexSortField::Series->value . '"', false)
            ->assertSee('value="' . ProductIndexSortField::Code->value . '"', false)
            ->assertDontSee('value="' . ProductIndexSortField::Score->value . '"', false)
            ->assertDontSee('value="' . ProductIndexSortField::UpdatedAt->value . '"', false)
            ->assertDontSee('value="' . ProductIndexSortField::Circle->value . '"', false);

        Livewire::test(ProductIndex::class)
            ->call('sortByHeader', ProductIndexSortField::Score->value)
            ->assertSet('sort_first_field', ProductIndexSortField::Score->value)
            ->assertSet('sort_first_direction', 'desc')
            ->assertSeeInOrder(['SORT_HIGH', 'SORT_LOW'])
            ->assertDontSee('value="' . ProductIndexSortField::Score->value . '"', false);
    }

    private function assertIndexUsesFetchedLanguage(
        UiLanguage $language,
        Genre $customGenre,
        Genre $currentGenre,
        Genre $otherGenre,
        Genre $sharedGenre,
        string $currentTag,
        string $otherTag,
        string $currentWork,
        string $otherWork,
    ): void {
        App::setLocale($language->value);
        Option::setUiLanguage($language);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', $currentTag)
            ->call('applySearch')
            ->assertSee($currentWork)
            ->assertDontSee($otherWork);

        Livewire::test(ProductIndex::class)
            ->set('searchInput', $otherTag)
            ->call('applySearch')
            ->assertDontSee($otherWork);

        Livewire::withQueryParams(['tags' => $currentTag])
            ->test(ProductIndex::class)
            ->assertSee($currentWork)
            ->assertDontSee($otherWork);

        Livewire::withQueryParams(['tags' => $otherTag])
            ->test(ProductIndex::class)
            ->assertDontSee($otherWork);

        Livewire::withQueryParams(['genre' => $currentGenre->getKey()])
            ->test(ProductIndex::class)
            ->assertSee($currentWork)
            ->assertDontSee($otherWork);

        Livewire::withQueryParams(['genre' => $otherGenre->getKey()])
            ->test(ProductIndex::class)
            ->assertDontSee($otherWork);

        Livewire::withQueryParams([]);
        $html = Livewire::test(ProductIndex::class)->html();

        foreach ([$customGenre, $currentGenre, $sharedGenre] as $genre) {
            $this->assertStringContainsString('href="/?genre=' . $genre->getKey() . '"', $html);
        }

        $otherLink = 'href="/?genre=' . $otherGenre->getKey() . '"';

        $this->assertStringNotContainsString($otherLink, $html);
        $this->assertSame(1, substr_count($html, 'href="/?genre=' . $sharedGenre->getKey() . '"'));
    }

    /**
     * @return list<string>
     */
    private function indexProductIds(string $html): array
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);
        $xpath = new DOMXPath($document);

        return array_map(
            fn($node): string => $node->value,
            iterator_to_array($xpath->query('//tr[starts-with(@id, "RJ")]/@id')),
        );
    }

    private function assertProductLinksUseUrl(string $html, Product $product, string $expectedUrl): void
    {
        $document = new DOMDocument;
        @$document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $links = $xpath->query(
            '//tr[@id="' . $product->id . '"]//a[contains(concat(" ", normalize-space(@class), " "), " product-link ")]',
        );

        $this->assertGreaterThanOrEqual(1, $links->length);

        foreach ($links as $link) {
            $this->assertInstanceOf(DOMElement::class, $link);
            $this->assertSame($expectedUrl, $link->getAttribute('href'));
        }
    }

    private function isProductSelectQuery(string $query): bool
    {
        $fromProducts = str_contains($query, 'from "products"')
            || str_contains($query, 'from `products`');

        return $fromProducts
            && str_contains($query, 'notes')
            && str_contains($query, 'progress');
    }

    private function createProduct(int $number, array $attributes = []): Product
    {
        $id = 'RJ' . str_pad((string) $number, 9, '0', STR_PAD_LEFT);
        $japaneseTitle = $attributes['work_name']
            ?? 'WORK_' . str_pad((string) $number, 3, '0', STR_PAD_LEFT);
        $hasEnglishTitle = array_key_exists('localized_title', $attributes);
        $englishTitle = $attributes['localized_title'] ?? null;
        $hasEnglishDescription = array_key_exists('description_localized', $attributes);
        $englishDescription = $attributes['description_localized'] ?? null;
        unset($attributes['work_name'], $attributes['localized_title'], $attributes['description_localized']);

        $factory = Product::factory()->state(['work_name' => $japaneseTitle]);
        if ($hasEnglishTitle) {
            $factory = $factory->withEnglishTitle($englishTitle);
        }
        if ($hasEnglishDescription) {
            $factory = $factory->withEnglishDescription($englishDescription);
        }

        return $factory->create(array_merge([
            'id' => $id,
            'maker_id' => 'RG' . substr($id, 2),
        ], $attributes));
    }

    private function attachTagToGroup(GenreGroup $group, Genre $genre, int $order): void
    {
        DB::table('genre_group_genre')->insert([
            'genre_group_id' => $group->getKey(),
            'genre_id' => $genre->getKey(),
            'order' => $order,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
