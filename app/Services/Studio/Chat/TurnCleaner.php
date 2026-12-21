<?php

namespace App\Services\Studio\Chat;

use App\Models\DesignRequestImage;
use App\Models\StudioConversation;
use App\Services\Ai\AiException;

/**
 * Nothing the model writes is shown or acted on as it came. A turn is cut
 * to size, a market note must rest on a store fact that exists and say no
 * figure of its own, money and stock never pass, and an action may only
 * name pictures and designs of this conversation.
 */
class TurnCleaner
{
    public const MAX_BUBBLES = 3;

    /** What sells in the store: the owner's to know, not staff's. */
    private const SALES = '/مبيع|يبيع|تبيع|يباع|تباع|يُباع|تُباع|best[ -]?sell|\\bsells?\\b|\\bselling\\b|\\bsales\\b/iu';

    /** Money and stock: the store hides revenue and makes to order. */
    private const FORBIDDEN = '/ريال|ر\.\s?س|\bSAR\b|إيراد|أرباح|ربح|مخزون|تصفية|revenue|profit|\bstock\b|restock|clearance/iu';

    private const MODES = ['model', 'mannequin', 'flat'];

    private const FACES = ['cropped', 'shown', 'hijab'];

    private const BACKGROUNDS = ['studio', 'white', 'majlis', 'outdoor'];

    /**
     * @param  array<string, mixed>  $data  the model's answer
     * @param  array<string, string>  $facts  fact id => fact
     * @param  array<int, string>  $pictures  picture id => the role the designer gave it, for every picture of the conversation
     * @param  list<int>  $designs  ids of the designs made in the conversation, oldest first
     * @param  array<string, string>|null  $brief  the brief before this turn
     * @param  bool  $sales  false for staff: notes about what sells in the store are dropped
     * @return array{reply: string, seen: string, bubbles: list<array<string, mixed>>, quick_replies: list<string>, brief: array<string, string>|null, action: array<string, mixed>, title: string|null}
     *
     * @throws AiException when there is no reply to show
     */
    public function clean(array $data, array $facts, array $pictures, array $designs, ?array $brief, bool $sales = true): array
    {
        $data = self::withoutIds($data, [...array_keys($pictures), ...$designs]);
        $reply = self::text($data['reply'] ?? '', 1500, lines: true);
        if ($reply === '') {
            throw new AiException('The assistant returned no reply.');
        }

        return [
            'reply' => $reply,
            'seen' => self::text($data['seen'] ?? '', 600),
            'bubbles' => $this->bubbles((array) ($data['bubbles'] ?? []), $facts, $sales),
            'quick_replies' => array_slice(array_values(array_unique(array_filter(array_map(
                fn ($r) => self::text($r, 48), (array) ($data['quick_replies'] ?? []),
            )))), 0, 3),
            'brief' => $this->brief((array) ($data['brief'] ?? []), $brief),
            'action' => $this->action((array) ($data['action'] ?? []), $pictures, $designs),
            'title' => self::text($data['title'] ?? '', 60) ?: null,
        ];
    }

    /**
     * @param  array<int, mixed>  $bubbles
     * @param  array<string, string>  $facts
     * @return list<array{kind: string, title: string, text: string, source: string, apply: string|null, ref: string|null, evidence: string|null}>
     */
    private function bubbles(array $bubbles, array $facts, bool $sales = true): array
    {
        $out = [];

        foreach ($bubbles as $bubble) {
            if (! is_array($bubble) || count($out) >= self::MAX_BUBBLES) {
                continue;
            }

            $title = self::text($bubble['title'] ?? '', 60);
            $text = self::text($bubble['text'] ?? '', 280);
            $apply = self::text($bubble['apply'] ?? '', 140);
            if ($title === '' || $text === '') {
                continue;
            }

            $kind = strtolower(trim((string) (is_scalar($bubble['kind'] ?? null) ? $bubble['kind'] : '')));
            $kind = in_array($kind, AssistantPrompt::KINDS, true) ? $kind : 'concept';
            $ref = trim((string) (is_scalar($bubble['ref'] ?? null) ? $bubble['ref'] : ''), " \t[]");
            $ref = isset($facts[$ref]) ? $ref : '';

            // A market note without a fact behind it is an opinion dressed as data.
            if ($kind === 'market' && $ref === '') {
                continue;
            }

            $said = $title.' '.$text.' '.$apply;
            if (preg_match(self::FORBIDDEN, $said) || preg_match('/[%٪]/u', $said) || (! $sales && preg_match(self::SALES, $said))) {
                continue;
            }
            // A note resting on a fact may only repeat the figures inside it (a name such as «فستان 2026»).
            if ($ref !== '' && array_diff(self::numbers($title.' '.$text), self::numbers($facts[$ref])) !== []) {
                continue;
            }

            $out[] = [
                'kind' => $kind,
                'title' => $title,
                'text' => $text,
                'source' => ChatContext::source($ref),
                'apply' => $apply ?: null,
                'ref' => $ref ?: null,
                // Kept with the note: the facts move on, what it rested on does not.
                'evidence' => $ref !== '' ? $facts[$ref] : null,
            ];
        }

        return $out;
    }

    /**
     * What is known is carried forward: an empty field from the model does
     * not erase what the designer already settled.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, string>|null  $before
     * @return array<string, string>|null
     */
    private function brief(array $data, ?array $before): ?array
    {
        $brief = [];
        foreach (StudioConversation::BRIEF as $key) {
            $brief[$key] = self::text($data[$key] ?? '', 140) ?: self::text($before[$key] ?? '', 140);
        }

        return array_filter($brief) === [] ? null : $brief;
    }

    /**
     * @param  array<string, mixed>  $action
     * @param  array<int, string>  $pictures
     * @param  list<int>  $designs
     * @return array<string, mixed>
     */
    private function action(array $action, array $pictures, array $designs): array
    {
        $type = strtolower(trim((string) (is_scalar($action['type'] ?? null) ? $action['type'] : '')));
        $type = in_array($type, AssistantPrompt::ACTIONS, true) ? $type : 'none';
        $none = ['type' => $type === 'ask' ? 'ask' : 'none', 'executed' => false];

        if ($type === 'refine') {
            $instruction = self::text($action['instruction'] ?? '', 1000);
            $design = (int) (is_numeric($action['design_id'] ?? null) ? $action['design_id'] : 0);
            $design = in_array($design, $designs, true) ? $design : (end($designs) ?: null);

            return $instruction === '' || $design === null
                ? ['type' => 'none', 'executed' => false]
                : ['type' => 'refine', 'executed' => false, 'design_id' => $design, 'instruction' => $instruction];
        }

        if ($type !== 'propose' && $type !== 'generate') {
            return $none;
        }

        $prompt = self::text($action['prompt'] ?? '', 2000, lines: true);
        if ($prompt === '') {
            return ['type' => 'none', 'executed' => false];
        }

        $images = $this->images((array) ($action['images'] ?? []), $pictures);
        $variants = (int) (is_numeric($action['variants'] ?? null) ? $action['variants'] : 1);

        return [
            'type' => $type,
            'executed' => false,
            'prompt' => $prompt,
            'images' => $images,
            'mode' => self::among($action['mode'] ?? null, self::MODES),
            'face' => self::among($action['face'] ?? null, self::FACES),
            'background' => self::among($action['background'] ?? null, self::BACKGROUNDS),
            'back_view' => ($action['back_view'] ?? false) === true && in_array('sketch_back', array_column($images, 'role'), true),
            'variants' => max(1, min(4, $variants)),
        ];
    }

    /**
     * The pictures an action builds from: only this conversation's, each
     * role within its limit (the newest win), in the order they are sent.
     *
     * @param  array<int, mixed>  $named  "id:role" as the model wrote them
     * @param  array<int, string>  $pictures
     * @return list<array{id: int, role: string}>
     */
    private function images(array $named, array $pictures): array
    {
        $chosen = [];
        foreach ($named as $entry) {
            if (! is_string($entry) || ! preg_match('/^\s*\[?(\d+)\]?\s*[:：\-]\s*([a-z_]+)\s*$/i', $entry, $m)) {
                continue;
            }
            $id = (int) $m[1];
            if (! isset($pictures[$id])) {
                continue;
            }
            $role = strtolower($m[2]);
            $chosen[$id] = isset(DesignRequestImage::ROLES[$role]) ? $role : $pictures[$id];
        }

        krsort($chosen);
        $kept = [];
        $count = [];
        foreach ($chosen as $id => $role) {
            $count[$role] = ($count[$role] ?? 0) + 1;
            if ($count[$role] <= DesignRequestImage::ROLES[$role] && count($kept) < DesignRequestImage::MAX_TOTAL) {
                $kept[] = ['id' => $id, 'role' => $role];
            }
        }

        $order = array_keys(DesignRequestImage::ROLES);
        usort($kept, fn (array $a, array $b) => [array_search($a['role'], $order, true), $a['id']] <=> [array_search($b['role'], $order, true), $b['id']]);

        return $kept;
    }

    /**
     * @param  list<string>  $allowed  the first is the default
     */
    private static function among(mixed $value, array $allowed): string
    {
        $value = is_string($value) ? strtolower(trim($value)) : '';

        return in_array($value, $allowed, true) ? $value : $allowed[0];
    }

    /**
     * The ids of pictures and designs are the studio's own: «القماش 37» reads
     * «القماش». Only an id of this conversation, right after what it names,
     * is taken out; the assistant's own notes ("seen") keep theirs.
     *
     * @param  array<string, mixed>  $data
     * @param  list<int>  $ids
     * @return array<string, mixed>
     */
    private static function withoutIds(array $data, array $ids): array
    {
        if ($ids === []) {
            return $data;
        }

        $pattern = '/((?:صورة|رسمة|رسم|رسمه|اسكتش|سكتش|سكيتش|قماش|خامة|تصميم|picture|image|sketch|fabric|design))\s*(?:رقم\s*)?[#(\[]?(?:'.implode('|', $ids).')(?!\d)[)\]]?/iu';
        array_walk_recursive($data, function (mixed &$value, int|string $key) use ($pattern): void {
            if (is_string($value) && $key !== 'seen') {
                $value = (string) preg_replace($pattern, '$1', $value);
            }
        });

        return $data;
    }

    /**
     * Plain text, as a chat shows it: no markdown marks, no control
     * characters, one space between words, cut at a word.
     */
    public static function text(mixed $value, int $max, bool $lines = false): string
    {
        if (! is_scalar($value)) {
            return '';
        }

        $text = (string) preg_replace('/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}]/u', '', (string) $value);
        $text = (string) preg_replace('/\*\*|__|`+|^[^\S\n]{0,3}#{1,6}[^\S\n]+|^[^\S\n]{0,3}[-*•][^\S\n]+/mu', '', $text);
        $text = $lines
            ? (string) preg_replace(['/[^\S\n]+/u', '/\s*\n\s*(\n\s*)+/u', '/[^\S\n]*\n[^\S\n]*/u'], [' ', "\n\n", "\n"], $text)
            : (string) preg_replace('/\s+/u', ' ', $text);
        $text = trim($text);

        if (mb_strlen($text) <= $max) {
            return $text;
        }

        $cut = mb_substr($text, 0, $max);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > $max * 0.6 ? mb_substr($cut, 0, $space) : $cut, " \n،,؛;").'…';
    }

    /**
     * The numbers written in a text, Arabic-Indic digits included.
     *
     * @return list<string>
     */
    private static function numbers(string $text): array
    {
        $text = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        preg_match_all('/\d+/', $text, $m);

        return array_values(array_unique($m[0]));
    }
}
