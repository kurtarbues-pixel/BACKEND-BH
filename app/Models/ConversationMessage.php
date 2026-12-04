<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversationMessage extends Model
{
    public const DELETED_PLACEHOLDER = 'This message was deleted.';

    protected $fillable = ['conversation_id', 'sender_id', 'body', 'read_at', 'edited_at', 'deleted_at'];
    protected function casts(): array { return ['read_at' => 'datetime', 'edited_at' => 'datetime', 'deleted_at' => 'datetime']; }
    public function conversation(): BelongsTo { return $this->belongsTo(LeaseConversation::class, 'conversation_id'); }
    public function sender(): BelongsTo { return $this->belongsTo(User::class, 'sender_id'); }
}
