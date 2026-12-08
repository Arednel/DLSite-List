<?php

namespace App\Support\Transfers;

use App\Enums\AutocompleteOrder;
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
use BackedEnum;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class PortableOptions
{
    private const PORTABLE_KEYS = [
        Option::UI_LANGUAGE,
        Option::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
        Option::DLSITE_METADATA_LANGUAGE,
        Option::DLSITE_METADATA_FETCH_LANGUAGES,
        Option::CONTENT_FOCUS,
        Option::INDEX_PER_PAGE,
        Option::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED,
        Option::INDEX_IMAGE_VIEWER_ENABLED,
        Option::RATING_SCALE,
        Option::RATING_VISUAL_STYLE,
        Option::OPTIONAL_PRODUCT_STATUSES,
        Option::TAG_AUTOCOMPLETE_ORDER,
        Option::SERIES_AUTOCOMPLETE_ORDER,
        Option::AUTO_SERIES_FROM_TITLE_NAME,
        Option::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED,
        Option::DLSITE_ANNOUNCE_LINKS_ENABLED,
        Option::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY,
        Option::PRODUCT_FORM_THEME,
        Option::AUTHENTICATION_PAGE_THEME,
        Option::PRODUCT_FORM_MODAL_ENABLED,
        Option::PRODUCT_FORM_MODAL_COMPLETION_ACTION,
        Option::TAG_LIBRARY_TAGS_EXPANDED_BY_DEFAULT,
        Option::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED,
        Option::TAG_COLOR_SURFACES,
        Option::INDEX_TABLE_WIDTH,
        Option::INDEX_CONTENT_OVERFLOW,
        Option::INDEX_SORT_FIELD_LAYOUT,
        Option::INDEX_FIELD_LAYOUT,
        Option::EDIT_FIELD_LAYOUT,
        Option::FILTER_FIELD_LAYOUT,
        Option::QUICK_ADD_FIELD_LAYOUT,
        Option::BULK_IMPORT_FIELD_LAYOUT,
        Option::CUSTOM_QUICK_ADD_FIELD_LAYOUT,
    ];

    public function defaults(): array
    {
        return Arr::only(Option::defaults(), self::PORTABLE_KEYS);
    }

    public function layouts(): array
    {
        return [
            Option::INDEX_FIELD_LAYOUT => 'index',
            Option::EDIT_FIELD_LAYOUT => 'edit',
            Option::FILTER_FIELD_LAYOUT => 'filter',
            Option::QUICK_ADD_FIELD_LAYOUT => 'quick_add',
            Option::BULK_IMPORT_FIELD_LAYOUT => 'bulk_import',
            Option::CUSTOM_QUICK_ADD_FIELD_LAYOUT => 'custom_quick_add',
        ];
    }

    public function all(): array
    {
        $values = [];
        foreach ($this->defaults() as $key => $default) {
            $values[$key] = $this->current($key);
        }

        return $values;
    }

    public function current(string $key, bool $lock = false): mixed
    {
        if ($lock) {
            return Option::withLockedValue($key, fn() => $this->current($key));
        }
        if (! array_key_exists($key, $this->defaults())) {
            throw new InvalidArgumentException('Unknown or non-portable option: ' . $key);
        }
        $value = Option::{Str::camel($key)}();
        if ($value instanceof BackedEnum) {
            return $value->value;
        }
        if ($key === Option::DLSITE_METADATA_FETCH_LANGUAGES) {
            return array_column($value, 'value');
        }
        if (isset($this->layouts()[$key])) {
            return ProductFieldLayout::storageLayout($value, $this->layouts()[$key]);
        }

        return $key === Option::INDEX_SORT_FIELD_LAYOUT ? ProductIndexSortField::storageLayout($value) : $value;
    }

    /** Normalize historical portable Option keys before current-key validation. */
    public function normalizeKeyCompatibility(string $key): string
    {
        return match ($key) {
            'fetched_tag_language_follows_ui' => Option::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
            'fetched_tag_language' => Option::DLSITE_METADATA_LANGUAGE,
            default => $key,
        };
    }

    /** Normalize compatibility values that can appear in any supported archive version. */
    public function normalizeCompatibility(string $key, mixed $value): mixed
    {
        if ($key === Option::DLSITE_METADATA_LANGUAGE && $value === 'jp') {
            return DlsiteLanguage::Japanese->value;
        }
        if (isset($this->layouts()[$key]) && is_array($value)) {
            foreach ($value as &$row) {
                if (is_array($row) && is_string($row['field'] ?? null)) {
                    if ($row['field'] === 'description_english') {
                        $row['field'] = ProductField::DescriptionLocalized->value;
                    }
                }
            }
            unset($row);
        }

        return $value;
    }

    /** Normalize field names that only existed in transfer schema v1. */
    public function normalizeSchemaV1(string $key, mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $legacy = match ($key) {
            Option::QUICK_ADD_FIELD_LAYOUT, Option::BULK_IMPORT_FIELD_LAYOUT, Option::CUSTOM_QUICK_ADD_FIELD_LAYOUT => 'rj_code',
            Option::INDEX_SORT_FIELD_LAYOUT => 'rj',
            default => null,
        };
        if ($legacy === null) {
            return $value;
        }

        foreach ($value as &$row) {
            if (is_array($row) && ($row['field'] ?? null) === $legacy) {
                $row['field'] = 'product_code';
            }
        }
        unset($row);

        return $value;
    }

    public function validate(string $key, mixed $value): void
    {
        $defaults = $this->defaults();
        if (! array_key_exists($key, $defaults)) {
            throw new InvalidArgumentException('Unknown or non-portable option: ' . $key);
        }
        Validator::make(['value' => $value], $this->rules($key, $value))->validate();
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function rules(string $key, mixed $value): array
    {
        return match ($key) {
            Option::UI_LANGUAGE => ['value' => ['required', Rule::enum(UiLanguage::class)]],
            Option::DLSITE_METADATA_LANGUAGE => ['value' => ['required', Rule::enum(DlsiteLanguage::class)]],
            Option::CONTENT_FOCUS => ['value' => ['required', Rule::enum(ContentFocus::class)]],
            Option::RATING_SCALE => ['value' => ['required', Rule::enum(RatingScale::class)]],
            Option::RATING_VISUAL_STYLE => ['value' => ['required', Rule::enum(RatingVisualStyle::class)]],
            Option::INDEX_PER_PAGE => [
                'value' => [
                    'required',
                    Rule::when(
                        $value === Option::INDEX_PER_PAGE_UNLIMITED,
                        Rule::in([Option::INDEX_PER_PAGE_UNLIMITED]),
                        ['integer:strict', 'min:1'],
                    ),
                ],
            ],
            Option::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY => ['value' => ['required', 'integer:strict', 'min:1']],
            Option::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
            Option::INDEX_SEARCH_HIDDEN_DESCRIPTIONS_ENABLED,
            Option::INDEX_IMAGE_VIEWER_ENABLED,
            Option::AUTO_SERIES_FROM_TITLE_NAME,
            Option::DLSITE_AGE_APPROPRIATE_LINKS_ENABLED,
            Option::DLSITE_ANNOUNCE_LINKS_ENABLED,
            Option::PRODUCT_FORM_MODAL_ENABLED,
            Option::TAG_LIBRARY_TAGS_EXPANDED_BY_DEFAULT,
            Option::TAG_LIBRARY_INDEX_GROUP_ORDERING_ENABLED => ['value' => ['required', 'boolean:strict']],
            Option::TAG_AUTOCOMPLETE_ORDER,
            Option::SERIES_AUTOCOMPLETE_ORDER => ['value' => ['required', Rule::enum(AutocompleteOrder::class)]],
            Option::PRODUCT_FORM_THEME => ['value' => ['required', Rule::in(array_keys(Option::PRODUCT_FORM_THEME_OPTIONS))]],
            Option::AUTHENTICATION_PAGE_THEME => ['value' => ['required', Rule::in(array_keys(Option::AUTHENTICATION_PAGE_THEME_OPTIONS))]],
            Option::PRODUCT_FORM_MODAL_COMPLETION_ACTION => ['value' => ['required', Rule::in(array_keys(Option::PRODUCT_FORM_MODAL_COMPLETION_OPTIONS))]],
            Option::DLSITE_METADATA_FETCH_LANGUAGES => [
                'value' => ['array', 'list'],
                'value.*' => [
                    'required',
                    Rule::enum(DlsiteLanguage::class)->except(DlsiteLanguage::Japanese),
                    'distinct:strict',
                ],
            ],
            Option::OPTIONAL_PRODUCT_STATUSES => [
                'value' => ['required', 'array:' . implode(',', array_keys(Option::DEFAULT_OPTIONAL_PRODUCT_STATUSES))],
                'value.*' => ['sometimes', 'boolean:strict'],
            ],
            Option::TAG_COLOR_SURFACES => [
                'value' => ['required', 'array:' . implode(',', array_keys(Option::DEFAULT_TAG_COLOR_SURFACES))],
                'value.*' => ['sometimes', 'boolean:strict'],
            ],
            Option::INDEX_TABLE_WIDTH => [
                'value' => ['required', 'array:mode,custom,side_margin'],
                'value.mode' => ['sometimes', 'string', Rule::in(array_keys(Option::INDEX_TABLE_WIDTH_OPTIONS))],
                'value.custom' => [
                    Rule::when(
                        is_array($value)
                            && ($value['mode'] ?? Option::INDEX_TABLE_WIDTH_DEFAULT) === Option::INDEX_TABLE_WIDTH_CUSTOM,
                        [
                            'required',
                            'string',
                            'regex:/^\d+(?:\.\d+)?(?:px|rem|em|%|vw)$/',
                        ],
                        [
                            'sometimes',
                            'string',
                            Rule::in(['']),
                        ],
                    ),
                ],
                'value.side_margin' => ['sometimes', 'nullable', 'string', 'regex:/^(?:0|\d+(?:\.\d+)?(?:px|rem|em|%|vw))$/'],
            ],
            Option::INDEX_CONTENT_OVERFLOW => [
                'value' => ['required', 'array:' . implode(',', array_keys(ProductIndexContentOverflow::DEFAULTS))],
                'value.*' => ['sometimes', 'array:enabled,height'],
                'value.*.enabled' => ['sometimes', 'boolean:strict'],
                'value.*.height' => ['sometimes', 'string', 'regex:' . ProductIndexContentOverflow::HEIGHT_PATTERN],
            ],
            Option::INDEX_FIELD_LAYOUT => [
                ...$this->layoutRules($key, ['width_mode', 'width']),
                ...$this->indexLayoutRules(),
            ],
            default => $this->layoutRules($key),
        };
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function layoutRules(string $key, array $extraKeys = []): array
    {
        $allowed = array_column(Option::defaultFor($key), null, 'field');

        return [
            'value' => ['required', 'array'],
            'value.*' => [
                'required',
                Rule::forEach(static function (mixed $row) use ($allowed, $extraKeys): array {
                    $field = is_array($row) ? $row['field'] ?? null : null;
                    $shape = is_string($field) ? ($allowed[$field] ?? null) : null;

                    return $shape === null ? ['array'] : [
                        'array:' . implode(',', [...array_keys($shape), ...$extraKeys]),
                    ];
                }),
            ],
            'value.*.field' => ['required', 'string', Rule::in(array_keys($allowed)), 'distinct:strict'],
            'value.*.visible' => ['sometimes', 'boolean:strict'],
            'value.*.visibility_locked' => ['sometimes', 'boolean:strict'],
            'value.*.editable' => ['sometimes', 'boolean:strict'],
            'value.*.notes_visible' => ['sometimes', 'boolean:strict'],
            'value.*.custom_visible' => ['sometimes', 'boolean:strict'],
            'value.*.fetched_visible' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    private function indexLayoutRules(): array
    {
        return [
            'value.*.width_mode' => [
                'sometimes',
                'string',
                Rule::in(array_keys(ProductFieldLayout::INDEX_WIDTH_OPTIONS)),
            ],
            'value.*.width' => [
                'prohibited_unless:value.*.width_mode,' . ProductFieldLayout::INDEX_WIDTH_MODE_CUSTOM,
                'required_if:value.*.width_mode,' . ProductFieldLayout::INDEX_WIDTH_MODE_CUSTOM,
                'string',
                'regex:/^\d+(?:\.\d+)?(?:px|rem|em|%|vw)$/',
            ],
        ];
    }

    public function combine(string $key, mixed $value, string $decision, mixed $current = null): mixed
    {
        $base = $decision === 'overwrite' ? Option::defaultFor($key) : ($current ?? $this->current($key));
        if (! is_array($value)) {
            return $value;
        }
        if ($key === Option::DLSITE_METADATA_FETCH_LANGUAGES) {
            return $decision === 'overwrite'
                ? array_values($value)
                : collect([...(is_array($base) ? $base : []), ...$value])->unique()->values()->all();
        }
        if (isset($this->layouts()[$key]) || $key === Option::INDEX_SORT_FIELD_LAYOUT) {
            $byField = array_column($base, null, 'field');
            $rows = [];
            foreach ($value as $row) {
                $rows[] = array_replace($byField[$row['field']], $row);
                unset($byField[$row['field']]);
            }

            return [...$rows, ...array_values($byField)];
        }

        return array_replace_recursive($base, $value);
    }

    public function apply(string $key, mixed $value): void
    {
        $this->validate($key, $value);
        Option::{'set' . Str::studly($key)}($value);
    }
}
