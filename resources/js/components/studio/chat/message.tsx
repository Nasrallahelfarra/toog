import { AlertTriangle, RefreshCw, RotateCw, WandSparkles, X } from 'lucide-react';
import { AnimatePresence, motion, useReducedMotion } from 'motion/react';
import { useEffect, useState } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import type { LookRole } from '@/components/studio/look/types';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { useI18n } from '@/hooks/use-i18n';
import { cn } from '@/lib/utils';
import { BriefCard } from './brief-card';
import { useChat } from './chat-context';
import { QuickReplies } from './quick-replies';
import { SuggestionBubbles } from './suggestion-bubbles';
import type { Brief, ChatMessage, OutgoingMessage } from './types';

/** How long each "what I am doing" label stays before the next one. */
const STAGE_MS = 4000;

/** The viewer's key of a picture the user attached. */
export const attachmentKey = (messageId: number, imageId: number) => `message-${messageId}-image-${imageId}`;

/** The assistant's plain text: `**bold**` and line breaks, nothing else. */
export function RichText({ text, className }: { text: string; className?: string }) {
    return (
        <div className={cn('space-y-0 break-words', className)}>
            {text.split('\n').map((line, i) =>
                line.trim() === '' ? (
                    <div key={i} className="h-3" aria-hidden />
                ) : (
                    <p key={i} dir="auto">
                        {line.split(/(\*\*[^*]+\*\*)/g).map((part, j) =>
                            part.length > 4 && part.startsWith('**') && part.endsWith('**') ? (
                                <strong key={j} className="font-semibold">
                                    {part.slice(2, -2)}
                                </strong>
                            ) : (
                                part
                            ),
                        )}
                    </p>
                ),
            )}
        </div>
    );
}

export function AssistantMark({ pulsing }: { pulsing?: boolean }) {
    return (
        <span className={cn('bg-primary/8 text-primary dark:text-foreground flex size-7 shrink-0 items-center justify-center rounded-lg dark:bg-white/10', pulsing && 'animate-pulse')}>
            <AppLogoIcon className="size-5" />
        </span>
    );
}

export function AssistantName() {
    const { t } = useI18n();

    return (
        <div className="flex items-center gap-2">
            <AssistantMark />
            <span className="text-xs font-semibold">{t.studioChat.assistant}</span>
        </div>
    );
}

/** The assistant at work: its mark pulses beside a label that moves through the stages of a reply. */
export function Thinking({ withImages }: { withImages: boolean }) {
    const { t } = useI18n();
    const s = t.studioChat.thread.stages;
    const reduced = useReducedMotion();
    const stages = withImages ? [s.thinking, s.reading, s.reviewing, s.preparing] : [s.thinking, s.reviewing, s.preparing];
    const last = stages.length - 1;
    const [step, setStep] = useState(0);

    useEffect(() => {
        const timer = window.setInterval(() => setStep((value) => Math.min(value + 1, last)), STAGE_MS);

        return () => window.clearInterval(timer);
    }, [last]);

    return (
        <div className="flex min-h-7 items-center gap-2.5" role="status" aria-live="polite">
            <AssistantMark pulsing />
            <AnimatePresence mode="wait" initial={false}>
                <motion.span key={step} initial={reduced ? false : { opacity: 0, y: 4 }} animate={{ opacity: 1, y: 0 }} exit={reduced ? undefined : { opacity: 0, y: -4 }} transition={{ duration: 0.2 }} className="text-muted-foreground text-sm">
                    {stages[Math.min(step, last)]}
                </motion.span>
            </AnimatePresence>
        </div>
    );
}

type BubbleImage = { key: string; url: string; role: string; viewer: string | null };

/** The user's side of the thread: a soft bubble at the inline end, pictures above the words. */
function UserBubble({ body, images, sending, children }: { body: string | null; images: BubbleImage[]; sending?: boolean; children?: React.ReactNode }) {
    const { t } = useI18n();
    const { openImage } = useChat();
    const roles = t.studio.look.roles;

    return (
        <div className="flex flex-col items-end gap-1.5">
            <div className={cn('bg-primary/8 dark:bg-primary/15 max-w-[85%] space-y-2 rounded-2xl px-3.5 py-2.5 transition-opacity', sending && 'opacity-70', images.length > 0 && 'p-2')}>
                {images.length > 0 && (
                    <ul className="grid w-56 max-w-full grid-cols-2 gap-1.5">
                        {images.map((image) => {
                            const picture = <img src={image.url} alt={roles[image.role as LookRole] ?? ''} loading="lazy" draggable={false} className="size-full object-cover" />;
                            const viewer = image.viewer;

                            return (
                                <li key={image.key} className="bg-muted relative aspect-square overflow-hidden rounded-xl">
                                    {viewer ? (
                                        <button type="button" onClick={() => openImage(viewer)} aria-label={t.studioChat.thread.openImage} className="block size-full cursor-zoom-in">
                                            {picture}
                                        </button>
                                    ) : (
                                        picture
                                    )}
                                    {roles[image.role as LookRole] && (
                                        <span className="pointer-events-none absolute start-1 bottom-1 max-w-[calc(100%-0.5rem)] truncate rounded-full bg-black/60 px-1.5 py-0.5 text-[10px] leading-4 font-medium text-white">{roles[image.role as LookRole]}</span>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                )}
                {body && (
                    <p dir="auto" className={cn('text-[15px] leading-7 break-words whitespace-pre-wrap', images.length > 0 && 'px-1.5 pb-0.5')}>
                        {body}
                    </p>
                )}
            </div>
            {children}
        </div>
    );
}

export function UserMessage({ message }: { message: ChatMessage }) {
    return <UserBubble body={message.body} images={(message.images ?? []).map((image) => ({ key: String(image.id), url: image.url, role: image.role, viewer: attachmentKey(message.id, image.id) }))} />;
}

/** A message on its way, or one that never left: the words stay, with a way to send them again. */
export function OutgoingBubble({ message }: { message: OutgoingMessage }) {
    const { t } = useI18n();
    const c = t.studioChat.thread;
    const { thread } = useChat();
    const failed = message.status === 'failed';

    return (
        <UserBubble body={message.body} sending={!failed} images={message.attachments.map((image) => ({ key: image.key, url: image.preview, role: image.role, viewer: null }))}>
            {failed && (
                <div className="text-danger flex flex-wrap items-center justify-end gap-x-1 text-xs" role="alert">
                    <AlertTriangle className="size-3.5 shrink-0" />
                    <span>{message.error ?? c.notSent}</span>
                    <span aria-hidden>·</span>
                    <button type="button" onClick={() => thread.resend(message.client_id)} className="flex min-h-9 cursor-pointer items-center gap-1 font-semibold underline-offset-4 hover:underline pointer-coarse:min-h-11">
                        <RotateCw className="size-3.5" />
                        {c.retry}
                    </button>
                    <button type="button" onClick={() => thread.discard(message.client_id)} aria-label={c.discard} title={c.discard} className="text-muted-foreground hover:text-foreground flex size-9 cursor-pointer items-center justify-center rounded-lg pointer-coarse:size-11">
                        <X className="size-4" />
                    </button>
                </div>
            )}
        </UserBubble>
    );
}

/**
 * The assistant's reply: no bubble, full width. Under the short text come
 * its side notes, the brief when the turn changed it, and (on the latest
 * reply only) the quick answers.
 */
export function AssistantMessage({
    message,
    named,
    cardBrief,
    liveBrief,
    latest,
    retryable,
    replies,
    applied,
}: {
    message: ChatMessage;
    /** False when it continues the assistant's previous message. */
    named: boolean;
    /** The brief to show under this reply, if it has a card. */
    cardBrief: Brief | null;
    /** This reply holds the newest brief card. */
    liveBrief: boolean;
    /** The assistant's newest reply: an edit waiting on it can still be started. */
    latest: boolean;
    /** The conversation's last message: the server runs only that reply again. */
    retryable: boolean;
    /** Quick answers belong to the latest reply alone. */
    replies: boolean;
    applied: Set<string>;
}) {
    const { t } = useI18n();
    const c = t.studioChat.thread;
    const { thread, locked } = useChat();

    if (message.status === 'failed') {
        return (
            <div className="space-y-2">
                {named && <AssistantName />}
                <div className="bg-danger-soft text-danger flex flex-wrap items-center justify-between gap-x-3 gap-y-2 rounded-xl px-3.5 py-2.5 text-sm" role="alert">
                    <span className="flex min-w-0 items-center gap-2">
                        <AlertTriangle className="size-4 shrink-0" />
                        {/* The server says why when it knows: the month's budget, a dropped connection. */}
                        {message.error || c.unavailable}
                    </span>
                    {retryable && (
                        <Button type="button" size="sm" variant="outline" className="bg-card text-foreground h-10 pointer-coarse:h-11" disabled={locked} onClick={() => void thread.retryTurn(message)}>
                            <RefreshCw className="size-3.5" />
                            {c.retry}
                        </Button>
                    )}
                </div>
            </div>
        );
    }

    const body = message.body?.trim() ?? '';
    const bubbles = message.bubbles ?? [];
    // Answers offered beside a proposal («ولّد الصورة») are spent once it has been started.
    const spent = message.action?.type === 'propose' && message.action.executed;
    const quick = replies && !spent ? (message.quick_replies ?? []) : [];
    // An edit the assistant could not start right away waits for one tap, like a proposal.
    const waitingEdit = latest && message.action?.type === 'refine' && !message.action.executed;
    const confirming = thread.confirming === message.id;

    if (!body && bubbles.length === 0 && !cardBrief && quick.length === 0 && !waitingEdit) {
        return null;
    }

    return (
        <div className="space-y-3">
            {named && <AssistantName />}
            {body && <RichText text={body} className="text-[15px] leading-7" />}
            <SuggestionBubbles bubbles={bubbles} applied={applied} />
            {cardBrief && <BriefCard message={message} brief={cardBrief} live={liveBrief} />}
            {waitingEdit && (
                <div className="space-y-1.5">
                    <Button type="button" variant="gold" className="h-11 px-5" disabled={locked || confirming || thread.crowded} onClick={() => void thread.confirm(message)}>
                        {confirming ? <Spinner /> : <WandSparkles className="size-4" />}
                        {confirming ? c.applyingEdit : c.applyEdit}
                    </Button>
                    {thread.crowded && <p className="text-muted-foreground text-xs">{t.studioChat.brief.waitGeneration}</p>}
                </div>
            )}
            <QuickReplies replies={quick} />
        </div>
    );
}
