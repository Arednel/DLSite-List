<?php

namespace Tests\Unit\Enums;

use App\Enums\ContentFocus;
use App\Enums\ProductIndexSortField;
use App\Support\ContentTerminology;
use Tests\TestCase;

class ProductIndexSortFieldTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(ContentTerminology::class, new ContentTerminology(ContentFocus::General));
    }

    public function test_it_exposes_fixed_sql_sort_columns(): void
    {
        $expectedColumns = [
            ProductIndexSortField::Code->value => 'code_number',
            ProductIndexSortField::Score->value => 'score',
            ProductIndexSortField::DLSiteRatingCount->value => 'dlsite_rating_count',
            ProductIndexSortField::Series->value => 'series',
            ProductIndexSortField::AgeCategory->value => 'age_category',
            ProductIndexSortField::SiteId->value => 'site_id',
            ProductIndexSortField::ProductFormat->value => 'product_format->[0]',
            ProductIndexSortField::AnnouncementDate->value => 'announce_date',
            ProductIndexSortField::Progress->value => 'progress',
            ProductIndexSortField::Priority->value => 'priority',
            ProductIndexSortField::TotalTimesReListened->value => 'num_re_listen_times',
            ProductIndexSortField::ReListenValue->value => 're_listen_value',
            ProductIndexSortField::StartDate->value => 'start_date_sort',
            ProductIndexSortField::FinishDate->value => 'end_date_sort',
            ProductIndexSortField::AddedToTheSiteDate->value => 'created_at',
            ProductIndexSortField::UpdatedAt->value => 'updated_at',
            ProductIndexSortField::Circle->value => 'circle',
            ProductIndexSortField::Publisher->value => 'publisher',
            ProductIndexSortField::Brand->value => 'brand',
            ProductIndexSortField::MakerNames->value => 'maker_names',
            ProductIndexSortField::Scenario->value => 'scenario',
            ProductIndexSortField::Illustration->value => 'illustration',
            ProductIndexSortField::VoiceActor->value => 'voice_actor',
            ProductIndexSortField::Author->value => 'author',
        ];

        foreach ($expectedColumns as $fieldValue => $column) {
            $this->assertSame($column, ProductIndexSortField::from($fieldValue)->sqlColumn());
        }
    }

    public function test_it_exposes_default_sort_dropdown_order(): void
    {
        $this->assertSame([
            ProductIndexSortField::Code->value,
            ProductIndexSortField::Score->value,
            ProductIndexSortField::DLSiteRating->value,
            ProductIndexSortField::DLSiteRatingCount->value,
            ProductIndexSortField::Series->value,
            ProductIndexSortField::AgeCategory->value,
            ProductIndexSortField::SiteId->value,
            ProductIndexSortField::ProductFormat->value,
            ProductIndexSortField::AnnouncementDate->value,
            ProductIndexSortField::Progress->value,
            ProductIndexSortField::Priority->value,
            ProductIndexSortField::TotalTimesReListened->value,
            ProductIndexSortField::ReListenValue->value,
            ProductIndexSortField::StartDate->value,
            ProductIndexSortField::FinishDate->value,
            ProductIndexSortField::AddedToTheSiteDate->value,
            ProductIndexSortField::UpdatedAt->value,
            ProductIndexSortField::Circle->value,
            ProductIndexSortField::Publisher->value,
            ProductIndexSortField::Brand->value,
            ProductIndexSortField::MakerNames->value,
            ProductIndexSortField::Scenario->value,
            ProductIndexSortField::Illustration->value,
            ProductIndexSortField::VoiceActor->value,
            ProductIndexSortField::Author->value,
            ProductIndexSortField::RandomOrder->value,
        ], array_column(ProductIndexSortField::normalizeLayout(null), 'field'));

        $visibleOptions = ProductIndexSortField::optionsFromLayout(ProductIndexSortField::normalizeLayout(null));

        $this->assertArrayHasKey(ProductIndexSortField::AddedToTheSiteDate->value, $visibleOptions);
        $this->assertArrayNotHasKey(ProductIndexSortField::UpdatedAt->value, $visibleOptions);
        $this->assertArrayNotHasKey(ProductIndexSortField::ProductFormat->value, $visibleOptions);
        $this->assertArrayNotHasKey(ProductIndexSortField::SiteId->value, $visibleOptions);
        $this->assertArrayNotHasKey(ProductIndexSortField::AnnouncementDate->value, $visibleOptions);
        $this->assertArrayNotHasKey(ProductIndexSortField::DLSiteRating->value, $visibleOptions);
        $this->assertArrayNotHasKey(ProductIndexSortField::DLSiteRatingCount->value, $visibleOptions);
        $this->assertArrayNotHasKey(ProductIndexSortField::Circle->value, $visibleOptions);
        $this->assertArrayNotHasKey(ProductIndexSortField::MakerNames->value, $visibleOptions);
        $this->assertArrayNotHasKey(ProductIndexSortField::RandomOrder->value, $visibleOptions);
    }

    public function test_it_normalizes_sort_dropdown_layout_order_and_visibility(): void
    {
        $layout = ProductIndexSortField::normalizeLayout([
            ['field' => ProductIndexSortField::Series->value, 'visible' => false],
            ['field' => 'not_real', 'visible' => true],
            ['field' => ProductIndexSortField::Score->value, 'visible' => true],
            ['field' => ProductIndexSortField::Series->value, 'visible' => true],
        ]);

        $this->assertSame([
            ProductIndexSortField::Series->value,
            ProductIndexSortField::Score->value,
            ProductIndexSortField::Code->value,
            ProductIndexSortField::DLSiteRating->value,
            ProductIndexSortField::DLSiteRatingCount->value,
            ProductIndexSortField::AgeCategory->value,
            ProductIndexSortField::SiteId->value,
            ProductIndexSortField::ProductFormat->value,
            ProductIndexSortField::AnnouncementDate->value,
            ProductIndexSortField::Progress->value,
            ProductIndexSortField::Priority->value,
            ProductIndexSortField::TotalTimesReListened->value,
            ProductIndexSortField::ReListenValue->value,
            ProductIndexSortField::StartDate->value,
            ProductIndexSortField::FinishDate->value,
            ProductIndexSortField::AddedToTheSiteDate->value,
            ProductIndexSortField::UpdatedAt->value,
            ProductIndexSortField::Circle->value,
            ProductIndexSortField::Publisher->value,
            ProductIndexSortField::Brand->value,
            ProductIndexSortField::MakerNames->value,
            ProductIndexSortField::Scenario->value,
            ProductIndexSortField::Illustration->value,
            ProductIndexSortField::VoiceActor->value,
            ProductIndexSortField::Author->value,
            ProductIndexSortField::RandomOrder->value,
        ], array_column($layout, 'field'));
        $this->assertFalse($layout[0]['visible']);
        $this->assertTrue($layout[1]['visible']);
        $this->assertSame('Series', $layout[0]['label']);
    }

    public function test_random_order_is_hidden_by_default_and_can_be_enabled_in_the_sort_menu(): void
    {
        $layout = ProductIndexSortField::normalizeLayout([
            ['field' => ProductIndexSortField::Code->value, 'visible' => true],
            ['field' => ProductIndexSortField::Score->value, 'visible' => false],
        ]);

        $randomOrder = collect($layout)->firstWhere('field', ProductIndexSortField::RandomOrder->value);

        $this->assertSame(ProductIndexSortField::RandomOrder->value, $layout[array_key_last($layout)]['field']);
        $this->assertSame([
            'field' => ProductIndexSortField::RandomOrder->value,
            'label' => 'Random Order',
            'visible' => false,
        ], $randomOrder);

        $visibleLayout = ProductIndexSortField::normalizeLayout([
            ['field' => ProductIndexSortField::RandomOrder->value, 'visible' => true],
        ]);
        $this->assertSame(
            'Random Order',
            ProductIndexSortField::optionsFromLayout($visibleLayout)[ProductIndexSortField::RandomOrder->value],
        );
    }

    public function test_it_exposes_visible_options_from_sort_dropdown_layout(): void
    {
        $layout = ProductIndexSortField::normalizeLayout([
            ['field' => ProductIndexSortField::Series->value, 'visible' => true],
            ['field' => ProductIndexSortField::Score->value, 'visible' => false],
        ]);

        $options = ProductIndexSortField::optionsFromLayout($layout);

        $this->assertSame(ProductIndexSortField::Series->label(), $options[ProductIndexSortField::Series->value]);
        $this->assertArrayNotHasKey(ProductIndexSortField::Score->value, $options);
        $this->assertSame([
            ['field' => ProductIndexSortField::Series->value, 'visible' => true],
            ['field' => ProductIndexSortField::Score->value, 'visible' => false],
            ['field' => ProductIndexSortField::Code->value, 'visible' => true],
            ['field' => ProductIndexSortField::DLSiteRating->value, 'visible' => false],
            ['field' => ProductIndexSortField::DLSiteRatingCount->value, 'visible' => false],
            ['field' => ProductIndexSortField::AgeCategory->value, 'visible' => true],
            ['field' => ProductIndexSortField::SiteId->value, 'visible' => false],
            ['field' => ProductIndexSortField::ProductFormat->value, 'visible' => false],
            ['field' => ProductIndexSortField::AnnouncementDate->value, 'visible' => false],
            ['field' => ProductIndexSortField::Progress->value, 'visible' => true],
            ['field' => ProductIndexSortField::Priority->value, 'visible' => true],
            ['field' => ProductIndexSortField::TotalTimesReListened->value, 'visible' => true],
            ['field' => ProductIndexSortField::ReListenValue->value, 'visible' => true],
            ['field' => ProductIndexSortField::StartDate->value, 'visible' => true],
            ['field' => ProductIndexSortField::FinishDate->value, 'visible' => true],
            ['field' => ProductIndexSortField::AddedToTheSiteDate->value, 'visible' => true],
            ['field' => ProductIndexSortField::UpdatedAt->value, 'visible' => false],
            ['field' => ProductIndexSortField::Circle->value, 'visible' => false],
            ['field' => ProductIndexSortField::Publisher->value, 'visible' => false],
            ['field' => ProductIndexSortField::Brand->value, 'visible' => false],
            ['field' => ProductIndexSortField::MakerNames->value, 'visible' => false],
            ['field' => ProductIndexSortField::Scenario->value, 'visible' => false],
            ['field' => ProductIndexSortField::Illustration->value, 'visible' => false],
            ['field' => ProductIndexSortField::VoiceActor->value, 'visible' => false],
            ['field' => ProductIndexSortField::Author->value, 'visible' => false],
            ['field' => ProductIndexSortField::RandomOrder->value, 'visible' => false],
        ], ProductIndexSortField::storageLayout($layout));
    }
}
