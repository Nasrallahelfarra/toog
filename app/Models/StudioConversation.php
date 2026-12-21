<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One member's chat with the design assistant. Private to that member:
 * the store sees the designs a chat made, never the chat itself.
 *
 * @property int $id
 * @property int $store_id
 * @property int $user_id
 * @property string|null $title
 * @property bool $title_locked
 * @property array{garment: string, fabric: string, colors: string, cut: string, occasion: string, notes: string}|null $brief
 * @property Carbon|null $turn_started_at
 * @property Carbon|null $last_message_at
 * @property Carbon|null $pinned_at
 */
#[Fillable(['store_id', 'user_id', 'title', 'title_locked', 'brief', 'turn_started_at', 'last_message_at', 'pinned_at'])]
class StudioConversation extends Model
{
    /** The brief's fields, in the order they are shown. */
    public const BRIEF = ['garment', 'fabric', 'colors', 'cut', 'occasion', 'notes'];

    /** A turn still unanswered after this long has failed (the request died). */
    public const TURN_SECONDS = 90;

    protected function casts(): array
    {
        return [
            'title_locked' => 'boolean',
            'brief' => 'array',
            'turn_started_at' => 'datetime',
            'last_message_at' => 'datetime',
            'pinned_at' => 'datetime',
        ];
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOf(Builder $query, Store $store, User $user): Builder
    {
        return $query->where('store_id', $store->id)->where('user_id', $user->id);
    }

    /** @return HasMany<StudioMessage, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(StudioMessage::class)->orderBy('id');
    }

    /**
     * Every picture the member sent in this chat, oldest first.
     *
     * @return Builder<DesignRequestImage>
     */
    public function pictures(): Builder
    {
        return DesignRequestImage::query()
            ->whereIn('studio_message_id', StudioMessage::query()->where('studio_conversation_id', $this->id)->select('id'))
            ->orderBy('id');
    }

    /**
     * The designs this chat can talk about and edit: the ones it made, and
     * any design of the store the member brought into it. Oldest first.
     *
     * @return Builder<Design>
     */
    public function designs(): Builder
    {
        return Design::query()
            ->where('store_id', $this->store_id)
            ->where(fn (Builder $q) => $q
                ->whereIn('design_request_id', DesignRequest::query()->where('studio_conversation_id', $this->id)->select('id'))
                ->orWhereIn('id', StudioMessage::query()->where('studio_conversation_id', $this->id)->whereNotNull('design_id')->select('design_id')))
            ->orderBy('id');
    }

    /** @return BelongsTo<Store, $this> */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function turnPending(): bool
    {
        return $this->turn_started_at !== null && $this->turn_started_at->gt(now()->subSeconds(self::TURN_SECONDS));
    }

    /**
     * Take the turn: one message is answered at a time, so two tabs (or a
     * double tap) cannot interleave their replies. False when a turn is
     * still being answered.
     */
    public function takeTurn(): bool
    {
        $taken = self::query()->whereKey($this->id)
            ->where(fn (Builder $q) => $q->whereNull('turn_started_at')->orWhere('turn_started_at', '<=', now()->subSeconds(self::TURN_SECONDS)))
            ->update(['turn_started_at' => now()]) === 1;

        if ($taken) {
            $this->refresh();
        }

        return $taken;
    }

    public function endTurn(): void
    {
        $this->forceFill(['turn_started_at' => null])->save();
    }

    /**
     * @return array{id: int, title: string|null, pinned: bool, brief: array<string, string>|null, turn_pending: bool}
     */
    public function present(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'pinned' => $this->pinned_at !== null,
            'brief' => config('mojo.chat_advice') ? $this->brief : null,
            'turn_pending' => $this->turnPending(),
        ];
    }
}
