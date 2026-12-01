<?php

namespace Tests\Unit\Support;

use App\Enums\ProductIndexSortDirection;
use App\Enums\ProductIndexSortField;
use App\Enums\ProductIndexTagMatch;
use App\Enums\ProductPriority;
use App\Enums\ProductProgress;
use App\Support\ProductIndexFilters;
use Tests\TestCase;

class ProductIndexFiltersTest extends TestCase
{
    public function test_it_normalizes_query_values_into_typed_filters(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'progress' => 'Listening',
            'priority' => '0',
            'tags' => '"Junior / Senior (at work, school, etc)", Office Lady',
            'tag_match' => 'any',
            'sort_first_field' => 'score',
            'sort_first_direction' => 'desc',
            'sort_second_field' => 'score',
            'sort_second_direction' => 'asc',
        ]);

        $this->assertSame(ProductProgress::Listening, $filters->progress);
        $this->assertSame(ProductPriority::Low, $filters->priority);
        $this->assertSame(ProductIndexTagMatch::Any, $filters->resolvedTagMatch());
        $this->assertSame(
            ['Junior / Senior (at work, school, etc)', 'Office Lady'],
            $filters->parsedTags(),
        );
        $this->assertSame(ProductIndexSortField::Score, $filters->primarySort?->field);
        $this->assertSame(ProductIndexSortDirection::Desc, $filters->primarySort?->direction);
        $this->assertNull($filters->secondarySort);
    }

    public function test_it_drops_invalid_values_from_query_output(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'progress' => 'NOT_VALID',
            'priority' => '-1',
            'num_re_listen_times' => 'abc',
            'start_date_from' => '2026-02-31',
            'announce_date_to' => '2026-02-31',
            'created_at_to' => '2026/01/01',
            'sort_first_field' => 'not-a-sort-field',
            'sort_first_direction' => 'asc',
            'sort_second_field' => 'also-not-a-sort-field',
            'sort_second_direction' => 'desc',
        ]);

        $this->assertNull($filters->primarySort);
        $this->assertNull($filters->secondarySort);
        $this->assertSame([], $filters->toQuery());
    }

    public function test_it_defaults_tag_match_and_sort_direction_for_new_filter_state(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'tags' => 'Office Lady',
            'sort_first_field' => 'score',
        ]);

        $this->assertSame(ProductIndexTagMatch::All, $filters->resolvedTagMatch());
        $this->assertSame(ProductIndexSortDirection::Desc, $filters->primarySort?->direction);
    }

    public function test_index_sort_query_accepts_product_code_value(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'sort_first_field' => 'product_code',
            'sort_first_direction' => 'asc',
        ]);

        $this->assertSame(ProductIndexSortField::Code, $filters->primarySort?->field);
        $this->assertSame('product_code', $filters->toQuery()['sort_first_field']);
    }

    public function test_site_id_filter_round_trips_as_a_normalized_exact_value(): void
    {
        $filters = ProductIndexFilters::fromQuery(['site_id' => '  COMIC  ']);

        $this->assertSame('comic', $filters->siteId);
        $this->assertSame('comic', $filters->toInput()['site_id']);
        $this->assertSame(['site_id' => 'comic'], $filters->toQuery());
    }

    public function test_date_range_filters_round_trip_through_input_and_query_output(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'start_date_from' => '2026-01-01',
            'start_date_to' => '2026-01-31',
            'end_date_from' => '2026-02-01',
            'end_date_to' => '2026-02-28',
            'announce_date_from' => '2026-02-01',
            'announce_date_to' => '2026-02-28',
            'created_at_from' => '2026-03-01',
            'created_at_to' => '2026-03-31',
            'updated_at_from' => '2026-04-01',
            'updated_at_to' => '2026-04-30',
        ]);

        $this->assertSame('2026-01-01', $filters->startDateFrom);
        $this->assertSame('2026-02-28', $filters->endDateTo);
        $this->assertSame('2026-02-01', $filters->announceDateFrom);
        $this->assertSame('2026-02-28', $filters->announceDateTo);
        $this->assertSame('2026-03-01', $filters->createdAtFrom);
        $this->assertSame('2026-04-30', $filters->updatedAtTo);
        $this->assertSame([
            'start_date_from' => '2026-01-01',
            'start_date_to' => '2026-01-31',
            'end_date_from' => '2026-02-01',
            'end_date_to' => '2026-02-28',
            'announce_date_from' => '2026-02-01',
            'announce_date_to' => '2026-02-28',
            'created_at_from' => '2026-03-01',
            'created_at_to' => '2026-03-31',
            'updated_at_from' => '2026-04-01',
            'updated_at_to' => '2026-04-30',
        ], $filters->toQuery());
    }

    public function test_metadata_text_filters_round_trip_through_input_and_query_output(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'product_format' => '  Voice / ASMR  ',
            'circle' => '  Circle Token  ',
            'scenario' => 'Scenario Token',
            'voice_actor' => 'Voice Token',
            'illustration' => 'Illustration Token',
            'author' => 'Author Token',
            'description' => 'Japanese Description Token',
            'description_localized' => 'English Description Token',
        ]);

        $this->assertSame('Voice / ASMR', $filters->productFormat);
        $this->assertSame('Circle Token', $filters->circle);
        $this->assertSame('Scenario Token', $filters->scenario);
        $this->assertSame('Voice Token', $filters->voiceActor);
        $this->assertSame('Illustration Token', $filters->illustration);
        $this->assertSame('Author Token', $filters->author);
        $this->assertSame('Japanese Description Token', $filters->description);
        $this->assertSame('English Description Token', $filters->descriptionLocalized);
        $this->assertSame([
            'product_format' => 'Voice / ASMR',
            'circle' => 'Circle Token',
            'scenario' => 'Scenario Token',
            'voice_actor' => 'Voice Token',
            'illustration' => 'Illustration Token',
            'author' => 'Author Token',
            'description' => 'Japanese Description Token',
            'description_localized' => 'English Description Token',
        ], array_intersect_key($filters->toInput(), array_flip([
            'product_format',
            'circle',
            'scenario',
            'voice_actor',
            'illustration',
            'author',
            'description',
            'description_localized',
        ])));
        $this->assertSame([
            'product_format' => 'Voice / ASMR',
            'circle' => 'Circle Token',
            'scenario' => 'Scenario Token',
            'voice_actor' => 'Voice Token',
            'illustration' => 'Illustration Token',
            'author' => 'Author Token',
            'description' => 'Japanese Description Token',
            'description_localized' => 'English Description Token',
        ], $filters->toQuery());
    }


    public function test_dlsite_rating_filter_uses_one_query_value_plus_vote_count(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'dlsite_rating' => '7.36',
            'dlsite_rating_count' => '1330',
        ]);

        $this->assertSame('7.36', $filters->dlsiteRating);
        $this->assertSame(1330, $filters->dlsiteRatingCount);
        $this->assertSame([
            'dlsite_rating' => '7.36',
            'dlsite_rating_count' => '1330',
        ], $filters->toQuery());
    }

    public function test_dlsite_rating_filters_drop_invalid_decimal_and_vote_count_values(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'dlsite_rating' => '10.01',
            'dlsite_rating_count' => '-1',
        ]);

        $this->assertSame('', $filters->dlsiteRating);
        $this->assertNull($filters->dlsiteRatingCount);
        $this->assertSame([], $filters->toQuery());
    }

    public function test_dlsite_rating_count_filter_uses_the_shared_unsigned_integer_boundary(): void
    {
        $maximum = ProductIndexFilters::fromQuery(['dlsite_rating_count' => '4294967295']);
        $overflow = ProductIndexFilters::fromQuery(['dlsite_rating_count' => '4294967296']);

        $this->assertSame(4294967295, $maximum->dlsiteRatingCount);
        $this->assertNull($overflow->dlsiteRatingCount);
    }

    public function test_it_exposes_the_index_input_keys_in_query_order(): void
    {
        $this->assertSame(
            array_keys((new ProductIndexFilters)->toInput()),
            ProductIndexFilters::INPUT_KEYS,
        );
    }

    public function test_it_exposes_visibility_filter_groups_separately_from_sort_and_page_state(): void
    {
        $this->assertSame([
            ['search'],
            ['title'],
            ['notes'],
            ['genre'],
            ['series'],
            ['product_format'],
            ['circle'],
            ['publisher'],
            ['brand'],
            ['maker_names'],
            ['scenario'],
            ['voice_actor'],
            ['illustration'],
            ['author'],
            ['description'],
            ['description_localized'],
            ['tags', 'tag_match'],
            ['age_category'],
            ['site_id'],
            ['progress'],
            ['score'],
            ['dlsite_rating', 'dlsite_rating_count'],
            ['priority'],
            ['num_re_listen_times'],
            ['re_listen_value'],
            ['start_date_from', 'start_date_to'],
            ['end_date_from', 'end_date_to'],
            ['announce_date_from', 'announce_date_to'],
            ['created_at_from', 'created_at_to'],
            ['updated_at_from', 'updated_at_to'],
        ], ProductIndexFilters::VISIBILITY_FILTER_GROUPS);

        $visibilityKeys = array_merge(...ProductIndexFilters::VISIBILITY_FILTER_GROUPS);

        $this->assertContains('sort_first_field', ProductIndexFilters::INPUT_KEYS);
        $this->assertContains('sort_second_direction', ProductIndexFilters::INPUT_KEYS);
        $this->assertContains('random_order_seed', ProductIndexFilters::INPUT_KEYS);
        $this->assertNotContains('sort_first_field', $visibilityKeys);
        $this->assertNotContains('sort_second_direction', $visibilityKeys);
        $this->assertNotContains('random_order_seed', $visibilityKeys);
        $this->assertNotContains('page', ProductIndexFilters::INPUT_KEYS);
        $this->assertNotContains('page', $visibilityKeys);
    }

    public function test_visibility_filter_groups_cover_every_non_sort_input_key(): void
    {
        $sortKeys = [
            'sort_first_field',
            'sort_first_direction',
            'sort_second_field',
            'sort_second_direction',
            'random_order_seed',
        ];

        $visibilityKeys = array_unique(array_merge(...ProductIndexFilters::VISIBILITY_FILTER_GROUPS));
        $filterKeys = array_diff(ProductIndexFilters::INPUT_KEYS, $sortKeys);

        $this->assertSame([], array_values(array_diff($filterKeys, $visibilityKeys)));
    }

    public function test_it_can_drop_selected_keys_from_query_output(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'search' => 'rain',
            'genre' => '36',
            'progress' => 'Listening',
            'series' => 'SERIES_ALPHA',
        ]);

        $this->assertSame([
            'search' => 'rain',
            'series' => 'SERIES_ALPHA',
        ], $filters->toQueryWithout(['progress', 'genre']));

        $this->assertSame([
            'genre' => '36',
            'series' => 'SERIES_ALPHA',
            'progress' => 'Listening',
        ], $filters->toQueryWithout('search'));
    }

    public function test_individual_and_combined_maker_filters_round_trip(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'circle' => '  Circle Name  ',
            'publisher' => '  Publisher Name  ',
            'brand' => '  Brand Name  ',
            'maker_names' => '  Any Maker  ',
        ]);

        $this->assertSame('Publisher Name', $filters->publisher);
        $this->assertSame('Brand Name', $filters->brand);
        $this->assertSame('Any Maker', $filters->makerNames);
        $this->assertSame([
            'circle' => 'Circle Name',
            'publisher' => 'Publisher Name',
            'brand' => 'Brand Name',
            'maker_names' => 'Any Maker',
        ], $filters->toQuery());
    }

    public function test_random_order_sort_uses_seed_state_instead_of_directional_sort_objects(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'sort_first_field' => 'random_order',
            'sort_first_direction' => 'asc',
            'sort_second_field' => 'score',
            'sort_second_direction' => 'desc',
            'random_order_seed' => '12345',
        ]);

        $this->assertNull($filters->primarySort);
        $this->assertNull($filters->secondarySort);
        $this->assertSame(12345, $filters->randomOrderSeed);
        $this->assertSame([], $filters->sorts());
        $this->assertSame([
            'sort_first_field' => 'random_order',
            'random_order_seed' => '12345',
        ], $filters->toQuery());
    }

    public function test_random_order_seed_boundaries_and_invalid_values_are_normalized(): void
    {
        $minimum = ProductIndexFilters::fromQuery([
            'sort_first_field' => 'random_order',
            'random_order_seed' => '1',
        ]);
        $maximum = ProductIndexFilters::fromQuery([
            'sort_first_field' => 'random_order',
            'random_order_seed' => '2147483647',
        ]);

        $this->assertSame(1, $minimum->randomOrderSeed);
        $this->assertSame(2147483647, $maximum->randomOrderSeed);

        foreach ([null, '', '0', '-1', '1.5', 'abc', '2147483648'] as $seed) {
            $query = [
                'series' => 'SERIES_ALPHA',
                'sort_first_field' => 'random_order',
                'sort_second_field' => 'score',
                'sort_second_direction' => 'asc',
            ];

            if ($seed !== null) {
                $query['random_order_seed'] = $seed;
            }

            $filters = ProductIndexFilters::fromQuery($query);

            $this->assertNull($filters->primarySort);
            $this->assertNull($filters->secondarySort);
            $this->assertNull($filters->randomOrderSeed);
            $this->assertSame(['series' => 'SERIES_ALPHA'], $filters->toQuery());
        }
    }

    public function test_random_order_cannot_be_secondary_and_seed_is_removed_for_normal_sorting(): void
    {
        $filters = ProductIndexFilters::fromQuery([
            'sort_first_field' => 'score',
            'sort_second_field' => 'random_order',
            'random_order_seed' => '12345',
        ]);

        $this->assertSame(ProductIndexSortField::Score, $filters->primarySort?->field);
        $this->assertSame(ProductIndexSortDirection::Desc, $filters->primarySort?->direction);
        $this->assertNull($filters->secondarySort);
        $this->assertNull($filters->randomOrderSeed);
        $this->assertSame([
            'sort_first_field' => 'score',
            'sort_first_direction' => 'desc',
        ], $filters->toQuery());
    }

    public function test_new_random_order_seed_is_in_range_and_differs_from_current_seed(): void
    {
        $current = ProductIndexFilters::newRandomOrderSeed();
        $next = ProductIndexFilters::newRandomOrderSeed($current);

        $this->assertGreaterThanOrEqual(1, $current);
        $this->assertLessThanOrEqual(2147483647, $current);
        $this->assertGreaterThanOrEqual(1, $next);
        $this->assertLessThanOrEqual(2147483647, $next);
        $this->assertNotSame($current, $next);
    }

    public function test_secondary_sort_options_exclude_random_order(): void
    {
        $options = ProductIndexFilters::optionSets();

        $this->assertArrayHasKey(ProductIndexSortField::RandomOrder->value, $options['sort_fields']);
        $this->assertArrayNotHasKey(ProductIndexSortField::RandomOrder->value, $options['secondary_sort_fields']);
    }

    public function test_option_sets_can_use_configured_visible_sort_fields(): void
    {
        $options = ProductIndexFilters::optionSets([
            ProductIndexSortField::Series->value => ProductIndexSortField::Series->label(),
            ProductIndexSortField::Code->value => ProductIndexSortField::Code->label(),
        ]);

        $this->assertSame([
            ProductIndexSortField::Series->value => 'Series',
            ProductIndexSortField::Code->value => 'Product Code',
        ], $options['sort_fields']);
        $this->assertSame($options['sort_fields'], $options['secondary_sort_fields']);
        $this->assertArrayHasKey('sort_directions', $options);
        $this->assertSame('(9) Great', $options['scores'][9]);
    }
}
