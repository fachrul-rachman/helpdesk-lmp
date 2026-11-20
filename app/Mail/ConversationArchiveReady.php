<?php

namespace App\Mail;

use App\Models\ConversationArchive;
use Illuminate\Mail\Mailable;

class ConversationArchiveReady extends Mailable
{
    public function __construct(public ConversationArchive $archive) {}

    public function build(): static
    {
        return $this->subject('Arsip percakapan Helpdesk siap diunduh')
            ->view('mail.conversation-archive-ready', [
                'url' => rtrim(config('app.url'), '/').'/app/spv/archives',
            ]);
    }
}
