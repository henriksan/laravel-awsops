{{-- Console pages use plain tables: the panel's compiled CSS has no utilities for them. --}}
<style>
    .io-table { width: 100%; border-collapse: collapse; font-size: .875rem; }
    .io-table th { text-align: left; font-weight: 600; padding: .4rem .6rem; border-bottom: 1px solid rgba(127,127,127,.3); white-space: nowrap; }
    .io-table td { padding: .4rem .6rem; border-bottom: 1px solid rgba(127,127,127,.15); vertical-align: top; }
    .io-mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: .8rem; word-break: break-all; }
    .io-muted { opacity: .65; }
    .io-stack { display: flex; flex-direction: column; gap: 1.5rem; }
    .io-row { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
    .io-scroll { overflow-x: auto; }
    .io-log { white-space: pre-wrap; word-break: break-word; }
</style>
