<?php

namespace App\Console\Commands;

use App\Exceptions\PosException;
use App\Services\DemoBrand;
use Illuminate\Console\Command;

class ResetDemo extends Command
{
    protected $signature = 'usfms:demo {--force : Do not ask first}';

    protected $description = 'Set up the demo brand, or put it back to how it started. Real brands are not touched';

    public function handle(DemoBrand $demo): int
    {
        if ($demo->exists() && ! $this->option('force') && ! $this->components->confirm('Everything visitors changed in the demo brand is lost. Continue?')) {
            return self::SUCCESS;
        }
        try {
            $demo->reset();
        } catch (PosException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }
        $this->components->info('The demo is ready at '.url('/'));

        return self::SUCCESS;
    }
}
