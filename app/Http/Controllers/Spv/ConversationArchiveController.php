<?php

namespace App\Http\Controllers\Spv;

use App\Http\Controllers\Controller;
use App\Jobs\BuildConversationArchive;
use App\Models\ConversationArchive;
use App\Models\MessageAttachment;
use App\Models\User;
use App\Services\MediaService;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class ConversationArchiveController extends Controller
{
    public function index(Request $request)
    {
        $this->authorizeSpv($request);
        $page = ConversationArchive::where('user_id', $request->user()->id)
            ->latest()->latest('id')->paginate(10);

        return response()->json([
            'data' => $page->getCollection()->map(fn ($archive) => $this->format($archive)),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage()],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function store(Request $request)
    {
        $this->authorizeSpv($request);
        $data = $request->validate([
            'period' => ['required', Rule::in(['month', 'year'])],
            'email' => ['required', 'email:rfc', 'max:254'],
        ]);
        $until = CarbonImmutable::now('Asia/Jakarta');
        $archive = DB::transaction(function () use ($request, $data, $until) {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_if(ConversationArchive::where('user_id', $request->user()->id)
                ->whereIn('status', ['pending', 'processing'])->exists(), 409,
                'Masih ada arsip yang sedang diproses. Tunggu hingga selesai.');
            $archive = ConversationArchive::create([
                'user_id' => $request->user()->id, 'email' => trim($data['email']),
                'period' => $data['period'], 'disk' => 'r2',
                'start_at' => ($data['period'] === 'year' ? $until->startOfYear() : $until->startOfMonth())->utc(),
                'until_at' => $until->utc(), 'status' => 'pending', 'email_status' => 'pending',
            ]);
            AuditLogger::log('conversation_archive.requested', $archive, ['period' => $data['period']], $request->user());

            return $archive;
        });

        try {
            BuildConversationArchive::dispatch($archive->id);
        } catch (\Throwable $exception) {
            $archive->update(['status' => 'failed', 'email_status' => 'failed']);
            report($exception);
            abort(503, 'Arsip belum dapat diproses. Silakan coba lagi.');
        }

        return response()->json(['data' => $this->format($archive->fresh())], 202);
    }

    public function download(Request $request, string $id)
    {
        $this->authorizeSpv($request);
        $archive = ConversationArchive::where('user_id', $request->user()->id)->findOrFail($id);
        abort_if($archive->status === 'expired' || $archive->expires_at?->isPast(), 410, 'Arsip sudah kedaluwarsa. Buat arsip baru.');
        abort_unless($archive->status === 'ready', 409, 'Arsip belum tersedia.');
        abort_unless(Storage::disk($archive->disk)->exists($archive->zipPath()), 410, 'Berkas arsip tidak tersedia. Buat arsip baru.');
        AuditLogger::log('conversation_archive.downloaded', $archive, [], $request->user());

        if ($archive->disk === 'r2') {
            return response()->json(['url' => Storage::disk('r2')->temporaryUrl(
                $archive->zipPath(), now()->addMinutes(5)->min($archive->expires_at), [
                    'ResponseContentType' => 'application/zip',
                    'ResponseContentDisposition' => 'attachment; filename="'.$archive->downloadName().'"',
                    'ResponseCacheControl' => 'no-store, private',
                ],
            )])->header('Cache-Control', 'no-store, private');
        }

        return response()->download(Storage::disk('local')->path($archive->zipPath()), $archive->downloadName(), [
            'Content-Type' => 'application/zip', 'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ])->setPrivate();
    }

    public function attachment(Request $request, string $id, MediaService $media)
    {
        $this->authorizeSpv($request);
        $attachment = MessageAttachment::whereHas('message')->findOrFail($id);

        return response()->json([
            'url' => $media->getPublicUrl($attachment->r2_key), 'file_name' => $attachment->file_name,
        ])->header('Cache-Control', 'no-store, private');
    }

    private function authorizeSpv(Request $request): void
    {
        abort_unless($request->user()?->role === 'spv' && $request->user()->is_active, 403);
    }

    private function format(ConversationArchive $archive): array
    {
        return [
            'id' => $archive->id, 'period' => $archive->period, 'email' => $archive->email,
            'status' => $archive->expires_at?->isPast() ? 'expired' : $archive->status,
            'email_status' => $archive->email_status, 'message_count' => $archive->message_count,
            'size_bytes' => $archive->size_bytes,
            'start_at' => $archive->start_at->toIso8601String(), 'until_at' => $archive->until_at->toIso8601String(),
            'created_at' => $archive->created_at->toIso8601String(),
            'expires_at' => $archive->expires_at?->toIso8601String(),
            'filename' => $archive->downloadName(),
        ];
    }
}
