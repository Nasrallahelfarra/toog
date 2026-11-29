<?php

namespace App\Services\Studio\Chat;

/**
 * The assistant's part when no model is connected (a local install without
 * a key, the tests): a plain, predictable answer in the same shape the
 * model returns, so the whole conversation can be walked through.
 */
class DemoScript
{
    /**
     * @param  array<string, string>  $facts
     * @param  list<array{id: int, role: string}>  $sent  the pictures of this turn
     * @param  list<array{id: int, role: string}>  $pictures  every picture of the conversation
     * @param  list<int>  $designs  designs made in the conversation, oldest first
     * @param  array<string, string>|null  $brief
     * @return array<string, mixed>
     */
    public function reply(string $body, array $facts, array $sent, array $pictures, array $designs, ?array $brief): array
    {
        $wantsPicture = (bool) preg_match('/ول[ّ]?د|نف[ّ]?ذ|طب[ّ]?ق|ارسم|اعرض|generate|show me/iu', $body);
        $wantsEdit = $designs !== [] && (bool) preg_match('/عد[ّ]?ل|غي[ّ]?ر|اجعل|طو[ّ]?ل|قص[ّ]?ر|change|make/iu', $body);
        $known = array_filter((array) $brief) !== [];

        $action = ['type' => 'none', 'prompt' => '', 'images' => [], 'mode' => 'model', 'face' => 'cropped', 'background' => 'studio',
            'back_view' => false, 'variants' => 1, 'design_id' => 0, 'instruction' => ''];
        $look = ['prompt' => trim((($brief['notes'] ?? '') ?: '').' '.$body), 'images' => array_map(fn (array $p) => "{$p['id']}:{$p['role']}", $pictures)];

        [$reply, $quick] = match (true) {
            $wantsEdit => ['أعدّل التصميم كما طلبت وأبقي كل ما عداه كما هو.', []],
            $wantsPicture || $sent !== [] => ['واضح. بدأت تجهيز صورة التصميم كما وصفته.', ['أرني خيارًا آخر']],
            ! $known => ['فكرة جميلة. لأي مناسبة تصمّم هذه القطعة؟', ['سهرة', 'رمضان والعيد', 'يومي']],
            default => ['التصميم جاهز للتصوير: أعرضه على عارضة بخلفية الاستوديو.', ['ولّد الصورة']],
        };

        $action = match (true) {
            $wantsEdit => [...$action, 'type' => 'refine', 'design_id' => end($designs), 'instruction' => $body],
            $wantsPicture || $sent !== [] => [...$action, ...$look, 'type' => 'generate'],
            ! $known => [...$action, 'type' => 'ask'],
            default => [...$action, ...$look, 'type' => 'propose'],
        };

        $bubbles = [[
            'kind' => 'cut', 'title' => 'طول الكم', 'ref' => '',
            'text' => 'الكم الطويل حتى الرسغ أنسب للسوق السعودي ويمنح القطعة حضورًا أهدأ.',
            'apply' => 'اجعل الكم طويلًا حتى الرسغ',
        ]];
        if ($facts !== []) {
            $bubbles[] = ['kind' => 'market', 'title' => 'من واقع متجرك', 'ref' => (string) array_key_first($facts), 'text' => 'هذا الاتجاه حاضر في بيانات متجرك؛ ابنِ عليه بتغيير مدروس.', 'apply' => ''];
        }

        return [
            'reply' => $reply,
            'seen' => implode(' ', array_map(fn (array $p) => "{$p['id']}: صورة ({$p['role']}).", $sent)),
            'bubbles' => $wantsEdit ? [] : $bubbles,
            'quick_replies' => $quick,
            'brief' => ['garment' => ($brief['garment'] ?? '') ?: 'فستان', 'fabric' => $brief['fabric'] ?? '', 'colors' => $brief['colors'] ?? '',
                'cut' => $brief['cut'] ?? '', 'occasion' => $brief['occasion'] ?? '', 'notes' => mb_substr(trim((($brief['notes'] ?? '') ?: '').' '.$body), 0, 140)],
            'action' => $action,
            'title' => 'تصميم جديد',
        ];
    }
}
