<script setup>
import { Link, router } from '@inertiajs/vue3';
defineProps({ guest: Boolean });
</script>
<template><div class="studio">
<header><Link class="brand" :href="guest ? '/' : '/projects'"><b aria-hidden="true">▶</b>beine<span>.ai</span></Link><button v-if="!guest" class="quiet" @click="router.post('/logout')">Шығу ↗</button></header>
<slot />
<footer>© {{ new Date().getFullYear() }} beine.ai · Түлектерге арналған бейнестудия</footer></div></template>
<style>
:root {
    --bg: #0b0a10;
    --surface: #16141d;
    --surface-2: #1e1b27;
    --line: #2f2a3a;
    --line-strong: #4a4058;
    --text: #f5f1ff;
    --muted: #a9a1b8;
    --accent: #b58cff;
    --accent-soft: #3b2954;
    --gradient: linear-gradient(120deg, #ef89ff, #8b5cff 50%, #17daf1);
    --radius: 18px;
    --shadow: 0 18px 50px -24px rgb(0 0 0 / 80%);
}
* { box-sizing: border-box; }
html { color-scheme: dark; scroll-behavior: smooth; }
body { margin: 0; background: var(--bg); color: var(--text); font: 16px/1.55 Inter, "Segoe UI", system-ui, sans-serif; -webkit-font-smoothing: antialiased; }
::selection { background: #8b5cff66; }

.studio {
    min-height: 100vh; display: flex; flex-direction: column;
    background:
        radial-gradient(ellipse 60% 45% at 85% -5%, #3a1f5c66, transparent 70%),
        radial-gradient(ellipse 45% 35% at -5% 30%, #0f4a5a33, transparent 70%);
}
header {
    position: sticky; top: 0; z-index: 10; height: 72px;
    display: flex; align-items: center; justify-content: space-between;
    padding: 0 clamp(20px, 6vw, 90px);
    background: rgb(11 10 16 / 72%); backdrop-filter: blur(14px);
    border-bottom: 1px solid #ffffff0f;
}
footer { margin-top: auto; padding: 28px clamp(20px, 6vw, 90px); color: #7d7590; font-size: 13px; border-top: 1px solid #ffffff0a; }

a { color: #cbb4ff; text-decoration: none; transition: color .15s; }
a:hover { color: #fff; }
.brand { display: inline-flex; align-items: center; color: #fff; font-size: 27px; font-weight: 800; letter-spacing: -1.5px; }
.brand b {
    display: grid; place-items: center; width: 34px; height: 34px; margin-right: 10px;
    border-radius: 10px; background: var(--gradient); color: #110d19; font-size: 15px;
    box-shadow: 0 6px 20px -6px #8b5cffaa;
}
.brand span { color: var(--accent); }

main { width: min(1120px, 92%); margin: clamp(28px, 5vw, 64px) auto; }
h1, h2, h3, p { margin: 0 0 .65em; }
h1 { font-size: clamp(30px, 4vw, 52px); letter-spacing: -.045em; line-height: 1.1; }
h2 { font-size: 22px; letter-spacing: -.025em; }
h3 { font-size: 17px; letter-spacing: -.01em; }
small, .muted { color: var(--muted); }

.panel, .tile {
    background: linear-gradient(180deg, var(--surface-2), var(--surface));
    border: 1px solid var(--line); border-radius: var(--radius);
    padding: clamp(18px, 3vw, 30px); box-shadow: var(--shadow);
}
.tile { display: block; transition: border-color .2s, transform .2s, box-shadow .2s; }
.tile:hover { border-color: #8f6ccc; }
a.tile { color: var(--text); }
a.tile:hover { transform: translateY(-3px); box-shadow: 0 24px 60px -24px #6d3fd0aa; }
a.tile small { color: var(--accent); }

.row, .tabs { display: flex; align-items: center; gap: 12px; flex-wrap: wrap; }
.spread { justify-content: space-between; }
.grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(270px, 100%), 1fr)); gap: 18px; }
.stack { display: grid; gap: 16px; }
.section { margin: 26px 0; }

label { display: grid; gap: 7px; font-size: 14px; font-weight: 600; color: #ddd5ea; }
input, textarea, button { font: inherit; }
input, textarea {
    width: 100%; color: #fff; border-radius: 12px; border: 1px solid var(--line-strong);
    background: #0f0e15; padding: 12px 14px; transition: border-color .15s, box-shadow .15s;
}
input::placeholder, textarea::placeholder { color: #6f6880; }
input:hover, textarea:hover { border-color: #5d5170; }
input:focus, textarea:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 3px #b58cff33; }
input[type=file] { padding: 10px; cursor: pointer; }
input[type=file]::file-selector-button {
    margin-right: 12px; padding: 7px 12px; border: 1px solid var(--line-strong); border-radius: 8px;
    background: var(--surface-2); color: var(--text); font: inherit; font-size: 14px; cursor: pointer;
}
textarea { min-height: 90px; resize: vertical; }
button:focus-visible, a:focus-visible, summary:focus-visible { outline: 2px solid #b996fa; outline-offset: 2px; }

a.button { display: inline-flex; align-items: center; justify-content: center; text-decoration: none; }
button, a.button {
    cursor: pointer; border: 0; color: #160b24; font-weight: 700; padding: 11px 18px; border-radius: 12px;
    background: linear-gradient(110deg, #c9a0ff, #a99bff 60%, #7fd3ea);
    box-shadow: 0 8px 22px -10px #a07cffcc; transition: filter .15s, transform .15s, box-shadow .15s;
}
button:hover:not(:disabled), a.button:hover { filter: brightness(1.1); transform: translateY(-1px); }
button:active:not(:disabled) { transform: translateY(0); }
button:disabled { opacity: .45; cursor: not-allowed; box-shadow: none; }
.quiet, .tab { background: var(--surface-2); color: #e4dced; border: 1px solid var(--line-strong); box-shadow: none; }
.quiet:hover:not(:disabled), .tab:hover:not(:disabled) { border-color: #7a669a; filter: none; }
.tabs { padding: 5px; width: fit-content; max-width: 100%; background: #14121a; border: 1px solid var(--line); border-radius: 14px; }
.tab { border-color: transparent; background: transparent; padding: 9px 16px; border-radius: 10px; }
.tab.active { background: var(--accent-soft); color: #ecdcff; border-color: #8a62c0; }

details > summary { cursor: pointer; font-weight: 600; color: #ddd0f2; }
details[open] > summary { margin-bottom: 8px; }
.errors { color: #ffb4b8; margin: 0; }
.errors:empty { display: none; }
[role=status] { color: #9fe6c8; }

.auth { max-width: 460px; margin: clamp(36px, 9vh, 100px) auto; }
.auth h1 { font-size: 34px; }
.auth-badge {
    display: inline-block; margin-bottom: 18px; padding: 5px 12px; border-radius: 99px; font-size: 13px; font-weight: 600;
    color: #e3d2ff; background: #2a1f3b; border: 1px solid #4e3b6c;
}
.auth button { width: 100%; padding: 13px 18px; }

.thumb { width: 100%; height: 180px; object-fit: contain; background: #0e0d13; border-radius: 12px; border: 1px solid #ffffff0a; }
.tile h2, .tile h3 { overflow-wrap: anywhere; margin-top: 10px; }
.project-icon {
    display: grid; place-items: center; width: 48px; height: 48px; margin-bottom: 14px;
    border-radius: 14px; font-size: 24px; color: #e3cfff; background: #2c2140; border: 1px solid #4b3a66;
}
.empty { padding: 36px; text-align: center; border: 1px dashed #494053; border-radius: var(--radius); color: #b8afc6; background: #ffffff04; }
.progress { color: #d9baff; font-weight: 600; }

@media (max-width: 540px) {
    header { height: 60px; }
    .brand { font-size: 23px; }
    .brand b { width: 30px; height: 30px; }
    .auth { width: 92%; }
    .tabs { gap: 4px; width: 100%; }
    .tab { padding: 8px 11px; flex: 1; }
}
@media (prefers-reduced-motion: reduce) {
    * { transition: none !important; scroll-behavior: auto !important; }
}
</style>
