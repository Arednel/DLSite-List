<div>
    <form wire:submit.prevent="save" class="option-form option-form--wide field-layout-accordion">
        @foreach ($layouts as $layoutProperty => $layoutConfig)
            <details class="field-layout-section field-layout-collapsible" wire:ignore.self>
                <summary class="field-layout-summary">
                    <span class="field-layout-summary-icon"><i class="fa-solid fa-{{ $layoutConfig['icon'] }} fa-fw"
                            aria-hidden="true"></i></span>
                    <span class="field-layout-summary-main">
                        <span class="field-layout-summary-title">
                            {{ $layoutConfig['heading'] }}
                            <i class="fa-solid fa-circle-question field-layout-summary-help-icon" tabindex="0"
                                aria-label="{{ $layoutConfig['help'] }}" title="{{ $layoutConfig['help'] }}"></i>
                        </span>
                        <span class="field-layout-summary-help">{{ $layoutConfig['help'] }}</span>
                    </span>
                    <span
                        class="field-layout-summary-meta">{{ trans_choice(':count field|:count fields', $layoutConfig['count'], ['count' => $layoutConfig['count']]) }}</span>
                    <span class="field-layout-summary-chevron" aria-hidden="true"></span>
                </summary>

                <div class="field-layout-collapsible-body">
                    <div class="field-layout-list" wire:sort="reorderLayout">
                        @foreach ($layoutConfig['rows'] as $rowIndex => $row)
                            <div class="field-layout-row{{ $layoutConfig['sort'] ? ' field-layout-row--two-column' : '' }}"
                                wire:key="{{ $layoutProperty }}-{{ $row['field'] }}"
                                wire:sort:item="{{ $layoutConfig['order'] }}|{{ $row['field'] }}">
                                <div class="field-layout-order">
                                    <button type="button" class="field-layout-drag-handle" wire:sort:handle
                                        aria-label="{{ __('Drag :field', ['field' => $row['label']]) }}"><i
                                            class="fa-solid fa-arrows-up-down" aria-hidden="true"></i></button>
                                    <div class="field-layout-buttons" wire:sort:ignore>
                                        <button type="button"
                                            wire:click.stop="move('{{ $layoutConfig['order'] }}', {{ $rowIndex }}, -1)"
                                            @disabled($loop->first)>{{ __('Up') }}</button>
                                        <button type="button"
                                            wire:click.stop="move('{{ $layoutConfig['order'] }}', {{ $rowIndex }}, 1)"
                                            @disabled($loop->last)>{{ __('Down') }}</button>
                                    </div>
                                </div>

                                @if ($layoutProperty === 'index' && $row['field'] === 'title')
                                    <div class="field-layout-edit-stack" wire:sort:ignore>
                                        <label class="option-switch field-layout-check field-layout-switch">
                                            <input class="option-switch-input" type="checkbox" role="switch"
                                                wire:model.live="{{ $layoutConfig['fields'] }}.{{ $row['field'] }}.visible"
                                                @disabled($row['visibility_locked'] ?? false)>
                                            <span class="option-switch-track" aria-hidden="true"><span
                                                    class="option-switch-thumb"></span></span>
                                            <span class="option-switch-text">
                                                <span class="field-layout-switch-label">{{ $row['label'] }}</span>
                                                <span class="field-layout-lock-note">{{ __('Required') }}</span>
                                            </span>
                                        </label>

                                        <label
                                            class="option-switch field-layout-check field-layout-check--edit field-layout-switch">
                                            <input class="option-switch-input" type="checkbox" role="switch"
                                                wire:model.live="{{ $layoutConfig['fields'] }}.{{ $row['field'] }}.notes_visible">
                                            <span class="option-switch-track" aria-hidden="true"><span
                                                    class="option-switch-thumb"></span></span>
                                            <span class="option-switch-text">{{ __('Notes below Title') }}</span>
                                            <i class="fa-solid fa-circle-question"
                                                title="{{ $this->fieldLayoutHelp('index', 'notes_below_title') }}"></i>
                                        </label>
                                    </div>
                                @elseif ($layoutProperty === 'index' && $row['field'] === 'tags')
                                    <div class="field-layout-edit-stack field-layout-index-tag-buckets"
                                        wire:sort:ignore>
                                        <label
                                            class="option-switch field-layout-check field-layout-check--edit field-layout-switch">
                                            <input class="option-switch-input" type="checkbox" role="switch"
                                                wire:model.live="{{ $layoutConfig['fields'] }}.{{ $row['field'] }}.custom_visible">
                                            <span class="option-switch-track" aria-hidden="true"><span
                                                    class="option-switch-thumb"></span></span>
                                            <span class="option-switch-text">{{ __('Custom Tags') }}</span>
                                        </label>

                                        <label
                                            class="option-switch field-layout-check field-layout-check--edit field-layout-switch">
                                            <input class="option-switch-input" type="checkbox" role="switch"
                                                wire:model.live="{{ $layoutConfig['fields'] }}.{{ $row['field'] }}.fetched_visible">
                                            <span class="option-switch-track" aria-hidden="true"><span
                                                    class="option-switch-thumb"></span></span>
                                            <span class="option-switch-text">{{ __('Fetched Tags') }}</span>
                                        </label>
                                    </div>
                                @else
                                    <label class="option-switch field-layout-check field-layout-switch"
                                        wire:sort:ignore>
                                        <input class="option-switch-input" type="checkbox" role="switch"
                                            wire:model.live="{{ $layoutConfig['fields'] }}.{{ $row['field'] }}.visible"
                                            @disabled($row['visibility_locked'] ?? false)>
                                        <span class="option-switch-track" aria-hidden="true"><span
                                                class="option-switch-thumb"></span></span>
                                        <span class="option-switch-text">
                                            <span class="field-layout-switch-label">{{ $row['label'] }}</span>
                                            @if ($row['visibility_locked'] ?? false)
                                                <span class="field-layout-lock-note">{{ __('Required') }}</span>
                                            @endif
                                        </span>
                                        @if ($row['help'])
                                            <i class="fa-solid fa-circle-question" title="{{ $row['help'] }}"></i>
                                        @endif
                                    </label>
                                @endif

                                @if ($layoutProperty === 'index')
                                    <div class="field-layout-width-control" wire:sort:ignore>
                                        <div class="field-layout-width-control-row">
                                            <i class="fa-solid fa-circle-question"
                                                title="{{ __('Default uses the existing Index CSS column width. Custom uses the entered width.') }}"></i>
                                            <div
                                                class="field-layout-width-joined{{ $row['width_mode'] === 'custom' ? ' field-layout-width-joined--custom' : '' }}">
                                                <select class="option-control field-layout-width-mode"
                                                    aria-label="{{ __('Column width') }}"
                                                    wire:model.live="{{ $layoutConfig['fields'] }}.{{ $row['field'] }}.width_mode">
                                                    @foreach ($indexWidthOptions as $widthMode => $widthModeLabel)
                                                        <option value="{{ $widthMode }}">{{ $widthModeLabel }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                                @if ($row['width_mode'] === 'custom')
                                                    <input class="option-control-input field-layout-width-value"
                                                        type="text" aria-label="{{ __('Custom column width') }}"
                                                        placeholder="120px"
                                                        wire:model="{{ $layoutConfig['fields'] }}.{{ $row['field'] }}.width">
                                                @endif
                                            </div>
                                        </div>
                                        @if ($errors->has('indexFields.' . $row['field'] . '.width'))
                                            <div class="text-error field-layout-width-error">
                                                {{ $errors->first('indexFields.' . $row['field'] . '.width') }}</div>
                                        @endif
                                    </div>
                                @endif

                                @if ($layoutProperty === 'edit')
                                    <label
                                        class="option-switch field-layout-check field-layout-check--edit field-layout-switch"
                                        wire:sort:ignore>
                                        <input class="option-switch-input" type="checkbox" role="switch"
                                            wire:model.live="{{ $layoutConfig['fields'] }}.{{ $row['field'] }}.editable"
                                            @disabled(!($row['visible'] ?? false))>
                                        <span class="option-switch-track" aria-hidden="true"><span
                                                class="option-switch-thumb"></span></span>
                                        <span class="option-switch-text">{{ __('Editable') }}</span>
                                    </label>
                                @endif
                            </div>
                        @endforeach
                    </div>

                    <div class="option-actions option-actions--inline">
                        <button type="button" class="tag tag--soft tag--lg is-clickable"
                            wire:click.preserve-scroll="saveLayout('{{ $layoutProperty }}')"
                            wire:loading.attr="disabled"
                            wire:target="saveLayout('{{ $layoutProperty }}')">{{ __('Save :layout', ['layout' => $layoutConfig['heading']]) }}</button>
                        @if ($saved && $savedLayout === $layoutProperty)
                            <span class="saved-notice">{{ __($notice) }}</span>
                        @endif
                    </div>
                </div>
            </details>
        @endforeach

        <div class="option-actions option-actions--inline field-layout-global-actions">
            <button type="submit"
                class="tag tag--soft tag--lg is-clickable">{{ __('Save all field layouts') }}</button>
            @if ($saved && $savedLayout === 'all')
                <span class="saved-notice">{{ __($notice) }}</span>
            @endif
            <button type="button" class="tag tag--soft tag--lg is-clickable option-reset-button"
                wire:click="askResetToDefault">{{ __('Reset to default') }}</button>
        </div>

        @include('livewire.partials.options-reset-confirmation-modal', [
            'open' => $confirmingResetToDefault,
            'modalId' => 'field-layouts-reset-modal',
            'message' => 'Reset this setting to its default?',
            'confirmLabel' => 'Reset to default',
            'confirmAction' => 'resetToDefault',
            'cancelAction' => 'cancelResetToDefault',
        ])
    </form>
</div>
