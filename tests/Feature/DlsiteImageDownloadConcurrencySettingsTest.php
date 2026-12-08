<?php

namespace Tests\Feature;

use App\Enums\UiLanguage;
use App\Livewire\DlsiteImageDownloadConcurrencySettings;
use App\Models\Option;
use App\Support\Transfers\PortableOptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DlsiteImageDownloadConcurrencySettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_mounts_with_the_default_concurrency_when_no_option_exists(): void
    {
        Livewire::test(DlsiteImageDownloadConcurrencySettings::class)
            ->assertSet('mode', (string) Option::DEFAULT_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY)
            ->assertSet('customValue', '')
            ->assertSet('saved', false)
            ->assertSet('notice', '');

        $this->assertSame(Option::DEFAULT_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY, Option::dlsiteImageDownloadConcurrency());
    }

    #[DataProvider('fixedConcurrencyProvider')]
    public function test_it_saves_a_fixed_concurrency_value(int $concurrency): void
    {
        Livewire::test(DlsiteImageDownloadConcurrencySettings::class)
            ->set('mode', (string) $concurrency)
            ->set('customValue', '12')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('mode', (string) $concurrency)
            ->assertSet('customValue', '')
            ->assertSet('saved', true)
            ->assertSet('notice', 'DLsite image download setting saved.');

        $this->assertSame($concurrency, Option::dlsiteImageDownloadConcurrency());
        $this->assertDatabaseHas('options', [
            'key' => Option::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY,
            'value' => (string) $concurrency,
        ]);
    }

    public function test_it_saves_a_custom_positive_concurrency_value(): void
    {
        Livewire::test(DlsiteImageDownloadConcurrencySettings::class)
            ->set('mode', 'custom')
            ->set('customValue', '12')
            ->call('save')
            ->assertHasNoErrors()
            ->assertSet('mode', 'custom')
            ->assertSet('customValue', '12')
            ->assertSet('saved', true)
            ->assertSet('notice', 'DLsite image download setting saved.');

        $this->assertSame(12, Option::dlsiteImageDownloadConcurrency());
        $this->assertDatabaseHas('options', [
            'key' => Option::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY,
            'value' => '12',
        ]);
    }

    public function test_changing_component_state_does_not_persist_until_save_is_called(): void
    {
        Option::setDlsiteImageDownloadConcurrency(8);

        Livewire::test(DlsiteImageDownloadConcurrencySettings::class)
            ->assertSet('mode', '8')
            ->set('mode', '16')
            ->assertSet('mode', '16');

        $this->assertSame(8, Option::dlsiteImageDownloadConcurrency());
    }

    public function test_it_hydrates_custom_mode_from_a_non_fixed_saved_value(): void
    {
        Option::setDlsiteImageDownloadConcurrency(6);

        Livewire::test(DlsiteImageDownloadConcurrencySettings::class)
            ->assertSet('mode', 'custom')
            ->assertSet('customValue', '6');
    }

    #[DataProvider('invalidModeProvider')]
    public function test_it_rejects_invalid_modes(string $mode): void
    {
        Option::setDlsiteImageDownloadConcurrency(8);

        Livewire::test(DlsiteImageDownloadConcurrencySettings::class)
            ->set('mode', $mode)
            ->call('save')
            ->assertHasErrors('mode')
            ->assertSet('saved', false)
            ->assertSet('notice', '');

        $this->assertSame(8, Option::dlsiteImageDownloadConcurrency());
    }

    #[DataProvider('invalidCustomValueProvider')]
    public function test_it_rejects_invalid_custom_values(string $customValue): void
    {
        Option::setDlsiteImageDownloadConcurrency(8);

        Livewire::test(DlsiteImageDownloadConcurrencySettings::class)
            ->set('mode', 'custom')
            ->set('customValue', $customValue)
            ->call('save')
            ->assertHasErrors('customValue')
            ->assertSet('saved', false)
            ->assertSet('notice', '');

        $this->assertSame(8, Option::dlsiteImageDownloadConcurrency());
    }

    public function test_it_clears_saved_notice_when_a_tracked_field_changes(): void
    {
        Livewire::test(DlsiteImageDownloadConcurrencySettings::class)
            ->set('mode', '8')
            ->call('save')
            ->assertSet('saved', true)
            ->set('mode', '16')
            ->assertSet('saved', false)
            ->assertSet('notice', '');
    }

    public function test_it_resets_to_default_after_confirmation(): void
    {
        Option::setDlsiteImageDownloadConcurrency(16);

        Livewire::test(DlsiteImageDownloadConcurrencySettings::class)
            ->assertSet('mode', '16')
            ->call('askResetToDefault')
            ->assertSet('confirmingResetToDefault', true)
            ->call('resetToDefault')
            ->assertHasNoErrors()
            ->assertSet('confirmingResetToDefault', false)
            ->assertSet('mode', (string) Option::DEFAULT_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY)
            ->assertSet('customValue', '')
            ->assertSet('saved', true)
            ->assertSet('notice', 'DLsite image download setting reset to default.');

        $this->assertSame(Option::DEFAULT_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY, Option::dlsiteImageDownloadConcurrency());
        $this->assertDatabaseMissing('options', [
            'key' => Option::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY,
        ]);
    }

    public function test_it_can_cancel_reset_confirmation_without_changing_saved_value(): void
    {
        Option::setDlsiteImageDownloadConcurrency(16);

        Livewire::test(DlsiteImageDownloadConcurrencySettings::class)
            ->call('askResetToDefault')
            ->call('cancelResetToDefault')
            ->assertSet('confirmingResetToDefault', false)
            ->assertSet('mode', '16');

        $this->assertSame(16, Option::dlsiteImageDownloadConcurrency());
    }

    public function test_reset_all_visible_options_resets_concurrency_to_default(): void
    {
        Option::setDlsiteImageDownloadConcurrency(16);

        Option::resetVisibleSettingsToDefault();

        $this->assertSame(Option::DEFAULT_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY, Option::dlsiteImageDownloadConcurrency());
    }

    public function test_fixed_concurrency_labels_use_locale_pluralization(): void
    {
        Option::setUiLanguage(UiLanguage::Belarusian);
        App::setLocale(UiLanguage::Belarusian->value);

        Livewire::test(DlsiteImageDownloadConcurrencySettings::class)
            ->assertSee('1 выява за раз')
            ->assertSee('4 выявы за раз')
            ->assertSee('8 выяў за раз')
            ->assertDontSee('unlimited');
    }

    public function test_option_is_portable_and_validates_strict_positive_integers(): void
    {
        $portable = app(PortableOptions::class);

        $this->assertSame(4, $portable->current(Option::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY));

        $portable->apply(Option::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY, 16);
        $this->assertSame(16, Option::dlsiteImageDownloadConcurrency());
        $this->assertSame(16, $portable->all()[Option::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY]);

        $this->expectException(ValidationException::class);
        $portable->validate(Option::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY, 'unlimited');
    }

    #[DataProvider('malformedStoredValueProvider')]
    public function test_malformed_stored_option_values_fall_back_to_default(string $storedValue): void
    {
        Option::query()->updateOrCreate(
            ['key' => Option::DLSITE_IMAGE_DOWNLOAD_CONCURRENCY],
            ['value' => $storedValue],
        );

        $this->assertSame(
            Option::DEFAULT_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY,
            Option::dlsiteImageDownloadConcurrency(),
        );
    }

    public static function malformedStoredValueProvider(): iterable
    {
        yield 'empty string' => [''];
        yield 'zero' => ['0'];
        yield 'negative' => ['-5'];
        yield 'decimal' => ['4.5'];
        yield 'unlimited' => ['unlimited'];
        yield 'non-numeric' => ['abc'];
        yield 'integer overflow' => ['99999999999999999999999'];
    }

    public static function fixedConcurrencyProvider(): iterable
    {
        foreach (Option::FIXED_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY_OPTIONS as $concurrency) {
            yield "{$concurrency} concurrent images" => [$concurrency];
        }
    }

    public static function invalidModeProvider(): iterable
    {
        yield 'empty mode' => [''];
        yield 'unlimited is not supported' => ['unlimited'];
        yield 'numeric but not fixed option' => ['6'];
        yield 'zero' => ['0'];
        yield 'negative number' => ['-2'];
    }

    public static function invalidCustomValueProvider(): iterable
    {
        yield 'empty custom value' => [''];
        yield 'zero custom value' => ['0'];
        yield 'negative custom value' => ['-4'];
        yield 'non-integer custom value' => ['abc'];
        yield 'decimal custom value' => ['4.5'];
    }
}
