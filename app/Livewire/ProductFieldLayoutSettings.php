<?php

namespace App\Livewire;

use App\Enums\ProductField;
use App\Enums\ProductIndexSortField;
use App\Livewire\Concerns\ConfirmsOptionReset;
use App\Models\Option;
use App\Support\ProductFieldLayout;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Component;

class ProductFieldLayoutSettings extends Component
{
    use ConfirmsOptionReset;

    private const LAYOUTS = [
        'index',
        'filter',
        'sort',
        'edit',
        'quick_add',
        'bulk_import',
        'custom_quick_add',
    ];

    private const ORDER_PROPERTIES = [
        'indexOrder',
        'editOrder',
        'filterOrder',
        'quickAddOrder',
        'bulkImportOrder',
        'customQuickAddOrder',
        'sortOrder',
    ];

    private const FIELDS_PROPERTIES = [
        'indexFields',
        'editFields',
        'filterFields',
        'quickAddFields',
        'bulkImportFields',
        'customQuickAddFields',
        'sortFields',
    ];

    public array $indexOrder = [];

    public array $editOrder = [];

    public array $filterOrder = [];

    public array $quickAddOrder = [];

    public array $bulkImportOrder = [];

    public array $customQuickAddOrder = [];

    public array $sortOrder = [];

    public array $indexFields = [];

    public array $editFields = [];

    public array $filterFields = [];

    public array $quickAddFields = [];

    public array $bulkImportFields = [];

    public array $customQuickAddFields = [];

    public array $sortFields = [];

    public string $savedLayout = '';

    public function mount(): void
    {
        $this->fillFromSettings();
    }

    public function render(): View
    {
        $translatedWidthOptions = array_map(
            static fn(string $label): string => __($label),
            ProductFieldLayout::INDEX_WIDTH_OPTIONS,
        );

        $layouts = [
            'index' => ['heading' => __('Index Table Columns'), 'help' => __('Changes the order of columns in the Index table. Turn fields on or off to show or hide their columns.'), 'icon' => 'table', 'order' => 'indexOrder', 'fields' => 'indexFields', 'sort' => false],
            'filter' => ['heading' => __('Index Filter Fields'), 'help' => __('Changes the order of fields in the Index Filter. Turn fields on or off to show or hide their filters.'), 'icon' => 'filter', 'order' => 'filterOrder', 'fields' => 'filterFields', 'sort' => false],
            'sort' => ['heading' => __('Index Sort Menu'), 'help' => __('Changes the order of options in the Index Filter sort menus. Turn options on or off to show or hide them.'), 'icon' => 'arrow-down-wide-short', 'order' => 'sortOrder', 'fields' => 'sortFields', 'sort' => true],
            'edit' => ['heading' => __('Edit Form Fields'), 'help' => __('Changes the order of fields in the Edit Details form. Turn fields on or off to show or hide them; use Editable to allow or prevent editing.'), 'icon' => 'pen-to-square', 'order' => 'editOrder', 'fields' => 'editFields', 'sort' => false],
            'quick_add' => ['heading' => __('Quick Add Form Fields'), 'help' => __('Changes the order of fields in the Quick Add form. Turn fields on or off to show or hide them.'), 'icon' => 'file-circle-plus', 'order' => 'quickAddOrder', 'fields' => 'quickAddFields', 'sort' => false],
            'bulk_import' => ['heading' => __('Bulk Import Form Fields'), 'help' => __('Changes the order of shared fields in the Bulk Import form. Values entered in visible fields are applied to every imported work.'), 'icon' => 'layer-group', 'order' => 'bulkImportOrder', 'fields' => 'bulkImportFields', 'sort' => false],
            'custom_quick_add' => ['heading' => __('Custom Quick Add Form Fields'), 'help' => __('Changes the order of fields in the Custom Quick Add form. Turn fields on or off to show or hide them.'), 'icon' => 'file-pen', 'order' => 'customQuickAddOrder', 'fields' => 'customQuickAddFields', 'sort' => false],
        ];

        foreach ($layouts as $layoutKey => $layoutConfig) {
            $rows = $this->layoutRows($layoutConfig['order'], $layoutConfig['fields']);

            foreach ($rows as $index => $row) {
                $rows[$index]['help'] = $this->fieldLayoutHelp($layoutKey, $row['field']);
            }

            $layouts[$layoutKey]['rows'] = $rows;
            $layouts[$layoutKey]['count'] = count($rows);
        }

        return view('livewire.product-field-layout-settings', [
            'layouts' => $layouts,
            'indexWidthOptions' => $translatedWidthOptions,
        ]);
    }

    public function save(): void
    {
        foreach (self::LAYOUTS as $layout) {
            $this->persistLayout($layout);
        }

        $this->fillFromSettings();
        $this->savedLayout = 'all';
        $this->markSaved('Field layouts saved.');
    }

    public function saveLayout(string $layout): void
    {
        if (! $this->persistLayout($layout)) {
            return;
        }

        $this->fillLayoutFromSettings($layout);
        $this->savedLayout = $layout;
        $this->markSaved('Field layout saved.');
    }

    public function resetToDefault(): void
    {
        Option::resetFieldLayoutsToDefault();
        Option::resetIndexSortFieldLayoutToDefault();
        $this->fillFromSettings();
        $this->savedLayout = 'all';
        $this->completeResetWithNotice('Field layouts reset to default.');
    }

    public function move(string $layout, int $index, int $direction): void
    {
        if (! in_array($layout, self::ORDER_PROPERTIES, true)) {
            return;
        }

        $target = $index + ($direction < 0 ? -1 : 1);

        if (! isset($this->{$layout}[$index], $this->{$layout}[$target])) {
            return;
        }

        [$this->{$layout}[$index], $this->{$layout}[$target]] = [$this->{$layout}[$target], $this->{$layout}[$index]];
        $this->{$layout} = array_values($this->{$layout});
        $this->clearLayoutSavedNotice();
    }

    public function layoutRows(string $orderProperty, string $fieldsProperty): array
    {
        if (
            ! in_array($orderProperty, self::ORDER_PROPERTIES, true)
            || ! in_array($fieldsProperty, self::FIELDS_PROPERTIES, true)
        ) {
            return [];
        }

        $rows = [];
        $fields = $this->{$fieldsProperty};

        foreach ($this->{$orderProperty} as $field) {
            $row = $fields[$field] ?? null;

            if (is_array($row)) {
                $row['field'] = $field;
                $rows[] = $row;
            }
        }

        return $rows;
    }

    public function fieldLayoutHelp(string $layout, string $field): ?string
    {
        return match ([$layout, $field]) {
            ['index', ProductField::Title->value],
            ['filter', ProductField::Title->value] => __('Shows the Japanese title plus the title for the selected DLsite metadata language. The localized title is hidden when Japanese is selected.'),
            ['index', ProductField::DescriptionLocalized->value],
            ['filter', ProductField::DescriptionLocalized->value] => __('Shows the description for the selected DLsite metadata language. This field is hidden when Japanese is selected.'),
            ['index', ProductField::Rating->value] => __('Shows DLsite work rating and your personal Score in one column.'),
            ['index', ProductField::Score->value] => __('Shows your score/rating. Your Score is always entered and stored from 1 to 10.'),
            ['index', ProductField::DLSiteRating->value] => __('Shows the DLsite work rating.'),
            ['index', 'notes_below_title'] => __('Shows each work\'s Notes beneath its title on the Index.'),
            ['index', ProductField::Notes->value] => __('Notes are already shown inside Title; enable this for a separate column.'),
            ['index', ProductField::MakerNames->value] => __('Combines the separate Circle, Publisher, and Brand fields into one Index column.'),
            ['index', ProductField::Edit->value] => __('Shows the Edit action for each work.'),
            ['filter', ProductField::MakerNames->value] => __('Searches Circle, Publisher, and Brand together.'),
            ['sort', ProductIndexSortField::MakerNames->value] => __('Sorts by the first available name: Circle, then Publisher, then Brand.'),
            ['sort', ProductIndexSortField::RandomOrder->value] => __('Sorts matching works in a random order after applying filters.'),
            ['index', ProductField::UpdatedAt->value] => __('Shows when the work was last updated in your library.'),
            ['filter', ProductField::UpdatedAt->value] => __('Filters by when the work was last updated in your library.'),
            ['sort', ProductIndexSortField::UpdatedAt->value] => __('Sorts by when the work was last updated in your library.'),
            default => null,
        };
    }

    public function updated(): void
    {
        $this->clearLayoutSavedNotice();
    }


    private function fillFromSettings(): void
    {
        foreach (self::LAYOUTS as $layout) {
            $this->fillLayoutFromSettings($layout);
        }
    }

    public function reorderLayout(string $item, int $position): void
    {
        [$layout, $field] = array_pad(explode('|', $item, 2), 2, null);

        if (
            ! is_string($field)
            || ! in_array($layout, self::ORDER_PROPERTIES, true)
        ) {
            return;
        }

        $currentIndex = array_search($field, $this->{$layout}, true);

        if ($currentIndex === false) {
            return;
        }

        $rows = array_values($this->{$layout});
        $position = max(0, min($position, count($rows) - 1));
        $movedRows = array_splice($rows, $currentIndex, 1);

        array_splice($rows, $position, 0, $movedRows);

        $this->{$layout} = array_values($rows);
        $this->clearLayoutSavedNotice();
    }

    private function persistLayout(string $layout): bool
    {
        switch ($layout) {
            case 'index':
                $this->validate();
                Option::setIndexFieldLayout($this->layoutFromState($this->indexOrder, $this->indexFields));
                break;
            case 'filter':
                Option::setFilterFieldLayout($this->layoutFromState($this->filterOrder, $this->filterFields));
                break;
            case 'sort':
                Option::setIndexSortFieldLayout($this->sortLayoutFromState($this->sortOrder, $this->sortFields));
                break;
            case 'edit':
                Option::setEditFieldLayout($this->layoutFromState($this->editOrder, $this->editFields));
                break;
            case 'quick_add':
                Option::setQuickAddFieldLayout(
                    $this->layoutFromState($this->quickAddOrder, $this->quickAddFields),
                );
                break;
            case 'bulk_import':
                Option::setBulkImportFieldLayout(
                    $this->layoutFromState($this->bulkImportOrder, $this->bulkImportFields),
                );
                break;
            case 'custom_quick_add':
                Option::setCustomQuickAddFieldLayout(
                    $this->layoutFromState($this->customQuickAddOrder, $this->customQuickAddFields),
                );
                break;
            default:
                return false;
        }

        return true;
    }

    protected function rules(): array
    {
        return [
            'indexFields.*.width_mode' => [
                'required',
                Rule::in(array_keys(ProductFieldLayout::INDEX_WIDTH_OPTIONS)),
            ],
            'indexFields.*.width' => [
                'exclude_unless:indexFields.*.width_mode,' . ProductFieldLayout::INDEX_WIDTH_MODE_CUSTOM,
                'required',
                'regex:/^\d+(?:\.\d+)?(?:px|rem|em|%|vw)$/',
            ],
        ];
    }

    private function fillLayoutFromSettings(string $layout): void
    {
        switch ($layout) {
            case 'index':
                [$this->indexOrder, $this->indexFields] = $this->stateFromLayout(Option::indexFieldLayout());
                break;
            case 'filter':
                [$this->filterOrder, $this->filterFields] = $this->stateFromLayout(Option::filterFieldLayout());
                break;
            case 'sort':
                [$this->sortOrder, $this->sortFields] = $this->stateFromSortLayout(Option::indexSortFieldLayout());
                break;
            case 'edit':
                [$this->editOrder, $this->editFields] = $this->stateFromLayout(Option::editFieldLayout());
                break;
            case 'quick_add':
                [$this->quickAddOrder, $this->quickAddFields] = $this->stateFromLayout(Option::quickAddFieldLayout());
                break;
            case 'bulk_import':
                [$this->bulkImportOrder, $this->bulkImportFields] = $this->stateFromLayout(Option::bulkImportFieldLayout());
                break;
            case 'custom_quick_add':
                [$this->customQuickAddOrder, $this->customQuickAddFields] = $this->stateFromLayout(
                    Option::customQuickAddFieldLayout(),
                );
                break;
        }
    }

    private function clearLayoutSavedNotice(): void
    {
        $this->savedLayout = '';
        $this->clearSavedNotice();
    }

    private function stateFromLayout(array $layout): array
    {
        $order = [];
        $fields = [];

        foreach ($layout as $row) {
            if (! is_array($row)) {
                continue;
            }

            $field = ProductField::tryFrom((string) ($row['field'] ?? ''));

            if (! $field) {
                continue;
            }

            $order[] = $field->value;
            unset($row['field']);
            $fields[$field->value] = [
                ...$row,
                'label' => $field === ProductField::Image
                    ? __('Cover Image')
                    : (string) ($row['label'] ?? $field->label()),
            ];
        }

        return [$order, $fields];
    }

    private function layoutFromState(array $order, array $fields): array
    {
        $layout = [];

        foreach ($order as $field) {
            $field = ProductField::tryFrom((string) $field);

            if (! $field || ! isset($fields[$field->value]) || ! is_array($fields[$field->value])) {
                continue;
            }

            $layout[] = [
                ...$fields[$field->value],
                'field' => $field->value,
                'label' => (string) ($fields[$field->value]['label'] ?? $field->label()),
            ];
        }

        return $layout;
    }

    private function stateFromSortLayout(array $layout): array
    {
        $order = [];
        $fields = [];

        foreach ($layout as $row) {
            if (! is_array($row)) {
                continue;
            }

            $field = ProductIndexSortField::tryFrom((string) ($row['field'] ?? ''));

            if (! $field) {
                continue;
            }

            $order[] = $field->value;
            $fields[$field->value] = [
                'label' => $field->label(),
                'visible' => (bool) ($row['visible'] ?? false),
            ];
        }

        return [$order, $fields];
    }

    private function sortLayoutFromState(array $order, array $fields): array
    {
        $layout = [];

        foreach ($order as $field) {
            $field = ProductIndexSortField::tryFrom((string) $field);

            if (! $field || ! isset($fields[$field->value]) || ! is_array($fields[$field->value])) {
                continue;
            }

            $layout[] = [
                'field' => $field->value,
                'visible' => (bool) ($fields[$field->value]['visible'] ?? false),
            ];
        }

        return $layout;
    }
}
