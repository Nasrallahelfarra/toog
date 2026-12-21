<?php

namespace Tests\Feature;

use App\Actions\Stores\CreateStore;
use App\Jobs\GenerateDesigns;
use App\Models\AiUsage;
use App\Models\Design;
use App\Models\DesignRequest;
use App\Models\DesignRequestImage;
use App\Models\ProductSale;
use App\Models\Store;
use App\Models\StudioConversation;
use App\Models\StudioMessage;
use App\Models\User;
use App\Services\Ai\Ai;
use App\Services\Designer\DesignerInsights;
use App\Services\Studio\Chat\ChatContext;
use App\Support\StoreAccess;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The studio as a conversation: a member talks with the design assistant,
 * which answers with notes, keeps the brief and starts the picture. Each
 * member's chats are their own.
 */
class StudioChatTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $owner;

    private User $sara;

    protected function setUp(): void
    {
        parent::setUp();
        config(['inertia.ssr.enabled' => false, 'mojo.ai.provider' => 'fake']);
        Storage::fake('public');
        Queue::fake();
        $this->owner = User::factory()->create();
        $this->store = app(CreateStore::class)->handle($this->owner, ['name' => 'Store']);
        $this->sara = $this->staff(['studio'], 'Sara');
    }

    /**
     * @param  list<string>  $permissions
     */
    private function staff(array $permissions, string $name): User
    {
        $member = User::factory()->create(['name' => $name]);
        $this->store->members()->attach($member->id, ['role' => Store::ROLE_STAFF, 'permissions' => json_encode($permissions)]);

        return $member;
    }

    /**
     * @return array{id: int, role: string}
     */
    private function upload(string $role, ?User $as = null): array
    {
        $image = imagecreatetruecolor(40, 60);
        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();

        $response = $this->actingAs($as ?? $this->sara)->post('/store/studio/uploads', [
            'file' => UploadedFile::fake()->createWithContent('photo.png', $png),
            'role' => $role,
        ], ['Accept' => 'application/json'])->assertOk();

        return ['id' => $response->json('id'), 'role' => $role];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function say(string $body, array $payload = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->sara)->postJson('/store/studio/chat/messages', [
            'client_id' => (string) str()->uuid(), 'body' => $body, 'images' => [], ...$payload,
        ]);
    }

    /**
     * Connect a model that answers every turn with the given answers, in order (the last one repeats).
     *
     * @param  list<array<string, mixed>|int>  $answers  an answer, or an HTTP status to fail with
     * @param  list<array<string, mixed>>  $seen  the requests made, by reference
     */
    private function model(array $answers, array &$seen = []): void
    {
        config(['mojo.ai.provider' => 'gemini', 'mojo.ai.gemini.api_key' => 'test-key', 'mojo.ai.gemini.text_model' => 'test-text', 'mojo.ai.gemini.image_model' => 'test-image']);
        // The service keeps the provider it first resolved (the demo one, when a turn already ran).
        $this->app->forgetInstance(Ai::class);

        Http::fake(function ($http) use (&$answers, &$seen) {
            $seen[] = $http->data();
            $answer = count($answers) > 1 ? array_shift($answers) : $answers[0];
            if (is_int($answer)) {
                return Http::response(['error' => ['message' => 'bad request']], $answer);
            }

            return Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(self::answer($answer))]]]]],
                'usageMetadata' => ['promptTokenCount' => 100, 'candidatesTokenCount' => 50],
            ]);
        });
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function answer(array $overrides = []): array
    {
        return [
            'reply' => 'القصّة موفقة؛ أقترح كمًّا أطول.',
            'seen' => '',
            'bubbles' => [],
            'quick_replies' => [],
            'brief' => ['garment' => 'فستان سهرة', 'fabric' => '', 'colors' => '', 'cut' => '', 'occasion' => '', 'notes' => ''],
            'title' => 'فستان سهرة',
            ...$overrides,
            'action' => ['type' => 'none', 'prompt' => '', 'images' => [], 'mode' => 'model', 'face' => 'cropped', 'background' => 'studio',
                'back_view' => false, 'variants' => 1, 'design_id' => 0, 'instruction' => '', ...($overrides['action'] ?? [])],
        ];
    }

    public function test_a_message_is_answered_and_both_sides_are_kept(): void
    {
        $response = $this->say('أريد تصميم فستان سهرة بأكمام منفوخة')->assertOk();

        $response->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.0.role', 'user')
            ->assertJsonPath('messages.0.body', 'أريد تصميم فستان سهرة بأكمام منفوخة')
            ->assertJsonPath('messages.1.role', 'assistant')
            ->assertJsonPath('messages.1.status', 'done')
            ->assertJsonPath('messages.1.action.type', 'ask')
            ->assertJsonPath('messages.1.bubbles.0.kind', 'cut')
            ->assertJsonPath('messages.1.bubbles.0.source', 'craft')
            ->assertJsonPath('conversation.turn_pending', false)
            ->assertJsonPath('conversation.brief.garment', 'فستان');

        $conversation = StudioConversation::query()->sole();
        $this->assertSame([$this->store->id, $this->sara->id], [$conversation->store_id, $conversation->user_id]);
        $this->assertSame(2, $conversation->messages()->count());
        $this->assertNull($conversation->turn_started_at, 'the turn is over');
        $this->assertSame(1, AiUsage::query()->where('operation', 'studio_chat')->where('user_id', $this->sara->id)->count());

        // The page lists it, with the thread in order.
        $this->actingAs($this->sara)->get("/store/studio/chat/{$conversation->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('store/studio/chat')
                ->has('conversations', 1)
                ->where('conversation.id', $conversation->id)
                ->has('thread', 2)
                ->where('thread.0.role', 'user')
                ->where('chat.bodyMax', 2000)
                ->where('chat.live', false));
    }

    public function test_a_conversation_is_opened_by_its_member_alone(): void
    {
        $id = $this->say('فستان للعيد')->assertOk()->json('conversation.id');
        $reply = StudioMessage::query()->where('role', 'assistant')->sole();
        $noura = $this->staff(['studio', 'team', 'team_report'], 'Noura');

        // Not another member, not a member who manages the team, not the owner.
        foreach ([$noura, $this->owner] as $other) {
            $this->actingAs($other)->get("/store/studio/chat/{$id}")->assertNotFound();
            $this->say('وأنا؟', ['conversation_id' => $id], $other)->assertNotFound();
            $this->actingAs($other)->postJson("/store/studio/chat/{$id}/messages/{$reply->id}/confirm")->assertNotFound();
            $this->actingAs($other)->postJson("/store/studio/chat/{$id}/messages/{$reply->id}/retry")->assertNotFound();
            $this->actingAs($other)->patchJson("/store/studio/chat/{$id}", ['title' => 'x'])->assertNotFound();
            $this->actingAs($other)->deleteJson("/store/studio/chat/{$id}")->assertNotFound();
            $this->actingAs($other)->get('/store/studio/chat')->assertOk()
                ->assertInertia(fn (Assert $page) => $page->has('conversations', 0)->where('conversation', null)->has('thread', 0));
        }

        $this->assertSame(2, StudioMessage::query()->count(), 'nothing was added by the others');

        // A member without the studio does not reach the chat at all.
        $huda = $this->staff(['library'], 'Huda');
        $this->actingAs($huda)->get('/store/studio/chat')->assertRedirect('/store/library');
        $this->say('فستان', [], $huda)->assertForbidden();
    }

    public function test_pictures_sent_with_a_request_start_the_look(): void
    {
        $sketch = $this->upload('sketch_front');
        $fabric = $this->upload('fabric');

        $response = $this->say('ابغى هذا الموديل على هذه الخامة', ['images' => [$fabric, $sketch]])->assertOk();

        $response->assertJsonCount(3, 'messages')
            ->assertJsonCount(2, 'messages.0.images')
            ->assertJsonPath('messages.0.images.0.role', 'sketch_front')
            ->assertJsonPath('messages.1.action.type', 'generate')
            ->assertJsonPath('messages.1.action.executed', true)
            ->assertJsonPath('messages.2.kind', 'generation')
            ->assertJsonPath('messages.2.request.type', 'look')
            ->assertJsonPath('messages.2.request.status', 'pending')
            ->assertJsonPath('messages.2.request.slots', 1)
            ->assertJsonCount(2, 'messages.2.request.images');

        $conversation = StudioConversation::query()->sole();
        $request = DesignRequest::query()->sole();
        $this->assertSame(DesignRequest::LOOK, $request->type);
        $this->assertSame($conversation->id, $request->studio_conversation_id);
        $this->assertSame($this->sara->id, $request->user_id);
        $this->assertSame(['mode' => 'model', 'face' => 'cropped', 'background' => 'studio', 'back_view' => false], $request->presentation);
        $this->assertSame(['sketch_front', 'fabric'], $request->images->pluck('role')->all());
        Queue::assertPushed(GenerateDesigns::class, 1);

        // The pictures now belong to the message; the request has its own rows over the same files.
        $message = StudioMessage::query()->where('role', 'user')->sole();
        $this->assertSame(2, DesignRequestImage::query()->where('studio_message_id', $message->id)->whereNull('design_request_id')->count());
        $this->assertSame(
            DesignRequestImage::query()->where('studio_message_id', $message->id)->orderBy('position')->pluck('path')->all(),
            $request->images->pluck('path')->all(),
        );

        // Sent pictures cannot be sent again or taken out.
        $this->say('ومرة أخرى', ['conversation_id' => $conversation->id, 'images' => [$fabric]])->assertJsonValidationErrors('images');
        $this->actingAs($this->sara)->deleteJson("/store/studio/uploads/{$fabric['id']}")->assertNotFound();
    }

    public function test_a_proposed_look_waits_for_the_designers_tap(): void
    {
        $id = $this->say('فستان سهرة مخمل')->assertOk()->json('conversation.id');
        $response = $this->say('للأعراس، بأكمام طويلة', ['conversation_id' => $id])->assertOk();

        $response->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.1.action.type', 'propose')
            ->assertJsonPath('messages.1.action.executed', false)
            ->assertJsonPath('messages.1.action.summary.variants', 1);
        $this->assertSame(0, DesignRequest::query()->count());
        Queue::assertNothingPushed();

        $reply = $response->json('messages.1.id');
        $confirmed = $this->actingAs($this->sara)->postJson("/store/studio/chat/{$id}/messages/{$reply}/confirm", ['variants' => 2, 'mode' => 'mannequin'])->assertOk();

        $confirmed->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.0.id', $reply)
            ->assertJsonPath('messages.0.action.executed', true)
            ->assertJsonPath('messages.0.action.summary.mode', 'mannequin')
            ->assertJsonPath('messages.1.kind', 'generation')
            ->assertJsonPath('messages.1.request.slots', 2);
        $request = DesignRequest::query()->sole();
        $this->assertSame([2, 'mockup_white', $id], [$request->variants_count, $request->output_type, $request->studio_conversation_id]);
        Queue::assertPushed(GenerateDesigns::class, 1);

        // One tap, one request.
        $this->actingAs($this->sara)->postJson("/store/studio/chat/{$id}/messages/{$reply}/confirm")->assertJsonValidationErrors('action');
        $this->assertSame(1, DesignRequest::query()->count());
    }

    public function test_the_versions_asked_for_in_words_start_by_themselves(): void
    {
        $this->model([['action' => ['type' => 'generate', 'prompt' => 'فستان سهرة مخمل أسود بأكمام طويلة', 'variants' => 4, 'mode' => 'mannequin']]]);

        $this->say('ولّد لي أربعة خيارات بدون عارضة')->assertOk()
            ->assertJsonCount(3, 'messages')
            ->assertJsonPath('messages.1.action.executed', true)
            ->assertJsonPath('messages.2.request.slots', 4)
            ->assertJsonPath('messages.2.request.presentation.mode', 'mannequin');
        Queue::assertPushed(GenerateDesigns::class, 1);
    }

    public function test_a_third_request_says_it_waits_for_the_two_being_made(): void
    {
        $this->model([['reply' => 'بدأت.', 'action' => ['type' => 'generate', 'prompt' => 'فستان سهرة مخمل']]]);
        foreach ([1, 2] as $i) {
            $this->say("ابغى فستان {$i}")->assertOk()->assertJsonPath('messages.1.action.executed', true)->assertJsonPath('messages.1.body', 'بدأت.');
        }

        $this->say('ابغى فستان 3')->assertOk()
            ->assertJsonPath('messages.1.action.executed', false)
            ->assertJsonPath('messages.1.body', "بدأت.\n\n".__('studio_chat.generating_limit'));
    }

    public function test_a_larger_batch_is_offered_not_started(): void
    {
        // Four versions, each with its back: eight pictures wait for a tap.
        $back = $this->upload('sketch_back');
        $this->model([['action' => ['type' => 'generate', 'prompt' => 'فستان سهرة مخمل', 'variants' => 4, 'back_view' => true, 'images' => ["{$back['id']}:sketch_back"]]]]);

        $this->say('ولّد أربع نسخ مع الخلف', ['images' => [$back]])->assertOk()
            ->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.1.action.type', 'propose')
            ->assertJsonPath('messages.1.action.executed', false)
            ->assertJsonPath('messages.1.action.summary.variants', 4);

        $this->assertSame(0, DesignRequest::query()->count());
    }

    public function test_the_assistant_edits_only_a_design_of_the_conversation(): void
    {
        $sketch = $this->upload('sketch_front');
        $id = $this->say('نفّذ هذا التصميم', ['images' => [$sketch]])->assertOk()->json('conversation.id');
        $look = DesignRequest::query()->sole();
        $look->update(['status' => 'completed']);
        Storage::disk('public')->put('designs/a.png', 'image');
        $design = Design::query()->create(['store_id' => $this->store->id, 'design_request_id' => $look->id, 'user_id' => $this->sara->id, 'variant' => 0, 'view' => 'front',
            'title' => 'فستان · 1', 'image_path' => 'designs/a.png', 'output_type' => 'mockup_model', 'aspect_ratio' => '3:4', 'status' => 'draft']);
        // Another member's design, never brought into this chat.
        Storage::disk('public')->put('designs/b.png', 'image');
        $other = Design::query()->create(['store_id' => $this->store->id, 'user_id' => $this->owner->id, 'variant' => 0, 'view' => 'front',
            'title' => 'آخر', 'image_path' => 'designs/b.png', 'output_type' => 'mockup_model', 'aspect_ratio' => '3:4', 'status' => 'draft']);

        $seen = [];
        $this->model([['action' => ['type' => 'refine', 'design_id' => $other->id, 'instruction' => 'Lengthen the sleeves to the wrist; keep everything else unchanged']]], $seen);

        $this->say('طوّل الأكمام', ['conversation_id' => $id])->assertOk()
            ->assertJsonCount(3, 'messages')
            ->assertJsonPath('messages.1.action.type', 'refine')
            ->assertJsonPath('messages.1.action.executed', true)
            ->assertJsonPath('messages.2.request.type', 'refinement')
            ->assertJsonPath('messages.2.request.parent.id', $design->id);

        $edit = DesignRequest::query()->where('type', DesignRequest::REFINEMENT)->sole();
        $this->assertSame([$design->id, $id], [$edit->parent_design_id, $edit->studio_conversation_id]);
        $this->assertStringContainsString('Lengthen the sleeves', $edit->prompt);

        // The model was told which designs exist, and that the look was made.
        $this->assertStringContainsString("{$design->id} «فستان · 1»", $seen[0]['systemInstruction']['parts'][0]['text']);
        $this->assertStringNotContainsString('«آخر»', $seen[0]['systemInstruction']['parts'][0]['text']);
        $history = collect($seen[0]['contents'])->flatMap(fn ($turn) => collect($turn['parts'])->pluck('text'))->filter()->implode("\n");
        $this->assertStringContainsString("(studio note: sent picture {$sketch['id']} as sketch_front)", $history);
        $this->assertStringContainsString("(studio note: the photograph was made: design {$design->id})", $history);
    }

    /**
     * Connect a model that sorts requests for the studio without an assistant.
     *
     * @param  list<array<string, mixed>>  $answers
     * @param  list<array<string, mixed>>  $seen
     */
    private function sorter(array $answers, array &$seen = []): void
    {
        config(['mojo.chat_advice' => false, 'mojo.ai.provider' => 'gemini', 'mojo.ai.gemini.api_key' => 'test-key', 'mojo.ai.gemini.text_model' => 'test-text']);
        $this->app->forgetInstance(Ai::class);
        Http::fake(function ($http) use (&$answers, &$seen) {
            $seen[] = $http->data();
            $answer = ['type' => 'none', 'prompt' => '', 'images' => [], 'mode' => 'model', 'face' => 'cropped', 'background' => 'studio', 'back_view' => false,
                'variants' => 1, 'design_id' => 0, 'instruction' => '', 'seen' => '', 'title' => 'فستان', ...array_shift($answers)];

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode($answer)]]]]]]);
        });
    }

    public function test_without_advice_what_is_written_is_made_word_for_word_and_nothing_is_said(): void
    {
        $seen = [];
        $this->sorter([['type' => 'generate', 'prompt' => 'فستان مخمل كحلي فاخر بياقة دائرية وأكمام منفوخة',
            // Whatever else the model volunteers is not shown.
            'reply' => 'أقترح كمًّا أطول.', 'bubbles' => [['kind' => 'cut', 'title' => 'الكم', 'text' => 'أطول.', 'ref' => '', 'apply' => '']], 'quick_replies' => ['نعم']]], $seen);

        $response = $this->say('فستان مخمل كحلي بدون أكمام')->assertOk()
            ->assertJsonCount(3, 'messages')
            ->assertJsonPath('messages.1.body', null)
            ->assertJsonPath('messages.1.bubbles', [])
            ->assertJsonPath('messages.1.quick_replies', [])
            ->assertJsonPath('messages.1.brief', null)
            ->assertJsonPath('conversation.brief', null)
            ->assertJsonPath('messages.2.kind', 'generation');

        $this->assertSame('فستان مخمل كحلي بدون أكمام', DesignRequest::query()->sole()->prompt);
        Queue::assertPushed(GenerateDesigns::class, 1);
        $this->assertStringNotContainsString('STORE FACTS', $seen[0]['systemInstruction']['parts'][0]['text']);
        $this->actingAs($this->sara)->get('/store/studio/chat/'.$response->json('conversation.id'))
            ->assertInertia(fn (Assert $page) => $page->where('chat.advice', false));
    }

    public function test_without_advice_a_picture_is_always_made_and_eight_images_need_no_tap(): void
    {
        $sketch = $this->upload('sketch_front');
        $back = $this->upload('sketch_back');
        $this->sorter([['type' => 'none'], ['type' => 'generate', 'prompt' => 'أربع نسخ', 'variants' => 4, 'back_view' => true, 'images' => ["{$back['id']}:sketch_back"]]]);

        $id = $this->say('', ['images' => [$sketch]])->assertOk()->assertJsonCount(3, 'messages')->json('conversation.id');
        $this->assertSame(['sketch_front'], DesignRequest::query()->sole()->images->pluck('role')->all());

        $this->say('أربع نسخ مع الخلف', ['conversation_id' => $id, 'images' => [$back]])->assertOk()
            ->assertJsonPath('messages.1.action.executed', true)
            ->assertJsonPath('messages.2.request.slots', 8);
    }

    public function test_without_advice_a_change_edits_the_design_it_is_about(): void
    {
        Storage::disk('public')->put('designs/a.png', 'image');
        [$older, $newer] = collect([1, 2])->map(fn (int $n) => Design::query()->create(['store_id' => $this->store->id, 'user_id' => $this->sara->id, 'variant' => 0, 'view' => 'front',
            'title' => "فستان {$n}", 'image_path' => 'designs/a.png', 'output_type' => 'mockup_model', 'aspect_ratio' => '3:4', 'status' => 'draft']))->all();
        $this->sorter([['type' => 'refine', 'design_id' => $newer->id, 'instruction' => 'Raise the collar; keep everything else unchanged']]);

        $this->say('ارفع الياقة', ['design_id' => $older->id])->assertOk()
            ->assertJsonPath('messages.1.body', null)
            ->assertJsonPath('messages.2.request.parent.id', $older->id);
    }

    public function test_without_advice_a_message_with_no_piece_asks_for_a_description(): void
    {
        $this->sorter([['type' => 'none', 'prompt' => 'x']]);

        $this->say('السلام عليكم')->assertOk()->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.1.body', __('studio_chat.describe_it'));
        $this->assertSame(0, DesignRequest::query()->count());
    }

    public function test_a_failed_reply_is_kept_as_failed_and_can_be_asked_again(): void
    {
        $this->model([400, []]);

        $response = $this->say('أريد عباية يومية')->assertOk();
        $response->assertJsonPath('messages.1.status', 'failed')
            ->assertJsonPath('messages.1.error', __('studio_chat.turn_failed'))
            ->assertJsonPath('conversation.turn_pending', false);
        $id = $response->json('conversation.id');
        $reply = $response->json('messages.1.id');
        $this->assertNotNull(AiUsage::query()->where('operation', 'studio_chat')->sole()->error);

        $retried = $this->actingAs($this->sara)->postJson("/store/studio/chat/{$id}/messages/{$reply}/retry")->assertOk();
        $retried->assertJsonCount(2, 'messages')
            ->assertJsonPath('messages.1.id', $reply)
            ->assertJsonPath('messages.1.status', 'done')
            ->assertJsonPath('messages.1.body', 'القصّة موفقة؛ أقترح كمًّا أطول.');
        $this->assertSame(2, StudioMessage::query()->count(), 'the same reply was filled, not a new one');

        // A reply that arrived is not asked again.
        $this->actingAs($this->sara)->postJson("/store/studio/chat/{$id}/messages/{$reply}/retry")->assertNotFound();
    }

    public function test_a_reply_whose_request_died_reads_as_failed(): void
    {
        $id = $this->say('فستان')->assertOk()->json('conversation.id');
        $conversation = StudioConversation::query()->findOrFail($id);
        $ask = StudioMessage::query()->create(['studio_conversation_id' => $id, 'role' => 'user', 'kind' => 'text', 'body' => 'هل وصلت؟', 'status' => 'done']);
        $reply = StudioMessage::query()->create(['studio_conversation_id' => $id, 'role' => 'assistant', 'kind' => 'text', 'status' => 'pending']);
        $conversation->update(['turn_started_at' => now()]);

        // While the turn is being answered, a second message waits.
        $this->say('ومرة أخرى', ['conversation_id' => $id])->assertStatus(409);
        $this->actingAs($this->sara)->postJson("/store/studio/chat/{$id}/messages/{$reply->id}/retry")->assertNotFound();

        $this->travel(StudioConversation::TURN_SECONDS + 5)->seconds();

        $this->actingAs($this->sara)->get("/store/studio/chat/{$id}")
            ->assertInertia(fn (Assert $page) => $page->where('conversation.turn_pending', false)
                ->where('thread.3.status', 'failed')
                ->where('thread.3.error', __('studio_chat.turn_lost')));

        $this->actingAs($this->sara)->postJson("/store/studio/chat/{$id}/messages/{$reply->id}/retry")->assertOk()
            ->assertJsonPath('messages.0.id', $ask->id)
            ->assertJsonPath('messages.1.status', 'done');
    }

    public function test_nothing_is_asked_of_the_model_once_the_budget_is_spent(): void
    {
        $this->model([[]]);
        $this->store->update(['ai_monthly_budget' => 0]);

        $this->say('فستان')->assertJsonValidationErrors('budget');

        Http::assertNothingSent();
        $this->assertSame(0, StudioConversation::query()->count());
        $this->actingAs($this->sara)->get('/store/studio/chat')->assertInertia(fn (Assert $page) => $page->where('chat.budgetExceeded', true));
    }

    public function test_the_same_message_sent_twice_is_one_turn(): void
    {
        $payload = ['client_id' => 'c0ffee00-0000-4000-8000-000000000001', 'body' => 'جلابية رمضانية', 'images' => []];

        $first = $this->actingAs($this->sara)->postJson('/store/studio/chat/messages', $payload)->assertOk();
        $again = $this->actingAs($this->sara)->postJson('/store/studio/chat/messages', $payload)->assertOk();

        $this->assertSame($first->json('messages.*.id'), $again->json('messages.*.id'));
        $this->assertSame($first->json('conversation.id'), $again->json('conversation.id'));
        $this->assertSame(1, StudioConversation::query()->count());
        $this->assertSame(2, StudioMessage::query()->count());
        $this->assertSame(1, AiUsage::query()->where('operation', 'studio_chat')->count());
    }

    public function test_the_model_reads_the_store_in_words_never_in_figures(): void
    {
        $last = now()->startOfMonth()->subMonth();
        $product = $this->store->products()->create(['name' => 'Black crepe abaya', 'external_id' => 'p1', 'category' => 'عبايات', 'price' => 4321,
            'revenue' => 98765, 'stock' => 6543, 'features' => ['colors' => ['black'], 'pattern' => 'solid', 'material' => 'crepe', 'style' => 'modern']]);
        foreach ([0, 1, 2] as $i) {
            ProductSale::query()->create(['store_id' => $this->store->id, 'product_id' => $product->id,
                'period' => $last->copy()->subMonths($i), 'orders' => 771, 'units' => 772, 'revenue' => 773000]);
        }

        $seen = [];
        $this->model([['bubbles' => [
            ['kind' => 'market', 'title' => 'الأسود يبيع', 'text' => 'الأسود حاضر في أكثر قطع المتجر مبيعًا.', 'ref' => "P:{$product->id}", 'apply' => 'اجعل اللون أسود'],
            ['kind' => 'market', 'title' => 'رقم مختلق', 'text' => 'بيع منه 900 قطعة.', 'ref' => "P:{$product->id}", 'apply' => ''],
            ['kind' => 'market', 'title' => 'بلا سند', 'text' => 'السوق يحب الأخضر.', 'ref' => 'P:999999', 'apply' => ''],
        ]]], $seen);

        // The owner reads the store's own sales, in words.
        $response = $this->say('ما الذي يبيع عندنا؟', [], $this->owner)->assertOk();
        $response->assertJsonCount(1, 'messages.1.bubbles')
            ->assertJsonPath('messages.1.bubbles.0.title', 'الأسود يبيع')
            ->assertJsonPath('messages.1.bubbles.0.source', 'store')
            // The note shows the fact it rests on.
            ->assertJsonPath('messages.1.bubbles.0.evidence', 'من الأكثر مبيعًا في المتجر: «Black crepe abaya» — الألوان: أسود — النقشة: سادة');
        $this->assertArrayNotHasKey('ref', $response->json('messages.1.bubbles.0'));

        // Staff read it too, for now; with the switch off they do not: the fact is not given, and a note citing it is dropped.
        $this->say('ما الذي يبيع عندنا؟', [], $this->sara)->assertOk()->assertJsonCount(1, 'messages.1.bubbles');
        array_pop($seen);
        config(['mojo.chat_staff_sales' => false]);
        $this->say('ما الذي يبيع عندنا؟', [], $this->sara)->assertOk()->assertJsonCount(0, 'messages.1.bubbles');

        $this->assertCount(2, $seen);
        [$owner, $staff] = array_map(fn (array $request) => $request['systemInstruction']['parts'][0]['text'], $seen);
        $this->assertStringContainsString("[P:{$product->id}] من الأكثر مبيعًا في المتجر: «Black crepe abaya»", $owner);
        $this->assertStringNotContainsString('DOES NOT SEE THE STORE', $owner);
        $this->assertStringNotContainsString('Black crepe abaya', $staff);
        $this->assertStringNotContainsString('[P:', $staff);
        $this->assertStringContainsString("THIS DESIGNER DOES NOT SEE THE STORE'S OWN SALES", $staff);

        foreach ($seen as $request) {
            foreach (['771', '772', '773', '2316', '4321', '98765', '6543'] as $figure) {
                $this->assertStringNotContainsString($figure, json_encode($request), "the figure {$figure} left the store");
            }
            // Nobody's name goes to the model either.
            $this->assertStringNotContainsString('Sara', json_encode($request));
        }
    }

    public function test_staff_get_the_market_and_the_seasons_but_not_the_stores_own_sales(): void
    {
        $insights = ['bestsellers' => [['id' => 1, 'name' => 'عباية سوداء', 'colors' => ['black'], 'pattern' => 'solid']],
            'dna' => [['attribute' => 'material', 'value' => 'crepe', 'label' => 'كريب']],
            'rising' => [['id' => 2, 'name' => 'جلابية', 'colors' => [], 'pattern' => null]],
            'fading' => [['id' => 3, 'name' => 'فستان', 'colors' => [], 'pattern' => null]],
            'competitor_hits' => [['id' => 4, 'name' => 'فستان عنابي', 'colors' => ['burgundy'], 'pattern' => null]],
            'social' => [['id' => 5, 'colors' => ['sage'], 'pattern' => null]],
            'gaps' => [['attribute' => 'colors', 'value' => 'sage', 'label' => 'أخضر مريمية']],
            'saturation' => [['kind' => 'catalog', 'look' => 'أسود', 'category' => 'عبايات'], ['kind' => 'market', 'look' => 'ورود كبيرة']],
            'seasons' => [['id' => 6, 'name' => 'رمضان', 'days_until' => 90, 'status' => 'upcoming']]];
        $this->mock(DesignerInsights::class, fn ($mock) => $mock->shouldReceive('build')->andReturn($insights));
        $context = app(ChatContext::class);

        $this->assertSame(['P:1', 'D:material:crepe', 'R:2', 'F:3', 'C:4', 'S:5', 'G:colors:sage', 'X:1', 'M:2', 'E:6'], array_keys($context->facts($this->store)));
        $this->assertSame(['C:4', 'S:5', 'G:colors:sage', 'M:2', 'E:6'], array_keys($context->facts($this->store, false)));
        $this->assertSame('competitors', ChatContext::source('M:2'));

        $access = app(StoreAccess::class);
        $this->assertTrue($access->isStaffIn($this->store, $this->sara));
        $this->assertFalse($access->isStaffIn($this->store, $this->owner));
    }

    public function test_a_turn_asks_for_light_thinking_and_does_without_it_when_refused(): void
    {
        config(['mojo.ai.provider' => 'gemini', 'mojo.ai.gemini.api_key' => 'test-key', 'mojo.ai.gemini.text_model' => 'test-text', 'mojo.ai.gemini.chat_thinking' => 'low']);
        $levels = [];
        Http::fake(function ($http) use (&$levels) {
            $levels[] = $http['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null;
            // This model does not take the setting.
            if (end($levels) !== null) {
                return Http::response(['error' => ['message' => 'Thinking level LOW is not supported for this model.']], 400);
            }

            return Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode(self::answer())]]]]]]);
        });

        $this->say('فستان')->assertOk()->assertJsonPath('messages.1.status', 'done');

        $this->assertSame(['low', null], $levels);
    }

    public function test_chat_pictures_outlive_the_cleanup_of_unsent_uploads(): void
    {
        $sent = $this->upload('fabric');
        $unsent = $this->upload('fabric');
        $this->say('ما رأيك في هذه الخامة؟ ولّد', ['images' => [$sent]])->assertOk();

        $this->travel(3)->days();
        $this->artisan('schedule:list')->assertSuccessful();
        $prune = collect(app(Schedule::class)->events())->first(fn ($event) => $event->description === 'studio-prune-uploads');
        $this->assertNotNull($prune);
        $prune->run($this->app);

        $this->assertNotNull(DesignRequestImage::query()->find($sent['id']));
        $this->assertNull(DesignRequestImage::query()->find($unsent['id']));
    }

    public function test_deleting_a_chat_keeps_the_designs_it_made(): void
    {
        $used = $this->upload('fabric');
        $id = $this->say('نفّذ على هذه الخامة', ['images' => [$used]])->assertOk()->json('conversation.id');
        $talkedAbout = $this->upload('detail');
        $this->model([[]]);
        $this->say('وما رأيك في هذا التطريز؟', ['conversation_id' => $id, 'images' => [$talkedAbout]])->assertOk();

        $request = DesignRequest::query()->sole();
        $usedPath = DesignRequestImage::query()->findOrFail($used['id'])->path;
        $otherPath = DesignRequestImage::query()->findOrFail($talkedAbout['id'])->path;

        $this->actingAs($this->sara)->deleteJson("/store/studio/chat/{$id}")->assertNoContent();

        $this->assertSame(0, StudioConversation::query()->count());
        $this->assertSame(0, StudioMessage::query()->count());
        $this->assertNull($request->refresh()->studio_conversation_id);
        $this->assertSame([$usedPath], $request->images()->pluck('path')->all(), 'the look keeps the picture it was made from');
        Storage::disk('public')->assertExists($usedPath);
        Storage::disk('public')->assertMissing($otherPath);
        $this->assertNull(DesignRequestImage::query()->find($talkedAbout['id']));
    }

    public function test_a_chat_is_renamed_and_pinned_by_its_member(): void
    {
        $id = $this->say('فستان')->assertOk()->json('conversation.id');
        $older = $this->say('عباية')->assertOk()->json('conversation.id');

        $this->actingAs($this->sara)->patchJson("/store/studio/chat/{$id}", ['title' => 'مجموعة العيد', 'pinned' => true])->assertOk()
            ->assertJsonPath('conversation.title', 'مجموعة العيد')
            ->assertJsonPath('conversation.pinned', true);

        // A name the member chose is not replaced by the assistant's.
        $this->say('بأكمام طويلة', ['conversation_id' => $id])->assertOk()->assertJsonPath('conversation.title', 'مجموعة العيد');

        $this->actingAs($this->sara)->get('/store/studio/chat')->assertInertia(fn (Assert $page) => $page
            ->has('conversations', 2)
            ->where('conversations.0.id', $id)
            ->where('conversations.0.pinned', true)
            ->where('conversations.1.id', $older));
    }

    public function test_the_studio_opens_as_a_chat_and_classic_links_still_open_the_form(): void
    {
        // Tests run with the classic studio; this is the default in use.
        config(['mojo.studio_ui' => 'chat']);

        $this->actingAs($this->sara)->get('/store/studio')->assertRedirect('/store/studio/chat');
        $this->actingAs($this->sara)->get('/store/studio?prompt='.urlencode('فستان مخمل'))
            ->assertRedirect(route('store.studio.chat.index', ['prompt' => 'فستان مخمل']));
        $this->actingAs($this->sara)->get('/store/studio/chat?prompt='.urlencode('فستان مخمل'))
            ->assertInertia(fn (Assert $page) => $page->where('chat.prefill', 'فستان مخمل'));

        foreach (['classic=1', 'mode=idea', 'since=3'] as $query) {
            $this->actingAs($this->sara)->get("/store/studio?{$query}")->assertOk()
                ->assertInertia(fn (Assert $page) => $page->component('store/studio/index'));
        }

        config(['mojo.studio_ui' => 'classic']);
        $this->actingAs($this->sara)->get('/store/studio')->assertOk()->assertInertia(fn (Assert $page) => $page->component('store/studio/index'));
    }

    public function test_a_request_is_retried_by_its_member_or_the_owner_only(): void
    {
        $request = DesignRequest::query()->create(['store_id' => $this->store->id, 'user_id' => $this->sara->id, 'type' => 'new_idea', 'prompt' => 'x',
            'output_type' => 'product_photo', 'aspect_ratio' => '1:1', 'variants_count' => 1, 'status' => 'failed']);

        $this->actingAs($this->staff(['studio'], 'Noura'))->post("/store/studio/{$request->id}/retry")->assertNotFound();
        $this->assertSame('failed', $request->refresh()->status);

        $this->actingAs($this->sara)->post("/store/studio/{$request->id}/retry")->assertRedirect();
        $this->assertSame('pending', $request->refresh()->status);

        $request->update(['status' => 'failed']);
        $this->actingAs($this->owner)->post("/store/studio/{$request->id}/retry")->assertRedirect();
        $this->assertSame('pending', $request->refresh()->status);
    }

    public function test_the_stores_figures_are_not_loaded_for_staff_in_the_classic_studio(): void
    {
        $this->actingAs($this->sara)->get('/store/studio?mode=designer')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload->where('insights', null)));

        $this->actingAs($this->owner)->get('/store/studio?mode=designer')->assertOk()
            ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $reload) => $reload->has('insights.bestsellers')));
    }
}
