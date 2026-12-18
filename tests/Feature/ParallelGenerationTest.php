<?php

namespace Tests\Feature;

use App\Services\QueueAutostart;
use App\Services\StudioPhoto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Exception\ProcessFailedException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ParallelGenerationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A StudioPhoto whose CLI calls exit with the given codes in turn.
     *
     * @param  list<int>  $exitCodes
     */
    private function studio(array $exitCodes): StudioPhoto
    {
        return new class($exitCodes) extends StudioPhoto
        {
            public int $waits = 0;

            public function __construct(public array $exitCodes) {}

            protected function runCli(array $arguments, ?string $token): Process
            {
                $code = array_shift($this->exitCodes);
                $process = new Process([PHP_BINARY, '-r', $code === 0 ? 'echo json_encode(["image_id" => 77, "image_url" => "https://media.pixverse.ai/77.png"]);' : "exit($code);"]);
                $process->run();

                return $process;
            }

            protected function waitForSlot(): void
            {
                $this->waits++;
            }
        };
    }

    public function test_a_generation_waits_for_a_free_slot_and_tries_again(): void
    {
        $directory = sys_get_temp_dir().'/studio-slots-'.uniqid();
        $studio = $this->studio([StudioPhoto::CONCURRENCY_LIMIT, StudioPhoto::CONCURRENCY_LIMIT, 0]);

        $this->assertSame('https://media.pixverse.ai/77.png', $studio->asset(['create', 'image'], $directory, 'image'));
        $this->assertSame(2, $studio->waits);
        File::deleteDirectory($directory);
    }

    public function test_other_cli_failures_are_not_retried(): void
    {
        $studio = $this->studio([1, 0]);

        $this->expectException(ProcessFailedException::class);
        try {
            $studio->asset(['create', 'image'], sys_get_temp_dir().'/studio-slots-'.uniqid(), 'image');
        } finally {
            $this->assertSame(0, $studio->waits);
        }
    }

    public function test_enough_workers_start_to_fill_the_free_slots(): void
    {
        config(['queue.default' => 'database', 'queue.autostart_workers' => 8]);
        $job = fn (?int $reservedAt = null) => ['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'reserved_at' => $reservedAt, 'available_at' => now()->subSecond()->getTimestamp(), 'created_at' => now()->getTimestamp()];

        $this->assertSame(0, QueueAutostart::workersToStart());

        DB::table('jobs')->insert(array_fill(0, 12, $job()));
        $this->assertSame(8, QueueAutostart::workersToStart());

        DB::table('jobs')->insert(array_fill(0, 5, $job(now()->getTimestamp())));
        $this->assertSame(3, QueueAutostart::workersToStart(), 'Five busy workers leave room for three more.');

        DB::table('jobs')->insert(array_fill(0, 4, $job(now()->getTimestamp())));
        $this->assertSame(0, QueueAutostart::workersToStart());
    }
}
