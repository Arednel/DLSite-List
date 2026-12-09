<?php

namespace Tests\Feature;

use App\Models\Option;
use App\Models\Product;
use App\Support\Refetch\RefetchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OptionsGeneralTest extends TestCase
{
    use RefreshDatabase;

    public function test_options_page_renders_general_tab_by_default(): void
    {
        $product = Product::factory()->withEnglishTitle('OPTIONS_EN_TOKEN')->create([
            'work_name' => 'OPTIONS_WORK_TOKEN',
        ]);

        $this->get('/options')
            ->assertOk()
            ->assertSee('Options')
            ->assertSee('href="/options?tab=general"', false)
            ->assertSee('href="/options?tab=display"', false)
            ->assertSee('href="/options?tab=authentication"', false)
            ->assertSee('href="/options?tab=refetch"', false)
            ->assertSee('href="/options?tab=transfers"', false)
            ->assertSee('href="/options?tab=bulk-imports"', false)
            ->assertSee('Index Pagination')
            ->assertSee('DLsite Image Downloads')
            ->assertDontSee('Overflow')
            ->assertSee('Add/Edit Modals')
            ->assertSee('Reset All Options')
            ->assertDontSee('Index Sort Menu')
            ->assertDontSee('Refetch all works')
            ->assertDontSee('OPTIONS_WORK_TOKEN')
            ->assertDontSee('OPTIONS_EN_TOKEN');
    }

    public function test_shared_quick_add_modal_configuration_renders_on_content_pages(): void
    {
        Option::setProductFormModalEnabled(true);
        Option::setProductFormModalCompletionAction(Option::PRODUCT_FORM_MODAL_COMPLETION_CLOSE);
        $product = Product::factory()->create();
        $run = app(RefetchService::class)->createRun([$product->id], false);

        foreach (['/options', '/tags', route('options.refetch.show', $run, false)] as $url) {
            $this->get($url)
                ->assertOk()
                ->assertSee('href="/create"', false)
                ->assertDontSee('href="/create?modal=1"', false)
                ->assertSee('data-work-form-modal-link', false)
                ->assertSee('data-enabled="true"', false)
                ->assertSee('data-completion-action="close"', false);
        }
    }

    public function test_active_option_category_is_exposed_as_the_current_navigation_page(): void
    {
        foreach (['general', 'display', 'authentication', 'refetch', 'transfers', 'bulk-imports'] as $tab) {
            $response = $this->get('/options?tab=' . $tab)
                ->assertOk()
                ->assertSee('data-active-options-category="' . $tab . '"', false)
                ->assertSee('href="/options?tab=' . $tab . '"', false)
                ->assertSee('aria-current="page"', false);

            $this->assertSame(1, substr_count($response->getContent(), 'aria-current="page"'));
        }
    }

    public function test_legacy_field_layouts_tab_opens_display(): void
    {
        $this->get('/options?tab=field-layouts')
            ->assertOk()
            ->assertSee('data-active-options-category="display"', false)
            ->assertSee('href="/options?tab=display"', false)
            ->assertSee('Field Layouts')
            ->assertDontSee('href="/options?tab=field-layouts"', false);
    }

    public function test_invalid_options_tab_falls_back_to_general(): void
    {
        $this->get('/options?tab=options')
            ->assertOk()
            ->assertSee('Index Pagination')
            ->assertDontSee('Index Sort Menu')
            ->assertDontSee('Refetch all works');
    }

    public function test_refetch_tab_shows_empty_state_when_there_are_no_works(): void
    {
        $this->get('/options?tab=refetch')
            ->assertOk()
            ->assertSee('Refetch DLsite Data')
            ->assertSee('No works available for refetch.')
            ->assertSee('Clean up refetch data')
            ->assertDontSee('Go to latest refetch')
            ->assertDontSee('Refetch selected works');
    }

    public function test_refetch_tab_links_only_to_the_latest_run(): void
    {
        $product = Product::factory()->create(['work_name' => 'LATEST_REFETCH_LINK_TOKEN']);
        $olderRun = app(RefetchService::class)->createRun([$product->id], false);
        $latestRun = app(RefetchService::class)->createRun([$product->id], false);

        $this->get('/options?tab=refetch')
            ->assertOk()
            ->assertSee('Go to latest refetch')
            ->assertSeeInOrder([
                'Go to latest refetch',
                'Clean up refetch data',
            ])
            ->assertSee('About refetch cleanup')
            ->assertSee('class="refetch-scope-grid"', false)
            ->assertSeeInOrder([
                'Refetch All Works',
                'Fetch every work in the library in one refetch run.',
                'Refetch Selected Works',
                'Search and choose works to include in this refetch run.',
            ])
            ->assertSee('Refetch Images')
            ->assertSee('Downloads the current cover and sample images for every selected work')
            ->assertSee('href="' . route('options.refetch.show', $latestRun) . '"', false)
            ->assertDontSee('href="' . route('options.refetch.show', $olderRun) . '"', false);
    }

    public function test_options_tabs_preload_options_in_a_single_query(): void
    {
        foreach (['general', 'display', 'authentication', 'refetch', 'transfers', 'bulk-imports'] as $tab) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get('/options?tab=' . $tab)->assertOk();
            $optionQueries = collect(DB::getQueryLog())
                ->pluck('query')
                ->filter(static fn(string $query): bool => str_contains(strtolower($query), 'options'))
                ->values();
            DB::disableQueryLog();

            $this->assertCount(1, $optionQueries, "Tab {$tab} ran unexpected options queries: " . $optionQueries->implode('; '));
        }
    }

    public function test_preloaded_options_invalidate_on_writes_and_clear_after_callback(): void
    {
        Option::setIndexPerPage(50);

        Option::withPreloadedValues(function (): void {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertSame(50, Option::indexPerPage());
            $this->assertSame(Option::DEFAULT_DLSITE_IMAGE_DOWNLOAD_CONCURRENCY, Option::dlsiteImageDownloadConcurrency());
            $cachedQueries = DB::getQueryLog();
            DB::disableQueryLog();

            $this->assertCount(0, $cachedQueries);

            Option::withPreloadedValues(function (): void {
                Option::setIndexPerPage(25);
            });
            $this->assertSame(25, Option::indexPerPage());

            Option::resetIndexPerPageToDefault();
            $this->assertSame(Option::DEFAULT_INDEX_PER_PAGE, Option::indexPerPage());
        });

        Option::query()->updateOrCreate(['key' => Option::INDEX_PER_PAGE], ['value' => '75']);
        $this->assertSame(75, Option::indexPerPage());
    }
}
