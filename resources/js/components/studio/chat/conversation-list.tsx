import { Link } from '@inertiajs/react';
import { Check, Ellipsis, FileText, Images, MessagesSquare, PenLine, Pin, PinOff, Search, SquarePen, Trash2 } from 'lucide-react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { useI18n } from '@/hooks/use-i18n';
import { cn } from '@/lib/utils';
import { useChat } from './chat-context';
import type { ConversationRow, MyDesign } from './types';

type GroupKey = 'pinned' | 'today' | 'yesterday' | 'week' | 'older';
const GROUPS: GroupKey[] = ['pinned', 'today', 'yesterday', 'week', 'older'];
const TITLE_MAX = 120;

const startOfDay = (date: Date) => new Date(date.getFullYear(), date.getMonth(), date.getDate()).getTime();

function groupOf(row: ConversationRow, now: Date): GroupKey {
    if (row.pinned) return 'pinned';
    if (!row.last_message_at) return 'today';

    const days = Math.round((startOfDay(now) - startOfDay(new Date(row.last_message_at))) / 86_400_000);

    return days <= 0 ? 'today' : days === 1 ? 'yesterday' : days < 7 ? 'week' : 'older';
}

function Row({ row, active, onNavigate, onRename, onDelete }: { row: ConversationRow; active: boolean; onNavigate?: () => void; onRename: () => void; onDelete: () => void }) {
    const { t } = useI18n();
    const l = t.studioChat.list;
    const { thread } = useChat();

    return (
        <li className="group/row relative">
            <Link
                href={`/store/studio/chat/${row.id}`}
                onClick={onNavigate}
                aria-current={active ? 'page' : undefined}
                className={cn('flex min-h-11 flex-col justify-center rounded-xl py-2 ps-3 pe-11 transition-colors', active ? 'bg-primary/8 dark:bg-primary/15' : 'hover:bg-muted/60')}
            >
                <span dir="auto" className={cn('truncate text-sm', active ? 'font-semibold' : 'font-medium')}>
                    {row.title || row.preview || t.studioChat.untitled}
                </span>
                {row.title && row.preview && (
                    <span dir="auto" className="text-muted-foreground truncate text-xs">
                        {row.preview}
                    </span>
                )}
            </Link>
            <DropdownMenu>
                <DropdownMenuTrigger asChild>
                    <button
                        type="button"
                        aria-label={l.options}
                        className="text-muted-foreground hover:bg-muted hover:text-foreground data-[state=open]:bg-muted absolute end-1 top-1/2 flex size-9 -translate-y-1/2 cursor-pointer items-center justify-center rounded-lg opacity-0 transition-opacity group-hover/row:opacity-100 focus-visible:opacity-100 data-[state=open]:opacity-100 pointer-coarse:size-11 pointer-coarse:opacity-100"
                    >
                        <Ellipsis className="size-4" />
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" className="min-w-44">
                    <DropdownMenuItem className="min-h-10" onSelect={() => void thread.updateConversation(row.id, { pinned: !row.pinned })}>
                        {row.pinned ? <PinOff className="size-4" /> : <Pin className="size-4" />}
                        {row.pinned ? l.unpin : l.pin}
                    </DropdownMenuItem>
                    <DropdownMenuItem className="min-h-10" onSelect={onRename}>
                        <PenLine className="size-4" />
                        {l.rename}
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem className="min-h-10" variant="destructive" onSelect={onDelete}>
                        <Trash2 className="size-4" />
                        {l.delete}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
        </li>
    );
}

function RenameDialog({ row, onClose }: { row: ConversationRow; onClose: () => void }) {
    const { t } = useI18n();
    const l = t.studioChat.list;
    const { thread } = useChat();
    const [title, setTitle] = useState(row.title ?? '');
    const [saving, setSaving] = useState(false);
    const ready = title.trim() !== '' && title.trim() !== (row.title ?? '');

    const submit = async (event: FormEvent) => {
        event.preventDefault();
        if (!ready || saving) return;
        setSaving(true);
        const saved = await thread.updateConversation(row.id, { title: title.trim() });
        setSaving(false);
        if (saved) onClose();
    };

    return (
        <Dialog open onOpenChange={(open) => !open && !saving && onClose()}>
            <DialogContent className="sm:max-w-md">
                <form onSubmit={submit} className="grid gap-4">
                    <DialogHeader className="text-start sm:text-start">
                        <DialogTitle>{l.rename}</DialogTitle>
                        <DialogDescription className="sr-only">{l.renamePlaceholder}</DialogDescription>
                    </DialogHeader>
                    <Input autoFocus dir="auto" value={title} maxLength={TITLE_MAX} onChange={(event) => setTitle(event.target.value)} placeholder={l.renamePlaceholder} aria-label={l.renamePlaceholder} className="h-11 text-base" />
                    <DialogFooter className="gap-2">
                        <Button type="button" variant="outline" className="h-11" disabled={saving} onClick={onClose}>
                            {t.common.cancel}
                        </Button>
                        <Button type="submit" className="h-11" disabled={!ready || saving}>
                            {saving && <Spinner />}
                            {t.common.save}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function DeleteDialog({ row, onClose }: { row: ConversationRow; onClose: () => void }) {
    const { t } = useI18n();
    const l = t.studioChat.list;
    const { thread } = useChat();
    const [deleting, setDeleting] = useState(false);

    const confirm = async () => {
        setDeleting(true);
        const gone = await thread.deleteConversation(row.id);
        setDeleting(false);
        if (gone) onClose();
    };

    return (
        <Dialog open onOpenChange={(open) => !open && !deleting && onClose()}>
            <DialogContent className="sm:max-w-md">
                <DialogHeader className="text-start sm:text-start">
                    <DialogTitle dir="auto" className="leading-7">
                        {row.title || row.preview || t.studioChat.untitled}
                    </DialogTitle>
                    <DialogDescription>{l.deleteConfirm}</DialogDescription>
                </DialogHeader>
                <DialogFooter className="gap-2">
                    <Button type="button" variant="outline" className="h-11" disabled={deleting} onClick={onClose}>
                        {t.common.cancel}
                    </Button>
                    <Button type="button" variant="destructive" className="h-11" disabled={deleting} onClick={() => void confirm()}>
                        {deleting && <Spinner />}
                        {l.delete}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/** «تصاميمي»: everything the user generated in chats; a tile opens the chat it came from. */
function Designs({ designs, onNavigate }: { designs: MyDesign[] | undefined; onNavigate?: () => void }) {
    const { t, tr } = useI18n();
    const l = t.studioChat.list;

    if (designs === undefined) {
        return (
            <div className="grid grid-cols-2 gap-2 p-3" role="status" aria-label={t.common.loading}>
                {[0, 1, 2, 3].map((i) => (
                    <div key={i} className="bg-muted/60 shimmer aspect-[3/4] rounded-xl" />
                ))}
            </div>
        );
    }

    // A design whose file is gone has nothing to show.
    const shown = designs.filter((design) => design.image_url);

    if (shown.length === 0) {
        return (
            <div className="text-muted-foreground flex flex-1 flex-col items-center justify-center gap-3 px-6 py-12 text-center text-sm">
                <Images className="size-6 opacity-60" />
                {l.designsEmpty}
            </div>
        );
    }

    return (
        <ul className="grid grid-cols-2 gap-2 p-3 sm:grid-cols-3 lg:grid-cols-2">
            {shown.map((design) => (
                <li key={design.id} className="min-w-0">
                    <Link
                        // A design made outside a chat (or whose chat was deleted) opens in the library.
                        href={design.conversation_id ? `/store/studio/chat/${design.conversation_id}` : '/store/library'}
                        onClick={onNavigate}
                        aria-label={design.conversation_id ? tr(l.openDesign, { title: design.title ?? '' }) : (design.title ?? t.studio.look.results.library)}
                        className="group/design bg-muted relative block aspect-[3/4] overflow-hidden rounded-xl border"
                    >
                        <img src={design.image_url ?? ''} alt={design.title ?? ''} loading="lazy" className="size-full object-cover transition-transform duration-500 group-hover/design:scale-[1.03]" />
                        {design.status === 'approved' && (
                            <span className="bg-success absolute end-1.5 top-1.5 flex size-6 items-center justify-center rounded-full text-white shadow" aria-label={t.studio.look.results.approved}>
                                <Check className="size-3.5" />
                            </span>
                        )}
                        {design.title && (
                            <span dir="auto" className="absolute inset-x-0 bottom-0 truncate bg-gradient-to-t from-black/70 to-transparent px-2 pt-5 pb-1.5 text-[11px] font-medium text-white">
                                {design.title}
                            </span>
                        )}
                    </Link>
                </li>
            ))}
        </ul>
    );
}

/**
 * The user's chats, pinned first and then by day, with a search over their
 * titles and previews; the second tab is everything generated in them. Used
 * as the desktop side pane and inside the phone's bottom sheet.
 */
export function ConversationList({ activeId, designs, onNavigate, className }: { activeId: number | null; designs: MyDesign[] | undefined; onNavigate?: () => void; className?: string }) {
    const { t } = useI18n();
    const l = t.studioChat.list;
    const { thread } = useChat();
    const [tab, setTab] = useState<'chats' | 'designs'>('chats');
    const [query, setQuery] = useState('');
    const [renaming, setRenaming] = useState<ConversationRow | null>(null);
    const [deleting, setDeleting] = useState<ConversationRow | null>(null);

    const needle = query.trim().toLowerCase();
    const rows = needle ? thread.conversations.filter((row) => `${row.title ?? ''} ${row.preview ?? ''}`.toLowerCase().includes(needle)) : thread.conversations;
    const now = new Date();
    const groups = GROUPS.map((key) => ({ key, rows: rows.filter((row) => groupOf(row, now) === key) })).filter((group) => group.rows.length > 0);

    const openTab = (next: 'chats' | 'designs') => {
        setTab(next);
        // The designs are asked for when their tab opens, so new results show up too.
        if (next === 'designs' && tab !== 'designs') thread.loadDesigns();
    };

    return (
        <div className={cn('flex min-h-0 flex-col', className)}>
            <div className="space-y-2.5 p-3 pb-2">
                <Button variant="soft" className="h-11 w-full justify-start" asChild>
                    <Link href="/store/studio/chat" onClick={onNavigate}>
                        <SquarePen className="size-4" />
                        {t.studioChat.newChat}
                    </Link>
                </Button>

                <div role="tablist" aria-label={l.heading} className="bg-muted flex rounded-xl p-1">
                    {(['chats', 'designs'] as const).map((key) => (
                        <button
                            key={key}
                            type="button"
                            role="tab"
                            aria-selected={tab === key}
                            onClick={() => openTab(key)}
                            className={cn('min-h-9 flex-1 cursor-pointer rounded-lg px-2 text-sm font-medium transition-colors pointer-coarse:min-h-11', tab === key ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground')}
                        >
                            {l.tabs[key]}
                        </button>
                    ))}
                </div>

                {tab === 'chats' && thread.conversations.length > 0 && (
                    <div className="relative">
                        <Search className="text-muted-foreground pointer-events-none absolute start-3 top-1/2 size-4 -translate-y-1/2" />
                        <Input type="search" dir="auto" value={query} onChange={(event) => setQuery(event.target.value)} placeholder={l.search} aria-label={l.search} className="h-10 rounded-xl ps-9 text-base md:text-sm pointer-coarse:h-11" />
                    </div>
                )}
            </div>

            <div className="flex min-h-0 flex-1 flex-col overflow-y-auto overscroll-contain" role="tabpanel">
                {tab === 'designs' ? (
                    <Designs designs={designs} onNavigate={onNavigate} />
                ) : groups.length === 0 ? (
                    <div className="text-muted-foreground flex flex-1 flex-col items-center justify-center gap-3 px-6 py-12 text-center text-sm">
                        <MessagesSquare className="size-6 opacity-60" />
                        {needle ? l.noMatch : l.empty}
                    </div>
                ) : (
                    <nav aria-label={l.heading} className="space-y-3 px-2 pb-4">
                        {groups.map((group) => (
                            <section key={group.key}>
                                <h3 className="text-muted-foreground px-3 pt-1 pb-1 text-[11px] font-semibold">{l.groups[group.key]}</h3>
                                <ul className="space-y-0.5">
                                    {group.rows.map((row) => (
                                        <Row key={row.id} row={row} active={row.id === activeId} onNavigate={onNavigate} onRename={() => setRenaming(row)} onDelete={() => setDeleting(row)} />
                                    ))}
                                </ul>
                            </section>
                        ))}
                    </nav>
                )}
            </div>

            {/* The form the studio had before the chat stays one quiet link away. */}
            <div className="shrink-0 border-t px-3 py-1">
                <Link href="/store/studio?classic=1" onClick={onNavigate} className="text-muted-foreground hover:text-foreground flex min-h-9 items-center gap-2 text-xs transition-colors pointer-coarse:min-h-11">
                    <FileText className="size-3.5" />
                    {t.studioChat.classic}
                </Link>
            </div>

            {renaming && <RenameDialog key={renaming.id} row={renaming} onClose={() => setRenaming(null)} />}
            {deleting && <DeleteDialog key={deleting.id} row={deleting} onClose={() => setDeleting(null)} />}
        </div>
    );
}
