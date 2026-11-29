import { useChat } from './chat-context';

/** Answers offered under the assistant's latest reply; a tap sends the text as the user's message. */
export function QuickReplies({ replies }: { replies: string[] }) {
    const { say, locked } = useChat();
    const list = replies.map((reply) => reply.trim()).filter(Boolean);

    if (list.length === 0) return null;

    return (
        // Phones scroll the row sideways, edge to edge; wider screens wrap it.
        <div className="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 [scrollbar-width:none] sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0 [&::-webkit-scrollbar]:hidden">
            {list.map((reply) => (
                <button
                    key={reply}
                    type="button"
                    dir="auto"
                    disabled={locked}
                    onClick={() => say(reply)}
                    className="bg-card hover:border-primary/40 hover:bg-primary/5 min-h-9 shrink-0 cursor-pointer rounded-full border px-4 text-sm transition-colors disabled:cursor-not-allowed disabled:opacity-50 pointer-coarse:min-h-11"
                >
                    {reply}
                </button>
            ))}
        </div>
    );
}
