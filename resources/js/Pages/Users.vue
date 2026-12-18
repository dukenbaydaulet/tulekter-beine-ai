<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import StudioShell from '../StudioShell.vue';

const props = defineProps({ users: Array, me: Number });
const search = ref('');
const saving = ref(null);
const errors = computed(() => usePage().props.errors ?? {});
const roles = { admin: 'Әкімші', user: 'Қолданушы' };

const visible = computed(() => {
    const query = search.value.trim().toLowerCase();
    return props.users.filter(user => [user.name, user.phone, user.email].some(value => (value ?? '').toLowerCase().includes(query)));
});
const adminCount = computed(() => props.users.filter(user => user.role === 'admin').length);

function setRole(user, role) {
    if (role === 'admin' && !confirm('«' + user.name + '» әкімші болады: барлық жобаны, аккаунттарды және қолданушыларды басқара алады. Жалғастырасыз ба?')) {
        return;
    }
    saving.value = user.id;
    router.post('/users/' + user.id + '/role', { role }, { preserveScroll: true, onFinish: () => (saving.value = null) });
}
</script>

<template>
    <StudioShell>
        <Head title="Қолданушылар" />
        <main>
            <Link class="back" href="/projects">← Жобалар</Link>
            <div class="row spread section">
                <div>
                    <small class="eyebrow">Әкімші</small>
                    <h1>Қолданушылар</h1>
                    <p class="muted">Барлығы {{ users.length }} · әкімші {{ adminCount }}</p>
                </div>
                <input v-model="search" class="search" type="search" placeholder="Аты, телефоны немесе email…" aria-label="Қолданушыны іздеу">
            </div>
            <p v-if="errors.role" class="errors">{{ errors.role }}</p>
            <div v-if="visible.length" class="list">
                <article v-for="user in visible" :key="user.id" class="tile person">
                    <div class="who">
                        <div class="avatar" :class="user.role">{{ (user.name || '?').trim().charAt(0).toUpperCase() }}</div>
                        <div>
                            <h2>{{ user.name }} <small v-if="user.id === me" class="you">сіз</small></h2>
                            <small class="muted">{{ [user.phone, user.email].filter(Boolean).join(' · ') || '—' }}</small>
                        </div>
                    </div>
                    <div class="projects">
                        <Link v-for="project in user.projects" :key="project.id" :href="'/projects/' + project.id" class="project">{{ project.name }}</Link>
                        <small v-if="!user.projects.length && user.role !== 'admin'" class="muted">Жобаға қосылмаған</small>
                    </div>
                    <div class="role-switch" role="group" :aria-label="user.name + ' рөлі'">
                        <button v-for="(label, role) in roles" :key="role" :class="{ on: user.role === role, quiet: user.role !== role }"
                            :disabled="user.id === me || saving === user.id" :aria-pressed="user.role === role"
                            @click="user.role !== role && setRole(user, role)">{{ label }}</button>
                    </div>
                </article>
            </div>
            <p v-else class="empty">Сәйкес қолданушы табылмады.</p>
        </main>
    </StudioShell>
</template>

<style scoped>
.back { display: inline-flex; padding: 7px 14px; border-radius: 99px; background: var(--surface-2); border: 1px solid var(--line); font-size: 14px; }
.eyebrow { text-transform: uppercase; letter-spacing: .12em; font-size: 12px; font-weight: 700; color: var(--accent); }
.search { max-width: 320px; }
.list { display: grid; gap: 10px; }
.person { display: grid; grid-template-columns: minmax(220px, 1.2fr) 2fr auto; gap: 16px; align-items: center; }
.who { display: flex; gap: 12px; align-items: center; min-width: 0; }
.who h2 { margin: 0; font-size: 17px; overflow-wrap: anywhere; }
.avatar { flex: none; width: 40px; height: 40px; border-radius: 12px; display: grid; place-items: center; font-weight: 800; background: var(--surface-2); border: 1px solid var(--line-strong); }
.avatar.admin { background: linear-gradient(135deg, #6d3fd0, #c04fd8); border-color: transparent; color: #fff; }
.you { font-size: 11px; padding: 1px 8px; border-radius: 99px; background: var(--accent-soft); color: var(--accent); vertical-align: middle; }
.projects { display: flex; flex-wrap: wrap; gap: 6px; }
.project { padding: 3px 10px; border-radius: 99px; font-size: 12px; background: var(--surface-2); border: 1px solid var(--line); }
.role-switch { display: inline-flex; gap: 4px; padding: 4px; border-radius: 12px; background: var(--surface-2); border: 1px solid var(--line); }
.role-switch button { padding: 6px 12px; font-size: 13px; border-radius: 9px; }
.role-switch button.quiet { border-color: transparent; background: transparent; }
@media (max-width: 760px) { .person { grid-template-columns: 1fr; } }
</style>
