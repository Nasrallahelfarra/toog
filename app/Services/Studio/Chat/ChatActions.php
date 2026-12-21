<?php

namespace App\Services\Studio\Chat;

use App\Jobs\GenerateDesigns;
use App\Models\DesignRequest;
use App\Models\DesignRequestImage;
use App\Models\StudioConversation;
use App\Models\StudioMessage;
use App\Models\User;
use App\Services\Design\DesignEdits;
use App\Support\Activity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * What the assistant's words turn into: a look photographed from the
 * conversation's pictures and the agreed description, or an edit of a
 * design already made. Both are ordinary studio requests, so the designs
 * land in the library like any other.
 */
class ChatActions
{
    /** A member's requests being made at once; a third waits for them. */
    public const MAX_RUNNING = 2;

    /** Images an action may make without the designer confirming first: up to four versions, as asked for in words. */
    public const UNCONFIRMED_SLOTS = 4;

    public const ASPECT_RATIO = '3:4';

    public function __construct(private readonly DesignEdits $edits) {}

    /**
     * Whether the assistant may start this right away. A larger batch, or a
     * third request while two are being made, waits for the designer's tap.
     *
     * @param  array<string, mixed>  $action
     */
    public function mayStart(StudioConversation $conversation, array $action): bool
    {
        $slots = $action['type'] === 'refine' ? 1 : (int) ($action['variants'] ?? 1) * (($action['back_view'] ?? false) ? 2 : 1);

        return $slots <= self::UNCONFIRMED_SLOTS && ! $this->crowded($conversation);
    }

    /**
     * Start the action a reply carries, and add the message that shows it
     * being made.
     *
     * @param  array{variants?: int, mode?: string, face?: string, background?: string, back_view?: bool}  $choices  the designer's own choices at confirmation
     *
     * @throws ChatActionException
     */
    public function start(StudioConversation $conversation, User $user, StudioMessage $reply, array $choices = []): StudioMessage
    {
        $payload = $reply->payload ?? [];
        $action = $payload['action'] ?? [];

        if (! in_array($action['type'] ?? null, ['propose', 'generate', 'refine'], true) || ($action['executed'] ?? false)) {
            throw new ChatActionException(__('studio_chat.action_gone'));
        }
        if ($conversation->store->aiBudgetExceeded()) {
            throw new ChatActionException(__('mojo.look_budget'));
        }
        if ($this->crowded($conversation)) {
            throw new ChatActionException(__('studio_chat.generating_limit'));
        }

        $request = $action['type'] === 'refine'
            ? $this->refine($conversation, $user, $action)
            : $this->look($conversation, $user, [...$action, ...$choices]);

        $reply->update(['payload' => [...$payload, 'action' => [...$action, ...($action['type'] === 'refine' ? [] : $choices), 'executed' => true, 'request_id' => $request->id]]]);
        $conversation->update(['last_message_at' => now()]);

        return StudioMessage::query()->create([
            'studio_conversation_id' => $conversation->id,
            'role' => StudioMessage::ASSISTANT,
            'kind' => StudioMessage::GENERATION,
            'design_request_id' => $request->id,
            'status' => 'done',
        ]);
    }

    /** Whether the member already has as many requests being made as allowed. */
    public function crowded(StudioConversation $conversation): bool
    {
        return $this->running($conversation) >= self::MAX_RUNNING;
    }

    private function running(StudioConversation $conversation): int
    {
        return DesignRequest::query()
            ->where('store_id', $conversation->store_id)
            ->where('user_id', $conversation->user_id)
            ->whereIn('status', ['pending', 'processing'])
            ->count();
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function look(StudioConversation $conversation, User $user, array $action): DesignRequest
    {
        // Only pictures of this conversation, and only those still on disk.
        $roles = collect($action['images'] ?? [])->pluck('role', 'id');
        $pictures = $conversation->pictures()->whereIn('id', $roles->keys())->get()
            ->filter(fn (DesignRequestImage $p) => Storage::disk('public')->exists($p->path))
            ->values();
        $hasBack = $pictures->contains(fn (DesignRequestImage $p) => $roles[$p->id] === 'sketch_back');
        $presentation = [
            'mode' => $action['mode'] ?? 'model',
            'face' => $action['face'] ?? 'cropped',
            'background' => $action['background'] ?? 'studio',
            'back_view' => $hasBack && ($action['back_view'] ?? false),
        ];

        $request = DB::transaction(function () use ($conversation, $user, $action, $pictures, $roles, $presentation) {
            $request = DesignRequest::query()->create([
                'store_id' => $conversation->store_id,
                'user_id' => $user->id,
                'type' => DesignRequest::LOOK,
                'title' => $conversation->title,
                'prompt' => $action['prompt'],
                'output_type' => match ($presentation['mode']) {
                    'mannequin' => 'mockup_white',
                    'flat' => 'product_photo',
                    default => 'mockup_model',
                },
                'aspect_ratio' => self::ASPECT_RATIO,
                'variants_count' => max(1, min(4, (int) ($action['variants'] ?? 1))),
                'presentation' => $presentation,
                'studio_conversation_id' => $conversation->id,
                'status' => 'pending',
            ]);

            // The request keeps its own rows over the same files, in the order
            // they are sent: front sketch, back sketch, fabrics, details.
            $order = array_keys(DesignRequestImage::ROLES);
            $pictures
                ->sortBy(fn (DesignRequestImage $p) => array_search($roles[$p->id], $order, true) * 100000 + $p->id)
                ->values()
                ->each(fn (DesignRequestImage $p, int $position) => DesignRequestImage::query()->create([
                    'store_id' => $conversation->store_id,
                    'user_id' => $user->id,
                    'design_request_id' => $request->id,
                    'role' => $roles[$p->id],
                    'position' => $position,
                    'path' => $p->path,
                    'width' => $p->width,
                    'height' => $p->height,
                    'original_name' => $p->original_name,
                ]));

            return $request;
        });

        GenerateDesigns::dispatch($request->id);
        Activity::log('design.requested', $request, ['type' => DesignRequest::LOOK, 'variants' => $request->variants_count, 'images' => $pictures->count(), 'via' => 'chat']);

        return $request;
    }

    /**
     * @param  array<string, mixed>  $action
     */
    private function refine(StudioConversation $conversation, User $user, array $action): DesignRequest
    {
        $design = $conversation->designs()->whereKey((int) ($action['design_id'] ?? 0))->first();
        if (! $design) {
            throw new ChatActionException(__('studio_chat.design_gone'));
        }

        $request = $this->edits->start($conversation->store, $user, $design, [$action['instruction']], ['studio_conversation_id' => $conversation->id]);
        if (! $request) {
            throw new ChatActionException(__('mojo.refine_source_missing'));
        }

        Activity::log('design.refined', $request, ['parent' => $design->id, 'via' => 'chat']);

        return $request;
    }
}
