<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FilmTemplate;
use App\Services\PixverseCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class FilmTemplateTest extends TestCase
{
    use RefreshDatabase;

    public function test_blank_texts_come_from_the_project_name(): void
    {
        $film = FilmTemplate::resolve('Ақөзен мектебі · 20 жылдық', [], 2025);

        $this->assertSame("Ақөзен мектебінің\n2005 жылы бітірген\nтүлектері", $film['title']);
        $this->assertSame('2005 - 2025', $film['years']);
        $this->assertSame('20', $film['number']);
        $this->assertSame("Назарларыңызға\nрахмет!", $film['outro']);
        $this->assertSame("21 орта мектептің\n2006 жылы бітірген\nтүлектері", FilmTemplate::resolve('21 орта мектеп 20 жылдық', [], 2026)['title']);
    }

    public function test_typed_texts_win_and_a_name_without_years_has_no_header(): void
    {
        $film = FilmTemplate::resolve('11 А сынып', ['title' => "Біздің\nсынып", 'years' => '', 'number' => ' ', 'outro' => 'Сау болыңыз!']);

        $this->assertSame("Біздің\nсынып", $film['title']);
        $this->assertSame('', $film['years']);
        $this->assertSame('', $film['number']);
        $this->assertSame('Сау болыңыз!', $film['outro']);
        $this->assertSame(['Серікбек', 'Татан'], FilmTemplate::nameLines(' Серікбек  Татан '));
        $this->assertSame(['Абзалбек', 'Жанат Ұлы'], FilmTemplate::nameLines('Абзалбек Жанат Ұлы'));
    }

    public function test_admin_saves_film_texts_with_the_project_settings(): void
    {
        $this->app->instance(PixverseCatalog::class, new class extends PixverseCatalog
        {
            public function all(): array
            {
                return ['image' => [], 'video' => [], 'template_qualities' => []];
            }
        });
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->post('/projects', ['name' => 'Ақөзен мектебі 20 жылдық'])->assertRedirect();
        $this->get('/projects/1')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('filmDefaults.number', '20')
            ->where('settings.film.title', ''));

        $settings = $this->get('/projects/1')->viewData('page')['props']['settings'];
        $settings['film'] = ['title' => "Ақөзеннің\nтүлектері", 'years' => '2005 - 2025', 'number' => '20', 'outro' => null];
        $this->post('/projects/1/settings', $settings)->assertSessionHasNoErrors();

        $stored = json_decode(DB::table('projects')->value('generation_settings'), true);
        $this->assertSame(['title' => "Ақөзеннің\nтүлектері", 'years' => '2005 - 2025', 'number' => '20', 'outro' => ''], $stored['film']);
        $this->post('/projects/1/settings', [...$settings, 'film' => ['years' => str_repeat('9', 41)]])->assertSessionHasErrors('film.years');
    }
}
