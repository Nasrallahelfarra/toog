import { Link } from '@inertiajs/react';
import { Check, ChevronLeft, ChevronRight, Download, Heart, Images, PenLine } from 'lucide-react';
import { useRef } from 'react';
import { CompareSlider } from '@/components/studio/compare-slider';
import { aspectClass } from '@/components/studio/design-card';
import { CompareRow, lookSlots } from '@/components/studio/look/look-request-card';
import type { Slot } from '@/components/studio/look/look-request-card';
import type { LookRole } from '@/components/studio/look/types';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { useI18n } from '@/hooks/use-i18n';
import { cn } from '@/lib/utils';
import { useChat } from './chat-context';
import { attachmentKey } from './message';
import { designKey, slotLabels } from './result-group';
import type { ChatMessage, ChatRequest, ViewerImage } from './types';

/** Every picture of the conversation in thread order: what the user attached and what was generated. */
export function useViewerImages(messages: ChatMessage[]): ViewerImage[] {
    const { t } = useI18n();
    const roles = t.studio.look.roles;
    const images: ViewerImage[] = [];

    for (const message of messages) {
        for (const image of message.images ?? []) {
            images.push({ key: attachmentKey(message.id, image.id), url: image.url, caption: roles[image.role as LookRole] ?? '', design: null, editLabel: null });
        }

        if (message.request) {
            const slots = lookSlots(message.request);
            const labels = slotLabels(t, message.request, slots.length);

            for (const slot of slots) {
                if (slot.design) {
                    images.push({ key: designKey(slot.design.id), url: slot.design.image_url, caption: labels.caption(slot), design: slot.design, editLabel: labels.editLabel(slot) });
                }
            }
        }
    }

    return images;
}

const action = 'flex min-h-11 cursor-pointer items-center gap-2 rounded-full bg-white/10 px-4 text-sm font-medium text-white transition-colors hover:bg-white/20';

/**
 * The conversation's pictures full screen. A swipe, the arrow keys or the
 * side buttons move between them; a generated result keeps its actions.
 */
export function ImageViewer({ images, current, open, onOpenChange, onChange }: { images: ViewerImage[]; current: string | null; open: boolean; onOpenChange: (open: boolean) => void; onChange: (key: string) => void }) {
    const { t, tr, isRtl } = useI18n();
    const v = t.studioChat.viewer;
    const r = t.studio.look.results;
    const d = t.studio.design;
    const { thread, edit } = useChat();
    const startX = useRef<number | null>(null);
    const index = current === null ? -1 : images.findIndex((image) => image.key === current);
    const image = index >= 0 ? images[index] : null;
    const design = image?.design ?? null;
    const approved = design?.status === 'approved';

    const go = (step: 1 | -1) => {
        const next = images[index + step];
        if (next) onChange(next.key);
    };

    // Pictures run in reading order: in Arabic the next one is to the left.
    const onKeyDown = (event: React.KeyboardEvent) => {
        if (event.key === 'ArrowLeft') go(isRtl ? 1 : -1);
        if (event.key === 'ArrowRight') go(isRtl ? -1 : 1);
    };

    const onPointerUp = (event: React.PointerEvent) => {
        if (startX.current === null) return;
        const moved = event.clientX - startX.current;
        startX.current = null;
        if (Math.abs(moved) < 48) return;
        // A swipe towards the reading start brings the next picture.
        const forward = isRtl ? moved > 0 : moved < 0;
        go(forward ? 1 : -1);
    };

    return (
        <Dialog open={open && image !== null} onOpenChange={onOpenChange}>
            <DialogContent
                onKeyDown={onKeyDown}
                className="top-0 left-0 flex h-dvh max-h-none w-full max-w-none translate-x-0 translate-y-0 flex-col gap-0 overflow-hidden rounded-none border-0 bg-black p-0 text-white shadow-none sm:max-w-none [&>button:last-child]:end-3 [&>button:last-child]:top-2 [&>button:last-child]:rounded-full [&>button:last-child]:bg-white/10 [&>button:last-child]:p-3 [&>button:last-child]:opacity-100"
            >
                <DialogHeader className="h-14 shrink-0 flex-row items-center gap-3 px-4 pe-16 text-start sm:text-start">
                    <DialogTitle className="num shrink-0 text-sm font-medium">{tr(v.counter, { i: index + 1, n: images.length })}</DialogTitle>
                    <DialogDescription className="min-w-0 truncate text-sm text-white/70">{image?.caption || v.title}</DialogDescription>
                </DialogHeader>

                <div
                    className="relative min-h-0 flex-1 touch-pan-y select-none"
                    onPointerDown={(event) => {
                        startX.current = event.clientX;
                    }}
                    onPointerUp={onPointerUp}
                    onPointerCancel={() => {
                        startX.current = null;
                    }}
                >
                    {image && <img key={image.key} src={image.url} alt={image.caption} draggable={false} className="animate-in fade-in absolute inset-0 size-full object-contain duration-200" />}

                    {index > 0 && (
                        <button type="button" onClick={() => go(-1)} aria-label={v.previous} className="absolute start-2 top-1/2 flex size-11 -translate-y-1/2 cursor-pointer items-center justify-center rounded-full bg-black/50 text-white backdrop-blur transition-colors hover:bg-black/70">
                            <ChevronLeft className="size-5 rtl:-scale-x-100" />
                        </button>
                    )}
                    {index < images.length - 1 && (
                        <button type="button" onClick={() => go(1)} aria-label={v.next} className="absolute end-2 top-1/2 flex size-11 -translate-y-1/2 cursor-pointer items-center justify-center rounded-full bg-black/50 text-white backdrop-blur transition-colors hover:bg-black/70">
                            <ChevronRight className="size-5 rtl:-scale-x-100" />
                        </button>
                    )}
                </div>

                {design && image && (
                    <footer className="flex shrink-0 flex-wrap items-center justify-center gap-2 px-3 pt-3 pb-[max(12px,env(safe-area-inset-bottom))]">
                        <button
                            type="button"
                            className={cn(action, 'bg-gold text-gold-foreground hover:bg-gold/90')}
                            onClick={() => {
                                edit({ designId: design.id, label: image.editLabel ?? image.caption, imageUrl: design.image_url });
                                onOpenChange(false);
                            }}
                        >
                            <PenLine className="size-4" />
                            {t.studioChat.results.edit}
                        </button>
                        <button type="button" aria-pressed={approved} className={cn(action, approved && 'bg-success hover:bg-success/90')} onClick={() => thread.patchDesign(design.id, { status: approved ? 'draft' : 'approved' })}>
                            <Check className="size-4" />
                            {approved ? r.approved : r.approve}
                        </button>
                        <button type="button" aria-pressed={!!design.is_favorite} aria-label={design.is_favorite ? d.unfavorite : d.favorite} className={cn(action, 'px-3.5')} onClick={() => thread.patchDesign(design.id, { is_favorite: !design.is_favorite })}>
                            <Heart className={cn('size-4', design.is_favorite && 'fill-rose-400 text-rose-400')} />
                        </button>
                        <a href={`/store/designs/${design.id}/download`} aria-label={r.download} className={cn(action, 'px-3.5')}>
                            <Download className="size-4" />
                        </a>
                        <Link href="/store/library" aria-label={v.library} title={v.library} className={cn(action, 'px-3.5')}>
                            <Images className="size-4" />
                        </Link>
                    </footer>
                )}
            </DialogContent>
        </Dialog>
    );
}

export type CompareView = { request: ChatRequest; slot: Slot; caption: string };

/** «قارن»: an edit against the image it came from, or a look beside its sketch and fabric. */
export function CompareDialog({ view, open, onOpenChange }: { view: CompareView | null; open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useI18n();
    const v = t.studioChat.viewer;
    const design = view?.slot.design ?? null;
    const parent = view?.request.parent ?? null;

    return (
        <Dialog open={open && design !== null} onOpenChange={onOpenChange}>
            <DialogContent className="sm:max-w-3xl">
                <DialogHeader className="text-start sm:text-start">
                    <DialogTitle>{parent ? t.studio.editor.compareTitle : v.compareTitle}</DialogTitle>
                    <DialogDescription>{parent ? t.studio.editor.compareHint : v.compareHint}</DialogDescription>
                </DialogHeader>
                {view &&
                    design &&
                    (parent ? (
                        <CompareSlider before={parent.image_url} after={design.image_url} className={cn('mx-auto max-h-[70dvh]', aspectClass[design.aspect_ratio ?? view.request.aspect_ratio] ?? 'aspect-[3/4]')} />
                    ) : (
                        <CompareRow request={view.request} slot={view.slot} caption={view.caption} />
                    ))}
            </DialogContent>
        </Dialog>
    );
}
