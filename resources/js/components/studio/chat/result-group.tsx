import { AlertTriangle, Check, Columns2, Download, Heart, Loader2, PenLine, RefreshCw, WandSparkles } from 'lucide-react';
import { motion, useReducedMotion } from 'motion/react';
import { useState } from 'react';
import { aspectClass } from '@/components/studio/design-card';
import { Elapsed, isGenerating, lookSlots } from '@/components/studio/look/look-request-card';
import type { Slot } from '@/components/studio/look/look-request-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { tr, useI18n } from '@/hooks/use-i18n';
import type { Dictionary } from '@/i18n';
import { cn } from '@/lib/utils';
import { useChat } from './chat-context';
import type { ChatRequest } from './types';

/** The viewer's key of a generated image. */
export const designKey = (id: number) => `design-${id}`;

/** Desktop columns, one per image up to four; a tile never grows past 280px. */
const COLUMNS = ['', 'md:grid-cols-[minmax(0,280px)]', 'md:grid-cols-[repeat(2,minmax(0,280px))]', 'md:grid-cols-[repeat(3,minmax(0,280px))]', 'md:grid-cols-[repeat(4,minmax(0,280px))]'];

/** Captions of a request's slots: «النسخة 2», with the view when the back is drawn too. */
export function slotLabels(t: Dictionary, request: ChatRequest, count: number) {
    const r = t.studio.look.results;
    const back = request.presentation?.back_view ?? false;

    return {
        caption: (slot: Slot) => (back ? `${tr(r.variant, { n: slot.variant })} · ${r.views[slot.view]}` : count > 1 ? tr(r.variant, { n: slot.variant }) : r.views[slot.view]),
        editLabel: (slot: Slot) => `${tr(t.studioChat.composer.editing, { n: slot.variant })}${back ? ` · ${r.views[slot.view]}` : ''}`,
    };
}

function IconAction({ label, onClick, href, active, children }: { label: string; onClick?: () => void; href?: string; active?: boolean; children: React.ReactNode }) {
    const className = cn(
        'text-muted-foreground hover:bg-muted hover:text-foreground flex size-9 shrink-0 cursor-pointer items-center justify-center rounded-lg transition-colors pointer-coarse:size-11',
        active && 'bg-success-soft text-success hover:bg-success-soft hover:text-success',
    );

    return (
        <Tooltip>
            <TooltipTrigger asChild>
                {href ? (
                    <a href={href} aria-label={label} className={className}>
                        {children}
                    </a>
                ) : (
                    <button type="button" onClick={onClick} aria-label={label} aria-pressed={active === undefined ? undefined : active} className={className}>
                        {children}
                    </button>
                )}
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}

function ResultTile({ request, slot, caption, editLabel, selected, alone, onSelect }: { request: ChatRequest; slot: Slot; caption: string; editLabel: string; selected: boolean; alone: boolean; onSelect: () => void }) {
    const { t } = useI18n();
    const r = t.studio.look.results;
    const d = t.studio.design;
    const { thread, edit, openImage, compare } = useChat();
    const reduced = useReducedMotion();
    const design = slot.design;

    if (!design) return null;

    const approved = design.status === 'approved';
    const comparable = (request.images?.length ?? 0) > 0 || !!request.parent;

    return (
        <motion.div
            initial={reduced ? false : { opacity: 0, scale: 0.94 }}
            animate={{ opacity: 1, scale: 1 }}
            transition={{ duration: 0.35, ease: [0.22, 1, 0.36, 1] }}
            // Any use of a tile makes it the one the next-step chips act on.
            onClickCapture={onSelect}
            className={cn('bg-card min-w-0 shrink-0 snap-center overflow-hidden rounded-2xl border transition-shadow md:w-auto', alone ? 'w-full' : 'w-[72%]', selected ? 'border-gold ring-gold ring-2' : 'border-border/70')}
        >
            <div className={cn('bg-muted relative overflow-hidden', aspectClass[design.aspect_ratio ?? request.aspect_ratio] ?? 'aspect-[3/4]')}>
                <button type="button" onClick={() => openImage(designKey(design.id))} aria-label={r.open} className="block size-full cursor-zoom-in">
                    <img src={design.image_url} alt={design.title ?? caption} loading="lazy" draggable={false} className="size-full object-cover" />
                </button>
                <span className="pointer-events-none absolute start-2 top-2 rounded-full bg-black/55 px-2 py-0.5 text-[11px] font-medium text-white backdrop-blur">{caption}</span>
                <button
                    type="button"
                    onClick={() => thread.patchDesign(design.id, { is_favorite: !design.is_favorite })}
                    aria-label={design.is_favorite ? d.unfavorite : d.favorite}
                    aria-pressed={!!design.is_favorite}
                    className="absolute end-1.5 top-1.5 flex size-9 cursor-pointer items-center justify-center rounded-full bg-black/40 text-white backdrop-blur transition-transform hover:scale-105 pointer-coarse:size-11"
                >
                    <Heart className={cn('size-4', design.is_favorite && 'fill-rose-400 text-rose-400')} />
                </button>
                {approved && (
                    <span className="bg-success pointer-events-none absolute start-2 bottom-2 flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium text-white shadow">
                        <Check className="size-3" />
                        {r.approved}
                    </span>
                )}
            </div>
            <div className="space-y-1 p-2">
                <Button type="button" variant="soft" className="h-10 w-full pointer-coarse:h-11" onClick={() => edit({ designId: design.id, label: editLabel, imageUrl: design.image_url })}>
                    <PenLine className="size-4" />
                    {t.studioChat.results.edit}
                </Button>
                <div className="flex items-center justify-around gap-0.5">
                    <IconAction label={approved ? r.approved : r.approve} active={approved} onClick={() => thread.patchDesign(design.id, { status: approved ? 'draft' : 'approved' })}>
                        <Check className="size-4" />
                    </IconAction>
                    <IconAction label={r.download} href={`/store/designs/${design.id}/download`}>
                        <Download className="size-4" />
                    </IconAction>
                    {comparable && (
                        <IconAction label={r.compare} onClick={() => compare({ request, slot, caption })}>
                            <Columns2 className="size-4" />
                        </IconAction>
                    )}
                </div>
            </div>
        </motion.div>
    );
}

/** An image that has not arrived: waiting its turn, being drawn (with the time so far), or failed. */
function PendingTile({ request, slot, caption, alone }: { request: ChatRequest; slot: Slot; caption: string; alone: boolean }) {
    const { t } = useI18n();
    const r = t.studio.look.results;
    const { thread } = useChat();

    return (
        <div
            role="status"
            className={cn(
                'relative flex min-w-0 shrink-0 snap-center flex-col items-center justify-center gap-2 overflow-hidden rounded-2xl border p-3 text-center text-xs md:w-auto',
                alone ? 'w-full' : 'w-[72%]',
                aspectClass[request.aspect_ratio] ?? 'aspect-[3/4]',
                slot.state === 'failed' ? 'bg-danger-soft/60 border-danger/20 text-danger' : 'bg-muted/60 text-muted-foreground border-transparent',
                slot.state === 'generating' && 'shimmer',
            )}
        >
            <span className="absolute start-2 top-2 rounded-full bg-black/40 px-2 py-0.5 text-[11px] font-medium text-white">{caption}</span>
            {slot.state === 'generating' && (
                <>
                    <WandSparkles className="text-primary size-6 animate-pulse" />
                    <span className="text-foreground font-medium">{r.generating}</span>
                    <Elapsed since={request.created_at} />
                </>
            )}
            {slot.state === 'waiting' && (
                <>
                    <Loader2 className="size-5 animate-spin opacity-60" />
                    <span>{r.waiting}</span>
                </>
            )}
            {slot.state === 'failed' && (
                <>
                    <AlertTriangle className="size-5" />
                    <span className="leading-relaxed font-medium">{r.failed}</span>
                    {!isGenerating(request) && (
                        <Button type="button" size="sm" variant="outline" className="bg-card h-10 pointer-coarse:h-11" onClick={() => thread.retryRequest(request.id)}>
                            <RefreshCw className="size-3.5" />
                            {r.retry}
                        </Button>
                    )}
                </>
            )}
        </div>
    );
}

/**
 * A generation inside the thread: one card per request, one tile per image
 * as it arrives. Phones swipe the tiles sideways; wider screens lay them in
 * columns. Under a finished group, the next steps act on the chosen tile.
 */
export function ResultGroup({ request }: { request: ChatRequest }) {
    const { t } = useI18n();
    const c = t.studioChat.results;
    const look = t.studio.look;
    const { thread, say, locked, advice } = useChat();
    const [chosen, setChosen] = useState<number | null>(null);
    const slots = lookSlots(request);
    const labels = slotLabels(t, request, slots.length);
    const generating = isGenerating(request);
    const done = slots.filter((slot) => slot.design);
    const selected = done.find((slot) => slot.design?.id === chosen) ?? done[0] ?? null;
    const failedWhole = !generating && done.length === 0;

    return (
        <section id={`request-${request.id}`} className="bg-card/60 w-full scroll-mt-4 space-y-3 overflow-hidden rounded-2xl border border-border/70 p-3">
            <header className="flex items-center justify-between gap-2">
                <div className="text-muted-foreground flex min-w-0 items-center gap-2 text-xs">
                    {request.parent ? (
                        <>
                            <img src={request.parent.image_url} alt="" className="size-8 shrink-0 rounded-lg object-cover" />
                            <span className="truncate">{tr(c.refinementOf, { title: request.parent.title })}</span>
                        </>
                    ) : (
                        <>
                            <WandSparkles className="text-gold-foreground dark:text-gold size-4 shrink-0" />
                            <span className="truncate">
                                {request.presentation ? [look.composer.modes[request.presentation.mode], ...(request.presentation.mode === 'model' ? [look.composer.faces[request.presentation.face]] : [])].join(' · ') : (request.title ?? t.studio.form.types.look)}
                            </span>
                        </>
                    )}
                </div>
                {generating ? (
                    <Badge variant="info">
                        <Loader2 className="animate-spin" />
                        <span className="num" dir="ltr">
                            {done.length}/{slots.length}
                        </span>
                    </Badge>
                ) : (
                    request.status === 'failed' && <Badge variant="danger">{t.studio.requests.status.failed}</Badge>
                )}
            </header>

            {failedWhole ? (
                <div className="bg-danger-soft text-danger flex flex-wrap items-center justify-between gap-3 rounded-xl px-3 py-2.5 text-sm">
                    <span className="flex min-w-0 items-center gap-2">
                        <AlertTriangle className="size-4 shrink-0" />
                        <span className="min-w-0">{request.error || c.failedRequest}</span>
                    </span>
                    <Button type="button" size="sm" variant="outline" className="bg-card text-foreground h-10 pointer-coarse:h-11" onClick={() => thread.retryRequest(request.id)}>
                        <RefreshCw className="size-3.5" />
                        {look.results.retry}
                    </Button>
                </div>
            ) : (
                <div className={cn('-mx-3 flex snap-x snap-mandatory gap-3 overflow-x-auto px-3 pb-1 md:mx-0 md:grid md:snap-none md:overflow-visible md:px-0 md:pb-0', COLUMNS[Math.min(slots.length, 4)])}>
                    {slots.map((slot) =>
                        slot.design ? (
                            <ResultTile
                                key={slot.key}
                                request={request}
                                slot={slot}
                                caption={labels.caption(slot)}
                                editLabel={labels.editLabel(slot)}
                                selected={advice && done.length > 1 && selected?.key === slot.key}
                                alone={slots.length === 1}
                                onSelect={() => setChosen(slot.design?.id ?? null)}
                            />
                        ) : (
                            <PendingTile key={slot.key} request={request} slot={slot} caption={labels.caption(slot)} alone={slots.length === 1} />
                        ),
                    )}
                </div>
            )}

            {advice && !generating && selected?.design && (
                <div className="flex flex-wrap items-center gap-2">
                    {done.length > 1 && (
                        <div role="radiogroup" aria-label={c.nextFor} className="flex items-center gap-1.5">
                            <span className="text-muted-foreground text-[11px]">{c.nextFor}</span>
                            {done.map((slot) => (
                                <button
                                    key={slot.key}
                                    type="button"
                                    role="radio"
                                    aria-checked={selected.key === slot.key}
                                    aria-label={tr(c.select, { label: labels.caption(slot) })}
                                    title={labels.caption(slot)}
                                    onClick={() => setChosen(slot.design?.id ?? null)}
                                    className="flex size-9 shrink-0 cursor-pointer items-center justify-center rounded-full pointer-coarse:size-11"
                                >
                                    <img
                                        src={slot.design?.image_url}
                                        alt=""
                                        className={cn('size-8 rounded-full border-2 object-cover transition-opacity', selected.key === slot.key ? 'border-gold' : 'border-transparent opacity-60 hover:opacity-100')}
                                    />
                                </button>
                            ))}
                        </div>
                    )}
                    {[c.next.pose, c.next.back, c.next.color].map((step) => (
                        <button
                            key={step}
                            type="button"
                            disabled={locked}
                            onClick={() => selected.design && say(step, selected.design.id)}
                            className="bg-card hover:border-primary/40 hover:bg-primary/5 min-h-9 cursor-pointer rounded-full border px-3.5 text-xs font-medium transition-colors disabled:cursor-not-allowed disabled:opacity-50 pointer-coarse:min-h-11"
                        >
                            {step}
                        </button>
                    ))}
                </div>
            )}
        </section>
    );
}
