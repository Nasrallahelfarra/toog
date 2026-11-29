import { Head, Link, router } from '@inertiajs/react';
import { ChevronDown, ClipboardList, FlaskConical, ImagePlus, MessagesSquare, ScanSearch, Sparkles, SquarePen, TrendingUp, UploadCloud, WifiOff } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import { BriefRows } from '@/components/studio/chat/brief-card';
import { ChatComposer } from '@/components/studio/chat/chat-composer';
import { ChatContext } from '@/components/studio/chat/chat-context';
import type { ChatContextValue } from '@/components/studio/chat/chat-context';
import { ConversationList } from '@/components/studio/chat/conversation-list';
import { CompareDialog, ImageViewer, useViewerImages } from '@/components/studio/chat/image-viewer';
import type { CompareView } from '@/components/studio/chat/image-viewer';
import { Thread } from '@/components/studio/chat/thread';
import { hasBrief } from '@/components/studio/chat/types';
import type { ChatPageProps, EditTarget } from '@/components/studio/chat/types';
import { useStickToBottom } from '@/components/studio/chat/use-stick-to-bottom';
import { useThread } from '@/components/studio/chat/use-thread';
import { useViewportFill } from '@/components/studio/chat/use-viewport-fill';
import { isImageFile, useReferenceTray } from '@/components/studio/look/reference-tray';
import { DEFAULT_LIMITS } from '@/components/studio/look/types';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { useI18n } from '@/hooks/use-i18n';
import { cn } from '@/lib/utils';

const PANE_KEY = 'mojo:chat-list';

function readPane(): boolean {
    try {
        return window.localStorage.getItem(PANE_KEY) !== 'closed';
    } catch {
        return true;
    }
}

function subscribeOnline(callback: () => void) {
    window.addEventListener('online', callback);
    window.addEventListener('offline', callback);

    return () => {
        window.removeEventListener('online', callback);
        window.removeEventListener('offline', callback);
    };
}

const useOnline = () =>
    useSyncExternalStore(
        subscribeOnline,
        () => navigator.onLine,
        () => true,
    );

const barButton = 'text-muted-foreground hover:bg-muted hover:text-foreground flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-xl transition-colors';

/**
 * The chat-based design studio: a conversation with «مساعد طوق» that keeps a
 * design brief and generates and refines looks inside the thread.
 */
export default function StudioChat(props: ChatPageProps) {
    const { t } = useI18n();

    // A chat created in this tab keeps its first history entry (an empty new
    // chat) under its own address. Coming back to that entry loads the chat itself.
    const [stale] = useState(() => typeof window !== 'undefined' && props.conversation === null && /\/chat\/\d+\/?$/.test(window.location.pathname));

    useEffect(() => {
        if (stale) router.visit(window.location.href, { replace: true });
    }, [stale]);

    if (stale) {
        return (
            <div className="text-muted-foreground flex flex-1 items-center justify-center gap-3 p-10 text-sm" role="status">
                <Head title={t.studioChat.title} />
                <span className="bg-primary/8 text-primary dark:text-foreground flex size-8 animate-pulse items-center justify-center rounded-lg dark:bg-white/10">
                    <AppLogoIcon className="size-6" />
                </span>
                {t.studioChat.loading}
            </div>
        );
    }

    return <Workspace {...props} />;
}

function Workspace(props: ChatPageProps) {
    const { t, tr } = useI18n();
    const c = t.studioChat;
    const { chat } = props;
    const tray = useReferenceTray(chat.limits ?? DEFAULT_LIMITS);
    const fill = useViewportFill<HTMLDivElement>();
    const stick = useStickToBottom(120);
    const online = useOnline();
    const textareaRef = useRef<HTMLTextAreaElement>(null);
    const dragDepth = useRef(0);

    const [draft, setDraft] = useState(() => (props.conversation === null ? (chat.prefill ?? '') : ''));
    const [target, setTarget] = useState<EditTarget | null>(null);
    const [attachOpen, setAttachOpen] = useState(false);
    const [listOpen, setListOpen] = useState(false);
    const [paneOpen, setPaneOpen] = useState(readPane);
    const [briefOpen, setBriefOpen] = useState(false);
    const [viewer, setViewer] = useState<{ key: string | null; open: boolean }>({ key: null, open: false });
    const [comparing, setComparing] = useState<{ view: CompareView | null; open: boolean }>({ view: null, open: false });
    const [dragging, setDragging] = useState(false);

    const thread = useThread(props, {
        // Refused as it was: the words and the pictures return to the composer.
        onRefused: (message) => {
            setDraft((current) => (current.trim() === '' ? message.body : current));
            tray.restore(message.attachments);
        },
    });

    const images = useViewerImages(thread.messages);
    const locked = thread.busy || thread.budgetBlocked || !online;
    const liveBrief = thread.conversation?.brief;
    const title = thread.conversation?.title || c.untitled;
    const fresh = thread.conversation === null && thread.messages.length === 0 && thread.outbox.length === 0;

    const focusComposer = () =>
        window.requestAnimationFrame(() => {
            const el = textareaRef.current;
            if (!el) return;
            el.focus({ preventScroll: true });
            el.setSelectionRange(el.value.length, el.value.length);
        });

    const prefill = (text: string) => {
        setDraft((current) => (current.trim() === '' ? text : `${current.trimEnd()}\n${text}`));
        focusComposer();
    };

    const say = (text: string, designId: number | null = null) => {
        if (locked || text.trim() === '') return;
        void thread.send({ body: text, designId });
        stick.scrollToBottom();
    };

    const sendDraft = () => {
        const ready = tray.sorted.filter((item) => item.status === 'done');
        const body = draft.trim();
        if (locked || tray.busy || (body === '' && ready.length === 0)) return;

        // The pictures leave the tray with the message; ones that failed to upload stay for another try.
        tray.release(ready.map((item) => item.key));
        void thread.send({ body, attachments: ready, designId: target?.designId ?? null });
        setDraft('');
        setTarget(null);
        stick.scrollToBottom();
    };

    const togglePane = () => {
        setPaneOpen((open) => {
            try {
                window.localStorage.setItem(PANE_KEY, open ? 'closed' : 'open');
            } catch {
                // Blocked storage: the choice simply isn't remembered.
            }

            return !open;
        });
    };

    /** The brief chip: back to the newest brief card, or the brief in a dialog when the thread has no card for it. */
    const showBrief = () => {
        const card = document.getElementById('chat-brief-live');

        if (!card) {
            setBriefOpen(true);

            return;
        }

        card.scrollIntoView({ behavior: 'smooth', block: 'center' });
        card.dataset.flash = 'true';
        window.setTimeout(() => delete card.dataset.flash, 1400);
    };

    // A new chat opened with words to start from ("design like this") puts them in the box, ready to edit.
    // With a mouse the box is focused anyway; on a touch screen that would only pop the keyboard up.
    useEffect(() => {
        if (props.conversation !== null) return;
        if (chat.prefill || window.matchMedia('(pointer: fine)').matches) focusComposer();
        // eslint-disable-next-line react-hooks/exhaustive-deps -- once, on arrival
    }, []);

    // Ctrl/⌘+V anywhere on the page attaches images; text pastes as usual.
    const { add } = tray;
    useEffect(() => {
        const onPaste = (event: ClipboardEvent) => {
            const files = Array.from(event.clipboardData?.files ?? []).filter(isImageFile);
            if (files.length === 0) return;
            event.preventDefault();
            add(files);
        };
        window.addEventListener('paste', onPaste);

        return () => window.removeEventListener('paste', onPaste);
    }, [add]);

    const dragProps = {
        onDragEnter: (event: React.DragEvent) => {
            if (!Array.from(event.dataTransfer.types).includes('Files')) return;
            event.preventDefault();
            dragDepth.current++;
            setDragging(true);
        },
        onDragOver: (event: React.DragEvent) => {
            if (Array.from(event.dataTransfer.types).includes('Files')) event.preventDefault();
        },
        onDragLeave: () => {
            dragDepth.current = Math.max(0, dragDepth.current - 1);
            if (dragDepth.current === 0) setDragging(false);
        },
        onDrop: (event: React.DragEvent) => {
            if (!Array.from(event.dataTransfer.types).includes('Files')) return;
            event.preventDefault();
            dragDepth.current = 0;
            setDragging(false);
            tray.add(Array.from(event.dataTransfer.files));
        },
    };

    const context: ChatContextValue = {
        thread,
        locked,
        say,
        prefill,
        edit: (next) => {
            setTarget(next);
            focusComposer();
        },
        openImage: (key) => setViewer({ key, open: true }),
        compare: (view) => setComparing({ view, open: true }),
    };

    const starters: { key: keyof typeof c.empty.starters; icon: LucideIcon; attach: boolean }[] = [
        { key: 'sketch', icon: ImagePlus, attach: true },
        { key: 'analyse', icon: ScanSearch, attach: true },
        { key: 'collection', icon: Sparkles, attach: false },
        { key: 'trending', icon: TrendingUp, attach: false },
    ];

    const welcome = (
        <div className="w-full max-w-md space-y-6 text-center">
            <span className="bg-primary/8 text-primary dark:text-foreground mx-auto flex size-14 items-center justify-center rounded-2xl dark:bg-white/10">
                <AppLogoIcon className="size-10" />
            </span>
            <div className="space-y-2">
                <h2 className="text-2xl leading-snug font-semibold text-balance">{chat.userName ? tr(c.empty.greeting, { name: chat.userName }) : c.empty.greetingNoName}</h2>
                <p className="text-muted-foreground text-sm leading-relaxed">{c.empty.hint}</p>
            </div>
            <div className="grid grid-cols-2 gap-2">
                {starters.map(({ key, icon: Icon, attach }) => (
                    <button
                        key={key}
                        type="button"
                        disabled={!attach && locked}
                        onClick={() => {
                            if (!attach) {
                                say(c.empty.starters[key]);

                                return;
                            }
                            // The words wait in the box while the pictures are picked.
                            setDraft((current) => (current.trim() === '' ? c.empty.starters[key] : current));
                            setAttachOpen(true);
                        }}
                        className="bg-card hover:border-primary/40 hover:bg-primary/5 flex min-h-16 cursor-pointer items-center gap-2.5 rounded-2xl border px-3 py-2.5 text-start text-sm leading-snug transition-colors disabled:cursor-not-allowed disabled:opacity-50"
                    >
                        <Icon className="text-gold-foreground dark:text-gold size-4 shrink-0" />
                        <span className="min-w-0">{c.empty.starters[key]}</span>
                    </button>
                ))}
            </div>
            <Link href="/store/studio?classic=1" className="text-muted-foreground hover:text-foreground inline-flex min-h-9 items-center text-xs underline-offset-4 transition-colors hover:underline pointer-coarse:min-h-11">
                {c.classic}
            </Link>
        </div>
    );

    return (
        <ChatContext.Provider value={context}>
            <Head title={thread.conversation?.title || c.title} />

            <div ref={fill.ref} style={fill.style} className="flex min-h-0 w-full overflow-hidden md:rounded-b-xl">
                {/* Desktop: the chats sit beside the thread; phones open them as a sheet from the title. */}
                <aside className={cn('bg-muted/30 hidden w-[280px] shrink-0 flex-col border-e', paneOpen && 'lg:flex')} aria-label={c.list.heading}>
                    <ConversationList activeId={thread.conversation?.id ?? null} designs={props.myDesigns} className="flex-1" />
                </aside>

                <section className="relative flex min-w-0 flex-1 flex-col" {...dragProps}>
                    <header className="flex h-14 shrink-0 items-center gap-1 border-b px-2 sm:px-3">
                        <Tooltip>
                            <TooltipTrigger asChild>
                                <button type="button" onClick={togglePane} aria-label={paneOpen ? c.bar.hideList : c.bar.showList} aria-pressed={paneOpen} className={cn(barButton, 'hidden lg:flex')}>
                                    <MessagesSquare className="size-[18px]" />
                                </button>
                            </TooltipTrigger>
                            <TooltipContent>{paneOpen ? c.bar.hideList : c.bar.showList}</TooltipContent>
                        </Tooltip>

                        <h1 dir="auto" className="hidden min-w-0 flex-1 truncate px-1.5 text-[15px] font-semibold lg:block">
                            {title}
                        </h1>
                        <button type="button" onClick={() => setListOpen(true)} aria-label={`${title} · ${c.bar.openList}`} aria-haspopup="dialog" className="hover:bg-muted/60 flex min-h-11 min-w-0 flex-1 cursor-pointer items-center gap-2 rounded-xl px-2 text-start transition-colors lg:hidden">
                            <MessagesSquare className="text-muted-foreground size-[18px] shrink-0" />
                            <span dir="auto" className="min-w-0 truncate text-[15px] font-semibold">
                                {title}
                            </span>
                            <ChevronDown className="text-muted-foreground size-4 shrink-0" />
                        </button>

                        {hasBrief(liveBrief) && (
                            <button type="button" onClick={showBrief} className="bg-gold-soft text-gold-foreground dark:text-gold hover:ring-gold/40 flex min-h-9 shrink-0 cursor-pointer items-center gap-1.5 rounded-full px-3 text-xs font-semibold transition-shadow hover:ring-2 pointer-coarse:min-h-11">
                                <ClipboardList className="size-4" />
                                {c.bar.brief}
                            </button>
                        )}

                        <Tooltip>
                            <TooltipTrigger asChild>
                                {fresh ? (
                                    <button type="button" onClick={focusComposer} aria-label={c.newChat} className={barButton}>
                                        <SquarePen className="size-[18px]" />
                                    </button>
                                ) : (
                                    <Link href="/store/studio/chat" aria-label={c.newChat} className={barButton}>
                                        <SquarePen className="size-[18px]" />
                                    </Link>
                                )}
                            </TooltipTrigger>
                            <TooltipContent>{c.newChat}</TooltipContent>
                        </Tooltip>
                    </header>

                    {!chat.live && (
                        <p className="bg-gold-soft text-gold-foreground dark:text-gold flex shrink-0 items-center justify-center gap-2 px-4 py-1.5 text-center text-xs font-medium">
                            <FlaskConical className="size-3.5 shrink-0" />
                            {c.demo}
                        </p>
                    )}
                    {!online && (
                        <p role="status" className="bg-danger-soft text-danger flex shrink-0 items-center justify-center gap-2 px-4 py-1.5 text-center text-xs font-medium">
                            <WifiOff className="size-3.5 shrink-0" />
                            {c.offline}
                        </p>
                    )}

                    <Thread stick={stick} empty={welcome} />

                    <ChatComposer
                        value={draft}
                        onChange={setDraft}
                        onSend={sendDraft}
                        tray={tray}
                        target={target}
                        onClearTarget={() => setTarget(null)}
                        textareaRef={textareaRef}
                        attachOpen={attachOpen}
                        onAttachOpenChange={setAttachOpen}
                        maxLength={chat.bodyMax || 2000}
                        offline={!online}
                    />

                    {dragging && (
                        <div className="bg-background/90 border-primary text-primary pointer-events-none absolute inset-2 z-30 flex flex-col items-center justify-center gap-2 rounded-2xl border-2 border-dashed">
                            <UploadCloud className="size-8" />
                            <span className="text-sm font-semibold">{c.dropHere}</span>
                        </div>
                    )}
                </section>
            </div>

            <Sheet open={listOpen} onOpenChange={setListOpen}>
                <SheetContent side="bottom" className="h-[85dvh] gap-0 rounded-t-2xl p-0 pb-[env(safe-area-inset-bottom)]">
                    <SheetHeader className="pb-0 text-start">
                        <SheetTitle>{c.list.heading}</SheetTitle>
                        <SheetDescription className="sr-only">{c.list.search}</SheetDescription>
                    </SheetHeader>
                    <ConversationList activeId={thread.conversation?.id ?? null} designs={props.myDesigns} onNavigate={() => setListOpen(false)} className="flex-1" />
                </SheetContent>
            </Sheet>

            <Dialog open={briefOpen} onOpenChange={setBriefOpen}>
                <DialogContent className="gap-3 p-0 sm:max-w-md">
                    <DialogHeader className="px-4 pt-4 text-start sm:text-start">
                        <DialogTitle className="flex items-center gap-2 text-base">
                            <ClipboardList className="text-gold-foreground dark:text-gold size-4" />
                            {c.brief.title}
                        </DialogTitle>
                        <DialogDescription>{c.brief.changeHint}</DialogDescription>
                    </DialogHeader>
                    <div className="border-t pb-2">{hasBrief(liveBrief) && <BriefRows brief={liveBrief} onPick={() => setBriefOpen(false)} />}</div>
                </DialogContent>
            </Dialog>

            <ImageViewer images={images} current={viewer.key} open={viewer.open} onOpenChange={(open) => setViewer((v) => ({ ...v, open }))} onChange={(key) => setViewer({ key, open: true })} />
            <CompareDialog view={comparing.view} open={comparing.open} onOpenChange={(open) => setComparing((v) => ({ ...v, open }))} />
        </ChatContext.Provider>
    );
}
