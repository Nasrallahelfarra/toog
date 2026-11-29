<?php

namespace App\Services\Studio\Chat;

use App\Models\Store;
use App\Services\Designer\DesignerInsights;
use App\Support\Vocabulary;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What the design assistant knows about a store and its market: one short
 * Arabic line per fact, each under a typed id it must cite. Words only, the
 * same for the owner and for staff: no units, orders, percentages or money
 * ever reach a conversation.
 */
class ChatContext
{
    /** Minutes a store's facts are kept; the insights behind them scan a year of sales. */
    public const MINUTES = 30;

    private const ATTRIBUTES = ['colors' => 'اللون', 'pattern' => 'النقشة', 'material' => 'الخامة', 'style' => 'الطابع'];

    public function __construct(private readonly DesignerInsights $insights) {}

    /**
     * @param  bool  $sales  false for staff: what the store's own sales say
     *                       (its best sellers, the traits that sell, pieces rising or fading,
     *                       a look repeated across its catalog) stays with the owner
     *                       (store manager, 2026-11-29). Competitors, market gaps and seasons stay.
     * @return array<string, string> fact id => the fact, in words
     */
    public function facts(Store $store, bool $sales = true): array
    {
        $facts = Cache::remember("studio-chat:facts:v2:{$store->id}", now()->addMinutes(self::MINUTES), fn () => $this->build($store));

        return $sales ? $facts : array_filter($facts, fn (string $id) => self::source($id) !== 'store', ARRAY_FILTER_USE_KEY);
    }

    /**
     * Where a fact comes from, as the bubble shows it.
     */
    public static function source(?string $id): string
    {
        return match (true) {
            $id === null || $id === '' => 'craft',
            str_starts_with($id, 'C:'), str_starts_with($id, 'S:'), str_starts_with($id, 'G:'), str_starts_with($id, 'M:') => 'competitors',
            str_starts_with($id, 'E:') => 'season',
            default => 'store',
        };
    }

    /**
     * @return array<string, string>
     */
    private function build(Store $store): array
    {
        try {
            $i = $this->insights->build($store, 'ar');
        } catch (Throwable $e) {
            // The assistant still works as a craftsman when the numbers cannot be read.
            report($e);

            return [];
        }

        $out = [];

        foreach (array_slice($i['bestsellers'] ?? [], 0, 6) as $p) {
            $out["P:{$p['id']}"] = 'من الأكثر مبيعًا في المتجر: «'.$p['name'].'»'.$this->traits($p);
        }
        foreach (array_slice($i['dna'] ?? [], 0, 6) as $d) {
            $out["D:{$d['attribute']}:{$d['value']}"] = 'سمة تبيع في المتجر أعلى من المعتاد: '
                .(self::ATTRIBUTES[$d['attribute']] ?? 'السمة').' «'.($d['label'] ?? $d['value']).'»';
        }
        foreach (array_slice($i['rising'] ?? [], 0, 4) as $p) {
            $out["R:{$p['id']}"] = 'قطعة صاعدة في مبيعات المتجر: «'.$p['name'].'»'.$this->traits($p);
        }
        foreach (array_slice($i['fading'] ?? [], 0, 4) as $p) {
            $out["F:{$p['id']}"] = 'قطعة تتراجع في مبيعات المتجر: «'.$p['name'].'»'.$this->traits($p);
        }
        foreach (array_slice($i['competitor_hits'] ?? [], 0, 6) as $h) {
            $out["C:{$h['id']}"] = 'قطعة رائجة لدى المنافسين: «'.$h['name'].'»'.$this->traits($h);
        }
        foreach (array_slice($i['social'] ?? [], 0, 3) as $s) {
            $traits = $this->traits($s);
            if ($traits !== '') {
                $out["S:{$s['id']}"] = 'منشور لمنافس لاقى تفاعلًا أعلى من المعتاد'.$traits;
            }
        }
        foreach (array_slice($i['gaps'] ?? [], 0, 5) as $g) {
            $out["G:{$g['attribute']}:{$g['value']}"] = 'فجوة: '.(self::ATTRIBUTES[$g['attribute']] ?? 'السمة')
                .' «'.$g['label'].'» رائج في السوق وقليل في كتالوج المتجر';
        }
        // The store's own catalog (X) and the market (M) are told apart: only the first is the owner's.
        foreach (array_values($i['saturation'] ?? []) as $n => $row) {
            if ($row['kind'] === 'catalog') {
                $out['X:'.($n + 1)] = 'تشبّع في كتالوج المتجر: المظهر «'.$row['look'].'» مكرر كثيرًا في قسم «'.$row['category'].'»';
            } else {
                $out['M:'.($n + 1)] = 'توجّه مزدحم في السوق: «'.$row['look'].'»';
            }
        }
        foreach ($i['seasons'] ?? [] as $e) {
            $out["E:{$e['id']}"] = 'موسم قادم: '.$e['name'].' — '.self::when((int) $e['days_until']).'، '.match ($e['status']) {
                'ready' => 'وفي الكتالوج قطع جاهزة له',
                'late' => 'ولا توجد في الكتالوج قطع له، والوقت ضيق',
                'at_risk' => 'وقطعه في الكتالوج قليلة',
                default => 'ووقت التحضير له لم يبدأ بعد',
            };
        }

        return $out;
    }

    /**
     * The colours and pattern of a piece, in words.
     *
     * @param  array<string, mixed>  $row
     */
    private function traits(array $row): string
    {
        $colors = array_values(array_filter(array_map(
            fn ($key) => is_string($key) ? Vocabulary::label('colors', $key, 'ar') : null,
            array_slice((array) ($row['colors'] ?? []), 0, 3),
        )));
        $pattern = is_string($row['pattern'] ?? null) ? Vocabulary::label('patterns', $row['pattern'], 'ar') : null;

        return ($colors ? ' — الألوان: '.implode('، ', $colors) : '').($pattern ? ' — النقشة: '.$pattern : '');
    }

    private static function when(int $days): string
    {
        return match (true) {
            $days <= 14 => 'قريب جدًّا',
            $days <= 35 => 'خلال شهر تقريبًا',
            $days <= 70 => 'خلال شهرين تقريبًا',
            default => 'بعد أكثر من شهرين',
        };
    }
}
