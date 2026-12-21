<?php

namespace App\Http\Controllers\Store;

use App\Http\Controllers\Controller;
use App\Models\Design;
use App\Models\DesignRequest;
use App\Models\DesignRequestImage;
use App\Models\Store;
use App\Models\StudioConversation;
use App\Models\StudioMessage;
use App\Models\User;
use App\Services\Ai\Ai;
use App\Services\Studio\Chat\ChatActionException;
use App\Services\Studio\Chat\ChatActions;
use App\Services\Studio\Chat\ChatPresenter;
use App\Services\Studio\Chat\StudioTurn;
use App\Support\CurrentStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The design studio as a conversation: a member talks with the design
 * assistant, sends sketches and fabric photos, gets expert notes as
 * bubbles, and has the design photographed when it is ready.
 *
 * A conversation belongs to the member who started it. Nobody else opens
 * it, the store owner included: the store sees the designs a chat made
 * (they land in the library), never the chat.
 */
class StudioChatController extends Controller
{
    public const BODY_MAX = 2000;

    /** Messages a member may send in a day, across their conversations. */
    public const DAILY_TURNS = 200;

    public function __construct(private readonly CurrentStore $current) {}

    public function index(Request $request, Ai $ai): Response
    {
        return $this->page($request, $ai, null);
    }

    public function show(Request $request, Ai $ai, int $conversation): Response
    {
        return $this->page($request, $ai, $this->conversation($request, $conversation));
    }

    private function page(Request $request, Ai $ai, ?StudioConversation $conversation): Response
    {
        $store = $this->current->require();
        $user = $request->user();

        return Inertia::render('store/studio/chat', [
            // Closures: a poll asks only for what changes.
            'conversations' => fn () => ChatPresenter::conversations($store, $user),
            'conversation' => fn () => $conversation?->present(),
            'thread' => fn () => $conversation ? ChatPresenter::thread($conversation) : [],
            'chat' => [
                'limits' => ['total' => DesignRequestImage::MAX_TOTAL, 'roles' => DesignRequestImage::ROLES],
                'budgetExceeded' => $store->aiBudgetExceeded(),
                'live' => $ai->isLive(),
                'advice' => (bool) config('mojo.chat_advice'),
                'bodyMax' => self::BODY_MAX,
                'userName' => $user->name,
                // A description handed over from another page, e.g. "design like this".
                'prefill' => $request->string('prompt')->limit(500)->toString() ?: null,
            ],
            // Asked for when the "my designs" tab opens.
            'myDesigns' => Inertia::optional(fn () => ChatPresenter::myDesigns($store, $user)),
        ]);
    }

    /**
     * The member's message, answered before the response returns: the
     * assistant's reply is one bounded model call, so there is nothing to
     * poll for but the pictures.
     */
    public function send(Request $request, StudioTurn $turn): JsonResponse
    {
        $store = $this->current->require();
        $user = $request->user();
        $roles = array_keys(DesignRequestImage::ROLES);

        $data = $request->validate([
            'conversation_id' => ['nullable', 'integer'],
            'client_id' => ['required', 'string', 'max:40'],
            'body' => ['required_without:images', 'nullable', 'string', 'max:'.self::BODY_MAX],
            'images' => ['sometimes', 'array', 'max:'.DesignRequestImage::MAX_TOTAL],
            'images.*.id' => ['required', 'integer', 'distinct'],
            'images.*.role' => ['required', 'string', Rule::in($roles)],
            'design_id' => ['nullable', 'integer'],
        ]);
        $images = $data['images'] ?? [];

        // The same message sent twice (a retry on a weak network) is one turn.
        $sent = StudioMessage::query()
            ->where('client_id', $data['client_id'])
            ->where('role', StudioMessage::USER)
            ->whereIn('studio_conversation_id', StudioConversation::query()->of($store, $user)->select('id'))
            ->first();
        if ($sent) {
            return $this->turn($sent->conversation, $sent);
        }

        if ($store->aiBudgetExceeded()) {
            throw ValidationException::withMessages(['budget' => __('mojo.look_budget')]);
        }
        if ($this->sentToday($store, $user) >= self::DAILY_TURNS) {
            return response()->json(['message' => __('studio_chat.daily_limit')], 429);
        }

        foreach (array_count_values(array_column($images, 'role')) as $role => $count) {
            if ($count > DesignRequestImage::ROLES[$role]) {
                throw ValidationException::withMessages(['images' => __('mojo.look_limit')]);
            }
        }
        // Only this member's own pictures, uploaded here and not yet sent.
        $staged = DesignRequestImage::query()
            ->where('store_id', $store->id)
            ->where('user_id', $user->id)
            ->whereNull('design_request_id')
            ->whereNull('studio_message_id')
            ->whereIn('id', array_column($images, 'id'))
            ->get()
            ->keyBy('id');
        if ($staged->count() !== count($images)) {
            throw ValidationException::withMessages(['images' => __('mojo.look_images_missing')]);
        }
        if (! empty($data['design_id']) && ! Design::query()->where('store_id', $store->id)->whereKey($data['design_id'])->exists()) {
            throw ValidationException::withMessages(['design_id' => __('studio_chat.design_gone')]);
        }

        $body = trim((string) ($data['body'] ?? ''));
        $conversation = empty($data['conversation_id'])
            ? StudioConversation::query()->create([
                'store_id' => $store->id,
                'user_id' => $user->id,
                // Until the assistant names the design.
                'title' => $body !== '' ? Str::limit($body, 48) : null,
                'last_message_at' => now(),
            ])
            : $this->conversation($request, (int) $data['conversation_id']);

        if (! $conversation->takeTurn()) {
            return response()->json(['message' => __('studio_chat.turn_running')], 409);
        }

        try {
            [$ask, $reply] = DB::transaction(function () use ($conversation, $data, $body, $images, $staged, $roles) {
                $ask = StudioMessage::query()->create([
                    'studio_conversation_id' => $conversation->id,
                    'role' => StudioMessage::USER,
                    'kind' => StudioMessage::TEXT,
                    'body' => $body,
                    'client_id' => $data['client_id'],
                    'design_id' => $data['design_id'] ?? null,
                    'status' => 'done',
                ]);

                // Kept in role order (front sketch, back sketch, fabrics, details), then as added.
                $ordered = collect($images)->sortBy(fn (array $image, int $i) => array_search($image['role'], $roles, true) * 10 + $i)->values();
                foreach ($ordered as $position => $image) {
                    $staged[$image['id']]->update(['studio_message_id' => $ask->id, 'role' => $image['role'], 'position' => $position]);
                }

                $reply = StudioMessage::query()->create([
                    'studio_conversation_id' => $conversation->id,
                    'role' => StudioMessage::ASSISTANT,
                    'kind' => StudioMessage::TEXT,
                    'status' => 'pending',
                ]);
                $conversation->update(['last_message_at' => now()]);

                return [$ask, $reply];
            });

            $this->unhurried();
            $turn->answer($conversation, $user, $ask, $reply);
        } finally {
            $conversation->endTurn();
        }

        return $this->turn($conversation, $ask);
    }

    /**
     * Ask again for a reply that failed, or whose request died. Only the
     * last reply of a conversation can be asked again.
     */
    public function retry(Request $request, StudioTurn $turn, int $conversation, int $message): JsonResponse
    {
        $store = $this->current->require();
        $conversation = $this->conversation($request, $conversation);

        $reply = $conversation->messages()->where('role', StudioMessage::ASSISTANT)->where('kind', StudioMessage::TEXT)
            ->where('id', '>=', $message)->first();
        abort_unless($reply && ($reply->status === 'failed' || $reply->lost()), 404);
        abort_unless($conversation->messages()->where('kind', StudioMessage::TEXT)->max('id') === $reply->id, 404);
        $ask = $conversation->messages()->where('role', StudioMessage::USER)->where('id', '<', $reply->id)->reorder()->orderByDesc('id')->first();
        abort_unless($ask, 404);

        if ($store->aiBudgetExceeded()) {
            throw ValidationException::withMessages(['budget' => __('mojo.look_budget')]);
        }
        if (! $conversation->takeTurn()) {
            return response()->json(['message' => __('studio_chat.turn_running')], 409);
        }

        try {
            $reply->update(['status' => 'pending', 'error' => null]);
            $this->unhurried();
            $turn->answer($conversation, $request->user(), $ask, $reply);
        } finally {
            $conversation->endTurn();
        }

        return $this->turn($conversation, $ask);
    }

    /**
     * The designer's tap on a picture the assistant proposed, with the
     * choices made on the card.
     */
    public function confirm(Request $request, ChatActions $actions, int $conversation, int $message): JsonResponse
    {
        $conversation = $this->conversation($request, $conversation);
        $reply = $conversation->messages()->where('role', StudioMessage::ASSISTANT)->where('kind', StudioMessage::TEXT)->findOrFail($message);

        $choices = $request->validate([
            'variants' => ['sometimes', 'integer', 'min:1', 'max:4'],
            'mode' => ['sometimes', Rule::in(['model', 'mannequin', 'flat'])],
            'face' => ['sometimes', Rule::in(['cropped', 'shown', 'hijab'])],
            'background' => ['sometimes', Rule::in(['studio', 'white', 'majlis', 'outdoor'])],
            'back_view' => ['sometimes', 'boolean'],
        ]);

        try {
            $generation = $actions->start($conversation, $request->user(), $reply, $choices);
        } catch (ChatActionException $e) {
            throw ValidationException::withMessages(['action' => $e->getMessage()]);
        }

        return response()->json(['messages' => ChatPresenter::messages(collect([$reply->refresh(), $generation]))]);
    }

    public function update(Request $request, int $conversation): JsonResponse
    {
        $conversation = $this->conversation($request, $conversation);

        $data = $request->validate([
            'title' => ['sometimes', 'required', 'string', 'max:120'],
            'pinned' => ['sometimes', 'boolean'],
        ]);

        $conversation->update([
            // A name the member chose is theirs: the assistant no longer renames it.
            ...(isset($data['title']) ? ['title' => trim($data['title']), 'title_locked' => true] : []),
            ...(array_key_exists('pinned', $data) ? ['pinned_at' => $data['pinned'] ? ($conversation->pinned_at ?? now()) : null] : []),
        ]);

        return response()->json(['conversation' => $conversation->present()]);
    }

    /**
     * Delete a conversation and its pictures. The designs it made stay in
     * the library, with the pictures they were made from.
     */
    public function destroy(Request $request, int $conversation): HttpResponse
    {
        $conversation = $this->conversation($request, $conversation);

        $pictures = $conversation->pictures()->get();
        // A file a request still shows (its own row over the same path) is kept.
        $kept = DesignRequestImage::query()->whereNotNull('design_request_id')
            ->whereIn('path', $pictures->pluck('path'))->pluck('path')->flip();

        DB::transaction(function () use ($conversation, $pictures): void {
            DesignRequestImage::query()->whereKey($pictures->modelKeys())->delete();
            DesignRequest::query()->where('studio_conversation_id', $conversation->id)->update(['studio_conversation_id' => null]);
            $conversation->messages()->reorder()->delete();
            $conversation->delete();
        });

        Storage::disk('public')->delete($pictures->pluck('path')->reject(fn (string $path) => $kept->has($path))->values()->all());

        return response()->noContent();
    }

    /**
     * The member's own conversation in this store, or a 404: a chat is
     * never opened by anyone else.
     */
    private function conversation(Request $request, int $id): StudioConversation
    {
        return StudioConversation::query()->of($this->current->require(), $request->user())->findOrFail($id);
    }

    /**
     * A turn as the page receives it: the member's message and everything
     * after it.
     */
    private function turn(StudioConversation $conversation, StudioMessage $ask): JsonResponse
    {
        return response()->json([
            'conversation' => $conversation->refresh()->present(),
            'messages' => ChatPresenter::messages($conversation->messages()->where('id', '>=', $ask->id)->get()),
        ]);
    }

    private function sentToday(Store $store, User $user): int
    {
        return StudioMessage::query()
            ->where('role', StudioMessage::USER)
            ->where('created_at', '>=', now()->startOfDay())
            ->whereIn('studio_conversation_id', StudioConversation::query()->of($store, $user)->select('id'))
            ->count();
    }

    /**
     * The reply is finished and saved even if the member closes the page
     * while the model is still answering.
     */
    private function unhurried(): void
    {
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(StudioTurn::TIMEOUT * 2 + 30);
        }
    }
}
