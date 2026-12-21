import type { Background, FaceMode, LookDesign, LookLimits, LookRequestRow, PresentationMode, TrayItem } from '@/components/studio/look/types';

export const BRIEF_FIELDS = ['garment', 'fabric', 'colors', 'cut', 'occasion', 'notes'] as const;
export type BriefField = (typeof BRIEF_FIELDS)[number];

/** What the conversation has settled about the piece; '' while a field is unknown. */
export type Brief = Record<BriefField, string>;

export type BubbleKind = 'market' | 'cut' | 'fabric' | 'modesty' | 'occasion' | 'production' | 'concept';
export type BubbleSource = 'store' | 'competitors' | 'season' | 'craft';

export type SuggestionBubble = {
    kind: BubbleKind;
    title: string;
    text: string;
    source: BubbleSource;
    apply: string | null;
    /** The store fact the note rests on, as one sentence; null for craft notes. */
    evidence?: string | null;
};

export type ActionSummary = { mode: PresentationMode; face: FaceMode; background: Background; back_view: boolean; variants: number };

export type ChatAction = { type: 'none' | 'ask' | 'propose' | 'generate' | 'refine'; executed: boolean; summary: ActionSummary | null };

export type ChatImage = { id: number; role: string; url: string };

/** One item of the classic studio's `requests`, as a generation message carries it. */
export type ChatRequest = LookRequestRow & { parent?: { id: number; title: string; image_url: string } | null };

export type ChatMessage = {
    id: number;
    client_id: string | null;
    role: 'user' | 'assistant';
    kind: 'text' | 'generation';
    status: 'pending' | 'done' | 'failed';
    body: string | null;
    error: string | null;
    created_at: string;
    images: ChatImage[];
    bubbles: SuggestionBubble[];
    quick_replies: string[];
    /** Set when this turn changed the brief. */
    brief: Brief | null;
    action: ChatAction | null;
    request: ChatRequest | null;
};

export type Conversation = { id: number; title: string | null; pinned: boolean; brief: Brief | null; turn_pending: boolean };

export type ConversationRow = { id: number; title: string | null; pinned: boolean; last_message_at: string | null; preview: string | null };

export type ChatConfig = {
    limits: LookLimits;
    budgetExceeded: boolean;
    /** False in demo mode: replies and images are examples. */
    live: boolean;
    /** An assistant that speaks; off, what is written is simply made. */
    advice: boolean;
    bodyMax: number;
    userName: string;
    /** Text to start a new chat with, e.g. "design like this" from the competitors page. */
    prefill?: string | null;
};

export type MyDesign = { id: number; title: string | null; image_url: string | null; status: string; conversation_id: number | null; created_at: string | null };

export type ChatPageProps = {
    conversations: ConversationRow[];
    /** Null for a new chat nothing was sent in yet. */
    conversation: Conversation | null;
    thread: ChatMessage[];
    chat: ChatConfig;
    /** Loaded when the "my designs" tab opens. */
    myDesigns?: MyDesign[];
};

/** A message shown before the server has answered it. */
export type OutgoingMessage = {
    client_id: string;
    body: string;
    /** Uploaded pictures taken from the composer's tray; their previews are freed when the message leaves the outbox. */
    attachments: TrayItem[];
    design_id: number | null;
    status: 'sending' | 'failed';
    /** Why it failed, when the server said so. */
    error: string | null;
    created_at: string;
};

export type Draft = { body: string; attachments?: TrayItem[]; designId?: number | null };

export type Notice = { tone: 'info' | 'danger'; text: string };

/** What «ابدأ التوليد» may change in a proposal before it runs. */
export type ConfirmOptions = Partial<ActionSummary>;

export type DesignPatch = { status?: LookDesign['status']; is_favorite?: boolean };

/** The result tile the next message is about; `label` is the chip's text («تعديل على النسخة 2»). */
export type EditTarget = { designId: number; label: string; imageUrl: string };

/** One picture of the conversation, for the full-screen viewer. */
export type ViewerImage = {
    key: string;
    url: string;
    caption: string;
    /** Set for a generated result: the viewer offers its actions. */
    design: LookDesign | null;
    /** The edit chip's text for a result. */
    editLabel: string | null;
};

export const hasBrief = (brief: Brief | null | undefined): brief is Brief => !!brief && BRIEF_FIELDS.some((field) => (brief[field] ?? '').trim() !== '');
