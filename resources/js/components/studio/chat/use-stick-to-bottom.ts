import { useCallback, useLayoutEffect, useRef, useState } from 'react';

/**
 * Keeps a scroll area on its newest content while the reader is near the
 * bottom, and leaves it alone once they scroll up to read.
 */
export function useStickToBottom(threshold = 120) {
    const scrollRef = useRef<HTMLDivElement>(null);
    const contentRef = useRef<HTMLDivElement>(null);
    const pinned = useRef(true);
    /** While a smooth scroll to the bottom runs, its own scroll events must not unpin. */
    const forcedUntil = useRef(0);
    const [atBottom, setAtBottom] = useState(true);

    const scrollToBottom = useCallback((behavior: ScrollBehavior = 'smooth') => {
        const el = scrollRef.current;
        if (!el) return;
        pinned.current = true;
        forcedUntil.current = behavior === 'smooth' ? performance.now() + 800 : 0;
        setAtBottom(true);
        el.scrollTo({ top: el.scrollHeight, behavior });
    }, []);

    const onScroll = useCallback(() => {
        const el = scrollRef.current;
        if (!el || performance.now() < forcedUntil.current) return;
        const near = el.scrollHeight - el.scrollTop - el.clientHeight <= threshold;
        pinned.current = near;
        setAtBottom(near);
    }, [threshold]);

    useLayoutEffect(() => {
        const el = scrollRef.current;
        const content = contentRef.current;
        if (!el || !content) return;

        el.scrollTop = el.scrollHeight;

        // New messages, images that finish loading and a taller composer all change the sizes.
        const observer = new ResizeObserver(() => {
            if (pinned.current) el.scrollTop = el.scrollHeight;
        });
        observer.observe(content);
        observer.observe(el);

        return () => observer.disconnect();
    }, []);

    return { scrollRef, contentRef, atBottom, scrollToBottom, onScroll };
}
