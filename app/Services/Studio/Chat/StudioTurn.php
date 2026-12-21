<?php

namespace App\Services\Studio\Chat;

use App\Models\Design;
use App\Models\DesignRequestImage;
use App\Models\StudioConversation;
use App\Models\StudioMessage;
use App\Models\User;
use App\Services\Ai\Ai;
use App\Services\Ai\AiException;
use App\Support\InlineImage;
use App\Support\StoreAccess;
use Illuminate\Support\Collection;
use Throwable;

/**
 * One turn of a studio chat: the designer's message answered by the
 * assistant in a single model call that returns the reply, its bubbles,
 * the brief so far and what to do next. A failure never leaves the
 * conversation hanging: the reply is marked failed and can be asked again.
 */
class StudioTurn
{
    /** Earlier messages the model reads; the brief carries what is older. */
    public const HISTORY = 14;

    /** Seconds the model may take: the designer is waiting on the request. */
    public const TIMEOUT = 25;

    /** Long side of a picture as the model reads it. */
    public const PICTURE_SIDE = 1024;

    public function __construct(
        private readonly Ai $ai,
        private readonly ChatContext $context,
        private readonly AssistantPrompt $prompt,
        private readonly TurnCleaner $cleaner,
        private readonly ChatActions $actions,
        private readonly DemoScript $demo,
        private readonly StoreAccess $access,
        private readonly DirectPrompt $direct,
    ) {}

    /**
     * Fill the pending reply to the designer's message, and start the
     * picture when the assistant decided to and may.
     */
    public function answer(StudioConversation $conversation, User $user, StudioMessage $ask, StudioMessage $reply): void
    {
        // Without advice nothing is said back: what was written is made.
        $advice = (bool) config('mojo.chat_advice');

        try {
            $store = $conversation->store;
            // The store's own sales are the owner's; staff get the market, the seasons and craft.
            // Shown to staff for now (store manager, 2026-11-29); MOJO_CHAT_STAFF_SALES=false hides it.
            $sales = config('mojo.chat_staff_sales') || ! $this->access->isStaffIn($store, $user);
            $facts = $advice ? $this->context->facts($store, $sales) : [];
            $pictures = $conversation->pictures()->get(['id', 'role', 'path', 'studio_message_id']);
            $designs = $conversation->designs()->get(['id', 'title', 'view', 'image_path']);
            $listed = $pictures->map(fn (DesignRequestImage $p) => ['id' => $p->id, 'role' => $p->role])->all();
            $sent = $pictures->where('studio_message_id', $ask->id)->map(fn (DesignRequestImage $p) => ['id' => $p->id, 'role' => $p->role])->values()->all();

            $made = $designs->map(fn (Design $d) => ['id' => $d->id, 'title' => (string) $d->title, 'view' => (string) $d->view])->all();

            $result = $this->ai->chat(
                operation: 'studio_chat',
                store: $store,
                system: $advice ? $this->prompt->system($facts, $conversation, $listed, $made, $sales) : $this->direct->system($listed, $made),
                turns: $this->turns($conversation, $ask, $pictures, $designs),
                schema: $advice ? $this->prompt->schema() : $this->direct->schema(),
                demo: fn () => $advice
                    ? $this->demo->reply((string) $ask->body, $facts, $sent, $listed, $designs->modelKeys(), $conversation->brief)
                    : $this->direct->demo((string) $ask->body, $listed, $designs->modelKeys()),
                userId: $user->id,
                timeoutSeconds: self::TIMEOUT,
                meta: ['conversation' => $conversation->id],
            );

            $first = $conversation->messages()->where('role', StudioMessage::USER)->where('id', '<', $ask->id)->doesntExist();
            $turn = $this->cleaner->clean($advice ? $result->data : $this->direct->turn($result->data, $ask, $sent, $first), $facts, $pictures->pluck('role', 'id')->all(), $designs->modelKeys(), $conversation->brief, $sales);
        } catch (Throwable $e) {
            if (! $e instanceof AiException) {
                report($e);
            }
            $reply->update(['status' => 'failed', 'error' => $conversation->store->aiBudgetExceeded() ? 'budget' : 'failed']);

            return;
        }

        $action = $turn['action'];
        $makes = in_array($action['type'], ['generate', 'refine'], true);
        $starts = $makes && ($advice ? $this->actions->mayStart($conversation, $action) : ! $this->actions->crowded($conversation));
        if (! $advice) {
            $turn['reply'] = $makes ? '' : __('studio_chat.describe_it');
        }
        $say = fn (string $note) => trim($turn['reply']."\n\n".$note);

        $reply->update([
            'body' => $turn['reply'] ?: null,
            'payload' => [
                'bubbles' => $turn['bubbles'],
                'quick_replies' => $turn['quick_replies'],
                // Shown under the reply only when this turn changed it.
                'brief' => $turn['brief'] !== $conversation->brief ? $turn['brief'] : null,
                'action' => $action,
                'seen' => $turn['seen'],
            ],
            'status' => 'done',
            'error' => null,
        ]);

        // The first replies name the design; after that the name stays put.
        $replies = $conversation->messages()->where('role', StudioMessage::ASSISTANT)->where('kind', StudioMessage::TEXT)->where('status', 'done')->count();
        $conversation->update([
            'brief' => $turn['brief'],
            'last_message_at' => now(),
            ...(! $conversation->title_locked && $turn['title'] && $replies <= 2 ? ['title' => $turn['title']] : []),
        ]);

        if (! $starts && $makes && $this->actions->crowded($conversation)) {
            // It did not begin, and the designer is told why.
            $reply->update(['body' => $say(__('studio_chat.generating_limit'))]);
        }

        if ($starts) {
            try {
                $this->actions->start($conversation, $user, $reply);
            } catch (ChatActionException $e) {
                // Said in the reply itself, where the designer is looking.
                $reply->update(['body' => $say($e->getMessage())]);
            } catch (Throwable $e) {
                report($e);
                $reply->update(['body' => $say(__('studio_chat.action_failed'))]);
            }
        }
    }

    /**
     * The conversation as the model reads it: the last messages in order,
     * each side's consecutive messages joined, beginning with the designer.
     * Pictures of earlier turns are named, not shown; this turn's are shown.
     *
     * @param  Collection<int, DesignRequestImage>  $pictures
     * @param  Collection<int, Design>  $designs
     * @return list<array{role: string, text: string, images?: list<array{mime: string, data: string, label?: string}>}>
     */
    private function turns(StudioConversation $conversation, StudioMessage $ask, Collection $pictures, Collection $designs): array
    {
        $messages = $conversation->messages()
            ->where('id', '<=', $ask->id)
            ->where('status', 'done')
            ->reorder()->orderByDesc('id')->limit(self::HISTORY)
            ->with('request.designs:id,design_request_id')
            ->get()->reverse()->values();

        $turns = [];
        foreach ($messages as $message) {
            $role = $message->role === StudioMessage::USER ? 'user' : 'assistant';
            $text = $this->line($message, $pictures->where('studio_message_id', $message->id));
            if ($text === '') {
                continue;
            }
            $last = count($turns) - 1;
            if ($last >= 0 && $turns[$last]['role'] === $role) {
                $turns[$last]['text'] .= "\n".$text;
            } elseif ($turns !== [] || $role === 'user') {
                $turns[] = ['role' => $role, 'text' => $text];
            }
        }

        // What the designer sent now is seen, not only named.
        $shown = [];
        foreach ($pictures->where('studio_message_id', $ask->id) as $picture) {
            if ($image = InlineImage::fromDisk($picture->path, self::PICTURE_SIDE)) {
                $shown[] = [...$image, 'label' => "Picture {$picture->id}, guessed by the upload as {$picture->role}:"];
            }
        }
        if ($ask->design_id && ($design = $designs->firstWhere('id', $ask->design_id)) && ($image = InlineImage::fromDisk($design->image_path, self::PICTURE_SIDE))) {
            $shown[] = [...$image, 'label' => "Design {$design->id}, the photograph the designer is asking about:"];
        }

        $last = count($turns) - 1;
        if ($last < 0 || $turns[$last]['role'] !== 'user') {
            $turns[] = ['role' => 'user', 'text' => (string) $ask->body];
            $last++;
        }
        if ($shown !== []) {
            $turns[$last]['images'] = array_slice($shown, 0, Ai::MAX_REFERENCES);
        }

        return $turns;
    }

    /**
     * One message as a line of the history, with the studio's notes on
     * what was sent, seen and made.
     *
     * @param  Collection<int, DesignRequestImage>  $pictures  the pictures sent with it
     */
    private function line(StudioMessage $message, Collection $pictures): string
    {
        if ($message->kind === StudioMessage::GENERATION) {
            $ids = $message->request?->designs->modelKeys() ?? [];

            return match (true) {
                $message->request === null => '',
                $ids !== [] => '(studio note: the photograph was made: design '.implode(', ', $ids).')',
                $message->request->status === 'failed' => '(studio note: the photograph could not be made)',
                default => '(studio note: the photograph is being made)',
            };
        }

        $notes = [];
        if ($message->role === StudioMessage::USER) {
            foreach ($pictures as $picture) {
                $notes[] = "(studio note: sent picture {$picture->id} as {$picture->role})";
            }
            if ($message->design_id) {
                $notes[] = "(studio note: about design {$message->design_id})";
            }
        } else {
            $payload = $message->payload ?? [];
            if (filled($payload['seen'] ?? null)) {
                $notes[] = '(studio note: what you saw in the pictures: '.$payload['seen'].')';
            }
            if ($titles = array_column($payload['bubbles'] ?? [], 'title')) {
                $notes[] = '(studio note: notes you already gave: '.implode(' · ', $titles).')';
            }
            $action = $payload['action'] ?? [];
            if (in_array($action['type'] ?? null, ['propose', 'generate', 'refine'], true) && ! ($action['executed'] ?? false)) {
                $notes[] = '(studio note: you offered to make the picture; the designer has not confirmed)';
            }
        }

        return trim(trim((string) $message->body)."\n".implode("\n", $notes));
    }
}
