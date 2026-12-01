<?php

namespace App\Livewire;

use App\Enums\DlsiteLanguage;
use App\Enums\ProductField;
use App\Enums\ProductIndexSortDirection;
use App\Enums\ProductIndexSortField;
use App\Enums\ProductIndexTagMatch;
use App\Enums\ProductProgress;
use App\Enums\ProductScore;
use App\Enums\RatingScale;
use App\Models\GenreGroup;
use App\Models\Option;
use App\Models\Product;
use App\Support\ContentTerminology;
use App\Support\ProductFieldLayout;
use App\Support\ProductIndexFilters;
use App\Support\ProductIndexResults;
use App\Support\ProductIndexRowBuilder;
use App\Support\ProductIndexSettings;
use App\Support\TagColor;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Json;
use Livewire\Component;
use Livewire\WithPagination;

class ProductIndex extends Component
{
    use WithPagination;

    public string $search = '';

    public string $title = '';

    public string $notes = '';

    public string $genre = '';

    public string $series = '';

    public string $product_format = '';

    public string $circle = '';

    public string $publisher = '';

    public string $brand = '';

    public string $maker_names = '';

    public string $scenario = '';

    public string $voice_actor = '';

    public string $illustration = '';

    public string $author = '';

    public string $description = '';

    public string $description_localized = '';

    public string $tags = '';

    public string $tag_match = '';

    public string $age_category = '';

    public string $site_id = '';

    public string $progress = '';

    public string $score = '';

    public string $dlsite_rating = '';

    public string $dlsite_rating_count = '';

    public string $priority = '';

    public string $num_re_listen_times = '';

    public string $re_listen_value = '';

    public string $start_date_from = '';

    public string $start_date_to = '';

    public string $end_date_from = '';

    public string $end_date_to = '';

    public string $announce_date_from = '';

    public string $announce_date_to = '';

    public string $created_at_from = '';

    public string $created_at_to = '';

    public string $updated_at_from = '';

    public string $updated_at_to = '';

    public string $sort_first_field = '';

    public string $sort_first_direction = '';

    public string $sort_second_field = '';

    public string $sort_second_direction = '';

    public string $random_order_seed = '';

    public string $searchInput = '';

    protected function queryString(): array
    {
        $queryString = array_fill_keys(ProductIndexFilters::INPUT_KEYS, []);
        $queryString['random_order_seed'] = ['except' => ''];

        return $queryString;
    }

    #[Computed]
    public function indexSettings(): ProductIndexSettings
    {
        return Option::productIndexSettings();
    }

    /**
     * @var array<string, string>
     */
    public array $draft = [];

    public function mount(): void
    {
        $this->fill(
            ProductIndexFilters::fromQuery($this->only(ProductIndexFilters::INPUT_KEYS))->toInput()
        );
        $this->normalizeLanguageDependentFilterState();
        $this->searchInput = $this->search;
        $this->syncDraftFromCurrent();
    }

    public function render(): View
    {
        $productIndexResults = app(ProductIndexResults::class);

        $this->normalizeLanguageDependentFilterState();
        $filters = $this->currentFilters();
        $filterQuery = $filters->toQuery();
        $settings = $this->indexSettings;
        $metadataLanguage = DlsiteLanguage::from($settings->metadataLanguage);

        $hydratedIndexFields = $settings->visibleIndexFields;

        if ($settings->dlsiteAgeAppropriateLinksEnabled) {
            $hydratedIndexFields[] = ProductField::AgeCategory->value;
            $hydratedIndexFields = array_values(array_unique($hydratedIndexFields));
        }

        $products = $productIndexResults->getProducts(
            $filters,
            $settings->perPage,
            $hydratedIndexFields,
            $settings->ratingScale,
            $settings->ratingVisualStyle,
            $settings->searchHiddenDescriptionsEnabled,
            $settings->metadataLanguage,
        );

        $isUnlimited = $settings->perPage === Option::INDEX_PER_PAGE_UNLIMITED;

        // Normalize the current page to a collection for grouped lookups and row building.
        $visibleProducts = $products instanceof LengthAwarePaginator
            ? $products->getCollection()
            : $products;

        $visibleProductIds = $visibleProducts->modelKeys();

        $visibleTagBuckets = ProductFieldLayout::visibleIndexTagBuckets($settings->indexFieldLayout);
        $tagsColumnVisible = $visibleTagBuckets['custom'] || $visibleTagBuckets['fetched'];
        $indexTagColorsEnabled = $tagsColumnVisible
            && $visibleProductIds !== []
            && ($settings->tagColorSurfaces[Option::TAG_COLOR_SURFACE_INDEX] ?? false)
            && TagColor::hasAnyConfiguredColors();

        // Load optional table data only when the current column layout can actually show it.
        $productGenres = $tagsColumnVisible
            ? $productIndexResults->loadVisibleGenres(
                $visibleProductIds,
                $settings->indexGroupOrderingEnabled,
                $indexTagColorsEnabled,
                $visibleProductIds !== [] && GenreGroup::query()->hiddenOnIndex()->exists(),
                $visibleTagBuckets,
                $settings->metadataLanguage,
            )
            : collect();

        $productContributors = $productIndexResults->loadContributors(
            $visibleProductIds,
            $settings->visibleIndexFields,
        );
        $productDisplayValues = $productIndexResults->displayValues($visibleProducts, $settings->visibleIndexFields);

        $currentQuery = $this->queryWithCurrentPage($filterQuery, $isUnlimited);
        $tagLinkQuery = $filters->toQueryWithout('genre');
        $imageViewerEnabled = $settings->indexImageViewerEnabled
            && in_array(ProductField::Image->value, $settings->visibleIndexFields, true);
        $productRows = app(ProductIndexRowBuilder::class)->build(
            $visibleProducts,
            $productContributors,
            $settings->visibleIndexFields,
            $settings->dlsiteAgeAppropriateLinksEnabled,
            $currentQuery,
            $settings->ratingScale,
            $settings->ratingVisualStyle,
            $settings->dlsiteAnnounceLinksEnabled,
        );

        $filterOptions = ProductIndexFilters::optionSets(
            $settings->indexSortFieldOptions,
            ProductProgress::visibleOptions($settings->optionalProductStatuses),
        );

        if ($settings->ratingScale === RatingScale::Five) {
            foreach (ProductScore::cases() as $score) {
                $filterOptions['scores'][$score->value] = $settings->ratingScale->scoreLabel($score);
            }
        }

        $terminology = app(ContentTerminology::class);

        return view('livewire.product-index', [
            'products' => $products,
            'productRows' => $productRows,
            'productGenres' => $productGenres,
            'productDisplayValues' => $productDisplayValues,
            'filterOptions' => $filterOptions,
            'optionalProductStatuses' => $settings->optionalProductStatuses,
            'contentOverflow' => $settings->contentOverflow,
            'ratingScale' => $settings->ratingScale,
            'dlsiteRatingLabel' => __('DLsite'),
            'personalRatingLabel' => __('Your'),
            'titleNotesVisible' => $settings->titleNotesVisible,
            'indexColumns' => $settings->indexColumns,
            'filterFields' => $settings->filterFields,
            'metadataLanguage' => $metadataLanguage,
            'filterActive' => $filterQuery !== [],
            'hasCurrentTagFilter' => $filters->genre !== '',
            'progressHeading' => $filters->progressHeading(),
            'allWorksLabel' => $terminology->allWorks(),
            'currentProgressLabel' => $terminology->currentProgress(),
            'plannedProgressLabel' => $terminology->progress(ProductProgress::PlanToListen),
            'activeProgress' => $filters->progress?->value,
            'allProgressQuery' => $filters->toQueryWithout(['progress', 'genre']),
            'isUnlimited' => $isUnlimited,
            'totalProducts' => $products instanceof LengthAwarePaginator ? $products->total() : $products->count(),
            'tagHrefPrefix' => route('index', $tagLinkQuery, false)
                . ($tagLinkQuery === [] ? '?' : '&'),
            'quickAddUrl' => route('products.create', [
                'return_query' => $currentQuery,
            ], false),
            'productFormModalEnabled' => $settings->productFormModalEnabled,
            'productFormModalCompletionAction' => $settings->productFormModalCompletionAction,
            'imageViewerEnabled' => $imageViewerEnabled,
            'sortIcons' => $this->sortIcons($filters),
        ]);
    }

    /**
     * @return list<string>
     */
    #[Json]
    public function workImages(string $productId): array
    {
        abort_unless(Option::indexImageViewerEnabled(), 404);

        $product = Product::query()->findOrFail($productId, [
            'id',
            'work_image',
            'sample_images',
        ]);

        return array_map(
            fn(string $path): string => asset(Product::versionedImagePath($path)),
            array_values(array_filter([
                $product->work_image,
                ...($product->sample_images ?? []),
            ], fn(?string $path): bool => filled($path))),
        );
    }

    public function applyFilters(): void
    {
        $draft = array_merge($this->draft, [
            'search' => $this->search,
            'genre' => $this->genre,
        ]);

        if (($draft['sort_first_field'] ?? '') === ProductIndexSortField::RandomOrder->value) {
            $draft['random_order_seed'] = (string) ProductIndexFilters::newRandomOrderSeed(
                $this->currentFilters()->randomOrderSeed,
            );
        } else {
            $draft['random_order_seed'] = '';
        }

        $this->fill(ProductIndexFilters::fromQuery($draft)->toInput());
        $this->searchInput = $this->search;
        $this->syncDraftFromCurrent();
        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset(ProductIndexFilters::INPUT_KEYS);
        $this->searchInput = '';
        $this->syncDraftFromCurrent();
        $this->resetPage();
    }

    public function applySearch(): void
    {
        $this->search = trim($this->searchInput);
        $this->syncDraftFromCurrent();
        $this->resetPage();
    }

    public function sortByHeader(string $field): void
    {
        $sortField = ProductIndexSortField::tryFrom($field);

        if ($sortField === null || $sortField === ProductIndexSortField::RandomOrder) {
            return;
        }

        if ($this->sort_first_field === $field) {
            $this->sort_first_direction = $this->sort_first_direction === ProductIndexSortDirection::Asc->value
                ? ProductIndexSortDirection::Desc->value
                : ProductIndexSortDirection::Asc->value;
        } else {
            $this->sort_first_field = $field;
            $this->sort_first_direction = ProductIndexSortDirection::Desc->value;
        }

        $this->sort_second_field = '';
        $this->sort_second_direction = '';
        $this->random_order_seed = '';
        $this->syncDraftFromCurrent();
        $this->resetPage();
    }

    /**
     * @return array<string, string>
     */
    private function sortIcons(ProductIndexFilters $filters): array
    {
        $icons = [];

        foreach (ProductIndexSortField::cases() as $field) {
            $icons[$field->value] = $filters->primarySort?->field === $field
                ? ($filters->primarySort->direction === ProductIndexSortDirection::Asc ? '↑' : '↓')
                : '⇅';
        }

        return $icons;
    }

    /**
     * @return array<string, string>
     */
    private function queryWithCurrentPage(array $query, bool $isUnlimited): array
    {
        if (! $isUnlimited) {
            $page = $this->getPage();

            if ($page > 1) {
                $query['page'] = (string) $page;
            }
        }

        return $query;
    }

    private function syncDraftFromCurrent(): void
    {
        $draft = $this->currentFilters()->toInput();

        $draft['tag_match'] = $draft['tag_match'] !== ''
            ? $draft['tag_match']
            : ProductIndexTagMatch::All->value;
        $draft['sort_first_direction'] = $draft['sort_first_direction'] !== ''
            ? $draft['sort_first_direction']
            : ProductIndexSortDirection::Desc->value;
        $draft['sort_second_direction'] = $draft['sort_second_direction'] !== ''
            ? $draft['sort_second_direction']
            : ProductIndexSortDirection::Desc->value;

        $this->draft = $draft;
    }

    private function currentFilters(): ProductIndexFilters
    {
        $query = $this->only(ProductIndexFilters::INPUT_KEYS);

        if ($this->indexSettings->metadataLanguage === DlsiteLanguage::Japanese->value) {
            $query['description_localized'] = '';
        }

        return ProductIndexFilters::fromQuery($query);
    }

    private function normalizeLanguageDependentFilterState(): void
    {
        if ($this->indexSettings->metadataLanguage !== DlsiteLanguage::Japanese->value) {
            return;
        }

        $this->description_localized = '';
        if (array_key_exists('description_localized', $this->draft)) {
            $this->draft['description_localized'] = '';
        }
    }
}
