import { ArrowDown } from 'lucide-react';
import { AnimatePresence, motion } from 'motion/react';
import { useI18n } from '@/hooks/use-i18n';
import { useChat } from './chat-context';
import { AssistantMessage, AssistantName, OutgoingBubble, Thinking, UserMessage } from './message';
import { ResultGroup } from './result-group';
import { hasBrief } from './types';
import type { Brief, ChatMessage } from './types';
import type { useStickToBottom } from './use-stick-to-bottom';

const EMPTY_BRIEF: Brief = { garment: '', fabric: '', colors: '', cut: '', occasion: '', notes: '' };

const dayKey = (date: Date) => `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`;

function DaySeparator({ value }: { value: string }) {
    const { t, date } = useI18n();
    const c = t.studioChat.thread;
    const now = new Date();
    const key = dayKey(new Date(value));
    const label = key === dayKey(now) ? c.today : key === dayKey(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1)) ? c.yesterday : date(value, { weekday: 'long', day: 'numeric', month: 'long' });

    return (
        <div className="flex items-center gap-3" role="separator">
            <span className="bg-border h-px flex-1" />
            <span className="text-muted-foreground text-[11px] font-medium" suppressHydrationWarning>
                {label}
            </span>
            <span className="bg-border h-px flex-1" />
        </div>
    );
}

const entering = 'animate-in fade-in slide-in-from-bottom-1 duration-300 empty:hidden';

/**
 * The conversation, oldest to newest, in one centred column: the user's
 * bubbles at the inline end, the assistant's replies and results at the
 * start, then whatever is still on its way.
 */
export function Thread({ stick, empty }: { stick: ReturnType<typeof useStickToBottom>; empty: React.ReactNode }) {
    const { t } = useI18n();
    const { thread, advice } = useChat();
    const { messages, outbox, retrying, conversation } = thread;
    const liveBrief = conversation?.brief;

    /** The brief shown under a reply: the one its turn changed, or the current one under a proposal. */
    const cardOf = (message: ChatMessage): Brief | null => {
        if (!advice || message.role !== 'assistant' || message.kind !== 'text') return null;
        if (hasBrief(message.brief)) return message.brief;
        if (message.action?.type === 'propose') return hasBrief(liveBrief) ? liveBrief : EMPTY_BRIEF;

        return null;
    };

    let liveCard: number | null = null;
    for (const message of messages) {
        if (cardOf(message)) liveCard = message.id;
    }

    const lastText = [...messages].reverse().find((message) => message.kind === 'text');
    const lastReply = [...messages].reverse().find((message) => message.kind === 'text' && message.role === 'assistant');
    const repliesOn = lastText && lastText.role === 'assistant' && lastText.status === 'done' && outbox.length === 0 ? lastText.id : null;
    // A suggestion already sent as a message reads «طُبّقت».
    const applied = new Set([...messages.filter((message) => message.role === 'user' && message.body).map((message) => (message.body ?? '').trim()), ...outbox.map((item) => item.body)]);

    const sendingNow = outbox.filter((item) => item.status === 'sending');
    const serverThinking = messages.some((message) => message.kind === 'text' && message.status === 'pending');
    // A turn of ours on its way, or one the server reports without a placeholder message.
    const tailThinking = sendingNow.length > 0 || ((conversation?.turn_pending ?? false) && !serverThinking && retrying.length === 0);
    const lastUser = [...messages].reverse().find((message) => message.role === 'user');
    const tailImages = sendingNow.length > 0 ? sendingNow[sendingNow.length - 1].attachments.length > 0 : (lastUser?.images?.length ?? 0) > 0;

    const nodes: React.ReactNode[] = [];
    const today = dayKey(new Date());
    let previousDay: string | null = null;
    let previous: ChatMessage | null = null;
    let previousUser: ChatMessage | null = null;

    for (const message of messages) {
        const day = dayKey(new Date(message.created_at));
        const newDay = day !== previousDay;
        // A thread that is all from today needs no date above it.
        if (newDay && (previousDay !== null || day !== today)) {
            nodes.push(<DaySeparator key={`day-${message.id}`} value={message.created_at} />);
        }

        const named = newDay || previous?.role !== 'assistant';

        if (message.role === 'user') {
            nodes.push(
                <div key={message.id} className={entering}>
                    <UserMessage message={message} />
                </div>,
            );
            previousUser = message;
        } else if (message.kind === 'generation') {
            if (message.request) {
                nodes.push(
                    <div key={message.id} className={`${entering} space-y-3`}>
                        {named && <AssistantName />}
                        <ResultGroup request={message.request} />
                    </div>,
                );
            }
        } else if (message.status === 'pending' || retrying.includes(message.id)) {
            nodes.push(
                <div key={message.id} className={entering}>
                    <Thinking withImages={(previousUser?.images?.length ?? 0) > 0} />
                </div>,
            );
        } else {
            nodes.push(
                <div key={message.id} className={entering}>
                    <AssistantMessage message={message} named={named} cardBrief={cardOf(message)} liveBrief={liveCard === message.id} latest={lastReply?.id === message.id} retryable={lastText?.id === message.id} replies={repliesOn === message.id} applied={applied} />
                </div>,
            );
        }

        previousDay = day;
        previous = message;
    }

    const blank = messages.length === 0 && outbox.length === 0 && !tailThinking;

    return (
        <div className="relative flex min-h-0 flex-1 flex-col">
            <div ref={stick.scrollRef} onScroll={stick.onScroll} className="min-h-0 flex-1 overflow-y-auto overscroll-contain" tabIndex={-1}>
                <div ref={stick.contentRef} className="mx-auto flex min-h-full w-full max-w-[760px] flex-col gap-5 px-4 py-5">
                    {blank ? (
                        <div className="flex flex-1 items-center justify-center py-6">{empty}</div>
                    ) : (
                        <>
                            {nodes}
                            {outbox.map((item) => (
                                <div key={item.client_id} className={entering}>
                                    <OutgoingBubble message={item} />
                                </div>
                            ))}
                            {tailThinking && (
                                <div className={entering}>
                                    <Thinking withImages={tailImages} />
                                </div>
                            )}
                        </>
                    )}
                </div>
            </div>

            {/* Shown once the reader has scrolled up: one tap returns to the newest message. */}
            <div className="pointer-events-none absolute inset-x-0 bottom-3 z-10 flex justify-center">
                <AnimatePresence>
                    {!stick.atBottom && !blank && (
                        <motion.button
                            type="button"
                            initial={{ opacity: 0, y: 8 }}
                            animate={{ opacity: 1, y: 0 }}
                            exit={{ opacity: 0, y: 8 }}
                            onClick={() => stick.scrollToBottom()}
                            className="bg-card text-foreground pointer-events-auto flex min-h-9 cursor-pointer items-center gap-1.5 rounded-full border px-3.5 text-xs font-medium shadow-md pointer-coarse:min-h-11"
                        >
                            <ArrowDown className="size-3.5" />
                            {t.studioChat.latest}
                        </motion.button>
                    )}
                </AnimatePresence>
            </div>
        </div>
    );
}
