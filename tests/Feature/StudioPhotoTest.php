<?php

namespace Tests\Feature;

use App\Services\StudioPhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class StudioPhotoTest extends TestCase
{
    public function test_prompt_is_reviewed_with_the_image_and_required_framing(): void
    {
        config(['studio.openai_key' => 'testing']);
        Http::preventStrayRequests();
        $sequence = Http::fakeSequence('api.openai.com/*');
        foreach (['people' => '3:4', 'school' => '9:16', 'gallery' => '4:3'] as $category => $ratio) {
            $sequence
                ->push(['choices' => [['message' => ['content' => 'First draft']]]])
                ->push(['choices' => [['message' => ['content' => 'Reviewed prompt']]]]);
            $photo = UploadedFile::fake()->image('input.jpg', 200, 180);
            $this->assertSame([$ratio, 'Reviewed prompt'], app(StudioPhoto::class)->prompt($photo->getPathname(), $category));
            Http::assertSent(fn ($req) => count($req['messages']) === 4 &&
                str_contains($req['messages'][3]['content'], $ratio) &&
                str_starts_with($req['messages'][1]['content'][1]['image_url']['url'], 'data:image/jpeg;base64,'));
        }
    }

    public function test_motion_uses_both_portraits_and_the_configured_quality(): void
    {
        config(['studio.quality' => '1080p', 'studio.growup' => '123']);
        $args = app(StudioPhoto::class)->motion('people', ['past.jpg', 'present.jpg']);
        $this->assertSame(['create', 'template', '--template-id', '123', '--image', 'past.jpg', 'present.jpg', '--quality', '1080p'], $args);
        $args = app(StudioPhoto::class)->motion('gallery', ['class.jpg']);
        $this->assertStringContainsString('wave', implode(' ', $args));
    }

    public function test_aspect_ratio_is_measured_instead_of_guessed(): void
    {
        $this->assertTrue(StudioPhoto::matchesRatio(768, 1024, '3:4'));
        $this->assertTrue(StudioPhoto::matchesRatio(1080, 1920, '9:16'));
        $this->assertFalse(StudioPhoto::matchesRatio(1024, 768, '3:4'));
        $this->assertFalse(StudioPhoto::matchesRatio(0, 0, '3:4'));
    }

    public function test_finished_generation_is_kept_on_pixverse_by_url(): void
    {
        $directory = sys_get_temp_dir().'/studio-asset-'.uniqid();
        mkdir($directory);
        file_put_contents($directory.'/receipt.json', json_encode(['image_id' => 77, 'image_url' => 'https://media.pixverse.ai/pixverse%2Fi2i%2Fresult.png']));

        $url = app(StudioPhoto::class)->asset(['create', 'image'], $directory, 'image');

        $this->assertSame('https://media.pixverse.ai/pixverse%2Fi2i%2Fresult.png', $url);
        $this->assertDirectoryDoesNotExist($directory.'/downloads');
        $this->assertSame($url, json_decode(file_get_contents($directory.'/asset.json'), true)['url']);
        array_map('unlink', glob($directory.'/*'));
        rmdir($directory);
    }
}
