<?php

namespace App\Services;

use App\Exceptions\PixverseException;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Runs a PixVerse CLI command line (`create image --model …`, `account info`, …) through PixverseApi instead of
 * the CLI program, and reports like a finished process: exit code, JSON output and error output. The site builds
 * its PixVerse requests as these argument lists, so nothing else had to change when the CLI was replaced.
 */
class PixverseCommand
{
    private ?int $exitCode = null;

    private string $output = '';

    private string $errorOutput = '';

    /**
     * @param  list<string>  $arguments
     */
    public function __construct(public readonly array $arguments, private ?string $token) {}

    /**
     * A finished command with the given result, for tests.
     */
    public static function finished(int $exitCode, string $output = '', string $errorOutput = ''): self
    {
        $command = new self([], null);
        [$command->exitCode, $command->output, $command->errorOutput] = [$exitCode, $output, $errorOutput];

        return $command;
    }

    public function setTimeout(?float $seconds): static
    {
        return $this;
    }

    public function run(): int
    {
        if ($this->exitCode !== null) {
            return $this->exitCode;
        }
        try {
            if (blank($this->token)) {
                throw new PixverseException('PixVerse аккаунты қосылмаған: ⚡ Аккаунттар бетінде токен қосыңыз.', 3);
            }
            $result = $this->execute(new PixverseApi((string) $this->token));
            $this->output = json_encode($result, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $this->exitCode = 0;
        } catch (PixverseException $error) {
            $this->fail($error->getMessage(), $error->exitCode);
        } catch (Throwable $error) {
            $this->fail($error->getMessage(), 1);
        }

        return $this->exitCode;
    }

    public function mustRun(): static
    {
        if ($this->run() !== 0) {
            throw new RuntimeException('PixVerse қатесі: '.$this->message());
        }

        return $this;
    }

    public function isSuccessful(): bool
    {
        return $this->exitCode === 0;
    }

    public function getExitCode(): ?int
    {
        return $this->exitCode;
    }

    public function getOutput(): string
    {
        return $this->output;
    }

    public function getErrorOutput(): string
    {
        return $this->errorOutput;
    }

    /**
     * The failure in plain words.
     */
    public function message(): string
    {
        return json_decode($this->errorOutput, true)['error'] ?? trim($this->errorOutput) ?: 'белгісіз қате';
    }

    private function fail(string $message, int $code): void
    {
        $this->exitCode = $code;
        $this->errorOutput = json_encode(['error' => $message], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @return array<string, mixed>
     */
    private function execute(PixverseApi $api): array
    {
        $words = array_values(array_filter($this->arguments, fn ($word) => ! str_starts_with($word, '--')));
        $command = implode(' ', array_slice($words, 0, 2));

        return match ($command) {
            'account info' => $api->accountInfo(),
            'account slots' => $api->slots(),
            'account usage' => $api->usage(max(1, (int) $this->option('--page', '1')), max(1, (int) $this->option('--limit', '20'))),
            'template info' => $api->template($words[2] ?? throw new PixverseException('template id жоқ', 6)),
            'asset upload' => $this->upload($api, $words[2] ?? ''),
            'asset info' => ['id' => (int) ($words[2] ?? 0)] + $api->detail($this->option('--type', 'video'), $words[2] ?? '0'),
            'create image' => $api->createImage($this->values('--image'), $this->option('--prompt', ''), $this->option('--model', (string) config('studio.image_model')),
                $this->option('--aspect-ratio'), $this->option('--quality'), $this->flag('--relax-mode')),
            'create template' => $this->template($api),
            'create video' => $api->createVideo($this->values('--image')[0] ?? throw new PixverseException('Сурет берілмеді', 6), $this->option('--prompt', ''),
                $this->option('--model', (string) config('studio.video_model')), $this->option('--quality'), (int) $this->option('--duration', '5'), $this->flag('--relax-mode')),
            default => throw new PixverseException('PixVerse командасы қолдау таппайды: '.$command, 6),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(PixverseApi $api, string $file): array
    {
        if (! is_file($file)) {
            throw new PixverseException('Файл табылмады: '.basename($file), 6);
        }
        $result = $api->upload($file);
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));

        return $result + ['type' => match (true) {
            in_array($extension, ['mp4', 'mov'], true) => 'video', in_array($extension, ['mp3', 'm4a', 'wav'], true) => 'audio', default => 'image'
        }, 'size' => File::size($file)];
    }

    /**
     * @return array<string, mixed>
     */
    private function template(PixverseApi $api): array
    {
        return $api->createTemplate($this->option('--template-id', ''), $this->values('--image'), $this->option('--quality'));
    }

    private function option(string $name, ?string $default = null): ?string
    {
        $index = array_search($name, $this->arguments, true);

        return $index === false ? $default : ($this->arguments[$index + 1] ?? $default);
    }

    /**
     * Every value after an option, up to the next option (`--image a.jpg b.jpg`).
     *
     * @return list<string>
     */
    private function values(string $name): array
    {
        $index = array_search($name, $this->arguments, true);
        if ($index === false) {
            return [];
        }
        $values = [];
        foreach (array_slice($this->arguments, $index + 1) as $word) {
            if (str_starts_with($word, '--')) {
                break;
            }
            $values[] = $word;
        }

        return $values;
    }

    private function flag(string $name): bool
    {
        return in_array($name, $this->arguments, true);
    }
}
