import { xsrfToken } from '@/components/studio/look/upload';
import type { ChatMessage, ConfirmOptions, Conversation } from './types';

/** A refused or failed call. `status` 0 means the request never got an answer (offline, timed out). */
export class ChatApiError extends Error {
    status: number;
    errors: Record<string, string[]>;

    constructor(status: number, message = '', errors: Record<string, string[]> = {}) {
        super(message);
        this.name = 'ChatApiError';
        this.status = status;
        this.errors = errors;
    }

    /** The first validation message of the given fields, in order. */
    first(...fields: string[]): string | null {
        for (const field of fields) {
            const message = this.errors[field]?.[0];
            if (message) return message;
        }

        return null;
    }
}

type ErrorBody = { message?: string; errors?: Record<string, string[]> } | null;

async function call<T>(method: 'POST' | 'PATCH' | 'DELETE', url: string, body?: unknown, timeout = 30_000): Promise<T> {
    const controller = new AbortController();
    const timer = window.setTimeout(() => controller.abort(), timeout);
    let response: Response;

    try {
        response = await fetch(url, {
            method,
            credentials: 'same-origin',
            signal: controller.signal,
            headers: {
                'X-XSRF-TOKEN': xsrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
                Accept: 'application/json',
                'Content-Type': 'application/json',
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
    } catch {
        throw new ChatApiError(0);
    } finally {
        window.clearTimeout(timer);
    }

    if (response.status === 204) {
        return undefined as T;
    }

    const data: unknown = await response.json().catch(() => null);

    if (!response.ok) {
        const error = data as ErrorBody;

        throw new ChatApiError(response.status, error?.message ?? '', error?.errors ?? {});
    }

    return data as T;
}

export type SendPayload = {
    conversation_id: number | null;
    client_id: string;
    body: string;
    images: { id: number; role: string }[];
    design_id?: number;
};

export type TurnResponse = { conversation: Conversation; messages: ChatMessage[] };

const base = '/store/studio/chat';

// The assistant answers inside the call, so a turn may take up to half a minute.
const TURN_TIMEOUT = 120_000;

export const chatApi = {
    send: (payload: SendPayload) => call<TurnResponse>('POST', `${base}/messages`, payload, TURN_TIMEOUT),
    retry: (conversation: number, message: number) => call<TurnResponse>('POST', `${base}/${conversation}/messages/${message}/retry`, {}, TURN_TIMEOUT),
    confirm: (conversation: number, message: number, options: ConfirmOptions) => call<{ messages: ChatMessage[] }>('POST', `${base}/${conversation}/messages/${message}/confirm`, options),
    update: (conversation: number, data: { title?: string; pinned?: boolean }) => call<{ conversation: Conversation }>('PATCH', `${base}/${conversation}`, data),
    destroy: (conversation: number) => call<void>('DELETE', `${base}/${conversation}`),
};

/** A v4 UUID; `crypto.randomUUID` is missing on plain-http origins. */
export function uuid(): string {
    if (typeof crypto.randomUUID === 'function') {
        return crypto.randomUUID();
    }

    const bytes = crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0'));

    return `${hex.slice(0, 4).join('')}-${hex.slice(4, 6).join('')}-${hex.slice(6, 8).join('')}-${hex.slice(8, 10).join('')}-${hex.slice(10).join('')}`;
}
