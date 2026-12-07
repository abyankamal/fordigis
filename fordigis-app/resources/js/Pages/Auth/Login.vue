<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import GovButton from '@/Components/UI/GovButton.vue';
import GovInput from '@/Components/UI/GovInput.vue';
import { Head, useForm } from '@inertiajs/vue3';

defineProps({
    canResetPassword: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});

const form = useForm({
    username: '',
    password: '',
    remember: false,
});

const submit = () => {
    form.post(route('login'), {
        onFinish: () => form.reset('password'),
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Masuk ke FORDIGIS Kecamatan Tarogong Kidul" />

        <div class="mb-6">
            <h2 class="text-lg font-semibold tracking-tight text-ink">
                Masuk ke Sistem
            </h2>
            <p class="mt-1 text-xs text-ink-muted">
                Gunakan akun dinas yang terdaftar untuk mengakses ruang kerja SPJ.
            </p>
        </div>

        <div v-if="status" role="status" class="mb-4 rounded-lg border border-semantic-success-border bg-semantic-success-soft px-3 py-2 text-xs font-medium text-semantic-success">
            {{ status }}
        </div>

        <form @submit.prevent="submit" class="space-y-4">
            <GovInput
                id="username"
                v-model="form.username"
                label="Username"
                type="text"
                placeholder="bpp.pataruman"
                :error="form.errors.username"
                required
                autofocus
                autocomplete="username"
                autocorrect="off"
                autocapitalize="none"
                spellcheck="false"
            />

            <GovInput
                id="password"
                v-model="form.password"
                label="Kata sandi"
                type="password"
                :error="form.errors.password"
                required
                autocomplete="current-password"
            />

            <div class="block pt-0.5">
                <label class="inline-flex items-center cursor-pointer">
                    <Checkbox name="remember" v-model:checked="form.remember" />
                    <span class="ms-2 text-sm text-ink-secondary">Ingat saya</span>
                </label>
            </div>

            <div class="pt-2 flex items-center justify-between gap-4 border-t border-hairline">
                <span class="text-xs text-ink-muted">
                    Lupa kata sandi? Hubungi Admin SKPD
                </span>

                <GovButton
                    type="submit"
                    class="shrink-0"
                    :loading="form.processing"
                >
                    Masuk
                </GovButton>
            </div>
        </form>
    </GuestLayout>
</template>
