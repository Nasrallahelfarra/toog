import { CalendarHeart, Check, Ruler, Scissors, ShieldCheck, Sparkles, TrendingUp } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { toneClasses } from '@/components/mojo/tone';
import type { Tone } from '@/components/mojo/tone';
import { useI18n } from '@/hooks/use-i18n';
import { cn } from '@/lib/utils';
import { useChat } from './chat-context';
import type { BubbleKind, SuggestionBubble } from './types';

const MAX_BUBBLES = 4;

// The icon and the title carry the kind; the edge colour only supports them
// (the tones are not distinct enough on their own in dark mode).
const KINDS: Record<BubbleKind, { icon: LucideIcon; tone: Tone; edge: string }> = {
    market: { icon: TrendingUp, tone: 'info', edge: 'border-s-info' },
    fabric: { icon: Scissors, tone: 'gold', edge: 'border-s-gold' },
    cut: { icon: Scissors, tone: 'gold', edge: 'border-s-gold' },
    modesty: { icon: ShieldCheck, tone: 'success', edge: 'border-s-success' },
    occasion: { icon: CalendarHeart, tone: 'navy', edge: 'border-s-primary' },
    production: { icon: Ruler, tone: 'neutral', edge: 'border-s-muted-foreground/40' },
    concept: { icon: Sparkles, tone: 'gold', edge: 'border-s-gold' },
};

/** Kinds whose chip starts a design rather than changing the brief. */
const DESIGNS: BubbleKind[] = ['occasion', 'concept'];

function Bubble({ bubble, applied }: { bubble: SuggestionBubble; applied: boolean }) {
    const { t } = useI18n();
    const b = t.studioChat.bubbles;
    const { say, locked } = useChat();
    const kind = KINDS[bubble.kind] ?? KINDS.concept;
    const tone = toneClasses[kind.tone];
    const Icon = kind.icon;
    // A production tip is advice only.
    const apply = bubble.kind === 'production' ? null : bubble.apply?.trim() || null;
    const evidence = bubble.evidence?.trim() || null;

    return (
        <li className={cn('bg-card flex w-full max-w-[320px] flex-col gap-2 rounded-xl border border-s-[3px] p-3', kind.edge)}>
            <div className="flex items-center gap-2">
                <span className={cn('flex size-7 shrink-0 items-center justify-center rounded-lg', tone.soft, tone.text)}>
                    <Icon className="size-4" />
                </span>
                <h4 className="min-w-0 truncate text-[11px] leading-4 font-bold">{bubble.title || b.kinds[bubble.kind] || b.kinds.concept}</h4>
            </div>
            <p dir="auto" className="line-clamp-3 text-[13px] leading-6">
                {bubble.text}
            </p>
            {evidence && (
                // What the note stands on: quiet, so it never competes with the note itself.
                <p dir="auto" title={evidence} className="text-muted-foreground line-clamp-2 text-[11px] leading-[1.6]">
                    <span className="font-medium">{b.basedOn}:</span> {evidence}
                </p>
            )}
            <div className="mt-auto flex min-h-7 items-center justify-between gap-2">
                <span className="text-muted-foreground min-w-0 truncate text-[11px]">{b.sources[bubble.source] ?? ''}</span>
                {apply &&
                    (applied ? (
                        <span className="text-success flex shrink-0 items-center gap-1 text-xs font-medium">
                            <Check className="size-3.5" />
                            {b.applied}
                        </span>
                    ) : (
                        <button
                            type="button"
                            disabled={locked}
                            onClick={() => say(apply)}
                            className="bg-gold-soft text-gold-foreground dark:text-gold hover:ring-gold/40 relative min-h-7 shrink-0 cursor-pointer rounded-full px-3 text-xs font-semibold transition-shadow hover:ring-2 disabled:cursor-not-allowed disabled:opacity-50 pointer-coarse:after:absolute pointer-coarse:after:-inset-2"
                        >
                            {DESIGNS.includes(bubble.kind) ? b.design : b.apply}
                        </button>
                    ))}
            </div>
        </li>
    );
}

/** The assistant's side notes under a reply: market, fabric and cut, modesty, occasion, production, a concept. */
export function SuggestionBubbles({ bubbles, applied }: { bubbles: SuggestionBubble[]; applied: Set<string> }) {
    if (bubbles.length === 0) return null;

    return (
        <ul className="flex flex-wrap gap-2">
            {bubbles.slice(0, MAX_BUBBLES).map((bubble, i) => (
                <Bubble key={`${bubble.kind}-${i}`} bubble={bubble} applied={!!bubble.apply && applied.has(bubble.apply.trim())} />
            ))}
        </ul>
    );
}
