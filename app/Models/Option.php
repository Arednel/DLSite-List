<?php

namespace App\Models;

use App\Enums\AutocompleteOrder;
use App\Enums\ContentFocus;
use App\Enums\DlsiteLanguage;
use App\Enums\ProductIndexSortField;
use App\Enums\RatingScale;
use App\Enums\RatingVisualStyle;
use App\Enums\UiLanguage;
use App\Support\OptionStylesheet;
use App\Support\ProductFieldLayout;
use App\Support\ProductIndexContentOverflow;
use App\Support\ProductIndexSettings;
use App\Support\UserStylesheetPromotion;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class Option extends Model
{
    public const UI_LANGUAGE = 'ui_language';

    public const DLSITE_METADATA_LANGUAGE_FOLLOWS_UI = 'dlsite_metadata_language_follows_ui';

    public const DLSITE_METADATA_LANGUAGE = 'dlsite_metadata_language';

    public const DLSITE_METADATA_FETCH_LANGUAGES = 'dlsite_metadata_fetch_languages';

    public const CONTENT_FOCUS = 'content_focus';

    public const EXPORT_PART_MIB = 'export_part_mib';

    public const INDEX_PER_PAGE = 'index_per_page';

    public const INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED = 'index_search_hidden_descriptions_enabled';

    public const RATING_SCALE = 'rating_scale';

    public const RATING_VISUAL_STYLE = 'rating_visual_style';

    public const INDEX_IMAGE_VIEWER_ENABLED = 'index_image_viewer_enabled';

    public const OPTIONAL_PRODUCT_STATUSES = 'optional_product_statuses';

    public const TAG_AUTOCOMPLETE_ORDER = 'tag_autocomplete_order';

    public const SERIES_AUTOCOMPLETE_ORDER = 'series_autocomplete_order';

    public const AUTO_SERIES_FROM_TITLE_NAME = 'auto_series_from_title_name';

    public const DLSITE_AGE_APPROPRIATE_LINKS_ENABLED = 'dlsite_age_appropriate_links_enabled';

    public const DLSITE_ANNOUNCE_LINKS_ENABLED = 'dlsite_announce_links_enabled';

    public const DLSITE_IMAGE_DOWNLOAD_CONCURRENCY = 'dlsite_image_download_concurrency';

    public const PRODUCT_FORM_THEME = 'product_form_theme';

    public const USER_AUTHENTICATION_ENABLED = 'user_authentication_enabled';

    public const AUTHENTICATION_PAGE_THEME = 'authentication_page_theme';

    public const ADMIN_PASSWORD_RESET_CONSUMED = 'admin_password_reset_consumed';

    public const PRODUCT_FORM_MODAL_ENABLED = 'product_form_modal_enabled';

    public const PRODUCT_FORM_MODAL_COMPLETION_ACTION = 'product_form_modal_completion_action';

    public const TAG_LIBRARY_TAGS_EXPANDED_BY_DEFAULT = 'tag_library_tags_expanded_by_default';

    public const TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED = 'tag_library_index_group_ordering_enabled';

    public const TAG_COLOR_SURFACES = 'tag_color_surfaces';

    public const TAG_COLOR_SURFACE_INDEX = 'index';

    public const TAG_COLOR_SURFACE_TAG_LIBRARY = 'tag_library';

    public const TAG_COLOR_SURFACE_AUTOCOMPLETE = 'autocomplete';

    public const TAG_COLOR_SURFACE_EDIT_READONLY = 'edit_readonly';

    public const TAG_COLOR_SURFACE_REFETCH = 'refetch';

    public const INDEX_FIELD_LAYOUT = 'index_field_layout';

    public const EDIT_FIELD_LAYOUT = 'edit_field_layout';

    public const FILTER_FIELD_LAYOUT = 'filter_field_layout';

    public const QUICK_ADD_FIELD_LAYOUT = 'quick_add_field_layout';

    public const BULK_IMPORT_FIELD_LAYOUT = 'bulk_import_field_layout';

    public const CUSTOM_QUICK_ADD_FIELD_LAYOUT = 'custom_quick_add_field_layout';

    public const INDEX_SORT_FIELD_LAYOUT = 'index_sort_field_layout';

    public const INDEX_TABLE_WIDTH = 'index_table_width';

    public const INDEX_CONTENT_OVERFLOW = 'index_content_overflow';

    public const INDEX_PER_PAGE_UNLIMITED = 'unlimited';

    public const INDEX_TABLE_WIDTH_DEFAULT = 'default';

    public const INDEX_TABLE_WIDTH_WIDE = 'wide';

    public const INDEX_TABLE_WIDTH_FULL = 'full';

    public const INDEX_TABLE_WIDTH_CUSTOM = 'custom';

    public const PRODUCT_FORM_THEME_CHERRY = 'cherry';

    public const PRODUCT_FORM_THEME_BLACK = 'black';

    public const AUTHENTICATION_PAGE_THEME_CHERRY = 'cherry';

    public const AUTHENTICATION_PAGE_THEME_BLACK = 'black';

    public const PRODUCT_FORM_MODAL_COMPLETION_REDIRECT = 'redirect';

    public const PRODUCT_FORM_MODAL_COMPLETION_REFRESH = 'refresh';

    public const PRODUCT_FORM_MODAL_COMPLETION_CLOSE = 'close';

    public const DEFAULT_INDEX_PER_PAGE = 100;

    public const DEFAULT_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY = 4;

    public const DEFAULT_OPTIONAL_PRODUCT_STATUSES = [
        'on_hold' => false,
        'dropped' => false,
    ];

    public const FIXED_INDEX_PER_PAGE_OPTIONS = [
        10,
        25,
        50,
        100,
        250,
        500,
        1000,
    ];

    public const FIXED_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY_OPTIONS = [
        1,
        2,
        4,
        8,
        16,
        32,
    ];

    public const INDEX_TABLE_WIDTH_OPTIONS = [
        self::INDEX_TABLE_WIDTH_DEFAULT => 'Default',
        self::INDEX_TABLE_WIDTH_WIDE => 'Wide',
        self::INDEX_TABLE_WIDTH_FULL => 'Full',
        self::INDEX_TABLE_WIDTH_CUSTOM => 'Custom',
    ];

    public const PRODUCT_FORM_THEME_OPTIONS = [
        self::PRODUCT_FORM_THEME_CHERRY => 'Cherry',
        self::PRODUCT_FORM_THEME_BLACK => 'Black',
    ];

    public const AUTHENTICATION_PAGE_THEME_OPTIONS = [
        self::AUTHENTICATION_PAGE_THEME_CHERRY => 'Cherry',
        self::AUTHENTICATION_PAGE_THEME_BLACK => 'Black',
    ];

    public const PRODUCT_FORM_MODAL_COMPLETION_OPTIONS = [
        self::PRODUCT_FORM_MODAL_COMPLETION_REDIRECT => 'Follow redirect',
        self::PRODUCT_FORM_MODAL_COMPLETION_REFRESH => 'Refresh current page',
        self::PRODUCT_FORM_MODAL_COMPLETION_CLOSE => 'Close modal only',
    ];

    public const DEFAULT_TAG_COLOR_SURFACES = [
        self::TAG_COLOR_SURFACE_INDEX => true,
        self::TAG_COLOR_SURFACE_TAG_LIBRARY => true,
        self::TAG_COLOR_SURFACE_AUTOCOMPLETE => false,
        self::TAG_COLOR_SURFACE_EDIT_READONLY => false,
        self::TAG_COLOR_SURFACE_REFETCH => false,
    ];

    private const FIELD_LAYOUT_OPTIONS = [
        self::INDEX_FIELD_LAYOUT => ProductFieldLayout::SURFACE_INDEX,
        self::EDIT_FIELD_LAYOUT => ProductFieldLayout::SURFACE_EDIT,
        self::FILTER_FIELD_LAYOUT => ProductFieldLayout::SURFACE_FILTER,
        self::QUICK_ADD_FIELD_LAYOUT => ProductFieldLayout::SURFACE_QUICK_ADD,
        self::BULK_IMPORT_FIELD_LAYOUT => ProductFieldLayout::SURFACE_BULK_IMPORT,
        self::CUSTOM_QUICK_ADD_FIELD_LAYOUT => ProductFieldLayout::SURFACE_CUSTOM_QUICK_ADD,
    ];

    private const DEFAULT_OPTION_KEYS = [
        self::UI_LANGUAGE,
        self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
        self::DLSITE_METADATA_LANGUAGE,
        self::DLSITE_METADATA_FETCH_LANGUAGES,
        self::CONTENT_FOCUS,
        self::EXPORT_PART_MIB,
        self::INDEX_PER_PAGE,
        self::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED,
        self::RATING_SCALE,
        self::RATING_VISUAL_STYLE,
        self::INDEX_IMAGE_VIEWER_ENABLED,
        self::OPTIONAL_PRODUCT_STATUSES,
        self::TAG_AUTOCOMPLETE_ORDER,
        self::SERIES_AUTOCOMPLETE_ORDER,
        self::AUTO_SERIES_FROM_TITLE_NAME,
        self::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED,
        self::DLSITE_ANNOUNCE_LINKS_ENABLED,
        self::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY,
        self::PRODUCT_FORM_THEME,
        self::USER_AUTHENTICATION_ENABLED,
        self::AUTHENTICATION_PAGE_THEME,
        self::ADMIN_PASSWORD_RESET_CONSUMED,
        self::PRODUCT_FORM_MODAL_ENABLED,
        self::PRODUCT_FORM_MODAL_COMPLETION_ACTION,
        self::TAG_LIBRARY_TAGS_EXPANDED_BY_DEFAULT,
        self::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED,
        self::TAG_COLOR_SURFACES,
        self::INDEX_TABLE_WIDTH,
        self::INDEX_CONTENT_OVERFLOW,
        self::INDEX_SORT_FIELD_LAYOUT,
    ];

    private const RESETTABLE_OPTIONS = [
        self::EXPORT_PART_MIB,
        self::UI_LANGUAGE,
        self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
        self::DLSITE_METADATA_LANGUAGE,
        self::DLSITE_METADATA_FETCH_LANGUAGES,
        self::CONTENT_FOCUS,
        self::INDEX_PER_PAGE,
        self::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED,
        self::RATING_SCALE,
        self::RATING_VISUAL_STYLE,
        self::INDEX_IMAGE_VIEWER_ENABLED,
        self::OPTIONAL_PRODUCT_STATUSES,
        self::TAG_AUTOCOMPLETE_ORDER,
        self::SERIES_AUTOCOMPLETE_ORDER,
        self::AUTO_SERIES_FROM_TITLE_NAME,
        self::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED,
        self::DLSITE_ANNOUNCE_LINKS_ENABLED,
        self::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY,
        self::PRODUCT_FORM_THEME,
        self::AUTHENTICATION_PAGE_THEME,
        self::PRODUCT_FORM_MODAL_ENABLED,
        self::PRODUCT_FORM_MODAL_COMPLETION_ACTION,
        self::TAG_LIBRARY_TAGS_EXPANDED_BY_DEFAULT,
        self::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED,
        self::TAG_COLOR_SURFACES,
        self::INDEX_FIELD_LAYOUT,
        self::EDIT_FIELD_LAYOUT,
        self::FILTER_FIELD_LAYOUT,
        self::QUICK_ADD_FIELD_LAYOUT,
        self::BULK_IMPORT_FIELD_LAYOUT,
        self::CUSTOM_QUICK_ADD_FIELD_LAYOUT,
        self::INDEX_SORT_FIELD_LAYOUT,
        self::INDEX_TABLE_WIDTH,
        self::INDEX_CONTENT_OVERFLOW,
    ];

    protected $fillable = [
        'key',
        'value',
    ];

    /** @var array<string, ?string> */
    private static array $lockedReadValues = [];

    /** @var array<string, ?string>|null */
    private static ?array $preloadedValues = null;

    protected static function booted(): void
    {
        static::saved(static function (): void {
            self::$preloadedValues = null;
        });

        static::deleted(static function (): void {
            self::$preloadedValues = null;
        });
    }

    /** Preload all option rows once for the duration of the callback (e.g. a single HTTP request). */
    public static function withPreloadedValues(Closure $callback): mixed
    {
        if (self::$preloadedValues !== null) {
            return $callback();
        }

        self::$preloadedValues = self::query()->toBase()->pluck('value', 'key')->all();

        try {
            return $callback();
        } finally {
            self::$preloadedValues = null;
        }
    }

    /** Reuse typed getters with the actual locking-read value, not a MySQL snapshot read. */
    public static function withLockedValue(string $key, Closure $callback): mixed
    {
        $value = self::query()->where('key', $key)->lockForUpdate()->value('value');
        $previous = self::$lockedReadValues;
        self::$lockedReadValues[$key] = $value;
        try {
            return $callback();
        } finally {
            self::$lockedReadValues = $previous;
        }
    }

    public static function defaults(): array
    {
        $defaults = [];
        foreach ([...self::DEFAULT_OPTION_KEYS, ...array_keys(self::FIELD_LAYOUT_OPTIONS)] as $key) {
            $defaults[$key] = self::defaultFor($key);
        }

        return $defaults;
    }

    public static function defaultFor(string $key): mixed
    {
        if (isset(self::FIELD_LAYOUT_OPTIONS[$key])) {
            return ProductFieldLayout::storageLayout([], self::FIELD_LAYOUT_OPTIONS[$key]);
        }

        return match ($key) {
            self::UI_LANGUAGE => UiLanguage::English->value,
            self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI => true,
            self::DLSITE_METADATA_LANGUAGE => DlsiteLanguage::English->value,
            self::DLSITE_METADATA_FETCH_LANGUAGES => [DlsiteLanguage::English->value],
            self::CONTENT_FOCUS => ContentFocus::General->value,
            self::EXPORT_PART_MIB => config('transfers.default_part_mib'),
            self::INDEX_PER_PAGE => self::DEFAULT_INDEX_PER_PAGE,
            self::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED => false,
            self::RATING_SCALE => RatingScale::Ten->value,
            self::RATING_VISUAL_STYLE => RatingVisualStyle::Simple->value,
            self::INDEX_IMAGE_VIEWER_ENABLED => false,
            self::USER_AUTHENTICATION_ENABLED => false,
            self::ADMIN_PASSWORD_RESET_CONSUMED => false,
            self::PRODUCT_FORM_MODAL_ENABLED => false,
            self::TAG_LIBRARY_TAGS_EXPANDED_BY_DEFAULT => false,
            self::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED => false,
            self::OPTIONAL_PRODUCT_STATUSES => self::DEFAULT_OPTIONAL_PRODUCT_STATUSES,
            self::TAG_AUTOCOMPLETE_ORDER => AutocompleteOrder::Usage->value,
            self::SERIES_AUTOCOMPLETE_ORDER => AutocompleteOrder::Usage->value,
            self::AUTO_SERIES_FROM_TITLE_NAME => true,
            self::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED => false,
            self::DLSITE_ANNOUNCE_LINKS_ENABLED => true,
            self::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY => self::DEFAULT_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY,
            self::PRODUCT_FORM_THEME => self::PRODUCT_FORM_THEME_BLACK,
            self::AUTHENTICATION_PAGE_THEME => self::AUTHENTICATION_PAGE_THEME_CHERRY,
            self::PRODUCT_FORM_MODAL_COMPLETION_ACTION => self::PRODUCT_FORM_MODAL_COMPLETION_REDIRECT,
            self::TAG_COLOR_SURFACES => self::DEFAULT_TAG_COLOR_SURFACES,
            self::INDEX_TABLE_WIDTH => [
                'mode' => self::INDEX_TABLE_WIDTH_DEFAULT,
                'custom' => '',
                'side_margin' => null,
            ],
            self::INDEX_CONTENT_OVERFLOW => ProductIndexContentOverflow::DEFAULTS,
            self::INDEX_SORT_FIELD_LAYOUT => ProductIndexSortField::storageLayout([]),
            default => throw new InvalidArgumentException('Unknown option: ' . $key),
        };
    }

    public static function uiLanguage(): UiLanguage
    {
        return UiLanguage::tryFrom((string) self::valueFor(self::UI_LANGUAGE))
            ?? UiLanguage::from((string) self::defaultFor(self::UI_LANGUAGE));
    }

    public static function dlsiteMetadataLanguageFollowsUi(): bool
    {
        return self::booleanValueFor(
            self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
            self::defaultFor(self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI),
        );
    }

    public static function dlsiteMetadataLanguage(): DlsiteLanguage
    {
        return self::normalizeDlsiteLanguage(self::valueFor(self::DLSITE_METADATA_LANGUAGE));
    }

    /**
     * Explicit optional languages selected for fetching. Japanese is implicit.
     *
     * @return list<DlsiteLanguage>
     */
    public static function dlsiteMetadataFetchLanguages(): array
    {
        return self::normalizeDlsiteFetchLanguages(
            self::jsonFromValue(self::valueFor(self::DLSITE_METADATA_FETCH_LANGUAGES)),
        );
    }

    public static function effectiveDlsiteMetadataLanguage(): DlsiteLanguage
    {
        $values = self::valuesFor([
            self::UI_LANGUAGE,
            self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
            self::DLSITE_METADATA_LANGUAGE,
        ]);

        return self::effectiveDlsiteMetadataLanguageFromValues(
            $values->get(self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI),
            $values->get(self::DLSITE_METADATA_LANGUAGE),
            $values->get(self::UI_LANGUAGE),
        );
    }

    /**
     * Japanese is always fetched; the displayed language is also always fetched.
     *
     * @return list<DlsiteLanguage>
     */
    public static function effectiveDlsiteMetadataFetchLanguages(): array
    {
        $values = self::valuesFor([
            self::UI_LANGUAGE,
            self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
            self::DLSITE_METADATA_LANGUAGE,
            self::DLSITE_METADATA_FETCH_LANGUAGES,
        ]);

        return self::effectiveDlsiteMetadataFetchLanguagesFromValues(
            $values->get(self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI),
            $values->get(self::DLSITE_METADATA_LANGUAGE),
            $values->get(self::DLSITE_METADATA_FETCH_LANGUAGES),
            $values->get(self::UI_LANGUAGE),
        );
    }

    public static function contentFocus(): ContentFocus
    {
        return ContentFocus::tryFrom((string) self::valueFor(self::CONTENT_FOCUS))
            ?? ContentFocus::from((string) self::defaultFor(self::CONTENT_FOCUS));
    }

    public static function exportPartMib(): int|string
    {
        $value = self::valueFor(self::EXPORT_PART_MIB);

        return $value === 'unlimited' ? 'unlimited' : min(self::maxExportPartMib(), max(1, (int) ($value ?? self::defaultFor(self::EXPORT_PART_MIB))));
    }

    public static function maxExportPartMib(): int
    {
        return intdiv(PHP_INT_MAX, 1048576);
    }

    public static function setExportPartMib(int|string $value): void
    {
        self::setValue(self::EXPORT_PART_MIB, (string) $value);
    }

    public static function setUiLanguage(UiLanguage|string $language): void
    {
        $normalized = $language instanceof UiLanguage
            ? $language
            : (UiLanguage::tryFrom($language) ?? UiLanguage::from((string) self::defaultFor(self::UI_LANGUAGE)));

        self::setValue(self::UI_LANGUAGE, $normalized->value);
    }

    public static function resetUiLanguageToDefault(): void
    {
        self::forget(self::UI_LANGUAGE);
    }

    public static function setDlsiteMetadataLanguageFollowsUi(bool $enabled): void
    {
        self::setBooleanValue(self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI, $enabled);
    }

    public static function setDlsiteMetadataLanguage(DlsiteLanguage|string $language): void
    {
        self::setValue(
            self::DLSITE_METADATA_LANGUAGE,
            self::normalizeDlsiteLanguage($language)->value,
        );
    }

    /**
     * @param list<DlsiteLanguage|string> $languages
     */
    public static function setDlsiteMetadataFetchLanguages(array $languages): void
    {
        $values = [];

        foreach ($languages as $language) {
            $language = $language instanceof DlsiteLanguage
                ? $language
                : DlsiteLanguage::from($language);

            if ($language !== DlsiteLanguage::Japanese) {
                $values[$language->value] = $language->value;
            }
        }

        self::setValue(
            self::DLSITE_METADATA_FETCH_LANGUAGES,
            json_encode(array_values($values), JSON_THROW_ON_ERROR),
        );
    }

    public static function resetDlsiteMetadataLanguageSettingsToDefault(): void
    {
        self::forget(
            self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
            self::DLSITE_METADATA_LANGUAGE,
            self::DLSITE_METADATA_FETCH_LANGUAGES,
        );
    }

    public static function setContentFocus(ContentFocus|string $focus): void
    {
        $normalized = $focus instanceof ContentFocus
            ? $focus
            : (ContentFocus::tryFrom($focus) ?? ContentFocus::from((string) self::defaultFor(self::CONTENT_FOCUS)));

        self::setValue(self::CONTENT_FOCUS, $normalized->value);
    }

    public static function resetContentFocusToDefault(): void
    {
        self::forget(self::CONTENT_FOCUS);
    }

    public static function indexPerPage(): int|string
    {
        return self::normalizeIndexPerPage(self::valueFor(self::INDEX_PER_PAGE));
    }

    public static function setIndexPerPage(int|string $value): void
    {
        self::setValue(self::INDEX_PER_PAGE, (string) self::normalizeIndexPerPage($value));
    }

    public static function resetIndexPerPageToDefault(): void
    {
        self::forget(self::INDEX_PER_PAGE);
    }

    public static function dlsiteImageDownloadConcurrency(): int
    {
        $value = filter_var(
            self::valueFor(self::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        return $value !== false
            ? $value
            : self::defaultFor(self::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY);
    }

    public static function setDlsiteImageDownloadConcurrency(int $value): void
    {
        self::setValue(self::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY, (string) $value);
    }

    public static function resetDlsiteImageDownloadConcurrencyToDefault(): void
    {
        self::forget(self::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY);
    }

    public static function ratingScale(): RatingScale
    {
        return RatingScale::tryFrom((string) self::valueFor(self::RATING_SCALE))
            ?? RatingScale::from((string) self::defaultFor(self::RATING_SCALE));
    }

    public static function setRatingScale(RatingScale|string $scale): void
    {
        $normalized = $scale instanceof RatingScale
            ? $scale
            : (RatingScale::tryFrom($scale) ?? RatingScale::from((string) self::defaultFor(self::RATING_SCALE)));

        self::setValue(self::RATING_SCALE, $normalized->value);
    }

    public static function ratingVisualStyle(): RatingVisualStyle
    {
        return RatingVisualStyle::tryFrom((string) self::valueFor(self::RATING_VISUAL_STYLE))
            ?? RatingVisualStyle::from((string) self::defaultFor(self::RATING_VISUAL_STYLE));
    }

    public static function setRatingVisualStyle(RatingVisualStyle|string $style): void
    {
        $normalized = $style instanceof RatingVisualStyle
            ? $style
            : (RatingVisualStyle::tryFrom($style) ?? RatingVisualStyle::from((string) self::defaultFor(self::RATING_VISUAL_STYLE)));

        self::setValue(self::RATING_VISUAL_STYLE, $normalized->value);
    }

    public static function resetRatingSettingsToDefault(): void
    {
        self::forget(self::RATING_SCALE, self::RATING_VISUAL_STYLE);
    }

    public static function indexSearchHiddenDescriptionsEnabled(): bool
    {
        return self::booleanValueFor(self::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED, self::defaultFor(self::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED));
    }

    public static function setIndexSearchHiddenDescriptionsEnabled(bool $enabled): void
    {
        self::setBooleanValue(self::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED, $enabled);
    }

    public static function resetIndexSearchHiddenDescriptionsEnabledToDefault(): void
    {
        self::forget(self::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED);
    }

    public static function indexImageViewerEnabled(): bool
    {
        return self::booleanValueFor(self::INDEX_IMAGE_VIEWER_ENABLED, self::defaultFor(self::INDEX_IMAGE_VIEWER_ENABLED));
    }

    public static function setIndexImageViewerEnabled(bool $enabled): void
    {
        self::setBooleanValue(self::INDEX_IMAGE_VIEWER_ENABLED, $enabled);
    }

    public static function resetIndexImageViewerEnabledToDefault(): void
    {
        self::forget(self::INDEX_IMAGE_VIEWER_ENABLED);
    }

    /**
     * @return array{on_hold: bool, dropped: bool}
     */
    public static function optionalProductStatuses(): array
    {
        return self::jsonFromValue(self::valueFor(self::OPTIONAL_PRODUCT_STATUSES))
            ?? self::defaultFor(self::OPTIONAL_PRODUCT_STATUSES);
    }

    public static function setOptionalProductStatuses(array $statuses): void
    {
        self::setValue(
            self::OPTIONAL_PRODUCT_STATUSES,
            json_encode($statuses, JSON_THROW_ON_ERROR),
        );
    }

    public static function resetOptionalProductStatusesToDefault(): void
    {
        self::forget(self::OPTIONAL_PRODUCT_STATUSES);
    }

    public static function tagAutocompleteOrder(): AutocompleteOrder
    {
        return self::autocompleteOrder(self::TAG_AUTOCOMPLETE_ORDER);
    }

    public static function setTagAutocompleteOrder(AutocompleteOrder|string $order): void
    {
        self::setAutocompleteOrder(self::TAG_AUTOCOMPLETE_ORDER, $order);
    }

    public static function seriesAutocompleteOrder(): AutocompleteOrder
    {
        return self::autocompleteOrder(self::SERIES_AUTOCOMPLETE_ORDER);
    }

    public static function setSeriesAutocompleteOrder(AutocompleteOrder|string $order): void
    {
        self::setAutocompleteOrder(self::SERIES_AUTOCOMPLETE_ORDER, $order);
    }

    public static function resetAutocompleteToDefault(): void
    {
        self::forget(self::TAG_AUTOCOMPLETE_ORDER, self::SERIES_AUTOCOMPLETE_ORDER);
    }

    public static function autoSeriesFromTitleName(): bool
    {
        return self::booleanValueFor(self::AUTO_SERIES_FROM_TITLE_NAME, self::defaultFor(self::AUTO_SERIES_FROM_TITLE_NAME));
    }

    public static function setAutoSeriesFromTitleName(bool $enabled): void
    {
        self::setBooleanValue(self::AUTO_SERIES_FROM_TITLE_NAME, $enabled);
    }

    public static function resetAutoSeriesFromTitleNameToDefault(): void
    {
        self::forget(self::AUTO_SERIES_FROM_TITLE_NAME);
    }

    public static function dlsiteAgeAppropriateLinksEnabled(): bool
    {
        return self::booleanValueFor(self::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED, self::defaultFor(self::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED));
    }

    public static function setDlsiteAgeAppropriateLinksEnabled(bool $enabled): void
    {
        self::setBooleanValue(self::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED, $enabled);
    }

    public static function resetDlsiteAgeAppropriateLinksEnabledToDefault(): void
    {
        self::forget(self::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED);
    }

    public static function dlsiteAnnounceLinksEnabled(): bool
    {
        return self::booleanValueFor(self::DLSITE_ANNOUNCE_LINKS_ENABLED, self::defaultFor(self::DLSITE_ANNOUNCE_LINKS_ENABLED));
    }

    public static function setDlsiteAnnounceLinksEnabled(bool $enabled): void
    {
        self::setBooleanValue(self::DLSITE_ANNOUNCE_LINKS_ENABLED, $enabled);
    }

    public static function resetDlsiteAnnounceLinksEnabledToDefault(): void
    {
        self::forget(self::DLSITE_ANNOUNCE_LINKS_ENABLED);
    }

    public static function productFormTheme(): string
    {
        return self::normalizeProductFormTheme(self::valueFor(self::PRODUCT_FORM_THEME));
    }

    public static function setProductFormTheme(string $theme): void
    {
        self::setValue(self::PRODUCT_FORM_THEME, self::normalizeProductFormTheme($theme));
    }

    public static function userAuthenticationEnabled(): bool
    {
        return self::booleanValueFor(self::USER_AUTHENTICATION_ENABLED, self::defaultFor(self::USER_AUTHENTICATION_ENABLED));
    }

    public static function setUserAuthenticationEnabled(bool $enabled): void
    {
        self::setBooleanValue(self::USER_AUTHENTICATION_ENABLED, $enabled);
    }

    public static function authenticationPageTheme(): string
    {
        return self::normalizeAuthenticationPageTheme(
            self::valueFor(self::AUTHENTICATION_PAGE_THEME),
        );
    }

    public static function setAuthenticationPageTheme(string $theme): void
    {
        self::setValue(
            self::AUTHENTICATION_PAGE_THEME,
            self::normalizeAuthenticationPageTheme($theme),
        );
    }

    public static function resetThemeSettingsToDefault(): void
    {
        self::forget(
            self::AUTHENTICATION_PAGE_THEME,
            self::PRODUCT_FORM_THEME,
        );
    }

    /**
     * @return array<string, string>
     */
    public static function authenticationPageThemeOptions(): array
    {
        return self::AUTHENTICATION_PAGE_THEME_OPTIONS;
    }

    public static function adminPasswordResetConsumed(): bool
    {
        return self::booleanValueFor(self::ADMIN_PASSWORD_RESET_CONSUMED, self::defaultFor(self::ADMIN_PASSWORD_RESET_CONSUMED));
    }

    public static function setAdminPasswordResetConsumed(bool $consumed): void
    {
        if (! $consumed) {
            self::forget(self::ADMIN_PASSWORD_RESET_CONSUMED);

            return;
        }

        self::setBooleanValue(self::ADMIN_PASSWORD_RESET_CONSUMED, true);
    }

    /**
     * @return array<string, string>
     */
    public static function productFormThemeOptions(): array
    {
        return self::PRODUCT_FORM_THEME_OPTIONS;
    }

    public static function productFormModalEnabled(): bool
    {
        return self::booleanValueFor(self::PRODUCT_FORM_MODAL_ENABLED, self::defaultFor(self::PRODUCT_FORM_MODAL_ENABLED));
    }

    public static function setProductFormModalEnabled(bool $enabled): void
    {
        self::setBooleanValue(self::PRODUCT_FORM_MODAL_ENABLED, $enabled);
    }

    public static function productFormModalCompletionAction(): string
    {
        return self::normalizeProductFormModalCompletionAction(
            self::valueFor(self::PRODUCT_FORM_MODAL_COMPLETION_ACTION),
        );
    }

    public static function setProductFormModalCompletionAction(string $action): void
    {
        self::setValue(
            self::PRODUCT_FORM_MODAL_COMPLETION_ACTION,
            self::normalizeProductFormModalCompletionAction($action),
        );
    }

    /**
     * @return array<string, string>
     */
    public static function productFormModalCompletionOptions(): array
    {
        return array_map(
            fn(string $label): string => (string) __($label),
            self::PRODUCT_FORM_MODAL_COMPLETION_OPTIONS,
        );
    }

    public static function resetProductFormModalSettingsToDefault(): void
    {
        self::forget(self::PRODUCT_FORM_MODAL_ENABLED, self::PRODUCT_FORM_MODAL_COMPLETION_ACTION);
    }

    public static function tagLibraryTagsExpandedByDefault(): bool
    {
        return self::booleanValueFor(self::TAG_LIBRARY_TAGS_EXPANDED_BY_DEFAULT, self::defaultFor(self::TAG_LIBRARY_TAGS_EXPANDED_BY_DEFAULT));
    }

    public static function setTagLibraryTagsExpandedByDefault(bool $expanded): void
    {
        self::setBooleanValue(self::TAG_LIBRARY_TAGS_EXPANDED_BY_DEFAULT, $expanded);
    }

    public static function resetTagLibraryTagsExpandedByDefaultToDefault(): void
    {
        self::forget(self::TAG_LIBRARY_TAGS_EXPANDED_BY_DEFAULT);
    }

    public static function tagLibraryIndexGroupOrderingEnabled(): bool
    {
        return self::booleanValueFor(self::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED, self::defaultFor(self::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED));
    }

    public static function setTagLibraryIndexGroupOrderingEnabled(bool $enabled): void
    {
        self::setBooleanValue(self::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED, $enabled);
    }

    public static function resetTagLibraryIndexGroupOrderingEnabledToDefault(): void
    {
        self::forget(self::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED);
    }

    /**
     * @return array{index: bool, tag_library: bool, autocomplete: bool, edit_readonly: bool, refetch: bool}
     */
    public static function tagColorSurfaces(): array
    {
        return self::normalizeTagColorSurfaces(self::jsonFromValue(self::valueFor(self::TAG_COLOR_SURFACES)));
    }

    public static function setTagColorSurfaces(array $surfaces): void
    {
        self::setValue(
            self::TAG_COLOR_SURFACES,
            json_encode(self::normalizeTagColorSurfaces($surfaces), JSON_THROW_ON_ERROR),
        );
    }

    public static function resetTagColorSurfacesToDefault(): void
    {
        self::forget(self::TAG_COLOR_SURFACES);
    }

    public static function tagColorSurfaceEnabled(string $surface): bool
    {
        return self::tagColorSurfaces()[$surface] ?? false;
    }

    /**
     * @return list<array{field: string, label: string, visible: bool, visibility_locked?: bool, notes_visible?: bool, custom_visible?: bool, fetched_visible?: bool, width_mode?: string, width?: string}>
     */
    public static function indexFieldLayout(): array
    {
        return self::fieldLayout(self::INDEX_FIELD_LAYOUT, ProductFieldLayout::SURFACE_INDEX);
    }

    /**
     * @return list<array{field: string, label: string, visible: bool, editable: bool}>
     */
    public static function editFieldLayout(): array
    {
        return self::fieldLayout(
            self::EDIT_FIELD_LAYOUT,
            ProductFieldLayout::SURFACE_EDIT,
        );
    }

    /**
     * @return list<array{field: string, label: string, visible: bool}>
     */
    public static function filterFieldLayout(): array
    {
        return self::fieldLayout(self::FILTER_FIELD_LAYOUT, ProductFieldLayout::SURFACE_FILTER);
    }

    /**
     * @return list<array{field: string, label: string, visible: bool}>
     */
    public static function quickAddFieldLayout(): array
    {
        return self::fieldLayout(self::QUICK_ADD_FIELD_LAYOUT, ProductFieldLayout::SURFACE_QUICK_ADD);
    }

    /**
     * @return list<array{field: string, label: string, visible: bool}>
     */
    public static function bulkImportFieldLayout(): array
    {
        return self::fieldLayout(self::BULK_IMPORT_FIELD_LAYOUT, ProductFieldLayout::SURFACE_BULK_IMPORT);
    }

    /**
     * @return list<array{field: string, label: string, visible: bool}>
     */
    public static function customQuickAddFieldLayout(): array
    {
        return self::fieldLayout(
            self::CUSTOM_QUICK_ADD_FIELD_LAYOUT,
            ProductFieldLayout::SURFACE_CUSTOM_QUICK_ADD,
        );
    }

    public static function setIndexFieldLayout(array $layout): void
    {
        self::setFieldLayout(self::INDEX_FIELD_LAYOUT, ProductFieldLayout::SURFACE_INDEX, $layout);
    }

    public static function setEditFieldLayout(array $layout): void
    {
        self::setFieldLayout(
            self::EDIT_FIELD_LAYOUT,
            ProductFieldLayout::SURFACE_EDIT,
            $layout,
        );
    }

    public static function setFilterFieldLayout(array $layout): void
    {
        self::setFieldLayout(self::FILTER_FIELD_LAYOUT, ProductFieldLayout::SURFACE_FILTER, $layout);
    }

    public static function setQuickAddFieldLayout(array $layout): void
    {
        self::setFieldLayout(self::QUICK_ADD_FIELD_LAYOUT, ProductFieldLayout::SURFACE_QUICK_ADD, $layout);
    }

    public static function setBulkImportFieldLayout(array $layout): void
    {
        self::setFieldLayout(self::BULK_IMPORT_FIELD_LAYOUT, ProductFieldLayout::SURFACE_BULK_IMPORT, $layout);
    }

    public static function setCustomQuickAddFieldLayout(array $layout): void
    {
        self::setFieldLayout(
            self::CUSTOM_QUICK_ADD_FIELD_LAYOUT,
            ProductFieldLayout::SURFACE_CUSTOM_QUICK_ADD,
            $layout,
        );
    }

    public static function resetFieldLayoutsToDefault(): void
    {
        self::forget(...array_keys(self::FIELD_LAYOUT_OPTIONS));
    }

    /**
     * @return list<array{field: string, label: string, visible: bool}>
     */
    public static function indexSortFieldLayout(): array
    {
        return self::indexSortFieldLayoutFromValue(self::valueFor(self::INDEX_SORT_FIELD_LAYOUT));
    }

    public static function setIndexSortFieldLayout(array $layout): void
    {
        self::setValue(
            self::INDEX_SORT_FIELD_LAYOUT,
            json_encode(ProductIndexSortField::storageLayout($layout), JSON_THROW_ON_ERROR),
        );
    }

    public static function resetIndexSortFieldLayoutToDefault(): void
    {
        self::forget(self::INDEX_SORT_FIELD_LAYOUT);
    }

    /**
     * @return array{mode: string, custom: string, side_margin: ?string}
     */
    public static function indexTableWidth(): array
    {
        return self::normalizeIndexTableWidth(
            self::jsonFromValue(self::valueFor(self::INDEX_TABLE_WIDTH))
        );
    }

    public static function setIndexTableWidth(array $width): void
    {
        self::setValue(
            self::INDEX_TABLE_WIDTH,
            json_encode(self::normalizeIndexTableWidth($width), JSON_THROW_ON_ERROR),
        );
    }

    public static function resetIndexTableWidthToDefault(): void
    {
        self::forget(self::INDEX_TABLE_WIDTH);
    }

    /**
     * @return array{
     *     inline_notes: array{enabled: bool, height: string},
     *     notes_column: array{enabled: bool, height: string},
     *     tags: array{enabled: bool, height: string}
     * }
     */
    public static function indexContentOverflow(): array
    {
        return ProductIndexContentOverflow::normalize(
            self::jsonFromValue(self::valueFor(self::INDEX_CONTENT_OVERFLOW)),
        );
    }

    public static function setIndexContentOverflow(array $settings): void
    {
        self::setValue(
            self::INDEX_CONTENT_OVERFLOW,
            json_encode(ProductIndexContentOverflow::normalize($settings), JSON_THROW_ON_ERROR),
        );
    }

    public static function resetIndexContentOverflowToDefault(): void
    {
        self::forget(self::INDEX_CONTENT_OVERFLOW);
    }

    public static function resetVisibleSettingsToDefault(): void
    {
        self::forget(...self::RESETTABLE_OPTIONS);
        app(UserStylesheetPromotion::class)->reset();
    }

    public static function productIndexSettings(): ProductIndexSettings
    {
        $values = self::valuesFor([
            self::INDEX_PER_PAGE,
            self::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED,
            self::RATING_SCALE,
            self::RATING_VISUAL_STYLE,
            self::INDEX_IMAGE_VIEWER_ENABLED,
            self::OPTIONAL_PRODUCT_STATUSES,
            self::INDEX_FIELD_LAYOUT,
            self::FILTER_FIELD_LAYOUT,
            self::INDEX_SORT_FIELD_LAYOUT,
            self::INDEX_CONTENT_OVERFLOW,
            self::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED,
            self::TAG_COLOR_SURFACES,
            self::PRODUCT_FORM_MODAL_ENABLED,
            self::PRODUCT_FORM_MODAL_COMPLETION_ACTION,
            self::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED,
            self::DLSITE_ANNOUNCE_LINKS_ENABLED,
            self::UI_LANGUAGE,
            self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
            self::DLSITE_METADATA_LANGUAGE,
        ]);

        $metadataLanguage = self::effectiveDlsiteMetadataLanguageFromValues(
            $values->get(self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI),
            $values->get(self::DLSITE_METADATA_LANGUAGE),
            $values->get(self::UI_LANGUAGE),
        );
        $indexFieldLayout = self::fieldLayoutFromValue(
            $values->get(self::INDEX_FIELD_LAYOUT),
            ProductFieldLayout::SURFACE_INDEX,
        );
        $indexColumns = ProductFieldLayout::indexColumns($indexFieldLayout, $metadataLanguage);
        $filterFieldLayout = self::fieldLayoutFromValue(
            $values->get(self::FILTER_FIELD_LAYOUT),
            ProductFieldLayout::SURFACE_FILTER,
        );
        $indexSortFieldLayout = self::indexSortFieldLayoutFromValue(
            $values->get(self::INDEX_SORT_FIELD_LAYOUT),
        );

        return new ProductIndexSettings(
            perPage: self::normalizeIndexPerPage($values->get(self::INDEX_PER_PAGE, self::defaultFor(self::INDEX_PER_PAGE))),
            indexFieldLayout: $indexFieldLayout,
            indexColumns: $indexColumns,
            visibleIndexFields: array_column($indexColumns, 'field'),
            titleNotesVisible: ProductFieldLayout::indexTitleNotesVisible($indexFieldLayout),
            filterFieldLayout: $filterFieldLayout,
            filterFields: ProductFieldLayout::filterFields($filterFieldLayout, $metadataLanguage),
            indexSortFieldLayout: $indexSortFieldLayout,
            indexSortFieldOptions: ProductIndexSortField::optionsFromLayout($indexSortFieldLayout),
            contentOverflow: ProductIndexContentOverflow::normalize(
                self::jsonFromValue($values->get(self::INDEX_CONTENT_OVERFLOW)),
            ),
            ratingScale: RatingScale::tryFrom((string) $values->get(self::RATING_SCALE))
                ?? RatingScale::from((string) self::defaultFor(self::RATING_SCALE)),
            ratingVisualStyle: RatingVisualStyle::tryFrom((string) $values->get(self::RATING_VISUAL_STYLE))
                ?? RatingVisualStyle::from((string) self::defaultFor(self::RATING_VISUAL_STYLE)),
            searchHiddenDescriptionsEnabled: self::normalizeBoolean(
                $values->get(self::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED),
                self::defaultFor(self::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED),
            ),
            indexImageViewerEnabled: self::normalizeBoolean(
                $values->get(self::INDEX_IMAGE_VIEWER_ENABLED),
                self::defaultFor(self::INDEX_IMAGE_VIEWER_ENABLED),
            ),
            optionalProductStatuses: self::jsonFromValue($values->get(self::OPTIONAL_PRODUCT_STATUSES))
                ?? self::defaultFor(self::OPTIONAL_PRODUCT_STATUSES),
            indexGroupOrderingEnabled: self::normalizeBoolean(
                $values->get(self::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED),
                self::defaultFor(self::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED),
            ),
            tagColorSurfaces: self::normalizeTagColorSurfaces(
                self::jsonFromValue($values->get(self::TAG_COLOR_SURFACES)),
            ),
            productFormModalEnabled: self::normalizeBoolean(
                $values->get(self::PRODUCT_FORM_MODAL_ENABLED),
                self::defaultFor(self::PRODUCT_FORM_MODAL_ENABLED),
            ),
            productFormModalCompletionAction: self::normalizeProductFormModalCompletionAction(
                $values->get(self::PRODUCT_FORM_MODAL_COMPLETION_ACTION),
            ),
            dlsiteAgeAppropriateLinksEnabled: self::normalizeBoolean(
                $values->get(self::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED),
                self::defaultFor(self::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED),
            ),
            dlsiteAnnounceLinksEnabled: self::normalizeBoolean(
                $values->get(self::DLSITE_ANNOUNCE_LINKS_ENABLED),
                self::defaultFor(self::DLSITE_ANNOUNCE_LINKS_ENABLED),
            ),
            metadataLanguage: $metadataLanguage->value,
        );
    }

    public static function normalizeIndexPerPage(mixed $value): int|string
    {
        if ($value === self::INDEX_PER_PAGE_UNLIMITED) {
            return self::INDEX_PER_PAGE_UNLIMITED;
        }

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        return self::defaultFor(self::INDEX_PER_PAGE);
    }

    /**
     * @return array<int, string>
     */
    public static function fixedIndexPerPageOptions(): array
    {
        return collect(self::FIXED_INDEX_PER_PAGE_OPTIONS)
            ->mapWithKeys(fn(int $value): array => [$value => (string) $value])
            ->all();
    }

    private static function autocompleteOrder(string $key): AutocompleteOrder
    {
        return self::normalizeAutocompleteOrder(
            self::valueFor($key)
        );
    }

    private static function setAutocompleteOrder(string $key, AutocompleteOrder|string $order): void
    {
        self::setValue($key, self::normalizeAutocompleteOrder($order)->value);
    }

    private static function booleanValueFor(string $key, bool $default): bool
    {
        return self::normalizeBoolean(self::valueFor($key), $default);
    }

    private static function setBooleanValue(string $key, bool $enabled): void
    {
        self::setValue($key, $enabled ? '1' : '0');
    }

    private static function effectiveDlsiteMetadataLanguageFromValues(
        mixed $followsUi,
        mixed $language,
        mixed $uiLanguage,
    ): DlsiteLanguage {
        if (self::normalizeBoolean(
            $followsUi,
            self::defaultFor(self::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI),
        )) {
            $ui = UiLanguage::tryFrom((string) $uiLanguage) ?? UiLanguage::English;

            return $ui->dlsiteLanguage() ?? DlsiteLanguage::English;
        }

        return self::normalizeDlsiteLanguage($language);
    }

    /**
     * @return list<DlsiteLanguage>
     */
    private static function effectiveDlsiteMetadataFetchLanguagesFromValues(
        mixed $followsUi,
        mixed $language,
        mixed $fetchLanguages,
        mixed $uiLanguage,
    ): array {
        $displayLanguage = self::effectiveDlsiteMetadataLanguageFromValues(
            $followsUi,
            $language,
            $uiLanguage,
        );

        $languages = [
            DlsiteLanguage::Japanese->value => DlsiteLanguage::Japanese,
        ];

        foreach (
            self::normalizeDlsiteFetchLanguages(
                self::jsonFromValue(is_string($fetchLanguages) ? $fetchLanguages : null),
            ) as $language
        ) {
            $languages[$language->value] = $language;
        }

        $languages[$displayLanguage->value] = $displayLanguage;

        return array_values($languages);
    }

    private static function normalizeDlsiteLanguage(mixed $language): DlsiteLanguage
    {
        if ($language instanceof DlsiteLanguage) {
            return $language;
        }

        return (is_string($language) ? DlsiteLanguage::tryFrom($language) : null)
            ?? DlsiteLanguage::English;
    }

    /**
     * Japanese is implicit and therefore omitted from the persisted optional-language list.
     *
     * @param mixed $languages
     * @return list<DlsiteLanguage>
     */
    private static function normalizeDlsiteFetchLanguages(mixed $languages): array
    {
        $values = is_array($languages)
            ? $languages
            : self::defaultFor(self::DLSITE_METADATA_FETCH_LANGUAGES);

        $languages = [];

        foreach ($values as $value) {
            $language = is_string($value) ? DlsiteLanguage::tryFrom($value) : null;

            if ($language !== null && $language !== DlsiteLanguage::Japanese) {
                $languages[$language->value] = $language;
            }
        }

        return array_values($languages);
    }

    private static function normalizeBoolean(mixed $value, bool $default): bool
    {
        return $value === null
            ? $default
            : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * @return array{index: bool, tag_library: bool, autocomplete: bool, edit_readonly: bool, refetch: bool}
     */
    private static function normalizeTagColorSurfaces(mixed $surfaces): array
    {
        $defaults = self::defaultFor(self::TAG_COLOR_SURFACES);
        if (! is_array($surfaces)) {
            return $defaults;
        }

        return collect($defaults)
            ->mapWithKeys(fn(bool $default, string $surface): array => [
                $surface => self::normalizeBoolean($surfaces[$surface] ?? null, $default),
            ])
            ->all();
    }

    private static function normalizeAutocompleteOrder(AutocompleteOrder|string|null $order): AutocompleteOrder
    {
        if ($order instanceof AutocompleteOrder) {
            return $order;
        }

        return AutocompleteOrder::tryFrom((string) $order)
            ?? AutocompleteOrder::from((string) self::defaultFor(self::TAG_AUTOCOMPLETE_ORDER));
    }

    private static function normalizeProductFormTheme(?string $theme): string
    {
        return array_key_exists((string) $theme, self::PRODUCT_FORM_THEME_OPTIONS)
            ? (string) $theme
            : self::defaultFor(self::PRODUCT_FORM_THEME);
    }

    private static function normalizeAuthenticationPageTheme(?string $theme): string
    {
        return array_key_exists((string) $theme, self::AUTHENTICATION_PAGE_THEME_OPTIONS)
            ? (string) $theme
            : self::defaultFor(self::AUTHENTICATION_PAGE_THEME);
    }

    private static function normalizeProductFormModalCompletionAction(?string $action): string
    {
        return array_key_exists((string) $action, self::PRODUCT_FORM_MODAL_COMPLETION_OPTIONS)
            ? (string) $action
            : self::defaultFor(self::PRODUCT_FORM_MODAL_COMPLETION_ACTION);
    }

    private static function valueFor(string $key): ?string
    {
        if (array_key_exists($key, self::$lockedReadValues)) {
            return self::$lockedReadValues[$key];
        }

        if (self::$preloadedValues !== null) {
            return self::$preloadedValues[$key] ?? null;
        }

        return self::query()->where('key', $key)->value('value');
    }

    /**
     * @param  list<string>  $keys
     * @return Collection<string, ?string>
     */
    private static function valuesFor(array $keys): Collection
    {
        if (self::$preloadedValues !== null && self::$lockedReadValues === []) {
            return collect(array_intersect_key(self::$preloadedValues, array_flip($keys)));
        }

        return self::query()
            ->whereIn('key', $keys)
            ->toBase()
            ->pluck('value', 'key');
    }

    private static function setValue(string $key, ?string $value): void
    {
        self::$preloadedValues = null;
        self::query()->updateOrCreate(
            ['key' => $key],
            ['value' => $value],
        );
        self::regenerateStylesheetAfterCommit([$key]);
    }

    private static function forget(string ...$keys): void
    {
        self::$preloadedValues = null;
        self::query()->whereIn('key', $keys)->delete();
        self::regenerateStylesheetAfterCommit($keys);
    }

    private static function regenerateStylesheetAfterCommit(array $keys): void
    {
        if (array_intersect($keys, [self::INDEX_TABLE_WIDTH, self::INDEX_CONTENT_OVERFLOW, self::INDEX_FIELD_LAYOUT, self::RATING_VISUAL_STYLE]) !== []) {
            DB::afterCommit(fn() => app(OptionStylesheet::class)->regenerate());
        }
    }

    private static function jsonFromValue(?string $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    private static function fieldLayout(string $key, string $surface): array
    {
        return self::fieldLayoutFromValue(self::valueFor($key), $surface);
    }

    private static function fieldLayoutFromValue(?string $value, string $surface): array
    {
        return ProductFieldLayout::normalize(self::jsonFromValue($value), $surface);
    }

    private static function setFieldLayout(
        string $key,
        string $surface,
        array $layout,
    ): void {
        self::setValue(
            $key,
            json_encode(ProductFieldLayout::storageLayout($layout, $surface), JSON_THROW_ON_ERROR),
        );
    }

    private static function indexSortFieldLayoutFromValue(?string $value): array
    {
        return ProductIndexSortField::normalizeLayout(self::jsonFromValue($value));
    }

    /**
     * @return array{mode: string, custom: string, side_margin: ?string}
     */
    public static function normalizeIndexTableWidth(mixed $width): array
    {
        $defaults = self::defaultFor(self::INDEX_TABLE_WIDTH);
        $mode = is_array($width) ? (string) ($width['mode'] ?? $defaults['mode']) : (string) $width;
        $custom = is_array($width) ? trim((string) ($width['custom'] ?? $defaults['custom'])) : $defaults['custom'];
        $sideMargin = is_array($width) && is_string($width['side_margin'] ?? null)
            ? trim($width['side_margin'])
            : $defaults['side_margin'];

        if (! array_key_exists($mode, self::INDEX_TABLE_WIDTH_OPTIONS)) {
            $mode = $defaults['mode'];
        }

        if ($mode !== self::INDEX_TABLE_WIDTH_CUSTOM) {
            $custom = '';
        }

        if ($mode === self::INDEX_TABLE_WIDTH_CUSTOM && ! preg_match('/^\d+(\.\d+)?(px|rem|em|%|vw)$/', $custom)) {
            $mode = $defaults['mode'];
            $custom = $defaults['custom'];
        }

        if ($sideMargin === '' || ($sideMargin !== null && preg_match('/^0+(?:\.0+)?(?:px|rem|em|%|vw)?$/', $sideMargin))) {
            $sideMargin = null;
        } elseif ($sideMargin !== null && ! preg_match('/^\d+(\.\d+)?(px|rem|em|%|vw)$/', $sideMargin)) {
            $sideMargin = null;
        }

        return [
            'mode' => $mode,
            'custom' => $custom,
            'side_margin' => $sideMargin,
        ];
    }

    /**
     * @param  array{mode: string, custom: string, side_margin: ?string}  $width
     */
    public static function indexTableWidthCssFrom(array $width): string
    {
        return match ($width['mode']) {
            self::INDEX_TABLE_WIDTH_WIDE => '1400px',
            self::INDEX_TABLE_WIDTH_FULL => '100%',
            self::INDEX_TABLE_WIDTH_CUSTOM => $width['custom'] !== '' ? $width['custom'] : '1024px',
            default => '1024px',
        };
    }
}
