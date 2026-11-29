import { useLayoutEffect, useRef, useState } from 'react';
import type { CSSProperties } from 'react';

/**
 * Sizes an element to the rest of the viewport under whatever the app layout
 * puts above it (the header, the admin banner), so the page itself never
 * scrolls: only the thread inside does. The offset is measured, because the
 * header's height changes with the sidebar and the banner is not always there.
 */
export function useViewportFill<T extends HTMLElement>() {
    const ref = useRef<T>(null);
    const [offset, setOffset] = useState<number | null>(null);

    useLayoutEffect(() => {
        const el = ref.current;
        if (!el) return;

        const inset = el.closest<HTMLElement>('[data-slot="sidebar-inset"]');

        const measure = () => {
            // Layout offsets ignore the page's entrance animation, unlike getBoundingClientRect.
            let top = 0;
            for (let node: HTMLElement | null = el; node; node = node.offsetParent as HTMLElement | null) {
                top += node.offsetTop;
            }
            // On desktop the content panel floats with a margin under it.
            const gap = inset ? parseFloat(getComputedStyle(inset).marginBottom) || 0 : 0;
            setOffset(Math.round(top + gap));
        };

        measure();

        const observer = new ResizeObserver(measure);
        if (inset) {
            Array.from(inset.children).forEach((child) => {
                if (!child.contains(el)) observer.observe(child);
            });
        }
        window.addEventListener('resize', measure);

        return () => {
            observer.disconnect();
            window.removeEventListener('resize', measure);
        };
    }, []);

    const style: CSSProperties = { height: offset === null ? 'calc(100dvh - 4rem)' : `calc(100dvh - ${offset}px)` };

    return { ref, style };
}
