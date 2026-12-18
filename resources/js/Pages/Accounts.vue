<script setup>
import { computed } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import StudioShell from '../StudioShell.vue';

const props = defineProps({ accounts: Array, balances: Object, capcut: Object, errors: Object, serverCheck: Object });
const form = useForm({ name: '', token: '' });

const totalCredits = computed(() => Object.values(props.balances ?? {}).reduce((sum, info) => sum + (info?.credits ?? 0), 0));

function name(account) {
    return account.name;
}
function add() {
    form.post('/accounts', { preserveScroll: true, onSuccess: () => form.reset() });
}
function makeDefault(account, kind) {
    router.post('/accounts/' + account.id + '/default/' + kind, {}, { preserveScroll: true });
}
function remove(account) {
    if (confirm('«' + name(account) + '» аккаунтын тізімнен өшіресіз бе?')) {
        router.delete('/accounts/' + account.id, { preserveScroll: true });
    }
}
function disconnectCapcut() {
    if (confirm('CapCut аккаунтын сайттан ажыратасыз ба?')) {
        router.delete('/capcut', { preserveScroll: true });
    }
}
function refresh() {
    router.reload({ only: ['balances'], data: { fresh: 1 } });
}
</script>

<template>
    <StudioShell>
        <Head title="PixVerse аккаунттары" />
        <main>
            <Link class="back" href="/projects">← Жобалар</Link>
            <div class="row spread section">
                <div>
                    <small class="eyebrow">PixVerse</small>
                    <h1>Аккаунттар</h1>
                    <p class="muted">Әр жобаның «⚙ Генерация баптауларында» фото мен видео үшін осы тізімнен аккаунт таңдайсыз. «🖼 Фото» және «🎬 Видео» белгілері — жаңа жобалардағы әдепкі аккаунттар.</p>
                </div>
                <div class="total">
                    <b>⚡ {{ balances ? totalCredits.toLocaleString('ru-RU') : '…' }}</b>
                    <span>барлық кредит</span>
                    <button class="quiet" @click="refresh">↻ Жаңарту</button>
                </div>
            </div>

            <p v-if="!accounts.length" class="empty">Әзірге аккаунт жоқ. Төмендегі формамен PixVerse токенін қосыңыз — фото мен видео генерациясы соған дейін жұмыс істемейді.</p>
            <div v-else class="grid">
                <article v-for="account in accounts" :key="account.id" class="tile account" :class="{ active: account.video }">
                    <div class="badges">
                        <span v-if="account.photo" class="role photo">🖼 Фото</span>
                        <span v-if="account.video" class="role video">🎬 Видео</span>
                    </div>
                    <h2>{{ account.name }}</h2>
                    <small v-if="(balances?.[account.id]?.username ?? account.username) && (balances?.[account.id]?.username ?? account.username) !== account.name" class="plan">PixVerse: {{ balances?.[account.id]?.username ?? account.username }}</small>
                    <template v-if="balances">
                        <template v-if="balances[account.id] && !balances[account.id].error">
                            <p class="credits">⚡ {{ balances[account.id].credits.toLocaleString('ru-RU') }} <small>кредит</small></p>
                            <small class="plan">{{ balances[account.id].plan || '—' }} тарифі</small>
                            <div v-if="balances[account.id].slots" class="slots" title="PixVerse-те бір уақытта жасалып жатқан генерациялар (бос орындар саны)">
                                <span>🖼 {{ balances[account.id].slots.image.used }}/{{ balances[account.id].slots.image.limit }}</span>
                                <span>🎬 {{ balances[account.id].slots.video.used }}/{{ balances[account.id].slots.video.limit }}</span>
                                <small class="muted">қазір жасалуда{{ balances[account.id].slots.shared ? ' · ортақ орындар' : '' }}</small>
                            </div>
                        </template>
                        <p v-else class="errors">{{ balances[account.id]?.error ?? 'Токен жарамсыз немесе мерзімі өткен' }}</p>
                    </template>
                    <p v-else class="credits loading">⚡ …</p>
                    <div class="row actions">
                        <button v-if="!account.photo" class="quiet" @click="makeDefault(account, 'photo')">🖼 Фотоға әдепкі</button>
                        <button v-if="!account.video" class="quiet" @click="makeDefault(account, 'video')">🎬 Видеоға әдепкі</button>
                        <button class="quiet danger" @click="remove(account)">Өшіру</button>
                    </div>
                </article>
            </div>

            <section v-if="serverCheck" class="panel section server-check">
                <small class="eyebrow">Сервер</small>
                <h2>🛠 Worker тексерісі</h2>
                <p class="muted">Соңғы тексеріс: {{ new Date(serverCheck.checked_at).toLocaleString() }} · PHP {{ serverCheck.php }}</p>
                <ul>
                    <li :class="serverCheck.proc_open ? 'ok' : 'errors'">proc_open: {{ serverCheck.proc_open ? 'бар ✓' : 'ЖОҚ ✗' }}</li>
                    <li :class="serverCheck.node ? 'ok' : 'errors'">Node.js: {{ serverCheck.node || 'ЖОҚ ✗' }}</li>
                    <li :class="serverCheck.pixverse ? 'ok' : 'errors'">PixVerse CLI: {{ serverCheck.pixverse || 'ЖОҚ ✗' }}</li>
                </ul>
            </section>

            <section class="panel capcut section">
                <div>
                    <small class="eyebrow">CapCut</small>
                    <h2>🎞 CapCut аккаунты</h2>
                    <p class="muted">Фильмдер CapCut-тың ресми MCP сервері арқылы жиналып, осы аккаунттың бұлтында сақталады. Кіру CapCut-тың өз бетінде жасалады — құпия сөз сайтқа берілмейді.</p>
                </div>
                <div class="capcut-state">
                    <p v-if="!capcut" class="muted loading">Тексерілуде…</p>
                    <template v-else-if="capcut.connected">
                        <p v-if="capcut.error" class="errors">{{ capcut.error }}</p>
                        <p v-else class="ok">✓ Қосылған{{ capcut.nickname ? ': ' + capcut.nickname : '' }}</p>
                        <div class="row actions">
                            <a class="button quiet" href="/capcut/connect">Басқа аккаунтпен кіру</a>
                            <button class="quiet danger" @click="disconnectCapcut">Ажырату</button>
                        </div>
                    </template>
                    <a v-else class="button" href="/capcut/connect">CapCut аккаунтын қосу</a>
                    <p v-if="errors?.capcut" class="errors">{{ errors.capcut }}</p>
                </div>
            </section>

            <form class="panel stack section" @submit.prevent="add">
                <h2>+ Аккаунт қосу</h2>
                <label>Аты
                    <input v-model="form.name" required maxlength="60" placeholder="Мысалы: anodor4" autocomplete="off">
                </label>
                <p v-if="form.errors.name" class="errors">{{ form.errors.name }}</p>
                <label>PixVerse токені
                    <textarea v-model="form.token" rows="3" required placeholder="eyJ… (PixVerse токені)" autocomplete="off" spellcheck="false"></textarea>
                </label>
                <small class="muted">Токен PixVerse-те тексеріледі де, базада шифрланып сақталады. Бар токенді қайта қоссаңыз, оның аты жаңарады.</small>
                <p v-if="form.errors.token" class="errors">{{ form.errors.token }}</p>
                <button :disabled="form.processing">{{ form.processing ? 'Тексерілуде…' : 'Аккаунтты қосу' }}</button>
            </form>
        </main>
    </StudioShell>
</template>

<style scoped>
.capcut { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 18px; align-items: center; }
.capcut > div:first-child { flex: 1 1 340px; }
.capcut-state { display: grid; gap: 10px; justify-items: start; }
.ok { color: #9fe3c4; font-weight: 700; }
.back { display: inline-flex; padding: 7px 14px; border-radius: 99px; background: var(--surface-2); border: 1px solid var(--line); font-size: 14px; }
.eyebrow { text-transform: uppercase; letter-spacing: .12em; font-size: 12px; font-weight: 700; color: var(--accent); }
.total { display: grid; gap: 4px; justify-items: start; padding: 14px 18px; border-radius: 14px; background: var(--surface); border: 1px solid var(--line); }
.total b { font-size: 28px; line-height: 1.1; }
.total span { font-size: 12px; color: var(--muted); }
.total button { padding: 5px 10px; font-size: 12px; border-radius: 8px; }
.account { display: grid; gap: 6px; align-content: start; }
.account.active { border-color: #8a62c0; box-shadow: 0 20px 50px -26px #6d3fd0cc; }
.account h2 { margin: 4px 0 0; overflow-wrap: anywhere; }
.badges { display: flex; gap: 6px; min-height: 24px; }
.role { padding: 2px 10px; border-radius: 99px; font-size: 12px; font-weight: 700; border: 1px solid; }
.role.photo { color: #a9d4ff; background: #192b40; border-color: #2f5279; }
.role.video { color: #e3cfff; background: #2c2140; border-color: #6b4c96; }
.credits { margin: 6px 0 0; font-size: 26px; font-weight: 800; color: #ffd88a; }
.credits small { font-size: 13px; color: var(--muted); font-weight: 600; }
.plan { color: var(--muted); }
.slots { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-top: 6px; }
.slots span { padding: 2px 10px; border-radius: 99px; font-size: 12px; font-weight: 700; background: var(--surface-2); border: 1px solid var(--line); }
.actions { margin-top: 12px; }
.actions button { padding: 7px 12px; font-size: 13px; }
.danger { color: #ffb4b8; border-color: #743038; }
.loading { animation: blink 1.2s ease-in-out infinite; }
@keyframes blink { 50% { opacity: .4; } }
</style>
