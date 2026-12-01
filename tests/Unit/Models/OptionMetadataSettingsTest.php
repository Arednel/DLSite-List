<?php

namespace Tests\Unit\Models;

use App\Enums\ContentFocus;
use App\Enums\DlsiteLanguage;
use App\Enums\ProductField;
use App\Enums\ProductIndexSortField;
use App\Enums\RatingScale;
use App\Enums\RatingVisualStyle;
use App\Enums\UiLanguage;
use App\Models\Option;
use App\Support\ProductFieldLayout;
use App\Support\ProductIndexContentOverflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OptionMetadataSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_ui_language_defaults_to_english_and_normalizes_saved_values(): void
    {
        $this->assertSame(UiLanguage::English, Option::uiLanguage());

        Option::setUiLanguage(UiLanguage::Japanese);

        $this->assertSame(UiLanguage::Japanese, Option::uiLanguage());
        $this->assertDatabaseHas('options', [
            'key' => Option::UI_LANGUAGE,
            'value' => UiLanguage::Japanese->value,
        ]);

        Option::setUiLanguage('unsupported');

        $this->assertSame(UiLanguage::English, Option::uiLanguage());
        $this->assertDatabaseHas('options', [
            'key' => Option::UI_LANGUAGE,
            'value' => UiLanguage::English->value,
        ]);
    }


    public function test_rating_settings_default_normalize_and_reset(): void
    {
        $this->assertSame(RatingScale::Ten, Option::ratingScale());
        $this->assertSame(RatingVisualStyle::Simple, Option::ratingVisualStyle());

        Option::setRatingScale(RatingScale::Five);
        Option::setRatingVisualStyle(RatingVisualStyle::ExtendedDLSite);

        $this->assertSame(RatingScale::Five, Option::ratingScale());
        $this->assertSame(RatingVisualStyle::ExtendedDLSite, Option::ratingVisualStyle());

        Option::query()->updateOrCreate(['key' => Option::RATING_SCALE], ['value' => 'invalid']);
        Option::query()->updateOrCreate(['key' => Option::RATING_VISUAL_STYLE], ['value' => 'invalid']);

        $this->assertSame(RatingScale::Ten, Option::ratingScale());
        $this->assertSame(RatingVisualStyle::Simple, Option::ratingVisualStyle());

        Option::resetRatingSettingsToDefault();

        $this->assertDatabaseMissing('options', ['key' => Option::RATING_SCALE]);
        $this->assertDatabaseMissing('options', ['key' => Option::RATING_VISUAL_STYLE]);
    }

    public function test_ui_language_can_be_reset_to_english_by_removing_its_option(): void
    {
        Option::setUiLanguage(UiLanguage::Japanese);

        Option::resetUiLanguageToDefault();

        $this->assertSame(UiLanguage::English, Option::uiLanguage());
        $this->assertDatabaseMissing('options', ['key' => Option::UI_LANGUAGE]);
    }

    public function test_dlsite_metadata_language_follows_ui_by_default_and_can_be_selected_independently(): void
    {
        $this->assertTrue(Option::dlsiteMetadataLanguageFollowsUi());
        $this->assertSame(DlsiteLanguage::English, Option::dlsiteMetadataLanguage());
        $this->assertSame(DlsiteLanguage::English, Option::effectiveDlsiteMetadataLanguage());

        Option::setUiLanguage(UiLanguage::Japanese);

        $this->assertSame(DlsiteLanguage::Japanese, Option::effectiveDlsiteMetadataLanguage());

        Option::setUiLanguage(UiLanguage::TraditionalChinese);

        $this->assertSame(DlsiteLanguage::TraditionalChinese, Option::effectiveDlsiteMetadataLanguage());

        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::English);

        $this->assertFalse(Option::dlsiteMetadataLanguageFollowsUi());
        $this->assertSame(DlsiteLanguage::English, Option::effectiveDlsiteMetadataLanguage());

        Option::setDlsiteMetadataLanguage('unsupported');

        $this->assertSame(DlsiteLanguage::English, Option::dlsiteMetadataLanguage());
    }

    public function test_effective_fetch_languages_always_include_japanese_and_the_displayed_language(): void
    {
        $this->assertSame([DlsiteLanguage::English], Option::dlsiteMetadataFetchLanguages());
        Option::setUiLanguage(UiLanguage::Japanese);
        Option::query()->updateOrCreate(
            ['key' => Option::DLSITE_METADATA_FETCH_LANGUAGES],
            ['value' => json_encode(['jp', 'en', 'en', 'unsupported', null], JSON_THROW_ON_ERROR)],
        );
        $this->assertSame([DlsiteLanguage::English], Option::dlsiteMetadataFetchLanguages());

        Option::setDlsiteMetadataFetchLanguages([
            DlsiteLanguage::Japanese,
            DlsiteLanguage::English,
            DlsiteLanguage::English->value,
        ]);
        $this->assertSame([DlsiteLanguage::English], Option::dlsiteMetadataFetchLanguages());

        $this->assertSame(
            [DlsiteLanguage::Japanese, DlsiteLanguage::English],
            Option::effectiveDlsiteMetadataFetchLanguages(),
        );

        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);
        Option::setDlsiteMetadataFetchLanguages([]);

        $this->assertSame([], Option::dlsiteMetadataFetchLanguages());
        $this->assertSame([DlsiteLanguage::Japanese], Option::effectiveDlsiteMetadataFetchLanguages());

        Option::setDlsiteMetadataLanguage(DlsiteLanguage::English);
        $this->assertSame([DlsiteLanguage::Japanese, DlsiteLanguage::English], Option::effectiveDlsiteMetadataFetchLanguages());
    }

    public function test_dlsite_metadata_fetch_language_setter_rejects_unsupported_values(): void
    {
        $this->expectException(\ValueError::class);

        Option::setDlsiteMetadataFetchLanguages(['unsupported']);
    }

    public function test_effective_dlsite_metadata_language_reads_its_options_in_one_query(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);

        $optionQueries = [];
        DB::listen(function ($query) use (&$optionQueries): void {
            if (str_contains(strtolower($query->sql), 'options')) {
                $optionQueries[] = $query->sql;
            }
        });

        $this->assertSame(DlsiteLanguage::Japanese, Option::effectiveDlsiteMetadataLanguage());
        $this->assertCount(1, $optionQueries, implode("\n", $optionQueries));
    }

    public function test_effective_dlsite_metadata_fetch_languages_reads_its_options_in_one_query(): void
    {
        Option::setUiLanguage(UiLanguage::Japanese);
        Option::setDlsiteMetadataFetchLanguages([DlsiteLanguage::English]);

        $optionQueries = [];
        DB::listen(function ($query) use (&$optionQueries): void {
            if (str_contains(strtolower($query->sql), 'options')) {
                $optionQueries[] = $query->sql;
            }
        });

        $this->assertSame(
            [DlsiteLanguage::Japanese, DlsiteLanguage::English],
            Option::effectiveDlsiteMetadataFetchLanguages(),
        );
        $this->assertCount(1, $optionQueries, implode("\n", $optionQueries));
    }

    public function test_dlsite_metadata_language_settings_can_be_reset_to_defaults(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);

        Option::resetDlsiteMetadataLanguageSettingsToDefault();

        $this->assertTrue(Option::dlsiteMetadataLanguageFollowsUi());
        $this->assertSame(DlsiteLanguage::English, Option::dlsiteMetadataLanguage());
        $this->assertDatabaseMissing('options', ['key' => Option::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI]);
        $this->assertDatabaseMissing('options', ['key' => Option::DLSITE_METADATA_LANGUAGE]);
        $this->assertDatabaseMissing('options', ['key' => Option::DLSITE_METADATA_FETCH_LANGUAGES]);
    }

    public function test_content_focus_defaults_to_general_and_can_be_saved_and_reset(): void
    {
        $this->assertSame(ContentFocus::General, Option::contentFocus());

        Option::setContentFocus(ContentFocus::Listening);

        $this->assertSame(ContentFocus::Listening, Option::contentFocus());
        $this->assertDatabaseHas('options', [
            'key' => Option::CONTENT_FOCUS,
            'value' => ContentFocus::Listening->value,
        ]);

        Option::setContentFocus('unsupported');

        $this->assertSame(ContentFocus::General, Option::contentFocus());

        Option::resetContentFocusToDefault();

        $this->assertSame(ContentFocus::General, Option::contentFocus());
        $this->assertDatabaseMissing('options', ['key' => Option::CONTENT_FOCUS]);
    }

    public function test_auto_series_defaults_to_enabled_and_can_be_saved(): void
    {
        $this->assertTrue(Option::autoSeriesFromTitleName());

        Option::setAutoSeriesFromTitleName(false);

        $this->assertFalse(Option::autoSeriesFromTitleName());
    }

    public function test_dlsite_age_appropriate_links_default_to_disabled_and_can_be_reset(): void
    {
        $this->assertFalse(Option::dlsiteAgeAppropriateLinksEnabled());

        Option::setDlsiteAgeAppropriateLinksEnabled(true);

        $this->assertTrue(Option::dlsiteAgeAppropriateLinksEnabled());

        Option::resetDlsiteAgeAppropriateLinksEnabledToDefault();

        $this->assertFalse(Option::dlsiteAgeAppropriateLinksEnabled());
    }

    public function test_dlsite_announcement_links_default_to_enabled_and_can_be_reset(): void
    {
        $this->assertTrue(Option::dlsiteAnnounceLinksEnabled());

        Option::setDlsiteAnnounceLinksEnabled(false);
        $this->assertFalse(Option::dlsiteAnnounceLinksEnabled());

        Option::resetDlsiteAnnounceLinksEnabledToDefault();
        $this->assertTrue(Option::dlsiteAnnounceLinksEnabled());
    }

    public function test_optional_product_statuses_default_save_and_reset(): void
    {
        $this->assertSame([
            'on_hold' => false,
            'dropped' => false,
        ], Option::optionalProductStatuses());

        Option::setOptionalProductStatuses([
            'on_hold' => true,
            'dropped' => false,
        ]);

        $this->assertSame([
            'on_hold' => true,
            'dropped' => false,
        ], Option::optionalProductStatuses());

        Option::resetOptionalProductStatusesToDefault();

        $this->assertSame(Option::DEFAULT_OPTIONAL_PRODUCT_STATUSES, Option::optionalProductStatuses());
        $this->assertDatabaseMissing('options', ['key' => Option::OPTIONAL_PRODUCT_STATUSES]);
    }

    public function test_tag_library_index_group_ordering_defaults_to_disabled_and_can_be_saved(): void
    {
        $this->assertFalse(Option::tagLibraryIndexGroupOrderingEnabled());

        Option::setTagLibraryIndexGroupOrderingEnabled(true);

        $this->assertTrue(Option::tagLibraryIndexGroupOrderingEnabled());

        Option::setTagLibraryIndexGroupOrderingEnabled(false);

        $this->assertFalse(Option::tagLibraryIndexGroupOrderingEnabled());
    }

    public function test_tag_color_surfaces_default_to_index_and_tag_library_only_and_can_be_saved(): void
    {
        $this->assertSame([
            'index' => true,
            'tag_library' => true,
            'autocomplete' => false,
            'edit_readonly' => false,
            'refetch' => false,
        ], Option::tagColorSurfaces());

        Option::setTagColorSurfaces([
            'index' => false,
            'tag_library' => false,
            'autocomplete' => true,
            'edit_readonly' => true,
            'refetch' => true,
            'unknown' => true,
        ]);

        $this->assertSame([
            'index' => false,
            'tag_library' => false,
            'autocomplete' => true,
            'edit_readonly' => true,
            'refetch' => true,
        ], Option::tagColorSurfaces());

        DB::table('options')->updateOrInsert(
            ['key' => Option::TAG_COLOR_SURFACES],
            ['value' => '{"index":true,"tag_library":true'],
        );

        $this->assertSame([
            'index' => true,
            'tag_library' => true,
            'autocomplete' => false,
            'edit_readonly' => false,
            'refetch' => false,
        ], Option::tagColorSurfaces());
    }

    public function test_product_form_theme_defaults_to_black_and_normalizes_invalid_values(): void
    {
        $this->assertSame(Option::PRODUCT_FORM_THEME_BLACK, Option::productFormTheme());
        $this->assertSame([
            Option::PRODUCT_FORM_THEME_CHERRY => 'Cherry',
            Option::PRODUCT_FORM_THEME_BLACK => 'Black',
        ], Option::productFormThemeOptions());

        Option::setProductFormTheme(Option::PRODUCT_FORM_THEME_CHERRY);

        $this->assertSame(Option::PRODUCT_FORM_THEME_CHERRY, Option::productFormTheme());

        Option::setProductFormTheme(Option::PRODUCT_FORM_THEME_BLACK);

        $this->assertSame(Option::PRODUCT_FORM_THEME_BLACK, Option::productFormTheme());

        Option::query()->updateOrCreate(
            ['key' => Option::PRODUCT_FORM_THEME],
            ['value' => 'not-a-theme'],
        );

        $this->assertSame(Option::PRODUCT_FORM_THEME_BLACK, Option::productFormTheme());
    }

    public function test_product_form_modal_settings_use_safe_defaults_and_normalize_invalid_values(): void
    {
        $this->assertFalse(Option::productFormModalEnabled());
        $this->assertSame(
            Option::PRODUCT_FORM_MODAL_COMPLETION_REDIRECT,
            Option::productFormModalCompletionAction(),
        );
        $this->assertSame([
            Option::PRODUCT_FORM_MODAL_COMPLETION_REDIRECT => 'Follow redirect',
            Option::PRODUCT_FORM_MODAL_COMPLETION_REFRESH => 'Refresh current page',
            Option::PRODUCT_FORM_MODAL_COMPLETION_CLOSE => 'Close modal only',
        ], Option::productFormModalCompletionOptions());

        Option::setProductFormModalEnabled(true);
        Option::setProductFormModalCompletionAction(Option::PRODUCT_FORM_MODAL_COMPLETION_CLOSE);

        $this->assertTrue(Option::productFormModalEnabled());
        $this->assertSame(
            Option::PRODUCT_FORM_MODAL_COMPLETION_CLOSE,
            Option::productFormModalCompletionAction(),
        );

        Option::query()->updateOrCreate(
            ['key' => Option::PRODUCT_FORM_MODAL_COMPLETION_ACTION],
            ['value' => 'not-an-action'],
        );

        $this->assertSame(
            Option::PRODUCT_FORM_MODAL_COMPLETION_REDIRECT,
            Option::productFormModalCompletionAction(),
        );

        Option::resetProductFormModalSettingsToDefault();

        $this->assertFalse(Option::productFormModalEnabled());
        $this->assertSame(
            Option::PRODUCT_FORM_MODAL_COMPLETION_REDIRECT,
            Option::productFormModalCompletionAction(),
        );
    }

    public function test_field_layouts_are_normalized_when_saved(): void
    {
        Option::setIndexFieldLayout([
            ['field' => 'description', 'visible' => true],
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
            ['field' => ProductField::Score->value, 'visible' => false],
        ]);

        $layout = Option::indexFieldLayout();

        $this->assertSame(ProductField::Image->value, $layout[0]['field']);
        $this->assertTrue($layout[0]['visible']);
        $this->assertSame(ProductField::Title->value, $layout[1]['field']);
        $this->assertTrue($layout[1]['visible']);
        $this->assertTrue($layout[1]['visibility_locked']);
        $this->assertTrue($layout[1]['notes_visible']);
        $this->assertSame(ProductField::DescriptionJapanese->value, $layout[2]['field']);
        $this->assertTrue($layout[2]['visible']);
        $this->assertSame(ProductField::DescriptionLocalized->value, $layout[3]['field']);
        $this->assertFalse($layout[3]['visible']);
        $this->assertSame(ProductField::Score->value, $layout[4]['field']);
        $this->assertFalse($layout[4]['visible']);
        $this->assertNotContains('description', collect($layout)->pluck('field')->all());
        $this->assertContains(ProductField::Tags->value, collect($layout)->pluck('field')->all());
        $this->assertArrayNotHasKey('note', collect($layout)->firstWhere('field', ProductField::Notes->value));

        $storedLayout = json_decode(DB::table('options')->where('key', Option::INDEX_FIELD_LAYOUT)->value('value'), true);

        $this->assertArrayNotHasKey('note', collect($storedLayout)->firstWhere('field', ProductField::Notes->value));
    }

    public function test_index_field_layout_column_widths_are_normalized_for_storage(): void
    {
        Option::setIndexFieldLayout([
            [
                'field' => ProductField::Title->value,
                'visible' => true,
                'width_mode' => ProductFieldLayout::INDEX_WIDTH_MODE_DEFAULT,
                'width' => '999px',
            ],
            [
                'field' => ProductField::Tags->value,
                'visible' => true,
                'width_mode' => ProductFieldLayout::INDEX_WIDTH_MODE_CUSTOM,
                'width' => '180px',
            ],
        ]);

        $layout = collect(Option::indexFieldLayout())->keyBy('field');

        $this->assertSame(ProductFieldLayout::INDEX_WIDTH_MODE_DEFAULT, $layout[ProductField::Title->value]['width_mode']);
        $this->assertSame('', $layout[ProductField::Title->value]['width']);
        $this->assertSame(ProductFieldLayout::INDEX_WIDTH_MODE_CUSTOM, $layout[ProductField::Tags->value]['width_mode']);
        $this->assertSame('180px', $layout[ProductField::Tags->value]['width']);

        $stored = collect(json_decode(
            DB::table('options')->where('key', Option::INDEX_FIELD_LAYOUT)->value('value'),
            true,
        ))->keyBy('field');

        $this->assertArrayNotHasKey('width_mode', $stored[ProductField::Title->value]);
        $this->assertArrayNotHasKey('width', $stored[ProductField::Title->value]);
        $this->assertSame(ProductFieldLayout::INDEX_WIDTH_MODE_CUSTOM, $stored[ProductField::Tags->value]['width_mode']);
        $this->assertSame('180px', $stored[ProductField::Tags->value]['width']);
    }

    public function test_dlsite_metadata_option_key_migration_renames_persisted_keys_and_rolls_back(): void
    {
        DB::table('options')->insert([
            ['key' => 'fetched_tag_language_follows_ui', 'value' => '0'],
            ['key' => 'fetched_tag_language', 'value' => 'ja'],
        ]);

        $migration = require database_path('migrations/2026_11_19_000000_rename_dlsite_metadata_option_keys.php');
        $migration->up();

        $this->assertDatabaseMissing('options', ['key' => 'fetched_tag_language_follows_ui']);
        $this->assertDatabaseMissing('options', ['key' => 'fetched_tag_language']);
        $this->assertDatabaseHas('options', [
            'key' => Option::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
            'value' => '0',
        ]);
        $this->assertDatabaseHas('options', [
            'key' => Option::DLSITE_METADATA_LANGUAGE,
            'value' => 'ja',
        ]);

        $migration->down();

        $this->assertDatabaseHas('options', ['key' => 'fetched_tag_language_follows_ui', 'value' => '0']);
        $this->assertDatabaseHas('options', ['key' => 'fetched_tag_language', 'value' => 'ja']);
        $this->assertDatabaseMissing('options', ['key' => Option::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI]);
        $this->assertDatabaseMissing('options', ['key' => Option::DLSITE_METADATA_LANGUAGE]);
    }

    public function test_dlsite_metadata_option_key_migration_preserves_existing_canonical_rows_on_collision(): void
    {
        DB::table('options')->insert([
            ['key' => 'fetched_tag_language', 'value' => 'ja'],
            ['key' => Option::DLSITE_METADATA_LANGUAGE, 'value' => 'en'],
        ]);

        $migration = require database_path('migrations/2026_11_19_000000_rename_dlsite_metadata_option_keys.php');
        $migration->up();

        $this->assertDatabaseMissing('options', ['key' => 'fetched_tag_language']);
        $this->assertDatabaseHas('options', [
            'key' => Option::DLSITE_METADATA_LANGUAGE,
            'value' => 'en',
        ]);
    }

    public function test_localized_description_field_migration_updates_all_saved_layouts_without_reordering(): void
    {
        $keys = [
            Option::INDEX_FIELD_LAYOUT,
            Option::EDIT_FIELD_LAYOUT,
            Option::FILTER_FIELD_LAYOUT,
            Option::QUICK_ADD_FIELD_LAYOUT,
            Option::BULK_IMPORT_FIELD_LAYOUT,
            Option::CUSTOM_QUICK_ADD_FIELD_LAYOUT,
        ];
        $legacy = [
            ['field' => 'notes', 'visible' => false],
            ['field' => 'description_english', 'visible' => true, 'editable' => true],
            ['field' => 'title', 'visible' => true],
        ];

        foreach ($keys as $key) {
            DB::table('options')->insert([
                'key' => $key,
                'value' => json_encode($legacy, JSON_THROW_ON_ERROR),
            ]);
        }

        $migration = require database_path('migrations/2026_11_19_000001_rename_localized_description_field_in_saved_layouts.php');
        $migration->up();

        foreach ($keys as $key) {
            $stored = json_decode(DB::table('options')->where('key', $key)->value('value'), true);
            $this->assertSame([
                ['field' => 'notes', 'visible' => false],
                ['field' => ProductField::DescriptionLocalized->value, 'visible' => true, 'editable' => true],
                ['field' => 'title', 'visible' => true],
            ], $stored, $key);
        }

        $migration->down();

        foreach ($keys as $key) {
            $stored = json_decode(DB::table('options')->where('key', $key)->value('value'), true);
            $this->assertSame($legacy, $stored, $key);
        }
    }

    public function test_product_code_field_migration_preserves_existing_custom_layouts(): void
    {
        $layouts = [
            Option::QUICK_ADD_FIELD_LAYOUT => [
                ['field' => 'notes', 'visible' => false],
                ['field' => 'rj_code', 'visible' => true, 'visibility_locked' => true],
                ['field' => 'title', 'visible' => true],
            ],
            Option::BULK_IMPORT_FIELD_LAYOUT => [
                ['field' => 'rj_code', 'visible' => true, 'visibility_locked' => true],
                ['field' => 'score', 'visible' => false],
            ],
            Option::CUSTOM_QUICK_ADD_FIELD_LAYOUT => [
                ['field' => 'title', 'visible' => true],
                ['field' => 'rj_code', 'visible' => true, 'visibility_locked' => true],
            ],
        ];

        foreach ($layouts as $key => $layout) {
            DB::table('options')->insert([
                'key' => $key,
                'value' => json_encode($layout, JSON_THROW_ON_ERROR),
            ]);
        }

        $migration = require database_path('migrations/2026_10_02_000001_rename_product_code_field_in_saved_layouts.php');
        $migration->up();

        foreach ($layouts as $key => $original) {
            $expected = array_map(static function (array $row): array {
                if ($row['field'] === 'rj_code') {
                    $row['field'] = ProductField::ProductCode->value;
                }

                return $row;
            }, $original);

            $stored = json_decode(DB::table('options')->where('key', $key)->value('value'), true);
            $this->assertSame($expected, $stored, $key);
        }

        $migration->down();

        foreach ($layouts as $key => $original) {
            $stored = json_decode(DB::table('options')->where('key', $key)->value('value'), true);
            $this->assertSame($original, $stored, $key);
        }
    }

    public function test_index_sort_code_field_migration_preserves_custom_order_and_visibility(): void
    {
        $legacy = [
            ['field' => 'score', 'visible' => false],
            ['field' => 'rj', 'visible' => true],
            ['field' => 'series', 'visible' => true],
        ];
        DB::table('options')->insert([
            'key' => Option::INDEX_SORT_FIELD_LAYOUT,
            'value' => json_encode($legacy, JSON_THROW_ON_ERROR),
        ]);

        $migration = require database_path('migrations/2026_10_02_000003_rename_index_sort_code_field_in_saved_layout.php');
        $migration->up();

        $stored = json_decode(DB::table('options')->where('key', Option::INDEX_SORT_FIELD_LAYOUT)->value('value'), true);
        $this->assertSame([
            ['field' => 'score', 'visible' => false],
            ['field' => 'product_code', 'visible' => true],
            ['field' => 'series', 'visible' => true],
        ], $stored);

        $migration->down();
        $this->assertSame($legacy, json_decode(DB::table('options')->where('key', Option::INDEX_SORT_FIELD_LAYOUT)->value('value'), true));
    }

    public function test_quick_add_field_layouts_are_normalized_when_saved(): void
    {
        Option::setQuickAddFieldLayout([
            ['field' => ProductField::Notes->value, 'visible' => false],
            ['field' => ProductField::ProductCode->value, 'visible' => false],
            ['field' => 'not_real', 'visible' => true],
        ]);
        Option::setBulkImportFieldLayout([
            ['field' => ProductField::Notes->value, 'visible' => false],
            ['field' => ProductField::ProductCode->value, 'visible' => false],
        ]);
        Option::setCustomQuickAddFieldLayout([
            ['field' => ProductField::ProductCode->value, 'visible' => false],
            ['field' => ProductField::Title->value, 'visible' => false],
            ['field' => ProductField::AgeCategory->value, 'visible' => false],
            ['field' => ProductField::Image->value, 'visible' => false],
            ['field' => ProductField::SampleImages->value, 'visible' => false],
        ]);

        $quickAddLayout = Option::quickAddFieldLayout();
        $bulkImportLayout = Option::bulkImportFieldLayout();
        $customQuickAddLayout = Option::customQuickAddFieldLayout();

        $productCodeRow = collect($quickAddLayout)->firstWhere('field', ProductField::ProductCode->value);

        $this->assertTrue($productCodeRow['visible']);
        $this->assertTrue($productCodeRow['visibility_locked']);
        $this->assertFalse(collect($quickAddLayout)->firstWhere('field', ProductField::Notes->value)['visible']);
        $this->assertTrue(collect($bulkImportLayout)->firstWhere('field', ProductField::ProductCode->value)['visible']);
        $this->assertFalse(collect($bulkImportLayout)->firstWhere('field', ProductField::Notes->value)['visible']);
        $this->assertTrue(collect($customQuickAddLayout)->firstWhere('field', ProductField::Title->value)['visible']);
        $this->assertTrue(collect($customQuickAddLayout)->firstWhere('field', ProductField::AgeCategory->value)['visible']);
        $this->assertFalse(collect($customQuickAddLayout)->firstWhere('field', ProductField::Image->value)['visible']);
        $this->assertFalse(collect($customQuickAddLayout)->firstWhere('field', ProductField::SampleImages->value)['visible']);

        Option::resetFieldLayoutsToDefault();

        $this->assertDatabaseMissing('options', ['key' => Option::QUICK_ADD_FIELD_LAYOUT]);
        $this->assertDatabaseMissing('options', ['key' => Option::BULK_IMPORT_FIELD_LAYOUT]);
        $this->assertDatabaseMissing('options', ['key' => Option::CUSTOM_QUICK_ADD_FIELD_LAYOUT]);
        $this->assertSame(
            ProductField::ProductCode->value,
            Option::quickAddFieldLayout()[0]['field'],
        );
        $this->assertSame(
            ProductField::ProductCode->value,
            Option::bulkImportFieldLayout()[0]['field'],
        );
        $this->assertSame(
            ProductField::ProductCode->value,
            Option::customQuickAddFieldLayout()[0]['field'],
        );
    }

    public function test_bulk_import_layout_uses_quick_add_canonical_defaults_without_copying_saved_layout(): void
    {
        $defaultQuickAddLayout = Option::quickAddFieldLayout();
        $defaultBulkImportLayout = Option::bulkImportFieldLayout();

        $this->assertSame($defaultQuickAddLayout, $defaultBulkImportLayout);

        Option::setQuickAddFieldLayout([
            ['field' => ProductField::Notes->value, 'visible' => false],
        ]);

        $this->assertFalse(collect(Option::quickAddFieldLayout())->firstWhere('field', ProductField::Notes->value)['visible']);
        $this->assertTrue(collect(Option::bulkImportFieldLayout())->firstWhere('field', ProductField::Notes->value)['visible']);
        $this->assertDatabaseMissing('options', ['key' => Option::BULK_IMPORT_FIELD_LAYOUT]);
    }

    public function test_bulk_import_layout_is_independent_after_it_is_saved(): void
    {
        Option::setQuickAddFieldLayout([
            ['field' => ProductField::Notes->value, 'visible' => false],
        ]);
        Option::setBulkImportFieldLayout(Option::quickAddFieldLayout());

        Option::setQuickAddFieldLayout([
            ['field' => ProductField::Notes->value, 'visible' => true],
        ]);

        $this->assertTrue(collect(Option::quickAddFieldLayout())->firstWhere('field', ProductField::Notes->value)['visible']);
        $this->assertFalse(collect(Option::bulkImportFieldLayout())->firstWhere('field', ProductField::Notes->value)['visible']);
    }

    public function test_product_index_settings_default_and_saved_values_are_normalized(): void
    {
        $defaults = Option::productIndexSettings();

        $this->assertSame(Option::DEFAULT_INDEX_PER_PAGE, $defaults->perPage);
        $this->assertSame($this->visibleDefaultSortOptions(), $defaults->indexSortFieldOptions);
        $this->assertFalse(collect($defaults->indexSortFieldLayout)->firstWhere('field', ProductIndexSortField::UpdatedAt->value)['visible']);
        $this->assertFalse(collect($defaults->indexSortFieldLayout)->firstWhere('field', ProductIndexSortField::ProductFormat->value)['visible']);
        $this->assertFalse(collect($defaults->indexSortFieldLayout)->firstWhere('field', ProductIndexSortField::AnnouncementDate->value)['visible']);
        $this->assertFalse(collect($defaults->indexSortFieldLayout)->firstWhere('field', ProductIndexSortField::Circle->value)['visible']);
        $this->assertFalse(collect($defaults->indexSortFieldLayout)->firstWhere('field', ProductIndexSortField::Publisher->value)['visible']);
        $this->assertFalse(collect($defaults->indexSortFieldLayout)->firstWhere('field', ProductIndexSortField::Brand->value)['visible']);
        $this->assertFalse(collect($defaults->indexSortFieldLayout)->firstWhere('field', ProductIndexSortField::MakerNames->value)['visible']);
        $this->assertFalse(collect($defaults->indexSortFieldLayout)->firstWhere('field', ProductIndexSortField::RandomOrder->value)['visible']);
        $this->assertSame(ProductIndexSortField::RandomOrder->value, $defaults->indexSortFieldLayout[array_key_last($defaults->indexSortFieldLayout)]['field']);
        $this->assertSame(ProductField::Image->value, $defaults->indexColumns[0]['field']);
        $this->assertSame(ProductField::Edit->value, $defaults->indexColumns[array_key_last($defaults->indexColumns)]['field']);
        $this->assertContains(ProductField::Title->value, $defaults->visibleIndexFields);
        $this->assertContains(ProductField::Edit->value, $defaults->visibleIndexFields);
        $this->assertTrue($defaults->titleNotesVisible);
        $this->assertSame(ProductField::Title->value, $defaults->filterFields[0]['field']);
        $this->assertFalse($defaults->indexGroupOrderingEnabled);
        $this->assertFalse($defaults->searchHiddenDescriptionsEnabled);
        $this->assertFalse($defaults->indexImageViewerEnabled);
        $this->assertSame(RatingScale::Ten, $defaults->ratingScale);
        $this->assertSame(RatingVisualStyle::Simple, $defaults->ratingVisualStyle);
        $this->assertSame(Option::DEFAULT_OPTIONAL_PRODUCT_STATUSES, $defaults->optionalProductStatuses);
        $this->assertSame(Option::DEFAULT_TAG_COLOR_SURFACES, $defaults->tagColorSurfaces);
        $this->assertSame(ProductIndexContentOverflow::DEFAULTS, $defaults->contentOverflow);
        $this->assertFalse($defaults->productFormModalEnabled);
        $this->assertFalse($defaults->dlsiteAgeAppropriateLinksEnabled);
        $this->assertSame(
            Option::PRODUCT_FORM_MODAL_COMPLETION_REDIRECT,
            $defaults->productFormModalCompletionAction,
        );
        $this->assertSame([
            ProductField::Title->value,
            ProductField::Score->value,
            ProductField::Series->value,
            ProductField::AgeCategory->value,
            ProductField::Progress->value,
            ProductField::Notes->value,
            ProductField::Priority->value,
            ProductField::TotalTimesReListened->value,
            ProductField::ReListenValue->value,
            ProductField::Tags->value,
        ], collect($defaults->filterFields)->pluck('field')->all());
        Option::setIndexPerPage(250);
        Option::setIndexFieldLayout([
            ['field' => ProductField::Title->value, 'visible' => true, 'notes_visible' => false],
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true],
            ['field' => ProductField::Score->value, 'visible' => false],
        ]);
        Option::setFilterFieldLayout([
            ['field' => ProductField::Priority->value, 'visible' => true],
            ['field' => ProductField::Title->value, 'visible' => false],
        ]);
        Option::setIndexSortFieldLayout([
            ['field' => ProductIndexSortField::Series->value, 'visible' => true],
            ['field' => ProductIndexSortField::Score->value, 'visible' => false],
        ]);
        Option::setTagLibraryIndexGroupOrderingEnabled(true);
        Option::setIndexSearchHiddenDescriptionsEnabled(true);
        Option::setIndexImageViewerEnabled(true);
        Option::setRatingScale(RatingScale::Five);
        Option::setRatingVisualStyle(RatingVisualStyle::ExtendedDLSite);
        Option::setOptionalProductStatuses([
            'on_hold' => true,
            'dropped' => false,
        ]);
        Option::setTagColorSurfaces([
            Option::TAG_COLOR_SURFACE_INDEX => false,
            Option::TAG_COLOR_SURFACE_REFETCH => true,
        ]);
        Option::setProductFormModalEnabled(true);
        Option::setProductFormModalCompletionAction(Option::PRODUCT_FORM_MODAL_COMPLETION_REFRESH);
        Option::setDlsiteAgeAppropriateLinksEnabled(true);
        Option::setIndexContentOverflow([
            'inline_notes' => ['enabled' => true, 'height' => '6rem'],
            'notes_column' => ['enabled' => false, 'height' => '120px'],
            'tags' => ['enabled' => true, 'height' => '25vh'],
        ]);

        $settings = Option::productIndexSettings();

        $this->assertSame(250, $settings->perPage);
        $this->assertSame(ProductField::DescriptionJapanese->value, $settings->indexColumns[2]['field']);
        $this->assertSame(ProductField::DescriptionLocalized->value, $settings->indexColumns[3]['field']);
        $this->assertContains(ProductField::DescriptionJapanese->value, $settings->visibleIndexFields);
        $this->assertContains(ProductField::DescriptionLocalized->value, $settings->visibleIndexFields);
        $this->assertNotContains(ProductField::Score->value, $settings->visibleIndexFields);
        $this->assertFalse($settings->titleNotesVisible);
        $filterFieldIds = collect($settings->filterFields)->pluck('field')->all();

        $this->assertContains(ProductField::Priority->value, $filterFieldIds);
        $this->assertNotContains(ProductField::Title->value, $filterFieldIds);
        $this->assertSame(ProductIndexSortField::Series->value, $settings->indexSortFieldLayout[0]['field']);
        $this->assertArrayHasKey(ProductIndexSortField::Series->value, $settings->indexSortFieldOptions);
        $this->assertArrayNotHasKey(ProductIndexSortField::Score->value, $settings->indexSortFieldOptions);
        $this->assertTrue($settings->indexGroupOrderingEnabled);
        $this->assertTrue($settings->searchHiddenDescriptionsEnabled);
        $this->assertTrue($settings->indexImageViewerEnabled);
        $this->assertSame(RatingScale::Five, $settings->ratingScale);
        $this->assertSame(RatingVisualStyle::ExtendedDLSite, $settings->ratingVisualStyle);
        $this->assertSame([
            'on_hold' => true,
            'dropped' => false,
        ], $settings->optionalProductStatuses);
        $this->assertFalse($settings->tagColorSurfaces[Option::TAG_COLOR_SURFACE_INDEX]);
        $this->assertTrue($settings->tagColorSurfaces[Option::TAG_COLOR_SURFACE_REFETCH]);
        $this->assertTrue($settings->productFormModalEnabled);
        $this->assertTrue($settings->dlsiteAgeAppropriateLinksEnabled);
        $this->assertSame([
            'inline_notes' => ['enabled' => true, 'height' => '6rem'],
            'notes_column' => ['enabled' => false, 'height' => '80px'],
            'tags' => ['enabled' => true, 'height' => '25vh'],
        ], $settings->contentOverflow);
        $this->assertSame(
            Option::PRODUCT_FORM_MODAL_COMPLETION_REFRESH,
            $settings->productFormModalCompletionAction,
        );
    }

    public function test_product_index_settings_fall_back_from_invalid_saved_values(): void
    {
        Option::query()->updateOrCreate(['key' => Option::INDEX_PER_PAGE], ['value' => '0']);
        Option::query()->updateOrCreate(['key' => Option::INDEX_FIELD_LAYOUT], ['value' => 'not-json']);
        Option::query()->updateOrCreate(['key' => Option::FILTER_FIELD_LAYOUT], ['value' => 'not-json']);
        Option::query()->updateOrCreate(['key' => Option::INDEX_SORT_FIELD_LAYOUT], ['value' => 'not-json']);
        Option::query()->updateOrCreate([
            'key' => Option::INDEX_TABLE_WIDTH,
        ], [
            'value' => json_encode([
                'mode' => Option::INDEX_TABLE_WIDTH_CUSTOM,
                'custom' => 'calc(100%)',
            ]),
        ]);
        Option::query()->updateOrCreate([
            'key' => Option::INDEX_CONTENT_OVERFLOW,
        ], [
            'value' => json_encode([
                'inline_notes' => ['enabled' => true, 'height' => 'calc(100%)'],
                'notes_column' => ['enabled' => true, 'height' => '5rem'],
                'tags' => 'invalid',
            ]),
        ]);

        $settings = Option::productIndexSettings();

        $this->assertSame(Option::DEFAULT_INDEX_PER_PAGE, $settings->perPage);
        $this->assertSame(ProductField::Image->value, $settings->indexColumns[0]['field']);
        $this->assertSame(ProductField::Title->value, $settings->filterFields[0]['field']);
        $this->assertSame($this->visibleDefaultSortOptions(), $settings->indexSortFieldOptions);
        $this->assertFalse($settings->indexGroupOrderingEnabled);
        $this->assertFalse($settings->searchHiddenDescriptionsEnabled);
        $this->assertFalse($settings->indexImageViewerEnabled);
        $this->assertTrue($settings->titleNotesVisible);
        $this->assertSame([
            'inline_notes' => ['enabled' => true, 'height' => '80px'],
            'notes_column' => ['enabled' => true, 'height' => '5rem'],
            'tags' => ['enabled' => false, 'height' => '80px'],
        ], $settings->contentOverflow);
    }

    public function test_reset_visible_settings_restores_index_search_and_tag_library_ordering_defaults(): void
    {
        Option::setContentFocus(ContentFocus::Listening);
        Option::setTagLibraryIndexGroupOrderingEnabled(true);
        Option::setIndexSearchHiddenDescriptionsEnabled(true);
        Option::setIndexImageViewerEnabled(true);
        Option::setOptionalProductStatuses([
            'on_hold' => true,
            'dropped' => true,
        ]);
        Option::setProductFormTheme(Option::PRODUCT_FORM_THEME_CHERRY);
        Option::setAuthenticationPageTheme(Option::AUTHENTICATION_PAGE_THEME_BLACK);
        Option::setProductFormModalEnabled(true);
        Option::setProductFormModalCompletionAction(Option::PRODUCT_FORM_MODAL_COMPLETION_CLOSE);
        Option::setDlsiteAgeAppropriateLinksEnabled(true);
        Option::setTagColorSurfaces([
            'index' => false,
            'tag_library' => false,
            'autocomplete' => true,
            'edit_readonly' => true,
            'refetch' => true,
        ]);
        Option::setIndexContentOverflow([
            'inline_notes' => ['enabled' => true, 'height' => '4rem'],
        ]);

        Option::resetVisibleSettingsToDefault();

        $this->assertSame(ContentFocus::General, Option::contentFocus());
        $this->assertDatabaseMissing('options', ['key' => Option::CONTENT_FOCUS]);
        $this->assertFalse(Option::tagLibraryIndexGroupOrderingEnabled());
        $this->assertFalse(Option::indexSearchHiddenDescriptionsEnabled());
        $this->assertFalse(Option::indexImageViewerEnabled());
        $this->assertSame(Option::DEFAULT_OPTIONAL_PRODUCT_STATUSES, Option::optionalProductStatuses());
        $this->assertSame(Option::PRODUCT_FORM_THEME_BLACK, Option::productFormTheme());
        $this->assertSame(Option::AUTHENTICATION_PAGE_THEME_CHERRY, Option::authenticationPageTheme());
        $this->assertFalse(Option::productFormModalEnabled());
        $this->assertFalse(Option::dlsiteAgeAppropriateLinksEnabled());
        $this->assertSame(
            Option::PRODUCT_FORM_MODAL_COMPLETION_REDIRECT,
            Option::productFormModalCompletionAction(),
        );
        $this->assertSame([
            'index' => true,
            'tag_library' => true,
            'autocomplete' => false,
            'edit_readonly' => false,
            'refetch' => false,
        ], Option::tagColorSurfaces());
        $this->assertSame(ProductIndexContentOverflow::DEFAULTS, Option::indexContentOverflow());
    }

    public function test_index_sort_field_layout_is_normalized_when_saved_and_reset(): void
    {
        Option::setIndexSortFieldLayout([
            ['field' => ProductIndexSortField::Series->value, 'visible' => true],
            ['field' => ProductIndexSortField::Score->value, 'visible' => false],
            ['field' => ProductIndexSortField::Series->value, 'visible' => false],
            ['field' => 'not_real', 'visible' => true],
        ]);

        $layout = Option::indexSortFieldLayout();

        $this->assertSame(ProductIndexSortField::Series->value, $layout[0]['field']);
        $this->assertTrue($layout[0]['visible']);
        $this->assertSame(ProductIndexSortField::Score->value, $layout[1]['field']);
        $this->assertFalse($layout[1]['visible']);
        $this->assertSame(ProductIndexSortField::Code->value, $layout[2]['field']);
        $this->assertFalse(collect($layout)->firstWhere('field', ProductIndexSortField::UpdatedAt->value)['visible']);
        $this->assertFalse(collect($layout)->firstWhere('field', ProductIndexSortField::ProductFormat->value)['visible']);
        $this->assertFalse(collect($layout)->firstWhere('field', ProductIndexSortField::Author->value)['visible']);
        $this->assertFalse(collect($layout)->firstWhere('field', ProductIndexSortField::RandomOrder->value)['visible']);
        $this->assertSame(ProductIndexSortField::RandomOrder->value, $layout[array_key_last($layout)]['field']);

        $storedLayout = json_decode(
            DB::table('options')->where('key', Option::INDEX_SORT_FIELD_LAYOUT)->value('value'),
            true,
        );

        $this->assertSame([
            'field' => ProductIndexSortField::Series->value,
            'visible' => true,
        ], $storedLayout[0]);
        $this->assertArrayNotHasKey('label', $storedLayout[0]);

        Option::resetIndexSortFieldLayoutToDefault();

        $this->assertSame(ProductIndexSortField::Code->value, Option::indexSortFieldLayout()[0]['field']);
        $this->assertTrue(Option::indexSortFieldLayout()[0]['visible']);
        $this->assertFalse(collect(Option::indexSortFieldLayout())->firstWhere('field', ProductIndexSortField::UpdatedAt->value)['visible']);
        $this->assertFalse(collect(Option::indexSortFieldLayout())->firstWhere('field', ProductIndexSortField::RandomOrder->value)['visible']);
    }

    public function test_index_table_width_normalizes_invalid_custom_values(): void
    {
        $this->assertSame([
            'mode' => Option::INDEX_TABLE_WIDTH_DEFAULT,
            'custom' => '',
            'side_margin' => null,
        ], Option::indexTableWidth());

        Option::setIndexTableWidth([
            'mode' => Option::INDEX_TABLE_WIDTH_WIDE,
            'custom' => '',
        ]);

        $this->assertSame([
            'mode' => Option::INDEX_TABLE_WIDTH_WIDE,
            'custom' => '',
            'side_margin' => null,
        ], Option::indexTableWidth());

        Option::setIndexTableWidth([
            'mode' => Option::INDEX_TABLE_WIDTH_CUSTOM,
            'custom' => '75%',
        ]);

        $this->assertSame([
            'mode' => Option::INDEX_TABLE_WIDTH_CUSTOM,
            'custom' => '75%',
            'side_margin' => null,
        ], Option::indexTableWidth());

        $this->assertSame([
            'mode' => Option::INDEX_TABLE_WIDTH_DEFAULT,
            'custom' => '',
            'side_margin' => null,
        ], Option::normalizeIndexTableWidth([
            'mode' => Option::INDEX_TABLE_WIDTH_CUSTOM,
            'custom' => 'calc(100%)',
        ]));

        $this->assertSame([
            'mode' => Option::INDEX_TABLE_WIDTH_DEFAULT,
            'custom' => '',
            'side_margin' => null,
        ], Option::normalizeIndexTableWidth([
            'side_margin' => 'calc(10px)',
        ]));
    }

    public function test_individual_resets_remove_saved_option_rows(): void
    {
        $resetCases = [
            [[Option::INDEX_PER_PAGE], fn() => Option::resetIndexPerPageToDefault()],
            [[Option::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI, Option::DLSITE_METADATA_LANGUAGE], fn() => Option::resetDlsiteMetadataLanguageSettingsToDefault()],
            [[Option::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED], fn() => Option::resetIndexSearchHiddenDescriptionsEnabledToDefault()],
            [[Option::RATING_SCALE, Option::RATING_VISUAL_STYLE], fn() => Option::resetRatingSettingsToDefault()],
            [[Option::TAG_AUTOCOMPLETE_ORDER, Option::SERIES_AUTOCOMPLETE_ORDER], fn() => Option::resetAutocompleteToDefault()],
            [[Option::AUTO_SERIES_FROM_TITLE_NAME], fn() => Option::resetAutoSeriesFromTitleNameToDefault()],
            [[
                Option::AUTHENTICATION_PAGE_THEME,
                Option::PRODUCT_FORM_THEME,
            ], fn() => Option::resetThemeSettingsToDefault()],
            [[Option::TAG_LIBRARY_TAGS_EXPANDED_BY_DEFAULT], fn() => Option::resetTagLibraryTagsExpandedByDefaultToDefault()],
            [[Option::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED], fn() => Option::resetTagLibraryIndexGroupOrderingEnabledToDefault()],
            [[Option::TAG_COLOR_SURFACES], fn() => Option::resetTagColorSurfacesToDefault()],
            [[
                Option::INDEX_FIELD_LAYOUT,
                Option::EDIT_FIELD_LAYOUT,
                Option::FILTER_FIELD_LAYOUT,
                Option::QUICK_ADD_FIELD_LAYOUT,
                Option::BULK_IMPORT_FIELD_LAYOUT,
                Option::CUSTOM_QUICK_ADD_FIELD_LAYOUT,
            ], fn() => Option::resetFieldLayoutsToDefault()],
            [[Option::INDEX_SORT_FIELD_LAYOUT], fn() => Option::resetIndexSortFieldLayoutToDefault()],
            [[Option::INDEX_TABLE_WIDTH], fn() => Option::resetIndexTableWidthToDefault()],
            [[Option::INDEX_CONTENT_OVERFLOW], fn() => Option::resetIndexContentOverflowToDefault()],
        ];

        foreach ($resetCases as [$keys, $reset]) {
            foreach ($keys as $key) {
                Option::query()->updateOrCreate(['key' => $key], ['value' => 'custom']);
            }

            $reset();

            foreach ($keys as $key) {
                $this->assertDatabaseMissing('options', ['key' => $key]);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function visibleDefaultSortOptions(): array
    {
        return array_diff_key(ProductIndexSortField::options(), array_flip([
            ProductIndexSortField::UpdatedAt->value,
            ProductIndexSortField::DLSiteRating->value,
            ProductIndexSortField::DLSiteRatingCount->value,
            ProductIndexSortField::SiteId->value,
            ProductIndexSortField::ProductFormat->value,
            ProductIndexSortField::AnnouncementDate->value,
            ProductIndexSortField::Circle->value,
            ProductIndexSortField::Publisher->value,
            ProductIndexSortField::Brand->value,
            ProductIndexSortField::MakerNames->value,
            ProductIndexSortField::Scenario->value,
            ProductIndexSortField::Illustration->value,
            ProductIndexSortField::VoiceActor->value,
            ProductIndexSortField::Author->value,
            ProductIndexSortField::RandomOrder->value,
        ]));
    }
}
