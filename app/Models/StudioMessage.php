<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One message of a studio chat: the member's words and pictures, the
 * assistant's reply with its bubbles and proposed action, or a look being
 * made (kind "generation", pointing at its design request).
 *
 * @property int $id
 * @property int $studio_conversation_id
 * @property string $role
 * @property string $kind
 * @property string|null $body
 * @property array<string, mixed>|null $payload
 * @property string|null $client_id
 * @property int|null $design_id
 * @property int|null $design_request_id
 * @property string $status
 * @property string|null $error
 */
#[Fillable(['studio_conversation_id', 'role', 'kind', 'body', 'payload', 'client_id', 'design_id', 'design_request_id', 'status', 'error'])]
class StudioMessage extends Model
{
    public const USER = 'user';

    public const ASSISTANT = 'assistant';

    public const TEXT = 'text';

    public const GENERATION = 'generation';

    protected function casts(): array
    {
        return ['payload' => 'array'];
    }

    /** @return BelongsTo<StudioConversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(StudioConversation::class, 'studio_conversation_id');
    }

    /**
     * The pictures the member sent with this message.
     *
     * @return HasMany<DesignRequestImage, $this>
     */
    public function images(): HasMany
    {
        return $this->hasMany(DesignRequestImage::class)->orderBy('position')->orderBy('id');
    }

    /** @return BelongsTo<DesignRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(DesignRequest::class, 'design_request_id');
    }

    /**
     * A design the member brought into the chat with this message.
     *
     * @return BelongsTo<Design, $this>
     */
    public function design(): BelongsTo
    {
        return $this->belongsTo(Design::class);
    }

    /**
     * A reply still unanswered long after its turn began: the request
     * behind it died, and the member may ask again.
     */
    public function lost(): bool
    {
        return $this->status === 'pending' && $this->updated_at !== null
            && $this->updated_at->lte(now()->subSeconds(StudioConversation::TURN_SECONDS));
    }
}
