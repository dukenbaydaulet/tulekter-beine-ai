<script setup>
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { useForm } from '@inertiajs/vue3';

const props = defineProps({ projectId: Number, settings: Object, catalog: Object, accounts: Array, filmDefaults: Object });
const form = useForm(JSON.parse(JSON.stringify(props.settings)));

function modelsFor(mode, current) {
    const list = props.catalog?.[mode] ?? [];
    return list.length ? list : [{ id: current, name: current, qualities: [], ratios: [], durations: [] }];
}
const imageModels = computed(() => modelsFor('image', form.photo.model));
const videoModels = computed(() => modelsFor('video', form.video.model));
const photoModel = computed(() => imageModels.value.find(model => model.id === form.photo.model) ?? imageModels.value[0]);
const videoModel = computed(() => videoModels.value.find(model => model.id === form.video.model) ?? videoModels.value[0]);
const templateQualities = computed(() => props.catalog?.template_qualities?.length ? props.catalog.template_qualities : [form.video.template_quality]);

function keepSupported(section, model) {
    if (!model) return;
    if (model.qualities.length && !model.qualities.includes(form[section].quality)) form[section].quality = model.qualities[0];
    if (form[section].aspect_ratio !== 'auto' && model.ratios.length && !model.ratios.includes(form[section].aspect_ratio)) form[section].aspect_ratio = 'auto';
    if (section === 'video' && model.durations?.length && !model.durations.includes(Number(form.video.duration))) {
        form.video.duration = model.durations.includes(5) ? 5 : model.durations[0];
    }
}
watch(photoModel, model => keepSupported('photo', model));
watch(videoModel, model => keepSupported('video', model));

function accountOptions(section) {
    const list = props.accounts ?? [];
    return list.some(account => account.id === form[section].account)
        ? list
        : [...list, { id: form[section].account, name: list.length ? 'Өшірілген аккаунт' : 'Жүктелуде…', credits: null }];
}
function accountLabel(account) {
    const credits = account.credits === null || account.credits === undefined ? '' : ' · ⚡ ' + account.credits.toLocaleString('ru-RU');
    return account.name + (account.plan ? ' (' + account.plan + ')' : '') + credits;
}
const accountName = section => accountOptions(section).find(account => account.id === form[section].account)?.name;

/** Settings save themselves a moment after each change, so a page refresh never brings back the old values. */
const saved = computed(() => form.recentlySuccessful);
const failed = computed(() => Object.keys(form.errors).length > 0);
const pending = ref(false);
let timer = null;
function save() {
    clearTimeout(timer);
    pending.value = false;
    if (!form.isDirty) return;
    if (form.processing) {
        schedule(300);
        return;
    }
    const sent = JSON.stringify(form.data());
    form.post('/projects/' + props.projectId + '/settings', {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => {
            // Only what was sent is saved; anything typed meanwhile is saved by the next round.
            form.defaults(JSON.parse(sent));
            if (form.isDirty) schedule(300);
        },
    });
}
function schedule(delay = 700) {
    clearTimeout(timer);
    pending.value = true;
    timer = setTimeout(save, delay);
}
watch(() => JSON.stringify(form.data()), () => {
    if (form.isDirty) schedule();
});
function flush() {
    if (pending.value) save();
}
window.addEventListener('beforeunload', flush);
onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', flush);
    flush();
});
</script>

<template>
    <details class="panel settings">
        <summary>
            <div>
                <h2>⚙ Генерация баптаулары</h2>
                <small>Фото: {{ accountName('photo') }} · {{ photoModel?.name ?? form.photo.model }} · {{ form.photo.relax_mode ? 'релакс-режим' : 'кредитпен' }} — Видео: {{ accountName('video') }}</small>
            </div>
        </summary>
        <form class="stack" @submit.prevent="save">
            <p v-if="!catalog" class="muted loading">PixVerse модельдері жүктелуде…</p>
            <div class="columns">
                <fieldset class="stack">
                    <legend>🖼 Фото жақсарту</legend>
                    <label>Аккаунт
                        <select v-model="form.photo.account">
                            <option v-for="account in accountOptions('photo')" :key="account.id" :value="account.id">{{ accountLabel(account) }}</option>
                        </select>
                    </label>
                    <p v-show="form.errors['photo.account']" class="errors">{{ form.errors['photo.account'] }}</p>
                    <label>Модель
                        <select v-model="form.photo.model">
                            <option v-for="model in imageModels" :key="model.id" :value="model.id">{{ model.name }}</option>
                        </select>
                    </label>
                    <div v-if="photoModel.qualities.length" class="option-group">
                        <span>Сапа</span>
                        <div class="chips">
                            <button v-for="quality in photoModel.qualities" :key="quality" type="button" class="chip-option"
                                :class="{ on: form.photo.quality === quality }" @click="form.photo.quality = quality">{{ quality }}</button>
                        </div>
                    </div>
                    <div class="option-group">
                        <span>Арақатынас</span>
                        <div class="chips">
                            <button type="button" class="chip-option" :class="{ on: form.photo.aspect_ratio === 'auto' }"
                                title="Бөлімге қарай: адамдар 3:4, мектеп 9:16, жалпы 4:3" @click="form.photo.aspect_ratio = 'auto'">Авто</button>
                            <button v-for="ratio in photoModel.ratios" :key="ratio" type="button" class="chip-option"
                                :class="{ on: form.photo.aspect_ratio === ratio }" @click="form.photo.aspect_ratio = ratio">{{ ratio }}</button>
                        </div>
                    </div>
                    <label class="switch">
                        <input v-model="form.photo.relax_mode" type="checkbox">
                        <span class="track" aria-hidden="true"></span>
                        <span>Релакс-режим <small>— кредит жұмсамай, баяуырақ генерация</small></span>
                    </label>
                    <label>Промпт
                        <textarea v-model="form.photo.prompt" maxlength="4000" rows="4"
                            placeholder="Авто — бос қалдырсаңыз, промптты GPT әр фотоға қарап өзі жазады"></textarea>
                    </label>
                    <p v-for="key in ['model','quality','aspect_ratio','prompt']" v-show="form.errors['photo.'+key]" :key="key" class="errors">{{ form.errors['photo.'+key] }}</p>
                </fieldset>

                <fieldset class="stack">
                    <legend>🎬 Видео</legend>
                    <label>Аккаунт
                        <select v-model="form.video.account">
                            <option v-for="account in accountOptions('video')" :key="account.id" :value="account.id">{{ accountLabel(account) }}</option>
                        </select>
                    </label>
                    <p v-show="form.errors['video.account']" class="errors">{{ form.errors['video.account'] }}</p>
                    <div class="template-box">
                        <b>Адамдар · «Вырасти» шаблоны</b>
                        <small>Бұрынғы және қазіргі суреттен өсу видеосы. Ұзақтығын шаблон белгілейді (5 сек).</small>
                        <div class="chips">
                            <button v-for="quality in templateQualities" :key="quality" type="button" class="chip-option"
                                :class="{ on: form.video.template_quality === quality }" @click="form.video.template_quality = quality">{{ quality }}</button>
                        </div>
                        <p v-show="form.errors['video.template_quality']" class="errors">{{ form.errors['video.template_quality'] }}</p>
                    </div>
                    <small class="muted">Мектеп және жалпы суреттер:</small>
                    <label>Модель
                        <select v-model="form.video.model">
                            <option v-for="model in videoModels" :key="model.id" :value="model.id">{{ model.name }}</option>
                        </select>
                    </label>
                    <div v-if="videoModel.qualities.length" class="option-group">
                        <span>Рұқсат</span>
                        <div class="chips">
                            <button v-for="quality in videoModel.qualities" :key="quality" type="button" class="chip-option"
                                :class="{ on: form.video.quality === quality }" @click="form.video.quality = quality">{{ quality }}</button>
                        </div>
                    </div>
                    <div class="option-group">
                        <span>Арақатынас</span>
                        <div class="chips">
                            <button type="button" class="chip-option" :class="{ on: form.video.aspect_ratio === 'auto' }"
                                title="Фотоның өз арақатынасы" @click="form.video.aspect_ratio = 'auto'">Авто</button>
                            <button v-for="ratio in videoModel.ratios" :key="ratio" type="button" class="chip-option"
                                :class="{ on: form.video.aspect_ratio === ratio }" @click="form.video.aspect_ratio = ratio">{{ ratio }}</button>
                        </div>
                    </div>
                    <label v-if="videoModel.durations?.length">Ұзақтығы
                        <select v-model.number="form.video.duration">
                            <option v-for="seconds in videoModel.durations" :key="seconds" :value="seconds">{{ seconds }} сек.</option>
                        </select>
                    </label>
                    <label class="switch">
                        <input v-model="form.video.relax_mode" type="checkbox">
                        <span class="track" aria-hidden="true"></span>
                        <span>Релакс-режим <small>— жеңілдікпен, баяуырақ</small></span>
                    </label>
                    <label>Промпт
                        <textarea v-model="form.video.prompt" maxlength="4000" rows="3"
                            placeholder="Авто — бос қалдырсаңыз, бөлімге сай дайын промпт қолданылады"></textarea>
                    </label>
                    <p v-for="key in ['model','quality','aspect_ratio','duration','prompt']" v-show="form.errors['video.'+key]" :key="key" class="errors">{{ form.errors['video.'+key] }}</p>
                </fieldset>

                <fieldset class="stack film">
                    <legend>🎞 Фильм шаблоны</legend>
                    <small class="muted">«Ақөзен мектебі 20 жылдық» стилі: алтын сан мен жазу, әр түлектің видеосы үстінде жылдар, астында аты-жөні, соңында топ суреті және шаблон музыкасы. Бос қалдырсаңыз, жоба атауынан өздігінен толады.</small>
                    <label>Кіріспе жазуы
                        <textarea v-model="form.film.title" maxlength="300" rows="3" :placeholder="filmDefaults?.title"></textarea>
                    </label>
                    <div class="film-row">
                        <label>Алтын сан
                            <input v-model="form.film.number" maxlength="10" :placeholder="filmDefaults?.number || 'жоқ'">
                        </label>
                        <label>Жылдар (видео үстінде)
                            <input v-model="form.film.years" maxlength="40" :placeholder="filmDefaults?.years || 'жоқ'">
                        </label>
                    </div>
                    <label>Соңғы жазу
                        <textarea v-model="form.film.outro" maxlength="200" rows="2" :placeholder="filmDefaults?.outro"></textarea>
                    </label>
                    <p v-for="key in ['title','number','years','outro']" v-show="form.errors['film.'+key]" :key="key" class="errors">{{ form.errors['film.'+key] }}</p>
                </fieldset>
            </div>
            <div class="row">
                <span v-if="form.processing || pending" class="muted" role="status">Сақталуда…</span>
                <span v-else-if="failed" class="errors" role="alert">Сақталмады — жоғарыдағы қызыл жазуларды түзетіңіз.</span>
                <span v-else-if="saved" class="ok" role="status">✓ Сақталды. Келесі генерациядан бастап қолданылады.</span>
                <span v-else class="muted">Өзгерістер өздігінен сақталады.</span>
            </div>
        </form>
    </details>
</template>

<style scoped>
.ok { color: #9fe3c4; font-weight: 600; }
.settings > summary { list-style: none; display: flex; justify-content: space-between; align-items: center; cursor: pointer; }
.settings > summary::after { content: '＋'; color: var(--accent); font-size: 20px; }
.settings[open] > summary::after { content: '−'; }
.settings > summary h2 { margin: 0; }
.settings[open] > summary { margin-bottom: 18px; }
.columns { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(340px, 100%), 1fr)); gap: 18px; }
fieldset { margin: 0; padding: 18px; border: 1px solid var(--line); border-radius: 14px; background: #0f0e15; min-width: 0; }
legend { padding: 0 8px; font-weight: 700; color: #e9dcff; }
select {
    width: 100%; color: #fff; font: inherit; border-radius: 12px; border: 1px solid var(--line-strong);
    background: #16141d; padding: 11px 12px; cursor: pointer;
}
select:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 3px #b58cff33; }
.option-group { display: grid; gap: 7px; font-size: 14px; font-weight: 600; color: #ddd5ea; }
.chips { display: flex; flex-wrap: wrap; gap: 6px; }
.chip-option {
    padding: 6px 12px; border-radius: 9px; font-size: 13px; font-weight: 600; box-shadow: none;
    background: var(--surface-2); color: #d9d0e6; border: 1px solid var(--line-strong);
}
.chip-option.on { background: var(--accent-soft); color: #f1e6ff; border-color: #9a6bd0; }
.film-row { display: grid; grid-template-columns: 1fr 2fr; gap: 12px; }
.template-box { display: grid; gap: 8px; padding: 12px 14px; border-radius: 12px; background: #1c1628; border: 1px solid #3e2f57; }
.switch { display: flex; align-items: center; gap: 10px; cursor: pointer; font-weight: 600; }
.switch input { position: absolute; opacity: 0; width: 1px; height: 1px; }
.track { position: relative; flex-shrink: 0; width: 42px; height: 24px; border-radius: 99px; background: #2b2735; border: 1px solid var(--line-strong); transition: background .2s; }
.track::after { content: ''; position: absolute; top: 3px; left: 3px; width: 16px; height: 16px; border-radius: 50%; background: #cfc6dc; transition: transform .2s, background .2s; }
.switch input:checked + .track { background: #6d3fd0; border-color: #9a6bd0; }
.switch input:checked + .track::after { transform: translateX(18px); background: #fff; }
.switch input:focus-visible + .track { outline: 2px solid #b996fa; outline-offset: 2px; }
.switch small { font-weight: 400; }
.loading { animation: blink 1.2s ease-in-out infinite; }
@keyframes blink { 50% { opacity: .45; } }
</style>
