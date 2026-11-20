<?php

namespace App\Jobs;

use App\Mail\ConversationArchiveReady;
use App\Models\ConversationArchive;
use App\Models\User;
use App\Services\ConversationArchiveService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

class BuildConversationArchive implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    public bool $failOnTimeout = true;

    public function __construct(public readonly string $archiveId)
    {
        $this->onConnection('archives');
        $this->onQueue('archives');
    }

    public function handle(ConversationArchiveService $service): void
    {
        $claimed = ConversationArchive::whereKey($this->archiveId)->where('status', 'pending')
            ->update(['status' => 'processing', 'updated_at' => now()]);
        if (! $claimed) {
            return;
        }
        $archive = ConversationArchive::findOrFail($this->archiveId);

        try {
            $authorized = User::whereKey($archive->user_id)->where('role', 'spv')->where('is_active', true)->exists();
            if (! $authorized) {
                throw new RuntimeException('Pemohon tidak lagi memiliki akses SPV.');
            }
            $count = $service->build($archive);
            $archive->update([
                'status' => 'ready', 'message_count' => $count,
                'size_bytes' => Storage::disk($archive->disk)->size($archive->zipPath()),
                'completed_at' => now(), 'expires_at' => now()->addDays(7),
            ]);
        } catch (Throwable $exception) {
            $this->failed($exception);
            throw $exception;
        }

        try {
            if (in_array(config('mail.default'), ['log', 'array'], true)) {
                throw new RuntimeException('Email arsip memerlukan mailer pengiriman yang aktif.');
            }
            Mail::to($archive->email)->send(new ConversationArchiveReady($archive));
            $archive->update(['email_status' => 'sent']);
        } catch (Throwable $exception) {
            $archive->update(['email_status' => 'failed']);
            report($exception);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $archive = ConversationArchive::find($this->archiveId);
        if (! $archive) {
            return;
        }
        if ($archive->status !== 'ready') {
            $archive->update(['status' => 'failed', 'email_status' => 'failed']);
            if ($archive->disk === 'r2') {
                try {
                    if (! Storage::disk('r2')->delete($archive->zipPath())) {
                        report(new RuntimeException('Tidak dapat membersihkan ZIP R2 '.$archive->id));
                    }
                } catch (Throwable $cleanupException) {
                    report($cleanupException);
                }
            }
            try {
                if (! Storage::disk('local')->deleteDirectory($archive->directory())) {
                    report(new RuntimeException('Tidak dapat membersihkan arsip '.$archive->id));
                }
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            }
        } elseif ($archive->email_status === 'pending') {
            $archive->update(['email_status' => 'failed']);
        }
    }
}
