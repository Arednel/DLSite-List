<?php

namespace App\Livewire;

use App\Livewire\Concerns\ConfirmsOptionReset;
use App\Models\Option;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Component;

class DlsiteImageDownloadConcurrencySettings extends Component
{
    use ConfirmsOptionReset;

    public string $mode = '4';

    public string $customValue = '';

    public function mount(): void
    {
        $this->fillFromSetting();
    }

    public function render(): View
    {
        return view('livewire.dlsite-image-download-concurrency-settings', [
            'fixedOptions' => Option::FIXED_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY_OPTIONS,
        ]);
    }

    public function save(): void
    {
        $this->validate([
            'mode' => [
                'required',
                Rule::in([
                    ...array_map('strval', Option::FIXED_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY_OPTIONS),
                    'custom',
                ]),
            ],
            'customValue' => ['required_if:mode,custom', 'nullable', 'integer', 'min:1'],
        ]);

        Option::setDlsiteImageDownloadConcurrency($this->resolvedValue());
        $this->fillFromSetting();
        $this->markSaved('DLsite image download setting saved.');
    }

    public function resetToDefault(): void
    {
        Option::resetDlsiteImageDownloadConcurrencyToDefault();
        $this->fillFromSetting();
        $this->completeResetWithNotice('DLsite image download setting reset to default.');
    }

    public function updated(string $property): void
    {
        if (! in_array($property, ['mode', 'customValue'], true)) {
            return;
        }

        $this->clearSavedNotice();
    }

    private function fillFromSetting(): void
    {
        $value = Option::dlsiteImageDownloadConcurrency();

        if (in_array($value, Option::FIXED_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY_OPTIONS, true)) {
            $this->mode = (string) $value;
            $this->customValue = '';

            return;
        }

        $this->mode = 'custom';
        $this->customValue = (string) $value;
    }

    private function resolvedValue(): int
    {
        if ($this->mode === 'custom') {
            return (int) $this->customValue;
        }

        return (int) $this->mode;
    }
}
