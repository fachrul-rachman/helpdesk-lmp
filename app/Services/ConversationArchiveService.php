<?php

namespace App\Services;

use App\Models\ConversationArchive;
use App\Models\Customer;
use App\Models\Message;
use App\Models\Ticket;
use Illuminate\Cache\DatabaseStore;
use Illuminate\Cache\FileStore;
use Illuminate\Cache\Repository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PDO;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\IgnoredErrors;
use PhpOffice\PhpSpreadsheet\Settings;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

class ConversationArchiveService
{
    public function build(ConversationArchive $archive): int
    {
        $disk = Storage::disk('local');
        if (! $disk->makeDirectory($archive->directory())) {
            throw new RuntimeException('Tidak dapat membuat folder arsip.');
        }
        $jsonPath = $disk->path($archive->directory().'/Backup.json');
        $excelPath = $disk->path($archive->directory().'/Percakapan.xlsx');
        $previousCache = Settings::getCache();
        $cellDirectory = $archive->directory().'/cells';
        $cellDatabase = null;
        if (extension_loaded('pdo_sqlite')) {
            $cellDatabase = new SQLiteConnection(new PDO('sqlite:'.$disk->path($archive->directory().'/cells.sqlite')));
            $cellDatabase->statement('CREATE TABLE cache ("key" TEXT PRIMARY KEY, value TEXT NOT NULL, expiration INTEGER NOT NULL)');
            $cellDatabase->beginTransaction();
            $cache = new DatabaseStore($cellDatabase, 'cache', serializableClasses: [Cell::class, IgnoredErrors::class]);
        } else {
            // FileStore menerapkan mode ini ke berkas dan folder; folder memerlukan bit execute.
            $cache = new FileStore(new Filesystem, $disk->path($cellDirectory), 0700, [Cell::class, IgnoredErrors::class]);
        }
        Settings::setCache(new Repository($cache));
        try {
            $count = DB::transaction(function () use ($archive, $jsonPath, $excelPath): int {
                // Semua bagian dibaca dari snapshot yang sama walaupun chat baru terus masuk.
                if (DB::getDriverName() === 'pgsql' && DB::transactionLevel() === 1) {
                    DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                }

                return $this->writeFiles($archive, $jsonPath, $excelPath);
            });
        } finally {
            Settings::setCache($previousCache);
            $cellDatabase?->rollBack();
            $cellDatabase?->disconnect();
            $disk->delete($archive->directory().'/cells.sqlite');
            $disk->deleteDirectory($cellDirectory);
        }

        $zip = new ZipArchive;
        if ($zip->open($disk->path($archive->zipPath()), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Tidak dapat membuat ZIP arsip.');
        }
        try {
            if (! $zip->addFile($jsonPath, 'Backup.json') || ! $zip->addFile($excelPath, 'Percakapan.xlsx')) {
                throw new RuntimeException('Tidak dapat menambahkan berkas ke ZIP.');
            }
        } finally {
            if (! $zip->close()) {
                throw new RuntimeException('Tidak dapat menyelesaikan ZIP arsip.');
            }
        }
        if ($archive->disk === 'r2') {
            $stream = fopen($disk->path($archive->zipPath()), 'rb');
            if ($stream === false) {
                throw new RuntimeException('Tidak dapat membaca ZIP arsip.');
            }
            try {
                if (! Storage::disk('r2')->put($archive->zipPath(), $stream, ['ContentType' => 'application/zip'])) {
                    throw new RuntimeException('Tidak dapat mengunggah ZIP arsip ke R2.');
                }
            } finally {
                fclose($stream);
            }
            if (! $disk->deleteDirectory($archive->directory())) {
                throw new RuntimeException('Tidak dapat membersihkan berkas sementara arsip.');
            }
        } else {
            $disk->delete([$archive->directory().'/Backup.json', $archive->directory().'/Percakapan.xlsx']);
        }

        return $count;
    }

    private function messages(ConversationArchive $archive): Builder
    {
        return Message::where('created_at', '>=', $archive->start_at)
            ->where('created_at', '<=', $archive->until_at);
    }

    private function writeFiles(ConversationArchive $archive, string $jsonPath, string $excelPath): int
    {
        gc_collect_cycles();
        $stream = fopen($jsonPath, 'wb');
        if ($stream === false) {
            throw new RuntimeException('Tidak dapat menulis JSON arsip.');
        }
        $book = new Spreadsheet;
        $book->getDefaultStyle()->getAlignment()->setVertical('top')->setWrapText(true);
        try {
            $count = $this->messages($archive)->count();
            $metadata = [
                'format_version' => '1.0', 'archive_id' => $archive->id,
                'created_at' => now()->toIso8601String(), 'timezone' => 'Asia/Jakarta',
                'start_at' => $archive->start_at->timezone('Asia/Jakarta')->toIso8601String(),
                'data_until' => $archive->until_at->timezone('Asia/Jakarta')->toIso8601String(),
                'message_count' => $count, 'attachments_mode' => 'authenticated_links',
                'purpose' => 'archive_only',
            ];
            $info = $book->getActiveSheet()->setTitle('Informasi Arsip');
            $this->row($info, 1, ['Informasi', 'Keterangan']);
            $infoValues = [
                ['Periode mulai (WIB)', $metadata['start_at']],
                ['Batas data (WIB)', $metadata['data_until']],
                ['Jumlah pesan', $count],
                ['Lampiran', 'Tautan memerlukan login SPV dan berkas asal masih tersedia.'],
                ['Isi arsip', 'Pesan dalam periode pilihan, termasuk tanpa tiket. Data pelanggan dan tiket terkait disertakan sebagai konteks.'],
                ['Pesan panjang', 'Pesan di atas batas sel Excel dibagi menjadi beberapa baris. Kolom Bagian Pesan menunjukkan urutannya. JSON menyimpan pesan utuh.'],
                ['Tujuan', 'Arsip untuk dibaca dan diolah, bukan pemulihan aplikasi.'],
            ];
            foreach ($infoValues as $index => $values) {
                $this->row($info, $index + 2, $values);
            }

            $this->write($stream, '{"backup_info":'.$this->json($metadata).',"customers":[');
            $first = true;
            $customers = Customer::withTrashed()->whereIn('id', $this->messages($archive)->select('customer_id'));
            foreach ($customers->lazyById(500) as $customer) {
                $this->item($stream, [
                    'id' => $customer->id, 'name' => $customer->name, 'phone_number' => $customer->phone_number,
                    'notes' => $customer->notes, 'deleted_at' => $customer->deleted_at?->toIso8601String(),
                ], $first);
            }

            $ticketSheet = $book->createSheet()->setTitle('Daftar Tiket');
            $this->row($ticketSheet, 1, ['ID Tiket', 'Nomor Tiket', 'ID Pelanggan', 'Judul', 'Divisi', 'Petugas', 'Status', 'Prioritas', 'Dibuat (WIB)', 'Catatan', 'Site', 'Zona', 'Nomor Lot']);
            $this->write($stream, '],"tickets":[');
            $first = true;
            $row = 2;
            $tickets = Ticket::withTrashed()->whereIn('id', $this->messages($archive)->select('ticket_id')->whereNotNull('ticket_id'))
                ->with(['division' => fn ($q) => $q->withTrashed(), 'assignee' => fn ($q) => $q->withTrashed()]);
            foreach ($tickets->lazyById(500) as $ticket) {
                $data = [
                    'id' => $ticket->id, 'ticket_number' => $ticket->ticket_number, 'customer_id' => $ticket->customer_id,
                    'subject' => $ticket->subject, 'status' => $ticket->status, 'priority' => $ticket->priority,
                    'division' => $ticket->division ? ['id' => $ticket->division->id, 'name' => $ticket->division->name] : null,
                    'assigned_to' => $ticket->assignee ? ['id' => $ticket->assignee->id, 'name' => $ticket->assignee->name] : null,
                    'notes' => $ticket->notes, 'site' => $ticket->site, 'zone' => $ticket->zone, 'lot_number' => $ticket->lot_number,
                    'created_at' => $ticket->created_at?->toIso8601String(), 'solved_at' => $ticket->solved_at?->toIso8601String(),
                    'closed_at' => $ticket->closed_at?->toIso8601String(), 'deleted_at' => $ticket->deleted_at?->toIso8601String(),
                ];
                $this->item($stream, $data, $first);
                $this->row($ticketSheet, $row++, [
                    $ticket->id, $ticket->ticket_number, $ticket->customer_id, $ticket->subject,
                    $ticket->division?->name, $ticket->assignee?->name, $ticket->status, $ticket->priority,
                    $ticket->created_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
                    $ticket->notes, $ticket->site, $ticket->zone, $ticket->lot_number,
                ]);
            }

            $sheet = $book->createSheet()->setTitle('Percakapan');
            $headers = ['ID Pesan', 'Waktu (WIB)', 'Pelanggan', 'Nomor WhatsApp', 'Jenis Pengirim', 'Nama Pengirim', 'Nomor Tiket', 'Isi Pesan', 'Lampiran', 'Bagian Pesan'];
            $this->row($sheet, 1, $headers);
            $attachmentSheet = $book->createSheet()->setTitle('Lampiran');
            $this->row($attachmentSheet, 1, ['ID Pesan', 'Nama Berkas', 'Tipe', 'Ukuran (byte)', 'Tautan Lampiran']);
            $attachmentRow = 2;
            $this->write($stream, '],"messages":[');
            $first = true;
            $row = 2;
            $part = 1;
            $messages = $this->messages($archive)->with([
                'customer' => fn ($q) => $q->withTrashed(), 'ticket' => fn ($q) => $q->withTrashed(),
                'sender' => fn ($q) => $q->withTrashed(), 'attachments',
            ])->orderBy('created_at')->orderBy('id')->lazy(500);
            foreach ($messages as $message) {
                $senderName = match ($message->sender_type) {
                    'customer' => $message->customer?->name,
                    'ai' => 'Asisten AI',
                    'system' => 'Sistem',
                    default => $message->sender?->name,
                };
                $attachments = [];
                foreach ($message->attachments as $attachment) {
                    $url = rtrim(config('app.url'), '/').'/app/spv/archives/attachments/'.$attachment->id;
                    $attachments[] = [
                        'id' => $attachment->id, 'file_name' => $attachment->file_name,
                        'mime_type' => $attachment->mime_type, 'type' => $attachment->type,
                        'size_bytes' => $attachment->size_bytes, 'url' => $url,
                    ];
                    $this->row($attachmentSheet, $attachmentRow, [$message->id, $attachment->file_name, $attachment->mime_type, $attachment->size_bytes, $url]);
                    $attachmentSheet->getCell('E'.$attachmentRow)->getHyperlink()->setUrl($url);
                    $attachmentRow++;
                }
                $this->item($stream, [
                    'id' => $message->id, 'customer_id' => $message->customer_id, 'ticket_id' => $message->ticket_id,
                    'sender_type' => $message->sender_type, 'sender_id' => $message->sender_id,
                    'sender_name' => $senderName, 'content' => $message->content,
                    'wa_message_id' => $message->wa_message_id, 'created_at' => $message->created_at?->toIso8601String(),
                    'attachments' => $attachments,
                ], $first);
                $content = $message->content ?? '';
                $chunks = max(1, (int) ceil(mb_strlen($content) / 30000));
                for ($chunk = 0; $chunk < $chunks; $chunk++) {
                    if ($row > 1048576) {
                        $sheet = $book->createSheet()->setTitle('Percakapan '.++$part);
                        $this->row($sheet, 1, $headers);
                        $row = 2;
                    }
                    $this->row($sheet, $row++, [
                        $message->id, $message->created_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s'),
                        $message->customer?->name, $message->customer?->phone_number,
                        match ($message->sender_type) {
                            'customer' => 'Pelanggan', 'pic' => 'Petugas', 'spv' => 'Supervisor',
                            'ai' => 'AI', 'system' => 'Sistem', default => $message->sender_type,
                        }, $senderName,
                        $message->ticket?->ticket_number ?? 'Tanpa tiket', mb_substr($content, $chunk * 30000, 30000),
                        implode("\n", array_column($attachments, 'file_name')), ($chunk + 1).'/'.$chunks,
                    ]);
                }
            }
            $this->write($stream, ']}');
            foreach ($book->getAllSheets() as $worksheet) {
                $lastColumn = $worksheet->getHighestDataColumn();
                $lastRow = $worksheet->getHighestDataRow();
                $worksheet->freezePane('A2');
                $worksheet->setAutoFilter('A1:'.$lastColumn.$lastRow);
                $worksheet->getStyle('A1:'.$lastColumn.'1')->getFont()->setBold(true);
                $worksheet->getStyle('A1:'.$lastColumn.'1')->getFill()->setFillType('solid')->getStartColor()->setARGB('FFE2E8F0');
                $worksheet->getDefaultColumnDimension()->setWidth(24);
            }
            $info->getColumnDimension('B')->setWidth(100);
            foreach ($book->getAllSheets() as $worksheet) {
                if (str_starts_with($worksheet->getTitle(), 'Percakapan')) {
                    $worksheet->getColumnDimension('H')->setWidth(80);
                }
            }
            (new Xlsx($book))->setUseDiskCaching(true, dirname($excelPath))->save($excelPath);

            return $count;
        } finally {
            fclose($stream);
            $book->disconnectWorksheets();
            gc_collect_cycles();
        }
    }

    private function row(Worksheet $sheet, int $row, array $values): void
    {
        foreach ($values as $index => $value) {
            $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($index + 1).$row, (string) ($value ?? ''), DataType::TYPE_STRING);
        }
    }

    private function item($stream, array $value, bool &$first): void
    {
        $this->write($stream, ($first ? '' : ',').$this->json($value));
        $first = false;
    }

    private function json(array $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function write($stream, string $value): void
    {
        if (fwrite($stream, $value) !== strlen($value)) {
            throw new RuntimeException('Penulisan JSON arsip tidak lengkap.');
        }
    }
}
