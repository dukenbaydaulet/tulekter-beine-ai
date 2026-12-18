<script setup>
import { Head, useForm } from '@inertiajs/vue3';
import StudioShell from '../StudioShell.vue';

defineProps({ projectName: String });
const form = useForm({ phone: '', password: '' });

function formatPhone(event) {
    const input = event.target;
    const raw = input.value;
    const digits = raw.replace(/\D/g, '');
    const hasPrefix = raw.startsWith('+7') || (/^[78]/.test(digits) && digits.length === 11);
    const number = (hasPrefix ? digits.slice(1) : digits).slice(0, 10);
    const groups = [number.slice(0,3), number.slice(3,6), number.slice(6,8), number.slice(8)];
    const formatted = number ? '+7 (' + groups[0] + (groups[1] ? ') ' + groups[1] : '') +
        (groups[2] ? '-' + groups[2] : '') + (groups[3] ? '-' + groups[3] : '') : '';
    const tail = raw.slice(input.selectionStart).replace(/\D/g, '').length;
    input.value = form.phone = formatted;
    let caret = formatted.length;
    for (let remaining = tail; remaining && caret; ) {
        if (/\d/.test(formatted[--caret])) remaining--;
    }
    input.setSelectionRange(caret, caret);
}

function submit() {
    form.post('/login', { onFinish: () => form.reset('password') });
}
</script>

<template>
    <StudioShell guest>
        <Head title="Студияға кіру" />
        <main class="panel auth">
            <span class="auth-badge">✦ Түлектер фильмі · AI студия</span>
            <h1>Студияға кіру</h1>
            <p v-if="projectName" class="muted">«{{ projectName }}» жобасына шақырылдыңыз.</p>
            <form class="stack section" @submit.prevent="submit">
                <label>Телефон нөмірі
                    <input :value="form.phone" type="tel" autocomplete="tel" placeholder="+7 (___) ___-__-__"
                        minlength="18" required @focus="form.phone ||= '+7 ('" @input="formatPhone">
                </label>
                <label>Пароль
                    <input v-model="form.password" type="password" minlength="4" autocomplete="current-password" required>
                </label>
                <div v-if="Object.keys(form.errors).length" role="alert" class="errors">{{ Object.values(form.errors).join(' ') }}</div>
                <button :disabled="form.processing">Кіру →</button>
            </form>
        </main>
    </StudioShell>
</template>