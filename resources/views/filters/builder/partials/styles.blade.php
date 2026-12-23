{{-- Scoped styles for the outline filter builder. They use Filament's panel color variables, so no theme rebuild is needed. --}}
<style>
    .dlfb {
        --dlfb-text: var(--gray-950);
        --dlfb-muted: var(--gray-500);
        --dlfb-surface: #fff;
        --dlfb-pane: var(--gray-50);
        --dlfb-card: #fff;
        --dlfb-border: color-mix(in oklab, var(--gray-950) 10%, transparent);
        --dlfb-border-strong: color-mix(in oklab, var(--gray-950) 18%, transparent);
        --dlfb-selected: color-mix(in oklab, var(--primary-500) 9%, transparent);
        --dlfb-selected-border: var(--primary-600);
        --dlfb-ring: color-mix(in oklab, var(--primary-500) 25%, transparent);
        --dlfb-accent: var(--primary-600);
        --dlfb-warning: var(--warning-600);
        --dlfb-warning-text: var(--warning-700);
        --dlfb-warning-bg: color-mix(in oklab, var(--warning-500) 7%, transparent);
        --dlfb-danger: var(--danger-600);
        --dlfb-danger-text: var(--danger-700);
        --dlfb-danger-bg: color-mix(in oklab, var(--danger-500) 7%, transparent);
        --dlfb-success: var(--success-500);
        color: var(--dlfb-text);
        font-size: 0.875rem;
        line-height: 1.5;
    }

    :is(.dark) .dlfb {
        --dlfb-text: #fff;
        --dlfb-muted: var(--gray-400);
        --dlfb-surface: transparent;
        --dlfb-pane: color-mix(in oklab, var(--gray-950) 30%, transparent);
        --dlfb-card: color-mix(in oklab, #fff 5%, transparent);
        --dlfb-border: color-mix(in oklab, #fff 10%, transparent);
        --dlfb-border-strong: color-mix(in oklab, #fff 20%, transparent);
        --dlfb-selected: color-mix(in oklab, var(--primary-500) 14%, transparent);
        --dlfb-selected-border: var(--primary-500);
        --dlfb-accent: var(--primary-400);
        --dlfb-warning: var(--warning-400);
        --dlfb-warning-text: var(--warning-300);
        --dlfb-danger: var(--danger-400);
        --dlfb-danger-text: var(--danger-300);
        --dlfb-success: var(--success-400);
    }

    .dlfb button { cursor: pointer; font: inherit; color: inherit; }
    .dlfb button:disabled { cursor: not-allowed; opacity: 0.5; }
    .dlfb :focus-visible { outline: 2px solid var(--primary-500); outline-offset: 2px; }

    .dlfb-layout {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        border: 1px solid var(--dlfb-border);
        border-radius: 0.75rem;
        overflow: hidden;
        background: var(--dlfb-surface);
    }

    @media (min-width: 1024px) {
        .dlfb-layout { grid-template-columns: minmax(18rem, 26rem) minmax(0, 1fr); }
        .dlfb-outline { border-right: 1px solid var(--dlfb-border); border-bottom: 0 !important; }
    }

    .dlfb-outline {
        display: flex;
        flex-direction: column;
        min-width: 0;
        background: var(--dlfb-pane);
        border-bottom: 1px solid var(--dlfb-border);
    }

    .dlfb-outline__head {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: 0.5rem;
        padding: 1rem 1rem 0.75rem;
        color: var(--dlfb-muted);
    }

    .dlfb-outline__list { display: flex; flex-direction: column; gap: 0.5rem; padding: 0 1rem 1rem; flex: 1; }
    .dlfb-outline__foot { display: flex; flex-wrap: wrap; gap: 0.5rem; padding: 0.75rem 1rem; border-top: 1px solid var(--dlfb-border); }

    .dlfb-empty { padding: 0.875rem; border: 1px dashed var(--dlfb-border-strong); border-radius: 0.625rem; color: var(--dlfb-muted); }

    .dlfb-item { display: flex; flex-direction: column; gap: 0.375rem; }

    .dlfb-card {
        display: flex;
        gap: 0.625rem;
        align-items: flex-start;
        width: 100%;
        padding: 0.75rem;
        text-align: left;
        background: var(--dlfb-card);
        border: 1px solid var(--dlfb-border);
        border-radius: 0.625rem;
        transition: border-color 0.12s, box-shadow 0.12s;
    }
    .dlfb-card:hover { border-color: var(--dlfb-border-strong); }
    .dlfb-card--member { padding: 0.625rem 0.75rem; }
    .dlfb-card--selected,
    .dlfb-card--selected:hover { background: var(--dlfb-selected); border-color: var(--dlfb-selected-border); box-shadow: 0 0 0 3px var(--dlfb-ring); }
    .dlfb-card--warning { background: var(--dlfb-warning-bg); border-style: dashed; border-color: var(--dlfb-warning); }
    .dlfb-card--blocking { background: var(--dlfb-danger-bg); border-color: var(--dlfb-danger); }
    .dlfb-card--selected.dlfb-card--warning,
    .dlfb-card--selected.dlfb-card--blocking { box-shadow: 0 0 0 3px var(--dlfb-ring); }
    .dlfb-card__body { display: flex; flex-direction: column; gap: 0.25rem; min-width: 0; flex: 1; }

    .dlfb-badge {
        flex: none;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 1.375rem;
        height: 1.375rem;
        border-radius: 0.375rem;
        font-size: 0.75rem;
        font-weight: 600;
        background: var(--dlfb-border);
        color: var(--dlfb-muted);
    }
    .dlfb-badge--on { background: var(--primary-600); color: #fff; }

    .dlfb-sentence { overflow-wrap: anywhere; }
    .dlfb-seg--field { color: var(--dlfb-muted); }
    .dlfb-seg--value { font-weight: 600; }
    .dlfb-seg--reference { font-weight: 600; color: var(--dlfb-accent); }
    .dlfb-seg--missing { color: var(--dlfb-warning-text); }

    .dlfb-issue { font-size: 0.75rem; color: var(--dlfb-warning-text); }
    .dlfb-issue--blocking { color: var(--dlfb-danger-text); }

    .dlfb-subs {
        display: flex;
        flex-direction: column;
        gap: 0.125rem;
        margin-left: 1.375rem;
        padding-left: 0.625rem;
        border-left: 2px solid var(--dlfb-border);
    }
    .dlfb-sub {
        display: flex;
        gap: 0.375rem;
        align-items: flex-start;
        width: 100%;
        padding: 0.5rem 0.625rem;
        text-align: left;
        font-size: 0.8125rem;
        border: 1px solid transparent;
        border-radius: 0.5rem;
        background: transparent;
    }
    .dlfb-sub:hover { background: var(--dlfb-card); }
    .dlfb-sub--selected, .dlfb-sub--selected:hover { background: var(--dlfb-selected); border-color: var(--dlfb-selected-border); }
    .dlfb-sub--warning { border-style: dashed; border-color: var(--dlfb-warning); background: var(--dlfb-warning-bg); }
    .dlfb-sub--blocking { border-color: var(--dlfb-danger); background: var(--dlfb-danger-bg); }
    .dlfb-sub__conn { flex: none; width: 2.5rem; font-size: 0.75rem; color: var(--dlfb-muted); padding-top: 0.0625rem; }

    .dlfb-connector { padding-left: 0.875rem; font-size: 0.75rem; font-weight: 500; color: var(--dlfb-muted); }
    .dlfb-connector--or { color: var(--dlfb-accent); }

    .dlfb-set {
        display: flex;
        flex-direction: column;
        gap: 0.375rem;
        padding: 0.5rem;
        border: 1px solid var(--dlfb-border);
        border-radius: 0.75rem;
    }
    .dlfb-set--selected { border-color: var(--dlfb-selected-border); box-shadow: 0 0 0 3px var(--dlfb-ring); }
    .dlfb-set__head {
        display: flex;
        align-items: center;
        gap: 0.625rem;
        width: 100%;
        padding: 0.25rem 0.375rem;
        text-align: left;
        border: 0;
        border-radius: 0.5rem;
        background: transparent;
    }
    .dlfb-set__head:hover { background: var(--dlfb-card); }
    .dlfb-set__title { flex: 1; font-weight: 500; }
    .dlfb-set__empty { padding: 0.25rem 0.5rem; }

    .dlfb-editor { min-width: 0; padding: 1.5rem; }
    @media (max-width: 639px) { .dlfb-editor { padding: 1rem; } }
    .dlfb-editor__head { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; }
    .dlfb-editor__heading { display: flex; flex-direction: column; gap: 0.25rem; }
    .dlfb-empty-editor { display: flex; flex-direction: column; gap: 0.5rem; padding: 2rem 0; }

    .dlfb-stack { display: flex; flex-direction: column; gap: 1rem; }
    .dlfb-stack--tight { gap: 0.5rem; }
    .dlfb-stack--loose { gap: 1.25rem; }
    .dlfb-row { display: flex; align-items: center; gap: 0.5rem; }
    .dlfb-row--wrap { flex-wrap: wrap; }
    .dlfb-row--baseline { align-items: baseline; }
    .dlfb-divider { padding-top: 1rem; border-top: 1px solid var(--dlfb-border); }

    .dlfb-title { margin: 0; font-size: 1.125rem; font-weight: 600; line-height: 1.4; }
    .dlfb-subtitle { margin: 0; font-size: 1rem; font-weight: 600; }
    .dlfb-lead { font-size: 1rem; }
    .dlfb-label { font-size: 0.8125rem; font-weight: 500; }
    .dlfb-muted { color: var(--dlfb-muted); }
    .dlfb-hint { font-size: 0.8125rem; }
    .dlfb-section-title { font-size: 0.75rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; color: var(--dlfb-muted); }
    .dlfb-tag { font-size: 0.75rem; padding: 0.0625rem 0.5rem; border: 1px solid var(--dlfb-border-strong); border-radius: 999px; color: var(--dlfb-muted); }
    .dlfb-note { margin: 0; padding: 0.625rem 0.75rem; font-size: 0.8125rem; border-radius: 0.5rem; background: var(--dlfb-warning-bg); color: var(--dlfb-warning-text); }

    .dlfb-btn {
        display: inline-flex;
        align-items: center;
        gap: 0.375rem;
        min-height: 2.25rem;
        padding: 0 0.75rem;
        font-size: 0.875rem;
        font-weight: 500;
        border: 1px solid var(--dlfb-border-strong);
        border-radius: 0.5rem;
        background: var(--dlfb-card);
    }
    .dlfb-btn:hover { border-color: var(--dlfb-muted); }
    .dlfb-btn--ghost { background: transparent; border-color: var(--dlfb-border); font-weight: 400; }
    .dlfb-btn--primary { background: var(--primary-600); border-color: var(--primary-600); color: #fff !important; }
    .dlfb-btn--primary:hover { background: var(--primary-500); }
    .dlfb-btn--danger { color: var(--dlfb-danger-text) !important; }
    .dlfb-btn--dashed { align-self: flex-start; background: transparent; border-style: dashed; color: var(--dlfb-accent) !important; }
    .dlfb-btn--back { align-self: flex-start; }

    .dlfb-link { padding: 0.25rem; border: 0; background: transparent; font-weight: 500; color: var(--dlfb-accent) !important; }
    .dlfb-link--small { align-self: flex-start; font-size: 0.8125rem; padding: 0.25rem 0.5rem; }

    .dlfb-segmented { display: inline-flex; padding: 0.125rem; border: 1px solid var(--dlfb-border); border-radius: 0.5rem; background: var(--dlfb-card); }
    .dlfb-segmented__option { padding: 0.25rem 0.75rem; font-size: 0.8125rem; border: 0; border-radius: 0.375rem; background: transparent; color: var(--dlfb-muted); }
    .dlfb-segmented__option[aria-checked='true'] { background: var(--primary-600); color: #fff; font-weight: 500; }

    .dlfb-reads { display: flex; flex-direction: column; gap: 0.375rem; padding: 0.875rem 1rem; border: 1px solid var(--dlfb-border); border-radius: 0.625rem; background: var(--dlfb-pane); }

    .dlfb-row-card {
        display: flex;
        gap: 0.5rem;
        align-items: flex-start;
        width: 100%;
        padding: 0.75rem;
        text-align: left;
        border: 1px solid var(--dlfb-border);
        border-radius: 0.625rem;
        background: var(--dlfb-card);
    }
    .dlfb-row-card:hover { border-color: var(--dlfb-border-strong); }

    /* Pills used for operators, compare-to and has / has none */
    .dlfb-choice { display: flex; flex-direction: column; gap: 0.75rem; }
    .dlfb-choice__group { display: flex; flex-direction: column; gap: 0.375rem; }
    .dlfb-choice__title { font-size: 0.75rem; font-weight: 500; color: var(--dlfb-muted); }
    .dlfb-choice__options { display: flex; flex-wrap: wrap; gap: 0.375rem; }
    .dlfb-choice--cards .dlfb-choice__options,
    .dlfb-choice__options--cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: 0.625rem; }
    .dlfb-pill {
        position: relative;
        display: inline-flex;
        align-items: center;
        min-height: 2.25rem;
        padding: 0.375rem 0.875rem;
        font-size: 0.8125rem;
        border: 1px solid var(--dlfb-border);
        border-radius: 999px;
        background: var(--dlfb-card);
        cursor: pointer;
        user-select: none;
    }
    .dlfb-pill:hover { border-color: var(--dlfb-border-strong); }
    .dlfb-pill--card { align-items: flex-start; border-radius: 0.625rem; padding: 0.75rem 0.875rem; font-size: 0.875rem; }
    .dlfb-pill:has(.dlfb-pill__input:checked) { background: var(--dlfb-selected); border-color: var(--dlfb-selected-border); font-weight: 500; }
    .dlfb-pill:has(.dlfb-pill__input:focus-visible) { outline: 2px solid var(--primary-500); outline-offset: 2px; }
    .dlfb-pill__input { position: absolute; opacity: 0; width: 1px; height: 1px; pointer-events: none; }
    .dlfb-pill__stack { display: flex; flex-direction: column; gap: 0.125rem; font-weight: 400; }
    .dlfb-fieldset { margin: 0; padding: 0; border: 0; display: flex; flex-direction: column; gap: 0.5rem; }

    /* Picker */
    .dlfb-picker { display: flex; flex-direction: column; gap: 1rem; }
    .dlfb-search {
        display: flex;
        align-items: center;
        gap: 0.5rem;
        min-height: 2.75rem;
        padding: 0 0.75rem;
        border: 1px solid var(--dlfb-border-strong);
        border-radius: 0.5rem;
        background: var(--dlfb-card);
        color: var(--dlfb-muted);
    }
    .dlfb-search:focus-within { border-color: var(--primary-500); box-shadow: 0 0 0 3px var(--dlfb-ring); }
    .dlfb .dlfb-search input { flex: 1; min-width: 0; height: 2.5rem; border: 0 !important; outline: 0 !important; background: transparent !important; color: var(--dlfb-text); font-size: 0.875rem; padding: 0 !important; box-shadow: none !important; appearance: none; -webkit-appearance: none; }
    .dlfb .dlfb-search input::-webkit-search-cancel-button { cursor: pointer; }
    .dlfb-tabs { display: flex; flex-wrap: wrap; gap: 0.25rem; }
    .dlfb-tab { padding: 0.375rem 0.75rem; font-size: 0.8125rem; border: 0; border-radius: 0.375rem; background: transparent; color: var(--dlfb-muted); }
    .dlfb-tab[aria-selected='true'] { background: var(--dlfb-selected); color: var(--dlfb-text); font-weight: 500; }
    .dlfb-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(13rem, 1fr)); gap: 0.375rem; }
    .dlfb-option {
        display: flex;
        align-items: center;
        gap: 0.625rem;
        min-height: 2.75rem;
        padding: 0.5rem 0.75rem;
        text-align: left;
        border: 1px solid var(--dlfb-border);
        border-radius: 0.5rem;
        background: var(--dlfb-card);
    }
    .dlfb-option:hover { border-color: var(--primary-500); }
    .dlfb-option--wide { width: 100%; }
    .dlfb-option__icon { flex: none; display: inline-flex; color: var(--dlfb-muted); }
    .dlfb-option__icon svg { width: 1rem; height: 1rem; }
    .dlfb-option__icon--related { color: var(--dlfb-accent); }
    .dlfb-option__label { flex: 1; min-width: 0; overflow-wrap: anywhere; }
    .dlfb-option__tag { flex: none; font-size: 0.75rem; color: var(--dlfb-muted); }
    .dlfb-search svg { width: 1rem; height: 1rem; flex: none; }

    /* Status line */
    .dlfb-status { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; padding-top: 0.75rem; font-size: 0.8125rem; color: var(--dlfb-muted); }
    .dlfb-status:empty { display: none; }
    .dlfb-status__issue { color: var(--dlfb-warning-text); font-weight: 500; }
    .dlfb-dot { width: 0.5rem; height: 0.5rem; border-radius: 999px; background: var(--dlfb-border-strong); }
    .dlfb-dot--ok { background: var(--dlfb-success); }
    .dlfb-dot--busy { background: var(--dlfb-muted); animation: dlfb-pulse 1s ease-in-out infinite; }
    .dlfb-dot--error { background: var(--dlfb-warning); }
    @keyframes dlfb-pulse { 50% { opacity: 0.3; } }
    @media (prefers-reduced-motion: reduce) { .dlfb-dot--busy { animation: none; } }

    /* While a click is on its way to the server, show its result straight away */
    .dlfb-card--pending, .dlfb-card--pending:hover,
    .dlfb-sub--pending, .dlfb-sub--pending:hover,
    .dlfb-row-card--pending, .dlfb-row-card--pending:hover { background: var(--dlfb-selected); border-color: var(--dlfb-selected-border); }
    .dlfb-card--pending, .dlfb-set--pending { box-shadow: 0 0 0 3px var(--dlfb-ring); }
    .dlfb-set--pending { border-color: var(--dlfb-selected-border); }
    .dlfb-card--pending .dlfb-badge { background: var(--primary-600); color: #fff; }
    .dlfb--selecting .dlfb-card--selected:not(.dlfb-card--pending),
    .dlfb--selecting .dlfb-set--selected:not(.dlfb-set--pending) { box-shadow: none; }
    .dlfb--selecting .dlfb-card--selected:not(.dlfb-card--pending):not(.dlfb-card--warning):not(.dlfb-card--blocking) { background: var(--dlfb-card); border-color: var(--dlfb-border); }
    .dlfb--selecting .dlfb-set--selected:not(.dlfb-set--pending) { border-color: var(--dlfb-border); }
    .dlfb--selecting .dlfb-sub--selected:not(.dlfb-sub--pending) { background: transparent; border-color: transparent; }
    .dlfb--selecting .dlfb-card--selected:not(.dlfb-card--pending) .dlfb-badge--on { background: var(--dlfb-border); color: var(--dlfb-muted); }
    .dlfb-removing { display: none !important; }

    .dlfb-editor { position: relative; }
    .dlfb-editor::before {
        content: '';
        position: absolute;
        inset: 0 0 auto 0;
        height: 2px;
        background: linear-gradient(90deg, transparent, var(--primary-500), transparent) no-repeat;
        background-size: 40% 100%;
        opacity: 0;
        pointer-events: none;
    }
    .dlfb--busy .dlfb-editor::before { opacity: 1; animation: dlfb-progress 0.9s linear infinite; }
    .dlfb--busy .dlfb-editor > * { opacity: 0.5; pointer-events: none; transition: opacity 0.1s; }
    @keyframes dlfb-progress { from { background-position: -100% 0; } to { background-position: 200% 0; } }
    @media (prefers-reduced-motion: reduce) { .dlfb-editor::before { animation: none !important; background-size: 100% 100%; } }

    .dlfb-sr { position: absolute; width: 1px; height: 1px; padding: 0; margin: -1px; overflow: hidden; clip: rect(0, 0, 0, 0); white-space: nowrap; border: 0; }
</style>
