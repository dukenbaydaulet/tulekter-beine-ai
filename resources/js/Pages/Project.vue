<script setup>
import {ref,computed} from 'vue';
import {Head,Link,router,useForm,usePoll} from '@inertiajs/vue3';
import StudioShell from '../StudioShell.vue';
import GenerationSettings from '../GenerationSettings.vue';
const props=defineProps({project:Object,materials:Array,invite:String,openAiConfigured:Boolean,queueStalled:Boolean,settings:Object,catalog:Object,credits:Object,openAiUsage:Object,accounts:Array,filmDefaults:Object,film:{type:Object,default:()=>({})}});
const tokenText=count=>count>=10000?Math.round(count/1000).toLocaleString('ru-RU')+'k':count.toLocaleString('ru-RU');
const usdText=value=>'$'+(value>=1?value.toFixed(2):value>=0.01?value.toFixed(3):value.toFixed(4));
const openAiTitle=usage=>usage.calls+' сұрау · кіріс '+usage.input_tokens.toLocaleString('ru-RU')+' · шығыс '+usage.output_tokens.toLocaleString('ru-RU')+' токен'+(usage.unpriced?' · бағасы белгісіз модель бар':'')+' · бағасы шамамен'
const deleteProject=()=>{
  const typed=window.prompt('«'+props.project.name+'» жобасы толығымен өшеді: барлық адамдар, суреттер, видеолар және фильм. Бұл әрекетті қайтару мүмкін емес.\n\nРастау үшін жоба атауын жазыңыз:');
  if(typed===null)return;
  if(typed.trim()!==props.project.name.trim()){window.alert('Атауы сәйкес келмеді, жоба өшірілмеді.');return;}
  router.delete('/projects/'+props.project.id);
};
const categories={people:'Адамдар',school:'Мектеп',gallery:'Жалпы суреттер',vignette:'Винетка'};
const selected=ref('people'),adding=ref(false),copied=ref(false),inputKey=ref(0);
const form=useForm({category:'people',name:'',status:'',file:null,second:null});
const filenameOrder = new Intl.Collator('kk', {numeric:true, sensitivity:'base'});
const items = computed(() => {
    const section = props.materials.filter(material => material.category === selected.value);
    return section.sort((left,right) => {
        if (left.source_filename && right.source_filename) {
            return filenameOrder.compare(left.source_filename,right.source_filename) || left.id-right.id;
        }
        return Number(Boolean(right.source_filename))-Number(Boolean(left.source_filename)) || left.id-right.id;
    });
});
function cardNumber(material,index) {
    const number = material.source_filename?.match(/^(\d+)(?:-|\.)/);
    return number ? Number(number[1]) : index+1;
}
function select(key){selected.value=key;adding.value=false;form.reset();form.clearErrors();inputKey.value++}
function save(){form.category=selected.value;form.post('/projects/'+props.project.id+'/materials',{forceFormData:true,preserveScroll:true,onSuccess:()=>select(selected.value)})}
function media(item,slot){return '/projects/'+props.project.id+'/media/'+item.id+'/'+slot}
function downloadUrl(url){return url+(url.includes('?')?'&':'?')+'download=1'}
const photoDialog = ref(null);
const preview = ref(null);

function openPhoto(url, title, filename = title) {
    preview.value = {url, title, filename};
    photoDialog.value.showModal();
}

function openMaterialPhoto(item, slot, enhanced = false) {
    const period = item.second ? (slot === 'second' ? 'қазіргі' : 'бұрынғы') : '';
    const title = [item.name, period, enhanced ? 'жақсартылған' : 'түпнұсқа'].filter(Boolean).join(' · ');
    openPhoto(media(item, enhanced ? 'enhanced_'+slot : slot), title);
}
async function copy(){try{await navigator.clipboard.writeText(props.invite);copied.value=true}catch{document.querySelector('#invite').select()}}
const images='image/jpeg,image/png,image/webp';
const render=useForm({});
const enhancement=useForm({});
const client=useForm({name:'',phone:'',password:''});
const clientSaved=ref(false);
function addClient(){
    clientSaved.value=false;
    client.post('/projects/'+props.project.id+'/clients',{preserveScroll:true,onSuccess:()=>{client.reset();clientSaved.value=true}});
}
function inProgress(material) {
    return ['queued','processing','animating'].includes(material.photo_state);
}
/** A photo can be queued while its pair is still being processed; only a video job or the photo itself blocks it. */
function slotBusy(material, slot) {
    return inProgress(material) && (!material.pending_slots?.length || material.pending_slots.includes(slot));
}
const sectionPhotos=computed(()=>items.value.filter(m=>m.mime.startsWith('image/')));
const availableCount=computed(()=>sectionPhotos.value.filter(m=>!inProgress(m)).length);
function videoReady(item) {
    return item.enhanced_file && (!(item.category==='people' || item.second) || item.enhanced_second);
}
const videoCount=computed(()=>sectionPhotos.value.filter(m=>!inProgress(m) && videoReady(m)).length);
function processItem(item,action,slot) {
    enhancement.transform(()=>slot ? {action,slot} : {action})
        .post('/projects/'+props.project.id+'/materials/'+item.id+'/enhance',{preserveScroll:true});
}
function startSection(action) {
    enhancement.transform(()=>({action}))
        .post('/projects/'+props.project.id+'/sections/'+selected.value+'/process',{preserveScroll:true});
}
const photoStates={partial:'Бір фото дайын',animating:'Видео жасалуда',original:'Түпнұсқа',queued:'Кезекте',processing:'Фото өңделуде',imported:'Архивтегі өңделген фото',ready:'OpenAI мақұлдады',rejected:'OpenAI түзету сұрады',failed:'Өңдеу аяқталмады'};
const filmClipCount=computed(()=>props.materials.filter(m=>m.clip || m.mime.startsWith('video/')).length);
/** Photos (and card videos) being generated right now, and those waiting for a free PixVerse slot. */
function slotCount(material, state) {
    return (material.pending_slots ?? []).filter(slot => (material.slot_status?.[slot] ?? 'queued') === state).length;
}
const working=computed(()=>props.materials.reduce((sum,m)=>sum+slotCount(m,'processing')+(m.photo_state==='animating'?1:0),0));
const waiting=computed(()=>props.materials.reduce((sum,m)=>sum+slotCount(m,'queued')+(m.photo_state==='queued' && !m.pending_slots?.length?1:0),0));
const busy=computed(()=>['queued','running'].includes(props.project.render_status));
const labels={queued:'Кезекте',running:'Фильм жиналуда',failed:'Монтаж аяқталмады',ready:'Фильм дайын'};
import {watch} from 'vue';
const poll=usePoll(5000,{only:['project','materials','queueStalled','credits','openAiUsage']},{autoStart:false});
watch(()=>busy.value || props.materials.some(inProgress),value=>value?poll.start():poll.stop(),{immediate:true});
const categoryCounts=computed(()=>Object.fromEntries(Object.keys(categories).map(key=>[key,props.materials.filter(m=>m.category===key).length])));
const stateTones={ready:'good',imported:'good',partial:'info',original:'neutral',queued:'info',processing:'info',animating:'info',rejected:'warn',failed:'bad'};
const creditSync=useForm({});
function syncCredits(){creditSync.post('/projects/'+props.project.id+'/credits/sync',{preserveScroll:true})}
function creditText(c){return [c.image||!c.video?'фото '+c.image:null,c.video?'видео '+c.video:null].filter(Boolean).join(' · ')}
const renderTones={queued:'info',running:'info',failed:'bad',ready:'good'};
</script>
<template><StudioShell><Head :title="project.name"/><main>
<Link class="back" href="/projects">← Жобалар</Link>

<div class="page-head section">
    <div><small class="eyebrow">Жоба</small><h1>{{project.name}}</h1><button v-if="settings" type="button" class="delete-project" @click="deleteProject">🗑 Жобаны өшіру</button></div>
    <div class="stats">
        <div class="stat"><b>{{materials.length}}</b><span>материал</span></div>
        <div class="stat"><b>{{filmClipCount}}</b><span>дайын видео</span></div>
        <div v-if="credits" class="stat credit-stat">
            <b>⚡ {{credits.image+credits.video}}</b>
            <span>кредит · фото {{credits.image}} · видео {{credits.video}}<template v-if="credits.pending"> · {{credits.pending}} есептелуде</template></span>
            <button class="quiet sync" :disabled="creditSync.processing" title="PixVerse-тен кредиттерді қайта есептеу" @click="syncCredits">{{creditSync.processing?'…':'↻ Жаңарту'}}</button>
            <Link href="/accounts" class="accounts-link">Аккаунттар →</Link>
            <small v-if="creditSync.errors.credits" class="errors">{{creditSync.errors.credits}}</small>
        </div>
        <div v-if="invite && (working || waiting)" class="stat work-stat" title="Бір уақытта бірнеше карточка өңделеді — PixVerse аккаунтындағы бос орындар санына дейін">
            <b><span class="spin" aria-hidden="true">⏳</span> {{working}}</b>
            <span>генерация жүріп жатыр<template v-if="waiting"> · {{waiting}} кезекте</template></span>
        </div>
        <div v-if="openAiUsage" class="stat ai-stat" :title="openAiTitle(openAiUsage)">
            <b>🤖 {{usdText(openAiUsage.cost_usd)}}</b>
            <span>OpenAI · {{tokenText(openAiUsage.tokens)}} токен · {{openAiUsage.calls}} сұрау</span>
        </div>
        <div v-if="project.render_status" class="stat"><span class="chip" :class="renderTones[project.render_status]">{{project.render_status==='failed'?'Монтаж қатесі':labels[project.render_status]}}</span><span>фильм</span></div>
    </div>
</div>

<div v-if="queueStalled" class="alert section" role="alert"><b>⚠ Кезек өңдеушісі (worker) іске қосылмаған.</b><span>Тапсырмалар «Кезекте» күйінде тұрып қалады. Жоба папкасында <code>.\dev.cmd</code> командасын іске қосыңыз.</span></div>

<div v-if="invite" class="admin-grid section">
    <div class="panel stack">
        <div><h2>🔗 Шақыру сілтемесі</h2><small>Клиентке жіберіңіз — ол осы жобаға материал жүктей алады.</small></div>
        <div class="row"><input style="flex:1;min-width:180px" id="invite" aria-label="Клиентке шақыру сілтемесі" :value="invite" readonly @focus="$event.target.select()"><button class="quiet" @click="copy">{{copied?'✓ Көшірілді':'Көшіру'}}</button></div>
    </div>
    <details class="panel"><summary><h2>👤 Жобаға клиент қосу</h2></summary>
        <form class="stack" @submit.prevent="addClient"><label>Клиенттің аты<input v-model="client.name" required></label><label>Телефоны<input type="tel" v-model="client.phone" placeholder="+7 (___) ___-__-__" required></label><label>Жаңа клиенттің паролі<input v-model="client.password" type="password" minlength="4" autocomplete="new-password"></label><small>Бұрыннан бар клиент үшін пароль өрісін бос қалдырыңыз.</small><p class="errors">{{Object.values(client.errors).join(' ')}}</p><button :disabled="client.processing">Клиентті қосу</button><p v-if="clientSaved" role="status">Клиент жобаға қосылды.</p></form>
    </details>
</div>

<GenerationSettings v-if="settings" class="section" :project-id="project.id" :settings="settings" :catalog="catalog" :accounts="accounts" :film-defaults="filmDefaults" />

<nav class="tabs section" aria-label="Материал түрлері"><button v-for="(title,key) in categories" :key="key" class="tab" :class="{active:key===selected}" @click="select(key)">{{title}} <span class="count">{{categoryCounts[key]}}</span></button></nav>

<div class="row spread toolbar"><h2>{{categories[selected]}} <small>({{items.length}})</small></h2><button :class="{quiet:adding}" @click="adding=!adding">{{adding?'Жабу ×':'+ Материал қосу'}}</button></div>

<form v-if="adding" :key="inputKey" class="panel section stack add-form" @submit.prevent="save">
    <div class="form-grid">
        <label>{{selected==='people'?'Аты-жөні':'Атауы (міндетті емес)'}}<input v-model="form.name" maxlength="180" :required="selected==='people'"></label>
        <label v-if="selected==='people'" class="wide">Сыныбы, тобы немесе қосымша ақпарат (міндетті емес)<textarea v-model="form.status" maxlength="2000"/></label>
        <label>{{selected==='people'?'Бұрынғы суреті':selected==='vignette'?'Винетка фотосы':invite?'Фото немесе видео':'Фото'}}<input type="file" :accept="!invite || ['people','vignette'].includes(selected)?images:images+',video/mp4,video/quicktime,video/webm'" required @change="form.file=$event.target.files[0]"></label>
        <label v-if="selected==='people'">Қазіргі суреті<input type="file" :accept="images" required @change="form.second=$event.target.files[0]"></label>
    </div>
    <div v-if="Object.keys(form.errors).length" class="errors" role="alert">{{Object.values(form.errors).join(' ')}}</div>
    <div v-if="form.progress" class="upload-bar"><span :style="{width:form.progress.percentage+'%'}"></span><b class="progress">{{form.progress.percentage}}%</b></div>
    <button :disabled="form.processing">Сақтау</button>
</form>

<div v-if="items.length" class="grid section"><article v-for="(m,index) in items" :key="m.id" class="tile card">
    <div class="card-head"><span class="num">№{{cardNumber(m,index)}}</span><span v-if="invite && m.mime.startsWith('image/')" class="chip" :class="[stateTones[m.photo_state],{pulse:inProgress(m)}]">{{photoStates[m.photo_state]}}</span></div>
    <video v-if="m.mime.startsWith('video/')" class="thumb" controls preload="metadata" :src="media(m,'file')"/>
    <template v-else>
        <div v-for="slot in (m.second ? ['file','second'] : ['file'])" :key="slot" class="slot">
            <small v-if="m.second" class="slot-label">{{slot==='file'?'Бұрын':'Қазір'}}</small>
            <div class="photo-pair">
                <figure><a class="zoom" :href="media(m,slot)" @click.prevent="openMaterialPhoto(m,slot)"><img class="thumb" loading="lazy" :src="media(m,slot)" :alt="m.name"></a><figcaption>Түпнұсқа</figcaption><button v-if="invite" class="photo-action quiet" :disabled="busy || enhancement.processing || slotBusy(m,slot)" @click="processItem(m,'photo',slot)"><template v-if="slotBusy(m,slot) && m.pending_slots?.includes(slot)"><span class="spin" aria-hidden="true">⏳</span> {{m.slot_status?.[slot]==='processing' ? 'Өңделуде…' : 'Кезекте'}}</template><template v-else>✦ Сапасын жақсарту</template></button></figure>
                <figure v-if="m['enhanced_'+slot]"><a class="zoom" :href="media(m,'enhanced_'+slot)" @click.prevent="openMaterialPhoto(m,slot,true)"><img class="thumb" loading="lazy" :src="media(m,'enhanced_'+slot)" :alt="m.name+' — жақсартылған фото'"></a><figcaption class="enhanced">Жақсартылған</figcaption></figure>
            </div>
        </div>
        <video v-if="m.clip" class="thumb" controls playsinline preload="none" :src="media(m,'clip')" :aria-label="m.name+' — видео'"></video>
        <a v-if="m.clip" class="clip-download" :href="downloadUrl(media(m,'clip'))">↓ Видеоны жүктеп алу</a>
    </template>
    <h3>{{m.name}}</h3>
    <p v-if="m.credits" class="cost" :title="m.credits.generations+' генерация'">⚡ {{creditText(m.credits)}} кредит<span v-if="m.credits.pending"> · есептелуде…</span></p><p v-if="m.openai" class="cost ai" :title="openAiTitle(m.openai)">🤖 OpenAI: {{m.openai.tokens.toLocaleString('ru-RU')}} токен · ≈ {{usdText(m.openai.cost_usd)}}</p><p v-if="m.status" class="muted">{{m.status}}</p>
    <details v-if="m.photo_variants?.length"><summary>Қосымша фотолар ({{m.photo_variants.length}})</summary><div class="stack"><a v-for="(filename,index) in m.photo_variants" :key="index" :href="'/projects/'+project.id+'/variants/'+m.id+'/'+index" @click.prevent="openPhoto($event.currentTarget.href,m.name+' · '+filename,filename)">{{filename}}</a></div></details>
    <div v-if="invite && m.mime.startsWith('image/')" class="stack card-foot">
        <p v-if="m.review_note" class="note" :class="{bad:m.photo_state==='failed'}">{{m.review_note}}</p>
        <button v-if="m.category!=='vignette'" :disabled="busy || enhancement.processing || inProgress(m) || !videoReady(m)" @click="processItem(m,'video')">▶ {{m.clip?'Видеоны қайта жасау':'Видео жасау'}}</button>
    </div>
</article></div>
<p v-else class="empty section">Бұл бөлімге әлі материал қосылмаған.<br><small>«+ Материал қосу» батырмасын басып, алғашқы файлды жүктеңіз.</small></p>

<div class="actions-grid section">
<section v-if="invite && sectionPhotos.length" class="panel stack">
    <h2>⚡ {{categories[selected]}} · топтап өңдеу</h2>
    <p class="muted">Фото өңдеуге {{availableCount}} карточка қолжетімді. <span v-if="selected!=='vignette'">Видео жасауға {{videoCount}} карточка дайын. Дайын клипі бар карточкаға жаңа видео жасалады.</span> Генерация аккаунт кредитін жұмсайды.</p>
    <div class="row"><button :disabled="busy || enhancement.processing || !availableCount" @click="startSection('photo')">Барлық фотоның сапасын жақсарту</button>
    <button v-if="selected!=='vignette'" class="quiet" :disabled="busy || enhancement.processing || !videoCount" @click="startSection('video')">Жақсартылған фотолардан видео жасау</button></div>
    <p v-if="enhancement.errors.enhance" class="errors" role="alert">{{enhancement.errors.enhance}}</p>
</section>
<section v-if="invite || project.render_status==='ready'" class="panel stack film">
    <h2>🎬 Қорытынды фильм</h2>
    <template v-if="invite"><p>«{{project.name}}» жобасындағы дайын видео саны: <b>{{filmClipCount}}</b>.</p><p v-if="materials.some(inProgress)" class="muted">Кейбір материалдар әлі өңделуде. Монтажға дайын клиптер қосылады.</p><p v-if="render.errors.render" class="errors">{{render.errors.render}}</p><button :disabled="busy||render.processing||!filmClipCount" @click="render.post('/projects/'+project.id+'/render',{preserveScroll:true})">Дайын видеоларды бір фильмге жинау</button></template>
    <p v-if="project.render_status" role="status" class="chip" :class="[renderTones[project.render_status],{pulse:busy}]">{{labels[project.render_status]}}</p>
    <p v-if="project.render_status==='failed' && film.error" class="errors">{{film.error}}</p>
    <template v-if="project.render_status==='ready'">
      <video class="film-player" controls preload="metadata" :src="'/projects/'+project.id+'/film/watch?v='+encodeURIComponent(film.rendered_at||'')"></video>
      <p v-if="film.in_capcut" class="muted">🎞 Фильм CapCut бұлтында сақтаулы<span v-if="film.duration_ms"> · {{Math.round(film.duration_ms/1000)}} сек</span>.</p>
      <div class="film-actions">
        <a class="download" :href="'/projects/'+project.id+'/film'">MP4 жүктеу ↓</a>
        <a v-if="film.editor_url" class="button" :href="film.editor_url" target="_blank" rel="noopener">CapCut-та ашу ↗</a>
      </div>
    </template>
</section>
</div>

<dialog ref="photoDialog" class="photo-dialog" aria-labelledby="preview-title"
    @close="preview=null" @click.self="photoDialog.close()">
    <div v-if="preview" class="viewer">
        <div class="viewer-bar"><h2 id="preview-title">{{preview.title}}</h2>
            <button class="quiet" autofocus aria-label="Суретті жабу" @click="photoDialog.close()">Жабу ×</button></div>
        <img class="viewer-image" :src="preview.url" :alt="preview.title">
        <div class="viewer-footer"><a class="download" :href="downloadUrl(preview.url)" :download="preview.filename">↓ Жүктеп алу</a></div>
    </div>
</dialog>
</main></StudioShell></template>

<style scoped>
.back { display:inline-flex; padding:7px 14px; border-radius:99px; background:var(--surface-2); border:1px solid var(--line); font-size:14px; }
.page-head { display:flex; flex-wrap:wrap; align-items:flex-end; justify-content:space-between; gap:20px; }
.page-head h1 { margin:0; overflow-wrap:anywhere; }
.eyebrow { text-transform:uppercase; letter-spacing:.12em; font-size:12px; font-weight:700; color:var(--accent); }
.stats { display:flex; gap:10px; flex-wrap:wrap; }
.stat { display:grid; gap:2px; min-width:110px; padding:12px 16px; border-radius:14px; background:var(--surface); border:1px solid var(--line); }
.stat b { font-size:24px; line-height:1.1; }
.credit-stat { position:relative; padding-right:96px; }
.credit-stat .sync { position:absolute; top:10px; right:10px; padding:5px 10px; font-size:12px; border-radius:8px; }
.accounts-link { font-size:12px; }
.clip-download { font-size:13px; font-weight:600; }
.cost { font-size:13px; font-weight:600; color:#ffd88a; }
.cost.ai { color:#9fe3c4; }
.ai-stat b { color:#9fe3c4; }
.stat span:last-child { font-size:12px; color:var(--muted); }

.admin-grid, .actions-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(380px,100%),1fr)); gap:18px; align-items:start; }
.admin-grid h2, .actions-grid h2 { margin-bottom:4px; }
details.panel > summary { list-style:none; display:flex; justify-content:space-between; align-items:center; }
details.panel > summary::after { content:'＋'; color:var(--accent); font-size:20px; }
details.panel[open] > summary::after { content:'−'; }
details.panel > summary h2 { margin:0; }
details.panel[open] > summary { margin-bottom:16px; }

.tab .count { display:inline-block; min-width:22px; margin-left:4px; padding:0 6px; border-radius:99px; font-size:12px; background:#ffffff12; color:var(--muted); }
.tab.active .count { background:#b58cff40; color:#f1e6ff; }
.toolbar h2 { margin:0; }

.form-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(min(280px,100%),1fr)); gap:16px; }
.form-grid .wide { grid-column:1/-1; }
.upload-bar { position:relative; height:28px; border-radius:99px; background:#0f0e15; border:1px solid var(--line); overflow:hidden; }
.upload-bar span { position:absolute; inset:0 auto 0 0; background:var(--gradient); opacity:.55; transition:width .2s; }
.upload-bar b { position:relative; display:block; text-align:center; line-height:26px; font-size:13px; color:#fff; }

.card { display:flex; flex-direction:column; gap:10px; padding:16px; }
.card h3 { margin:4px 0 0; }
.card p { margin:0; }
.card-head { display:flex; justify-content:space-between; align-items:center; gap:8px; }
.num { font-weight:800; font-size:14px; color:#e9dcff; padding:3px 10px; border-radius:8px; background:var(--accent-soft); }
.card-foot { margin-top:auto; padding-top:10px; border-top:1px solid var(--line); }
.card-foot button { width:100%; }
.spin { display:inline-block; transform-origin:50% 50%; will-change:transform; animation:hourglass 3.2s infinite; }
@keyframes hourglass {
    0% { transform:rotate(0); animation-timing-function:cubic-bezier(.65,0,.35,1); }
    35%, 50% { transform:rotate(180deg); animation-timing-function:cubic-bezier(.65,0,.35,1); }
    85%, 100% { transform:rotate(360deg); }
}
@media (prefers-reduced-motion: reduce) { .spin { animation:none; } }
.slot-label { display:block; margin-bottom:4px; font-weight:700; text-transform:uppercase; letter-spacing:.08em; font-size:11px; }
.alert { display:grid; gap:4px; padding:14px 18px; border-radius:14px; background:#3a2f17; border:1px solid #6b5524; color:#ffe2a8; }
.alert code { padding:1px 6px; border-radius:6px; background:#0006; color:#fff; }
.note.bad { background:#3d1c20; border-color:#743038; color:#ffc9cc; }
.note { font-size:14px; padding:8px 12px; border-radius:10px; background:#ffcf6b14; border:1px solid #ffcf6b33; color:#ffe2a8; }

.photo-pair { display:flex; gap:8px; }
.photo-pair figure { flex:1; min-width:0; margin:0; }
.zoom { display:block; border-radius:12px; overflow:hidden; }
.zoom img { transition:transform .25s; }
.zoom:hover img { transform:scale(1.03); }
.photo-action { width:100%; padding:6px 8px; font-size:12px; margin-top:6px; border-radius:9px; }
figcaption { font-size:12px; color:#c3bbd0; margin-top:4px; }
figcaption.enhanced { color:#9fe6c8; }

.chip { display:inline-flex; align-items:center; gap:6px; width:fit-content; margin:0; padding:3px 10px; border-radius:99px; font-size:12px; font-weight:600; border:1px solid; white-space:nowrap; }
.chip::before { content:''; width:6px; height:6px; border-radius:50%; background:currentColor; }
.chip.good { color:#8ee6bf; background:#1b3a2e; border-color:#2f6a51; }
.chip.info { color:#a9d4ff; background:#192b40; border-color:#2f5279; }
.chip.warn { color:#ffd88a; background:#3a2f17; border-color:#6b5524; }
.chip.bad { color:#ffb4b8; background:#3d1c20; border-color:#743038; }
.chip.neutral { color:#cfc6dc; background:#24212c; border-color:#433b50; }
.chip.pulse::before { animation:pulse 1.2s ease-in-out infinite; }
@keyframes pulse { 50% { opacity:.25; } }
.stat .chip { margin:4px 0 2px; }

.delete-project { margin-top:8px; background:transparent; border:1px solid #7a2f3a; color:#ff9aa8; font-size:13px; padding:6px 12px; }
.delete-project:hover { background:#3a1820; }
.film-player { width:100%; max-width:360px; aspect-ratio:9/16; border-radius:14px; background:#000; box-shadow:0 10px 30px rgba(0,0,0,.35); }
.film-actions { display:flex; flex-wrap:wrap; gap:10px; align-items:center; }
.film { border-color:#5b3f86; background:linear-gradient(160deg,#2a1d3f,var(--surface) 60%); }
.download { display:inline-flex; width:fit-content; padding:10px 18px; border-radius:12px; color:#1c102a; background:linear-gradient(110deg,#c9a0ff,#7fd3ea); font-weight:700; }
.download:hover { color:#1c102a; filter:brightness(1.08); }

.photo-dialog { padding:0; width:min(94vw,1050px); max-height:94dvh; color:#f5f1ff; background:#17141e; border:1px solid #50435e; border-radius:18px; box-shadow:0 30px 80px #000a; }
.photo-dialog::backdrop { background:rgb(5 4 9 / 86%); backdrop-filter:blur(4px); }
.viewer { display:grid; gap:12px; padding:16px; }
.viewer-bar,.viewer-footer { display:flex; align-items:center; justify-content:space-between; gap:12px; }
.viewer-bar h2 { font-size:1.1rem; margin:0; overflow-wrap:anywhere; }
.viewer-bar button { flex-shrink:0; }
.viewer-image { width:100%; height:min(65dvh,760px); object-fit:contain; background:#0d0b11; border-radius:12px; }
.viewer-footer { justify-content:flex-end; }

@media (max-width:540px) {
    .stat { min-width:0; flex:1; }
    .toolbar button { width:100%; }
}
</style>
