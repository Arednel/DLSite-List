<?php

namespace App\Support;

use App\Enums\ProductAgeCategory;
use App\Enums\ProductIndexSortDirection;
use App\Enums\ProductIndexSortField;
use App\Enums\ProductIndexTagMatch;
use App\Enums\ProductPriority;
use App\Enums\ProductProgress;
use App\Enums\ProductReListenValue;
use App\Enums\ProductScore;
use App\Support\DLSite\DLSiteRating;
use BackedEnum;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

final readonly class ProductIndexFilters
{
    // All Index filter and sort keys accepted from the URL and mirrored by the Livewire component.
    public const INPUT_KEYS = [
        'search',
        'title',
        'notes',
        'genre',
        'series',
        'product_format',
        'circle',
        'publisher',
        'brand',
        'maker_names',
        'scenario',
        'voice_actor',
        'illustration',
        'author',
        'description',
        'description_localized',
        'tags',
        'tag_match',
        'age_category',
        'site_id',
        'progress',
        'score',
        'dlsite_rating',
        'dlsite_rating_count',
        'priority',
        'num_re_listen_times',
        're_listen_value',
        'start_date_from',
        'start_date_to',
        'end_date_from',
        'end_date_to',
        'announce_date_from',
        'announce_date_to',
        'created_at_from',
        'created_at_to',
        'updated_at_from',
        'updated_at_to',
        'sort_first_field',
        'sort_first_direction',
        'sort_second_field',
        'sort_second_direction',
        'random_order_seed',
    ];

    // These groups can hide a redirected work from the Index. Sort and page state stay outside this list.
    public const VISIBILITY_FILTER_GROUPS = [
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
    ];

    public function __construct(
        public string $search = '',
        public string $title = '',
        public string $notes = '',
        public string $genre = '',
        public string $series = '',
        public string $productFormat = '',
        public string $circle = '',
        public string $publisher = '',
        public string $brand = '',
        public string $makerNames = '',
        public string $scenario = '',
        public string $voiceActor = '',
        public string $illustration = '',
        public string $author = '',
        public string $description = '',
        public string $descriptionLocalized = '',
        public string $tags = '',
        public ?ProductIndexTagMatch $tagMatch = null,
        public ?ProductAgeCategory $ageCategory = null,
        public string $siteId = '',
        public ?ProductProgress $progress = null,
        public ?ProductScore $score = null,
        public string $dlsiteRating = '',
        public ?int $dlsiteRatingCount = null,
        public ?ProductPriority $priority = null,
        public ?int $numReListenTimes = null,
        public ?ProductReListenValue $reListenValue = null,
        public string $startDateFrom = '',
        public string $startDateTo = '',
        public string $endDateFrom = '',
        public string $endDateTo = '',
        public string $announceDateFrom = '',
        public string $announceDateTo = '',
        public string $createdAtFrom = '',
        public string $createdAtTo = '',
        public string $updatedAtFrom = '',
        public string $updatedAtTo = '',
        public ?ProductIndexSort $primarySort = null,
        public ?ProductIndexSort $secondarySort = null,
        public ?int $randomOrderSeed = null,
    ) {}

    public static function fromQuery(array $query): self
    {
        $tags = self::normalizeText($query['tags'] ?? null);
        $primaryField = self::normalizeEnum($query['sort_first_field'] ?? null, ProductIndexSortField::class);
        $randomOrderSeed = $primaryField === ProductIndexSortField::RandomOrder
            ? self::normalizeRandomOrderSeed($query['random_order_seed'] ?? null)
            : null;
        $primarySort = self::normalizeSort(
            $primaryField,
            self::normalizeEnum($query['sort_first_direction'] ?? null, ProductIndexSortDirection::class),
        );
        $secondarySort = self::normalizeSort(
            self::normalizeEnum($query['sort_second_field'] ?? null, ProductIndexSortField::class),
            self::normalizeEnum($query['sort_second_direction'] ?? null, ProductIndexSortDirection::class),
        );

        if ($primarySort === null) {
            $secondarySort = null;
        }

        if ($primarySort !== null && $secondarySort?->field === $primarySort->field) {
            $secondarySort = null;
        }

        return new self(
            search: self::normalizeText($query['search'] ?? null),
            title: self::normalizeText($query['title'] ?? null),
            notes: self::normalizeText($query['notes'] ?? null),
            genre: self::normalizeText($query['genre'] ?? null),
            series: self::normalizeText($query['series'] ?? null),
            productFormat: self::normalizeText($query['product_format'] ?? null),
            circle: self::normalizeText($query['circle'] ?? null),
            publisher: self::normalizeText($query['publisher'] ?? null),
            brand: self::normalizeText($query['brand'] ?? null),
            makerNames: self::normalizeText($query['maker_names'] ?? null),
            scenario: self::normalizeText($query['scenario'] ?? null),
            voiceActor: self::normalizeText($query['voice_actor'] ?? null),
            illustration: self::normalizeText($query['illustration'] ?? null),
            author: self::normalizeText($query['author'] ?? null),
            description: self::normalizeText($query['description'] ?? null),
            descriptionLocalized: self::normalizeText($query['description_localized'] ?? null),
            tags: $tags,
            tagMatch: $tags === ''
                ? null
                : (self::normalizeEnum($query['tag_match'] ?? null, ProductIndexTagMatch::class) ?? ProductIndexTagMatch::All),
            ageCategory: self::normalizeEnum($query['age_category'] ?? null, ProductAgeCategory::class),
            siteId: strtolower(self::normalizeText($query['site_id'] ?? null)),
            progress: self::normalizeEnum($query['progress'] ?? null, ProductProgress::class),
            score: self::normalizeEnum($query['score'] ?? null, ProductScore::class),
            dlsiteRating: self::normalizeDecimal($query['dlsite_rating'] ?? null, 10),
            dlsiteRatingCount: self::normalizeNonNegativeInteger(
                $query['dlsite_rating_count'] ?? null,
                DLSiteRating::MAX_COUNT,
            ),
            priority: self::normalizeEnum($query['priority'] ?? null, ProductPriority::class),
            numReListenTimes: self::normalizeNonNegativeInteger($query['num_re_listen_times'] ?? null),
            reListenValue: self::normalizeEnum($query['re_listen_value'] ?? null, ProductReListenValue::class),
            startDateFrom: self::normalizeDate($query['start_date_from'] ?? null),
            startDateTo: self::normalizeDate($query['start_date_to'] ?? null),
            endDateFrom: self::normalizeDate($query['end_date_from'] ?? null),
            endDateTo: self::normalizeDate($query['end_date_to'] ?? null),
            announceDateFrom: self::normalizeDate($query['announce_date_from'] ?? null),
            announceDateTo: self::normalizeDate($query['announce_date_to'] ?? null),
            createdAtFrom: self::normalizeDate($query['created_at_from'] ?? null),
            createdAtTo: self::normalizeDate($query['created_at_to'] ?? null),
            updatedAtFrom: self::normalizeDate($query['updated_at_from'] ?? null),
            updatedAtTo: self::normalizeDate($query['updated_at_to'] ?? null),
            primarySort: $primarySort,
            secondarySort: $secondarySort,
            randomOrderSeed: $randomOrderSeed,
        );
    }

    /**
     * @param  array<string, string>|null  $sortFields
     */
    public static function optionSets(
        ?array $sortFields = null,
        ?array $progressOptions = null,
    ): array {
        $sortFields ??= ProductIndexSortField::options();

        return [
            'age_categories' => ProductAgeCategory::options(),
            'progress' => $progressOptions ?? ProductProgress::options(),
            'scores' => ProductScore::options(),
            'priorities' => ProductPriority::options(),
            're_listen_values' => ProductReListenValue::options(),
            'tag_match' => ProductIndexTagMatch::options(),
            'sort_fields' => $sortFields,
            'secondary_sort_fields' => Arr::except($sortFields, ProductIndexSortField::RandomOrder->value),
            'sort_directions' => ProductIndexSortDirection::options(),
        ];
    }

    public static function newRandomOrderSeed(?int $currentSeed = null): int
    {
        do {
            $seed = random_int(1, 2147483647);
        } while ($seed === $currentSeed);

        return $seed;
    }

    public function progressHeading(): string
    {
        return $this->progress?->label() ?? app(ContentTerminology::class)->allWorks();
    }

    public function hasActiveFilters(): bool
    {
        return $this->toQuery() !== [];
    }

    public function parsedTags(): array
    {
        return TagInput::parse($this->tags);
    }

    public function resolvedTagMatch(): ProductIndexTagMatch
    {
        return $this->tagMatch ?? ProductIndexTagMatch::All;
    }

    public function toInput(): array
    {
        return [
            'search' => $this->search,
            'title' => $this->title,
            'notes' => $this->notes,
            'genre' => $this->genre,
            'series' => $this->series,
            'product_format' => $this->productFormat,
            'circle' => $this->circle,
            'publisher' => $this->publisher,
            'brand' => $this->brand,
            'maker_names' => $this->makerNames,
            'scenario' => $this->scenario,
            'voice_actor' => $this->voiceActor,
            'illustration' => $this->illustration,
            'author' => $this->author,
            'description' => $this->description,
            'description_localized' => $this->descriptionLocalized,
            'tags' => $this->tags,
            'tag_match' => $this->tagMatch?->value ?? '',
            'age_category' => $this->ageCategory?->value ?? '',
            'site_id' => $this->siteId,
            'progress' => $this->progress?->value ?? '',
            'score' => $this->score?->value ?? '',
            'dlsite_rating' => $this->dlsiteRating,
            'dlsite_rating_count' => $this->dlsiteRatingCount === null ? '' : (string) $this->dlsiteRatingCount,
            'priority' => $this->priority?->value ?? '',
            'num_re_listen_times' => $this->numReListenTimes === null ? '' : (string) $this->numReListenTimes,
            're_listen_value' => $this->reListenValue?->value ?? '',
            'start_date_from' => $this->startDateFrom,
            'start_date_to' => $this->startDateTo,
            'end_date_from' => $this->endDateFrom,
            'end_date_to' => $this->endDateTo,
            'announce_date_from' => $this->announceDateFrom,
            'announce_date_to' => $this->announceDateTo,
            'created_at_from' => $this->createdAtFrom,
            'created_at_to' => $this->createdAtTo,
            'updated_at_from' => $this->updatedAtFrom,
            'updated_at_to' => $this->updatedAtTo,
            'sort_first_field' => $this->randomOrderSeed !== null
                ? ProductIndexSortField::RandomOrder->value
                : ($this->primarySort?->field->value ?? ''),
            'sort_first_direction' => $this->primarySort?->direction->value ?? '',
            'sort_second_field' => $this->secondarySort?->field->value ?? '',
            'sort_second_direction' => $this->secondarySort?->direction->value ?? '',
            'random_order_seed' => $this->randomOrderSeed === null ? '' : (string) $this->randomOrderSeed,
        ];
    }

    public function toQuery(): array
    {
        return collect($this->toInput())
            ->reject(fn(string $value) => $value === '')
            ->all();
    }

    public function toQueryWithout(array|string $keys): array
    {
        return Arr::except($this->toQuery(), $keys);
    }

    /**
     * @return list<ProductIndexSort>
     */
    public function sorts(): array
    {
        return array_values(array_filter([
            $this->primarySort,
            $this->secondarySort,
        ]));
    }

    private static function normalizeText(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function normalizeDecimal(mixed $value, int $max): string
    {
        $value = self::normalizeText($value);

        if (! preg_match('/\A\d+(?:\.\d{1,2})?\z/', $value)) {
            return '';
        }

        return (float) $value <= $max ? $value : '';
    }

    private static function normalizeNonNegativeInteger(mixed $value, ?int $max = null): ?int
    {
        if ($max !== null) {
            $normalized = filter_var($value, FILTER_VALIDATE_INT, [
                'options' => ['min_range' => 0, 'max_range' => $max],
            ]);

            return $normalized === false ? null : $normalized;
        }

        $value = self::normalizeText($value);

        if ($value === '' || !ctype_digit($value)) {
            return null;
        }

        return (int) $value;
    }

    private static function normalizeDate(mixed $value): string
    {
        $value = self::normalizeText($value);

        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches)) {
            return '';
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])
            ? $value
            : '';
    }

    /**
     * @template TEnum of BackedEnum
     *
     * @param  class-string<TEnum>  $enumClass
     * @return TEnum|null
     */
    private static function normalizeEnum(mixed $value, string $enumClass): ?BackedEnum
    {
        $value = self::normalizeText($value);

        return $value === '' ? null : $enumClass::tryFrom($value);
    }

    private static function normalizeSort(
        ?ProductIndexSortField $field,
        ?ProductIndexSortDirection $direction,
    ): ?ProductIndexSort {
        if ($field === null || $field === ProductIndexSortField::RandomOrder) {
            return null;
        }

        return new ProductIndexSort(
            $field,
            $direction ?? ProductIndexSortDirection::Desc,
        );
    }

    private static function normalizeRandomOrderSeed(mixed $value): ?int
    {
        $validator = Validator::make(
            ['random_order_seed' => $value],
            ['random_order_seed' => ['required', 'integer', 'between:1,2147483647']],
        );

        return $validator->passes() ? (int) $value : null;
    }
}
