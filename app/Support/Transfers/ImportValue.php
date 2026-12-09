<?php

namespace App\Support\Transfers;

use App\Enums\DlsiteLanguage;
use App\Enums\ProductAgeCategory;
use App\Enums\ProductFormat;
use App\Enums\ProductPriority;
use App\Enums\ProductProgress;
use App\Enums\ProductReListenValue;
use App\Enums\ProductScore;
use App\Models\LibraryImportItem;
use App\Models\Product;
use App\Support\DLSite\DLSiteRating;
use App\Support\LocalizedMetadataField;
use App\Support\ContentTerminology;
use Illuminate\Support\Arr;

/** Human-readable values for the shared Refetch presenter. */
final class ImportValue
{
    public static function label(string $key): string
    {
        $localizedField = LocalizedMetadataField::parse($key);
        if ($localizedField !== null) {
            return $localizedField['attribute'] === LocalizedMetadataField::TITLE
                ? $localizedField['language']->titleLabel()
                : $localizedField['language']->descriptionLabel();
        }

        if ($language = DlsiteLanguage::tryFrom($key)) {
            return $language->label();
        }

        return match ($key) {
            'maker_id', 'maker' => __('Maker ID'),
            'publisher' => __('Publisher'),
            'brand' => __('Brand'),
            'age_category' => __('Age'),
            'product_format' => __('Product Format'),
            'announce_date' => __('Scheduled release date'),
            'product_code' => __('Product Code'),
            'site_id' => __('Site ID'),
            'tag-library' => __('Tag Library'),
            'scenario' => __('Scenario Author'),
            'voice_actor' => __('Voice Actor'),
            'illustration' => __('Illustration Author'),
            'custom_tags' => __('Custom Tags'),
            'end_date' => __('Finish Date'),
            'num_re_listen_times' => app(ContentTerminology::class)->repeatCount(),
            're_listen_value' => app(ContentTerminology::class)->repeatValue(),
            'dlsite_rating' => __('DLsite Rating'),
            'dlsite_rating_5' => __('Up to 5'),
            'dlsite_rating_10' => __('Up to 10'),
            'dlsite_rating_count' => __('Vote count'),
            'dlsite_image_download_concurrency' => __('DLsite Image Downloads'),
            'memberships' => __('Tags in Groups'),
            'relationships' => __('Parent Tags'),
            'user_css' => __('Custom CSS style'),
            default => __(ucwords(str_replace('_', ' ', $key))),
        };
    }

    public static function preview(LibraryImportItem $item, string $attribute): array
    {
        return self::previewValue(
            value: $item->getAttribute($attribute),
            category: $item->category,
            field: $item->metadata['field'] ?? $item->entity_key,
            runId: $item->library_transfer_run_id,
            baseline: $attribute === 'baseline',
        );
    }

    public static function previewValue(mixed $value, string $category, string $field, int $runId, bool $baseline = false): array
    {
        if ($category === 'user_css') {
            return ['value' => is_array($value) ? (string) ($value['css'] ?? '') : '', 'image' => false, 'truncated' => false];
        }
        if (in_array($category, ['cover', 'sample_images'], true)) {
            $paths = $baseline ? ($value['references'] ?? []) : array_map(
                fn($file) => route('options.transfers.image', [$runId, $file['entry_id']], absolute: false),
                $value['files'] ?? [],
            );
            $paths = is_array($paths) ? $paths : array_filter([$paths]);
            if ($baseline) {
                $paths = array_map(Product::versionedImagePath(...), $paths);
            }

            return ['value' => $paths, 'image' => true, 'truncated' => false];
        }

        return ['value' => self::display($value, $field), 'image' => false, 'truncated' => false];
    }

    /** @return list<string> */
    public static function newWorkJsonPaths(string $category): array
    {
        $paths = match (true) {
            in_array($category, ['titles', 'descriptions'], true) => [$category],
            $category === 'dlsite_rating' => array_map(
                fn(string $field): string => 'details->' . $field,
                DLSiteRating::ATTRIBUTE_KEYS,
            ),
            isset(ImportReview::WORK_SCALAR_CATEGORIES[$category]) => [implode('->', ImportReview::WORK_SCALAR_CATEGORIES[$category])],
            in_array($category, ImportReview::WORK_CONTRIBUTOR_CATEGORIES, true) => ['contributors->' . $category],
            $category === 'tags' => array_map(
                fn(string $locale): string => 'tags->' . $locale,
                DlsiteLanguage::values(),
            ),
            $category === 'custom_tags' => ['tags->custom'],
            in_array($category, ['cover', 'sample_images'], true) => [$category],
            default => [],
        };

        return array_map(fn(string $path): string => 'incoming->' . $path, $paths);
    }

    /** @return list<array{key: string, label: string, preview: array{value: mixed, image: bool, truncated: bool}}> */
    public static function newWorkChanges(LibraryImportItem $item, string $category): array
    {
        if (isset($item->incoming_preview['new_work'][$category])) {
            return $item->incoming_preview['new_work'][$category];
        }

        $record = $item->incoming ?? [];
        if (! is_array($record)) {
            return [];
        }

        $values = [];
        if (in_array($category, ['titles', 'descriptions'], true)) {
            $values = is_array($record[$category] ?? null)
                ? array_filter(
                    $record[$category],
                    static fn(mixed $value, int|string $locale): bool => $locale === DlsiteLanguage::Japanese->value || ! blank($value),
                    ARRAY_FILTER_USE_BOTH,
                )
                : [];
        } elseif ($category === 'dlsite_rating') {
            $values = is_array($record['details'] ?? null)
                ? Arr::only($record['details'], DLSiteRating::ATTRIBUTE_KEYS)
                : [];
        } elseif (isset(ImportReview::WORK_SCALAR_CATEGORIES[$category])) {
            [$group, $field] = ImportReview::WORK_SCALAR_CATEGORIES[$category];
            if (is_array($record[$group] ?? null) && array_key_exists($field, $record[$group])) {
                $values[$field] = $record[$group][$field];
            }
        } elseif (in_array($category, ImportReview::WORK_CONTRIBUTOR_CATEGORIES, true)) {
            if (is_array($record['contributors'] ?? null) && array_key_exists($category, $record['contributors'])) {
                $values[$category] = $record['contributors'][$category];
            }
        } elseif ($category === 'tags') {
            $tags = is_array($record['tags'] ?? null)
                ? array_filter(
                    Arr::only($record['tags'], DlsiteLanguage::values()),
                    static fn(mixed $bucket, int|string $locale): bool => $locale === DlsiteLanguage::Japanese->value || ($bucket !== [] && $bucket !== null),
                    ARRAY_FILTER_USE_BOTH,
                )
                : [];
            if ($tags !== []) {
                $values['tags'] = $tags;
            }
        } elseif ($category === 'custom_tags') {
            if (is_array($record['tags'] ?? null) && array_key_exists('custom', $record['tags'])) {
                $values['custom_tags'] = $record['tags']['custom'];
            }
        } elseif (in_array($category, ['cover', 'sample_images'], true) && array_key_exists($category, $record)) {
            $values[$category] = $record[$category];
        }

        $changes = [];
        foreach ($values as $field => $value) {
            $label = in_array($category, ['titles', 'descriptions'], true)
                ? self::localizedMetadataLabel($category, (string) $field)
                : self::label((string) $field);
            $changes[] = [
                'key' => $field,
                'label' => $label,
                'preview' => self::previewValue($value, $category, (string) $field, $item->library_transfer_run_id),
            ];
        }

        return $changes;
    }

    private static function localizedMetadataLabel(string $category, string $locale): string
    {
        $language = DlsiteLanguage::tryFrom($locale);

        if ($language === null) {
            return self::label($locale);
        }

        return $category === 'titles'
            ? $language->titleLabel()
            : $language->descriptionLabel();
    }

    private static function display(mixed $value, string $field): mixed
    {
        if ($field === 'dlsite_rating_count' && is_numeric($value)) {
            return (int) $value;
        }
        if (is_bool($value)) {
            return $value ? __('Yes') : __('No');
        }
        $enum = match ($field) {
            'age_category' => ProductAgeCategory::class,
            'product_format' => ProductFormat::class,
            'progress' => ProductProgress::class,
            'priority' => ProductPriority::class,
            'score' => ProductScore::class,
            're_listen_value' => ProductReListenValue::class,
            default => null,
        };
        if ($enum && (is_string($value) || is_int($value))) {
            return $enum::tryFrom($value)?->label() ?? (string) $value;
        }
        if (! is_array($value)) {
            return $value;
        }
        if ($field === 'product_format' && array_is_list($value)) {
            return array_map(
                fn(string $label): array => ['value' => $label],
                ProductFormat::labelsFor($value),
            );
        }
        if ($value !== [] && array_diff(array_keys($value), ['year', 'month', 'day']) === []) {
            return implode('-', array_map(fn($part) => isset($value[$part]) ? str_pad((string) $value[$part], $part === 'year' ? 4 : 2, '0', STR_PAD_LEFT) : '?', ['year', 'month', 'day']));
        }
        $result = [];
        $list = array_is_list($value);
        foreach ($value as $key => $entry) {
            if ($list && ! is_array($entry)) {
                $result[] = ['value' => self::display($entry, $field)];
            } elseif ($key === 'dlsite_rating_count') {
                $result[$key] = self::display($entry, $key);
            } else {
                $result[$list ? __('Item :number', ['number' => $key + 1]) : self::label((string) $key)] = self::display($entry, (string) $key);
            }
        }

        return $result;
    }
}
