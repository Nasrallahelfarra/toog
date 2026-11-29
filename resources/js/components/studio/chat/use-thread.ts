import { router, usePage } from '@inertiajs/react';
import { useEffect, useEffectEvent, useLayoutEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { isGenerating } from '@/components/studio/look/look-request-card';
import type { TrayItem } from '@/components/studio/look/types';
import { deleteLookImage } from '@/components/studio/look/upload';
import { useI18n } from '@/hooks/use-i18n';
import { chatApi, ChatApiError, uuid } from './api';
import type { ChatMessage, ChatPageProps, ConfirmOptions, Conversation, ConversationRow, DesignPatch, Draft, Notice, OutgoingMessage } from './types';

const REFRESH = ['thread', 'conversation', 'conversations'];
const POLL_MS = 2500;
/** Requests the server makes at once for one member (ChatActions::MAX_RUNNING). */
const MAX_RUNNING = 2;
/** A reload that has not come back after this long no longer blocks the next one. */
const RELOAD_STUCK_MS = 15_000;

/** Messages with a known id are replaced in place; new ones go to the end. */
function mergeMessages(list: ChatMessage[], incoming: ChatMessage[]): ChatMessage[] {
    const fresh = new Map(incoming.map((message) => [message.id, message]));
    const known = new Set(list.map((message) => message.id));

    return [...list.map((message) => fresh.get(message.id) ?? message), ...incoming.filter((message) => !known.has(message.id))];
}

/** The conversation moves to the top of the list with its newest words. */
function upsertRow(rows: ConversationRow[], conversation: Conversation, messages: ChatMessage[]): ConversationRow[] {
    const existing = rows.find((row) => row.id === conversation.id);
    const last = [...messages].reverse().find((message) => message.kind === 'text' && message.body);
    const row: ConversationRow = {
        id: conversation.id,
        title: conversation.title,
        pinned: conversation.pinned,
        last_message_at: last?.created_at ?? existing?.last_message_at ?? new Date().toISOString(),
        preview: last?.body ?? existing?.preview ?? null,
    };

    return [row, ...rows.filter((item) => item.id !== conversation.id)];
}

function freePreviews(items: TrayItem[]) {
    items.forEach((item) => item.preview && URL.revokeObjectURL(item.preview));
}

/**
 * A new chat takes its id in the address bar without a visit, so the page
 * and everything typed in it stay as they are. Inertia still knows the page
 * by its first URL; every Inertia request from here on keeps that URL
 * (`preserveUrl`), or the layout would remount the page.
 */
function adoptUrl(id: number) {
    const path = window.location.pathname.replace(/\/+$/, '');

    if (path.endsWith('/chat')) {
        window.history.replaceState(window.history.state, '', `${path}/${id}`);
    }
}

function detached(pageUrl: string) {
    return new URL(pageUrl, window.location.origin).pathname !== window.location.pathname;
}

/**
 * Inertia keeps each page in its history entry and shows that copy when the
 * user comes back to it. With the URL preserved it never updates the copy,
 * which would stay an empty new chat at the chat's own address. So the copy
 * is kept current here: this chat, at this address.
 */
function rememberInHistory(conversation: Conversation, thread: ChatMessage[], conversations: ConversationRow[]) {
    const state = window.history.state as { page?: { props?: Record<string, unknown> } | ArrayBuffer } | null;
    const page = state?.page;

    // An encrypted entry cannot be rewritten; the page reloads the chat when it is opened from one.
    if (!state || !page || page instanceof ArrayBuffer) return;

    try {
        window.history.replaceState({ ...state, page: { ...page, url: window.location.pathname, props: { ...page.props, conversation, thread, conversations } } }, '');
    } catch {
        // More than the browser keeps in one entry: it stays as it was.
    }
}

const failureOf = (error: unknown) => (error instanceof ChatApiError ? error : new ChatApiError(0));

/**
 * The conversation's state: the server's messages, the ones still on their
 * way, and every call that changes them. The thread starts from the page
 * props and is then kept here, so an answer of ours is never overwritten by
 * a background reload that started before it.
 */
export function useThread(props: ChatPageProps, { onRefused }: { onRefused: (message: OutgoingMessage) => void }) {
    const { t } = useI18n();
    const c = t.studioChat;
    const pageUrl = usePage().url;

    const [messages, setMessages] = useState(props.thread);
    const [conversation, setConversation] = useState(props.conversation);
    const [conversations, setConversations] = useState(props.conversations);
    const [outbox, setOutbox] = useState<OutgoingMessage[]>([]);
    const [retrying, setRetrying] = useState<number[]>([]);
    const [confirming, setConfirming] = useState<number | null>(null);
    const [notice, setNotice] = useState<Notice | null>(null);
    const [budgetBlocked, setBudgetBlocked] = useState(props.chat.budgetExceeded);

    /** When the state was last written from an answer of ours. */
    const lastWrite = useRef(0);
    /** Turns of ours in flight: the background reload waits for them. */
    const posting = useRef(0);
    const reloadingSince = useRef<number | null>(null);

    const applyServer = (next: Partial<ChatPageProps>, startedAt: number) => {
        // A newer answer arrived while this reload was on its way: the next one will be right.
        if (startedAt < lastWrite.current) return;
        if (next.thread) setMessages(next.thread);
        if (next.conversation) setConversation(next.conversation);
        if (next.conversations) setConversations(next.conversations);
    };

    const refresh = (only: string[] = REFRESH) => {
        const now = performance.now();
        if (reloadingSince.current !== null && now - reloadingSince.current < RELOAD_STUCK_MS) return;
        reloadingSince.current = now;

        router.reload({
            only,
            preserveUrl: detached(pageUrl),
            // A failed background check stays quiet; the next one asks again.
            onHttpException: () => false,
            onNetworkError: () => false,
            onSuccess: (page) => applyServer(page.props as unknown as ChatPageProps, now),
            onFinish: () => {
                reloadingSince.current = null;
            },
        });
    };

    const running = messages.filter((message) => message.request && isGenerating(message.request)).length;
    const generating = running > 0;
    const thinking = (conversation?.turn_pending ?? false) || messages.some((message) => message.kind === 'text' && message.status === 'pending');
    const inFlight = conversation !== null && (generating || thinking || messages.some((message) => message.status === 'pending'));

    const tick = useEffectEvent(() => {
        if (posting.current === 0 && !document.hidden) refresh();
    });

    // Something is being answered or drawn: ask again every few seconds until it is done.
    useEffect(() => {
        if (!inFlight) return;

        const timer = window.setInterval(() => tick(), POLL_MS);
        const wake = () => tick();
        document.addEventListener('visibilitychange', wake);
        window.addEventListener('online', wake);

        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', wake);
            window.removeEventListener('online', wake);
        };
    }, [inFlight]);

    useEffect(() => {
        if (conversation && detached(pageUrl)) rememberInHistory(conversation, messages, conversations);
    }, [conversation, messages, conversations, pageUrl]);

    // Coming back through the browser's history shows the page as Inertia last
    // knew it, without the turns answered since: ask for the thread as it is now.
    const onHistory = useEffectEvent(() => {
        if (conversation) refresh();
    });

    useLayoutEffect(
        () =>
            router.on('navigate', (event) => {
                if (event.detail.type === 'history') onHistory();
            }),
        [],
    );

    const accept = (result: { conversation?: Conversation; messages: ChatMessage[] }) => {
        lastWrite.current = performance.now();
        setMessages((list) => mergeMessages(list, result.messages));

        const next = result.conversation;
        if (next) {
            setConversation(next);
            setConversations((rows) => upsertRow(rows, next, result.messages));
        }
    };

    const deliver = async (item: OutgoingMessage): Promise<boolean> => {
        posting.current++;
        setNotice(null);

        try {
            const result = await chatApi.send({
                conversation_id: conversation?.id ?? null,
                client_id: item.client_id,
                body: item.body,
                images: item.attachments.flatMap((image) => (image.id ? [{ id: image.id, role: image.role }] : [])),
                ...(item.design_id ? { design_id: item.design_id } : {}),
            });

            accept(result);
            setOutbox((list) => list.filter((x) => x.client_id !== item.client_id));
            // The stored message shows the server's copies; the previews go once those have loaded.
            window.setTimeout(() => freePreviews(item.attachments), 30_000);
            adoptUrl(result.conversation.id);

            return true;
        } catch (error) {
            const failure = failureOf(error);

            if (failure.status === 409 || failure.status === 422) {
                // Refused as it is: the words and pictures go back to the composer.
                setOutbox((list) => list.filter((x) => x.client_id !== item.client_id));

                if (failure.status === 409) {
                    // A turn is still being answered; the server says so in its own words.
                    setNotice({ tone: 'info', text: failure.message || c.thread.busy });
                    if (conversation) refresh();
                } else if (failure.errors.budget) {
                    setBudgetBlocked(true);
                } else {
                    setNotice({ tone: 'danger', text: failure.first('body', 'images', 'design_id') ?? (failure.message || c.thread.refused) });
                }

                onRefused(item);
            } else {
                // 429 is the per-minute or the daily limit; the server's message says which.
                const reason = failure.status === 429 ? failure.message || c.thread.throttled : failure.status === 419 || failure.status === 401 ? c.thread.session : null;
                setOutbox((list) => list.map((x) => (x.client_id === item.client_id ? { ...x, status: 'failed', error: reason } : x)));
                // The server may have kept the message although its answer never arrived.
                if (failure.status === 0 && conversation) refresh();
            }

            return false;
        } finally {
            posting.current--;
        }
    };

    /** Shows the message at once and sends it; the server's messages replace it when the turn returns. */
    const send = (draft: Draft) => {
        const item: OutgoingMessage = {
            client_id: uuid(),
            body: draft.body.trim(),
            attachments: draft.attachments ?? [],
            design_id: draft.designId ?? null,
            status: 'sending',
            error: null,
            created_at: new Date().toISOString(),
        };
        setOutbox((list) => [...list, item]);

        return deliver(item);
    };

    const resend = (clientId: string) => {
        const item = outbox.find((x) => x.client_id === clientId);
        if (!item || item.status !== 'failed') return;
        const again: OutgoingMessage = { ...item, status: 'sending', error: null };
        setOutbox((list) => list.map((x) => (x.client_id === clientId ? again : x)));
        void deliver(again);
    };

    const discard = (clientId: string) => {
        const item = outbox.find((x) => x.client_id === clientId);
        if (!item) return;
        item.attachments.forEach((image) => image.id && deleteLookImage(image.id));
        freePreviews(item.attachments);
        setOutbox((list) => list.filter((x) => x.client_id !== clientId));
    };

    /** Runs a failed assistant turn again. */
    const retryTurn = async (message: ChatMessage) => {
        if (!conversation || retrying.includes(message.id)) return;
        posting.current++;
        setRetrying((ids) => [...ids, message.id]);
        setNotice(null);

        try {
            accept(await chatApi.retry(conversation.id, message.id));
        } catch (error) {
            const failure = failureOf(error);

            if (failure.status === 409) {
                setNotice({ tone: 'info', text: failure.message || c.thread.busy });
                refresh();
            } else if (failure.status === 422 && failure.errors.budget) {
                setBudgetBlocked(true);
            } else if (failure.status === 429) {
                setNotice({ tone: 'danger', text: failure.message || c.thread.throttled });
            }
            // Otherwise the message stays failed, with its retry button.
        } finally {
            posting.current--;
            setRetrying((ids) => ids.filter((id) => id !== message.id));
        }
    };

    /** «ابدأ التوليد» on a proposal, with whatever the user changed in it; «طبّق التعديل» on a waiting edit, with nothing. */
    const confirm = async (message: ChatMessage, options: ConfirmOptions = {}) => {
        if (!conversation || confirming !== null) return;
        setConfirming(message.id);
        setNotice(null);

        try {
            accept(await chatApi.confirm(conversation.id, message.id, options));
        } catch (error) {
            const failure = failureOf(error);

            if (failure.status === 422 && failure.errors.budget) {
                setBudgetBlocked(true);
            } else {
                const said = failure.status === 422 || failure.status === 409 || failure.status === 429 ? failure.message : '';
                setNotice({ tone: 'danger', text: failure.first('action', 'variants', 'mode', 'face', 'background', 'back_view') ?? (said || c.brief.failed) });
                // The proposal may have run or gone stale meanwhile: show what the server holds.
                if (failure.status === 422 || failure.status === 409) refresh();
            }
        } finally {
            setConfirming(null);
        }
    };

    /** Approve or favourite a result: shown at once, then saved through the endpoint the classic cards use. */
    const patchDesign = (id: number, data: DesignPatch) => {
        lastWrite.current = performance.now();
        setMessages((list) =>
            list.map((message) =>
                message.request?.designs.some((design) => design.id === id)
                    ? { ...message, request: { ...message.request, designs: message.request.designs.map((design) => (design.id === id ? { ...design, ...data } : design)) } }
                    : message,
            ),
        );

        const startedAt = performance.now();
        router.patch(`/store/designs/${id}`, data, {
            preserveScroll: true,
            preserveState: true,
            preserveUrl: detached(pageUrl),
            only: ['thread'],
            onSuccess: (page) => applyServer({ thread: (page.props as unknown as ChatPageProps).thread }, startedAt),
            onError: () => refresh(),
        });
    };

    /** Tries a failed generation again, through the classic studio's retry. */
    const retryRequest = (requestId: number) => {
        const startedAt = performance.now();
        router.post(
            `/store/studio/${requestId}/retry`,
            {},
            {
                preserveScroll: true,
                preserveState: true,
                preserveUrl: detached(pageUrl),
                only: REFRESH,
                onSuccess: (page) => applyServer(page.props as unknown as ChatPageProps, startedAt),
            },
        );
    };

    const updateConversation = async (id: number, data: { title?: string; pinned?: boolean }) => {
        try {
            const { conversation: saved } = await chatApi.update(id, data);
            lastWrite.current = performance.now();
            setConversations((rows) => rows.map((row) => (row.id === id ? { ...row, title: saved.title, pinned: saved.pinned } : row)));
            setConversation((current) => (current?.id === id ? { ...current, title: saved.title, pinned: saved.pinned } : current));

            return true;
        } catch {
            toast.error(c.list.failed);

            return false;
        }
    };

    const deleteConversation = async (id: number) => {
        try {
            await chatApi.destroy(id);
            lastWrite.current = performance.now();
            setConversations((rows) => rows.filter((row) => row.id !== id));
            if (conversation?.id === id) router.visit('/store/studio/chat');

            return true;
        } catch {
            toast.error(c.list.failed);

            return false;
        }
    };

    /** The "my designs" tab asks for its prop the first time it opens. */
    const loadDesigns = () =>
        router.reload({
            only: ['myDesigns'],
            preserveUrl: detached(pageUrl),
            onHttpException: () => false,
            onNetworkError: () => false,
        });

    // A message the server already holds (a reload found it) is no longer ours to show.
    const pending = outbox.filter((item) => !messages.some((message) => message.client_id === item.client_id));
    const sending = pending.some((item) => item.status === 'sending');

    return {
        messages,
        conversation,
        conversations,
        outbox: pending,
        retrying,
        confirming,
        notice,
        clearNotice: () => setNotice(null),
        budgetBlocked,
        /** A turn is being answered: nothing else can be sent until it returns. */
        busy: sending || retrying.length > 0 || thinking,
        generating,
        /** The server makes two of a member's requests at once; a third waits for one of them. */
        crowded: running >= MAX_RUNNING,
        send,
        resend,
        discard,
        retryTurn,
        confirm,
        patchDesign,
        retryRequest,
        updateConversation,
        deleteConversation,
        loadDesigns,
    };
}

export type ThreadState = ReturnType<typeof useThread>;
