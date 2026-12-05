import React from 'react';

/**
 * DocSource — where this endpoint's documentation came from.
 *
 * A method can be documented by a PHP docblock or by Doxygen XML; when it is
 * Doxygen, the Doxyfile needs the Papyrus ALIASES or the directives never
 * reach the XML, so the snippet is shown right here rather than buried in the
 * README.
 */
export default function DocSource({ route }) {
    const source = route?.docSource;
    const aliases = route?.doxygenAliases;

    if (!source) return null;

    return (
        <div className="mb-8 rounded-xl border border-slate-200 dark:border-slate-800/60 bg-slate-50/60 dark:bg-slate-900/40 px-4 py-3">
            <div className="flex items-center gap-2 text-[11px] uppercase tracking-wider text-slate-500 dark:text-slate-400 font-bold">
                <span>Documentation source</span>
                <span className="px-1.5 py-0.5 rounded bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 normal-case tracking-normal font-mono text-[11px] text-slate-700 dark:text-slate-200">
                    {source}
                </span>
            </div>
            {aliases ? (
                <div className="mt-3">
                    <p className="text-[12px] text-slate-600 dark:text-slate-400 mb-2">
                        This method is documented in Doxygen XML. Add these lines to your Doxyfile so the Papyrus directives survive into the XML:
                    </p>
                    <pre className="text-[11px] font-mono whitespace-pre-wrap break-words bg-white dark:bg-[#0B1120] border border-slate-200 dark:border-slate-800 rounded-lg p-3 text-slate-700 dark:text-slate-300">{aliases}</pre>
                </div>
            ) : null}
        </div>
    );
}
