<?php

namespace App\Support;

use App\Enums\ProductIndexSortField;
use App\Enums\RatingScale;
use App\Models\Option;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Uri;

final readonly class ReturnTarget
{
    public function __construct(
        public array $query = [],
        public ?string $fragment = null,
    ) {}

    public static function fromRequest(Request $request, ?string $defaultFragment = null): self
    {
        return new self(
            query: self::normalizeQuery($request->input('return_query', [])),
            fragment: self::normalizeFragment($request->input('return_fragment', $defaultFragment)),
        );
    }

    public function withIndexProgress(?string $progress): self
    {
        $query = $this->queryWithoutPage();

        unset($query['progress']);

        if (filled($progress)) {
            $query['progress'] = $progress;
        }

        return new self(
            query: self::normalizeQuery($query),
            fragment: $this->fragment,
        );
    }

    public function forProduct(
        Product $product,
        ?ProductIndexResults $results = null,
        int|string|null $perPage = null,
        bool $visibilityMayHaveChanged = true,
    ): self {
        $results ??= app(ProductIndexResults::class);
        $query = $this->queryWithoutPage();
        [$perPage, $descriptionSearchColumns, $searchTags, $ratingScale, $metadataLanguage] = $this->indexPaginationAndSearchPolicy($results, $query, $perPage);
        $savedPage = self::normalizePage($this->query['page'] ?? null) ?? 1;
        $filters = ProductIndexFilters::fromQuery($query);
        $query = $filters->toQuery();
        $paginatedRandomOrder = $filters->randomOrderSeed !== null && $perPage !== Option::INDEX_PER_PAGE_UNLIMITED;
        $page = null;

        if ($paginatedRandomOrder) {
            $page = $results->pageForProduct($filters, $product, $perPage, $ratingScale, $descriptionSearchColumns, $searchTags, $metadataLanguage);
        } elseif ($results->pageContainsProduct($filters, $product, $perPage, $savedPage, $ratingScale, $descriptionSearchColumns, $searchTags, $metadataLanguage)) {
            $page = $perPage === Option::INDEX_PER_PAGE_UNLIMITED ? 1 : $savedPage;
        } elseif (! $visibilityMayHaveChanged) {
            $page = $results->pageForProduct($filters, $product, $perPage, $ratingScale, $descriptionSearchColumns, $searchTags, $metadataLanguage);
        }

        if ($page === null) {
            $visibleQuery = $this->queryForVisibleProduct($product, $results, $ratingScale, $descriptionSearchColumns, $searchTags, $metadataLanguage);
            if (! $paginatedRandomOrder || $visibleQuery !== $query) {
                $page = $results->pageForProduct(
                    ProductIndexFilters::fromQuery($visibleQuery),
                    $product,
                    $perPage,
                    $ratingScale,
                    $descriptionSearchColumns,
                    $searchTags,
                    $metadataLanguage,
                );
            }
            $query = $visibleQuery;
        }

        if ($page !== null && $page > 1) {
            $query['page'] = (string) $page;
        }

        return new self(
            query: $query,
            fragment: (string) $product->getKey(),
        );
    }

    public function afterDeleting(
        ?ProductIndexResults $results = null,
        int|string|null $perPage = null,
    ): self {
        $results ??= app(ProductIndexResults::class);
        $savedPage = self::normalizePage($this->query['page'] ?? null);
        $query = $this->queryWithoutPage();

        if ($savedPage === null) {
            return new self(query: $query);
        }

        [$perPage, $descriptionSearchColumns, $searchTags, $ratingScale, $metadataLanguage] = $this->indexPaginationAndSearchPolicy($results, $query, $perPage);

        if ($perPage === Option::INDEX_PER_PAGE_UNLIMITED) {
            return new self(query: $query);
        }

        $lastPage = $results->lastPage(ProductIndexFilters::fromQuery($query), $perPage, $ratingScale, $descriptionSearchColumns, $searchTags, $metadataLanguage);
        $page = min($savedPage, $lastPage ?? 1);

        if ($page > 1) {
            $query['page'] = (string) $page;
        }

        return new self(query: $query);
    }

    public function toUrl(): string
    {
        $uri = Uri::route('index', $this->query, false);

        if ($this->fragment !== null) {
            $uri = $uri->withFragment($this->fragment);
        }

        return $uri->value();
    }

    private static function normalizeQuery(mixed $query): array
    {
        if (! is_array($query)) {
            return [];
        }

        $normalizedQuery = ProductIndexFilters::fromQuery($query)->toQuery();
        $page = self::normalizePage($query['page'] ?? null);

        if ($page !== null && $page > 1) {
            $normalizedQuery['page'] = (string) $page;
        }

        return $normalizedQuery;
    }

    private static function normalizeFragment(mixed $fragment): ?string
    {
        if (! is_scalar($fragment)) {
            return null;
        }

        $fragment = trim((string) $fragment);

        return blank($fragment) ? null : $fragment;
    }

    private static function normalizePage(mixed $value): ?int
    {
        $page = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        return $page === false ? null : $page;
    }

    private function queryWithoutPage(): array
    {
        return Arr::except($this->query, 'page');
    }

    /**
     * @return array{0: int|string, 1: list<string>, 2: bool, 3: RatingScale, 4: ?string}
     */
    private function indexPaginationAndSearchPolicy(
        ProductIndexResults $results,
        array $query,
        int|string|null $perPage,
    ): array {
        $hasSearch = filled($query['search'] ?? null);

        if ($perPage !== null && ! $hasSearch) {
            return [
                $perPage,
                [],
                true,
                self::queryUsesDLSiteRating($query) ? Option::ratingScale() : RatingScale::Ten,
                self::queryUsesMetadataLanguage($query)
                    ? Option::effectiveDlsiteMetadataLanguage()->value
                    : null,
            ];
        }

        $settings = Option::productIndexSettings();

        return [
            $perPage ?? $settings->perPage,
            $hasSearch
                ? $results->descriptionSearchColumns(
                    $settings->visibleIndexFields,
                    $settings->searchHiddenDescriptionsEnabled,
                    $settings->metadataLanguage,
                )
                : [],
            ! $hasSearch || in_array('tags', $settings->visibleIndexFields, true),
            $settings->ratingScale,
            $settings->metadataLanguage,
        ];
    }

    private static function queryUsesDLSiteRating(array $query): bool
    {
        return filled($query['dlsite_rating'] ?? null)
            || ($query['sort_first_field'] ?? null) === ProductIndexSortField::DLSiteRating->value
            || ($query['sort_second_field'] ?? null) === ProductIndexSortField::DLSiteRating->value;
    }

    private static function queryUsesMetadataLanguage(array $query): bool
    {
        return filled($query['genre'] ?? null)
            || filled($query['title'] ?? null)
            || filled($query['description_localized'] ?? null)
            || filled($query['tags'] ?? null);
    }

    private function queryForVisibleProduct(
        Product $product,
        ProductIndexResults $results,
        RatingScale $ratingScale,
        array $descriptionSearchColumns,
        bool $searchTags,
        ?string $metadataLanguage,
    ): array {
        $query = $this->queryWithoutPage();
        $filters = ProductIndexFilters::fromQuery($query);
        $activeFilterGroups = Arr::where(
            ProductIndexFilters::VISIBILITY_FILTER_GROUPS,
            fn(array $filterGroup): bool => Arr::hasAny($query, $filterGroup),
        );

        if (
            $activeFilterGroups === []
            || $results->containsProduct($filters, $product, $ratingScale, $descriptionSearchColumns, $searchTags, $metadataLanguage)
        ) {
            return $filters->toQuery();
        }

        if (count($activeFilterGroups) === 1) {
            return ProductIndexFilters::fromQuery(
                Arr::except($query, Arr::first($activeFilterGroups))
            )->toQuery();
        }

        foreach ($activeFilterGroups as $filterGroup) {
            $groupQuery = Arr::only($query, $filterGroup);

            if (! $results->containsProduct(ProductIndexFilters::fromQuery($groupQuery), $product, $ratingScale, $descriptionSearchColumns, $searchTags, $metadataLanguage)) {
                $query = Arr::except($query, $filterGroup);
            }
        }

        return ProductIndexFilters::fromQuery($query)->toQuery();
    }
}
