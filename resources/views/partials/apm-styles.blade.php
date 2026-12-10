{{-- Layout of the Application pages, on top of partials.styles. --}}
<style>
    .io-tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr)); gap: .75rem; }
    .io-tile { padding: .75rem 1rem; border-radius: .75rem; border: 1px solid rgba(127,127,127,.2); }
    .io-tile-label { font-size: .75rem; text-transform: uppercase; letter-spacing: .04em; }
    .io-tile-value { font-size: 1.5rem; font-weight: 600; font-variant-numeric: tabular-nums; }
    .io-grid-2 { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 28rem), 1fr)); gap: 1.5rem; }
    .io-num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .io-clip { max-width: 24rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; word-break: normal; }
    .io-link { text-decoration: underline; text-underline-offset: 2px; }
    .io-mono-sm { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .75rem; }

    /* The range switch: one row of buttons, the chosen one filled. */
    .io-switch { display: inline-flex; gap: .125rem; padding: .25rem; border-radius: .6rem; border: 1px solid rgba(127,127,127,.22); background: rgba(127,127,127,.04); }
    .io-switch button { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .8rem; padding: .3rem .7rem; border-radius: .4rem; opacity: .75; }
    .io-switch button:hover { opacity: 1; background: rgba(127,127,127,.1); }
    .io-switch button.io-switch-on { opacity: 1; background: #2563eb; color: #fff; }

    /* Nightwatch-style dashboard: titled panels of metric cards. */
    .io-panel { border: 1px solid rgba(127,127,127,.18); border-radius: 1rem; padding: 1rem; background: rgba(127,127,127,.03); }
    .io-panel-head { display: flex; justify-content: space-between; align-items: center; gap: 1rem; margin-bottom: .9rem; }
    .io-panel-title { display: flex; align-items: center; gap: .65rem; }
    .io-panel-title h2 { font-size: 1.1rem; font-weight: 600; }
    .io-panel-icon { display: grid; place-items: center; width: 2.1rem; height: 2.1rem; border-radius: .55rem; border: 1px solid rgba(127,127,127,.25); opacity: .8; }
    .io-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(100%, 22rem), 1fr)); gap: .75rem; }
    .io-card { display: flex; flex-direction: column; border: 1px solid rgba(127,127,127,.18); border-radius: .8rem; padding: 1.1rem 1.25rem .9rem; background: #fff; min-width: 0; }
    .dark .io-card { background: rgba(255,255,255,.03); }
    .io-card-head { display: flex; justify-content: space-between; align-items: flex-start; gap: 1rem; flex-wrap: wrap; }
    .io-card-body { flex: 1; margin-top: 1rem; min-width: 0; }
    .io-card-foot { display: flex; justify-content: space-between; gap: 1rem; margin-top: .75rem; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .72rem; opacity: .55; }
    .io-label { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .72rem; letter-spacing: .06em; text-transform: uppercase; opacity: .7; white-space: nowrap; }
    .io-big { font-size: 1.6rem; font-weight: 600; line-height: 1.25; margin-top: .3rem; font-variant-numeric: tabular-nums; }
    .io-big-sm { font-size: 1.25rem; text-align: right; }
    .io-legend { display: flex; gap: 1.5rem; flex-wrap: wrap; }
    .io-mark { display: inline-block; width: .3rem; height: .7rem; border-radius: 2px; margin-right: .4rem; vertical-align: -1px; }
    .io-card .io-clip { max-width: 16rem; }
    .io-empty { display: flex; align-items: center; min-height: 12rem; font-size: 1.6rem; font-weight: 600; line-height: 1.3; }
</style>
