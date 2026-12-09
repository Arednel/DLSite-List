<?php

namespace Tests\Feature;

use App\Enums\DlsiteLanguage;
use App\Enums\ProductContributorRole;
use App\Enums\ProductField;
use App\Enums\ProductPriority;
use App\Enums\ProductProgress;
use App\Enums\ProductReListenValue;
use App\Enums\ProductScore;
use App\Enums\RatingScale;
use App\Enums\UiLanguage;
use App\Livewire\ProductIndex;
use App\Livewire\TagLibraryManager;
use App\Models\Genre;
use App\Models\Option;
use App\Models\Product;
use App\Support\ProductContributorSync;
use App\Support\ProductGenreSync;
use DOMDocument;
use DOMXPath;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use League\Flysystem\UnableToListContents;
use Livewire\Livewire;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\InteractsWithLocalizedWorks;
use Tests\TestCase;

class ProductControllerTest extends TestCase
{
    use InteractsWithLocalizedWorks;
    use RefreshDatabase;

    public function test_index_filters_by_age_category_progress_series_and_genre(): void
    {
        $token = $this->uniqueToken('FILTER');
        $alphaName = "FILTER_ALPHA_{$token}";
        $betaName = "FILTER_BETA_{$token}";
        $gammaName = "FILTER_GAMMA_{$token}";
        $calmFocus = $this->createGenre('CalmFocus', Genre::TYPE_CUSTOM);
        $nightTag = $this->createGenre('NightTag', Genre::TYPE_CUSTOM);
        $dayTag = $this->createGenre('DayTag', Genre::TYPE_CUSTOM);
        $ambientAlpha = $this->createGenre('AmbientAlpha', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $darkNight = $this->createGenre('DarkNight', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $mindfulGenre = $this->createGenre('MindfulGenre', Genre::TYPE_AUTO_GENERATED_ENGLISH);

        $alpha = Product::factory()->create([
            'work_name' => $alphaName,
            'age_category' => 'ALL_AGES',
            'progress' => 'Listening',
            'series' => 'SERIES_ALPHA',
        ]);
        $this->attachGenres($alpha, [$ambientAlpha, $calmFocus]);

        $beta = Product::factory()->create([
            'work_name' => $betaName,
            'age_category' => 'R18',
            'progress' => 'Completed',
            'series' => 'SERIES_BETA',
        ]);
        $this->attachGenres($beta, [$darkNight, $nightTag]);

        $gamma = Product::factory()->create([
            'work_name' => $gammaName,
            'age_category' => 'ALL_AGES',
            'progress' => 'Completed',
            'series' => 'SERIES_ALPHA',
        ]);
        $this->attachGenres($gamma, [$mindfulGenre, $dayTag]);

        $this->get('/?age_category=ALL_AGES')
            ->assertOk()
            ->assertSee($alpha->work_name)
            ->assertSee($gamma->work_name)
            ->assertDontSee($beta->work_name);

        $this->get('/?progress=Completed')
            ->assertOk()
            ->assertSee($beta->work_name)
            ->assertSee($gamma->work_name)
            ->assertDontSee($alpha->work_name);

        $this->get('/?series=SERIES_ALPHA')
            ->assertOk()
            ->assertSee($alpha->work_name)
            ->assertSee($gamma->work_name)
            ->assertDontSee($beta->work_name);

        $this->get('/?genre=CalmFocus')
            ->assertOk()
            ->assertSee($alpha->work_name)
            ->assertDontSee($beta->work_name)
            ->assertDontSee($gamma->work_name);

        $this->get('/?genre=MindfulGenre')
            ->assertOk()
            ->assertSee($gamma->work_name)
            ->assertDontSee($alpha->work_name)
            ->assertDontSee($beta->work_name);
    }

    public function test_index_filters_by_contributor_circle_and_description(): void
    {
        $voiceMatch = Product::factory()->create([
            'work_name' => 'VOICE_FILTER_MATCH_TOKEN',
            'description' => 'DESCRIPTION_FILTER_MATCH_TOKEN',
        ]);
        $circleMatch = Product::factory()->create([
            'work_name' => 'CIRCLE_FILTER_MATCH_TOKEN',
            'maker_id' => 'RG_FILTER_MATCH_TOKEN',
            'circle' => 'Circle Filter Match',
        ]);
        $noise = Product::factory()->create([
            'work_name' => 'CONTRIBUTOR_FILTER_NOISE_TOKEN',
            'description' => 'Different text',
        ]);

        app(ProductContributorSync::class)->sync($voiceMatch, [
            ProductContributorRole::VoiceActor->value => ['Voice Filter Person'],
        ]);
        app(ProductContributorSync::class)->sync($circleMatch, [
            ProductContributorRole::Circle->value => ['Circle Filter Match'],
        ], 'RG_FILTER_MATCH_TOKEN');

        $this->get('/?voice_actor=Voice%20Filter')
            ->assertSee($voiceMatch->work_name)
            ->assertDontSee($noise->work_name);

        $this->get('/?circle=RG_FILTER_MATCH_TOKEN')
            ->assertSee($circleMatch->work_name)
            ->assertDontSee($noise->work_name);

        $this->get('/?description=DESCRIPTION_FILTER_MATCH')
            ->assertSee($voiceMatch->work_name)
            ->assertDontSee($noise->work_name);
    }

    public function test_index_search_matches_id_titles_series_and_related_genres(): void
    {
        $token = $this->uniqueToken('SEARCH');
        $jpToken = "SEARCH_JP_{$token}";
        $enToken = "SEARCH_EN_{$token}";
        $seriesToken = "SEARCH_SERIES_{$token}";
        $genreToken = "SEARCH_GENRE_{$token}";
        $noiseToken = "SEARCH_NOISE_{$token}";
        $customToken = "SEARCH_CUSTOM_{$token}";
        $genre = $this->createGenre($genreToken, Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $customGenre = $this->createGenre($customToken, Genre::TYPE_CUSTOM);
        $hiddenJapaneseGenre = $this->createGenre("SEARCH_HIDDEN_JP_{$token}", Genre::TYPE_AUTO_GENERATED_JAPANESE);
        $noiseGenre = $this->createGenre("SEARCH_NOISE_GENRE_{$token}", Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $noiseCustomGenre = $this->createGenre("SEARCH_NOISE_CUSTOM_{$token}", Genre::TYPE_CUSTOM);

        $target = Product::factory()->withTitles($jpToken, $enToken)->create([
            'series' => $seriesToken,
        ]);
        $this->attachGenres($target, [$genre, $customGenre]);

        $hiddenJapanese = Product::factory()->withTitles("SEARCH_HIDDEN_PRODUCT_{$token}", null)->create([
            'series' => null,
        ]);
        $this->attachGenres($hiddenJapanese, [$hiddenJapaneseGenre]);

        $noise = Product::factory()->withTitles($noiseToken, "SEARCH_NOISE_EN_{$token}")->create([
            'series' => "SEARCH_NOISE_SERIES_{$token}",
        ]);
        $this->attachGenres($noise, [$noiseGenre, $noiseCustomGenre]);

        $this->get('/?search=' . strtolower($target->id))
            ->assertOk()
            ->assertSee($target->work_name)
            ->assertDontSee($noise->work_name);

        $this->get('/?search=' . strtolower($jpToken))
            ->assertOk()
            ->assertSee($target->work_name)
            ->assertDontSee($noise->work_name);

        $this->get('/?search=' . strtolower($enToken))
            ->assertOk()
            ->assertSee($target->localizations()->where('locale', 'en')->value('title'))
            ->assertDontSee($noise->localizations()->where('locale', 'en')->value('title'));

        $this->get('/?search=' . strtolower($seriesToken))
            ->assertOk()
            ->assertSee($target->series)
            ->assertDontSee($noise->series);

        $this->get('/?search=' . strtolower($genreToken))
            ->assertOk()
            ->assertSee($target->work_name)
            ->assertDontSee($noise->work_name);

        $this->get('/?search=' . strtolower($customToken))
            ->assertOk()
            ->assertSee($target->work_name)
            ->assertDontSee($noise->work_name);

        $this->get('/?search=' . strtolower($hiddenJapaneseGenre->title))
            ->assertOk()
            ->assertDontSee($hiddenJapanese->work_name);
    }

    public function test_index_ignores_invalid_filter_values(): void
    {
        $token = $this->uniqueToken('INVALID_FILTER');
        $alpha = Product::factory()->create(['work_name' => "INVALID_FILTER_ALPHA_{$token}"]);
        $beta = Product::factory()->create(['work_name' => "INVALID_FILTER_BETA_{$token}"]);

        $this->get('/?age_category=NOT_VALID&progress=NOT_VALID_EITHER')
            ->assertOk()
            ->assertSee($alpha->work_name)
            ->assertSee($beta->work_name);

        Livewire::withQueryParams(['age_category' => 'NOT_VALID', 'progress' => 'NOT_VALID_EITHER'])
            ->test(ProductIndex::class)
            ->assertSet('age_category', '')
            ->assertSet('progress', '')
            ->assertViewHas('filterActive', false)
            ->assertViewHas('products', fn($products): bool => $products->pluck('id')->sort()->values()->all()
                === collect([$alpha->id, $beta->id])->sort()->values()->all());
    }

    public function test_index_displays_titles_from_related_genres(): void
    {
        $japaneseGenre = $this->createGenre('Resolved Japanese Tag', Genre::TYPE_AUTO_GENERATED_JAPANESE);
        $englishGenre = $this->createGenre('Resolved English Tag', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $customGenre = $this->createGenre('Resolved Custom Tag', Genre::TYPE_CUSTOM);

        $product = Product::factory()->create([
            'work_name' => 'RESOLVED_GENRE_DISPLAY_TOKEN',
        ]);
        $this->attachGenres($product, [$japaneseGenre, $englishGenre, $customGenre]);

        $this->get('/')
            ->assertOk()
            ->assertSee($product->work_name)
            ->assertSee('Resolved English Tag')
            ->assertSee('Resolved Custom Tag')
            ->assertSee('data-list-menu-toggle', false)
            ->assertDontSee('Resolved Japanese Tag');
    }

    public function test_index_filters_by_genre_id_from_view_links(): void
    {
        $sharedGenre = $this->createGenre('Linked Tag', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $hiddenJapaneseGenre = $this->createGenre('Hidden Linked JP Tag', Genre::TYPE_AUTO_GENERATED_JAPANESE);

        $matching = Product::factory()->create([
            'work_name' => 'GENRE_ID_MATCH_TOKEN',
        ]);
        $this->attachGenres($matching, [$sharedGenre]);

        $hiddenJapanese = Product::factory()->create([
            'work_name' => 'GENRE_ID_HIDDEN_JP_TOKEN',
        ]);
        $this->attachGenres($hiddenJapanese, [$hiddenJapaneseGenre]);

        $noise = Product::factory()->create([
            'work_name' => 'GENRE_ID_NOISE_TOKEN',
        ]);

        $this->get('/?genre=' . $sharedGenre->getKey())
            ->assertOk()
            ->assertSee($matching->work_name)
            ->assertDontSee($noise->work_name);

        $this->get('/?genre=' . $hiddenJapaneseGenre->getKey())
            ->assertOk()
            ->assertDontSee($hiddenJapanese->work_name);
    }

    public function test_progress_links_drop_current_genre_filter_from_request(): void
    {
        $response = $this->get('/?genre=36&search=rain&series=SERIES_ALPHA');

        $response->assertOk()
            ->assertSee('href="/?search=rain&amp;series=SERIES_ALPHA"', false)
            ->assertSee('href="/?search=rain&amp;series=SERIES_ALPHA&amp;progress=Listening"', false)
            ->assertSee('href="/?search=rain&amp;series=SERIES_ALPHA&amp;progress=Completed"', false)
            ->assertSee('href="/?search=rain&amp;series=SERIES_ALPHA&amp;progress=Plan%20to%20Listen"', false)
            ->assertDontSee('progress=Listening&amp;genre=36', false)
            ->assertDontSee('progress=Completed&amp;genre=36', false)
            ->assertDontSee('progress=Plan%20to%20Listen&amp;genre=36', false);
    }

    public function test_index_filters_by_extended_server_side_filter_modal_fields(): void
    {
        $matching = Product::factory()->create([
            'work_name' => 'FILTER_MODAL_MATCH_TOKEN',
            'score' => 8,
            'priority' => 2,
            'series' => 'FILTER_MODAL_SERIES_TOKEN',
            'notes' => 'FILTER_MODAL_NOTES_TOKEN',
            'num_re_listen_times' => 3,
            're_listen_value' => 4,
        ]);

        $wrongPriority = Product::factory()->create([
            'work_name' => 'FILTER_MODAL_WRONG_PRIORITY_TOKEN',
            'score' => 8,
            'priority' => 1,
            'series' => 'FILTER_MODAL_SERIES_TOKEN',
            'notes' => 'FILTER_MODAL_NOTES_TOKEN',
            'num_re_listen_times' => 3,
            're_listen_value' => 4,
        ]);

        $wrongScore = Product::factory()->create([
            'work_name' => 'FILTER_MODAL_WRONG_SCORE_TOKEN',
            'score' => 7,
            'priority' => 2,
            'series' => 'FILTER_MODAL_SERIES_TOKEN',
            'notes' => 'FILTER_MODAL_NOTES_TOKEN',
            'num_re_listen_times' => 3,
            're_listen_value' => 4,
        ]);

        $wrongNotes = Product::factory()->create([
            'work_name' => 'FILTER_MODAL_WRONG_NOTES_TOKEN',
            'score' => 8,
            'priority' => 2,
            'series' => 'FILTER_MODAL_SERIES_TOKEN',
            'notes' => 'FILTER_MODAL_OTHER_NOTES_TOKEN',
            'num_re_listen_times' => 3,
            're_listen_value' => 4,
        ]);

        $wrongReListen = Product::factory()->create([
            'work_name' => 'FILTER_MODAL_WRONG_RELISTEN_TOKEN',
            'score' => 8,
            'priority' => 2,
            'series' => 'FILTER_MODAL_SERIES_TOKEN',
            'notes' => 'FILTER_MODAL_NOTES_TOKEN',
            'num_re_listen_times' => 1,
            're_listen_value' => 2,
        ]);

        $this->get('/?title=filter_modal_match_token&series=FILTER_MODAL_SERIES_TOKEN&score=8&priority=2&notes=filter_modal_notes_token&num_re_listen_times=3&re_listen_value=4')
            ->assertOk()
            ->assertSee($matching->work_name)
            ->assertDontSee($wrongPriority->work_name)
            ->assertDontSee($wrongScore->work_name)
            ->assertDontSee($wrongNotes->work_name)
            ->assertDontSee($wrongReListen->work_name);
    }

    public function test_index_filter_modal_renders_extended_fields(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('data-index-filter-open', false)
            ->assertSee('data-index-filter-modal', false)
            ->assertSee('<i class="fa-solid fa-xmark" aria-hidden="true"></i>', false)
            ->assertSee('scripts/index-advanced-filters.js', false)
            ->assertSee('name="title"', false)
            ->assertSee('name="notes"', false)
            ->assertSee('name="score"', false)
            ->assertSee('name="priority"', false)
            ->assertSee('name="series"', false)
            ->assertSee('name="num_re_listen_times"', false)
            ->assertSee('name="re_listen_value"', false)
            ->assertSee('name="tags"', false)
            ->assertSee('name="sort_first_field"', false);
    }

    public function test_index_filter_modal_defaults_to_all_tags_and_desc_sort_direction(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSeeInOrder([
                'name="tag_match" value="all"',
                'name="tag_match" value="any"',
            ], false)
            ->assertSee('name="tag_match" value="all"', false)
            ->assertDontSee('name="tag_match" value="any" checked', false)
            ->assertSee('name="sort_first_direction" value="desc"', false)
            ->assertDontSee('name="sort_first_direction" value="asc" checked', false)
            ->assertSee('name="sort_second_direction" value="desc"', false)
            ->assertDontSee('name="sort_second_direction" value="asc" checked', false);
    }

    public function test_index_filters_by_priority_exactly_including_zero(): void
    {
        $lowPriority = Product::factory()->create([
            'work_name' => 'PRIORITY_LOW_TOKEN',
            'priority' => 0,
        ]);

        $mediumPriority = Product::factory()->create([
            'work_name' => 'PRIORITY_MEDIUM_TOKEN',
            'priority' => 1,
        ]);

        $highPriority = Product::factory()->create([
            'work_name' => 'PRIORITY_HIGH_TOKEN',
            'priority' => 2,
        ]);

        $noPriority = Product::factory()->create([
            'work_name' => 'PRIORITY_NONE_TOKEN',
            'priority' => null,
        ]);

        $this->get('/?priority=0')
            ->assertOk()
            ->assertSee($lowPriority->work_name)
            ->assertDontSee($mediumPriority->work_name)
            ->assertDontSee($highPriority->work_name)
            ->assertDontSee($noPriority->work_name);

        $this->get('/?priority=2')
            ->assertOk()
            ->assertSee($highPriority->work_name)
            ->assertDontSee($lowPriority->work_name)
            ->assertDontSee($mediumPriority->work_name)
            ->assertDontSee($noPriority->work_name);
    }

    public function test_index_filters_by_score_exactly(): void
    {
        $scoreEight = Product::factory()->create([
            'work_name' => 'SCORE_EIGHT_TOKEN',
            'score' => 8,
        ]);

        $scoreSeven = Product::factory()->create([
            'work_name' => 'SCORE_SEVEN_TOKEN',
            'score' => 7,
        ]);

        $scoreNull = Product::factory()->create([
            'work_name' => 'SCORE_NULL_TOKEN',
            'score' => null,
        ]);

        $this->get('/?score=8')
            ->assertOk()
            ->assertSee($scoreEight->work_name)
            ->assertDontSee($scoreSeven->work_name)
            ->assertDontSee($scoreNull->work_name);
    }

    public function test_index_filters_tags_by_any_or_all_using_csv_input_rules(): void
    {
        $firstTag = $this->createGenre('Junior / Senior (at work, school, etc)', Genre::TYPE_CUSTOM);
        $secondTag = $this->createGenre('Office Lady', Genre::TYPE_CUSTOM);
        $hiddenJapaneseTag = $this->createGenre('Hidden JP Filter Tag', Genre::TYPE_AUTO_GENERATED_JAPANESE);

        $matchingAll = Product::factory()->create([
            'work_name' => 'FILTER_TAGS_ALL_TOKEN',
        ]);
        $this->attachGenres($matchingAll, [$firstTag, $secondTag]);

        $matchingFirstOnly = Product::factory()->create([
            'work_name' => 'FILTER_TAGS_FIRST_TOKEN',
        ]);
        $this->attachGenres($matchingFirstOnly, [$firstTag]);

        $matchingSecondOnly = Product::factory()->create([
            'work_name' => 'FILTER_TAGS_SECOND_TOKEN',
        ]);
        $this->attachGenres($matchingSecondOnly, [$secondTag]);

        $hiddenJapaneseOnly = Product::factory()->create([
            'work_name' => 'FILTER_TAGS_HIDDEN_JP_TOKEN',
        ]);
        $this->attachGenres($hiddenJapaneseOnly, [$hiddenJapaneseTag]);

        $tagsQuery = rawurlencode('"Junior / Senior (at work, school, etc)", Office Lady');

        $this->get("/?tags={$tagsQuery}&tag_match=any")
            ->assertOk()
            ->assertSee($matchingAll->work_name)
            ->assertSee($matchingFirstOnly->work_name)
            ->assertSee($matchingSecondOnly->work_name)
            ->assertDontSee($hiddenJapaneseOnly->work_name);

        $this->get("/?tags={$tagsQuery}&tag_match=all")
            ->assertOk()
            ->assertSee($matchingAll->work_name)
            ->assertDontSee($matchingFirstOnly->work_name)
            ->assertDontSee($matchingSecondOnly->work_name)
            ->assertDontSee($hiddenJapaneseOnly->work_name);

        $hiddenTagsQuery = rawurlencode('Hidden JP Filter Tag');

        $this->get("/?tags={$hiddenTagsQuery}&tag_match=any")
            ->assertOk()
            ->assertDontSee($hiddenJapaneseOnly->work_name);
    }

    public function test_all_tag_filters_preserve_patterns_overlapping_matches_and_missing_tags(): void
    {
        $soft = $this->createGenre('MoodSoft', Genre::TYPE_CUSTOM);
        $loud = $this->createGenre('MoodLoud', Genre::TYPE_CUSTOM);
        $office = $this->createGenre('Office', Genre::TYPE_CUSTOM);

        $softOffice = Product::factory()->create(['work_name' => 'TAG_PATTERN_SOFT_OFFICE']);
        $this->attachGenres($softOffice, [$soft, $office]);
        $loudOffice = Product::factory()->create(['work_name' => 'TAG_PATTERN_LOUD_OFFICE']);
        $this->attachGenres($loudOffice, [$loud, $office]);
        $bothOffice = Product::factory()->create(['work_name' => 'TAG_PATTERN_BOTH_OFFICE']);
        $this->attachGenres($bothOffice, [$soft, $loud, $office]);
        $withoutOffice = Product::factory()->create(['work_name' => 'TAG_PATTERN_WITHOUT_OFFICE']);
        $this->attachGenres($withoutOffice, [$soft, $loud]);

        $this->get('/?' . http_build_query(['tags' => 'mood%, office, MOOD%', 'tag_match' => 'all']))
            ->assertOk()
            ->assertSee($softOffice->work_name)
            ->assertSee($loudOffice->work_name)
            ->assertSee($bothOffice->work_name)
            ->assertDontSee($withoutOffice->work_name);

        $this->get('/?' . http_build_query(['tags' => 'mood%, moodsoft', 'tag_match' => 'all']))
            ->assertOk()
            ->assertSee($softOffice->work_name)
            ->assertSee($bothOffice->work_name)
            ->assertSee($withoutOffice->work_name)
            ->assertDontSee($loudOffice->work_name);

        $this->get('/?' . http_build_query(['tags' => 'mood%, MissingTag', 'tag_match' => 'all']))
            ->assertOk()
            ->assertDontSee($softOffice->work_name)
            ->assertDontSee($loudOffice->work_name)
            ->assertDontSee($bothOffice->work_name)
            ->assertDontSee($withoutOffice->work_name);
    }

    public function test_all_tag_filters_check_attachment_language_and_custom_source(): void
    {
        $shared = Genre::query()->create(['title' => 'SharedTag']);
        $required = Genre::query()->create(['title' => 'RequiredTag']);
        $english = Product::factory()->create(['work_name' => 'TAG_LANGUAGE_EN_WORK']);
        $japanese = Product::factory()->create(['work_name' => 'TAG_LANGUAGE_JP_WORK']);
        $custom = Product::factory()->create(['work_name' => 'TAG_LANGUAGE_CUSTOM_WORK']);

        app(ProductGenreSync::class)->sync($english, [
            DlsiteLanguage::English->value => [$shared->id],
        ], [$required->id]);
        app(ProductGenreSync::class)->sync($japanese, [
            DlsiteLanguage::Japanese->value => [$shared->id],
        ], [$required->id]);
        app(ProductGenreSync::class)->sync($custom, [], [$shared->id, $required->id]);

        $url = '/?' . http_build_query(['tags' => 'SharedTag, RequiredTag', 'tag_match' => 'all']);

        Option::setUiLanguage(UiLanguage::English);
        $this->get($url)
            ->assertOk()
            ->assertSee($english->work_name)
            ->assertSee($custom->work_name)
            ->assertDontSee($japanese->work_name);

        Option::setUiLanguage(UiLanguage::Japanese);
        $this->get($url)
            ->assertOk()
            ->assertSee($japanese->work_name)
            ->assertSee($custom->work_name)
            ->assertDontSee($english->work_name);
    }

    public function test_index_sorts_by_start_and_finish_date_with_primary_and_secondary_server_side_sort(): void
    {
        $beta = Product::factory()->create([
            'work_name' => 'SORT_DATE_BETA_TOKEN',
            'start_date' => ['year' => '2024', 'month' => '01', 'day' => '01'],
            'end_date' => ['year' => '2024', 'month' => '01', 'day' => '05'],
        ]);

        $alpha = Product::factory()->create([
            'work_name' => 'SORT_DATE_ALPHA_TOKEN',
            'start_date' => ['year' => '2024', 'month' => '01', 'day' => '01'],
            'end_date' => ['year' => '2024', 'month' => '01', 'day' => '03'],
        ]);

        $gamma = Product::factory()->create([
            'work_name' => 'SORT_DATE_GAMMA_TOKEN',
            'start_date' => ['year' => '2023', 'month' => '12', 'day' => '31'],
            'end_date' => ['year' => '2024', 'month' => '02', 'day' => '01'],
        ]);

        $this->get('/?sort_first_field=start_date&sort_first_direction=asc&sort_second_field=end_date&sort_second_direction=desc')
            ->assertOk()
            ->assertSeeInOrder([
                $gamma->work_name,
                $beta->work_name,
                $alpha->work_name,
            ]);
    }

    public function test_index_sorts_by_re_listen_fields_with_primary_and_secondary_server_side_sort(): void
    {
        $beta = Product::factory()->create([
            'work_name' => 'SORT_RELISTEN_BETA_TOKEN',
            'num_re_listen_times' => 3,
            're_listen_value' => 5,
        ]);

        $alpha = Product::factory()->create([
            'work_name' => 'SORT_RELISTEN_ALPHA_TOKEN',
            'num_re_listen_times' => 3,
            're_listen_value' => 2,
        ]);

        $gamma = Product::factory()->create([
            'work_name' => 'SORT_RELISTEN_GAMMA_TOKEN',
            'num_re_listen_times' => 1,
            're_listen_value' => 4,
        ]);

        $this->get('/?sort_first_field=num_re_listen_times&sort_first_direction=asc&sort_second_field=re_listen_value&sort_second_direction=desc')
            ->assertOk()
            ->assertSeeInOrder([
                $gamma->work_name,
                $beta->work_name,
                $alpha->work_name,
            ]);
    }

    public function test_index_shows_empty_state_when_filters_match_nothing(): void
    {
        Product::factory()->create([
            'work_name' => 'EMPTY_STATE_EXISTING_TOKEN',
        ]);

        $this->get('/?title=DOES_NOT_EXIST_TOKEN')
            ->assertOk()
            ->assertSee('Nothing found for the current filters.')
            ->assertDontSee('EMPTY_STATE_EXISTING_TOKEN');
    }

    public function test_tag_library_renders_manager_for_english_and_custom_genres(): void
    {
        $englishGenre = $this->createGenre('Library English Tag', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $customGenre = $this->createGenre('Library Custom Tag', Genre::TYPE_CUSTOM);
        $this->createGenre('Library Japanese Tag', Genre::TYPE_AUTO_GENERATED_JAPANESE);
        $sharedLanguageGenre = $this->createGenre('Library Shared Language Tag', Genre::TYPE_AUTO_GENERATED_ENGLISH);

        $firstProduct = Product::factory()->create([
            'work_name' => 'LIBRARY_TAG_COUNT_FIRST_TOKEN',
        ]);
        $secondProduct = Product::factory()->create([
            'work_name' => 'LIBRARY_TAG_COUNT_SECOND_TOKEN',
        ]);
        $japaneseOnlyProduct = Product::factory()->create([
            'work_name' => 'LIBRARY_TAG_COUNT_JP_ONLY_TOKEN',
        ]);

        $this->attachGenres($firstProduct, [$englishGenre, $customGenre, $sharedLanguageGenre]);
        $this->attachGenres($secondProduct, [$englishGenre]);
        $sharedLanguageGenre->setAttribute('type', Genre::TYPE_AUTO_GENERATED_JAPANESE);
        $this->attachGenres($japaneseOnlyProduct, [$sharedLanguageGenre]);

        $response = $this->from('/?progress=Listening')->get('/tags');

        $response->assertOk()
            ->assertSee('Tag Library')
            ->assertSee('Quick Add')
            ->assertSee('css/content-page.css', false)
            ->assertSee('css/autocomplete.css', false)
            ->assertSee('css/title-tooltips.css', false)
            ->assertSee('scripts/title-tooltips.js', false)
            ->assertDontSee('css/index.css', false)
            ->assertSeeLivewire(TagLibraryManager::class)
            ->assertDontSee('Library Japanese Tag')
            ->assertSee('data-list-menu-toggle', false)
            ->assertSee('data-list-menu-overlay', false)
            ->assertSee('href="/create"', false)
            ->assertDontSee('hero__back', false);

        $this->get('/?genre=' . $sharedLanguageGenre->getKey())
            ->assertOk()
            ->assertSee($firstProduct->work_name)
            ->assertDontSee($japaneseOnlyProduct->work_name);
    }

    public function test_create_renders_form_page(): void
    {
        $this->get('/create')
            ->assertOk()
            ->assertSee('class="product-form-theme-black"', false)
            ->assertDontSee('class="dark-mode"', false)
            ->assertSee('Add by Product Code')
            ->assertSee('DLSite Create')
            ->assertSee('Custom Create')
            ->assertSee('width=device-width, initial-scale=1', false)
            ->assertSee('css/title-tooltips.css', false)
            ->assertSee('scripts/title-tooltips.js', false)
            ->assertSee('data-dlsite-fetch-form', false)
            ->assertSee('data-dlsite-fetch-status', false)
            ->assertSee('role="status"', false)
            ->assertSee('aria-live="polite" hidden', false)
            ->assertSee('Data is being fetched...')
            ->assertSee('value="Add work"', false)
            ->assertSee('scripts/dlsite-create-status.js', false)
            ->assertSee('Custom Tags')
            ->assertSee('name="id"', false)
            ->assertSee('placeholder="RJ01234567 / BJ0123456 / VJ0123456"', false)
            ->assertDontSee('name="return_route"', false)
            ->assertSee('href="http://localhost"', false)
            ->assertSee('id="add_start_date_month"', false)
            ->assertSee('id="add_finish_date_month"', false)
            ->assertDontSee('name="age_category"', false)
            ->assertDontSee('name="work_image"', false)
            ->assertDontSee('name="sample_images[]"', false);
    }

    public function test_create_renders_selected_cherry_form_theme(): void
    {
        Option::setProductFormTheme(Option::PRODUCT_FORM_THEME_CHERRY);

        $this->get('/create')
            ->assertOk()
            ->assertSee('class="product-form-theme-cherry"', false)
            ->assertDontSee('class="dark-mode"', false);
    }

    public function test_custom_create_renders_form_page(): void
    {
        Option::setProductFormTheme(Option::PRODUCT_FORM_THEME_CHERRY);

        $this->get('/create/custom')
            ->assertOk()
            ->assertSee('class="product-form-theme-cherry"', false)
            ->assertDontSee('class="dark-mode"', false)
            ->assertSee('Add Manually')
            ->assertSee('DLSite Create')
            ->assertSee('Custom Create')
            ->assertSee('/store/custom', false)
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('name="id"', false)
            ->assertSee('placeholder="RJ01234567 / BJ0123456 / VJ0123456"', false)
            ->assertSee('name="work_name"', false)
            ->assertSee('name="age_category"', false)
            ->assertSee('id="age_category" name="age_category" class="form-control"', false)
            ->assertSee('name="work_image"', false)
            ->assertSee('name="sample_images[]"', false)
            ->assertSee('scripts/product-image-editor.js', false)
            ->assertSee('index-image-viewer-dialog', false)
            ->assertSee('Select age category');
    }

    public function test_create_default_field_layout_order_matches_existing_form(): void
    {
        $this->get('/create')
            ->assertOk()
            ->assertSeeInOrder([
                'name="id"',
                'name="progress"',
                'name="score"',
                'name="series"',
                'name="work_name"',
                'name="localized_title"',
                'name="genre_custom"',
                'name="notes"',
                'name="add[start_date][month]"',
                'name="add[finish_date][month]"',
                'name="add[num_re_listen_times]"',
                'name="add[re_listen_value]"',
                'name="add[priority]"',
            ], false);
    }

    public function test_custom_create_default_field_layout_order_matches_existing_form(): void
    {
        $this->get('/create/custom')
            ->assertOk()
            ->assertSeeInOrder([
                'name="id"',
                'name="progress"',
                'name="score"',
                'name="series"',
                'name="work_name"',
                'name="localized_title"',
                'name="genre_custom"',
                'name="notes"',
                'name="age_category"',
                'name="work_image"',
                'name="sample_images[]"',
                'name="add[start_date][month]"',
                'name="add[finish_date][month]"',
                'name="add[num_re_listen_times]"',
                'name="add[re_listen_value]"',
                'name="add[priority]"',
            ], false);
    }

    public function test_quick_add_layout_can_hide_optional_fields_and_keep_required_product_code_visible(): void
    {
        Option::setQuickAddFieldLayout([
            ['field' => ProductField::ProductCode->value, 'visible' => false],
            ['field' => ProductField::Priority->value, 'visible' => true],
            ['field' => ProductField::Notes->value, 'visible' => false],
        ]);

        $this->get('/create')
            ->assertOk()
            ->assertSee('name="id"', false)
            ->assertSeeInOrder(['Product Code or Link', 'Priority'])
            ->assertDontSee('name="notes"', false);
    }

    public function test_custom_quick_add_layout_can_hide_optional_fields_and_keep_required_fields_visible(): void
    {
        Option::setCustomQuickAddFieldLayout([
            ['field' => ProductField::ProductCode->value, 'visible' => false],
            ['field' => ProductField::Title->value, 'visible' => false],
            ['field' => ProductField::AgeCategory->value, 'visible' => false],
            ['field' => ProductField::Image->value, 'visible' => false],
            ['field' => ProductField::SampleImages->value, 'visible' => false],
            ['field' => ProductField::Notes->value, 'visible' => false],
            ['field' => ProductField::Priority->value, 'visible' => true],
        ]);

        $this->get('/create/custom')
            ->assertOk()
            ->assertSee('name="id"', false)
            ->assertSee('name="work_name"', false)
            ->assertSee('name="age_category"', false)
            ->assertDontSee('name="work_image"', false)
            ->assertSeeInOrder([
                'Product Code or Link',
                'Japanese Title',
                'Age Category',
                'Priority',
            ])
            ->assertDontSee('name="sample_images[]"', false)
            ->assertDontSee('name="notes"', false);
    }

    public function test_custom_create_metadata_fields_render_compact_age_and_placeholders(): void
    {
        Option::setCustomQuickAddFieldLayout([
            ['field' => ProductField::AgeCategory->value, 'visible' => true],
            ['field' => ProductField::Circle->value, 'visible' => true],
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true],
        ]);

        $this->get('/create/custom')
            ->assertOk()
            ->assertSee('id="age_category" name="age_category" class="form-control"', false)
            ->assertDontSee('id="age_category" name="age_category" class="form-control form-field-long"', false)
            ->assertSee('placeholder="Circle name"', false)
            ->assertSee('placeholder="Japanese description"', false)
            ->assertSee('placeholder="English Description"', false);
    }

    public function test_create_preserves_index_return_state_for_go_back_and_mode_switch(): void
    {
        $query = http_build_query([
            'return_query' => [
                'progress' => 'Listening',
                'search' => 'rain',
                'page' => '3',
            ],
        ]);

        $this->get("/create?{$query}")
            ->assertOk()
            ->assertDontSee('name="return_route"', false)
            ->assertSeeInOrder(['name="return_query[search]"', 'value="rain"'], false)
            ->assertSeeInOrder(['name="return_query[progress]"', 'value="Listening"'], false)
            ->assertSeeInOrder(['name="return_query[page]"', 'value="3"'], false)
            ->assertSee('name="return_url" value="http://localhost"', false)
            ->assertSee('href="http://localhost"', false)
            ->assertSee('href="/create/custom?return_url=http%3A%2F%2Flocalhost&amp;return_query%5Bsearch%5D=rain&amp;return_query%5Bprogress%5D=Listening&amp;return_query%5Bpage%5D=3"', false);
    }

    public function test_modal_create_preserves_marker_across_forms_and_mode_switches(): void
    {
        $this->get('/create?modal=1')
            ->assertOk()
            ->assertSee('name="modal" value="1"', false)
            ->assertSee('data-work-form-modal-cancel', false)
            ->assertSee('scripts/work-form-frame.js', false)
            ->assertSee('modal=1', false)
            ->assertDontSee('>Go back<', false);

        $this->get('/create/custom?modal=1')
            ->assertOk()
            ->assertSee('name="modal" value="1"', false)
            ->assertSee('data-work-form-modal-cancel', false)
            ->assertSee('modal=1', false);
    }

    public function test_modal_create_validation_redirect_keeps_modal_url(): void
    {
        $this->from('/create/custom?modal=1')
            ->post('/store/custom', ['metadata_language' => DlsiteLanguage::English->value, 'modal' => '1'])
            ->assertRedirect('/create/custom?modal=1')
            ->assertSessionHasErrors(['id' => 'Enter a product code or a link containing one.'])
            ->assertSessionHasErrors(['id', 'work_name', 'age_category']);
    }

    public function test_create_go_back_uses_same_site_previous_url(): void
    {
        $this->from('/tags')->get('/create')
            ->assertOk()
            ->assertDontSee('name="return_route"', false)
            ->assertDontSee('name="return_query[search]"', false)
            ->assertDontSee('name="return_query[progress]"', false)
            ->assertSee('href="http://localhost/tags"', false)
            ->assertSee('href="/create/custom?return_url=http%3A%2F%2Flocalhost%2Ftags"', false);
    }

    public function test_create_go_back_ignores_malformed_return_url_input(): void
    {
        $query = http_build_query([
            'return_url' => [
                'bad' => 'http://localhost/create',
            ],
            'return_query' => [
                'progress' => 'Listening',
            ],
        ]);

        $this->from('/tags')->get("/create?{$query}")
            ->assertOk()
            ->assertSee('name="return_url" value="http://localhost/tags"', false)
            ->assertSee('href="http://localhost/tags"', false)
            ->assertSee('href="/create/custom?return_url=http%3A%2F%2Flocalhost%2Ftags&amp;return_query%5Bprogress%5D=Listening"', false)
            ->assertDontSee('return_url%5Bbad%5D', false);

        $this->from('/tags')->get('/create?return_url=https%3A%2F%2Fexample.com%2F')
            ->assertOk()
            ->assertSee('href="http://localhost/tags"', false)
            ->assertDontSee('href="https://example.com/"', false);
    }

    public function test_create_mode_switch_preserves_original_go_back_url(): void
    {
        $query = http_build_query([
            'return_url' => 'http://localhost/tags',
            'return_query' => [
                'progress' => 'Listening',
            ],
        ]);

        $this->from('/create')->get("/create/custom?{$query}")
            ->assertOk()
            ->assertSee('name="return_url" value="http://localhost/tags"', false)
            ->assertSee('href="http://localhost/tags"', false)
            ->assertSee('href="/create?return_url=http%3A%2F%2Flocalhost%2Ftags&amp;return_query%5Bprogress%5D=Listening"', false)
            ->assertDontSee('href="http://localhost/create"', false);
    }

    public function test_create_preserves_go_back_target_after_scraper_validation_error(): void
    {
        Process::fake([
            '*' => Process::result(
                errorOutput: 'dlsite.work.deleted_or_missing',
                exitCode: 2,
            ),
        ])->preventStrayProcesses();

        $this->followingRedirects()
            ->from('/create')
            ->post('/store', [
                'metadata_language' => DlsiteLanguage::English->value,
                'id' => 'RJ000000404',
                'return_url' => 'http://localhost/?progress=Listening',
                'return_query' => [
                    'progress' => 'Listening',
                    'search' => 'rain',
                ],
            ])
            ->assertOk()
            ->assertSee('This work was deleted or could not be found on DLsite')
            ->assertSee(
                'data-dlsite-fetch-status role="status" aria-live="polite" hidden',
                false,
            )
            ->assertSee('class="text-error"', false)
            ->assertSee('name="return_url" value="http://localhost/?progress=Listening"', false)
            ->assertSeeInOrder(['name="return_query[search]"', 'value="rain"'], false)
            ->assertSeeInOrder(['name="return_query[progress]"', 'value="Listening"'], false)
            ->assertSee('href="http://localhost/?progress=Listening"', false)
            ->assertDontSee('href="http://localhost/create"', false);
    }

    #[DataProvider('unexpectedQuickAddFetchFailures')]
    public function test_create_returns_to_the_form_after_unexpected_fetch_failures(
        bool $modal,
        bool $invalidManifest,
    ): void {
        Storage::fake('local');
        Storage::fake('public');
        $message = $invalidManifest
            ? 'DLsite work fetch returned an invalid manifest.'
            : 'Temporary network failure';
        Process::fake([
            '*' => $invalidManifest
                ? Process::result(output: 'invalid manifest')
                : Process::result(errorOutput: "  {$message}\n", exitCode: 1),
        ])->preventStrayProcesses();
        $createUrl = $modal ? '/create?modal=1' : '/create';

        $this->from($createUrl)
            ->post('/store', [
                'metadata_language' => DlsiteLanguage::English->value,
                'id' => 'RJ000000406',
                'notes' => 'Keep my entered notes',
                'modal' => $modal ? '1' : '0',
                'return_url' => 'http://localhost/tags',
            ])
            ->assertRedirect($createUrl)
            ->assertSessionHasErrors(['id' => $message])
            ->assertSessionHasInput('id', 'RJ000000406')
            ->assertSessionHasInput('notes', 'Keep my entered notes')
            ->assertSessionHasInput('return_url', 'http://localhost/tags');

        $this->get($createUrl)
            ->assertOk()
            ->assertSee($message)
            ->assertSee('Keep my entered notes')
            ->assertSee('name="return_url" value="http://localhost/tags"', false);

        $this->assertDatabaseMissing('products', ['id' => 'RJ000000406']);
        Process::assertRanTimes(fn(): bool => true, $invalidManifest ? 1 : 5);
    }

    public static function unexpectedQuickAddFetchFailures(): array
    {
        return [
            'standalone scraper failure' => [false, false],
            'modal scraper failure' => [true, false],
            'standalone invalid manifest' => [false, true],
            'modal invalid manifest' => [true, true],
        ];
    }

    public function test_create_translates_error_codes_and_preserves_unknown_scraper_errors(): void
    {
        Option::setUiLanguage(UiLanguage::Japanese);

        foreach (
            [
                'dlsite.work.geo_blocked' => '地域制限によりアクセスできないDLsite作品',
                'dlsite.work.deleted_or_missing' => 'この作品は削除されたか、DLsiteで見つかりませんでした。',
                'dlsite.work.missing' => 'この作品はDLsiteで見つかりませんでした。',
                'dlsite.fetch.json_missing' => 'DLsite作品データの取得でJSONファイルが作成されませんでした。',
                'dlsite.fetch.invalid_json' => 'DLsite作品データの取得で無効なJSONが返されました。',
                'dlsite.fetch.invalid_manifest' => 'DLsite作品データの取得で無効なマニフェストが返されました。',
                'dlsite.work.missing_product_id' => 'DLsite作品データに作品IDがありません。',
                'dlsite.fetch.failed' => 'DLsite情報の取得に失敗しました。',
                'dlsite.import.failed' => 'DLsiteからのインポートに失敗しました。',
            ] as $stderr => $localized
        ) {
            Process::fake([
                '*' => Process::result(errorOutput: $stderr, exitCode: 2),
            ])->preventStrayProcesses();

            $this->from('/create')
                ->post('/store', ['metadata_language' => DlsiteLanguage::English->value, 'id' => 'RJ000000405'])
                ->assertSessionHasErrors(['id' => $localized]);
        }

        foreach (['Pending', 'validation', 'Unexpected scraper detail'] as $stderr) {
            Process::fake([
                '*' => Process::result(errorOutput: $stderr, exitCode: 2),
            ])->preventStrayProcesses();

            $this->from('/create')
                ->post('/store', ['metadata_language' => DlsiteLanguage::English->value, 'id' => 'RJ000000405'])
                ->assertSessionHasErrors(['id' => $stderr]);
        }
    }

    public function test_create_go_back_rejects_external_previous_url(): void
    {
        $this->withHeader('referer', 'https://example.com/tags')
            ->get('/create')
            ->assertOk()
            ->assertSee('href="http://localhost"', false)
            ->assertDontSee('href="https://example.com/tags"', false);
    }

    public function test_create_renders_enum_backed_select_labels(): void
    {
        $response = $this->get('/create');

        $response->assertOk();

        foreach (ProductProgress::visibleOptions() as $value => $label) {
            $response->assertSee('value="' . e($value) . '"', false);
            $response->assertSee($label);
        }

        foreach (ProductScore::options() as $value => $label) {
            $response->assertSee('value="' . e($value) . '"', false);
            $response->assertSee($label);
        }

        foreach (ProductPriority::options() as $value => $label) {
            $response->assertSee('value="' . e($value) . '"', false);
            $response->assertSee($label);
        }

        foreach (ProductReListenValue::options() as $value => $label) {
            $response->assertSee('value="' . e($value) . '"', false);
            $response->assertSee($label);
        }
    }

    public function test_edit_renders_form_page_for_existing_product(): void
    {
        $japaneseGenre = $this->createGenre('JP_ONLY_GUIDANCE_TOKEN', Genre::TYPE_AUTO_GENERATED_JAPANESE);
        $englishGenre = $this->createGenre('Sleep Guidance EN', Genre::TYPE_AUTO_GENERATED_ENGLISH);

        $product = Product::factory()->withTitles('EDIT_VIEW_NAME_TOKEN', 'EDIT_VIEW_EN_TOKEN')->create([
            'notes' => 'EDIT_VIEW_NOTES_TOKEN',
        ]);
        $this->attachGenres($product, [$japaneseGenre, $englishGenre]);

        $query = http_build_query([
            'return_query' => [
                'progress' => 'Listening',
            ],
            'return_fragment' => $product->id,
        ]);

        $this->get("/edit/{$product->id}?{$query}")
            ->assertOk()
            ->assertViewIs('Edit')
            ->assertViewHas('product', fn(Product $shown): bool => $shown->is($product) && ! $shown->relationLoaded('localizations'))
            ->assertViewHas('localizedTitle', 'EDIT_VIEW_EN_TOKEN')
            ->assertViewHas('returnQuery', ['progress' => ProductProgress::Listening->value])
            ->assertViewHas('returnFragment', $product->id)
            ->assertSee('action="' . route('products.update', $product) . '"', false)
            ->assertSee($product->id)
            ->assertSee($product->work_name)
            ->assertSee($product->localizations()->where('locale', 'en')->value('title'))
            ->assertDontSee('name="work_image"', false)
            ->assertDontSee('name="sample_images[]"', false)
            ->assertSee('index-image-viewer-dialog', false)
            ->assertSeeInOrder([
                'name="progress"',
                'name="score"',
                'name="series"',
                'name="work_name"',
                'name="localized_title"',
                'name="genre_custom"',
                'name="notes"',
                'name="add[start_date][month]"',
                'name="add[finish_date][month]"',
                'name="add[num_re_listen_times]"',
                'name="add[re_listen_value]"',
                'name="add[priority]"',
            ], false)
            ->assertDontSee('name="age_category"', false)
            ->assertSee('Sleep Guidance EN')
            ->assertDontSee('JP_ONLY_GUIDANCE_TOKEN')
            ->assertSee($product->notes)
            ->assertDontSee('name="return_route"', false)
            ->assertSee('name="return_query[progress]"', false)
            ->assertSee('name="return_fragment"', false)
            ->assertSee('href="/?progress=Listening#' . $product->id . '"', false)
            ->assertDontSee('name="redirect"', false);
    }

    public function test_edit_renders_selected_cherry_form_theme(): void
    {
        Option::setProductFormTheme(Option::PRODUCT_FORM_THEME_CHERRY);

        $product = Product::factory()->create();

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('class="product-form-theme-cherry"', false)
            ->assertDontSee('class="dark-mode"', false);
    }

    public function test_modal_edit_marks_update_and_delete_forms_and_renders_close_action(): void
    {
        $product = Product::factory()->create();

        $response = $this->get("/edit/{$product->id}?modal=1");

        $response->assertOk()
            ->assertSee('data-work-form-modal-cancel', false)
            ->assertSee('scripts/work-form-frame.js', false)
            ->assertDontSee('>Go back<', false);

        $this->assertSame(2, substr_count($response->getContent(), 'name="modal" value="1"'));
    }

    public function test_edit_renders_readonly_description_from_prepared_value(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true, 'editable' => false],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true, 'editable' => false],
        ]);

        $product = Product::factory()->withEnglishDescription('READONLY_EN_DESCRIPTION_TOKEN')->create([
            'work_name' => 'READONLY_DESCRIPTION_EDIT_TOKEN',
            'description' => 'READONLY_JP_DESCRIPTION_TOKEN',
        ]);

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('Japanese Description')
            ->assertSee('English Description')
            ->assertSee('READONLY_JP_DESCRIPTION_TOKEN')
            ->assertSee('READONLY_EN_DESCRIPTION_TOKEN')
            ->assertSee('readonly', false)
            ->assertDontSee('name="description"', false)
            ->assertDontSee('name="description_localized"', false);
    }

    public function test_edit_layout_can_hide_new_configurable_edit_rows(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::Notes->value, 'visible' => false, 'editable' => false],
            ['field' => ProductField::StartDate->value, 'visible' => false, 'editable' => false],
            ['field' => ProductField::FinishDate->value, 'visible' => false, 'editable' => false],
            ['field' => ProductField::TotalTimesReListened->value, 'visible' => false, 'editable' => false],
            ['field' => ProductField::ReListenValue->value, 'visible' => false, 'editable' => false],
            ['field' => ProductField::Priority->value, 'visible' => false, 'editable' => false],
        ]);

        $product = Product::factory()->withEnglishDescription(null)->create([
            'work_name' => 'HIDDEN_EDIT_ROWS_TOKEN',
            'notes' => 'HIDDEN_NOTES_SHOULD_NOT_RENDER',
        ]);

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertDontSee('name="notes"', false)
            ->assertDontSee('name="add[start_date][month]"', false)
            ->assertDontSee('name="add[finish_date][month]"', false)
            ->assertDontSee('name="add[num_re_listen_times]"', false)
            ->assertDontSee('name="add[re_listen_value]"', false)
            ->assertDontSee('name="add[priority]"', false)
            ->assertDontSee('HIDDEN_NOTES_SHOULD_NOT_RENDER');
    }

    public function test_editable_metadata_fields_save_product_and_creator_values(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::ProductFormat->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::Circle->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::Publisher->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::Brand->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::Scenario->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::VoiceActor->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::Illustration->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::Author->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true, 'editable' => true],
        ]);

        $product = Product::factory()->create([
            'work_name' => 'EDITABLE_METADATA_TOKEN',
            'product_format' => ['ADV', 'SND', 'MS2', 'custom:Audiobook'],
            'circle' => 'Old Circle',
            'publisher' => 'Old Publisher',
            'brand' => 'Old Brand',
            'maker_id' => null,
            'description' => null,
        ]);

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('name="product_format"', false)
            ->assertSee('Adventure, Voice, Music, Audiobook')
            ->assertSee('name="circle"', false)
            ->assertSee('name="publisher"', false)
            ->assertSee('name="brand"', false)
            ->assertSee('placeholder="Circle name"', false)
            ->assertSee('name="maker_id"', false)
            ->assertSee('name="scenario"', false)
            ->assertSee('name="voice_actor"', false)
            ->assertSee('name="illustration"', false)
            ->assertSee('name="author"', false)
            ->assertSee('name="description"', false)
            ->assertSee('name="description_localized"', false)
            ->assertSee('placeholder="Japanese description"', false)
            ->assertSee('placeholder="English Description"', false);

        $this->post("/update/{$product->id}", [
            'metadata_language' => DlsiteLanguage::English->value,
            'work_name' => $product->work_name,
            'product_format' => 'Video, Voice, Music, Publication, Audiobook',
            'circle' => 'New Circle',
            'publisher' => 'New Publisher',
            'brand' => 'New Brand',
            'maker_id' => 'RG_EDITABLE_METADATA',
            'scenario' => 'Scenario One, Scenario Two',
            'voice_actor' => 'Voice One',
            'illustration' => 'Illustration One',
            'author' => 'Author One',
            'description' => 'Japanese metadata description',
            'description_localized' => 'English metadata description',
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $namesByRole = app(ProductContributorSync::class)->namesByRole($product);

        $this->assertSame(['MOV', 'SND', 'MS2', 'PBC', 'custom:Audiobook'], $product->product_format);
        $this->assertSame('New Circle', $product->circle);
        $this->assertSame('New Publisher', $product->publisher);
        $this->assertSame('New Brand', $product->brand);
        $this->assertSame('RG_EDITABLE_METADATA', $product->maker_id);
        $this->assertSame('Japanese metadata description', $product->description);
        $this->assertSame('English metadata description', $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('description'));
        $this->assertSame(['New Circle'], $namesByRole[ProductContributorRole::Circle->value]);
        $this->assertSame(['Scenario One', 'Scenario Two'], $namesByRole[ProductContributorRole::Scenario->value]);
        $this->assertSame(['Voice One'], $namesByRole[ProductContributorRole::VoiceActor->value]);
        $this->assertSame(['Illustration One'], $namesByRole[ProductContributorRole::Illustration->value]);
        $this->assertSame(['Author One'], $namesByRole[ProductContributorRole::Author->value]);
        $this->assertDatabaseHas('contributors', [
            'name' => 'New Circle',
            'maker_id' => 'RG_EDITABLE_METADATA',
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'product_format' => '',
        ])->assertSessionHasNoErrors();

        $this->assertNull($product->fresh()->product_format);
    }

    public function test_editable_product_format_preserves_custom_values_containing_commas(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::ProductFormat->value, 'visible' => true, 'editable' => true],
        ]);

        $product = Product::factory()->create([
            'work_name' => 'PRODUCT_FORMAT_COMMA_TOKEN',
            'product_format' => ['ADV', 'custom:Audio, Visual'],
        ]);

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('Adventure, "Audio, Visual"');

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'product_format' => 'Adventure, "Audio, Visual"',
        ])->assertSessionHasNoErrors();

        $this->assertSame(
            ['ADV', 'custom:Audio, Visual'],
            $product->fresh()->product_format,
        );
    }

    public function test_product_format_validation_message_is_localized(): void
    {
        Option::setUiLanguage(UiLanguage::Japanese);
        Option::setEditFieldLayout([
            ['field' => ProductField::ProductFormat->value, 'visible' => true, 'editable' => true],
        ]);

        $product = Product::factory()->create([
            'work_name' => 'PRODUCT_FORMAT_VALIDATION_TOKEN',
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'product_format' => "Invalid\nFormat",
        ])->assertSessionHasErrors([
            'product_format.0' => '作品形式の値が無効です。',
        ]);
    }

    public function test_japanese_metadata_language_hides_extra_localized_title_and_description_fields(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);
        Option::setEditFieldLayout([
            ['field' => ProductField::Title->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true, 'editable' => true],
        ]);

        $product = Product::factory()
            ->withTitles('Japanese title', 'English title')
            ->withEnglishDescription('English description')
            ->create(['description' => 'Japanese description']);

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSeeInOrder([
                'name="metadata_language"',
                'value="ja"',
            ], false)
            ->assertSee('name="work_name"', false)
            ->assertSee('name="description"', false)
            ->assertDontSee('name="localized_title"', false)
            ->assertDontSee('name="description_localized"', false);
    }

    public function test_updating_selected_localization_preserves_other_locale_rows(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::English);
        Option::setEditFieldLayout([
            ['field' => ProductField::Title->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true, 'editable' => true],
        ]);

        $product = Product::factory()->withTitles('Japanese title', 'Old English title')->create();
        $product->syncLocalization('en', ['description' => 'Old English description']);
        $product->syncLocalization('x-test', [
            'title' => 'Unregistered title',
            'description' => 'Unregistered description',
        ]);

        $this->post("/update/{$product->id}", [
            'metadata_language' => DlsiteLanguage::English->value,
            'work_name' => $product->work_name,
            'localized_title' => 'New English title',
            'description_localized' => 'New English description',
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame('New English title', $product->localizations()->where('locale', 'en')->value('title'));
        $this->assertSame('New English description', $product->localizations()->where('locale', 'en')->value('description'));
        $this->assertSame('Unregistered title', $product->localizations()->where('locale', 'x-test')->value('title'));
        $this->assertSame('Unregistered description', $product->localizations()->where('locale', 'x-test')->value('description'));
    }

    public function test_update_preserves_explicit_localized_description_equal_to_japanese(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true, 'editable' => true],
        ]);

        $product = Product::factory()->withEnglishDescription('Old English description')->create([
            'work_name' => 'DUPLICATE_DESCRIPTION_TOKEN',
            'description' => 'Old Japanese description',
        ]);

        $this->post("/update/{$product->id}", [
            'metadata_language' => DlsiteLanguage::English->value,
            'work_name' => $product->work_name,
            'description' => 'Same description',
            'description_localized' => 'Same description',
        ])->assertSessionHasNoErrors();

        $product->refresh();

        $this->assertSame('Same description', $product->description);
        $this->assertSame('Same description', $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('description'));
    }

    public function test_update_preserves_explicit_localized_description_equal_to_hidden_japanese(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => false, 'editable' => false],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true, 'editable' => true],
        ]);

        $product = Product::factory()->withEnglishDescription('Old English description')->create([
            'work_name' => 'DUPLICATE_HIDDEN_JP_DESCRIPTION_TOKEN',
            'description' => 'Stored duplicate description',
        ]);

        $this->post("/update/{$product->id}", [
            'metadata_language' => DlsiteLanguage::English->value,
            'work_name' => $product->work_name,
            'description_localized' => 'Stored duplicate description',
        ])->assertSessionHasNoErrors();

        $product->refresh();

        $this->assertSame('Stored duplicate description', $product->description);
        $this->assertSame('Stored duplicate description', $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('description'));
    }

    public function test_update_preserves_hidden_and_readonly_split_descriptions(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => false, 'editable' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true, 'editable' => false],
        ]);

        $product = Product::factory()->withEnglishDescription('Stored English description')->create([
            'work_name' => 'PRESERVE_SPLIT_DESCRIPTION_TOKEN',
            'description' => 'Stored Japanese description',
        ]);

        $this->post("/update/{$product->id}", [
            'metadata_language' => DlsiteLanguage::English->value,
            'work_name' => $product->work_name,
            'description' => 'Malicious hidden Japanese overwrite',
            'description_localized' => 'Malicious readonly English overwrite',
        ])->assertSessionHasNoErrors();

        $product->refresh();

        $this->assertSame('Stored Japanese description', $product->description);
        $this->assertSame('Stored English description', $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('description'));
    }

    public function test_edit_defaults_go_back_fragment_to_current_product_when_not_provided(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'EDIT_DEFAULT_FRAGMENT_TOKEN',
        ]);

        $this->get("/edit/{$product->id}?return_query[progress]=Listening")
            ->assertOk()
            ->assertSee('name="return_fragment" value="' . $product->id . '"', false)
            ->assertSee('href="/?progress=Listening#' . $product->id . '"', false);
    }

    public function test_edit_prefills_comma_custom_tags_as_quoted_csv(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'EDIT_TAG_PREFILL_TOKEN',
        ]);
        $this->attachGenres($product, [
            $this->createGenre('Junior / Senior (at work, school, etc)', Genre::TYPE_CUSTOM),
            $this->createGenre('Office Lady', Genre::TYPE_CUSTOM),
        ]);

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('name="genre_custom"', false)
            ->assertSee('"Junior / Senior (at work, school, etc)", Office Lady');
    }

    #[DataProvider('fetchedTagRenderingProvider')]
    public function test_edit_shows_the_selected_metadata_and_saves_only_that_language(DlsiteLanguage $selected, bool $editable): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage($selected);
        Option::setEditFieldLayout([
            ['field' => ProductField::Title->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::Tags->value, 'visible' => true, 'editable' => false],
            ['field' => ProductField::FetchedTags->value, 'visible' => true, 'editable' => $editable],
        ]);
        $locales = $this->workLocales('RJ123456', 'Stored');
        $product = $this->createLocalizedWork($locales);
        $code = $selected->value;
        $response = $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('Fetched Tags')
            ->assertSee('Custom tag')
            ->assertSeeInOrder(['name="metadata_language"', 'value="' . $code . '"'], false);
        foreach ($locales as $locale => $fields) {
            if ($locale === $code) {
                $response->assertSee($fields['genre'][0])->assertSee($fields['work_name'])->assertSee($fields['description']);
            } else {
                $response->assertDontSee($fields['genre'][0]);
            }
        }
        if (! $editable) {
            $response->assertDontSee('name="genre_fetched"', false);

            return;
        }

        $response->assertSee('name="genre_fetched"', false);
        $replacement = $this->workLocales($product->id, 'Edited')[$code];
        $changes = $selected === DlsiteLanguage::Japanese
            ? ['work_name' => $replacement['work_name'], 'description' => $replacement['description']]
            : [
                'work_name' => $product->work_name,
                'localized_title' => $replacement['work_name'],
                'description_localized' => $replacement['description'],
            ];
        $this->post("/update/{$product->id}", [
            ...$changes,
            'metadata_language' => $code,
            'genre_fetched' => $replacement['genre'][0],
        ])->assertSessionHasNoErrors();

        $locales[$code] = $replacement;
        $this->assertStoredWorkLocales($product, $locales);
        $this->assertSame(['Custom tag'], $product->customGenres()->pluck('title')->all());
    }

    public function test_edit_readonly_tags_use_colors_only_when_surface_is_enabled(): void
    {
        $englishGenre = $this->createGenre('READONLY_COLORED_TAG_TOKEN', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        Genre::query()->whereKey($englishGenre->getKey())->update([
            'color' => '#aa3366',
            'text_color' => '#111111',
        ]);
        $product = Product::factory()->create([
            'work_name' => 'READONLY_COLORED_EDIT_TOKEN',
        ]);
        $this->attachGenres($product, [$englishGenre]);

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('READONLY_COLORED_TAG_TOKEN')
            ->assertDontSee('readonly-tag-chip--background-colored', false)
            ->assertDontSee('readonly-tag-chip--text-colored', false)
            ->assertDontSee('--tag-color: #aa3366;', false)
            ->assertDontSee('--tag-text-color: #111111;', false);

        Option::setTagColorSurfaces([Option::TAG_COLOR_SURFACE_EDIT_READONLY => true]);

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('READONLY_COLORED_TAG_TOKEN')
            ->assertSee('readonly-tag-text-field', false)
            ->assertSee('readonly-tag-text', false)
            ->assertSee('readonly-tag-text--background-colored', false)
            ->assertSee('readonly-tag-text--font-colored', false)
            ->assertDontSee('readonly-tag-chip', false)
            ->assertSee('--tag-color: #aa3366;', false)
            ->assertSee('--tag-text-color: #111111;', false);
    }

    public function test_edit_readonly_tag_background_and_font_colors_render_independently(): void
    {
        Option::setTagColorSurfaces([Option::TAG_COLOR_SURFACE_EDIT_READONLY => true]);

        $backgroundOnly = $this->createGenre('READONLY_BACKGROUND_ONLY_TAG', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        Genre::query()->whereKey($backgroundOnly->getKey())->update([
            'color' => '#aa3366',
            'text_color' => null,
        ]);
        $fontOnly = $this->createGenre('READONLY_FONT_ONLY_TAG', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        Genre::query()->whereKey($fontOnly->getKey())->update([
            'color' => null,
            'text_color' => '#111111',
        ]);
        $product = Product::factory()->create([
            'work_name' => 'READONLY_INDEPENDENT_COLORS_TOKEN',
        ]);
        $this->attachGenres($product, [$backgroundOnly, $fontOnly]);

        $response = $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('READONLY_BACKGROUND_ONLY_TAG')
            ->assertSee('READONLY_FONT_ONLY_TAG')
            ->assertSee('readonly-tag-text-field', false)
            ->assertSee('readonly-tag-text--background-colored', false)
            ->assertSee('readonly-tag-text--font-colored', false);

        $html = $response->getContent();

        $this->assertStringContainsString('--tag-color: #aa3366;', $html);
        $this->assertStringContainsString('--tag-text-color: #111111;', $html);
        $this->assertStringNotContainsString('readonly-tag-chip', $html);
    }

    public function test_edit_readonly_genres_keep_inline_text_field_layout_when_colors_are_enabled(): void
    {
        Option::setTagColorSurfaces([Option::TAG_COLOR_SURFACE_EDIT_READONLY => true]);

        $firstGenre = $this->createGenre('READONLY_INLINE_FIRST_TAG', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $secondGenre = $this->createGenre('READONLY_INLINE_SECOND_TAG', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $product = Product::factory()->create([
            'work_name' => 'READONLY_INLINE_LAYOUT_TOKEN',
        ]);
        $this->attachGenres($product, [$firstGenre, $secondGenre]);

        $response = $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('Fetched Tags')
            ->assertSee('READONLY_INLINE_FIRST_TAG')
            ->assertSee('READONLY_INLINE_SECOND_TAG')
            ->assertSee(', ', false)
            ->assertDontSee('readonly-tag-chips', false)
            ->assertDontSee('readonly-tag-chip', false);
    }

    public function test_custom_tag_only_update_does_not_query_fetched_tag_language_options_separately(): void
    {
        $this->setTagEditLayout(visible: true, customEditable: true, fetchedEditable: false);
        $product = Product::factory()->create([
            'work_name' => 'CUSTOM_ONLY_TAG_UPDATE',
        ]);

        $metadataLanguageQueries = [];
        DB::listen(function ($query) use (&$metadataLanguageQueries): void {
            $bindings = array_map('strval', $query->bindings);

            // Return navigation loads these options in the existing Index settings batch.
            if (in_array(Option::INDEX_PER_PAGE, $bindings, true)) {
                return;
            }

            if (array_intersect([
                Option::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
                Option::DLSITE_METADATA_LANGUAGE,
            ], $bindings) !== []) {
                $metadataLanguageQueries[] = $query->sql;
            }
        });

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'genre_custom' => 'CUSTOM_ONLY_TAG',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([], $metadataLanguageQueries, implode("\n", $metadataLanguageQueries));
        $this->assertSame(['CUSTOM_ONLY_TAG'], $product->customGenres()->pluck('title')->all());
    }

    public function test_submitted_metadata_language_does_not_query_metadata_language_options(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'SUBMITTED_METADATA_LANGUAGE_QUERY_TEST',
        ]);

        $metadataLanguageQueries = [];
        DB::listen(function ($query) use (&$metadataLanguageQueries): void {
            $bindings = array_map('strval', $query->bindings);

            // Return navigation legitimately loads these values in the Index settings batch.
            if (in_array(Option::INDEX_PER_PAGE, $bindings, true)) {
                return;
            }

            if (array_intersect([
                Option::DLSITE_METADATA_LANGUAGE_FOLLOWS_UI,
                Option::DLSITE_METADATA_LANGUAGE,
            ], $bindings) !== []) {
                $metadataLanguageQueries[] = $query->sql;
            }
        });

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'metadata_language' => DlsiteLanguage::English->value,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([], $metadataLanguageQueries, implode("\n", $metadataLanguageQueries));
    }

    public function test_invalid_metadata_language_array_redirect_renders_with_configured_language(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);
        $product = Product::factory()->create();
        $editUrl = "/edit/{$product->id}";

        $this->from($editUrl)
            ->post("/update/{$product->id}", [
                'work_name' => $product->work_name,
                'metadata_language' => ['en'],
            ])
            ->assertRedirect($editUrl)
            ->assertSessionHasErrors(['metadata_language']);

        $this->get($editUrl)
            ->assertOk()
            ->assertSeeInOrder([
                'name="metadata_language"',
                'value="ja"',
            ], false);
    }

    public function test_required_metadata_language_rejects_missing_or_null_values(): void
    {
        $product = Product::factory()
            ->withEnglishTitle(null)
            ->create();
        $editUrl = "/edit/{$product->id}";

        $this->from($editUrl)
            ->post("/update/{$product->id}", [
                'work_name' => $product->work_name,
                'localized_title' => 'Should not save',
            ])
            ->assertRedirect($editUrl)
            ->assertSessionHasErrors(['metadata_language']);

        $this->from($editUrl)
            ->post("/update/{$product->id}", [
                'work_name' => $product->work_name,
                'localized_title' => 'Should not save',
                'metadata_language' => null,
            ])
            ->assertRedirect($editUrl)
            ->assertSessionHasErrors(['metadata_language']);

        $this->assertNull($product->localizations()->where('locale', DlsiteLanguage::English->value)->value('title'));
    }

    public function test_update_uses_rendered_metadata_language_snapshot_when_options_change(): void
    {
        $this->setTagEditLayout(visible: true, customEditable: false, fetchedEditable: true);
        [$product, $englishGenre, $japaneseGenre] = $this->createBilingualFetchedProduct('RENDERED_LANGUAGE');

        $editUrl = "/edit/{$product->id}";

        $this->get($editUrl)
            ->assertOk()
            ->assertSee('Fetched Tags')
            ->assertSeeInOrder([
                'name="metadata_language"',
                'value="en"',
            ], false)
            ->assertSee($englishGenre->title)
            ->assertDontSee($japaneseGenre->title);

        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);

        $this->from($editUrl)
            ->post("/update/{$product->id}", [
                'work_name' => $product->work_name,
                'genre_fetched' => 'RENDERED_LANGUAGE_REPLACEMENT_EN',
                'metadata_language' => DlsiteLanguage::English->value,
            ])
            ->assertRedirect("/#{$product->id}")
            ->assertSessionHasNoErrors();

        $this->assertSame(['RENDERED_LANGUAGE_REPLACEMENT_EN'], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame([$japaneseGenre->title], $product->fetchedGenresForLanguage(DlsiteLanguage::Japanese)->pluck('genres.title')->all());

        $this->get($editUrl)
            ->assertOk()
            ->assertSeeInOrder([
                'name="metadata_language"',
                'value="ja"',
            ], false)
            ->assertSee($japaneseGenre->title)
            ->assertDontSee('RENDERED_LANGUAGE_REPLACEMENT_EN');
    }

    public function test_validation_retry_uses_current_metadata_language_and_reloads_persisted_fetched_tags(): void
    {
        Option::setDlsiteMetadataLanguageFollowsUi(false);
        Option::setDlsiteMetadataLanguage(DlsiteLanguage::English);
        $this->setTagEditLayout(visible: true, customEditable: false, fetchedEditable: true);
        [$product, $englishGenre, $japaneseGenre] = $this->createBilingualFetchedProduct('RETRY_LANGUAGE');

        $editUrl = "/edit/{$product->id}";

        $this->get($editUrl)
            ->assertOk()
            ->assertSee('Fetched Tags')
            ->assertSeeInOrder([
                'name="metadata_language"',
                'value="en"',
            ], false)
            ->assertSee($englishGenre->title);

        Option::setDlsiteMetadataLanguage(DlsiteLanguage::Japanese);

        $this->from($editUrl)
            ->post("/update/{$product->id}", [
                'localized_title' => 'RETRY_LANGUAGE_DRAFT_EN_TITLE',
                'genre_fetched' => 'RETRY_LANGUAGE_TYPED_EN',
                'metadata_language' => DlsiteLanguage::English->value,
            ])
            ->assertRedirect($editUrl)
            ->assertSessionHasErrors(['work_name']);

        $this->get($editUrl)
            ->assertOk()
            ->assertSeeInOrder([
                'name="metadata_language"',
                'value="ja"',
            ], false)
            ->assertSee($japaneseGenre->title)
            ->assertDontSee('RETRY_LANGUAGE_TYPED_EN')
            ->assertDontSee($englishGenre->title);
    }

    public function test_edit_renders_custom_and_fetched_tag_rows_in_layout_order(): void
    {
        Option::setEditFieldLayout([
            [
                'field' => ProductField::Tags->value,
                'visible' => true,
                'editable' => true,
            ],
            [
                'field' => ProductField::FetchedTags->value,
                'visible' => true,
                'editable' => false,
            ],
        ]);

        $customGenre = $this->createGenre('ORDER_CUSTOM_TAG_TOKEN', Genre::TYPE_CUSTOM);
        $englishGenre = $this->createGenre('ORDER_FETCHED_EN_TAG_TOKEN', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $product = Product::factory()->create([
            'work_name' => 'ORDER_TAG_EDIT_TOKEN',
        ]);
        $this->attachGenres($product, [$customGenre, $englishGenre]);

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSeeInOrder([
                'Custom Tags',
                'ORDER_CUSTOM_TAG_TOKEN',
                'Fetched Tags',
                'ORDER_FETCHED_EN_TAG_TOKEN',
            ])
            ->assertSee('name="genre_custom"', false)
            ->assertDontSee('name="genre_fetched"', false);
    }

    public function test_update_syncs_only_visible_editable_tag_rows(): void
    {
        Option::setEditFieldLayout([
            [
                'field' => ProductField::Tags->value,
                'visible' => false,
                'editable' => true,
            ],
            [
                'field' => ProductField::FetchedTags->value,
                'visible' => true,
                'editable' => true,
            ],
        ]);

        $customGenre = $this->createGenre('SPLIT_PRESERVED_CUSTOM_TAG', Genre::TYPE_CUSTOM);
        $englishGenre = $this->createGenre('SPLIT_OLD_FETCHED_EN_TAG', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $product = Product::factory()->create([
            'work_name' => 'SPLIT_TAG_UPDATE_TOKEN',
        ]);
        $this->attachGenres($product, [$customGenre, $englishGenre]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'genre_custom' => 'SPLIT_MALICIOUS_CUSTOM_TAG',
            'genre_fetched' => 'SPLIT_NEW_FETCHED_EN_TAG',
            'metadata_language' => DlsiteLanguage::English->value,
        ])->assertSessionHasNoErrors();

        $product->refresh()->load('customGenres');

        $this->assertSame(['SPLIT_NEW_FETCHED_EN_TAG'], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame(['SPLIT_PRESERVED_CUSTOM_TAG'], $product->customGenres->pluck('title')->all());
        $this->assertDatabaseMissing('genres', [
            'title' => 'SPLIT_MALICIOUS_CUSTOM_TAG',
        ]);
    }

    public function test_update_rejects_unsupported_metadata_language(): void
    {
        $this->setTagEditLayout(visible: true, customEditable: false, fetchedEditable: true);
        [$product, $englishGenre, $japaneseGenre] = $this->createBilingualFetchedProduct('REJECTED_LANGUAGE');

        $this->from("/edit/{$product->id}")
            ->post("/update/{$product->id}", [
                'work_name' => $product->work_name,
                'genre_fetched' => 'REJECTED_LANGUAGE_REPLACEMENT',
                'metadata_language' => 'unsupported',
            ])
            ->assertRedirect("/edit/{$product->id}")
            ->assertSessionHasErrors(['metadata_language']);

        $this->assertSame([$englishGenre->title], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame([$japaneseGenre->title], $product->fetchedGenresForLanguage(DlsiteLanguage::Japanese)->pluck('genres.title')->all());
        $this->assertDatabaseMissing('genres', ['title' => 'REJECTED_LANGUAGE_REPLACEMENT']);
    }

    public function test_update_ignores_fetched_input_when_option_disabled(): void
    {
        $englishGenre = $this->createGenre('UNCHANGED_FETCHED_EN_TOKEN', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $product = Product::factory()->create([
            'work_name' => 'IGNORE_FETCHED_EDIT_TOKEN',
        ]);
        $this->attachGenres($product, [$englishGenre]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'genre_fetched' => 'MALICIOUS_FETCHED_EN_TOKEN',
            'metadata_language' => DlsiteLanguage::English->value,
        ])->assertSessionHasNoErrors();

        $this->assertSame(['UNCHANGED_FETCHED_EN_TOKEN'], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertDatabaseMissing('genres', [
            'title' => 'MALICIOUS_FETCHED_EN_TOKEN',
        ]);
    }

    public function test_update_can_replace_english_fetched_tags_through_the_generic_input(): void
    {
        $this->setTagEditLayout(visible: true, customEditable: true, fetchedEditable: true);

        $product = Product::factory()->create([
            'work_name' => 'REPLACE_FETCHED_EDIT_TOKEN',
        ]);
        $oldEnglishGenre = Genre::query()->create(['title' => 'Old Editable EN']);
        $keptEnglishGenre = Genre::query()->create(['title' => 'Kept Editable EN']);
        Genre::query()->create(['title' => 'New, Editable EN']);

        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::English->value => [
                $oldEnglishGenre->getKey(),
                $keptEnglishGenre->getKey(),
            ],
        ], []);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'genre_fetched' => 'Kept Editable EN, "New, Editable EN"',
            'metadata_language' => DlsiteLanguage::English->value,
            'genre_custom' => 'Custom Editable Tag',
        ])->assertSessionHasNoErrors();

        $product->refresh()->load('customGenres');
        $this->assertEqualsCanonicalizing(
            ['Kept Editable EN', 'New, Editable EN'],
            $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all()
        );
        $this->assertSame(['Custom Editable Tag'], $product->customGenres->pluck('title')->all());
        $this->assertDatabaseMissing('genre_product', [
            'product_id' => $product->getKey(),
            'genre_id' => $oldEnglishGenre->getKey(),
        ]);
    }

    public function test_japanese_update_preserves_english_fetched_and_custom_tags(): void
    {
        Option::setUiLanguage(UiLanguage::Japanese);
        $this->setTagEditLayout(visible: true, customEditable: false, fetchedEditable: true);

        $product = Product::factory()->create([
            'work_name' => 'PRESERVE_EN_FETCHED_EDIT_TOKEN',
        ]);
        $englishGenre = Genre::query()->create(['title' => 'Hidden EN Preserved']);
        $oldJapaneseGenre = Genre::query()->create(['title' => 'Old Visible JP']);
        $customGenre = Genre::query()->create(['title' => 'Custom Preserved']);
        Genre::query()->create(['title' => 'Replacement Visible JP']);

        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::English->value => [$englishGenre->getKey()],
            DlsiteLanguage::Japanese->value => [$oldJapaneseGenre->getKey()],
        ], [$customGenre->getKey()]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'genre_fetched' => 'Replacement Visible JP',
            'metadata_language' => DlsiteLanguage::Japanese->value,
            'genre_custom' => 'MALICIOUS_CUSTOM_REPLACEMENT',
        ])->assertSessionHasNoErrors();

        $product->refresh()->load('customGenres');
        $this->assertSame(['Replacement Visible JP'], $product->fetchedGenresForLanguage(DlsiteLanguage::Japanese)->pluck('genres.title')->all());
        $this->assertSame(['Hidden EN Preserved'], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame(['Custom Preserved'], $product->customGenres->pluck('title')->all());
        $this->assertDatabaseMissing('genre_product', [
            'product_id' => $product->getKey(),
            'genre_id' => $oldJapaneseGenre->getKey(),
        ]);
        $this->assertDatabaseMissing('genres', [
            'title' => 'MALICIOUS_CUSTOM_REPLACEMENT',
        ]);
    }

    public function test_update_with_custom_tag_editing_only_preserves_all_fetched_tags(): void
    {
        $this->setTagEditLayout(visible: true, customEditable: true, fetchedEditable: false);

        $englishGenre = $this->createGenre('CUSTOM_ONLY_PRESERVED_FETCHED_EN', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $customGenre = $this->createGenre('CUSTOM_ONLY_OLD_CUSTOM', Genre::TYPE_CUSTOM);
        $product = Product::factory()->create([
            'work_name' => 'CUSTOM_ONLY_TAG_EDIT_TOKEN',
        ]);
        $this->attachGenres($product, [$englishGenre, $customGenre]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'genre_custom' => 'CUSTOM_ONLY_NEW_CUSTOM',
            'genre_fetched' => 'CUSTOM_ONLY_MALICIOUS_FETCHED',
            'metadata_language' => DlsiteLanguage::English->value,
        ])->assertSessionHasNoErrors();

        $product->refresh()->load('customGenres');

        $this->assertSame(['CUSTOM_ONLY_PRESERVED_FETCHED_EN'], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame(['CUSTOM_ONLY_NEW_CUSTOM'], $product->customGenres->pluck('title')->all());
        $this->assertDatabaseMissing('genres', [
            'title' => 'CUSTOM_ONLY_MALICIOUS_FETCHED',
        ]);
    }

    public function test_update_with_fetched_tag_editing_only_preserves_custom_tags(): void
    {
        $this->setTagEditLayout(visible: true, customEditable: false, fetchedEditable: true);

        $englishGenre = $this->createGenre('FETCHED_ONLY_OLD_FETCHED_EN', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $customGenre = $this->createGenre('FETCHED_ONLY_PRESERVED_CUSTOM', Genre::TYPE_CUSTOM);
        $product = Product::factory()->create([
            'work_name' => 'FETCHED_ONLY_TAG_EDIT_TOKEN',
        ]);
        $this->attachGenres($product, [$englishGenre, $customGenre]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'genre_fetched' => 'FETCHED_ONLY_NEW_FETCHED_EN',
            'metadata_language' => DlsiteLanguage::English->value,
            'genre_custom' => 'FETCHED_ONLY_MALICIOUS_CUSTOM',
        ])->assertSessionHasNoErrors();

        $product->refresh()->load('customGenres');

        $this->assertSame(['FETCHED_ONLY_NEW_FETCHED_EN'], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame(['FETCHED_ONLY_PRESERVED_CUSTOM'], $product->customGenres->pluck('title')->all());
        $this->assertDatabaseMissing('genres', [
            'title' => 'FETCHED_ONLY_MALICIOUS_CUSTOM',
        ]);
    }

    public function test_update_preserves_all_tags_when_tag_field_is_hidden(): void
    {
        $this->setTagEditLayout(visible: false, customEditable: true, fetchedEditable: true);

        $englishGenre = $this->createGenre('HIDDEN_TAGS_PRESERVED_FETCHED_EN', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $customGenre = $this->createGenre('HIDDEN_TAGS_PRESERVED_CUSTOM', Genre::TYPE_CUSTOM);
        $product = Product::factory()->create([
            'work_name' => 'HIDDEN_TAGS_EDIT_TOKEN',
        ]);
        $this->attachGenres($product, [$englishGenre, $customGenre]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'genre_fetched' => 'HIDDEN_TAGS_MALICIOUS_FETCHED',
            'metadata_language' => DlsiteLanguage::English->value,
            'genre_custom' => 'HIDDEN_TAGS_MALICIOUS_CUSTOM',
        ])->assertSessionHasNoErrors();

        $product->refresh()->load('customGenres');

        $this->assertSame(['HIDDEN_TAGS_PRESERVED_FETCHED_EN'], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame(['HIDDEN_TAGS_PRESERVED_CUSTOM'], $product->customGenres->pluck('title')->all());
        $this->assertDatabaseMissing('genres', [
            'title' => 'HIDDEN_TAGS_MALICIOUS_FETCHED',
        ]);
        $this->assertDatabaseMissing('genres', [
            'title' => 'HIDDEN_TAGS_MALICIOUS_CUSTOM',
        ]);
    }

    public function test_store_rejects_invalid_product_code(): void
    {
        $response = $this->from('/create')->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => 'not-an-rj-code',
        ]);

        $response->assertRedirect('/create');
        $response->assertSessionHasErrors(['id']);
    }

    public function test_store_rejects_duplicate_product_code(): void
    {
        $existing = Product::factory()->create();

        $response = $this->from('/create')->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $existing->id,
        ]);

        $response->assertRedirect('/create');
        $response->assertSessionHasErrors(['id']);
    }

    public function test_store_extracts_product_code_from_url_before_validation(): void
    {
        $existing = Product::factory()->create();
        $urlInput = 'https://www.dlsite.com/maniax/work/=/product_id/' . strtolower($existing->id) . '.html';

        $response = $this->from('/create')->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $urlInput,
        ]);

        $response->assertRedirect('/create');
        $response->assertSessionHasErrors(['id']);

        $this->assertSame('Work with this product code is already in your library', session('errors')->first('id'));
    }

    public function test_quick_add_creates_bj_and_vj_products_from_dlsite_links(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])->preventStrayProcesses();

        foreach (['BJ123456' => 'books', 'VJ234567' => 'pro'] as $productCode => $siteId) {
            Storage::disk('local')->put("Works/{$productCode}.json", json_encode([
                'japanese' => [
                    'product_id' => $productCode,
                    'site_id' => $siteId,
                    'work_name' => "FETCHED_{$productCode}",
                    'age_category' => ['_name_' => 'ALL_AGES'],
                ],
                'english' => [],
            ], JSON_THROW_ON_ERROR));

            $this->post('/store', [
                'metadata_language' => DlsiteLanguage::English->value,
                'id' => "https://www.dlsite.com/{$siteId}/work/=/product_id/" . strtolower($productCode) . '.html',
            ])->assertSessionHasNoErrors()->assertRedirect("/#{$productCode}");

            $product = Product::findOrFail($productCode);
            $this->assertSame($siteId, $product->site_id);
            $this->assertSame("FETCHED_{$productCode}", $product->work_name);
        }
    }

    public function test_custom_create_accepts_bj_and_vj_product_codes(): void
    {
        Storage::fake('public');
        Option::setCustomQuickAddFieldLayout([
            ['field' => ProductField::Publisher->value, 'visible' => true],
            ['field' => ProductField::Brand->value, 'visible' => true],
        ]);

        foreach (['BJ123456', 'VJ234567'] as $productCode) {
            $this->post('/store/custom', $this->customStorePayload($productCode, ['publisher' => 'Manual Publisher', 'brand' => 'Manual Brand']))
                ->assertSessionHasNoErrors()
                ->assertRedirect("/#{$productCode}");

            $product = Product::findOrFail($productCode);
            $this->assertNull($product->site_id);
            $this->assertSame('Manual Publisher', $product->publisher);
            $this->assertSame('Manual Brand', $product->brand);
            $this->assertSame('CUSTOM_RETURN_TARGET_TOKEN', $product->work_name);
        }
    }

    public function test_store_uses_fake_dlsite_process_and_scraped_json_to_create_product(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        Process::fake([
            '*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}'),
        ])->preventStrayProcesses();
        $png = $this->validPngBytes();
        Http::fake([
            'https://img.dlsite.jp/*' => fn() => Http::response($png, 200),
        ])->preventStrayRequests();

        $workId = Product::factory()->make()->id;

        Storage::disk('local')->put("Works/{$workId}.json", json_encode([
            'japanese' => [
                'product_id' => $workId,
                'maker_id' => 'RG12345',
                'work_name' => 'SCRAPED_JP_TITLE_TOKEN',
                'age_category' => ['_name_' => 'R18'],
                'product_format' => ['MOV', 'SND', 'MS2'],
                'circle' => 'SCRAPED_CIRCLE_TOKEN',
                'sample_images' => [
                    '//img.dlsite.jp/modpub/images2/work/doujin/RJ000000/RJ000000_img_smp1.jpg',
                    '//img.dlsite.jp/modpub/images2/work/doujin/RJ000000/RJ000000_img_smp2.jpg',
                ],
                'genre' => ['Scraped JP Tag', 'ASMR'],
                'scenario' => ['Scraped Scenario Author'],
                'voice_actor' => ['Scraped Voice Actor'],
                'illustration' => ['Scraped Illustrator'],
                'author' => ['Scraped Author'],
                'description' => 'SCRAPED_JP_DESCRIPTION_TOKEN',
                'title_name' => 'SCRAPED_TITLE_NAME_SERIES',
            ],
            'english' => [
                'work_name' => 'SCRAPED_EN_TITLE_TOKEN',
                'genre' => ['Scraped EN Tag', 'ASMR'],
                'description' => 'SCRAPED_EN_DESCRIPTION_TOKEN',
            ],
        ]));

        $response = $this->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => strtolower($workId),
            'progress' => 'Completed',
            'genre_custom' => 'Scraped Custom Tag',
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/#{$workId}");

        Process::assertRan(function ($process) use ($workId): bool {
            return $process->command === [
                $this->expectedPythonExecutable(),
                base_path('python/DLSiteScraper.py'),
                '--work-id',
                $workId,
                '--json-output',
                Storage::disk('local')->path("Works/{$workId}.json"),
                '--log-directory',
                storage_path('logs'),
                '--locale-config',
                json_encode([
                    'canonical' => 'ja',
                    'locales' => [
                        'ja' => null,
                        'en' => 'en_US',
                    ],
                ], JSON_THROW_ON_ERROR),
            ] && $process->timeout === null;
        });

        $product = Product::query()->whereKey($workId)->firstOrFail();
        $product->load('customGenres');

        $this->assertSame('SCRAPED_JP_TITLE_TOKEN', $product->work_name);
        $this->assertSame('SCRAPED_EN_TITLE_TOKEN', $product->localizations()->where('locale', 'en')->value('title'));
        $this->assertSame('SCRAPED_TITLE_NAME_SERIES', $product->series);
        $this->assertSame(['MOV', 'SND', 'MS2'], $product->product_format);
        $this->assertSame('Completed', $product->progress);
        $this->assertNull($product->work_image);
        $this->assertSame([
            "storage/Works/{$workId}/sample_1.jpg",
            "storage/Works/{$workId}/sample_2.jpg",
        ], $product->sample_images);
        $this->assertEqualsCanonicalizing(['ASMR', 'Scraped JP Tag'], $product->fetchedGenresForLanguage(DlsiteLanguage::Japanese)->pluck('genres.title')->all());
        $this->assertEqualsCanonicalizing(['ASMR', 'Scraped EN Tag'], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame(['Scraped Custom Tag'], $product->customGenres->pluck('title')->all());
        $this->assertSame(1, Genre::query()->where('title', 'ASMR')->count());

        $asmrGenre = Genre::query()->where('title', 'ASMR')->firstOrFail();
        $asmrPivotId = DB::table('genre_product')
            ->where('product_id', $product->getKey())
            ->where('genre_id', $asmrGenre->getKey())
            ->value('id');

        $this->assertEqualsCanonicalizing(
            [DlsiteLanguage::Japanese->value, DlsiteLanguage::English->value],
            DB::table('genre_product_languages')
                ->where('genre_product_id', $asmrPivotId)
                ->pluck('language')
                ->all()
        );

        foreach (
            [
                ProductContributorRole::Circle->value => 'SCRAPED_CIRCLE_TOKEN',
                ProductContributorRole::Scenario->value => 'Scraped Scenario Author',
                ProductContributorRole::VoiceActor->value => 'Scraped Voice Actor',
                ProductContributorRole::Illustration->value => 'Scraped Illustrator',
                ProductContributorRole::Author->value => 'Scraped Author',
            ] as $role => $name
        ) {
            $this->assertDatabaseHas('contributors', ['name' => $name]);
            $this->assertDatabaseHas('contributor_product', [
                'product_id' => $product->getKey(),
                'role' => $role,
            ]);
        }
    }

    public function test_store_saves_and_redirects_with_a_localized_warning_when_images_still_fail(): void
    {
        Option::setUiLanguage(UiLanguage::Japanese);
        Storage::fake('local');
        Storage::fake('public');
        $workId = Product::factory()->make()->id;
        Storage::disk('local')->put("Works/{$workId}.json", json_encode(
            $this->scrapedWorkPayload($workId, [
                'work_image' => 'https://img.dlsite.jp/cover.jpg',
                'sample_images' => ['https://img.dlsite.jp/sample-1.jpg'],
            ]),
            JSON_THROW_ON_ERROR,
        ));
        Process::fake([
            '*' => Process::result(output: json_encode([
                'product_id' => $workId,
                'json_path' => "Works/{$workId}.json",
            ], JSON_THROW_ON_ERROR)),
        ])->preventStrayProcesses();
        Http::fake([
            'https://img.dlsite.jp/*' => Http::response('', 500),
        ])->preventStrayRequests();

        $this->post('/store', ['metadata_language' => DlsiteLanguage::English->value, 'id' => $workId])
            ->assertSessionHasNoErrors()
            ->assertRedirect("/#{$workId}")
            ->assertSessionHas(
                'dlsite_image_warning',
                'DLsite情報は取得できましたが、次の画像をダウンロードできませんでした: cover.jpg, sample_1.jpg',
            );

        $product = Product::findOrFail($workId);
        $this->assertNull($product->work_image);
        $this->assertSame([], $product->sample_images);
        Process::assertRanTimes(fn(): bool => true, 1);
        Http::assertSentCount(10);
    }

    private function validPngBytes(): string
    {
        $image = imagecreatetruecolor(8, 8);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function test_quick_add_uses_scraped_product_format_when_the_field_is_hidden(): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])
            ->preventStrayProcesses();

        $workId = 'RJ000009901';
        Storage::disk('local')->put(
            "Works/{$workId}.json",
            json_encode($this->scrapedWorkPayload($workId, ['product_format' => ['MOV', 'MV2', 'SND', 'MS2']]), JSON_THROW_ON_ERROR),
        );

        $this->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $workId,
            'product_format' => 'Role-playing, Music, Audiobook',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['MOV', 'SND', 'MS2'], Product::query()->findOrFail($workId)->product_format);
    }

    public function test_quick_add_stores_fetched_announcement_date_and_site_id(): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])->preventStrayProcesses();

        $workId = 'RJ000009911';
        Storage::disk('local')->put(
            "Works/{$workId}.json",
            json_encode($this->scrapedWorkPayload($workId, [
                'announce_date' => '2026-09-24 00:00:00',
                'site_id' => 'home',
            ]), JSON_THROW_ON_ERROR),
        );

        $this->post('/store', ['metadata_language' => DlsiteLanguage::English->value, 'id' => $workId])->assertSessionHasNoErrors();

        $this->assertSame('2026-09-24 00:00:00', Product::findOrFail($workId)->announce_date?->format('Y-m-d H:i:s'));
        $this->assertSame('home', Product::findOrFail($workId)->site_id);
    }

    public function test_quick_add_uses_scraped_product_format_when_visible_field_is_blank(): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])
            ->preventStrayProcesses();

        Option::setQuickAddFieldLayout([
            ['field' => ProductField::ProductFormat->value, 'visible' => true],
        ]);

        $workId = 'RJ000009902';
        Storage::disk('local')->put(
            "Works/{$workId}.json",
            json_encode($this->scrapedWorkPayload($workId, ['product_format' => ['MOV', 'MV2', 'SND', 'MS2']]), JSON_THROW_ON_ERROR),
        );

        $this->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $workId,
            'product_format' => '',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['MOV', 'SND', 'MS2'], Product::query()->findOrFail($workId)->product_format);
    }

    public function test_quick_add_can_override_scraped_product_format_when_the_field_is_visible(): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])
            ->preventStrayProcesses();

        Option::setQuickAddFieldLayout([
            ['field' => ProductField::ProductFormat->value, 'visible' => true],
        ]);

        $workId = 'RJ000009903';
        Storage::disk('local')->put(
            "Works/{$workId}.json",
            json_encode($this->scrapedWorkPayload($workId, ['product_format' => ['MOV', 'SND', 'MS2']]), JSON_THROW_ON_ERROR),
        );

        $this->get('/create')
            ->assertOk()
            ->assertSee('name="product_format"', false);

        $this->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $workId,
            'product_format' => 'Role-playing, Animation, Audiobook',
        ])->assertSessionHasNoErrors();

        $this->assertSame(
            ['RPG', 'MV2', 'custom:Audiobook'],
            Product::query()->findOrFail($workId)->product_format,
        );
    }

    public function test_quick_add_discards_fetched_duplicate_text_and_keeps_explicit_overrides(): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])->preventStrayProcesses();
        Option::setQuickAddFieldLayout([
            ['field' => ProductField::Title->value, 'visible' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true],
        ]);

        $fields = ['work_name' => 'Shared title', 'description' => 'Shared description'];
        foreach (['RJ123456' => '', 'RJ123457' => 'Shared title'] as $id => $titleOverride) {
            $payload = $this->scrapedWorkPayload($id, $fields, $fields);
            Storage::disk('local')->put("Works/{$id}.json", json_encode($payload, JSON_THROW_ON_ERROR));
            $this->post('/store', [
                'id' => $id,
                'metadata_language' => DlsiteLanguage::English->value,
                'localized_title' => $titleOverride,
                'description_localized' => 'Shared description',
            ])->assertSessionHasNoErrors();

            $product = Product::findOrFail($id);
            $this->assertSame('Shared title', $product->work_name);
            $this->assertSame('Shared description', $product->description);
            $localization = $product->localizations()->where('locale', DlsiteLanguage::English->value)->sole();
            $this->assertSame($titleOverride === '' ? null : $titleOverride, $localization->title);
            $this->assertSame('Shared description', $localization->description);
        }
    }

    public function test_store_uses_visible_quick_add_metadata_overrides_and_preserves_hidden_scraped_metadata(): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])
            ->preventStrayProcesses();

        Option::setQuickAddFieldLayout([
            ['field' => ProductField::AgeCategory->value, 'visible' => true],
            ['field' => ProductField::Circle->value, 'visible' => true],
            ['field' => ProductField::Publisher->value, 'visible' => true],
            ['field' => ProductField::Brand->value, 'visible' => false],
            ['field' => ProductField::Scenario->value, 'visible' => true],
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true],
            ['field' => ProductField::VoiceActor->value, 'visible' => false],
        ]);

        $workId = Product::factory()->make()->id;
        Storage::disk('local')->put("Works/{$workId}.json", json_encode($this->scrapedWorkPayload($workId, [
            'age_category' => ['_name_' => 'R18'],
            'circle' => 'SCRAPED_CREATE_CIRCLE_TOKEN',
            'publisher' => 'SCRAPED_CREATE_PUBLISHER_TOKEN',
            'brand' => 'SCRAPED_CREATE_BRAND_TOKEN',
            'scenario' => ['SCRAPED_CREATE_SCENARIO_TOKEN'],
            'voice_actor' => ['SCRAPED_CREATE_VOICE_TOKEN'],
            'description' => 'SCRAPED_CREATE_DESCRIPTION_TOKEN',
        ], [
            'description' => 'SCRAPED_CREATE_EN_DESCRIPTION_TOKEN',
        ])));

        $response = $this->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $workId,
            'age_category' => 'ALL_AGES',
            'circle' => 'MANUAL_CREATE_CIRCLE_TOKEN',
            'publisher' => 'MANUAL_CREATE_PUBLISHER_TOKEN',
            'brand' => 'SHOULD_NOT_OVERRIDE_HIDDEN_BRAND',
            'maker_id' => 'RG_MANUAL_CREATE',
            'scenario' => 'MANUAL_CREATE_SCENARIO_TOKEN',
            'voice_actor' => 'MALICIOUS_CREATE_VOICE_TOKEN',
            'description' => 'MANUAL_CREATE_DESCRIPTION_TOKEN',
            'description_localized' => 'MANUAL_CREATE_EN_DESCRIPTION_TOKEN',
        ]);

        $response->assertSessionHasNoErrors();

        $product = Product::query()->whereKey($workId)->firstOrFail();

        $this->assertSame('ALL_AGES', $product->age_category);
        $this->assertSame('MANUAL_CREATE_CIRCLE_TOKEN', $product->circle);
        $this->assertSame('MANUAL_CREATE_PUBLISHER_TOKEN', $product->publisher);
        $this->assertSame('SCRAPED_CREATE_BRAND_TOKEN', $product->brand);
        $this->assertSame('RG_MANUAL_CREATE', $product->maker_id);
        $this->assertSame('MANUAL_CREATE_DESCRIPTION_TOKEN', $product->description);
        $this->assertSame('MANUAL_CREATE_EN_DESCRIPTION_TOKEN', $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('description'));
        $this->assertDatabaseHas('contributors', ['name' => 'MANUAL_CREATE_SCENARIO_TOKEN']);
        $this->assertDatabaseHas('contributors', ['name' => 'SCRAPED_CREATE_VOICE_TOKEN']);
        $this->assertDatabaseMissing('contributors', ['name' => 'MALICIOUS_CREATE_VOICE_TOKEN']);
    }

    public function test_store_preserves_hidden_scraped_description_language_and_accepts_visible_override(): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])
            ->preventStrayProcesses();

        Option::setQuickAddFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);

        Option::setDlsiteMetadataFetchLanguages(DlsiteLanguage::cases());
        $workId = Product::factory()->make()->id;
        $locales = $this->workLocales($workId, 'Scraped');
        Storage::disk('local')->put("Works/{$workId}.json", json_encode(['locales' => $locales], JSON_THROW_ON_ERROR));

        $this->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $workId,
            'description' => 'Visible Japanese override',
            'description_localized' => 'Hidden override',
        ])->assertSessionHasNoErrors();

        $locales['ja']['description'] = 'Visible Japanese override';
        $this->assertStoredWorkLocales(Product::findOrFail($workId), $locales);
    }

    public function test_store_keeps_manual_series_when_title_name_is_fetched(): void
    {
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])
            ->preventStrayProcesses();

        $workId = Product::factory()->make()->id;
        Storage::disk('local')->put("Works/{$workId}.json", json_encode($this->scrapedWorkPayload($workId, [
            'title_name' => 'FETCHED_SERIES_TOKEN',
        ])));

        $this->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $workId,
            'series' => 'MANUAL_SERIES_TOKEN',
        ])->assertSessionHasNoErrors();

        $this->assertSame('MANUAL_SERIES_TOKEN', Product::query()->findOrFail($workId)->series);
    }

    public function test_store_can_disable_auto_series_from_title_name(): void
    {
        Option::setAutoSeriesFromTitleName(false);
        Storage::fake('local');
        Process::fake(['*' => Process::result(output: '{"product_id":"RJ000000000","json_path":"work.json"}')])
            ->preventStrayProcesses();

        $workId = Product::factory()->make()->id;
        Storage::disk('local')->put("Works/{$workId}.json", json_encode($this->scrapedWorkPayload($workId, [
            'title_name' => 'DISABLED_SERIES_TOKEN',
        ])));

        $this->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $workId,
        ])->assertSessionHasNoErrors();

        $this->assertNull(Product::query()->findOrFail($workId)->series);
    }

    public function test_store_rejects_invalid_date_order(): void
    {
        $response = $this->from('/create')->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => Product::factory()->make()->id,
            'add' => [
                'start_date' => [
                    'month' => '02',
                    'day' => '10',
                    'year' => '2025',
                ],
                'finish_date' => [
                    'month' => '02',
                    'day' => '09',
                    'year' => '2025',
                ],
            ],
        ]);

        $response->assertRedirect('/create');
        $response->assertSessionHasErrors(['add.finish_date']);
    }

    public function test_store_rejects_impossible_date(): void
    {
        $response = $this->from('/create')->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => Product::factory()->make()->id,
            'add' => [
                'start_date' => [
                    'month' => '02',
                    'day' => '31',
                    'year' => '2025',
                ],
            ],
        ]);

        $response->assertRedirect('/create');
        $response->assertSessionHasErrors(['add.start_date']);
    }

    public function test_store_rejects_invalid_progress(): void
    {
        $response = $this->from('/create')->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => Product::factory()->make()->id,
            'progress' => 'Paused',
        ]);

        $response->assertRedirect('/create');
        $response->assertSessionHasErrors(['progress']);
    }

    public function test_store_rejects_invalid_score(): void
    {
        $response = $this->from('/create')->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => Product::factory()->make()->id,
            'score' => '999',
        ]);

        $response->assertRedirect('/create');
        $response->assertSessionHasErrors(['score']);
    }

    public function test_store_rejects_negative_num_re_listen_times(): void
    {
        $existing = Product::factory()->create();

        $response = $this->from('/create')->post('/store', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $existing->id,
            'add' => [
                'num_re_listen_times' => '-1',
            ],
        ]);

        $response->assertRedirect('/create');
        $response->assertSessionHasErrors(['num_re_listen_times']);
    }

    public function test_store_rejects_out_of_range_re_listen_value(): void
    {
        $existing = Product::factory()->create();

        foreach (['0', '6'] as $value) {
            $response = $this->from('/create')->post('/store', [
                'metadata_language' => DlsiteLanguage::English->value,
                'id' => $existing->id,
                'add' => [
                    're_listen_value' => $value,
                ],
            ]);

            $response->assertRedirect('/create');
            $response->assertSessionHasErrors(['re_listen_value']);
        }
    }

    public function test_store_rejects_out_of_range_priority(): void
    {
        $existing = Product::factory()->create();

        foreach (['-1', '3'] as $value) {
            $response = $this->from('/create')->post('/store', [
                'metadata_language' => DlsiteLanguage::English->value,
                'id' => $existing->id,
                'add' => [
                    'priority' => $value,
                ],
            ]);

            $response->assertRedirect('/create');
            $response->assertSessionHasErrors(['priority']);
        }
    }

    public function test_custom_store_saves_local_uploads_and_sets_work_image_path(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $workId = Product::factory()->make()->id;
        $cover = UploadedFile::fake()->image('cover.png')->size(1024);
        $coverBytes = file_get_contents($cover->getRealPath());
        $samples = [
            UploadedFile::fake()->image('sample-one.jpg')->size(1024),
            UploadedFile::fake()->image('sample-two.png')->size(1024),
        ];

        $response = $this->post('/store/custom', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => strtolower($workId),
            'work_name' => 'CUSTOM_STORE_JP_TOKEN',
            'localized_title' => 'CUSTOM_STORE_EN_TOKEN',
            'age_category' => 'R18',
            'progress' => 'Completed',
            'score' => 8,
            'series' => 'CUSTOM_STORE_SERIES_TOKEN',
            'genre_custom' => 'Custom One, Custom Two',
            'notes' => 'CUSTOM_STORE_NOTES_TOKEN',
            'work_image' => $cover,
            'sample_images' => $samples,
            'add' => [
                'start_date' => [
                    'month' => '04',
                    'day' => '01',
                    'year' => '2026',
                ],
                'finish_date' => [
                    'month' => '04',
                    'day' => '02',
                    'year' => '2026',
                ],
                'num_re_listen_times' => '2',
                're_listen_value' => '4',
                'priority' => '1',
            ],
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect('/#' . $workId);

        $this->assertSame($coverBytes, Storage::disk('public')->get("Works/{$workId}/cover.png"));
        $this->assertTrue(Storage::disk('public')->exists("Works/{$workId}/sample_1.jpg"));
        $this->assertTrue(Storage::disk('public')->exists("Works/{$workId}/sample_2.png"));

        $product = Product::query()->whereKey($workId)->firstOrFail();

        $this->assertSame("storage/Works/{$workId}/cover.png", $product->work_image);
        $this->assertSame('CUSTOM_STORE_JP_TOKEN', $product->work_name);
        $this->assertSame('CUSTOM_STORE_EN_TOKEN', $product->localizations()->where('locale', 'en')->value('title'));
        $this->assertSame('R18', $product->age_category);
        $this->assertNull($product->product_format);
        $this->assertSame('CUSTOM_STORE_SERIES_TOKEN', $product->series);
        $this->assertSame('CUSTOM_STORE_NOTES_TOKEN', $product->notes);
        $this->assertSame(
            [
                "storage/Works/{$workId}/sample_1.jpg",
                "storage/Works/{$workId}/sample_2.png",
            ],
            $product->sample_images
        );
        $this->assertEqualsCanonicalizing(
            ['Custom One', 'Custom Two'],
            $product->customGenres->pluck('title')->all()
        );
        $coverPath = "storage/Works/{$workId}/cover.png";
        $coverVersion = filemtime(
            Storage::disk('public')->path("Works/{$workId}/cover.png")
        );

        $this->get('/')
            ->assertOk()
            ->assertSee("src=\"{$coverPath}?v={$coverVersion}\"", false)
            ->assertDontSee('data-index-image-viewer-placeholder=""', false);
    }

    public function test_custom_quick_add_can_store_product_format_when_the_field_is_visible(): void
    {
        Storage::fake('public');
        Option::setCustomQuickAddFieldLayout([
            ['field' => ProductField::ProductFormat->value, 'visible' => true],
        ]);

        $workId = 'RJ000009903';

        $this->post('/store/custom', $this->customStorePayload($workId, [
            'work_name' => 'CUSTOM_PRODUCT_FORMAT_TOKEN',
            'product_format' => 'Adventure, Voice, Music, Audiobook',
        ]))->assertSessionHasNoErrors();

        $this->assertSame(
            ['ADV', 'SND', 'MS2', 'custom:Audiobook'],
            Product::query()->findOrFail($workId)->product_format,
        );
    }

    public function test_custom_quick_add_stores_manual_dlsite_rating_in_both_scales(): void
    {
        Storage::fake('public');
        Option::setRatingScale(RatingScale::Five);
        Option::setCustomQuickAddFieldLayout([
            ['field' => ProductField::DLSiteRating->value, 'visible' => true],
        ]);

        $xpath = $this->responseXPath($this->get('/create/custom')->assertOk());
        $this->assertCount(1, $xpath->query('//input[@name="dlsite_rating"]'));
        $this->assertSame('', $xpath->evaluate('string(//input[@name="dlsite_rating"]/@value)'));
        $this->assertSame('5', $xpath->evaluate('string(//input[@name="dlsite_rating"]/@max)'));
        $this->assertSame('', $xpath->evaluate('string(//input[@name="dlsite_rating_count"]/@value)'));

        $workId = 'RJ000009904';

        $this->post('/store/custom', $this->customStorePayload($workId, [
            'work_name' => 'CUSTOM_DLSITE_RATING_TOKEN',
            'dlsite_rating' => '4.75',
            'dlsite_rating_count' => '321',
        ]))->assertSessionHasNoErrors();

        $product = Product::query()->findOrFail($workId);
        $this->assertSame('4.75', $product->dlsite_rating_5);
        $this->assertSame('9.50', $product->dlsite_rating_10);
        $this->assertSame(321, $product->dlsite_rating_count);
    }

    public function test_create_forms_preload_options_without_extra_rating_scale_queries(): void
    {
        Option::setRatingScale(RatingScale::Five);

        foreach ([false, true] as $visible) {
            Option::setQuickAddFieldLayout([
                ['field' => ProductField::DLSiteRating->value, 'visible' => $visible],
            ]);
            Option::setCustomQuickAddFieldLayout([
                ['field' => ProductField::DLSiteRating->value, 'visible' => $visible],
            ]);

            foreach (['/create', '/create/custom'] as $uri) {
                DB::flushQueryLog();
                DB::enableQueryLog();
                $response = $this->get($uri)->assertOk();
                $queries = collect(DB::getQueryLog());
                DB::disableQueryLog();

                $optionQueries = $queries->filter(
                    static fn(array $entry): bool => str_contains(strtolower($entry['query']), 'options')
                );
                $ratingScaleQueries = $queries->filter(
                    static fn(array $entry): bool => in_array(Option::RATING_SCALE, $entry['bindings'], true)
                );

                $this->assertCount(1, $optionQueries);
                $this->assertCount(0, $ratingScaleQueries);

                if ($visible) {
                    $response->assertSee('name="dlsite_rating"', false)->assertSee('max="5"', false);
                } else {
                    $response->assertDontSee('name="dlsite_rating"', false);
                }
            }
        }
    }

    public function test_edit_preloads_options_without_extra_rating_scale_queries(): void
    {
        Option::setRatingScale(RatingScale::Five);
        $product = Product::factory()->create(['score' => 9]);

        $layouts = [
            [
                ['field' => ProductField::Score->value, 'visible' => true, 'editable' => true],
                ['field' => ProductField::DLSiteRating->value, 'visible' => false, 'editable' => false],
            ],
            [
                ['field' => ProductField::Score->value, 'visible' => true, 'editable' => false],
                ['field' => ProductField::DLSiteRating->value, 'visible' => false, 'editable' => false],
            ],
            [
                ['field' => ProductField::Score->value, 'visible' => true, 'editable' => true],
                ['field' => ProductField::DLSiteRating->value, 'visible' => true, 'editable' => true],
            ],
        ];

        foreach ($layouts as $layout) {
            Option::setEditFieldLayout($layout);

            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = $this->get("/edit/{$product->id}")->assertOk();
            $queries = collect(DB::getQueryLog());
            DB::disableQueryLog();

            $optionQueries = $queries->filter(
                static fn(array $entry): bool => str_contains(strtolower($entry['query']), 'options')
            );
            $ratingScaleQueries = $queries->filter(
                static fn(array $entry): bool => in_array(Option::RATING_SCALE, $entry['bindings'], true)
            );

            $this->assertCount(1, $optionQueries);
            $this->assertCount(0, $ratingScaleQueries);

            if ($layout[1]['visible']) {
                $response->assertSee('name="dlsite_rating"', false)->assertSee('max="5"', false);
            } else {
                $response->assertDontSee('name="dlsite_rating"', false);
            }
        }
    }

    #[DataProvider('manualRatingScaleLookupProvider')]
    public function test_custom_quick_add_handles_manual_rating_without_extra_rating_scale_queries(
        array $ratingInput,
        ?string $expectedRating5,
        ?string $expectedRating10,
    ): void {
        Storage::fake('public');
        Option::setRatingScale(RatingScale::Five);
        Option::setCustomQuickAddFieldLayout([
            ['field' => ProductField::DLSiteRating->value, 'visible' => true],
        ]);

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->post('/store/custom', $this->customStorePayload('RJ000009905', [
            'work_name' => 'CUSTOM_DLSITE_RATING_QUERY_TOKEN',
            'dlsite_rating_count' => '10',
            ...$ratingInput,
        ]))->assertSessionHasNoErrors()->assertRedirect();
        $queries = collect(DB::getQueryLog());
        DB::disableQueryLog();

        $optionQueries = $queries->filter(
            static fn(array $entry): bool => str_contains(strtolower($entry['query']), 'options')
        );
        $ratingScaleQueries = $queries->filter(
            static fn(array $entry): bool => $entry['bindings'] === [Option::RATING_SCALE]
        );

        $this->assertCount(1, $optionQueries);
        $this->assertCount(0, $ratingScaleQueries);

        $product = Product::query()->findOrFail('RJ000009905');
        $this->assertSame($expectedRating5, $product->dlsite_rating_5);
        $this->assertSame($expectedRating10, $product->dlsite_rating_10);
    }

    public static function manualRatingScaleLookupProvider(): array
    {
        return [
            'omitted rating' => [[], null, null],
            'blank rating' => [['dlsite_rating' => ''], null, null],
            'null rating' => [['dlsite_rating' => null], null, null],
            'zero rating' => [['dlsite_rating' => '0'], '0.00', '0.00'],
            'positive rating' => [['dlsite_rating' => '4.75'], '4.75', '9.50'],
        ];
    }

    public function test_custom_store_saves_visible_custom_quick_add_metadata_and_ignores_hidden_optional_fields(): void
    {
        Storage::fake('public');

        Option::setCustomQuickAddFieldLayout([
            ['field' => ProductField::Circle->value, 'visible' => true],
            ['field' => ProductField::Author->value, 'visible' => true],
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => true],
            ['field' => ProductField::VoiceActor->value, 'visible' => false],
            ['field' => ProductField::SampleImages->value, 'visible' => false],
        ]);

        $workId = Product::factory()->make()->id;

        $response = $this->post('/store/custom', $this->customStorePayload($workId, [
            'work_name' => 'CUSTOM_VISIBLE_METADATA_TOKEN',
            'circle' => 'CUSTOM_VISIBLE_CIRCLE_TOKEN',
            'maker_id' => 'RG_CUSTOM_VISIBLE',
            'author' => 'CUSTOM_VISIBLE_AUTHOR_TOKEN',
            'voice_actor' => 'MALICIOUS_CUSTOM_VOICE_TOKEN',
            'description' => 'CUSTOM_VISIBLE_DESCRIPTION_TOKEN',
            'description_localized' => 'CUSTOM_VISIBLE_EN_DESCRIPTION_TOKEN',
            'sample_images' => [
                UploadedFile::fake()->create('hidden-sample.txt', 1, 'text/plain'),
            ],
            'sample_image_order' => ['not-a-valid-image-order'],
        ]));

        $response->assertSessionHasNoErrors();

        $product = Product::query()->whereKey($workId)->firstOrFail();

        $this->assertSame('CUSTOM_VISIBLE_CIRCLE_TOKEN', $product->circle);
        $this->assertSame('RG_CUSTOM_VISIBLE', $product->maker_id);
        $this->assertSame('CUSTOM_VISIBLE_DESCRIPTION_TOKEN', $product->description);
        $this->assertSame('CUSTOM_VISIBLE_EN_DESCRIPTION_TOKEN', $product->localizations()->where('locale', DlsiteLanguage::English->value)->value('description'));
        $this->assertSame([], $product->sample_images);
        $this->assertDatabaseHas('contributors', ['name' => 'CUSTOM_VISIBLE_AUTHOR_TOKEN']);
        $this->assertDatabaseMissing('contributors', ['name' => 'MALICIOUS_CUSTOM_VOICE_TOKEN']);
        $this->assertFalse(Storage::disk('public')->exists("Works/{$workId}/sample_1.jpg"));
    }

    public function test_custom_store_saves_visible_split_description_and_nulls_hidden_language(): void
    {
        Storage::fake('public');

        Option::setCustomQuickAddFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);

        $workId = Product::factory()->make()->id;

        $this->post('/store/custom', $this->customStorePayload($workId, [
            'work_name' => 'CUSTOM_SPLIT_DESCRIPTION_TOKEN',
            'description' => 'CUSTOM_VISIBLE_SPLIT_JP_DESCRIPTION',
            'description_localized' => 'MALICIOUS_HIDDEN_SPLIT_EN_DESCRIPTION',
        ]))->assertSessionHasNoErrors();

        $product = Product::query()->whereKey($workId)->firstOrFail();

        $this->assertSame('CUSTOM_VISIBLE_SPLIT_JP_DESCRIPTION', $product->description);
        $this->assertNull($product->localizations()->where('locale', DlsiteLanguage::English->value)->value('description'));
    }

    public function test_custom_store_accepts_missing_cover_image(): void
    {
        Storage::fake('public');

        $workId = Product::factory()->make()->id;
        $form = $this->get('/create/custom');
        $this->assertCount(0, $this->responseXPath($form)->query('//input[@type="file" and @required]'));

        $response = $this->from('/create/custom')->post('/store/custom', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $workId,
            'work_name' => 'CUSTOM_NO_COVER_TOKEN',
            'age_category' => 'ALL_AGES',
        ]);

        $response->assertRedirect('/#' . $workId);
        $response->assertSessionHasNoErrors();
        $this->assertDatabaseHas('products', ['id' => $workId, 'work_image' => null]);
        $this->assertSame([], Storage::disk('public')->allFiles('Works'));
        $index = $this->get('/')->assertOk()->assertSee('CUSTOM_NO_COVER_TOKEN');
        $xpath = $this->responseXPath($index);
        $this->assertCount(1, $xpath->query('//tr[@id="' . $workId . '"]//div[@data-index-image-viewer-placeholder]'));
        $index->assertDontSee('images/No Image.png', false);
    }

    public function test_index_image_uses_stored_work_image_path(): void
    {
        Product::factory()->create([
            'work_name' => 'IMAGE_PRIMARY_TOKEN',
            'work_image' => 'storage/Works/PRIMARY/cover.webp',
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('IMAGE_PRIMARY_TOKEN')
            ->assertSee('src="storage/Works/PRIMARY/cover.webp"', false)
            ->assertDontSee('data-index-image-viewer-placeholder=""', false);
    }

    public function test_custom_store_keeps_matching_existing_genre_editable_as_custom_tag(): void
    {
        Storage::fake('public');

        $existingGenre = $this->createGenre('Existing Store Auto Genre', Genre::TYPE_AUTO_GENERATED_ENGLISH);
        $workId = Product::factory()->make()->id;

        $response = $this->post('/store/custom', $this->customStorePayload($workId, [
            'work_name' => 'CUSTOM_EXISTING_GENRE_TOKEN',
            'genre_custom' => 'Existing Store Auto Genre',
        ]));

        $response->assertSessionHasNoErrors();

        $product = Product::query()->whereKey($workId)->firstOrFail();
        $product->load(['genres', 'customGenres']);

        $this->assertSame([$existingGenre->getKey()], $product->genres->pluck('id')->all());
        $this->assertSame([], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame(['Existing Store Auto Genre'], $product->customGenres->pluck('title')->all());

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('No fetched tags.')
            ->assertSee('Existing Store Auto Genre');
    }

    public function test_custom_store_returns_to_new_work_on_calculated_index_page(): void
    {
        Storage::fake('public');
        Option::setIndexPerPage(2);

        Product::factory()->create(['id' => 'RJ000000005', 'progress' => 'Listening']);
        Product::factory()->create(['id' => 'RJ000000004', 'progress' => 'Listening']);
        Product::factory()->create(['id' => 'RJ000000002', 'progress' => 'Listening']);
        Product::factory()->create(['id' => 'RJ000000001', 'progress' => 'Listening']);

        $workId = 'RJ000000003';

        $response = $this->post('/store/custom', $this->customStorePayload($workId, [
            'progress' => 'Listening',
            'return_query' => [
                'progress' => 'Listening',
                'page' => '9',
            ],
        ]));

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/?progress=Listening&page=2#{$workId}");
    }

    public function test_modal_custom_store_returns_completion_response_with_calculated_target(): void
    {
        Storage::fake('public');
        $workId = Product::factory()->make()->id;

        $response = $this->post('/store/custom', $this->customStorePayload($workId, [
            'modal' => '1',
            'return_query' => ['progress' => 'Listening'],
            'progress' => 'Listening',
        ]));

        $response->assertOk()
            ->assertViewIs('WorkFormCompleted')
            ->assertViewHas('redirectUrl', "/?progress=Listening#{$workId}")
            ->assertSee('css/work-form-completed.css', false)
            ->assertSee('<html lang="en">', false)
            ->assertSee('<title>Saved successfully</title>', false)
            ->assertSee('class="work-form-completed-page"', false)
            ->assertSee('Changes saved')
            ->assertSee('Your change was saved successfully. You can continue if this window does not close automatically.')
            ->assertSee('>Continue</a>', false)
            ->assertSee('target="_top"', false)
            ->assertSee('work-form-completed', false);
        $this->assertDatabaseHas('products', ['id' => $workId]);
    }

    public function test_custom_store_returns_to_new_work_on_calculated_custom_sort_page(): void
    {
        Storage::fake('public');
        Option::setIndexPerPage(2);

        Product::factory()->create(['id' => 'RJ000000001', 'score' => 1]);
        Product::factory()->create(['id' => 'RJ000000002', 'score' => 3]);
        Product::factory()->create(['id' => 'RJ000000004', 'score' => 7]);
        Product::factory()->create(['id' => 'RJ000000005', 'score' => 9]);

        $workId = 'RJ000000003';

        $response = $this->post('/store/custom', $this->customStorePayload($workId, [
            'score' => 5,
            'return_query' => [
                'sort_first_field' => 'score',
                'sort_first_direction' => 'asc',
                'page' => '9',
            ],
        ]));

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/?sort_first_field=score&sort_first_direction=asc&page=2#{$workId}");
    }

    public function test_custom_store_from_non_index_quick_add_returns_to_new_work_on_index(): void
    {
        Storage::fake('public');

        $workId = Product::factory()->make()->id;

        $response = $this->post('/store/custom', $this->customStorePayload($workId, [
            'return_route' => 'tags.index',
            'return_query' => [
                'search' => 'rain',
            ],
        ]));

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/#{$workId}");
    }

    public function test_custom_store_preserves_matching_tag_filter_for_new_work(): void
    {
        Storage::fake('public');

        $workId = Product::factory()->make()->id;

        $response = $this->post('/store/custom', $this->customStorePayload($workId, [
            'genre_custom' => 'VisibleTag',
            'return_query' => [
                'tags' => 'VisibleTag',
                'tag_match' => 'all',
            ],
        ]));

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/?tags=VisibleTag&tag_match=all#{$workId}");
    }

    public function test_custom_store_drops_hiding_tag_filter_for_new_work(): void
    {
        Storage::fake('public');

        $workId = Product::factory()->make()->id;

        $response = $this->post('/store/custom', $this->customStorePayload($workId, [
            'genre_custom' => 'VisibleTag',
            'return_query' => [
                'tags' => 'HiddenTag',
                'tag_match' => 'all',
            ],
        ]));

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/#{$workId}");
    }

    public function test_custom_store_rejects_missing_required_fields(): void
    {
        $response = $this->from('/create/custom')->post('/store/custom', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => Product::factory()->make()->id,
        ]);

        $response->assertRedirect('/create/custom');
        $response->assertSessionHasErrors(['work_name', 'age_category']);
    }

    public function test_custom_store_rejects_duplicate_product_code(): void
    {
        Storage::fake('public');

        $existing = Product::factory()->create();

        $response = $this->from('/create/custom')->post('/store/custom', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => $existing->id,
            'work_name' => 'CUSTOM_DUPLICATE_TOKEN',
            'age_category' => 'ALL_AGES',
        ]);

        $response->assertRedirect('/create/custom');
        $response->assertSessionHasErrors(['id']);
    }

    public function test_custom_store_rejects_invalid_age_category(): void
    {
        Storage::fake('public');

        $response = $this->from('/create/custom')->post('/store/custom', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => Product::factory()->make()->id,
            'work_name' => 'CUSTOM_INVALID_AGE_TOKEN',
            'age_category' => 'NOT_VALID',
        ]);

        $response->assertRedirect('/create/custom');
        $response->assertSessionHasErrors(['age_category']);
    }

    public function test_custom_store_rejects_non_image_cover_upload(): void
    {
        Storage::fake('public');

        $response = $this->from('/create/custom')->post('/store/custom', [
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => Product::factory()->make()->id,
            'work_name' => 'CUSTOM_INVALID_IMAGE_TOKEN',
            'age_category' => 'ALL_AGES',
            'work_image' => UploadedFile::fake()->create('cover.txt', 1, 'text/plain'),
        ]);

        $response->assertRedirect('/create/custom');
        $response->assertSessionHasErrors(['work_image']);
    }

    public function test_update_requires_work_name(): void
    {
        $product = Product::factory()->create();

        $this->from("/edit/{$product->id}")
            ->post("/update/{$product->id}", [
                'progress' => 'Listening',
            ])
            ->assertRedirect("/edit/{$product->id}")
            ->assertSessionHasErrors(['work_name']);
    }

    public function test_update_saves_listening_fields(): void
    {
        $oldCustomGenre = $this->createGenre('OldTag', Genre::TYPE_CUSTOM);
        $existingEnglishGenre = $this->createGenre('Existing English Genre', Genre::TYPE_AUTO_GENERATED_ENGLISH);

        $product = Product::factory()->withTitles('UPDATE_OLD_NAME_TOKEN', 'UPDATE_OLD_EN_TOKEN')->create([
            'progress' => 'Plan to Listen',
            'score' => null,
            'series' => null,
            'notes' => null,
        ]);
        $this->attachGenres($product, [$oldCustomGenre, $existingEnglishGenre]);

        $response = $this->post("/update/{$product->id}", [
            'metadata_language' => DlsiteLanguage::English->value,
            'work_name' => 'UPDATE_NEW_NAME_TOKEN',
            'localized_title' => 'UPDATE_NEW_EN_TOKEN',
            'progress' => 'Completed',
            'score' => 9,
            'series' => 'UPDATE_SERIES_TOKEN',
            'genre_custom' => 'Tag One, Tag Two',
            'notes' => "Line 1\nLine 2",
            'add' => [
                'start_date' => [
                    'month' => '03',
                    'day' => '01',
                    'year' => '2025',
                ],
                'finish_date' => [
                    'month' => '03',
                    'day' => '07',
                    'year' => '2025',
                ],
                'num_re_listen_times' => '3',
                're_listen_value' => '5',
                'priority' => '2',
            ],
            'return_route' => 'index',
            'return_query' => [
                'progress' => 'Plan to Listen',
            ],
            'return_fragment' => $product->id,
        ]);

        $response->assertSessionHasNoErrors();

        $product->refresh()->load('customGenres');

        $this->assertSame('UPDATE_NEW_NAME_TOKEN', $product->work_name);
        $this->assertSame('UPDATE_NEW_EN_TOKEN', $product->localizations()->where('locale', 'en')->value('title'));
        $this->assertSame('Completed', $product->progress);
        $this->assertSame(9, $product->score);
        $this->assertSame('UPDATE_SERIES_TOKEN', $product->series);
        $this->assertEqualsCanonicalizing(
            ['Tag One', 'Tag Two'],
            $product->customGenres->pluck('title')->all()
        );
        $this->assertSame(
            ['Existing English Genre'],
            $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all()
        );
        $this->assertSame("Line 1\nLine 2", $product->notes);
        $this->assertSame('03', (string) data_get($product->start_date, 'month'));
        $this->assertSame('01', (string) data_get($product->start_date, 'day'));
        $this->assertSame('2025', (string) data_get($product->start_date, 'year'));
        $this->assertSame('03', (string) data_get($product->end_date, 'month'));
        $this->assertSame('07', (string) data_get($product->end_date, 'day'));
        $this->assertSame('2025', (string) data_get($product->end_date, 'year'));
        $this->assertSame(3, $product->num_re_listen_times);
        $this->assertSame(5, $product->re_listen_value);
        $this->assertSame(2, $product->priority);
    }

    public function test_update_with_semantically_unchanged_dates_does_not_touch_product(): void
    {
        $product = Product::factory()->withTitles('UNCHANGED_DATES_TIMESTAMP_TOKEN', null)->create([
            'start_date' => ['year' => '2025', 'month' => '03', 'day' => '01'],
            'end_date' => ['year' => '2025', 'month' => '03', 'day' => '07'],
        ]);
        $updatedAt = $product->updated_at;
        $this->travelTo($updatedAt->copy()->addMinute());

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'add' => [
                'start_date' => [
                    'month' => '03',
                    'day' => '01',
                    'year' => '2025',
                ],
                'finish_date' => [
                    'month' => '03',
                    'day' => '07',
                    'year' => '2025',
                ],
            ],
        ])->assertSessionHasNoErrors();

        $this->assertTrue($product->fresh()->updated_at->equalTo($updatedAt));

        $this->travelBack();
    }

    public function test_update_with_an_actual_date_change_touches_product(): void
    {
        $product = Product::factory()->withTitles('CHANGED_DATE_TIMESTAMP_TOKEN', null)->create([
            'start_date' => ['year' => '2025', 'month' => '03', 'day' => '01'],
            'end_date' => ['year' => '2025', 'month' => '03', 'day' => '07'],
        ]);
        $updatedAt = $product->updated_at;
        $this->travelTo($updatedAt->copy()->addMinute());

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'add' => [
                'start_date' => [
                    'month' => '03',
                    'day' => '02',
                    'year' => '2025',
                ],
                'finish_date' => [
                    'month' => '03',
                    'day' => '07',
                    'year' => '2025',
                ],
            ],
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame('02', (string) data_get($product->start_date, 'day'));
        $this->assertTrue($product->updated_at->greaterThan($updatedAt));

        $this->travelBack();
    }

    public function test_update_payload_applies_only_editable_submitted_fields(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::Progress->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::Score->value, 'visible' => true, 'editable' => false],
            ['field' => ProductField::Series->value, 'visible' => false, 'editable' => false],
            ['field' => ProductField::AgeCategory->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::StartDate->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::FinishDate->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::TotalTimesReListened->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::ReListenValue->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::Priority->value, 'visible' => true, 'editable' => true],
        ]);

        $product = Product::factory()->create([
            'work_name' => 'UPDATE_PAYLOAD_MAP_TOKEN',
            'age_category' => 'R18',
            'progress' => 'Plan to Listen',
            'score' => 3,
            'series' => 'Preserved Series',
            'start_date' => ['month' => '01', 'day' => '01', 'year' => '2024'],
            'end_date' => ['month' => '01', 'day' => '02', 'year' => '2024'],
            'num_re_listen_times' => 1,
            're_listen_value' => 2,
            'priority' => 1,
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'age_category' => 'ALL_AGES',
            'progress' => 'Completed',
            'score' => 9,
            'series' => 'Attempted Overwrite',
            'add' => [
                'start_date' => [
                    'month' => '02',
                    'day' => '03',
                    'year' => '2025',
                ],
                'finish_date' => [
                    'month' => '02',
                    'day' => '04',
                    'year' => '2025',
                ],
                'num_re_listen_times' => '5',
                're_listen_value' => '4',
                'priority' => '2',
            ],
        ])->assertSessionHasNoErrors();

        $product->refresh();

        $this->assertSame('ALL_AGES', $product->age_category);
        $this->assertSame('Completed', $product->progress);
        $this->assertSame(3, $product->score);
        $this->assertSame('Preserved Series', $product->series);
        $this->assertSame('02', (string) data_get($product->start_date, 'month'));
        $this->assertSame('04', (string) data_get($product->end_date, 'day'));
        $this->assertSame(5, $product->num_re_listen_times);
        $this->assertSame(4, $product->re_listen_value);
        $this->assertSame(2, $product->priority);
    }

    public function test_readonly_dlsite_rating_and_score_follow_the_selected_scale(): void
    {
        Option::setRatingScale(RatingScale::Five);
        Option::setEditFieldLayout([
            ['field' => ProductField::DLSiteRating->value, 'visible' => true, 'editable' => false],
            ['field' => ProductField::Score->value, 'visible' => true, 'editable' => false],
        ]);

        $product = Product::factory()->create([
            'work_name' => 'EDIT_DLSITE_RATING_TOKEN',
            'score' => 9,
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 1000,
        ]);

        foreach (
            [
                [RatingScale::Five, '4.97', '4.5'],
                [RatingScale::Ten, '9.93', '9'],
            ] as [$scale, $ratingValue, $scoreValue]
        ) {
            Option::setRatingScale($scale);
            $response = $this->get("/edit/{$product->id}")
                ->assertOk();

            $xpath = $this->responseXPath($response);
            $this->assertSame($ratingValue . ' (1,000 votes)', $xpath->evaluate('normalize-space(//tr[td[normalize-space()="DLsite Rating"]]/td[2]/div)'));
            $this->assertSame($scoreValue, trim($xpath->evaluate('string(//tr[td[normalize-space()="Score"]]/td[2]/div)')));
            $this->assertCount(0, $xpath->query('//input[@name="dlsite_rating"]'));
        }
    }

    public function test_readonly_dlsite_rating_handles_missing_values_and_vote_counts(): void
    {
        Option::setRatingScale(RatingScale::Five);
        Option::setEditFieldLayout([
            ['field' => ProductField::DLSiteRating->value, 'visible' => true, 'editable' => false],
        ]);
        $product = Product::factory()->create();

        foreach ([[null, 1, '(1 vote)'], [null, 0, '(0 votes)'], [null, null, '-'], ['4.97', null, '4.97']] as [$rating, $count, $expected]) {
            $product->update([
                'dlsite_rating_5' => $rating,
                'dlsite_rating_10' => $rating === null ? null : '9.93',
                'dlsite_rating_count' => $count,
            ]);
            $xpath = $this->responseXPath($this->get("/edit/{$product->id}")->assertOk());
            $this->assertSame($expected, $xpath->evaluate('normalize-space(//tr[td[normalize-space()="DLsite Rating"]]/td[2]/div)'));
        }
    }

    public function test_update_preserves_readonly_dlsite_rating_values(): void
    {
        Option::setRatingScale(RatingScale::Five);
        Option::setEditFieldLayout([
            ['field' => ProductField::DLSiteRating->value, 'visible' => true, 'editable' => false],
        ]);
        $product = Product::factory()->create([
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 1000,
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'dlsite_rating' => '4.75',
            'dlsite_rating_count' => '2000',
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame('4.97', $product->dlsite_rating_5);
        $this->assertSame('9.93', $product->dlsite_rating_10);
        $this->assertSame(1000, $product->dlsite_rating_count);
    }

    public function test_edit_dlsite_rating_inputs_follow_the_selected_scale_and_keep_canonical_scores(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::DLSiteRating->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::Score->value, 'visible' => true, 'editable' => true],
        ]);
        $product = Product::factory()->create([
            'score' => 9,
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 1000,
        ]);

        foreach ([[RatingScale::Five, '4.97'], [RatingScale::Ten, '9.93']] as [$scale, $ratingValue]) {
            Option::setRatingScale($scale);
            $xpath = $this->responseXPath($this->get("/edit/{$product->id}")->assertOk());
            $this->assertSame($ratingValue, $xpath->evaluate('string(//input[@name="dlsite_rating"]/@value)'));
            $this->assertSame($scale->value, $xpath->evaluate('string(//input[@name="dlsite_rating"]/@max)'));
            $this->assertSame('1000', $xpath->evaluate('string(//input[@name="dlsite_rating_count"]/@value)'));
            $this->assertSame('9', $xpath->evaluate('string(//select[@name="score"]/option[@selected]/@value)'));
            $this->assertSame('(9) Great', $xpath->evaluate('normalize-space(//select[@name="score"]/option[@selected])'));
        }
    }

    public function test_invalid_dlsite_rating_restores_submitted_form_values(): void
    {
        Option::setRatingScale(RatingScale::Five);
        Option::setEditFieldLayout([
            ['field' => ProductField::DLSiteRating->value, 'visible' => true, 'editable' => true],
            ['field' => ProductField::Score->value, 'visible' => true, 'editable' => true],
        ]);
        $product = Product::factory()->create(['score' => 9]);

        $this->from("/edit/{$product->id}")->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'score' => '7',
            'dlsite_rating' => '5.01',
            'dlsite_rating_count' => '0',
        ])->assertRedirect("/edit/{$product->id}")->assertSessionHasErrors('dlsite_rating');

        $xpath = $this->responseXPath($this->get("/edit/{$product->id}")->assertOk());
        $this->assertSame('5.01', $xpath->evaluate('string(//input[@name="dlsite_rating"]/@value)'));
        $this->assertSame('0', $xpath->evaluate('string(//input[@name="dlsite_rating_count"]/@value)'));
        $this->assertSame('7', $xpath->evaluate('string(//select[@name="score"]/option[@selected]/@value)'));
        $this->assertSame(9, $product->fresh()->score);
    }

    public function test_updating_dlsite_vote_count_preserves_independently_rounded_ratings(): void
    {
        Option::setRatingScale(RatingScale::Five);
        Option::setEditFieldLayout([
            ['field' => ProductField::DLSiteRating->value, 'visible' => true, 'editable' => true],
        ]);
        $product = Product::factory()->create([
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 1000,
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'dlsite_rating' => '4.97',
            'dlsite_rating_count' => '1001',
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame('4.97', $product->dlsite_rating_5);
        $this->assertSame('9.93', $product->dlsite_rating_10);
        $this->assertSame(1001, $product->dlsite_rating_count);
    }

    public function test_updating_manual_dlsite_rating_converts_both_cached_scales(): void
    {
        Option::setRatingScale(RatingScale::Five);
        Option::setEditFieldLayout([
            ['field' => ProductField::DLSiteRating->value, 'visible' => true, 'editable' => true],
        ]);
        $product = Product::factory()->create([
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 1000,
        ]);
        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'dlsite_rating' => '4.75',
            'dlsite_rating_count' => '2000',
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame('4.75', $product->dlsite_rating_5);
        $this->assertSame('9.50', $product->dlsite_rating_10);
        $this->assertSame(2000, $product->dlsite_rating_count);
    }

    public function test_update_clears_dlsite_ratings_without_touching_already_null_values(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::DLSiteRating->value, 'visible' => true, 'editable' => true],
        ]);
        $product = Product::factory()->withEnglishTitle(null)->create([
            'dlsite_rating_5' => '4.97',
            'dlsite_rating_10' => '9.93',
            'dlsite_rating_count' => 1000,
        ]);
        $updatedAt = $product->updated_at;
        $this->travelTo($updatedAt->copy()->addMinute());

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertSame('4.97', $product->dlsite_rating_5);
        $this->assertSame('9.93', $product->dlsite_rating_10);
        $this->assertSame(1000, $product->dlsite_rating_count);
        $this->assertTrue($product->updated_at->equalTo($updatedAt));

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'dlsite_rating' => '',
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertNull($product->dlsite_rating_5);
        $this->assertNull($product->dlsite_rating_10);
        $this->assertSame(1000, $product->dlsite_rating_count);
        $this->assertTrue($product->updated_at->greaterThan($updatedAt));

        $updatedAt = $product->updated_at;
        $this->travelTo($updatedAt->copy()->addMinute());
        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'dlsite_rating' => null,
        ])->assertSessionHasNoErrors();

        $product->refresh();
        $this->assertNull($product->dlsite_rating_5);
        $this->assertNull($product->dlsite_rating_10);
        $this->assertSame(1000, $product->dlsite_rating_count);
        $this->assertTrue($product->updated_at->equalTo($updatedAt));
        $this->travelBack();
    }

    public function test_update_preserves_non_editable_title_fields_when_not_submitted(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::Title->value, 'visible' => true, 'editable' => false],
            ['field' => ProductField::Progress->value, 'visible' => true, 'editable' => true],
        ]);

        $product = Product::factory()->withTitles('READONLY_UPDATE_JP_TITLE_TOKEN', 'READONLY_UPDATE_EN_TITLE_TOKEN')->create([
            'progress' => 'Plan to Listen',
        ]);

        $this->post("/update/{$product->id}", [
            'metadata_language' => DlsiteLanguage::English->value,
            'work_name' => 'MALICIOUS_READONLY_TITLE_TOKEN',
            'localized_title' => 'MALICIOUS_READONLY_EN_TITLE_TOKEN',
            'progress' => 'Completed',
        ])->assertSessionHasNoErrors();

        $product->refresh();

        $this->assertSame('READONLY_UPDATE_JP_TITLE_TOKEN', $product->work_name);
        $this->assertSame('READONLY_UPDATE_EN_TITLE_TOKEN', $product->localizations()->where('locale', 'en')->value('title'));
        $this->assertSame('Completed', $product->progress);
    }

    public function test_update_does_not_clear_hidden_edit_layout_fields(): void
    {
        Option::setEditFieldLayout([
            ['field' => 'series', 'visible' => false, 'editable' => false],
            ['field' => 'voice_actor', 'visible' => false, 'editable' => false],
        ]);

        $product = Product::factory()->create([
            'work_name' => 'HIDDEN_EDIT_OLD_TITLE',
            'series' => 'HIDDEN_EDIT_SERIES_TOKEN',
        ]);
        app(ProductContributorSync::class)->sync($product, [
            ProductContributorRole::VoiceActor->value => ['Hidden Voice Actor'],
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => 'HIDDEN_EDIT_NEW_TITLE',
        ])->assertSessionHasNoErrors();

        $product->refresh();

        $this->assertSame('HIDDEN_EDIT_NEW_TITLE', $product->work_name);
        $this->assertSame('HIDDEN_EDIT_SERIES_TOKEN', $product->series);
        $this->assertSame(
            ['Hidden Voice Actor'],
            app(ProductContributorSync::class)->namesByRole($product)[ProductContributorRole::VoiceActor->value] ?? []
        );
    }

    public function test_update_preserves_hidden_and_readonly_new_edit_rows(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::Notes->value, 'visible' => false, 'editable' => false],
            ['field' => ProductField::StartDate->value, 'visible' => false, 'editable' => false],
            ['field' => ProductField::FinishDate->value, 'visible' => true, 'editable' => false],
            ['field' => ProductField::TotalTimesReListened->value, 'visible' => true, 'editable' => false],
            ['field' => ProductField::ReListenValue->value, 'visible' => false, 'editable' => false],
            ['field' => ProductField::Priority->value, 'visible' => false, 'editable' => false],
        ]);

        $product = Product::factory()->create([
            'work_name' => 'PRESERVE_NEW_EDIT_FIELDS_TOKEN',
            'notes' => 'Preserved notes',
            'start_date' => ['month' => '01', 'day' => '02', 'year' => '2025'],
            'end_date' => ['month' => '01', 'day' => '03', 'year' => '2025'],
            'num_re_listen_times' => 4,
            're_listen_value' => 5,
            'priority' => 2,
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => 'PRESERVE_NEW_EDIT_FIELDS_UPDATED',
            'notes' => 'Attempted overwrite',
            'add' => [
                'start_date' => [
                    'month' => '02',
                    'day' => '02',
                    'year' => '2026',
                ],
                'finish_date' => [
                    'month' => '02',
                    'day' => '03',
                    'year' => '2026',
                ],
                'num_re_listen_times' => '9',
                're_listen_value' => '1',
                'priority' => '0',
            ],
        ])->assertSessionHasNoErrors();

        $product->refresh();

        $this->assertSame('PRESERVE_NEW_EDIT_FIELDS_UPDATED', $product->work_name);
        $this->assertSame('Preserved notes', $product->notes);
        $this->assertSame('01', (string) data_get($product->start_date, 'month'));
        $this->assertSame('03', (string) data_get($product->end_date, 'day'));
        $this->assertSame(4, $product->num_re_listen_times);
        $this->assertSame(5, $product->re_listen_value);
        $this->assertSame(2, $product->priority);
    }

    public function test_update_parses_quoted_custom_tag_with_commas_as_single_tag(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'QUOTED_TAGS_WORK_TOKEN',
        ]);
        $this->attachGenres($product, [
            $this->createGenre('Old Tag', Genre::TYPE_CUSTOM),
        ]);

        $response = $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => $product->progress,
            'genre_custom' => '"Junior / Senior (at work, school, etc)", Office Lady',
        ]);

        $response->assertSessionHasNoErrors();

        $product->refresh()->load('customGenres');

        $this->assertEqualsCanonicalizing(
            ['Junior / Senior (at work, school, etc)', 'Office Lady'],
            $product->customGenres->pluck('title')->all()
        );
    }

    public function test_update_keeps_matching_existing_genre_editable_when_added_as_custom_tag(): void
    {
        $existingGenre = $this->createGenre('Existing Auto Genre', Genre::TYPE_AUTO_GENERATED_ENGLISH);

        $product = Product::factory()->create([
            'work_name' => 'MATCH_EXISTING_GENRE_TOKEN',
        ]);

        $response = $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => $product->progress,
            'genre_custom' => 'Existing Auto Genre',
        ]);

        $response->assertSessionHasNoErrors();

        $product->refresh()->load(['genres', 'customGenres']);

        $this->assertSame(
            [$existingGenre->getKey()],
            $product->genres->pluck('id')->all()
        );
        $this->assertSame([], $product->fetchedGenresForLanguage(DlsiteLanguage::English)->pluck('genres.title')->all());
        $this->assertSame(
            ['Existing Auto Genre'],
            $product->customGenres->pluck('title')->all()
        );
        $this->assertSame(1, Genre::query()->where('title', 'Existing Auto Genre')->count());

        $this->get("/edit/{$product->id}")
            ->assertOk()
            ->assertSee('No fetched tags.')
            ->assertSee('Existing Auto Genre');
    }

    public function test_update_redirect_rewrites_progress_when_value_changes(): void
    {
        $product = Product::factory()->create([
            'progress' => 'Listening',
            'work_name' => 'REDIRECT_CHANGED_TOKEN',
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => 'Completed',
            'return_route' => 'index',
            'return_query' => [
                'age_category' => 'ALL_AGES',
                'progress' => 'Listening',
            ],
            'return_fragment' => $product->id,
        ])->assertRedirect("/?age_category=ALL_AGES&progress=Completed#{$product->id}");
    }

    public function test_modal_update_returns_completion_response_with_calculated_target(): void
    {
        $product = Product::factory()->create([
            'progress' => 'Listening',
            'work_name' => 'MODAL_UPDATE_WORK',
        ]);

        $this->post("/update/{$product->id}", [
            'modal' => '1',
            'work_name' => 'MODAL_UPDATE_WORK_CHANGED',
            'progress' => 'Completed',
            'return_query' => ['progress' => 'Listening'],
            'return_fragment' => $product->id,
        ])->assertOk()
            ->assertViewIs('WorkFormCompleted')
            ->assertViewHas('redirectUrl', "/?progress=Completed#{$product->id}")
            ->assertSee('work-form-completed', false);

        $this->assertSame('MODAL_UPDATE_WORK_CHANGED', $product->fresh()->work_name);
        $this->assertDatabaseMissing('product_localizations', [
            'product_id' => $product->id,
            'locale' => 'ja',
        ]);
    }

    public function test_update_redirect_drops_search_when_it_would_hide_the_target_work(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'REDIRECT_SEARCH_DROPPED_TOKEN',
            'progress' => 'Listening',
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => 'Completed',
            'return_query' => [
                'progress' => 'Listening',
                'search' => 'rain',
            ],
            'return_fragment' => $product->id,
        ])->assertRedirect("/?progress=Completed#{$product->id}");
    }

    public function test_update_redirect_keeps_progress_query_when_value_is_unchanged(): void
    {
        $product = Product::factory()->create([
            'progress' => 'Listening',
            'work_name' => 'REDIRECT_UNCHANGED_TOKEN',
        ]);

        $redirect = '/?age_category=ALL_AGES&progress=Listening';

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => 'Listening',
            'return_route' => 'index',
            'return_query' => [
                'age_category' => 'ALL_AGES',
                'progress' => 'Listening',
            ],
            'return_fragment' => $product->id,
        ])->assertRedirect("{$redirect}#{$product->id}");
    }

    public function test_update_redirect_drops_saved_page_when_progress_changes(): void
    {
        $product = Product::factory()->create([
            'progress' => 'Listening',
            'work_name' => 'REDIRECT_PAGE_DROP_TOKEN',
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => 'Completed',
            'return_route' => 'index',
            'return_query' => [
                'search' => 'rain',
                'progress' => 'Listening',
                'page' => '4',
            ],
            'return_fragment' => $product->id,
        ])->assertRedirect("/?progress=Completed#{$product->id}");
    }

    public function test_update_drops_filters_that_hide_the_target_work(): void
    {
        $product = Product::factory()->create([
            'progress' => 'Listening',
            'series' => 'VISIBLE_SERIES',
            'work_name' => 'VISIBLE_FILTER_TOKEN',
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => 'Listening',
            'series' => $product->series,
            'return_query' => [
                'progress' => 'Listening',
                'series' => 'HIDING_SERIES',
            ],
            'return_fragment' => $product->id,
        ])->assertRedirect("/?progress=Listening#{$product->id}");
    }

    public function test_update_redirect_drops_circle_filter_when_maker_id_change_hides_target_work(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::Circle->value, 'visible' => true, 'editable' => true],
        ]);

        $product = Product::factory()->create([
            'work_name' => 'MAKER_ID_REDIRECT_DROPPED_TOKEN',
            'circle' => 'Stable Circle Name',
            'maker_id' => 'RG_OLD_MAKER_REDIRECT',
        ]);
        app(ProductContributorSync::class)->sync($product, [
            ProductContributorRole::Circle->value => [$product->circle],
        ], $product->maker_id);

        $response = $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'circle' => $product->circle,
            'maker_id' => 'RG_NEW_MAKER_REDIRECT',
            'return_query' => [
                'circle' => 'RG_OLD_MAKER_REDIRECT',
            ],
            'return_fragment' => $product->id,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/#{$product->id}");
    }

    public function test_update_redirect_keeps_circle_filter_when_maker_id_changes_but_circle_still_matches(): void
    {
        Option::setEditFieldLayout([
            ['field' => ProductField::Circle->value, 'visible' => true, 'editable' => true],
        ]);

        $product = Product::factory()->create([
            'work_name' => 'MAKER_ID_REDIRECT_KEPT_TOKEN',
            'circle' => 'Stable Circle Name',
            'maker_id' => 'RG_OLD_MAKER_REDIRECT',
        ]);
        app(ProductContributorSync::class)->sync($product, [
            ProductContributorRole::Circle->value => [$product->circle],
        ], $product->maker_id);

        $response = $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'circle' => $product->circle,
            'maker_id' => 'RG_NEW_MAKER_REDIRECT',
            'return_query' => [
                'circle' => 'Stable Circle Name',
            ],
            'return_fragment' => $product->id,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/?circle=Stable%20Circle%20Name#{$product->id}");
    }

    public function test_update_preserves_matching_tag_filter_for_target_work(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'VISIBLE_TAG_FILTER_TOKEN',
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'genre_custom' => 'VisibleTag',
            'return_query' => [
                'tags' => 'VisibleTag',
                'tag_match' => 'all',
            ],
            'return_fragment' => $product->id,
        ])->assertRedirect("/?tags=VisibleTag&tag_match=all#{$product->id}");
    }

    public function test_update_preserves_matching_tag_filter_when_custom_tags_do_not_change(): void
    {
        $visibleTag = $this->createGenre('StableVisibleTag', Genre::TYPE_CUSTOM);
        $product = Product::factory()->create(['work_name' => 'STABLE_VISIBLE_TAG_FILTER_TOKEN']);
        $this->attachGenres($product, [$visibleTag]);

        $this->post("/update/{$product->id}", [
            'metadata_language' => DlsiteLanguage::English->value,
            'work_name' => $product->work_name,
            'localized_title' => $product->localizations()->where('locale', 'en')->value('title'),
            'progress' => $product->progress,
            'genre_custom' => 'StableVisibleTag',
            'return_query' => [
                'tags' => 'StableVisibleTag',
                'tag_match' => 'all',
            ],
            'return_fragment' => $product->id,
        ])->assertRedirect("/?tags=StableVisibleTag&tag_match=all#{$product->id}");
    }

    public function test_update_drops_hiding_tag_filter_for_target_work(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'HIDDEN_TAG_FILTER_TOKEN',
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'genre_custom' => 'VisibleTag',
            'return_query' => [
                'tags' => 'HiddenTag',
                'tag_match' => 'all',
            ],
            'return_fragment' => $product->id,
        ])->assertRedirect("/#{$product->id}");
    }

    public function test_update_drops_tag_filter_when_custom_tag_is_removed(): void
    {
        $oldTag = $this->createGenre('RemovedVisibleTag', Genre::TYPE_CUSTOM);
        $product = Product::factory()->create([
            'work_name' => 'REMOVED_TAG_FILTER_TOKEN',
        ]);
        $this->attachGenres($product, [$oldTag]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => $product->progress,
            'genre_custom' => 'ReplacementVisibleTag',
            'return_query' => [
                'tags' => 'RemovedVisibleTag',
                'tag_match' => 'all',
            ],
            'return_fragment' => $product->id,
        ])->assertRedirect("/#{$product->id}");
    }

    public function test_update_drops_english_title_filter_when_image_and_english_title_change_together(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $product = Product::factory()->withEnglishTitle('OLD_ENGLISH_RETURN_TARGET_TOKEN')->create([
            'id' => 'RJ123456789',
            'work_name' => 'RETURN_TARGET_IMAGE_TITLE_WORK',
            'progress' => 'Listening',
        ]);

        $response = $this->post("/update/{$product->id}", [
            'metadata_language' => DlsiteLanguage::English->value,
            'work_name' => $product->work_name,
            'localized_title' => 'NEW_ENGLISH_RETURN_TARGET_TOKEN',
            'work_image' => UploadedFile::fake()->image('replacement.jpg'),
            'return_query' => [
                'title' => 'OLD_ENGLISH_RETURN_TARGET_TOKEN',
            ],
            'return_fragment' => $product->id,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/#{$product->id}");
        $this->assertSame(
            'NEW_ENGLISH_RETURN_TARGET_TOKEN',
            $product->localizations()->where('locale', 'en')->value('title'),
        );
    }

    public function test_update_drops_each_hiding_visibility_filter_group(): void
    {
        $scenarios = [
            'search' => ['search' => 'HIDDEN_SEARCH_TOKEN'],
            'title' => ['title' => 'HIDDEN_TITLE_TOKEN'],
            'notes' => ['notes' => 'HIDDEN_NOTES_TOKEN'],
            'genre' => ['genre' => 'HiddenGenreToken'],
            'circle' => ['circle' => 'HIDDEN_CIRCLE_TOKEN'],
            'voice_actor' => ['voice_actor' => 'HIDDEN_VOICE_TOKEN'],
            'description' => ['description' => 'HIDDEN_DESCRIPTION_TOKEN'],
            'age_category' => ['age_category' => 'R18'],
            'score' => ['score' => '1'],
            'priority' => ['priority' => '0'],
            'num_re_listen_times' => ['num_re_listen_times' => '9'],
            're_listen_value' => ['re_listen_value' => '1'],
        ];

        foreach ($scenarios as $name => $hidingQuery) {
            $product = Product::factory()->create([
                'work_name' => "VISIBLE_FILTER_{$name}",
                'age_category' => 'ALL_AGES',
                'progress' => 'Listening',
            ]);

            $response = $this->post("/update/{$product->id}", [
                'metadata_language' => DlsiteLanguage::English->value,
                'work_name' => $product->work_name,
                'localized_title' => "VISIBLE_ENGLISH_{$name}",
                'progress' => 'Listening',
                'score' => 8,
                'series' => "VISIBLE_SERIES_{$name}",
                'genre_custom' => "VisibleGenre{$name}",
                'notes' => "VISIBLE_NOTES_{$name}",
                'add' => [
                    'num_re_listen_times' => '3',
                    're_listen_value' => '4',
                    'priority' => '2',
                ],
                'return_query' => array_merge([
                    'progress' => 'Listening',
                ], $hidingQuery),
                'return_fragment' => $product->id,
            ]);

            $response->assertSessionHasNoErrors();
            $response->assertRedirect("/?progress=Listening#{$product->id}");
        }
    }

    public function test_update_return_target_drops_search_that_only_matches_hidden_description(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => false],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);

        $product = Product::factory()->create([
            'work_name' => 'VISIBLE_DESCRIPTION_RETURN_TARGET_WORK',
            'progress' => 'Listening',
            'description' => 'HIDDEN_DESCRIPTION_RETURN_TARGET_TOKEN',
        ]);

        $response = $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => 'Listening',
            'return_query' => [
                'search' => 'HIDDEN_DESCRIPTION_RETURN_TARGET_TOKEN',
            ],
            'return_fragment' => $product->id,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/#{$product->id}");
    }

    public function test_update_return_target_keeps_search_that_matches_visible_description(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => true],
        ]);

        $product = Product::factory()->create([
            'work_name' => 'VISIBLE_DESCRIPTION_COLUMN_RETURN_TARGET_WORK',
            'progress' => 'Listening',
            'description' => 'VISIBLE_DESCRIPTION_COLUMN_RETURN_TARGET_TOKEN',
        ]);

        $response = $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => 'Listening',
            'return_query' => [
                'search' => 'VISIBLE_DESCRIPTION_COLUMN_RETURN_TARGET_TOKEN',
            ],
            'return_fragment' => $product->id,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/?search=VISIBLE_DESCRIPTION_COLUMN_RETURN_TARGET_TOKEN#{$product->id}");
    }

    public function test_update_return_target_keeps_search_that_matches_hidden_description_when_override_is_enabled(): void
    {
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => false],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);
        Option::setIndexSearchHiddenDescriptionsEnabled(true);

        $product = Product::factory()->create([
            'work_name' => 'OVERRIDE_DESCRIPTION_RETURN_TARGET_WORK',
            'progress' => 'Listening',
            'description' => 'OVERRIDE_DESCRIPTION_RETURN_TARGET_TOKEN',
        ]);

        $response = $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => 'Listening',
            'return_query' => [
                'search' => 'OVERRIDE_DESCRIPTION_RETURN_TARGET_TOKEN',
            ],
            'return_fragment' => $product->id,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/?search=OVERRIDE_DESCRIPTION_RETURN_TARGET_TOKEN#{$product->id}");
    }

    public function test_update_returns_to_target_work_on_calculated_custom_sort_page(): void
    {
        Option::setIndexPerPage(2);

        Product::factory()->create(['id' => 'RJ000000101', 'score' => 1]);
        Product::factory()->create(['id' => 'RJ000000102', 'score' => 3]);
        $product = Product::factory()->create([
            'id' => 'RJ000000103',
            'work_name' => 'CUSTOM_SORT_UPDATE_TARGET',
            'score' => 5,
        ]);
        Product::factory()->create(['id' => 'RJ000000104', 'score' => 7]);
        Product::factory()->create(['id' => 'RJ000000105', 'score' => 9]);

        $response = $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => $product->progress,
            'score' => 5,
            'return_query' => [
                'sort_first_field' => 'score',
                'sort_first_direction' => 'asc',
                'page' => '9',
            ],
            'return_fragment' => $product->id,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/?sort_first_field=score&sort_first_direction=asc&page=2#{$product->id}");
    }

    public function test_saving_edits_from_a_seeded_random_order_page_returns_to_the_displayed_work(): void
    {
        Option::setIndexPerPage(2);
        $products = Product::factory()->count(5)->create(['score' => 8])->keyBy('id');
        $query = ['score' => '8', 'sort_first_field' => 'random_order', 'random_order_seed' => '12345', 'page' => '2'];
        $url = '/?' . http_build_query($query);
        $index = $this->responseXPath($this->get($url));
        $product = $products->get($index->evaluate('string((//tr[@class="list-table-data"])[1]/@id)'));
        $this->assertNotNull($product);

        $form = [
            'work_name' => $product->work_name,
            'progress' => $product->progress,
            'return_query' => $query,
            'return_fragment' => $product->id,
        ];

        $this->post(route('products.update', $product), [...$form, 'notes' => 'Edited on the Random Order list'])
            ->assertSessionHasNoErrors()
            ->assertRedirect("{$url}#{$product->id}");
        $this->assertSame('Edited on the Random Order list', $product->fresh()->notes);
        $this->assertSame(1, $this->responseXPath($this->get($url))->query("//tr[@id='{$product->id}']")->length);

        $urlWithoutScore = '/?sort_first_field=random_order&random_order_seed=12345&page=2';
        $this->post(route('products.update', $product), [...$form, 'score' => 9])
            ->assertSessionHasNoErrors()
            ->assertRedirect("{$urlWithoutScore}#{$product->id}");
        $this->assertSame(1, $this->responseXPath($this->get($urlWithoutScore))->query("//tr[@id='{$product->id}']")->length);
    }

    public function test_update_with_unchanged_visibility_fields_keeps_saved_page_and_filters(): void
    {
        Option::setIndexPerPage(2);

        Product::factory()->create([
            'id' => 'RJ000000101',
            'progress' => 'Listening',
            'series' => 'VISIBLE_SERIES',
            'score' => 1,
        ]);
        Product::factory()->create([
            'id' => 'RJ000000102',
            'progress' => 'Listening',
            'series' => 'VISIBLE_SERIES',
            'score' => 3,
        ]);
        $product = Product::factory()->create([
            'id' => 'RJ000000103',
            'work_name' => 'UNCHANGED_VISIBILITY_TARGET',
            'progress' => 'Listening',
            'series' => 'VISIBLE_SERIES',
            'score' => 5,
        ]);
        Product::factory()->create([
            'id' => 'RJ000000104',
            'progress' => 'Listening',
            'series' => 'VISIBLE_SERIES',
            'score' => 7,
        ]);

        $response = $this->post("/update/{$product->id}", [
            'metadata_language' => DlsiteLanguage::English->value,
            'work_name' => $product->work_name,
            'localized_title' => $product->localizations()->where('locale', 'en')->value('title'),
            'progress' => $product->progress,
            'score' => 5,
            'series' => $product->series,
            'add' => [
                'start_date' => [
                    'year' => '2025',
                    'month' => '03',
                    'day' => '01',
                ],
            ],
            'return_query' => [
                'progress' => 'Listening',
                'series' => 'VISIBLE_SERIES',
                'sort_first_field' => 'score',
                'sort_first_direction' => 'asc',
                'page' => '2',
            ],
            'return_fragment' => $product->id,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/?series=VISIBLE_SERIES&progress=Listening&sort_first_field=score&sort_first_direction=asc&page=2#{$product->id}");
    }

    public function test_update_workflow_returns_to_visible_work_after_filter_sort_and_page_changes(): void
    {
        Option::setIndexPerPage(2);

        Product::factory()->create([
            'id' => 'RJ000000101',
            'work_name' => 'WORKFLOW_LISTENING_SCORE_ONE',
            'progress' => 'Listening',
            'series' => 'OLD_WORKFLOW_SERIES',
            'score' => 1,
        ]);
        Product::factory()->create([
            'id' => 'RJ000000102',
            'work_name' => 'WORKFLOW_LISTENING_SCORE_THREE',
            'progress' => 'Listening',
            'series' => 'OLD_WORKFLOW_SERIES',
            'score' => 3,
        ]);
        Product::factory()->create(['id' => 'RJ000000201', 'progress' => 'Completed', 'score' => 1]);
        Product::factory()->create(['id' => 'RJ000000202', 'progress' => 'Completed', 'score' => 3]);
        Product::factory()->create(['id' => 'RJ000000204', 'progress' => 'Completed', 'score' => 7]);
        Product::factory()->create(['id' => 'RJ000000205', 'progress' => 'Completed', 'score' => 9]);

        $product = Product::factory()->create([
            'id' => 'RJ000000103',
            'work_name' => 'WORKFLOW_VISIBLE_UPDATE_TARGET',
            'progress' => 'Listening',
            'series' => 'OLD_WORKFLOW_SERIES',
            'score' => 5,
        ]);
        $returnQuery = [
            'progress' => 'Listening',
            'series' => 'OLD_WORKFLOW_SERIES',
            'sort_first_field' => 'score',
            'sort_first_direction' => 'asc',
            'page' => '2',
        ];

        $this->get('/?' . http_build_query($returnQuery))
            ->assertOk()
            ->assertSee($product->work_name)
            ->assertDontSee('WORKFLOW_LISTENING_SCORE_ONE');

        $this->get("/edit/{$product->id}?" . http_build_query([
            'return_query' => $returnQuery,
            'return_fragment' => $product->id,
        ]))
            ->assertOk()
            ->assertSeeInOrder(['name="return_query[series]"', 'value="OLD_WORKFLOW_SERIES"'], false)
            ->assertSeeInOrder(['name="return_query[sort_first_field]"', 'value="score"'], false)
            ->assertSeeInOrder(['name="return_query[page]"', 'value="2"'], false);

        $response = $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => 'Completed',
            'score' => 5,
            'series' => 'NEW_WORKFLOW_SERIES',
            'return_query' => $returnQuery,
            'return_fragment' => $product->id,
        ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect("/?progress=Completed&sort_first_field=score&sort_first_direction=asc&page=2#{$product->id}");
    }

    public function test_update_ignores_return_route_and_returns_to_index_work_anchor(): void
    {
        $product = Product::factory()->create([
            'progress' => 'Listening',
            'work_name' => 'REDIRECT_TAGS_TOKEN',
        ]);

        $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => 'Completed',
            'return_route' => 'tags.index',
            'return_query' => [
                'search' => 'rain',
                'page' => '4',
            ],
            'return_fragment' => $product->id,
        ])->assertRedirect("/?progress=Completed#{$product->id}");
    }

    public function test_update_normalizes_empty_listening_fields_to_null(): void
    {
        $product = Product::factory()->create([
            'num_re_listen_times' => 5,
            're_listen_value' => 4,
            'priority' => 2,
            'start_date' => ['month' => '01', 'day' => '01', 'year' => '2025'],
            'end_date' => ['month' => '01', 'day' => '02', 'year' => '2025'],
        ]);

        $response = $this->post("/update/{$product->id}", [
            'work_name' => $product->work_name,
            'progress' => $product->progress,
            'add' => [
                'start_date' => [
                    'month' => '',
                    'day' => '',
                    'year' => '',
                ],
                'finish_date' => [
                    'month' => '',
                    'day' => '',
                    'year' => '',
                ],
                'num_re_listen_times' => '',
                're_listen_value' => '',
                'priority' => '',
            ],
        ]);

        $response->assertSessionHasNoErrors();

        $product->refresh();

        $this->assertNull($product->start_date);
        $this->assertNull($product->end_date);
        $this->assertNull($product->num_re_listen_times);
        $this->assertNull($product->re_listen_value);
        $this->assertNull($product->priority);
    }

    public function test_update_rejects_invalid_date_parts(): void
    {
        $product = Product::factory()->create();

        $response = $this->from("/edit/{$product->id}")
            ->post("/update/{$product->id}", [
                'work_name' => $product->work_name,
                'add' => [
                    'start_date' => [
                        'month' => '13',
                        'day' => '01',
                        'year' => '2025',
                    ],
                ],
            ]);

        $response->assertRedirect("/edit/{$product->id}");
        $response->assertSessionHasErrors(['add.start_date']);
    }

    public function test_update_rejects_each_out_of_range_date_part_boundary(): void
    {
        $product = Product::factory()->create();

        foreach (
            [
                ['month', '0'],
                ['month', '13'],
                ['day', '0'],
                ['day', '32'],
                ['year', '1899'],
                ['year', '2101'],
            ] as [$part, $value]
        ) {
            $this->from("/edit/{$product->id}")
                ->post("/update/{$product->id}", [
                    'work_name' => $product->work_name,
                    'add' => [
                        'start_date' => [$part => $value],
                    ],
                ])
                ->assertRedirect("/edit/{$product->id}")
                ->assertSessionHasErrors(['add.start_date']);
        }
    }

    public function test_update_rejects_invalid_date_order(): void
    {
        $product = Product::factory()->create();

        $response = $this->from("/edit/{$product->id}")
            ->post("/update/{$product->id}", [
                'work_name' => $product->work_name,
                'add' => [
                    'start_date' => [
                        'month' => '05',
                        'day' => '12',
                        'year' => '2025',
                    ],
                    'finish_date' => [
                        'month' => '05',
                        'day' => '01',
                        'year' => '2025',
                    ],
                ],
            ]);

        $response->assertRedirect("/edit/{$product->id}");
        $response->assertSessionHasErrors(['add.finish_date']);
    }

    public function test_destroy_deletes_product_and_redirects(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'DESTROY_TARGET_TOKEN',
        ]);

        $this->post("/destroy/{$product->id}", [
            'return_query' => [
                'progress' => 'Completed',
            ],
        ])->assertRedirect('/?progress=Completed');

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_destroy_deletes_original_work_json_sidecars(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $product = Product::factory()->create(['id' => 'RJ01689827']);
        Storage::disk('local')->put("Works/{$product->id}.json", '{}');
        Storage::disk('local')->put("Works/{$product->id} - RJ01647180.json", '{}');
        Storage::disk('local')->put("Works/{$product->id} - RJ09999999.json", '{}');
        Storage::disk('local')->put("Works/{$product->id} - backup.json", '{}');
        Storage::disk('local')->put('Works/RJ00000001 - RJ01647180.json', '{}');

        $this->post("/destroy/{$product->id}")->assertRedirect('/');

        Storage::disk('local')->assertMissing("Works/{$product->id}.json");
        Storage::disk('local')->assertMissing("Works/{$product->id} - RJ01647180.json");
        Storage::disk('local')->assertMissing("Works/{$product->id} - RJ09999999.json");
        Storage::disk('local')->assertExists("Works/{$product->id} - backup.json");
        Storage::disk('local')->assertExists('Works/RJ00000001 - RJ01647180.json');
    }

    public function test_modal_destroy_returns_completion_response_and_deletes_product(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        $product = Product::factory()->create(['id' => 'RJ1234']);

        $this->post("/destroy/{$product->id}", [
            'modal' => '1',
            'return_query' => ['progress' => 'Completed'],
        ])->assertOk()
            ->assertViewIs('WorkFormCompleted')
            ->assertViewHas('redirectUrl', '/?progress=Completed')
            ->assertSee('<title>&quot;RJ1234&quot; removed</title>', false)
            ->assertSee('<h1 id="work-form-completed-title">&quot;RJ1234&quot; removed</h1>', false)
            ->assertSee('The work was removed from your library.')
            ->assertDontSee('Changes saved')
            ->assertSee('work-form-completed', false);

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_destroy_missing_product_is_safe_no_op_and_redirects(): void
    {
        $missingId = Product::factory()->make()->id;

        $this->post("/destroy/{$missingId}", [
            'return_query' => [
                'progress' => 'Plan to Listen',
            ],
        ])->assertRedirect('/?progress=Plan%20to%20Listen');
    }

    public function test_destroy_clamps_saved_page_to_last_valid_index_page(): void
    {
        Option::setIndexPerPage(2);

        Product::factory()->create(['id' => 'RJ000000003']);
        Product::factory()->create(['id' => 'RJ000000002']);
        $product = Product::factory()->create(['id' => 'RJ000000001']);

        $this->post("/destroy/{$product->id}", [
            'return_query' => [
                'page' => '2',
            ],
        ])->assertRedirect('/');
    }

    public function test_destroy_clamps_saved_page_using_the_filtered_index_result_set(): void
    {
        Option::setIndexPerPage(2);

        Product::factory()->create(['id' => 'RJ000000003', 'progress' => 'Listening']);
        Product::factory()->create(['id' => 'RJ000000002', 'progress' => 'Listening']);
        $product = Product::factory()->create(['id' => 'RJ000000001', 'progress' => 'Listening']);
        Product::factory()->create(['id' => 'RJ000000999', 'progress' => 'Completed']);

        $this->post("/destroy/{$product->id}", [
            'return_query' => [
                'progress' => 'Listening',
                'page' => '2',
            ],
        ])->assertRedirect('/?progress=Listening');
    }

    public function test_destroy_page_clamp_uses_hidden_description_search_override(): void
    {
        Option::setIndexPerPage(2);
        Option::setIndexFieldLayout([
            ['field' => ProductField::DescriptionJapanese->value, 'visible' => false],
            ['field' => ProductField::DescriptionLocalized->value, 'visible' => false],
        ]);
        Option::setIndexSearchHiddenDescriptionsEnabled(true);

        Product::factory()->create([
            'id' => 'RJ000000004',
            'description' => 'DESTROY_HIDDEN_DESCRIPTION_SEARCH_TOKEN',
        ]);
        Product::factory()->create([
            'id' => 'RJ000000003',
            'description' => 'DESTROY_HIDDEN_DESCRIPTION_SEARCH_TOKEN',
        ]);
        Product::factory()->create([
            'id' => 'RJ000000002',
            'description' => 'DESTROY_HIDDEN_DESCRIPTION_SEARCH_TOKEN',
        ]);
        $product = Product::factory()->create([
            'id' => 'RJ000000001',
            'description' => 'DESTROY_HIDDEN_DESCRIPTION_SEARCH_TOKEN',
        ]);

        $this->post("/destroy/{$product->id}", [
            'return_query' => [
                'search' => 'DESTROY_HIDDEN_DESCRIPTION_SEARCH_TOKEN',
                'page' => '2',
            ],
        ])->assertRedirect('/?search=DESTROY_HIDDEN_DESCRIPTION_SEARCH_TOKEN&page=2');
    }

    public function test_destroy_ignores_return_route_and_keeps_index_query(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'DESTROY_TAGS_TOKEN',
        ]);

        $this->post("/destroy/{$product->id}", [
            'return_route' => 'tags.index',
            'return_query' => [
                'search' => 'rain',
            ],
        ])->assertRedirect('/?search=rain');
    }

    public function test_destroy_logs_storage_cleanup_failure_and_deletes_product(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'DESTROY_STORAGE_FAILURE_TOKEN',
        ]);
        $localDisk = Mockery::mock(Filesystem::class);
        $publicDisk = Mockery::mock(Filesystem::class);

        $localDisk
            ->shouldReceive('files')
            ->once()
            ->with('Works')
            ->andReturn(["Works/{$product->id}.json"]);
        $localDisk
            ->shouldReceive('delete')
            ->once()
            ->with("Works/{$product->id}.json")
            ->andReturn(false);

        $publicDisk
            ->shouldReceive('deleteDirectory')
            ->once()
            ->with("Works/{$product->id}")
            ->andReturn(true);

        Storage::shouldReceive('disk')
            ->once()
            ->with('local')
            ->andReturn($localDisk);

        Storage::shouldReceive('disk')
            ->once()
            ->with('public')
            ->andReturn($publicDisk);

        Log::shouldReceive('warning')
            ->once()
            ->with('Unable to delete product JSON.', [
                'product_id' => $product->id,
                'path' => "Works/{$product->id}.json",
            ]);

        $this->post("/destroy/{$product->id}")
            ->assertRedirect('/');

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_destroy_continues_when_original_work_json_listing_fails(): void
    {
        $product = Product::factory()->create();
        $exception = UnableToListContents::atLocation('Works', false, new \RuntimeException('Permission denied.'));
        $localDisk = Mockery::mock(Filesystem::class);
        $publicDisk = Mockery::mock(Filesystem::class);

        $localDisk->shouldReceive('delete')->once()->ordered()
            ->with("Works/{$product->id}.json")->andReturnTrue();
        $localDisk->shouldReceive('files')->once()->ordered()
            ->with('Works')->andThrow($exception);
        $publicDisk->shouldReceive('deleteDirectory')->once()
            ->with("Works/{$product->id}")->andReturnTrue();
        Storage::shouldReceive('disk')->once()->with('local')->andReturn($localDisk);
        Storage::shouldReceive('disk')->once()->with('public')->andReturn($publicDisk);
        Log::shouldReceive('warning')->once()->with('Unable to list original-work JSON files for deletion.', [
            'product_id' => $product->id,
            'path' => 'Works',
            'reason' => $exception->getMessage(),
        ]);

        $this->post("/destroy/{$product->id}")->assertRedirect('/');
        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_destroy_logs_public_image_cleanup_failure_and_deletes_product(): void
    {
        $product = Product::factory()->create([
            'work_name' => 'DESTROY_IMAGE_FAILURE_TOKEN',
        ]);
        $localDisk = Mockery::mock(Filesystem::class);
        $publicDisk = Mockery::mock(Filesystem::class);

        $localDisk
            ->shouldReceive('files')
            ->once()
            ->with('Works')
            ->andReturn(["Works/{$product->id}.json"]);
        $localDisk
            ->shouldReceive('delete')
            ->once()
            ->with("Works/{$product->id}.json")
            ->andReturn(true);

        $publicDisk
            ->shouldReceive('deleteDirectory')
            ->once()
            ->with("Works/{$product->id}")
            ->andReturn(false);

        Storage::shouldReceive('disk')
            ->once()
            ->with('local')
            ->andReturn($localDisk);

        Storage::shouldReceive('disk')
            ->once()
            ->with('public')
            ->andReturn($publicDisk);

        Log::shouldReceive('warning')
            ->once()
            ->with('Unable to delete product image directory.', [
                'product_id' => $product->id,
                'path' => "Works/{$product->id}",
            ]);

        $this->post("/destroy/{$product->id}")
            ->assertRedirect('/');

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
    }

    public function test_edit_returns_404_for_missing_product(): void
    {
        $this->get('/edit/RJ999999999')->assertNotFound();
    }

    public function test_update_returns_404_for_missing_product(): void
    {
        $this->post('/update/RJ999999999', [
            'work_name' => 'Missing product',
        ])->assertNotFound();
    }

    private function uniqueToken(string $prefix): string
    {
        return $prefix . '_' . random_int(100000, 999999);
    }

    private function expectedPythonExecutable(): string
    {
        return base_path(
            PHP_OS_FAMILY === 'Windows'
                ? 'python/venv/Scripts/python.exe'
                : 'python/venv/bin/python'
        );
    }

    private function createGenre(string $title, string $type): Genre
    {
        $genre = Genre::query()->create([
            'title' => $title,
            'description' => null,
        ]);

        $genre->setAttribute('type', $type);

        return $genre;
    }

    public static function fetchedTagRenderingProvider(): iterable
    {
        foreach (DlsiteLanguage::cases() as $language) {
            yield "{$language->value} readonly" => [$language, false];
            yield "{$language->value} editable" => [$language, true];
        }
    }

    private function attachGenres(Product $product, array $genres): void
    {
        $fetchedByLanguage = [
            DlsiteLanguage::Japanese->value => [],
            DlsiteLanguage::English->value => [],
        ];
        $customGenreIds = [];

        foreach ($genres as $genre) {
            match ($genre->getAttribute('type')) {
                Genre::TYPE_AUTO_GENERATED_JAPANESE => $fetchedByLanguage[DlsiteLanguage::Japanese->value][] = $genre->getKey(),
                Genre::TYPE_AUTO_GENERATED_ENGLISH => $fetchedByLanguage[DlsiteLanguage::English->value][] = $genre->getKey(),
                default => $customGenreIds[] = $genre->getKey(),
            };
        }

        app(ProductGenreSync::class)->sync($product, $fetchedByLanguage, $customGenreIds);
    }

    private function setTagEditLayout(bool $visible, bool $customEditable, bool $fetchedEditable): void
    {
        $layout = Option::editFieldLayout();

        foreach ($layout as &$row) {
            if ($row['field'] === ProductField::Tags->value) {
                $row['visible'] = $visible;
                $row['editable'] = $customEditable;
            }

            if ($row['field'] === ProductField::FetchedTags->value) {
                $row['visible'] = $visible;
                $row['editable'] = $fetchedEditable;
            }
        }
        unset($row);

        Option::setEditFieldLayout($layout);
    }

    /**
     * @return array{Product, Genre, Genre}
     */
    private function createBilingualFetchedProduct(string $prefix): array
    {
        $product = Product::factory()->create([
            'work_name' => "{$prefix}_WORK",
        ]);
        $englishGenre = Genre::query()->create([
            'title' => "{$prefix}_OLD_EN",
        ]);
        $japaneseGenre = Genre::query()->create([
            'title' => "{$prefix}_OLD_JP",
        ]);

        app(ProductGenreSync::class)->sync($product, [
            DlsiteLanguage::English->value => [$englishGenre->getKey()],
            DlsiteLanguage::Japanese->value => [$japaneseGenre->getKey()],
        ], []);

        return [$product, $englishGenre, $japaneseGenre];
    }

    private function customStorePayload(string $workId, array $overrides = []): array
    {
        return array_replace_recursive([
            'metadata_language' => DlsiteLanguage::English->value,
            'id' => strtolower($workId),
            'work_name' => 'CUSTOM_RETURN_TARGET_TOKEN',
            'age_category' => 'ALL_AGES',
        ], $overrides);
    }

    private function scrapedWorkPayload(string $workId, array $japaneseOverrides = [], array $englishOverrides = []): array
    {
        return [
            'japanese' => array_replace([
                'product_id' => $workId,
                'maker_id' => 'RG12345',
                'work_name' => 'SCRAPED_JP_TITLE_TOKEN',
                'age_category' => ['_name_' => 'R18'],
                'circle' => 'SCRAPED_CIRCLE_TOKEN',
                'sample_images' => [],
                'genre' => [],
                'scenario' => [],
                'voice_actor' => [],
                'illustration' => [],
                'author' => [],
                'description' => 'SCRAPED_JP_DESCRIPTION_TOKEN',
            ], $japaneseOverrides),
            'english' => array_replace([
                'work_name' => 'SCRAPED_EN_TITLE_TOKEN',
                'genre' => [],
                'description' => 'SCRAPED_EN_DESCRIPTION_TOKEN',
            ], $englishOverrides),
        ];
    }
    private function responseXPath(TestResponse $response): DOMXPath
    {
        $response->assertOk();

        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());

        return new DOMXPath($document);
    }
}
