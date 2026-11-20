<?php

namespace App\Console\Commands;

use App\Models\ConversationArchive;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class PruneConversationArchives extends Command
{
    protected $signature = 'archives:prune';

    protected $description = 'Hapus berkas arsip kedaluwarsa tanpa menghapus percakapan asli';

    public function handle(): int
    {
        $disk = Storage::disk('local');
        ConversationArchive::where('expires_at', '<=', now())->where('status', '!=', 'expired')
            ->lazyById(100)->each(function ($archive) use ($disk): void {
                if ($archive->disk === 'r2' && ! Storage::disk('r2')->delete($archive->zipPath())) {
                    throw new \RuntimeException('Tidak dapat menghapus ZIP R2 '.$archive->id);
                }
                if (! $disk->deleteDirectory($archive->directory())) {
                    throw new \RuntimeException('Tidak dapat menghapus arsip '.$archive->id);
                }
                $archive->update(['status' => 'expired']);
            });

        ConversationArchive::whereIn('status', ['pending', 'processing', 'failed'])
            ->where('updated_at', '<=', now()->subHours(2))->lazyById(100)
            ->each(function ($archive) use ($disk): void {
                if ($archive->disk === 'r2' && ! Storage::disk('r2')->delete($archive->zipPath())) {
                    throw new \RuntimeException('Tidak dapat menghapus ZIP R2 '.$archive->id);
                }
                if (! $disk->deleteDirectory($archive->directory())) {
                    throw new \RuntimeException('Tidak dapat membersihkan arsip '.$archive->id);
                }
                if ($archive->status !== 'failed') {
                    $archive->update(['status' => 'failed', 'email_status' => 'failed']);
                }
            });

        $this->info('Pembersihan arsip selesai.');

        return self::SUCCESS;
    }
}
