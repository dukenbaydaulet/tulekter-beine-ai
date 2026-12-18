<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Per-project PixVerse choices for photo restoration and video, layered over the defaults.
 */
class GenerationSettings
{
    /**
     * @return array{photo: array{account: string, model: string, quality: string, aspect_ratio: string, relax_mode: bool, prompt: string}, video: array{account: string, model: string, quality: string, aspect_ratio: string, duration: int, relax_mode: bool, prompt: string, template_quality: string}, film: array{title: string, years: string, number: string, outro: string}}
     */
    public static function defaults(): array
    {
        return [
            'photo' => [
                'account' => app(PixverseAccounts::class)->photoId() ?? PixverseAccounts::PHOTO,
                'model' => (string) config('studio.image_model'),
                'quality' => (string) config('studio.image_quality'),
                'aspect_ratio' => 'auto',
                'relax_mode' => (bool) config('studio.relax_mode'),
                'prompt' => '',
            ],
            'video' => [
                'account' => app(PixverseAccounts::class)->videoId() ?? PixverseAccounts::PHOTO,
                'model' => (string) config('studio.video_model'),
                'quality' => (string) config('studio.quality'),
                'aspect_ratio' => 'auto',
                'duration' => (int) config('studio.seconds'),
                'relax_mode' => (bool) config('studio.relax_mode'),
                'prompt' => '',
                'template_quality' => (string) config('studio.quality'),
            ],
            'film' => FilmTemplate::defaults(),
        ];
    }

    /**
     * @return array{photo: array<string, mixed>, video: array<string, mixed>}
     */
    public static function forProject(int $projectId): array
    {
        $stored = json_decode((string) DB::table('projects')->where('id', $projectId)->value('generation_settings'), true) ?: [];
        $defaults = self::defaults();
        $settings = array_replace_recursive($defaults, array_intersect_key($stored, $defaults));
        $ids = app(PixverseAccounts::class)->ids();
        foreach (['photo', 'video'] as $section) {
            // An account removed from the list (or the old ".env" alias) falls back to the current default.
            if (! in_array($settings[$section]['account'], $ids, true)) {
                $settings[$section]['account'] = $defaults[$section]['account'];
            }
        }

        return $settings;
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'photo.account' => 'required|string|max:20',
            'photo.model' => 'required|string|max:80',
            'photo.quality' => 'required|string|max:20',
            'photo.aspect_ratio' => 'required|string|max:10',
            'photo.relax_mode' => 'required|boolean',
            'photo.prompt' => 'nullable|string|max:4000',
            'video.account' => 'required|string|max:20',
            'video.model' => 'required|string|max:80',
            'video.quality' => 'required|string|max:20',
            'video.aspect_ratio' => 'required|string|max:10',
            'video.duration' => 'required|integer|min:1|max:60',
            'video.relax_mode' => 'required|boolean',
            'video.prompt' => 'nullable|string|max:4000',
            'video.template_quality' => 'required|string|max:20',
            'film.title' => 'nullable|string|max:300',
            'film.years' => 'nullable|string|max:40',
            'film.number' => 'nullable|string|max:10',
            'film.outro' => 'nullable|string|max:200',
        ];
    }

    /**
     * Reject a model or option the installed CLI does not offer. Skipped when the catalog could not be read.
     *
     * @param  array{photo: array<string, mixed>, video: array<string, mixed>}  $settings
     * @param  array{image: list<array<string, mixed>>, video: list<array<string, mixed>>, template_qualities: list<string>}  $catalog
     */
    public static function ensureSupported(array $settings, array $catalog, array $accountIds = []): void
    {
        $errors = [];
        foreach (['photo', 'video'] as $section) {
            if ($accountIds && ! in_array($settings[$section]['account'], $accountIds, true)) {
                $errors["$section.account"] = 'Бұл аккаунт тізімде жоқ.';
            }
        }
        foreach (['photo' => 'image', 'video' => 'video'] as $section => $mode) {
            if (! $catalog[$mode]) {
                continue;
            }
            $model = collect($catalog[$mode])->firstWhere('id', $settings[$section]['model']);
            if (! $model) {
                $errors["$section.model"] = 'Бұл модель PixVerse-те қолжетімсіз.';

                continue;
            }
            if ($model['qualities'] && ! in_array($settings[$section]['quality'], $model['qualities'], true)) {
                $errors["$section.quality"] = 'Бұл сапаны '.$model['name'].' қолдамайды.';
            }
            if ($settings[$section]['aspect_ratio'] !== 'auto' && ! in_array($settings[$section]['aspect_ratio'], $model['ratios'], true)) {
                $errors["$section.aspect_ratio"] = 'Бұл арақатынасты '.$model['name'].' қолдамайды.';
            }
            if ($mode === 'video' && $model['durations'] && ! in_array((int) $settings['video']['duration'], $model['durations'], true)) {
                $errors['video.duration'] = 'Бұл ұзақтықты '.$model['name'].' қолдамайды.';
            }
        }
        if ($catalog['template_qualities'] && ! in_array($settings['video']['template_quality'], $catalog['template_qualities'], true)) {
            $errors['video.template_quality'] = '«Вырасти» шаблоны бұл сапаны қолдамайды.';
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }
}
