<?php

namespace App\Services\Studio\Chat;

use App\Http\Controllers\Store\StudioController;
use App\Models\Design;
use App\Models\DesignRequest;
use App\Models\DesignRequestImage;
use App\Models\Store;
use App\Models\StudioConversation;
use App\Models\StudioMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A studio chat as the page shows it.
 */
class ChatPresenter
{
    /** Messages of a conversation shown at once; older ones stay stored. */
    public const THREAD = 200;

    public const CONVERSATIONS = 60;

    public const MY_DESIGNS = 24;

    /**
     * The member's own conversations: pinned first, then the latest.
     *
     * @return list<array{id: int, title: string|null, pinned: bool, last_message_at: string|null, preview: string|null}>
     */
    public static function conversations(Store $store, User $user): array
    {
        return StudioConversation::query()->of($store, $user)
            ->addSelect(['preview' => StudioMessage::query()->select('body')
                ->whereColumn('studio_conversation_id', 'studio_conversations.id')
                ->where('kind', StudioMessage::TEXT)->whereNotNull('body')
                ->latest('id')->limit(1)])
            ->orderByRaw('pinned_at IS NULL')
            ->orderByDesc('last_message_at')->orderByDesc('id')
            ->limit(self::CONVERSATIONS)
            ->get()
            ->map(fn (StudioConversation $c) => [
                'id' => $c->id,
                'title' => $c->title,
                'pinned' => $c->pinned_at !== null,
                'last_message_at' => $c->last_message_at?->toIso8601String(),
                'preview' => filled($c->getAttribute('preview')) ? Str::limit(TurnCleaner::text($c->getAttribute('preview'), 200), 90) : null,
            ])
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public static function thread(StudioConversation $conversation): array
    {
        return self::messages(
            $conversation->messages()->reorder()->orderByDesc('id')->limit(self::THREAD)->get()->reverse()->values(),
        );
    }

    /**
     * @param  Collection<int, StudioMessage>  $messages
     * @return list<array<string, mixed>>
     */
    public static function messages(Collection $messages): array
    {
        $messages = new EloquentCollection($messages->all());
        $messages->loadMissing([
            'images',
            'request.designs' => fn ($q) => $q->orderBy('id'),
            'request.images',
            'request.parentDesign',
        ]);

        return $messages
            // A look whose request is gone has nothing left to show.
            ->reject(fn (StudioMessage $m) => $m->kind === StudioMessage::GENERATION && $m->request === null)
            ->map(fn (StudioMessage $m) => self::message($m))
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    public static function message(StudioMessage $m): array
    {
        $payload = $m->payload ?? [];
        $lost = $m->lost();
        $action = $payload['action'] ?? null;
        // With advice switched off, notes given before it stay stored and are not shown.
        if (! config('mojo.chat_advice')) {
            $payload = [...$payload, 'bubbles' => [], 'quick_replies' => [], 'brief' => null];
        }

        return [
            'id' => $m->id,
            'client_id' => $m->client_id,
            'role' => $m->role,
            'kind' => $m->kind,
            'status' => $lost ? 'failed' : $m->status,
            'body' => $m->body,
            'error' => match (true) {
                $lost => __('studio_chat.turn_lost'),
                $m->status !== 'failed' => null,
                $m->error === 'budget' => __('mojo.look_budget'),
                default => __('studio_chat.turn_failed'),
            },
            'created_at' => $m->created_at?->toIso8601String(),
            'images' => $m->images->map(fn (DesignRequestImage $i) => ['id' => $i->id, 'role' => $i->role, 'url' => $i->url])->values()->all(),
            'bubbles' => array_map(fn (array $b) => [
                'kind' => $b['kind'], 'title' => $b['title'], 'text' => $b['text'], 'source' => $b['source'],
                'apply' => $b['apply'] ?? null, 'evidence' => $b['evidence'] ?? null,
            ], $payload['bubbles'] ?? []),
            'quick_replies' => $payload['quick_replies'] ?? [],
            'brief' => $payload['brief'] ?? null,
            'action' => $m->role === StudioMessage::ASSISTANT && $m->kind === StudioMessage::TEXT && is_array($action) ? self::action($action) : null,
            'request' => $m->kind === StudioMessage::GENERATION && $m->request ? StudioController::request($m->request) : null,
        ];
    }

    /**
     * A picture the assistant decided to make but did not start (a large
     * batch, or two already being made) is offered for confirmation, the
     * same as one it proposed.
     *
     * @param  array<string, mixed>  $action
     * @return array{type: string, executed: bool, summary: array<string, mixed>|null}
     */
    private static function action(array $action): array
    {
        $type = $action['type'] ?? 'none';
        $executed = (bool) ($action['executed'] ?? false);
        $look = in_array($type, ['propose', 'generate'], true);

        return [
            'type' => $type === 'generate' && ! $executed ? 'propose' : $type,
            'executed' => $executed,
            'summary' => $look ? [
                'mode' => $action['mode'] ?? 'model',
                'face' => $action['face'] ?? 'cropped',
                'background' => $action['background'] ?? 'studio',
                'back_view' => (bool) ($action['back_view'] ?? false),
                'variants' => (int) ($action['variants'] ?? 1),
            ] : null,
        ];
    }

    /**
     * The member's latest designs, each with the chat that made it.
     *
     * @return list<array{id: int, title: string|null, image_url: string|null, status: string, conversation_id: int|null, created_at: string|null}>
     */
    public static function myDesigns(Store $store, User $user): array
    {
        $designs = Design::query()
            ->where('store_id', $store->id)
            ->where('user_id', $user->id)
            ->latest('id')->limit(self::MY_DESIGNS)
            ->get();
        $chats = DesignRequest::query()->whereIn('id', $designs->pluck('design_request_id')->filter()->unique())
            ->pluck('studio_conversation_id', 'id');

        return $designs->map(fn (Design $d) => [
            'id' => $d->id,
            'title' => $d->title,
            'image_url' => $d->image_url,
            'status' => $d->status,
            'conversation_id' => $chats[$d->design_request_id] ?? null,
            'created_at' => $d->created_at?->toIso8601String(),
        ])->all();
    }
}
