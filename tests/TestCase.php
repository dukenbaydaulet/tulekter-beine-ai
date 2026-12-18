<?php

namespace Tests;

use App\Services\StudioMedia;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Uploads made during tests, as [path, extension] pairs.
     *
     * @var list<array{0: string, 1: ?string}>
     */
    protected array $pixverseUploads = [];

    protected function setUp(): void
    {
        parent::setUp();
        $uploads = &$this->pixverseUploads;
        $this->app->instance(StudioMedia::class, new class($uploads) extends StudioMedia
        {
            public function __construct(private array &$uploads) {}

            public function upload(string $path, ?string $extension = null, ?string $token = null): array
            {
                $this->uploads[] = [$path, $extension, $token];
                $id = (string) count($this->uploads);

                return ['id' => $id, 'url' => "https://media.pixverse.ai/upload%2Ftest-$id.$extension"];
            }
        });
    }
}
