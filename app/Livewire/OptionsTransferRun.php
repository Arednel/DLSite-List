<?php

namespace App\Livewire;

use App\Enums\DlsiteLanguage;
use App\Enums\LibraryImportDecision;
use App\Enums\LibraryImportItemStatus;
use App\Enums\LibraryTransferAction;
use App\Enums\LibraryTransferDirection;
use App\Enums\LibraryTransferPartStatus;
use App\Enums\LibraryTransferRunStatus;
use App\Models\Genre;
use App\Models\LibraryImportItem;
use App\Models\LibraryTransferRun;
use App\Models\Option;
use App\Support\DLSite\DLSiteRating;
use App\Support\Transfers\ImportReview;
use App\Support\Transfers\ImportValue;
use App\Support\LocalizedMetadataField;
use App\Support\Transfers\LibraryTransferService;
use App\Support\Transfers\TransferMessage;
use App\Support\Transfers\TransferArchive;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;
use RuntimeException;
use Throwable;

class OptionsTransferRun extends Component
{
    use WithPagination;

    private const REVIEW_PAGE_SIZE = 100;

    #[Locked]
    public int $runId;

    #[Locked]
    public ?string $confirmation = null;

    #[Locked]
    public ?string $confirmationSection = null;

    #[Locked]
    public ?string $confirmationCategory = null;

    /** @var array{section: string, category: string}|null */
    #[Locked]
    public ?array $pendingTabAdvance = null;

    public string $section = 'works';

    public string $category = 'new_works';

    #[Locked]
    public string $newWorkCategory = 'titles';

    #[Locked]
    public string $displayedStatus;

    #[Locked]
    public string $initialLocale;

    private LibraryTransferService $transferService;

    public function boot(LibraryTransferService $transferService): void
    {
        $this->transferService = $transferService;
    }

    public function mount(LibraryTransferRun $run): void
    {
        $this->runId = $run->id;
        $this->displayedStatus = $run->status->value;
        $this->initialLocale = Option::uiLanguage()->value;
        $first = $run->items()->orderBy('id')->toBase()->first(['section', 'category']);
        if ($first) {
            $this->section = $first->section;
            $this->category = $first->category;
        }
    }

    #[Computed]
    public function run(): LibraryTransferRun
    {
        return LibraryTransferRun::findOrFail($this->runId);
    }

    public function tab(string $section, string $category): void
    {
        abort_unless(in_array($category, ImportReview::CATEGORIES[$section] ?? [], true), 422);
        $this->section = $section;
        $this->category = $category;
        $this->resetPage();
        unset($this->reviewData);
        $this->scrollToActiveReviewTab();
    }

    /** @return array<string, array{label: string, section: string, categories: list<string>}> */
    private function mainTabs(): array
    {
        return [
            'new_works' => [
                'label' => __('New works'),
                'section' => 'works',
                'categories' => ['new_works'],
            ],
            'works' => [
                'label' => __('Works'),
                'section' => 'works',
                'categories' => ImportReview::WORK_DETAIL_CATEGORIES,
            ],
            'tag-library' => [
                'label' => __('Tag Library'),
                'section' => 'tag-library',
                'categories' => ImportReview::CATEGORIES['tag-library'],
            ],
            'options' => [
                'label' => __('Options'),
                'section' => 'options',
                'categories' => ImportReview::CATEGORIES['options'],
            ],
            'user_css' => [
                'label' => __('Custom CSS style'),
                'section' => 'user_css',
                'categories' => ImportReview::CATEGORIES['user_css'],
            ],
        ];
    }

    private function activeMainTabKey(): string
    {
        return $this->section === 'works' && $this->category === 'new_works'
            ? 'new_works'
            : $this->section;
    }

    public function mainTab(string $mainTab): void
    {
        if ($mainTab === 'new_works') {
            $this->tab('works', 'new_works');

            return;
        }

        $tab = $this->mainTabs()[$mainTab] ?? null;
        abort_unless($tab !== null, 422);

        $available = $this->run->items()
            ->where('section', $tab['section'])
            ->whereIn('category', $tab['categories'])
            ->toBase()
            ->distinct()
            ->pluck('category')
            ->flip();
        foreach ($tab['categories'] as $category) {
            if ($available->has($category)) {
                $this->tab($tab['section'], $category);

                return;
            }
        }
    }

    public function pollProgress(): void
    {
        $this->clearComputedState();
        $run = $this->run;
        if ($run->direction === LibraryTransferDirection::Import) {
            $this->dispatch('transfer-status', runId: $run->id, status: $run->status->value, accepting: $run->acceptsNewParts());
        }
        if ($this->displayedStatus !== $run->status->value) {
            $this->displayedStatus = $run->status->value;
            $this->dispatch('transfer-status-changed')->self();
        }
    }

    #[On('transfer-status-changed')]
    public function refreshAfterStatusChange(): void
    {
        // Receiving the self-dispatched event rerenders the outer component after island status changes.
    }

    #[Computed]
    public function progressPolling(): bool
    {
        $run = $this->run;

        return $run->busy() || ($run->acceptsNewParts() && $run->parts()->awaitingInspection()->exists());
    }

    #[Computed]
    public function progressData(): array
    {
        $run = $this->run;
        if ($run->direction === LibraryTransferDirection::Export && in_array('works', $run->settings['scopes'] ?? [], true)) {
            $workEntries = $run->entries()->where('section', 'works')->whereNotNull('logical_key');
            $planned = (clone $workEntries)->distinct()->count('logical_key');
            $planning = in_array($run->status, [LibraryTransferRunStatus::Queued, LibraryTransferRunStatus::Planning], true);
            $total = $planning ? count($run->settings['product_ids'] ?? []) : $planned;
            $processed = 0;

            if ($run->status === LibraryTransferRunStatus::Ready) {
                $processed = $planned;
            } elseif (! $planning) {
                $incomplete = $run->entries()
                    ->select('logical_key')
                    ->whereNotNull('logical_key')
                    ->where(fn($query) => $query->whereNull('library_transfer_part_id')
                        ->orWhereRelation('part', 'status', '<>', LibraryTransferPartStatus::Ready))
                    ->toBase();
                $processed = (clone $workEntries)
                    ->whereRelation('part', 'status', LibraryTransferPartStatus::Ready)
                    ->whereNotIn('logical_key', $incomplete)
                    ->distinct()
                    ->count('logical_key');
            }

            return [
                'processed' => $processed,
                'total' => $total,
                'description' => trans_choice(
                    ':processed of :total work exported|:processed of :total works exported',
                    $total,
                    compact('processed', 'total'),
                ),
            ];
        }

        $description = $run->stage ?? 'Waiting for queue worker';
        if ($run->direction === LibraryTransferDirection::Import && $run->acceptsNewParts()) {
            $pendingPart = $run->parts()->awaitingInspection()->orderBy('id')->toBase()->first(['kind', 'number']);
            $description = $pendingPart
                ? "Validating {$pendingPart->kind} part {$pendingPart->number}"
                : 'Waiting for ZIP files';
        }

        return [
            'processed' => $run->processed,
            'total' => $run->total,
            'description' => TransferMessage::stage($description),
        ];
    }

    /** @return list<string> */
    #[Computed]
    public function displayWarnings(): array
    {
        return collect($this->run->warnings ?? [])
            ->filter(fn($warning): bool => is_string($warning) && $warning !== '')
            ->map(fn(string $warning): string => TransferMessage::diagnostic($warning))
            ->values()
            ->all();
    }

    #[Computed]
    public function progressPercent(): int
    {
        $progress = $this->progressData;

        return $progress['total'] > 0
            ? min(100, max(0, (int) round(($progress['processed'] / $progress['total']) * 100)))
            : 0;
    }

    public function newWorkTab(string $category): void
    {
        abort_unless(in_array($category, ImportReview::WORK_DETAIL_CATEGORIES, true), 422);
        $this->newWorkCategory = $category;
        $this->resetPage();
        unset($this->reviewData);
        $this->scrollToActiveReviewTab();
    }

    public function decide(int $id, string $decision, ImportReview $review): void
    {
        $choice = $decision === 'inherit' ? null : LibraryImportDecision::tryFrom($decision);
        abort_unless($decision === 'inherit' || $choice !== null, 422);

        $this->updateChoices(fn() => $review->setItemDecision($this->runId, $id, $choice));
    }

    public function decideMany(ImportReview $review, string $decision, bool $all = false): void
    {
        $choice = LibraryImportDecision::tryFrom($decision);
        abort_unless($choice !== null, 422);
        abort_unless(in_array($this->category, ImportReview::CATEGORIES[$this->section] ?? [], true), 422);

        $this->updateChoices(fn() => $review->setDefaultDecision(
            $this->runId,
            $choice,
            $all ? null : $this->section,
            $all ? null : $this->category,
        ));
    }

    private function updateChoices(Closure $callback): void
    {
        try {
            $callback();
            unset($this->run, $this->reviewData);
        } catch (LockTimeoutException | RuntimeException $exception) {
            $this->addError('transfer', TransferMessage::diagnostic($exception->getMessage() ?: 'transfer.busy'));
        }
    }

    public function ask(string $action, bool $all = false): void
    {
        $choice = LibraryTransferAction::tryFrom($action);
        abort_unless($choice !== null, 422);
        $this->confirmation = $choice->value;
        $this->confirmationSection = $choice === LibraryTransferAction::Apply && ! $all ? $this->section : null;
        $this->confirmationCategory = $choice === LibraryTransferAction::Apply && ! $all ? $this->category : null;
    }

    public function cancelConfirmation(): void
    {
        $this->confirmation = null;
        $this->confirmationSection = null;
        $this->confirmationCategory = null;
    }

    public function confirm(LibraryTransferService $service): void
    {
        if ($this->confirmation === null) {
            return;
        }
        $action = LibraryTransferAction::from($this->confirmation);
        $section = $this->confirmationSection;
        $category = $this->confirmationCategory;
        $this->confirmation = null;
        try {
            $service->action($this->run, $action, $section, $category);
            $this->pendingTabAdvance = $action === LibraryTransferAction::Apply && $section !== null && $category !== null
                ? compact('section', 'category')
                : null;
            $this->confirmationSection = null;
            $this->confirmationCategory = null;
            $this->clearComputedState();
            if ($action === LibraryTransferAction::Cancel) {
                $this->dispatch('transfer-cancelled', runId: $this->runId);
            }
            if ($action === LibraryTransferAction::Cleanup) {
                $this->redirectRoute('options.index', ['tab' => 'transfers']);
            }
        } catch (Throwable $exception) {
            $this->addError('transfer', TransferMessage::diagnostic($exception->getMessage() ?: 'transfer.busy'));
        }
    }

    private function clearComputedState(): void
    {
        unset(
            $this->run,
            $this->progressPolling,
            $this->progressData,
            $this->displayWarnings,
            $this->progressPercent,
            $this->partData,
            $this->reviewData,
        );
    }

    public function resetConfirmDelaySeconds(): int
    {
        return 0;
    }

    #[Computed]
    public function reviewData(): ?array
    {
        $run = $this->run;
        if (! $run->reviewVisible()) {
            return null;
        }
        if ($this->pendingTabAdvance !== null) {
            $this->advanceAfterAppliedTab(
                $run,
                $this->pendingTabAdvance['section'],
                $this->pendingTabAdvance['category'],
            );
            $this->pendingTabAdvance = null;
        }

        $categories = ImportReview::CATEGORIES;
        $counts = $run->items()
            ->selectRaw('section, category, count(*) as total')
            ->groupBy('section', 'category')
            ->toBase()
            ->get()
            ->keyBy(fn(object $row): string => $row->section . '.' . $row->category);
        if ($counts->isNotEmpty() && ! isset($counts[$this->section . '.' . $this->category])) {
            $mainTabs = $this->mainTabs();
            $mainTabOrder = array_values(array_unique([$this->activeMainTabKey(), ...array_keys($mainTabs)]));
            foreach ($mainTabOrder as $mainTab) {
                foreach ($mainTabs[$mainTab]['categories'] ?? [] as $category) {
                    $section = $mainTabs[$mainTab]['section'] ?? null;
                    if ($section !== null && isset($counts[$section . '.' . $category])) {
                        $this->section = $section;
                        $this->category = $category;
                        break 2;
                    }
                }
            }
            $this->resetPage();
        }
        $itemQuery = $run->items()->forSectionCategory($this->section, $this->category);
        if ($this->category === 'new_works') {
            $paths = ImportValue::newWorkJsonPaths($this->newWorkCategory);
            $itemQuery->where(function ($query) use ($paths): void {
                foreach ($paths as $path) {
                    $query->orWhereJsonContainsKey($path);
                }
                if ($this->newWorkCategory === 'titles') {
                    $query->orWhereNotNull('error');
                }
            });
        }
        $groupLocalizedItems = $this->section === 'works'
            && in_array($this->category, ['titles', 'descriptions', 'tags'], true);
        $columns = ['id', 'library_transfer_run_id', 'section', 'category', 'entity_key', 'status', 'decision', 'decision_override', 'metadata', 'error', 'baseline_preview', 'incoming_preview', 'collection'];

        if ($groupLocalizedItems) {
            $pagination = (clone $itemQuery)
                ->distinct('entity_key')
                ->orderBy('entity_key')
                ->paginate(self::REVIEW_PAGE_SIZE, ['entity_key']);
            $entityKeys = $pagination->getCollection()->pluck('entity_key')->all();
            $items = $entityKeys === []
                ? collect()
                : (clone $itemQuery)
                ->whereIn('entity_key', $entityKeys)
                ->orderBy('entity_key')
                ->orderBy('id')
                ->get($columns);
        } else {
            $pagination = $itemQuery->orderByDesc('collection')->orderBy('id')
                ->paginate(self::REVIEW_PAGE_SIZE, $columns);
            $items = $pagination->getCollection();
        }
        $itemLabels = $groupLocalizedItems
            ? []
            : $items
            ->mapWithKeys(fn(LibraryImportItem $item): array => [$item->id => $this->reviewItemLabel($item)])
            ->all();
        $labels = collect(array_keys($categories))
            ->merge(collect($categories)->flatten())
            ->merge($items->map(fn(LibraryImportItem $item): mixed => $item->metadata['field'] ?? null))
            ->filter(fn($key): bool => is_string($key) && $key !== '')
            ->unique()
            ->mapWithKeys(fn(string $key): array => [$key => ImportValue::label($key)])
            ->all();
        $newWorkChanges = $this->category === 'new_works'
            ? $items
            ->mapWithKeys(function (LibraryImportItem $item): array {
                $changes = array_map(
                    fn(array $change): array => [
                        ...$change,
                        'preview' => $this->prepareReviewPreview($change['preview'], $change['key']),
                    ],
                    ImportValue::newWorkChanges($item, $this->newWorkCategory),
                );

                return [$item->id => $changes];
            })
            ->all()
            : [];
        $previews = $this->category === 'new_works'
            ? []
            : $items
            ->mapWithKeys(function (LibraryImportItem $item): array {
                $field = $item->category === 'dlsite_rating'
                    ? 'dlsite_rating'
                    : ($item->metadata['field'] ?? $item->entity_key);

                return [
                    $item->id => [
                        'Current' => $this->prepareReviewPreview($item->baseline_preview, $field),
                        'Imported' => $this->prepareReviewPreview($item->incoming_preview, $field),
                    ],
                ];
            })
            ->all();

        $reviewGroups = $groupLocalizedItems
            ? $this->localizedReviewGroups($items, $previews)
            : [];

        $newWorkCounts = $this->category === 'new_works'
            ? $this->newWorkCategoryCounts($run, ImportReview::WORK_DETAIL_CATEGORIES)
            : [];
        $decisionOptions = ['ignore' => 'Ignore', 'overwrite' => 'Overwrite', 'merge' => 'Merge'];
        $decisionLoading = [
            'ignore' => 'Setting all review choices to Ignore...',
            'overwrite' => 'Setting all review choices to Overwrite...',
            'merge' => 'Setting all review choices to Merge...',
        ];
        $decisionHelp = [
            'ignore' => __('Ignore keeps current library data and skips the imported changes.'),
            'overwrite' => __('Overwrite replaces values included in the archive. For Options, absent keys reset to defaults. For group lists, groups absent from the archive are deleted while their tags and work attachments remain.'),
            'merge' => __('Merge fills empty work fields and adds imported tags, contributors, and images without removing existing ones. For Options, keys absent from the archive keep their current values. Custom CSS is ignored because it cannot be merged.'),
        ];
        $mainTabs = $this->mainTabs();
        $availableMainTabs = collect($mainTabs)
            ->filter(fn(array $tab): bool => collect($tab['categories'])
                ->contains(fn(string $category): bool => isset($counts[$tab['section'] . '.' . $category])))
            ->keys()
            ->all();

        return compact('counts', 'items', 'pagination', 'itemLabels', 'labels', 'newWorkChanges', 'newWorkCounts', 'previews', 'reviewGroups', 'decisionOptions', 'decisionLoading', 'decisionHelp') + [
            'section' => $this->section,
            'category' => $this->category,
            'tabDecisionOptions' => match ($this->category) {
                'new_works' => ['ignore' => 'Ignore', 'merge' => 'Add'],
                'user_css' => ['ignore' => 'Ignore', 'overwrite' => 'Overwrite'],
                default => $decisionOptions,
            },
            'availableMainTabs' => $availableMainTabs,
        ];
    }

    /**
     * @param  Collection<int, LibraryImportItem>  $items
     * @param  array<int, array<string, array{value: mixed, image: bool, truncated: bool}>>  $previews
     * @return list<array<string, mixed>>
     */
    private function localizedReviewGroups(Collection $items, array $previews): array
    {
        return $items
            ->groupBy('entity_key')
            ->map(function (Collection $productItems, string $entityKey) use ($previews): array {
                $japanese = null;
                $localized = [];

                foreach ($productItems as $item) {
                    $language = $this->reviewItemLanguage($item);
                    if ($language === null) {
                        continue;
                    }

                    $row = [
                        'item_id' => $item->getKey(),
                        'warning' => $item->displayWarning(),
                        'pending' => $item->status->isPending(),
                        'decision_override' => $item->decision_override,
                        'decision' => $item->decision->value,
                        'locale' => $language->value,
                        'language_label' => $language->label(),
                        'field_label' => match ($item->category) {
                            'titles' => $language->titleLabel(),
                            'descriptions' => $language->descriptionLabel(),
                            default => $language->label(),
                        },
                        'previews' => $previews[$item->id] ?? [],
                        'added' => [],
                        'current_only' => [],
                    ];

                    if ($item->category === 'tags') {
                        $current = is_array($item->baseline_preview['value'] ?? null)
                            ? $item->baseline_preview['value']
                            : [];
                        $incoming = is_array($item->incoming_preview['value'] ?? null)
                            ? $item->incoming_preview['value']
                            : [];
                        $index = static fn(array $tags): Collection => collect($tags)
                            ->filter(fn(mixed $tag): bool => is_array($tag))
                            ->mapWithKeys(function (array $tag): array {
                                $key = Genre::titleKey((string) ($tag['value'] ?? ''));

                                return $key === '' ? [] : [$key => $tag];
                            });
                        $currentByKey = $index($current);
                        $incomingByKey = $index($incoming);
                        $row['added'] = $incomingByKey->diffKeys($currentByKey)->values()->all();
                        $row['current_only'] = $currentByKey->diffKeys($incomingByKey)->values()->all();
                    }

                    if ($language === DlsiteLanguage::Japanese) {
                        $japanese = $row;
                    } else {
                        $localized[$language->value] = $row;
                    }
                }

                return [
                    'entity_key' => $entityKey,
                    'title' => $productItems->first()?->metadata['title'] ?? '',
                    'japanese' => $japanese,
                    'localized' => DlsiteLanguage::orderedRows($localized),
                    'localized_label' => match ($this->category) {
                        'titles' => __('Localized titles'),
                        'descriptions' => __('Localized descriptions'),
                        default => __('Localized tags'),
                    },
                ];
            })
            ->values()
            ->all();
    }

    private function reviewItemLanguage(LibraryImportItem $item): ?DlsiteLanguage
    {
        if ($item->category === 'tags') {
            $bucket = $item->metadata['bucket'] ?? null;

            return is_string($bucket) ? DlsiteLanguage::tryFrom($bucket) : null;
        }

        $field = $item->metadata['field'] ?? null;
        if (! is_string($field)) {
            return null;
        }

        return LocalizedMetadataField::parse($field)['language'] ?? null;
    }

    /**
     * @param  array{value: mixed, image: bool, truncated: bool}  $preview
     * @return array{value: mixed, image: bool, truncated: bool}
     */
    private function prepareReviewPreview(array $preview, string $field): array
    {
        $value = $preview['value'] ?? null;

        if ($field === 'dlsite_rating_count' && is_numeric($value)) {
            $preview['value'] = DLSiteRating::displayVoteCount((int) $value);

            return $preview;
        }

        if ($field !== 'dlsite_rating' || ! is_array($value) || ! array_key_exists('dlsite_rating_count', $value)) {
            return $preview;
        }

        $count = $value['dlsite_rating_count'];
        unset($value['dlsite_rating_count']);
        $value['Vote count'] = is_numeric($count)
            ? DLSiteRating::displayVoteCount((int) $count)
            : $count;
        $preview['value'] = $value;

        return $preview;
    }

    private function reviewItemLabel(LibraryImportItem $item): string
    {
        // Only application-owned labels are translated. Entity, user-entered, and fetched data stay verbatim.
        if ($item->section === 'tag-library' && $item->category === 'groups' && $item->collection) {
            return __('Group order and missing groups');
        }

        if ($item->section === 'options') {
            return ImportValue::label($item->entity_key);
        }

        if ($item->section === 'user_css') {
            return __('Custom CSS style');
        }

        if ($item->section === 'tag-library' && is_string($item->metadata['title'] ?? null)) {
            return $item->metadata['title'];
        }

        return $item->entity_key;
    }

    private function advanceAfterAppliedTab(LibraryTransferRun $run, string $section, string $category): void
    {
        $tabs = [];
        foreach ($this->mainTabs() as $mainTab) {
            foreach ($mainTab['categories'] as $tabCategory) {
                $tabs[] = ['section' => $mainTab['section'], 'category' => $tabCategory];
            }
        }

        $current = array_search(['section' => $section, 'category' => $category], $tabs, true);
        if ($current === false) {
            return;
        }

        $unresolved = $run->items()
            ->whereIn('status', [
                LibraryImportItemStatus::Pending,
                LibraryImportItemStatus::Conflict,
                LibraryImportItemStatus::Failed,
            ])
            ->select(['section', 'category'])
            ->distinct()
            ->toBase()
            ->get()
            ->mapWithKeys(fn(object $item): array => [$item->section . '.' . $item->category => true]);
        $nextTabs = [...array_slice($tabs, $current + 1), ...array_slice($tabs, 0, $current)];
        foreach ($nextTabs as $tab) {
            if ($unresolved->has($tab['section'] . '.' . $tab['category'])) {
                $this->section = $tab['section'];
                $this->category = $tab['category'];
                $this->resetPage();
                $this->scrollToActiveReviewTab();

                return;
            }
        }
    }

    private function activeReviewTabId(): string
    {
        return match (true) {
            $this->category === 'new_works' => 'new-work-tab-' . $this->newWorkCategory,
            in_array($this->section, ['options', 'user_css'], true) => 'transfer-main-tab-' . $this->section,
            default => 'transfer-category-tab-' . $this->section . '-' . $this->category,
        };
    }

    private function scrollToActiveReviewTab(): void
    {
        $this->dispatch('transfer-scroll-tab', targetId: $this->activeReviewTabId());
    }

    /** @param list<string> $categories */
    private function newWorkCategoryCounts(LibraryTransferRun $run, array $categories): array
    {
        $query = $run->items()
            ->where('section', 'works')
            ->where('category', 'new_works')
            ->toBase();
        $grammar = $query->getGrammar();

        $expressions = [];
        $bindings = [];
        foreach ($categories as $category) {
            $conditions = [];
            foreach (ImportValue::newWorkJsonPaths($category) as $path) {
                $segments = array_slice(explode('->', $path), 1);
                $conditions[] = "JSON_CONTAINS_PATH(incoming, 'one', ?) = 1";
                $bindings[] = '$."' . implode('"."', $segments) . '"';
            }
            if ($category === 'titles') {
                $conditions[] = 'error IS NOT NULL';
            }
            $expressions[] = 'SUM(CASE WHEN (' . implode(' OR ', $conditions) . ') THEN 1 ELSE 0 END) AS ' . $grammar->wrap($category);
        }

        $totals = $query->selectRaw(implode(', ', $expressions), $bindings)->first();

        return collect($categories)
            ->mapWithKeys(fn(string $category): array => [$category => (int) ($totals->{$category} ?? 0)])
            ->all();
    }

    #[Computed]
    public function partData(): array
    {
        $run = $this->run;
        $polling = $this->progressPolling;
        $showParts = $run->acceptsNewParts()
            || (! $polling && in_array($run->status, [LibraryTransferRunStatus::AwaitingConfirmation, LibraryTransferRunStatus::Ready, LibraryTransferRunStatus::Failed], true));
        $allParts = ($showParts || $run->status === LibraryTransferRunStatus::AwaitingConfirmation)
            ? $run->parts()
            ->orderBy('kind')
            ->orderBy('number')
            ->toBase()
            ->get(['id', 'kind', 'number', 'filename', 'status', 'bytes', 'error', 'candidate'])
            ->map(static function (object $part): object {
                $part->id = (int) $part->id;
                $part->number = (int) $part->number;
                $part->bytes = (int) $part->bytes;
                $part->status = LibraryTransferPartStatus::from((string) $part->status);
                $part->candidate = is_string($part->candidate) ? json_decode($part->candidate, true) : $part->candidate;

                return $part;
            })
            : collect();
        $partCounts = $allParts
            ->groupBy('kind')
            ->map(fn(Collection $group): object => (object) [
                'total' => $group->count(),
                'bytes' => (int) $group->sum('bytes'),
            ]);
        $expected = [];
        foreach (['data', 'images'] as $kind) {
            $expected[$kind] = $run->settings['parts'][$kind] ?? (int) ($partCounts[$kind]->total ?? 0);
        }
        $totalParts = $showParts ? array_sum($expected) : 0;
        $slots = Collection::times($totalParts, function (int $position) use ($expected, $run): array {
            $index = $position - 1;
            $kind = $index < $expected['data'] ? 'data' : 'images';
            $number = $kind === 'data' ? $position : $position - $expected['data'];

            return [
                'kind' => $kind,
                'number' => $number,
                'filename' => isset($run->settings['manifest']['exported_at'])
                    ? TransferArchive::filename($run->settings['manifest']['exported_at'], $kind, $number, $expected[$kind])
                    : null,
            ];
        });
        $parts = $slots->isEmpty()
            ? collect()
            : $allParts->keyBy(fn($part): string => $part->kind . '.' . $part->number);
        $partSlots = $slots->map(function (array $slot) use ($parts): array {
            $part = $parts->get($slot['kind'] . '.' . $slot['number']);

            return [
                ...$slot,
                'part' => $part,
                'displayError' => TransferMessage::diagnostic($part?->error),
            ];
        });
        $downloadParts = $run->direction === LibraryTransferDirection::Export && $run->status === LibraryTransferRunStatus::Ready
            ? $allParts->filter(fn($part): bool => $part->status === LibraryTransferPartStatus::Ready)->values()
            : collect();
        $needsParts = $run->acceptsNewParts()
            && (! isset($run->settings['manifest'])
                || $allParts->contains(fn($part): bool => $part->status === LibraryTransferPartStatus::Invalid && $part->candidate === null)
                || $allParts->count() < array_sum($expected));

        return compact('partCounts', 'expected', 'downloadParts', 'partSlots', 'needsParts') + [
            'dataReady' => $run->status === LibraryTransferRunStatus::WaitingForParts && $this->transferService->dataReady($run),
            'uploadMaxBytes' => $needsParts ? $this->transferService->uploadLimitBytes() : null,
        ];
    }

    /**
     * @return array{confirmation: string, loading: ?string}
     */
    private function confirmationAction(LibraryTransferRun $run): array
    {
        $action = $this->confirmation !== null
            ? LibraryTransferAction::tryFrom($this->confirmation)
            : null;

        return match ($action) {
            LibraryTransferAction::Cleanup => [
                'confirmation' => 'Remove this transfer history, archives and staged files? Saved library data is retained.',
                'loading' => 'Cleaning up transfer...',
            ],
            LibraryTransferAction::WithoutImages => [
                'confirmation' => 'Continue with data only? All images will be excluded from this import, including uploaded image parts.',
                'loading' => 'Continuing without images...',
            ],
            LibraryTransferAction::ContinueExport => [
                'confirmation' => trans_choice('Build :count individual ZIP files?', $run->total, ['count' => $run->total]),
                'loading' => 'Preparing export...',
            ],
            LibraryTransferAction::Apply => $this->confirmationSection === null
                ? [
                    'confirmation' => 'Apply choices for every unresolved tab?',
                    'loading' => 'Applying all tabs...',
                ]
                : [
                    'confirmation' => 'Apply and resolve this tab?',
                    'loading' => 'Applying tab...',
                ],
            LibraryTransferAction::Retry => [
                'confirmation' => 'Retry the interrupted background operation from its saved checkpoint?',
                'loading' => 'Retrying transfer...',
            ],
            LibraryTransferAction::Refresh => [
                'confirmation' => 'Refresh failed/conflicting changes against current local data and reset their choices to Ignore?',
                'loading' => 'Refreshing conflicts...',
            ],
            LibraryTransferAction::Cancel => [
                'confirmation' => $run->direction->isImport()
                    ? 'Cancel this Import? Already applied changes are retained.'
                    : 'Cancel this Export? Already applied changes are retained.',
                'loading' => 'Cancelling transfer...',
            ],
            null => [
                'confirmation' => '',
                'loading' => null,
            ],
        };
    }

    /**
     * @return array<string, list<string>>
     */
    private function displayErrors(LibraryTransferRun $run): array
    {
        $errors = $this->getErrorBag()->toArray();

        if ($run->direction->isExport()) {
            if (is_string($run->error) && $run->error !== '') {
                $errors['export'][] = TransferMessage::diagnostic($run->error);
            }

            foreach ($run->warnings ?? [] as $warning) {
                if (is_string($warning) && $warning !== '') {
                    $errors['export'][] = TransferMessage::diagnostic($warning);
                }
            }

            return $errors;
        }

        if (is_string($run->error) && $run->error !== '') {
            $errors['review'][] = TransferMessage::diagnostic($run->error);
        }

        if (! $run->reviewVisible()) {
            return $errors;
        }

        $run->items()
            ->whereNotNull('error')
            ->where('error', '<>', '')
            ->orderBy('id')
            ->toBase()
            ->get(['entity_key', 'error'])
            ->each(function (object $item) use (&$errors): void {
                $errors['review'][] = "{$item->entity_key}: " . TransferMessage::diagnostic($item->error);
            });

        return $errors;
    }

    public function render()
    {
        if ($this->initialLocale !== Option::uiLanguage()->value) {
            $this->redirectRoute('options.transfers.show', ['run' => $this->runId]);
        }

        $run = $this->run;
        $partData = $this->partData;
        $reviewData = $this->reviewData;
        $section = $reviewData['section'] ?? $this->section;

        return view('livewire.options-transfer-run', [
            'run' => $run,
            'partCounts' => $partData['partCounts'],
            'expected' => $partData['expected'],
            'downloadParts' => $partData['downloadParts'],
            'partSlots' => $partData['partSlots'],
            'needsParts' => $partData['needsParts'],
            'dataReady' => $partData['dataReady'],
            'uploadMaxBytes' => $partData['uploadMaxBytes'],
            'counts' => $reviewData['counts'] ?? null,
            'items' => $reviewData['items'] ?? null,
            'pagination' => $reviewData['pagination'] ?? null,
            'itemLabels' => $reviewData['itemLabels'] ?? [],
            'labels' => $reviewData['labels'] ?? null,
            'newWorkChanges' => $reviewData['newWorkChanges'] ?? null,
            'newWorkCounts' => $reviewData['newWorkCounts'] ?? [],
            'previews' => $reviewData['previews'] ?? null,
            'reviewGroups' => $reviewData['reviewGroups'] ?? [],
            'section' => $section,
            'category' => $reviewData['category'] ?? $this->category,
            'decisionOptions' => $reviewData['decisionOptions'] ?? null,
            'decisionLoading' => $reviewData['decisionLoading'] ?? [],
            'decisionHelp' => $reviewData['decisionHelp'] ?? [],
            'tabDecisionOptions' => $reviewData['tabDecisionOptions'] ?? null,
            'mainTabs' => $this->mainTabs(),
            'activeMainTab' => $this->activeMainTabKey(),
            'activeReviewTabId' => $this->activeReviewTabId(),
            'availableMainTabs' => $reviewData['availableMainTabs'] ?? [],
            'categoryTabs' => $section === 'works'
                ? ImportReview::WORK_DETAIL_CATEGORIES
                : (ImportReview::CATEGORIES[$section] ?? []),
            'newWorkCategories' => ImportReview::WORK_DETAIL_CATEGORIES,
            'reviewable' => $run->reviewable(),
            'confirmationAction' => $this->confirmationAction($run),
        ])->withErrors($this->displayErrors($run));
    }
}
