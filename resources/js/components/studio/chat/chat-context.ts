import { createContext, useContext } from 'react';
import type { Slot } from '@/components/studio/look/look-request-card';
import type { ChatRequest, EditTarget } from './types';
import type { ThreadState } from './use-thread';

export type ChatContextValue = {
    thread: ThreadState;
    /** False when the studio only makes what is written: no assistant, notes or next steps on the page. */
    advice: boolean;
    /** Nothing can be sent right now: a turn is running, the month's budget is used up or the connection is down. */
    locked: boolean;
    /** Sends a ready-made message: a quick reply, a suggestion or a next step on a result. */
    say: (text: string, designId?: number | null) => void;
    /** Puts text in the composer and focuses it. */
    prefill: (text: string) => void;
    /** «عدّل» on a result: the next message is about that image. */
    edit: (target: EditTarget) => void;
    openImage: (key: string) => void;
    compare: (view: { request: ChatRequest; slot: Slot; caption: string }) => void;
};

export const ChatContext = createContext<ChatContextValue | null>(null);

export function useChat(): ChatContextValue {
    const value = useContext(ChatContext);

    if (!value) {
        throw new Error('useChat must be used inside the chat page.');
    }

    return value;
}
