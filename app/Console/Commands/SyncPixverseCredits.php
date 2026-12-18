<?php

namespace App\Console\Commands;

use App\Services\PixverseCredits;
use Illuminate\Console\Command;

class SyncPixverseCredits extends Command
{
    protected $signature = 'studio:credits {--scan : Also log generations from receipts already on disk}';

    protected $description = 'Fill in how many PixVerse credits each generation used';

    public function handle(PixverseCredits $credits): int
    {
        if ($this->option('scan')) {
            $this->info('Logged from receipts: '.$credits->scan());
        }
        $this->info('Credits filled in: '.$credits->sync());

        return self::SUCCESS;
    }
}
