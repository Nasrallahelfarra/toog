import { ChevronDown, CircleCheck, ClipboardList, SlidersHorizontal, WandSparkles } from 'lucide-react';
import { useState } from 'react';
import type { Background, FaceMode, PresentationMode } from '@/components/studio/look/types';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useI18n } from '@/hooks/use-i18n';
import { cn } from '@/lib/utils';
import { useChat } from './chat-context';
import { BRIEF_FIELDS } from './types';
import type { ActionSummary, Brief, ChatMessage } from './types';

const MODES: PresentationMode[] = ['model', 'mannequin', 'flat'];
const FACES: FaceMode[] = ['cropped', 'shown', 'hijab'];
const COUNTS = [1, 2, 3, 4] as const;
const FALLBACK: ActionSummary = { mode: 'model', face: 'cropped', background: 'studio' as Background, back_view: false, variants: 2 };

function Options<T extends string | number>({ label, options, value, onChange, render }: { label: string; options: readonly T[]; value: T; onChange: (value: T) => void; render: (value: T) => string }) {
    return (
        <div className="grid gap-1.5">
            <span className="text-muted-foreground text-[11px] font-medium">{label}</span>
            <div role="radiogroup" aria-label={label} className="flex flex-wrap gap-1.5">
                {options.map((option) => (
                    <button
                        key={option}
                        type="button"
                        role="radio"
                        aria-checked={value === option}
                        onClick={() => onChange(option)}
                        className={cn(
                            'min-h-9 min-w-9 cursor-pointer rounded-full border px-3 text-xs transition-colors pointer-coarse:min-h-11 pointer-coarse:min-w-11',
                            value === option ? 'border-primary bg-primary/5 text-primary font-semibold' : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                        )}
                    >
                        <span className={typeof option === 'number' ? 'num' : undefined}>{render(option)}</span>
                    </button>
                ))}
            </div>
        </div>
    );
}

/** The footer of a proposal: what will be generated, a way to change it, and the button that starts it. */
function Proposal({ message }: { message: ChatMessage }) {
    const { t, tr, locale } = useI18n();
    const b = t.studioChat.brief;
    const look = t.studio.look.composer;
    const { thread, locked } = useChat();
    const [options, setOptions] = useState<ActionSummary>({ ...FALLBACK, ...message.action?.summary });
    const [open, setOpen] = useState(false);
    const executed = message.action?.executed ?? false;
    const confirming = thread.confirming === message.id;

    const total = options.variants * (options.back_view ? 2 : 1);
    const count = total === 1 ? b.summary.one : total === 2 ? b.summary.two : tr(b.summary.many, { n: total });
    const details = [look.modes[options.mode], ...(options.mode === 'model' ? [look.faces[options.face]] : []), ...(options.back_view ? [b.backView] : [])];
    const line = `${count}: ${details.join(locale === 'ar' ? '، ' : ', ')}.`;

    if (executed) {
        return (
            <p className="text-success flex items-center gap-2 border-t px-3.5 py-3 text-sm font-medium">
                <CircleCheck className="size-4 shrink-0" />
                {b.started}
            </p>
        );
    }

    return (
        <div className="space-y-3 border-t px-3.5 py-3">
            <p className="text-sm leading-6">{line}</p>

            {open && (
                <div className="bg-muted/40 grid gap-3 rounded-xl p-3">
                    <Options label={b.count} options={COUNTS} value={options.variants as (typeof COUNTS)[number]} onChange={(variants) => setOptions((o) => ({ ...o, variants }))} render={String} />
                    <Options label={b.presentation} options={MODES} value={options.mode} onChange={(mode) => setOptions((o) => ({ ...o, mode }))} render={(mode) => look.modes[mode]} />
                    {options.mode === 'model' && <Options label={b.face} options={FACES} value={options.face} onChange={(face) => setOptions((o) => ({ ...o, face }))} render={(face) => look.faces[face]} />}
                </div>
            )}

            <div className="flex flex-wrap items-center gap-2">
                <Button type="button" variant="gold" className="h-11 flex-1 px-5 sm:flex-none" disabled={locked || confirming || thread.crowded} onClick={() => void thread.confirm(message, options)}>
                    {confirming ? <Spinner /> : <WandSparkles className="size-4" />}
                    {confirming ? b.starting : b.start}
                </Button>
                <Button type="button" variant="ghost" className="text-muted-foreground h-11 px-3" aria-expanded={open} onClick={() => setOpen((v) => !v)}>
                    <SlidersHorizontal className="size-4" />
                    {b.options}
                </Button>
            </div>
            {/* Two requests are being made already: a third waits for one of them. */}
            {thread.crowded && <p className="text-muted-foreground text-xs">{b.waitGeneration}</p>}
        </div>
    );
}

/** The brief's known fields; a tap on one starts "change it to …" in the composer. */
export function BriefRows({ brief, onPick }: { brief: Brief; onPick?: () => void }) {
    const { t, tr } = useI18n();
    const b = t.studioChat.brief;
    const { prefill } = useChat();
    const fields = BRIEF_FIELDS.filter((field) => (brief[field] ?? '').trim() !== '');

    if (fields.length === 0) {
        return <p className="text-muted-foreground px-3.5 py-3 text-sm">{b.empty}</p>;
    }

    return (
        <ul className="divide-y">
            {fields.map((field) => (
                <li key={field}>
                    <button
                        type="button"
                        title={b.changeHint}
                        onClick={() => {
                            prefill(tr(b.change, { label: b.rows[field] }));
                            onPick?.();
                        }}
                        className="hover:bg-muted/50 grid min-h-10 w-full cursor-pointer grid-cols-[5rem_minmax(0,1fr)] items-baseline gap-3 px-3.5 py-2 text-start transition-colors pointer-coarse:min-h-11"
                    >
                        <span className="text-muted-foreground text-xs">{b.rows[field]}</span>
                        <span dir="auto" className="text-sm leading-6">
                            {brief[field]}
                        </span>
                    </button>
                </li>
            ))}
        </ul>
    );
}

/**
 * «ملخّص التصميم» under the turn that changed it. Only the newest one is
 * open; older ones fold to a line. A proposal adds its footer: what will be
 * generated and the button that starts it.
 */
export function BriefCard({ message, brief, live }: { message: ChatMessage; brief: Brief; live: boolean }) {
    const { t } = useI18n();
    const b = t.studioChat.brief;
    const [open, setOpen] = useState(false);
    const proposal = message.action?.type === 'propose';

    if (!live && !open) {
        return (
            <button type="button" onClick={() => setOpen(true)} aria-expanded={false} className="text-muted-foreground hover:text-foreground flex min-h-9 cursor-pointer items-center gap-1.5 text-xs transition-colors pointer-coarse:min-h-11">
                <ClipboardList className="size-3.5" />
                {b.updated}
                <ChevronDown className="size-3.5" />
            </button>
        );
    }

    return (
        <section id={live ? 'chat-brief-live' : undefined} className="bg-card w-full max-w-md scroll-mt-4 overflow-hidden rounded-2xl border shadow-xs transition-shadow data-[flash=true]:ring-gold/50 data-[flash=true]:ring-2">
            <header className="flex items-center justify-between gap-2 border-b px-3.5 py-2.5">
                <h4 className="flex items-center gap-2 text-sm font-semibold">
                    <ClipboardList className="text-gold-foreground dark:text-gold size-4" />
                    {b.title}
                </h4>
                {!live && (
                    <button type="button" onClick={() => setOpen(false)} aria-expanded aria-label={b.updated} className="text-muted-foreground hover:text-foreground flex size-8 cursor-pointer items-center justify-center rounded-lg pointer-coarse:size-11">
                        <ChevronDown className="size-4 rotate-180" />
                    </button>
                )}
            </header>
            <BriefRows brief={brief} />
            {/* Only the newest proposal can still be started. */}
            {proposal && (live || message.action?.executed) && <Proposal message={message} />}
        </section>
    );
}
