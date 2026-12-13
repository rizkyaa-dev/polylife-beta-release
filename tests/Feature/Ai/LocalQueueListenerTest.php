<?php

use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Listener;
use Illuminate\Queue\ListenerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

test('a timed out local worker is reported and listening resumes without changing job attempts', function () {
    $listener = new class extends Command
    {
        protected $signature = 'queue:listen {connection?} {--queue=} {--tries=} {--timeout=} {--sleep=}';

        public array $calls = [];

        public function handle(): int
        {
            $this->calls[] = [$this->argument('connection'), $this->options()];
            if (count($this->calls) === 1) {
                // Use the actual child command and timeout, without starting a process or a queue.
                $worker = (new Listener(base_path()))->makeProcess(
                    $this->argument('connection'),
                    $this->option('queue'),
                    new ListenerOptions(timeout: (int) $this->option('timeout'))
                );

                throw new ProcessTimedOutException($worker, ProcessTimedOutException::TYPE_GENERAL);
            }

            // An unrelated listener exit must still reach the supervisor.
            return self::FAILURE;
        }
    };
    $this->app->make(Kernel::class)->registerCommand($listener);
    config(['services.ai_queue_connection' => 'database']);
    Log::spy();
    $original = app()->environment();
    try {
        app()->detectEnvironment(fn () => 'local');
        $exit = Artisan::call('ai:work', ['--ai-only' => true, '--queue' => 'ai-heavy']);
        expect($exit)->toBe(Command::FAILURE)
            ->and($listener->calls)->toHaveCount(2)
            ->and($listener->calls[1])->toBe($listener->calls[0])
            ->and($listener->calls[1][1]['queue'])->toBe('ai-heavy')
            ->and((int) $listener->calls[1][1]['tries'])->toBe(1)
            ->and((int) $listener->calls[1][1]['timeout'])->toBe(990)
            ->and(Artisan::output())->toContain('990');
        Log::shouldHaveReceived('error')->with('ai.local_worker.timed_out', ['timeout_seconds' => 990])->once();
    } finally {
        app()->detectEnvironment(fn () => $original);
    }
});

test('local listener does not treat other process timeouts as a stopped queue worker', function () {
    $listener = new class extends Command
    {
        protected $signature = 'queue:listen {connection?} {--queue=} {--tries=} {--timeout=} {--sleep=}';

        private bool $attempted = false;

        public function handle(): int
        {
            if ($this->attempted) {
                return self::FAILURE;
            }
            $this->attempted = true;
            $other = new Process(['unrelated'], timeout: (float) $this->option('timeout'));

            throw new ProcessTimedOutException($other, ProcessTimedOutException::TYPE_GENERAL);
        }
    };
    $this->app->make(Kernel::class)->registerCommand($listener);
    config(['services.ai_queue_connection' => 'database']);
    $original = app()->environment();
    try {
        app()->detectEnvironment(fn () => 'local');
        expect(fn () => Artisan::call('ai:work'))->toThrow(ProcessTimedOutException::class, 'unrelated');
    } finally {
        app()->detectEnvironment(fn () => $original);
    }
});
