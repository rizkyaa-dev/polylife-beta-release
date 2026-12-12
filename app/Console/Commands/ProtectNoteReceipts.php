<?php

namespace App\Console\Commands;

use App\Models\SyncOperation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class ProtectNoteReceipts extends Command
{
    protected $signature = 'sync:protect-note-receipts';

    protected $description = 'Encrypt legacy note acknowledgements after all API instances support protected receipts';

    public function handle(): int
    {
        $legacy = SyncOperation::query()
            ->where('entity_type', 'catatan')
            ->whereNotNull('response_json->record');

        $count = 0;
        (clone $legacy)->select('id')->chunkById(100, function ($batch) use ($legacy, &$count): void {
            $count += DB::transaction(function () use ($legacy, $batch): int {
                // Recheck after locking. A permanent deletion may already have
                // removed the receipt body while this batch was waiting.
                $rows = (clone $legacy)->whereKey($batch->modelKeys())->lockForUpdate()->get();
                foreach ($rows as $row) {
                    $row->timestamps = false;
                    // Re-encode the original acknowledgement through the
                    // model's encrypted writer, never from the current note.
                    $row->updateOrFail(['response_json' => $row->response_json]);
                }

                return $rows->count();
            });
        });
        $this->info("Protected note receipts: {$count}");

        return self::SUCCESS;
    }
}
