import React, { useState } from 'react';
import { JsonEditor } from 'json-edit-react';
import { githubLightTheme, githubDarkTheme } from '@json-edit-react/themes';
import { copyToClipboard } from '../../helpers/clipboard';

export default function RouteResponses({ responses }) {
    // Hooks run before any early return: bailing out first meant a route with
    // no responses rendered fewer hooks than a route with responses, which
    // React reports as error #300 when you switch routes.
    const statusCodes = React.useMemo(
        () => (responses ? Object.keys(responses).sort((a, b) => parseInt(a) - parseInt(b)) : []),
        [responses],
    );

    const [activeStatus, setActiveStatus] = useState(statusCodes[0] ?? null);
    const [activeTab, setActiveTab] = useState('schema');
    const [htmlPreview, setHtmlPreview] = useState(false);
    const iframeRef = React.useRef(null);

    // A new route brings a new response set; keep the selected code valid.
    React.useEffect(() => {
        if (statusCodes.length === 0) {
            if (activeStatus !== null) setActiveStatus(null);
            return;
        }

        if (!activeStatus || !responses?.[activeStatus]) {
            setActiveStatus(statusCodes[0]);
        }
    }, [statusCodes, responses, activeStatus]);

    const data = responses && activeStatus ? responses[activeStatus] : null;
    const hasSchema = Boolean(data?.schema && Array.isArray(data.schema) && data.schema.length > 0);
    const hasExample = data?.responseExample !== null && data?.responseExample !== undefined;
    const hasContentType = Boolean(data?.contentType && data.contentType !== 'application/json');

    // Every hook stays above the early return below, including this one.
    React.useEffect(() => {
        setHtmlPreview(false);
        if (hasContentType && !hasExample) return; // Non-JSON with no body — no tabs
        if (!hasSchema && hasExample) setActiveTab('example');
        if (hasSchema && !hasExample) setActiveTab('schema');
        if (!hasSchema && !hasExample) setActiveTab('schema');
    }, [activeStatus, hasSchema, hasExample, hasContentType]);

    if (!data) return null;

    // Detect if the example string is HTML
    const exampleStr = hasExample && typeof data.responseExample === 'string' ? data.responseExample : null;
    const isHtmlExample = exampleStr
        ? /^\s*<!doctype\s+html/i.test(exampleStr) || /^\s*<html/i.test(exampleStr) || (data.contentType === 'text/html')
        : false;

    const handleIframeLoad = () => {
        if (!iframeRef.current) return;
        try {
            const iframe = iframeRef.current;
            const doc = iframe.contentDocument || iframe.contentWindow?.document;
            if (doc?.body) {
                const height = Math.max(doc.body.scrollHeight, doc.documentElement?.scrollHeight || 0);
                iframe.style.height = `${Math.min(Math.max(height + 20, 200), 600)}px`;
            }
        } catch { /* cross-origin sandbox */ }
    };

    // Content type display icons
    const contentTypeIcons = {
        'text/html': { icon: '🌐', label: 'HTML Response', color: 'text-blue-500 bg-blue-50 dark:bg-blue-900/20 border-blue-200 dark:border-blue-800' },
        'redirect': { icon: '↪️', label: 'Redirect', color: 'text-purple-500 bg-purple-50 dark:bg-purple-900/20 border-purple-200 dark:border-purple-800' },
        'application/octet-stream': { icon: '📄', label: 'File Download', color: 'text-orange-500 bg-orange-50 dark:bg-orange-900/20 border-orange-200 dark:border-orange-800' },
        'no-content': { icon: '✓', label: 'No Content', color: 'text-slate-500 bg-slate-50 dark:bg-slate-800/50 border-slate-200 dark:border-slate-700' },
    };

    // Helper to render schema recursively
    const renderSchemaRow = (node, depth = 0) => {
        return (
            <React.Fragment key={`${node.key}-${depth}-${Math.random()}`}>
                <div className="flex flex-col sm:flex-row sm:items-center gap-1 sm:gap-4 py-3 border-b border-slate-100 dark:border-slate-800/60 transition-colors hover:bg-slate-50 dark:hover:bg-slate-900/40">
                    <div 
                        style={{ paddingLeft: depth > 0 ? `${depth * 1.25}rem` : '0.5rem' }} 
                        className="flex-1 font-mono text-sm flex items-center flex-wrap gap-2"
                    >
                        {depth > 0 && <span className="text-slate-300 dark:text-slate-600 select-none">↳</span>}
                        <span className="text-emerald-600 dark:text-emerald-400 font-bold break-all">{node.key}</span>
                        <span className="text-[11px] px-1.5 py-0.5 rounded-md bg-slate-100 dark:bg-slate-800 text-slate-500 uppercase tracking-wider">
                            {node.type}
                            {node.isList && <span className="ml-0.5 font-bold">[]</span>}
                        </span>
                        {node.required && <span className="text-rose-500 font-bold text-lg leading-none" title="Required">*</span>}
                        {node.nullable && <span className="text-[10px] text-slate-400 italic">nullable</span>}
                    </div>
                    <div className="flex-[1.5] text-[13px] text-slate-600 dark:text-slate-400 px-2 sm:px-0 break-words">
                        {node.description || <span className="opacity-50 italic">No description</span>}
                    </div>
                </div>
                {node.schema && node.schema.length > 0 && node.schema.map(child => renderSchemaRow(child, depth + 1))}
            </React.Fragment>
        );
    };

    /** Render the example body based on content type */
    const renderExampleBody = () => {
        if (!hasExample) return null;

        const copyStr = typeof data.responseExample === 'string'
            ? data.responseExample
            : JSON.stringify(data.responseExample, null, 2);

        return (
            <div className="bg-[#f8fafc] dark:bg-[#0B1120] relative group/json">
                {/* Toolbar */}
                <div className="flex items-center gap-2 px-3 py-1.5 border-b border-slate-200 dark:border-slate-800/60 bg-slate-100/80 dark:bg-slate-900/50">
                    {isHtmlExample && (
                        <div className="flex gap-1 flex-1">
                            <button
                                onClick={() => setHtmlPreview(false)}
                                className={`px-2 py-0.5 rounded text-[11px] font-mono font-bold transition-colors ${!htmlPreview ? 'bg-amber-500 text-white' : 'text-slate-400 hover:text-slate-600 dark:hover:text-slate-300'}`}
                            >
                                Source
                            </button>
                            <button
                                onClick={() => setHtmlPreview(true)}
                                className={`px-2 py-0.5 rounded text-[11px] font-mono font-bold transition-colors ${htmlPreview ? 'bg-blue-500 text-white' : 'text-slate-400 hover:text-slate-600 dark:hover:text-slate-300'}`}
                            >
                                🌐 Preview
                            </button>
                        </div>
                    )}
                    {!isHtmlExample && <div className="flex-1" />}
                    <button
                        onClick={(e) => {
                            copyToClipboard(copyStr);
                            const t = e.currentTarget;
                            const o = t.innerHTML;
                            t.innerHTML = `<svg class="w-4 h-4 text-emerald-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" stroke-width="2" d="M5 13l4 4L19 7" /></svg>`;
                            setTimeout(() => t.innerHTML = o, 2000);
                        }}
                        title="Copy"
                        className="p-1.5 rounded-md bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-400 hover:text-amber-500 dark:hover:text-amber-400 transition-colors"
                    >
                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" /></svg>
                    </button>
                </div>

                <div className="p-4 max-h-[500px] overflow-auto custom-scrollbar text-[13px]">
                    {/* JSON object/array */}
                    {typeof data.responseExample === 'object' ? (
                        <JsonEditor
                            data={data.responseExample}
                            theme={document.documentElement.classList.contains('dark') ? githubDarkTheme : githubLightTheme}
                            restrictEdit={true}
                            restrictAdd={true}
                            restrictDelete={true}
                            restrictDrag={true}
                            restrictTypeSelection={true}
                            rootName=""
                            collapse={3}
                            className="!font-mono !bg-transparent"
                        />
                    ) : isHtmlExample && htmlPreview ? (
                        /* HTML preview in sandboxed iframe */
                        <iframe
                            ref={iframeRef}
                            srcDoc={exampleStr}
                            sandbox="allow-same-origin allow-scripts"
                            title="HTML Response Preview"
                            className="w-full border-0 rounded bg-white"
                            style={{ width: '100%', minHeight: '200px', height: '300px' }}
                            onLoad={handleIframeLoad}
                        />
                    ) : (
                        /* Plain text / HTML source */
                        <pre className="font-mono text-slate-700 dark:text-slate-300 whitespace-pre-wrap break-all leading-relaxed">
                            {data.responseExample}
                        </pre>
                    )}
                </div>
            </div>
        );
    };

    return (
        <div className="mb-12">
            <div className="flex items-center justify-between mb-4 pb-2 border-b border-slate-200 dark:border-slate-800/60">
                <h3 className="text-xs font-bold text-slate-500 dark:text-slate-300 uppercase tracking-[0.15em] flex items-center gap-2">
                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" /></svg>
                    Expected Responses
                </h3>
            </div>

            {/* Status Code Pills */}
            <div className="flex flex-wrap gap-2 mb-6">
                {statusCodes.map(code => {
                    const statusVal = parseInt(code);
                    const isSuccess = statusVal >= 200 && statusVal < 300;
                    const isActive = activeStatus === code;
                    
                    return (
                        <button
                            key={code}
                            onClick={() => setActiveStatus(code)}
                            className={`px-4 py-2 rounded-lg font-mono text-sm font-bold transition-all border duration-200 ${
                                isActive 
                                    ? isSuccess 
                                        ? 'bg-emerald-500 text-white border-emerald-500 shadow-md shadow-emerald-500/20' 
                                        : 'bg-rose-500 text-white border-rose-500 shadow-md shadow-rose-500/20'
                                    : 'bg-white dark:bg-[#0F172A] text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-800/50 border-slate-200 dark:border-slate-800/60'
                            }`}
                        >
                            {code}
                        </button>
                    )
                })}
            </div>

            <div className="bg-white dark:bg-[#0F172A] border border-slate-200 dark:border-slate-800/60 rounded-xl overflow-hidden shadow-sm">

                {/* The body below is not the payload the controller returned. */}
                {data.envelope?.key ? (
                    <div className="px-4 py-2 border-b border-amber-200 dark:border-amber-900/60 bg-amber-50/70 dark:bg-amber-900/10 text-[12px] text-slate-700 dark:text-slate-300">
                        The served body is this payload inside a{' '}
                        <span className="font-mono font-bold text-amber-700 dark:text-amber-400">"{data.envelope.key}"</span> key, added by{' '}
                        <span className="font-mono">{data.envelope.by}</span>.
                    </div>
                ) : Array.isArray(data.mutatedBy) && data.mutatedBy.length > 0 ? (
                    <div className="px-4 py-2 border-b border-amber-200 dark:border-amber-900/60 bg-amber-50/70 dark:bg-amber-900/10 text-[12px] text-slate-700 dark:text-slate-300">
                        This body is rewritten after the controller by{' '}
                        <span className="font-mono">{data.mutatedBy.join(', ')}</span>.
                    </div>
                ) : null}

                {/* Non-JSON response type badge — always show, then optionally show body below */}
                {hasContentType && (
                    <>
                        <div className="p-6 flex items-center gap-4 border-b border-slate-100 dark:border-slate-800/50">
                            <div className={`p-3 rounded-xl border ${contentTypeIcons[data.contentType]?.color || 'text-slate-500 bg-slate-50 dark:bg-slate-800/50 border-slate-200 dark:border-slate-700'}`}>
                                <span className="text-2xl">{contentTypeIcons[data.contentType]?.icon || '📦'}</span>
                            </div>
                            <div>
                                <div className="font-bold text-sm text-slate-700 dark:text-slate-200">
                                    {contentTypeIcons[data.contentType]?.label || data.contentType}
                                </div>
                                <div className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                                    {data.description || `Content-Type: ${data.contentType}`}
                                </div>
                            </div>
                        </div>
                        {/* Show example body if one exists (e.g. an HTML page example) */}
                        {hasExample && renderExampleBody()}
                    </>
                )}

                {/* JSON response — Internal Tabs for Schema vs Example */}
                {!hasContentType && (
                    <>
                        <div className="flex border-b border-slate-200 dark:border-slate-800/60 bg-slate-50 dark:bg-[#1E293B]/50">
                            <button 
                                onClick={() => hasSchema && setActiveTab('schema')}
                                disabled={!hasSchema}
                                className={`flex-1 py-3 text-xs font-bold uppercase tracking-wider transition-colors ${
                                    activeTab === 'schema' 
                                        ? 'text-amber-500 border-b-2 border-amber-500 bg-white dark:bg-[#0F172A]' 
                                        : 'text-slate-400 hover:text-slate-600 dark:hover:text-slate-300 disabled:opacity-30 disabled:cursor-not-allowed'
                                }`}
                            >
                                Schema Definition
                            </button>
                            <button 
                                onClick={() => hasExample && setActiveTab('example')}
                                disabled={!hasExample}
                                className={`flex-1 py-3 text-xs font-bold uppercase tracking-wider transition-colors ${
                                    activeTab === 'example' 
                                        ? 'text-amber-500 border-b-2 border-amber-500 bg-white dark:bg-[#0F172A]' 
                                        : 'text-slate-400 hover:text-slate-600 dark:hover:text-slate-300 disabled:opacity-30 disabled:cursor-not-allowed'
                                }`}
                            >
                                Example Payload
                            </button>
                        </div>

                        {/* Schema Tab Content */}
                        {activeTab === 'schema' && hasSchema && (
                            <div className="px-2 sm:px-4 py-2 max-h-[500px] overflow-y-auto custom-scrollbar">
                                <div className="hidden sm:flex items-center gap-4 py-2 border-b-2 border-slate-100 dark:border-slate-800 text-xs font-bold text-slate-400 uppercase tracking-wider px-2">
                                    <div className="flex-1">Property Name & Type</div>
                                    <div className="flex-[1.5]">Description</div>
                                </div>
                                {data.schema.map(node => renderSchemaRow(node, 0))}
                            </div>
                        )}

                        {activeTab === 'example' && hasExample && renderExampleBody()}


                        {!hasSchema && !hasExample && (
                            <div className="p-8 text-center text-slate-400 dark:text-slate-600 font-mono text-sm italic">
                                No schema or example defined for this status code.
                            </div>
                        )}
                    </>
                )}
            </div>
        </div>
    );
}
