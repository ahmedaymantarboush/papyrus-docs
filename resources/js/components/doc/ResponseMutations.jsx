import React from 'react';

/**
 * ResponseMutations — what the application does to the response after the
 * controller answered.
 *
 * Middleware can set another status or wrap the body, and the exception
 * handler can rewrite every error response. When papyrus saw one of those, the
 * endpoint says so here instead of quietly documenting a payload the client
 * never receives.
 */

const KIND_LABELS = {
    status: 'status set after the controller',
    body: 'body rewritten after the controller',
    envelope: 'body wrapped in an envelope',
    transformer: 'runs on every exception response',
};

export default function ResponseMutations({ mutations }) {
    if (!Array.isArray(mutations) || mutations.length === 0) return null;

    return (
        <div className="mb-6 rounded-xl border border-amber-300 dark:border-amber-800/60 bg-amber-50/70 dark:bg-amber-900/10 px-4 py-3">
            <div className="text-[11px] uppercase tracking-wider font-bold text-amber-700 dark:text-amber-400">
                Changed after the handler
            </div>
            <ul className="mt-2 space-y-1.5">
                {mutations.map((mutation, index) => (
                    <li key={`${mutation.by}-${mutation.kind}-${index}`} className="text-[12px] text-slate-700 dark:text-slate-300">
                        <span className="inline-block mr-2 px-1.5 py-0.5 rounded bg-white dark:bg-slate-800 border border-amber-200 dark:border-amber-900/60 font-mono text-[10px] uppercase tracking-wide text-amber-700 dark:text-amber-400">
                            {KIND_LABELS[mutation.kind] || mutation.kind}
                        </span>
                        <span>{mutation.detail}</span>
                        {mutation.location ? (
                            <span className="ml-1 font-mono text-[11px] text-slate-500 dark:text-slate-400">({mutation.location})</span>
                        ) : null}
                    </li>
                ))}
            </ul>
        </div>
    );
}
