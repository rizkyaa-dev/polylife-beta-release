<?php

namespace App\Console\Commands;

use App\Services\Ai\AiRunDispatcher;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

final class WorkAiQueue extends Command
{
    protected $signature = 'ai:work
        {--once : Process at most one job}
        {--ai-only : Consume only AI queues without the default queue}
        {--queue= : Comma-separated queues to consume}
        {--sleep=1 : Number of seconds to sleep when no job is available}
        {--max-time=0 : The maximum number of seconds the worker should run}';

    protected $description = 'Run the worker on the same connection and queues used by AI dispatch';

    public function handle(AiRunDispatcher $dispatcher): int
    {
        try {
            $connection = $dispatcher->connection();
            if (! array_key_exists($connection, (array) config('queue.connections'))) {
                throw new InvalidArgumentException('Koneksi queue AI tidak valid.');
            }
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }
        // CLI execution has its own timeout, independent of the HTTP PHP limit.
        $customQueues = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('queue')))));
        $queues = $customQueues !== []
            ? $customQueues
            : [
                (string) config('services.ai_fast_queue', 'ai-fast'),
                (string) config('services.ai_compute_queue', 'ai-compute'),
                (string) config('services.ai_heavy_queue', 'ai-heavy'),
            ];

        if (! $this->option('ai-only')) {
            $queues[] = 'default';
        }

        $queues = array_unique($queues);
        $sleep = max(0, (int) $this->option('sleep'));
        $maxTime = max(0, (int) $this->option('max-time'));

        $options = [
            'connection' => $connection,
            '--queue' => implode(',', $queues),
            '--tries' => 1,
            '--timeout' => 990,
            '--sleep' => $sleep,
        ];

        if ($this->option('once')) {
            $options['--once'] = true;

            return $this->call('queue:work', $options);
        }

        if (app()->environment('local')) {
            return $this->listenLocally($options);
        }

        if ($maxTime > 0) {
            $options['--max-time'] = $maxTime;
        }

        return $this->call('queue:work', $options);
    }

    private function listenLocally(array $options): int
    {
        // The listener supervises one fresh queue:work --once process per job.
        // Symfony stops a timed-out child before throwing. Resume the listener
        // without replaying the job or interfering with its reservation and lease.
        while (true) {
            try {
                return $this->call('queue:listen', $options);
            } catch (ProcessTimedOutException $error) {
                if (! $error->isGeneralTimeout()
                    || $error->getExceededTimeout() !== (float) $options['--timeout']
                    || ! str_contains($error->getProcess()->getCommandLine(), 'queue:work')) {
                    throw $error;
                }

                Log::error('ai.local_worker.timed_out', ['timeout_seconds' => $options['--timeout']]);
                $this->error(sprintf(
                    'Worker lokal dihentikan setelah %d detik. Listener kembali menunggu pekerjaan berikutnya.',
                    $options['--timeout']
                ));
            }
        }
    }
}
