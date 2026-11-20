<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ConversationArchive extends Model
{
    use HasUuids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'start_at' => 'immutable_datetime', 'until_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime',
            'message_count' => 'integer', 'size_bytes' => 'integer',
        ];
    }

    public function directory(): string
    {
        return 'conversation-archives/'.$this->id;
    }

    public function zipPath(): string
    {
        return $this->directory().'/archive.zip';
    }

    public function downloadName(): string
    {
        return 'Arsip_Percakapan_'.$this->start_at->timezone('Asia/Jakarta')->format('Y-m-d')
            .'_'.$this->until_at->timezone('Asia/Jakarta')->format('Y-m-d').'.zip';
    }
}
