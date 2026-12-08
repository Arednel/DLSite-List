<form wire:submit.prevent="save" class="stack">
    <div>
        <label class="field-label" for="dlsite-image-download-concurrency">{{ __('Concurrent image downloads') }}</label>
        <select id="dlsite-image-download-concurrency" class="option-control option-control-select"
            wire:model.change.live="mode">
            @foreach ($fixedOptions as $value)
                <option value="{{ $value }}">
                    {{ trans_choice(':count image at a time|:count images at a time', $value, ['count' => $value]) }}
                </option>
            @endforeach
            <option value="custom">{{ __('Custom value') }}</option>
        </select>
    </div>

    @if ($mode === 'custom')
        <label class="field-label"
            for="dlsite-image-download-custom-concurrency">{{ __('Custom concurrent downloads') }}</label>
        <input id="dlsite-image-download-custom-concurrency" class="option-control-input" type="number" min="1"
            step="1" wire:model="customValue">
        @error('customValue')
            <div class="text-error">{{ $message }}</div>
        @enderror
    @endif

    @error('mode')
        <div class="notice notice--error">{{ $message }}</div>
    @enderror

    <div class="option-actions">
        <button type="submit" class="tag tag--soft tag--lg is-clickable">
            {{ __('Save image download setting') }}
        </button>
        @if ($saved)
            <span class="saved-notice">{{ __($notice) }}</span>
        @endif
        <button type="button" class="tag tag--soft tag--lg is-clickable option-reset-button"
            wire:click="askResetToDefault">
            {{ __('Reset to default') }}
        </button>
    </div>

    @include('livewire.partials.options-reset-confirmation-modal', [
        'open' => $confirmingResetToDefault,
        'modalId' => 'dlsite-image-download-concurrency-reset-modal',
        'message' => 'Reset this setting to its default?',
        'confirmLabel' => 'Reset to default',
        'confirmAction' => 'resetToDefault',
        'cancelAction' => 'cancelResetToDefault',
    ])
</form>
