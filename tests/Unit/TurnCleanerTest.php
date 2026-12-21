<?php

namespace Tests\Unit;

use App\Services\Ai\AiException;
use App\Services\Studio\Chat\TurnCleaner;
use PHPUnit\Framework\TestCase;

/**
 * What the model writes is never shown or acted on as it came.
 */
class TurnCleanerTest extends TestCase
{
    private const FACTS = [
        'P:7' => 'من الأكثر مبيعًا في المتجر: «فستان 2026 المخمل» — الألوان: أسود',
        'C:3' => 'قطعة رائجة لدى المنافسين: «عباية كريب»',
        'E:1' => 'موسم قادم: رمضان — خلال شهرين تقريبًا، وقطعه في الكتالوج قليلة',
    ];

    /**
     * @param  array<string, mixed>  $data
     * @param  array<int, string>  $pictures
     * @param  list<int>  $designs
     * @return array<string, mixed>
     */
    private function clean(array $data, array $pictures = [], array $designs = [], ?array $brief = null): array
    {
        return (new TurnCleaner)->clean(['reply' => 'تمام.', ...$data], self::FACTS, $pictures, $designs, $brief);
    }

    /**
     * @param  array<string, mixed>  $bubble
     * @return array<string, mixed>
     */
    private static function bubble(array $bubble): array
    {
        return ['kind' => 'cut', 'title' => 'ملاحظة', 'text' => 'نص الملاحظة.', 'ref' => '', 'apply' => '', ...$bubble];
    }

    public function test_a_market_note_rests_on_a_real_fact_and_adds_no_figure(): void
    {
        $turn = $this->clean(['bubbles' => [
            self::bubble(['kind' => 'market', 'title' => 'المخمل يبيع', 'text' => 'امتداد لـ«فستان 2026 المخمل» خيار آمن.', 'ref' => '[P:7]']),
            self::bubble(['kind' => 'market', 'title' => 'بلا سند', 'ref' => '']),
            self::bubble(['kind' => 'market', 'title' => 'سند مختلق', 'ref' => 'P:99']),
            self::bubble(['kind' => 'market', 'title' => 'رقم مختلق', 'text' => 'بيع منه ٣٤٠ قطعة.', 'ref' => 'P:7']),
            self::bubble(['kind' => 'occasion', 'title' => 'رمضان قريب', 'ref' => 'E:1']),
        ]]);

        $this->assertSame(['المخمل يبيع', 'رمضان قريب'], array_column($turn['bubbles'], 'title'));
        $this->assertSame(['store', 'season'], array_column($turn['bubbles'], 'source'));
        $this->assertSame('P:7', $turn['bubbles'][0]['ref']);
    }

    public function test_money_stock_and_percentages_never_pass(): void
    {
        $turn = $this->clean(['bubbles' => [
            self::bubble(['title' => 'الإيرادات', 'text' => 'سترفع إيرادات المتجر.']),
            self::bubble(['title' => 'المخزون', 'text' => 'المخزون منه قليل.']),
            self::bubble(['title' => 'نسبة', 'text' => 'يزيد الطلب 30%.']),
            self::bubble(['title' => 'السعر', 'text' => 'يباع بـ 450 ريال.']),
            self::bubble(['title' => 'طول الذيل', 'text' => 'ذيل بطول 20 سم يكفي للسهرة.', 'apply' => 'اجعل الذيل 20 سم']),
            self::bubble(['kind' => 'astrology', 'title' => 'فكرة', 'text' => 'جرّب ياقة عالية.']),
        ]]);

        $this->assertSame(['طول الذيل', 'فكرة'], array_column($turn['bubbles'], 'title'));
        $this->assertSame(['cut', 'concept'], array_column($turn['bubbles'], 'kind'));
        $this->assertSame(['craft', 'craft'], array_column($turn['bubbles'], 'source'));
        $this->assertSame('اجعل الذيل 20 سم', $turn['bubbles'][0]['apply']);
        $this->assertNull($turn['bubbles'][1]['apply']);
    }

    public function test_staff_get_no_note_about_what_sells_in_the_store(): void
    {
        $data = ['bubbles' => [
            self::bubble(['kind' => 'fabric', 'title' => 'الكريب', 'text' => 'الكريب يبيع عندنا بشكل ممتاز.']),
            self::bubble(['kind' => 'concept', 'title' => 'امتداد', 'text' => 'امتداد للقطعة الأكثر مبيعًا في المتجر.']),
            self::bubble(['kind' => 'occasion', 'title' => 'رمضان قريب', 'text' => 'جهّز جلابية خفيفة لليالي الطويلة.', 'ref' => 'E:1']),
            self::bubble(['kind' => 'cut', 'title' => 'كم الربيع', 'text' => 'كم خفيف يناسب الربيع.']),
        ]];

        $staff = (new TurnCleaner)->clean(['reply' => 'تمام.', ...$data], self::FACTS, [], [], null, sales: false);
        $this->assertSame(['رمضان قريب', 'كم الربيع'], array_column($staff['bubbles'], 'title'));

        // The owner's notes are not filtered on that ground.
        $this->assertCount(3, $this->clean($data)['bubbles']);
    }

    public function test_at_most_three_notes_and_three_quick_replies_in_plain_text(): void
    {
        $turn = $this->clean([
            'reply' => "**ممتاز**\n\n\n- القصّة   موفقة",
            'bubbles' => array_map(fn (int $n) => self::bubble(['title' => "ملاحظة {$n}"]), [1, 2, 3, 4]),
            'quick_replies' => ['نعم', 'نعم', '', 'لا', 'ربما', 'لاحقًا'],
            'title' => str_repeat('عنوان ', 30),
        ]);

        $this->assertSame("ممتاز\n\nالقصّة موفقة", $turn['reply']);
        $this->assertCount(3, $turn['bubbles']);
        $this->assertSame(['نعم', 'لا', 'ربما'], $turn['quick_replies']);
        $this->assertLessThanOrEqual(61, mb_strlen($turn['title']));
    }

    public function test_the_brief_carries_forward_what_the_model_left_empty(): void
    {
        $turn = $this->clean(
            ['brief' => ['garment' => 'جلابية', 'fabric' => '', 'colors' => 'عنابي', 'cut' => '', 'occasion' => '', 'notes' => '']],
            brief: ['garment' => 'فستان', 'fabric' => 'مخمل', 'colors' => '', 'cut' => '', 'occasion' => '', 'notes' => ''],
        );

        $this->assertSame(['garment' => 'جلابية', 'fabric' => 'مخمل', 'colors' => 'عنابي', 'cut' => '', 'occasion' => '', 'notes' => ''], $turn['brief']);
        $this->assertNull($this->clean([])['brief']);
    }

    public function test_a_look_builds_only_from_pictures_of_the_conversation_within_each_roles_limit(): void
    {
        $pictures = [11 => 'sketch_front', 12 => 'fabric', 13 => 'fabric', 14 => 'fabric', 15 => 'fabric', 16 => 'sketch_front', 17 => 'detail'];

        $action = $this->clean(['action' => [
            'type' => 'generate', 'prompt' => 'فستان سهرة مخمل',
            'images' => ['11:sketch_front', '16:sketch_front', '12:fabric', '13:fabric', '14:fabric', '15:fabric', '17:nonsense', '99:fabric', 'x'],
            'mode' => 'hologram', 'face' => 'shown', 'background' => 'majlis', 'back_view' => true, 'variants' => 9,
        ]], $pictures)['action'];

        // The newest of each role win; an unknown role falls back to the designer's label.
        $this->assertSame([
            ['id' => 16, 'role' => 'sketch_front'], ['id' => 13, 'role' => 'fabric'], ['id' => 14, 'role' => 'fabric'],
            ['id' => 15, 'role' => 'fabric'], ['id' => 17, 'role' => 'detail'],
        ], $action['images']);
        $this->assertSame(['generate', 'model', 'shown', 'majlis', 4], [$action['type'], $action['mode'], $action['face'], $action['background'], $action['variants']]);
        $this->assertFalse($action['back_view'], 'no back sketch, no back view');
        $this->assertFalse($action['executed']);

        // Nothing to photograph from: no action.
        $this->assertSame('none', $this->clean(['action' => ['type' => 'propose', 'prompt' => '  ']])['action']['type']);
        $this->assertSame('ask', $this->clean(['action' => ['type' => 'ASK']])['action']['type']);
        $this->assertSame('none', $this->clean(['action' => ['type' => 'delete_everything']])['action']['type']);
    }

    public function test_an_edit_names_a_design_of_the_conversation(): void
    {
        $edit = fn (array $action, array $designs) => $this->clean(['action' => ['type' => 'refine', 'instruction' => 'Lengthen the sleeves', ...$action]], [], $designs)['action'];

        $this->assertSame(['type' => 'refine', 'executed' => false, 'design_id' => 5, 'instruction' => 'Lengthen the sleeves'], $edit(['design_id' => 5], [4, 5, 6]));
        // A design from elsewhere becomes the latest of this conversation.
        $this->assertSame(6, $edit(['design_id' => 400], [4, 5, 6])['design_id']);
        $this->assertSame('none', $edit(['design_id' => 5], [])['type']);
        $this->assertSame('none', $edit(['design_id' => 5, 'instruction' => ''], [5])['type']);
    }

    public function test_the_studios_own_ids_are_not_shown(): void
    {
        $turn = $this->clean([
            'reply' => 'نفّذت الرسمة 34 على القماش رقم 37 بذيل 34 سم.',
            'seen' => 'القماش 37: جاكار.',
            'brief' => ['notes' => 'مستوحى من الرسم 34 والقماش 37، وخامة 370'],
            'action' => ['type' => 'generate', 'prompt' => 'فستان من صورة 37', 'images' => ['34:sketch_front', '37:fabric']],
        ], [34 => 'sketch_front', 37 => 'fabric']);

        $this->assertSame('نفّذت الرسمة على القماش بذيل 34 سم.', $turn['reply']);
        $this->assertSame('مستوحى من الرسم والقماش، وخامة 370', $turn['brief']['notes']);
        $this->assertSame('القماش 37: جاكار.', $turn['seen']);
        $this->assertSame('فستان من صورة', $turn['action']['prompt']);
        $this->assertCount(2, $turn['action']['images']);
    }

    public function test_a_turn_without_a_reply_fails(): void
    {
        $this->expectException(AiException::class);

        (new TurnCleaner)->clean(['reply' => '  ', 'bubbles' => [self::bubble([])]], self::FACTS, [], [], null);
    }
}
