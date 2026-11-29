import { AlertTriangle, ArrowUp, Camera, Images, Loader2, Plus, RotateCw, X } from 'lucide-react';
import { useLayoutEffect, useRef, useState } from 'react';
import type { RefObject } from 'react';
import { countRoles } from '@/components/studio/look/reference-tray';
import type { ReferenceTrayState } from '@/components/studio/look/reference-tray';
import { ROLE_ORDER } from '@/components/studio/look/types';
import type { LookRole, TrayItem } from '@/components/studio/look/types';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { useI18n } from '@/hooks/use-i18n';
import { useIsMobile } from '@/hooks/use-mobile';
import { cn } from '@/lib/utils';
import { useChat } from './chat-context';
import type { EditTarget } from './types';

/** One line is 44px tall; the box grows to five lines, then scrolls. */
const MAX_HEIGHT = 140;

function ProgressRing({ value }: { value: number }) {
    const radius = 10;
    const length = 2 * Math.PI * radius;

    return (
        <svg viewBox="0 0 24 24" className="size-7 -rotate-90 drop-shadow" aria-hidden>
            <circle cx="12" cy="12" r={radius} fill="none" stroke="currentColor" strokeOpacity={0.3} strokeWidth={2.5} />
            <circle cx="12" cy="12" r={radius} fill="none" stroke="currentColor" strokeWidth={2.5} strokeLinecap="round" strokeDasharray={length} strokeDashoffset={length * (1 - Math.max(0.04, value))} className="transition-[stroke-dashoffset] duration-200" />
        </svg>
    );
}

/** A 56px thumbnail of a picture waiting to be sent: its upload progress, its role (a tap changes it) and a remove button. */
function Attachment({ tray, item }: { tray: ReferenceTrayState; item: TrayItem }) {
    const { t } = useI18n();
    const look = t.studio.look;
    const mobile = useIsMobile();
    const [open, setOpen] = useState(false);
    const counts = countRoles(tray.items, item.key);
    const full = (role: LookRole) => counts[role] >= tray.limits.roles[role];
    const failed = item.status === 'failed';
    const working = item.status === 'compressing' || item.status === 'uploading';

    const thumb = (
        <button
            type="button"
            aria-label={failed ? t.studioChat.composer.uploadFailed : `${look.tray.role}: ${look.roles[item.role]}`}
            title={failed ? item.error || t.studioChat.composer.uploadFailed : item.dark ? t.studioChat.composer.dark : undefined}
            onClick={failed ? () => tray.retry(item.key) : mobile ? () => setOpen(true) : undefined}
            className="bg-muted relative block size-14 cursor-pointer overflow-hidden rounded-xl border"
        >
            {item.preview ? <img src={item.preview} alt="" draggable={false} className="size-full object-cover" /> : <span className="shimmer block size-full" />}
            {working && (
                <span className="absolute inset-0 flex items-center justify-center bg-black/40 text-white" role="status" aria-label={item.status === 'compressing' ? look.tray.compressing : `${look.tray.uploading} ${Math.round(item.progress * 100)}%`}>
                    {item.status === 'compressing' ? <Loader2 className="size-5 animate-spin" /> : <ProgressRing value={item.progress} />}
                </span>
            )}
            {failed ? (
                <span className="bg-danger/85 absolute inset-0 flex items-center justify-center text-white">
                    <RotateCw className="size-5" />
                </span>
            ) : (
                <span className="absolute inset-x-0 bottom-0 truncate bg-black/60 px-1 py-0.5 text-center text-[10px] leading-4 font-medium text-white">{look.roles[item.role]}</span>
            )}
            {item.dark && !failed && !working && (
                <span className="bg-warning absolute start-1 top-1 flex size-4 items-center justify-center rounded-full text-white">
                    <AlertTriangle className="size-2.5" />
                </span>
            )}
        </button>
    );

    const pick = (role: LookRole) => {
        tray.setRole(item.key, role);
        setOpen(false);
    };

    return (
        <li className="relative shrink-0">
            {failed || mobile ? (
                thumb
            ) : (
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>{thumb}</DropdownMenuTrigger>
                    <DropdownMenuContent align="start" side="top" className="min-w-48">
                        <DropdownMenuLabel className="text-muted-foreground text-xs">{look.tray.role}</DropdownMenuLabel>
                        {ROLE_ORDER.map((role) => (
                            <DropdownMenuItem key={role} disabled={full(role)} onSelect={() => tray.setRole(item.key, role)} className={cn('min-h-10 justify-between', item.role === role && 'text-primary font-medium')}>
                                {look.roles[role]}
                                {full(role) && <span className="text-muted-foreground text-[11px]">{look.tray.roleFull}</span>}
                            </DropdownMenuItem>
                        ))}
                    </DropdownMenuContent>
                </DropdownMenu>
            )}

            <button
                type="button"
                onClick={() => tray.remove(item.key)}
                aria-label={look.tray.remove}
                className="bg-foreground text-background absolute -end-1.5 -top-1.5 flex size-6 cursor-pointer items-center justify-center rounded-full shadow-sm after:absolute after:-inset-2"
            >
                <X className="size-3.5" />
            </button>

            {mobile && (
                <Sheet open={open} onOpenChange={setOpen}>
                    <SheetContent side="bottom" className="rounded-t-2xl pb-[calc(1rem+env(safe-area-inset-bottom))]">
                        <SheetHeader className="text-start">
                            <SheetTitle>{look.tray.role}</SheetTitle>
                            <SheetDescription className="sr-only">{look.tray.hint}</SheetDescription>
                        </SheetHeader>
                        <div className="grid gap-1 px-4">
                            {ROLE_ORDER.map((role) => (
                                <button
                                    key={role}
                                    type="button"
                                    disabled={full(role)}
                                    aria-pressed={item.role === role}
                                    onClick={() => pick(role)}
                                    className={cn('flex min-h-12 cursor-pointer items-center justify-between rounded-xl px-4 text-start text-sm transition-colors disabled:cursor-not-allowed disabled:opacity-45', item.role === role ? 'bg-primary/10 text-primary font-semibold' : 'hover:bg-muted')}
                                >
                                    {look.roles[role]}
                                    {full(role) && <span className="text-muted-foreground text-xs">{look.tray.roleFull}</span>}
                                </button>
                            ))}
                        </div>
                    </SheetContent>
                </Sheet>
            )}
        </li>
    );
}

const attachButton = 'text-muted-foreground hover:bg-muted hover:text-foreground data-[state=open]:bg-muted flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-full transition-colors';

/** `[+]`: the camera or the gallery, as a bottom sheet on phones and a menu on wider screens. */
function AttachControl({ tray, open, onOpenChange }: { tray: ReferenceTrayState; open: boolean; onOpenChange: (open: boolean) => void }) {
    const { t } = useI18n();
    const c = t.studioChat.composer;
    const mobile = useIsMobile();
    const cameraRef = useRef<HTMLInputElement>(null);
    const galleryRef = useRef<HTMLInputElement>(null);

    const onPick = (event: React.ChangeEvent<HTMLInputElement>) => {
        tray.add(Array.from(event.target.files ?? []));
        event.target.value = '';
    };

    const inputs = (
        <>
            <input ref={cameraRef} type="file" accept="image/*" capture="environment" className="sr-only" tabIndex={-1} aria-hidden onChange={onPick} />
            <input ref={galleryRef} type="file" accept="image/*" multiple className="sr-only" tabIndex={-1} aria-hidden onChange={onPick} />
        </>
    );

    if (mobile) {
        const option = 'hover:bg-muted flex min-h-14 cursor-pointer items-center gap-3 rounded-xl px-4 text-start text-[15px] font-medium transition-colors';
        const choose = (input: RefObject<HTMLInputElement | null>) => {
            // The picker must open inside the tap itself; the sheet closes behind it.
            input.current?.click();
            onOpenChange(false);
        };

        return (
            <>
                {inputs}
                <button type="button" aria-label={c.attach} aria-haspopup="dialog" onClick={() => onOpenChange(true)} className={attachButton}>
                    <Plus className="size-5" />
                </button>
                <Sheet open={open} onOpenChange={onOpenChange}>
                    <SheetContent side="bottom" className="rounded-t-2xl pb-[calc(1rem+env(safe-area-inset-bottom))]">
                        <SheetHeader className="text-start">
                            <SheetTitle>{c.attach}</SheetTitle>
                            <SheetDescription className="sr-only">{t.studio.look.tray.hint}</SheetDescription>
                        </SheetHeader>
                        <div className="grid gap-1 px-2">
                            <button type="button" className={option} onClick={() => choose(cameraRef)}>
                                <Camera className="text-primary size-5" />
                                {c.camera}
                            </button>
                            <button type="button" className={option} onClick={() => choose(galleryRef)}>
                                <Images className="text-primary size-5" />
                                {c.gallery}
                            </button>
                        </div>
                    </SheetContent>
                </Sheet>
            </>
        );
    }

    return (
        <>
            {inputs}
            <DropdownMenu open={open} onOpenChange={onOpenChange}>
                <DropdownMenuTrigger asChild>
                    <button type="button" aria-label={c.attach} className={attachButton}>
                        <Plus className="size-5" />
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="start" side="top" className="min-w-56">
                    <DropdownMenuItem className="min-h-10" onSelect={() => cameraRef.current?.click()}>
                        <Camera className="size-4" />
                        {c.camera}
                    </DropdownMenuItem>
                    <DropdownMenuItem className="min-h-10" onSelect={() => galleryRef.current?.click()}>
                        <Images className="size-4" />
                        {c.gallery}
                    </DropdownMenuItem>
                    <p className="text-muted-foreground px-2 pt-1.5 pb-1 text-[11px] leading-4">{c.pasteHint}</p>
                </DropdownMenuContent>
            </DropdownMenu>
        </>
    );
}

/**
 * Where the user writes: attach, a box that grows with its text, send.
 * It never locks: the user can type and attach while a reply is on its way;
 * only the send button waits.
 */
export function ChatComposer({
    value,
    onChange,
    onSend,
    tray,
    target,
    onClearTarget,
    textareaRef,
    attachOpen,
    onAttachOpenChange,
    maxLength,
    offline,
}: {
    value: string;
    onChange: (value: string) => void;
    onSend: () => void;
    tray: ReferenceTrayState;
    target: EditTarget | null;
    onClearTarget: () => void;
    textareaRef: RefObject<HTMLTextAreaElement | null>;
    attachOpen: boolean;
    onAttachOpenChange: (open: boolean) => void;
    maxLength: number;
    offline: boolean;
}) {
    const { t } = useI18n();
    const c = t.studioChat.composer;
    const { thread } = useChat();
    const ready = tray.items.filter((item) => item.status === 'done').length;
    const empty = value.trim() === '' && ready === 0;
    const blocked = thread.budgetBlocked;
    const disabled = empty || tray.busy || thread.busy || blocked || offline || value.length > maxLength;
    const anyDark = tray.items.some((item) => item.dark && item.status !== 'failed');

    // The box grows with its text, from one line to five.
    useLayoutEffect(() => {
        const el = textareaRef.current;
        if (!el) return;
        el.style.height = 'auto';
        el.style.height = `${Math.min(el.scrollHeight, MAX_HEIGHT)}px`;
    }, [value, textareaRef]);

    const onKeyDown = (event: React.KeyboardEvent<HTMLTextAreaElement>) => {
        if (event.key !== 'Enter' || event.shiftKey || event.nativeEvent.isComposing) return;
        // On a touch keyboard Enter is a new line; the button sends.
        if (window.matchMedia('(pointer: coarse)').matches) return;
        event.preventDefault();
        if (!disabled) onSend();
    };

    return (
        <div className="bg-background shrink-0 px-3 pt-2 pb-[max(12px,env(safe-area-inset-bottom))]">
            <form
                className="mx-auto w-full max-w-[760px] space-y-2"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (!disabled) onSend();
                }}
            >
                <div aria-live="polite" className="space-y-1.5 empty:hidden">
                    {blocked && (
                        <p role="alert" className="bg-warning-soft text-warning flex items-start gap-2 rounded-xl px-3.5 py-2.5 text-xs leading-relaxed font-medium">
                            <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                            {t.studio.look.composer.budget}
                        </p>
                    )}
                    {thread.notice && (
                        <p className={cn('flex items-start justify-between gap-2 rounded-xl py-1 ps-3.5 pe-1 text-xs leading-relaxed', thread.notice.tone === 'danger' ? 'bg-danger-soft text-danger' : 'bg-info-soft text-info')}>
                            <span className="py-1.5">{thread.notice.text}</span>
                            <button type="button" onClick={thread.clearNotice} aria-label={t.common.close} className="flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-lg opacity-70 hover:opacity-100 pointer-coarse:size-11">
                                <X className="size-3.5" />
                            </button>
                        </p>
                    )}
                    {tray.notice && <p className="bg-danger-soft text-danger rounded-xl px-3.5 py-2 text-xs leading-relaxed">{tray.notice}</p>}
                    {anyDark && (
                        <p className="bg-warning-soft text-warning flex items-start gap-2 rounded-xl px-3.5 py-2 text-xs leading-relaxed">
                            <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                            {c.dark}
                        </p>
                    )}
                </div>

                <div className="bg-card focus-within:border-ring focus-within:ring-ring/40 rounded-3xl border shadow-sm transition-[color,box-shadow] focus-within:ring-[3px]">
                    {(tray.items.length > 0 || target) && (
                        <div className="space-y-2 px-3 pt-3">
                            {target && (
                                <div className="bg-gold-soft text-gold-foreground dark:text-gold inline-flex max-w-full items-center gap-2 rounded-full p-1 text-xs font-medium">
                                    <img src={target.imageUrl} alt="" className="size-7 shrink-0 rounded-full object-cover" />
                                    <span className="truncate">{target.label}</span>
                                    <button type="button" onClick={onClearTarget} aria-label={c.clearTarget} className="relative flex size-7 shrink-0 cursor-pointer items-center justify-center rounded-full hover:bg-black/10 pointer-coarse:after:absolute pointer-coarse:after:-inset-2 dark:hover:bg-white/10">
                                        <X className="size-3.5" />
                                    </button>
                                </div>
                            )}
                            {tray.items.length > 0 && (
                                <ul className="-mx-1 flex gap-2.5 overflow-x-auto px-1 pt-1.5 pe-2 pb-0.5 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                                    {tray.sorted.map((item) => (
                                        <Attachment key={item.key} tray={tray} item={item} />
                                    ))}
                                </ul>
                            )}
                        </div>
                    )}

                    <div className="flex items-end gap-1 p-1.5">
                        <AttachControl tray={tray} open={attachOpen} onOpenChange={onAttachOpenChange} />
                        <textarea
                            ref={textareaRef}
                            // Empty, the box follows the page so the placeholder starts on the reading side; typed text sets its own direction.
                            dir={value === '' ? undefined : 'auto'}
                            rows={1}
                            value={value}
                            onChange={(event) => onChange(event.target.value)}
                            onKeyDown={onKeyDown}
                            placeholder={c.placeholder}
                            aria-label={c.label}
                            enterKeyHint="enter"
                            // 16px keeps iOS from zooming the page on focus.
                            className="placeholder:text-muted-foreground max-h-[140px] min-h-11 min-w-0 flex-1 resize-none bg-transparent px-1.5 py-2.5 text-base leading-6 outline-none"
                        />
                        <button
                            type="submit"
                            disabled={disabled}
                            aria-label={c.send}
                            className="bg-gold text-gold-foreground hover:bg-gold/90 focus-visible:ring-ring/50 flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-full shadow-xs transition-[background-color,opacity,transform] outline-none focus-visible:ring-[3px] active:scale-95 disabled:cursor-not-allowed disabled:opacity-40"
                        >
                            {thread.busy ? <Loader2 className="size-5 animate-spin" /> : <ArrowUp className="size-5" />}
                        </button>
                    </div>
                </div>

                {(tray.busy || value.length > maxLength * 0.9) && (
                    <p className="text-muted-foreground flex items-center justify-between gap-3 px-2 text-[11px]" aria-live="polite">
                        <span>{tray.busy ? c.waitUploads : ''}</span>
                        {value.length > maxLength * 0.9 && (
                            <span className={cn('num', value.length > maxLength && 'text-danger font-medium')} dir="ltr">
                                {value.length}/{maxLength}
                            </span>
                        )}
                    </p>
                )}
            </form>
        </div>
    );
}
