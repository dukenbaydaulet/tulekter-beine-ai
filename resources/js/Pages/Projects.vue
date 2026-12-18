<script setup>
import { ref,computed } from 'vue';
import { Head,Link,useForm } from '@inertiajs/vue3';
import StudioShell from '../StudioShell.vue';
const props=defineProps({projects:Array,admin:Boolean});
const search=ref(''),creating=ref(false);
const form=useForm({name:''});
const visible=computed(()=>props.projects.filter(p=>p.name.toLowerCase().includes(search.value.trim().toLowerCase())));
</script>
<template><StudioShell><Head title="Жобалар"/><main><div class="row spread"><div><small>{{admin?'Әкімші кабинеті':'Жеке кабинет'}}</small><h1>Жобалар</h1></div><div v-if="admin" class="row"><Link class="accounts-link" href="/users">👥 Қолданушылар</Link><Link class="accounts-link" href="/accounts">⚡ PixVerse аккаунттары</Link><button @click="creating=!creating">{{creating?'Жабу':'+ Жаңа жоба'}}</button></div></div>
<form v-if="creating" class="panel stack section" @submit.prevent="form.post('/projects')"><label>Жоба атауы<input v-model="form.name" placeholder="Мектеп пен сынып атауы" maxlength="180" required></label><span class="errors">{{form.errors.name}}</span><button :disabled="form.processing">Жоба ашу</button></form>
<div class="section"><input v-model="search" type="search" aria-label="Жобаны іздеу" placeholder="Жобаны іздеу…"></div>
<div v-if="visible.length" class="grid"><Link v-for="p in visible" :key="p.id" class="tile" :href="'/projects/'+p.id"><div class="project-icon">▤</div><h2>{{p.name}}</h2><small>Жобаны ашу →</small></Link></div>
<p v-else class="empty">{{search?'Сәйкес жоба табылмады.':admin?'Алғашқы жобаны ашып, клиентке шақыру сілтемесін жіберіңіз.':'Сынып жобасына қосылу үшін әкімші жіберген сілтемені ашыңыз.'}}</p></main></StudioShell></template>
<style scoped>
.accounts-link { padding: 10px 14px; border-radius: 12px; background: var(--surface-2); border: 1px solid var(--line-strong); font-weight: 600; }
</style>