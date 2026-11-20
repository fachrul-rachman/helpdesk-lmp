<?php

use App\Jobs\BuildConversationArchive;
use App\Mail\ConversationArchiveReady;
use App\Models\ConversationArchive;
use App\Models\Customer;
use App\Models\Division;
use App\Models\Message;
use App\Models\MessageAttachment;
use App\Models\Ticket;
use App\Models\User;
use App\Services\ConversationArchiveService;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tymon\JWTAuth\Facades\JWTAuth;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->travelTo(now()->setDate(2026, 11, 19)->setTime(3, 0));
    Storage::fake('local');
    Storage::fake('r2');
    Mail::fake();
    config(['mail.default' => 'smtp', 'app.url' => 'https://helpdesk.example.test']);
});

function caHeaders(User $user): array
{
    return ['Authorization' => 'Bearer '.JWTAuth::fromUser($user)];
}

function caArchive(User $user, array $attributes = []): ConversationArchive
{
    return ConversationArchive::create(array_merge([
        'user_id' => $user->id, 'email' => 'spv@example.test', 'period' => 'month',
        'start_at' => now()->startOfMonth(), 'until_at' => now(),
        'status' => 'pending', 'email_status' => 'pending',
    ], $attributes));
}

test('only active SPV can request list download or open archive attachments', function () {
    $owner = User::factory()->create(['role' => 'spv']);
    $archive = caArchive($owner);
    $urls = ['/api/spv/conversation-archives', '/api/spv/conversation-archives/'.$archive->id.'/download', '/api/spv/conversation-archives/attachments/missing'];
    foreach ($urls as $url) {
        $this->getJson($url)->assertUnauthorized();
        foreach (['admin', 'pic'] as $role) {
            $this->getJson($url, caHeaders(User::factory()->create(['role' => $role])))->assertForbidden();
        }
        $this->getJson($url, caHeaders(User::factory()->create(['role' => 'spv', 'is_active' => false])))->assertForbidden();
    }
    $this->postJson('/api/spv/conversation-archives', ['period' => 'month', 'email' => 'test@example.test'], caHeaders(User::factory()->create(['role' => 'pic'])))->assertForbidden();
});

test('request freezes WIB period queues work and prevents duplicate active requests', function () {
    Queue::fake();
    $spv = User::factory()->create(['role' => 'spv']);
    $headers = caHeaders($spv);
    $this->postJson('/api/spv/conversation-archives', ['period' => 'custom', 'email' => 'invalid'], $headers)->assertUnprocessable();
    $response = $this->postJson('/api/spv/conversation-archives', ['period' => 'month', 'email' => 'spv@example.test'], $headers)->assertAccepted();
    $archive = ConversationArchive::findOrFail($response->json('data.id'));
    expect($archive->start_at->utc()->format('Y-m-d H:i:s'))->toBe('2026-10-31 17:00:00');
    expect($archive->disk)->toBe('r2');
    expect($archive->until_at->toIso8601String())->toBe(now()->toIso8601String());
    Queue::assertPushed(BuildConversationArchive::class, fn ($job) => $job->archiveId === $archive->id && $job->connection === 'archives');
    $this->postJson('/api/spv/conversation-archives', ['period' => 'year', 'email' => 'spv@example.test'], $headers)->assertStatus(409);
    $this->getJson('/api/spv/conversation-archives', $headers)->assertOk()->assertJsonCount(1, 'data');
});

test('year requests start at January first in WIB', function () {
    Queue::fake();
    $spv = User::factory()->create(['role' => 'spv']);
    $this->postJson('/api/spv/conversation-archives', ['period' => 'year', 'email' => 'spv@example.test'], caHeaders($spv))->assertAccepted();
    expect(ConversationArchive::first()->start_at->utc()->format('Y-m-d H:i:s'))->toBe('2025-12-31 17:00:00');
});

test('ZIP contains consistent JSON and Excel including unticketed messages and persistent attachment links', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $customer = Customer::create(['name' => '=SUM(1,2)', 'phone_number' => '628120000001']);
    $division = Division::create(['name' => 'Perawatan', 'description' => '-', 'handles' => '-', 'not_handles' => '-', 'ticket_examples' => '-', 'sla_resolution_value' => 3, 'sla_resolution_unit' => 'days', 'sla_resolution_reminder_value' => 12, 'sla_resolution_reminder_unit' => 'hours', 'is_active' => true, 'is_fallback' => false]);
    $ticket = Ticket::create(['customer_id' => $customer->id, 'division_id' => $division->id, 'created_by' => 'ai', 'priority' => 'medium', 'status' => 'new', 'subject' => 'Ticket lama']);
    $ticket->forceFill(['created_at' => now()->subMonths(2)])->saveQuietly();
    $ticket->delete();
    $plain = Message::create(['customer_id' => $customer->id, 'sender_type' => 'customer', 'content' => '=2+2']);
    $reply = Message::create(['customer_id' => $customer->id, 'ticket_id' => $ticket->id, 'sender_type' => 'spv', 'sender_id' => $spv->id, 'content' => "Pesan panjang\n".str_repeat('x', 33000)]);
    $attachment = MessageAttachment::create(['message_id' => $plain->id, 'type' => 'image', 'file_name' => 'foto.jpg', 'r2_key' => 'private/foto.jpg', 'mime_type' => 'image/jpeg', 'size_bytes' => 100]);
    $old = Message::create(['customer_id' => $customer->id, 'sender_type' => 'ai', 'content' => 'Di luar periode']);
    $old->forceFill(['created_at' => '2026-10-31 16:59:59'])->saveQuietly();
    $future = Message::create(['customer_id' => $customer->id, 'sender_type' => 'ai', 'content' => 'Setelah permintaan']);
    $future->forceFill(['created_at' => now()->addMinute()])->saveQuietly();
    $customer->delete();
    $archive = caArchive($spv, ['start_at' => '2026-10-31 17:00:00']);

    (new BuildConversationArchive($archive->id))->handle(app(ConversationArchiveService::class));
    $archive->refresh();
    expect($archive->status)->toBe('ready')->and($archive->message_count)->toBe(2)->and($archive->email_status)->toBe('sent');
    expect($archive->expires_at->equalTo(now()->addDays(7)))->toBeTrue();
    Mail::assertSent(ConversationArchiveReady::class, fn ($mail) => $mail->hasTo('spv@example.test') && str_contains($mail->render(), '/app/spv/archives'));
    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('local')->path($archive->zipPath())))->toBeTrue();
    $json = json_decode($zip->getFromName('Backup.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($json['messages'])->toHaveCount(2)->and($json['customers'])->toHaveCount(1)->and($json['tickets'])->toHaveCount(1);
    expect($json['messages'][0]['ticket_id'])->toBeNull();
    expect($json['messages'][1]['content'])->toBe($reply->content);
    expect($json['messages'][0]['attachments'][0]['url'])->toBe('https://helpdesk.example.test/app/spv/archives/attachments/'.$attachment->id);
    expect(json_encode($json))->not->toContain('private/foto.jpg', 'password');
    $xlsx = Storage::disk('local')->path('inspect.xlsx');
    file_put_contents($xlsx, $zip->getFromName('Percakapan.xlsx'));
    $zip->close();
    $book = IOFactory::load($xlsx);
    $sheet = $book->getSheetByName('Percakapan');
    expect($sheet->getCell('D2')->getValue())->toBe('628120000001');
    expect($sheet->getCell('G2')->getValue())->toBe('Tanpa tiket');
    expect($sheet->getCell('H2')->getValue())->toBe('=2+2')->and($sheet->getCell('H2')->getDataType())->toBe(DataType::TYPE_STRING);
    expect($sheet->getHighestDataRow())->toBe(4);
    expect($book->getSheetByName('Daftar Tiket')->getHighestDataRow())->toBe(2);
    $book->disconnectWorksheets();
    $this->get('/api/spv/conversation-archives/'.$archive->id.'/download', caHeaders($spv))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

test('download enforces ownership readiness and seven day expiry', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $archive = caArchive($spv);
    $url = '/api/spv/conversation-archives/'.$archive->id.'/download';
    $this->getJson($url, caHeaders($spv))->assertStatus(409);
    $other = User::factory()->create(['role' => 'spv']);
    $this->getJson($url, caHeaders($other))->assertNotFound();
    $this->getJson('/api/spv/conversation-archives', caHeaders($other))->assertJsonCount(0, 'data');
    $archive->update(['status' => 'ready', 'expires_at' => now()->subSecond()]);
    $this->getJson($url, caHeaders($spv))->assertStatus(410);
});

test('mail failure preserves downloadable archive and generation failure is visible', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $archive = caArchive($spv);
    config(['mail.default' => 'log']);
    (new BuildConversationArchive($archive->id))->handle(app(ConversationArchiveService::class));
    expect($archive->fresh()->status)->toBe('ready')->and($archive->fresh()->email_status)->toBe('failed');
    Storage::disk('local')->assertExists($archive->zipPath());
    $failed = caArchive($spv);
    $service = Mockery::mock(ConversationArchiveService::class);
    $service->shouldReceive('build')->once()->andThrow(new RuntimeException('private error'));
    expect(fn () => (new BuildConversationArchive($failed->id))->handle($service))->toThrow(RuntimeException::class);
    expect($failed->fresh()->status)->toBe('failed');
    $this->getJson('/api/spv/conversation-archives', caHeaders($spv))->assertOk()->assertDontSee('private error');
});

test('archive attachment works for customers without tickets and remains SPV protected', function () {
    config(['filesystems.disks.r2.url' => 'https://cdn.example.test']);
    $spv = User::factory()->create(['role' => 'spv']);
    $customer = Customer::create(['phone_number' => '628120001111']);
    $message = Message::create(['customer_id' => $customer->id, 'sender_type' => 'customer']);
    $attachment = MessageAttachment::create(['message_id' => $message->id, 'type' => 'image', 'file_name' => 'foto.jpg', 'r2_key' => 'media/foto.jpg', 'mime_type' => 'image/jpeg', 'size_bytes' => 100]);
    $this->getJson('/api/spv/conversation-archives/attachments/'.$attachment->id, caHeaders($spv))->assertOk()->assertJsonPath('url', 'https://cdn.example.test/media/foto.jpg');
});

test('prune removes expired ZIPs but keeps messages attachments and unexpired archives', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $expired = caArchive($spv, ['status' => 'ready', 'expires_at' => now()->subSecond()]);
    $valid = caArchive($spv, ['status' => 'ready', 'expires_at' => now()->addDay()]);
    Storage::disk('local')->put($expired->zipPath(), 'expired');
    Storage::disk('local')->put($valid->zipPath(), 'valid');
    Storage::disk('local')->put('unrelated/file.txt', 'keep');
    $this->artisan('archives:prune')->assertSuccessful();
    Storage::disk('local')->assertMissing($expired->zipPath());
    Storage::disk('local')->assertExists($valid->zipPath());
    Storage::disk('local')->assertExists('unrelated/file.txt');
    expect($expired->fresh()->status)->toBe('expired');
});

test('archive includes every message across database chunks at current production volume', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $customer = Customer::create(['phone_number' => '628120002222', 'name' => 'Volume test']);
    for ($offset = 0; $offset < 6093; $offset += 500) {
        $rows = [];
        for ($i = $offset; $i < min(6093, $offset + 500); $i++) {
            $rows[] = ['id' => (string) Str::uuid7(), 'customer_id' => $customer->id,
                'sender_type' => 'customer', 'content' => 'Pesan uji '.$i, 'created_at' => now()];
        }
        Message::insert($rows);
    }
    $archive = caArchive($spv);
    (new BuildConversationArchive($archive->id))->handle(app(ConversationArchiveService::class));
    expect($archive->fresh()->message_count)->toBe(6093)->and($archive->fresh()->status)->toBe('ready');
    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($archive->zipPath()));
    $data = json_decode($zip->getFromName('Backup.json'), true, flags: JSON_THROW_ON_ERROR);
    expect($data['messages'])->toHaveCount(6093);
    expect(array_unique(array_column($data['messages'], 'id')))->toHaveCount(6093);
    $path = Storage::disk('local')->path('volume.xlsx');
    file_put_contents($path, $zip->getFromName('Percakapan.xlsx'));
    $zip->close();
    $book = IOFactory::load($path);
    expect($book->getSheetByName('Percakapan')->getHighestDataRow())->toBe(6094);
    $book->disconnectWorksheets();
})->group('archive-volume');

test('SMTP error never discards a ready archive and worker cannot rebuild it twice', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $archive = caArchive($spv);
    Mail::shouldReceive('to')->once()->with($archive->email)->andReturnSelf();
    Mail::shouldReceive('send')->once()->andThrow(new RuntimeException('SMTP unavailable'));
    $job = new BuildConversationArchive($archive->id);
    $job->handle(app(ConversationArchiveService::class));
    $job->handle(app(ConversationArchiveService::class));
    expect($archive->fresh()->status)->toBe('ready')->and($archive->fresh()->email_status)->toBe('failed');
    Storage::disk('local')->assertExists($archive->zipPath());
});

test('queued archive fails if requester has lost SPV access', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $archive = caArchive($spv);
    $spv->update(['role' => 'pic']);
    expect(fn () => (new BuildConversationArchive($archive->id))->handle(app(ConversationArchiveService::class)))
        ->toThrow(RuntimeException::class);
    expect($archive->fresh()->status)->toBe('failed');
    Storage::disk('local')->assertMissing($archive->zipPath());
    Mail::assertNothingSent();
});

test('cleanup permission errors cannot leave a failed archive processing or replace the original failure', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $archive = caArchive($spv);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('deleteDirectory')->with($archive->directory())->once()
        ->andThrow(new UnexpectedValueException('Permission denied'));
    Storage::shouldReceive('disk')->with('local')->once()->andReturn($disk);
    $service = Mockery::mock(ConversationArchiveService::class);
    $service->shouldReceive('build')->once()->andThrow(new RuntimeException('Original export failure'));

    expect(fn () => (new BuildConversationArchive($archive->id))->handle($service))
        ->toThrow(RuntimeException::class, 'Original export failure');
    expect($archive->fresh()->status)->toBe('failed')
        ->and($archive->fresh()->email_status)->toBe('failed');
});

test('R2 archive uploads ZIP before becoming ready and removes all local working files', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $archive = caArchive($spv, ['disk' => 'r2']);
    (new BuildConversationArchive($archive->id))->handle(app(ConversationArchiveService::class));
    expect($archive->fresh()->status)->toBe('ready')
        ->and($archive->fresh()->size_bytes)->toBe(Storage::disk('r2')->size($archive->zipPath()));
    Storage::disk('r2')->assertExists($archive->zipPath());
    expect(Storage::disk('local')->directoryExists($archive->directory()))->toBeFalse();
    $zip = new ZipArchive;
    expect($zip->open(Storage::disk('r2')->path($archive->zipPath())))->toBeTrue();
    expect(json_decode($zip->getFromName('Backup.json'), true, flags: JSON_THROW_ON_ERROR)['messages'])->toBe([]);
    expect($zip->getFromName('Percakapan.xlsx'))->not->toBeFalse();
    $zip->close();
});

test('R2 download issues a short lived link only to the owner and caps expiry at archive expiry', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $archive = caArchive($spv, ['disk' => 'r2', 'status' => 'ready', 'expires_at' => now()->addMinute()]);
    Storage::disk('r2')->put($archive->zipPath(), 'zip');
    Storage::disk('r2')->buildTemporaryUrlsUsing(function ($path, $expiry, $options) use ($archive) {
        expect($path)->toBe($archive->zipPath());
        expect($expiry->equalTo($archive->expires_at))->toBeTrue();
        expect($options['ResponseContentDisposition'])->toContain($archive->downloadName());

        return 'https://storage.example.test/archive.zip?signature=test';
    });
    $url = '/api/spv/conversation-archives/'.$archive->id.'/download';
    $this->getJson($url, caHeaders(User::factory()->create(['role' => 'spv'])))->assertNotFound();
    $this->getJson($url, caHeaders($spv))->assertOk()
        ->assertJsonPath('url', 'https://storage.example.test/archive.zip?signature=test')
        ->assertHeader('Cache-Control', 'no-store, private');
    Storage::disk('r2')->delete($archive->zipPath());
    $this->getJson($url, caHeaders($spv))->assertStatus(410);
});

test('prune removes only expired R2 archives and their local temporary files', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $expired = caArchive($spv, ['disk' => 'r2', 'status' => 'ready', 'expires_at' => now()->subSecond()]);
    $valid = caArchive($spv, ['disk' => 'r2', 'status' => 'ready', 'expires_at' => now()->addDay()]);
    Storage::disk('r2')->put($expired->zipPath(), 'expired');
    Storage::disk('local')->put($expired->directory().'/Backup.json', 'temporary');
    Storage::disk('r2')->put($valid->zipPath(), 'valid');
    Storage::disk('r2')->put('media/keep.jpg', 'original');
    $this->artisan('archives:prune')->assertSuccessful();
    Storage::disk('r2')->assertMissing($expired->zipPath());
    Storage::disk('local')->assertMissing($expired->directory().'/Backup.json');
    Storage::disk('r2')->assertExists($valid->zipPath());
    Storage::disk('r2')->assertExists('media/keep.jpg');
    expect($expired->fresh()->status)->toBe('expired');
});

test('R2 upload failure fails the archive and never sends a ready email', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $archive = caArchive($spv, ['disk' => 'r2']);
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('put')->once()->andReturnFalse();
    $disk->shouldReceive('delete')->once()->with($archive->zipPath())->andReturnTrue();
    Storage::set('r2', $disk);
    expect(fn () => (new BuildConversationArchive($archive->id))->handle(app(ConversationArchiveService::class)))
        ->toThrow(RuntimeException::class, 'Tidak dapat mengunggah ZIP arsip ke R2.');
    expect($archive->fresh()->status)->toBe('failed');
    expect(Storage::disk('local')->directoryExists($archive->directory()))->toBeFalse();
    Mail::assertNothingSent();
});

test('R2 cleanup errors do not block local cleanup or hide the original export error', function () {
    $spv = User::factory()->create(['role' => 'spv']);
    $archive = caArchive($spv, ['disk' => 'r2']);
    Storage::disk('local')->put($archive->directory().'/temporary', 'cache');
    $disk = Mockery::mock(FilesystemAdapter::class);
    $disk->shouldReceive('delete')->once()->andThrow(new RuntimeException('R2 unavailable'));
    Storage::set('r2', $disk);
    $service = Mockery::mock(ConversationArchiveService::class);
    $service->shouldReceive('build')->once()->andThrow(new RuntimeException('Original export error'));
    expect(fn () => (new BuildConversationArchive($archive->id))->handle($service))
        ->toThrow(RuntimeException::class, 'Original export error');
    expect(Storage::disk('local')->directoryExists($archive->directory()))->toBeFalse();
    expect($archive->fresh()->status)->toBe('failed');
});
