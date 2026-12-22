<?php

namespace App\Services\Design;

use App\Models\DesignRequest;
use App\Models\DesignRequestImage;
use App\Models\Store;
use App\Services\Ai\Ai;
use App\Services\Designer\DesignerPrompt;
use App\Support\InlineImage;
use App\Support\Vocabulary;
use Illuminate\Support\Collection;

/**
 * The free idea as a look: the merchant's hand sketches and fabric photos
 * made into a photograph of the garment, worn or shown as she chose.
 *
 * Two steps, as a person would: first read the pictures (the planner
 * writes down the cut from the sketch and the fabric from its photos), then
 * photograph the garment, with every picture labelled by its role. Images
 * of one look differ only in pose and angle: the cut and the fabric never.
 */
class LookPrompt
{
    /** What each role tells the image model, in the order they are sent. */
    public const LABELS = [
        'sketch_front' => "FRONT SKETCH — the designer's hand drawing of the garment's front. Use it for construction and proportions only.",
        'sketch_back' => 'BACK SKETCH — the same garment seen from behind. Use it for the back construction only.',
        'fabric' => 'FABRIC SWATCH — a close-up photo of the textile the whole garment is made of. Use it for the material only.',
        'detail' => 'DETAIL — a close-up of an embellishment or finishing the garment must show. Use it for that detail only.',
        'inspiration' => 'INSPIRATION — an existing garment the new design develops from. Take from it ONLY its embroidery or motif, its technique and its colours. '
            .'The garment you photograph is a different design: its own silhouette, neckline, sleeves and placement of the decoration, as described below. Never reproduce this garment.',
    ];

    /** The pose of each image of a look; nothing else changes between them. */
    public const POSES = [
        'standing straight, facing the camera, arms relaxed at her sides',
        'a graceful three-quarter turn towards the camera',
        'walking slowly mid-step, the skirt moving naturally',
        'standing with one hand lightly holding the side of the skirt',
    ];

    /**
     * The first pose of a design whose cut was left to the studio: the cut is
     * what is being shown, so the body gives it a line instead of standing flat.
     */
    public const DESIGNED_POSE = 'standing tall and poised with her weight on one leg and the other knee softly forward, shoulders turned slightly, '
        .'arms held a little away from the body so the waist, the sleeves and the line of the skirt read clearly, the hem falling fully open on the floor';

    /**
     * What the planner does with a garment whose cut nobody described. Left to
     * itself an image model draws the same plain dress every time.
     */
    private const DESIGN_BRIEF = <<<'TXT'
WHO DECIDES THE CUT
- cut_open: true when there is no front sketch and an INSPIRATION picture is given (an existing garment to develop from), or when there is no front sketch and her words leave the shape of the garment to you: she names only the garment, its occasion, fabric or colour, or asks for something innovative, beautiful, luxurious or different. false when there is a front sketch, or when she names the shape herself (two or more of: silhouette, neckline, sleeves, waist, length).
- When cut_open is false, build exactly what is sketched or written. For what she left out take the quietest choice that belongs with it, and add no feature of your own.
- When cut_open is true you are the couturier, and construction_en is YOUR design. Whatever she did write still stands and is never contradicted. Design it like this:
  1. One idea. Choose a single hero feature that makes the dress recognisable from across the room, and let everything else be calm around it. Never two competing features.
  2. Start from the cloth. Fluid satin, silk or crepe: bias cutting, a cowl, a drape released from one point, a twist or knot, a soft cape or a panel falling from the shoulder. Crisp taffeta, mikado, jacquard or brocade: sculpted volume, architectural pleats, a folded or standing neckline, a bell or trumpet skirt. Velvet: long clean princess lines with one carved neckline or sleeve. Lace, tulle or beaded cloth: layering, scalloped edges, placement on a lined base, a simple cut.
  3. Cut it, do not describe a mood. Say where each line begins and ends: from which shoulder, side or seam the drape starts, where it is caught, how it falls, how deep the folds are; how the bodice is seamed to the body; where the waist sits; how the skirt opens (from the hip, from the knee, in godets), and its length or train; the head, volume and cuff of the sleeve. No words such as elegant, innovative, luxurious.
  4. Flattering proportion: a defined or lengthened waist, a clean shoulder, a long vertical line, volume in one place only (the sleeve, the shoulder or the skirt), a hem that touches the floor for evening.
  5. Worn by a Saudi woman to a real occasion: covered, opaque and easy to move in, and never plain because of it; cover with design (a cape sleeve, a draped high neck, a long fluted cuff) instead of a basic jersey-like sleeve.
  6. Developing from an INSPIRATION: it is someone's finished garment, never to be redrawn. Keep its DNA (the motifs, technique, palette and richness of its embroidery) and build a new garment around it: another silhouette, another neckline and sleeve, and the embroidery placed differently (a yoke, a plastron down the front, sleeve bands, a hem border, a panel on one side), set against the plain fabric she asks for. Every design you make, the first included, drops the inspiration's silhouette and its layout of decoration: if it has a full-length central panel, cape or slit sleeves, or a particular neckline, none of yours repeats them. Seen side by side, each must read as a different piece of one house.
  7. Ramadan and Eid: the forms women buy are the jalabiya, the kaftan, the farwa or bisht-inspired outer layer, the long open abaya and the flowing evening dress; rich yet comfortable for long evenings and visits, roomy enough to sit in a majlis, sleeves that move. Embroidery in gold, silver or tone-on-tone thread placed with restraint; deep jewel colours, ivory, sand and black.
  8. Not the default. The dress everyone draws (round or bateau neck, long tight sleeves, gathers around the waist, straight skirt) is a failure. So is anything costume-like, or a pile of ruffles, bows and slits.
TXT;

    private const BACKGROUNDS = [
        'studio' => 'a plain warm-neutral seamless studio backdrop',
        'white' => 'a pure white seamless background',
        'majlis' => 'an elegant contemporary Saudi majlis interior with soft natural window light, softly out of focus',
        'outdoor' => 'a soft outdoor setting in warm golden-hour light, the background gently blurred',
    ];

    public function __construct(private readonly Ai $ai) {}

    /**
     * The planner's reading of the pictures and the merchant's words, in
     * English for the image model, plus the store vocabulary for the
     * quality gate. Falls back to her words alone.
     *
     * @param  Collection<int, DesignRequestImage>  $images
     * @return array<string, mixed>
     */
    public function plan(DesignRequest $request, Store $store, Collection $images): array
    {
        $inline = [];
        $order = [];
        foreach ($images as $image) {
            if ($data = InlineImage::fromDisk($image->path, 1024)) {
                $inline[] = $data;
                $order[] = 'Image '.count($inline).': '.str_replace('_', ' ', $image->role);
            }
        }

        $words = trim($request->prompt);
        $fallback = fn () => [
            'cut_open' => false, 'designs_en' => [], 'garment_en' => 'a garment', 'title_ar' => '', 'construction_en' => $words, 'back_en' => '', 'fabric_en' => '',
            'intent_en' => $words, 'modesty_changes' => [], 'colors' => [], 'pattern' => null, 'material' => null, 'style' => null,
        ];

        $result = $this->ai->json(
            'design_look_plan',
            $store,
            'You are the head designer and pattern cutter of a Saudi couture house. You read hand sketches like technical flats, describe fabrics precisely and know what each cloth does when it is cut, '
                .'and you write in short factual English for an image model. What is drawn or written is followed to the letter; you design only what was left to you.',
            implode("\n", [
                'Pictures, in order: '.($order ? implode('; ', $order) : 'none').'.',
                'The merchant wrote (Arabic or English): «'.$words.'»',
                'Designs to make: '.max(1, min(4, $request->variants_count)).'.',
                self::DESIGN_BRIEF,
                'Return:',
                '- cut_open: as above.',
                '- garment_en: what the garment is, in a few words (e.g. "long fitted evening dress").',
                '- title_ar: the same as a short Arabic product title, 2–5 words (e.g. "فستان سهرة طويل بأكمام منفوخة").',
                '- construction_en: the FRONT: silhouette and fit, neckline, sleeves and cuffs, waist, length and hem, seams, panels and drape. At most 80 words, as sketched or as she wrote it; when cut_open, your design in 90 to 130 words, beginning with its hero feature.',
                '- designs_en: when cut_open and more than one design is to be made, one construction per design, written like construction_en, the first being construction_en itself: different pieces of ONE collection (another garment type or silhouette and another placement of the decoration each time; the same fabric, palette and DNA). [] otherwise.',
                '- back_en: at most 40 words on the back as sketched, or "" when there is no back sketch.',
                '- fabric_en: at most 60 words describing the fabric photos: 2–4 base colours with hex, the motif in words and its scale on a body in cm, sheen, sequins or beads and their density, sheer or opaque. "" when there is no fabric photo; then take the fabric from her words.',
                '- intent_en: her request in one English sentence.',
                '- modesty_changes: the smallest changes needed for modest Saudi styling when the sketch is revealing (e.g. "line the sheer bodice"), else [].',
                '- colors (1–3), pattern, material, style: the closest keys from these lists — colors: '.implode(', ', array_keys(Vocabulary::colors()))
                    .'; pattern: '.implode(', ', array_keys(Vocabulary::patterns())).'; material: '.implode(', ', array_keys(Vocabulary::materials()))
                    .'; style: '.implode(', ', array_keys(Vocabulary::styles())).'.',
            ]),
            [
                'type' => 'object',
                'properties' => [
                    'cut_open' => ['type' => 'boolean'],
                    'garment_en' => ['type' => 'string'],
                    'title_ar' => ['type' => 'string'],
                    'construction_en' => ['type' => 'string'],
                    'designs_en' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'back_en' => ['type' => 'string'],
                    'fabric_en' => ['type' => 'string'],
                    'intent_en' => ['type' => 'string'],
                    'modesty_changes' => ['type' => 'array', 'items' => ['type' => 'string']],
                    // No enums: Gemini caps schema complexity. The keys are listed in the prompt and checked after.
                    'colors' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'pattern' => ['type' => 'string'],
                    'material' => ['type' => 'string'],
                    'style' => ['type' => 'string'],
                ],
                'required' => ['cut_open', 'garment_en', 'title_ar', 'construction_en', 'designs_en', 'back_en', 'fabric_en', 'intent_en', 'modesty_changes', 'colors', 'pattern', 'material', 'style'],
            ],
            $fallback,
            $inline,
            $request->user_id,
        );

        $plan = [...$fallback(), ...$result->data, 'from_model' => $result->fromModel];
        // Only known vocabulary reaches the quality gate.
        $plan['colors'] = array_values(array_slice(array_intersect((array) $plan['colors'], array_keys(Vocabulary::colors())), 0, 3));
        foreach (['pattern' => Vocabulary::patterns(), 'material' => Vocabulary::materials(), 'style' => Vocabulary::styles()] as $key => $list) {
            $plan[$key] = is_string($plan[$key]) && isset($list[$plan[$key]]) ? $plan[$key] : null;
        }
        // A front sketch is a cut already decided, whatever the planner says.
        $plan['cut_open'] = $plan['cut_open'] === true && ! $images->contains('role', 'sketch_front');
        $plan['designs_en'] = $plan['cut_open'] ? array_values(array_filter((array) $plan['designs_en'], fn ($d) => is_string($d) && trim($d) !== '')) : [];
        $plan['modesty_changes'] = array_values(array_filter((array) $plan['modesty_changes'], 'is_string'));
        // Made as written: the studio chat changes nothing it was not asked to.
        if ($request->studio_conversation_id && ! config('mojo.chat_advice')) {
            $plan['modesty_changes'] = [];
        }

        return $plan;
    }

    /**
     * The pictures in the order they are sent, each with its label. The back
     * view starts from the front already made, so both show one garment.
     *
     * @param  Collection<int, DesignRequestImage>  $images
     * @return list<array{path: string, label: string}>
     */
    public function references(Collection $images, string $view, ?string $frontPath = null): array
    {
        $refs = [];
        if ($view === 'back' && $frontPath) {
            $refs[] = ['path' => $frontPath, 'label' => 'THE GARMENT, already photographed from the front: the same dress, the same fabric and the same model. Show exactly this, from behind.'];
        }

        $count = ['fabric' => 0];
        $fabrics = $images->where('role', 'fabric')->count();
        foreach ($images as $image) {
            // The back view works from the front already made and the back sketch.
            if ($view === 'back' && $image->role === 'sketch_front' && $images->contains('role', 'sketch_back')) {
                continue;
            }
            $label = self::LABELS[$image->role];
            if ($image->role === 'fabric') {
                $count['fabric']++;
                $label = str_replace('FABRIC SWATCH', sprintf('FABRIC SWATCH %d of %d', $count['fabric'], $fabrics), $label);
            }
            $refs[] = ['path' => $image->path, 'label' => $label];
        }

        return $refs;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @param  Collection<int, DesignRequestImage>  $images
     */
    public function prompt(DesignRequest $request, array $plan, Collection $images, string $view, int $variant): string
    {
        $presentation = $request->presentation ?? [];
        $mode = $presentation['mode'] ?? 'model';
        $hasSketch = $images->contains(fn ($i) => str_starts_with($i->role, 'sketch_'));
        $hasInspiration = $images->contains('role', 'inspiration');
        $hasFabric = $images->contains('role', 'fabric');
        $garment = trim((string) ($plan['garment_en'] ?? '')) ?: 'the garment';
        $background = self::BACKGROUNDS[$presentation['background'] ?? 'studio'] ?? self::BACKGROUNDS['studio'];
        $designed = ($plan['cut_open'] ?? false) === true;
        // Several designs of one collection: each image is its own piece, shown the same way.
        $collection = count($plan['designs_en'] ?? []) > 1;
        $construction = $collection ? ($plan['designs_en'][$variant % count($plan['designs_en'])]) : (string) ($plan['construction_en'] ?? '');
        $pose = match (true) {
            $view === 'back' => 'seen from directly behind, standing straight',
            $designed && ($collection || $variant % count(self::POSES) === 0) => self::DESIGNED_POSE,
            default => self::POSES[$variant % count(self::POSES)],
        };

        $subject = match ($mode) {
            'mannequin' => "the {$garment} on an invisible ghost mannequin, full length from shoulders to hem with both sleeves fully visible, natural 3D volume, no visible mannequin, body or hanger",
            'flat' => "the {$garment} laid flat and neatly styled on a clean surface, seen from directly above, the whole garment in frame",
            default => DesignerPrompt::MODEL.' wearing the '.$garment.', '.$pose.', '.match ($presentation['face'] ?? 'cropped') {
                'shown' => 'her face visible: '.DesignerPrompt::FACE.', dark hair in a neat low bun',
                'hijab' => 'wearing a neatly wrapped plain hijab in a colour that complements the dress, her face visible: '.DesignerPrompt::FACE,
                default => 'framed from the chin down so her face is out of the frame',
            }.'; the whole garment visible from neckline to hem, sleeves uncropped',
        };

        $lines = ['Create a NEW photorealistic e-commerce photograph of '.$subject.'.'];

        if ($hasSketch) {
            $lines[] = 'GARMENT — the sketches are a technical flat and the source of truth for construction: '.trim((string) ($plan['construction_en'] ?? ''))
                .' Follow the silhouette, proportions, neckline depth, sleeve volume and cuffs, waist and hip fit, length, hem and seam lines exactly as drawn. '
                .'The drawing is only a plan: render no pen or marker lines, no paper and no stick figure, and none of the marker\'s colour appears on the garment.';
            if ($view === 'back') {
                $lines[] = 'BACK: '.(trim((string) ($plan['back_en'] ?? '')) ?: 'as in the back sketch').'.';
            }
        } elseif ($designed) {
            $lines[] = 'GARMENT — a couture design; its cut is the subject of the photograph. Build every line of it exactly as specified: '.trim($construction)
                .' The first feature named is the hero and must be unmistakable at first glance. Show real pattern cutting: seams that shape the body, folds that start and end where they are described, and cloth that hangs with its true weight. '
                .'Do not simplify it into a plain dress with a round neck, tight sleeves and a straight skirt.';
        } else {
            $lines[] = 'GARMENT: '.(trim((string) ($plan['construction_en'] ?? '')) ?: trim($request->prompt)).'.';
        }

        if ($hasInspiration) {
            $lines[] = 'INSPIRATION — the inspiration photo is another garment: take its embroidery motifs, technique and colours onto THIS design, placed as described above. '
                .'Its silhouette, neckline, sleeves, cape and layout must NOT appear; the result must not look like a copy of it.';
        }

        if ($hasFabric) {
            $lines[] = 'FABRIC — the swatch photos are the source of truth for the material; the entire garment is this fabric: '.trim((string) ($plan['fabric_en'] ?? ''))
                .' Reproduce its exact colours, motif and the motif\'s scale on the body, sheen, and sequin or bead density and sparkle; the pattern flows continuously across seams and follows the drape. '
                .'Do not recolour, simplify, enlarge, tile or mirror it, and do not copy the swatch\'s folds, framing or light. If the fabric is sheer, back it with an opaque lining in a matching skin-neutral tone.';
        } elseif (trim((string) ($plan['fabric_en'] ?? '')) !== '') {
            $lines[] = 'FABRIC: '.trim((string) $plan['fabric_en']).'.';
        }

        $lines[] = 'MERCHANT INTENT: '.(trim((string) ($plan['intent_en'] ?? '')) ?: trim($request->prompt));
        $lines[] = 'Her own words (for meaning only, never to be written in the image): «'.trim($request->prompt).'»';

        $changes = array_values(array_filter((array) ($plan['modesty_changes'] ?? []), 'is_string'));
        $lines[] = $changes
            ? 'Modest Saudi styling: make only these changes, and nothing more: '.implode('; ', $changes).'. Everything else exactly as sketched.'
            : 'Modest Saudi styling, as the design already is.';

        $lines[] = 'SETTING: '.$background.'; soft diffused key light from 45° with gentle fill so the fabric\'s texture and sparkle read clearly without blowing out; 85 mm lens at eye level.';
        $lines[] = 'QUALITY: a finished, well-made garment with realistic seams and hem; a plain photograph with no text, logos, labels or watermark; no belts, trims, beads, jewellery or accessories that neither the sketch, the garment description nor her words include.';

        return implode("\n", $lines);
    }
}
