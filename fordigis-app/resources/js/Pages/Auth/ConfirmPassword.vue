<script setup>
import GuestLayout from '@/Layouts/GuestLayout.vue';
import GovButton from '@/Components/UI/GovButton.vue';
import GovInput from '@/Components/UI/GovInput.vue';
import { Head, useForm } from '@inertiajs/vue3';

const form = useForm({
    password: '',
});

const submit = () => {
    form.post(route('password.confirm'), {
        onFinish: () => form.reset(),
    });
};
</script>

<template>
    <GuestLayout>
        <Head title="Konfirmasi Kata Sandi" />

        <div class="mb-5">
            <h2 class="text-lg font-semibold tracking-tight text-ink">
                Konfirmasi Kata Sandi
            </h2>
            <p class="mt-1 text-xs text-ink-secondary leading-relaxed">
                Ini adalah area aman aplikasi. Harap konfirmasi kata sandi Anda sebelum melanjutkan.
            </p>
        </div>

        <form @submit.prevent="submit" class="space-y-4">
            <GovInput
                id="password"
                v-model="form.password"
                label="Kata Sandi"
                type="password"
                :error="form.errors.password"
                required
                autocomplete="current-password"
                autofocus
            />

            <div class="pt-2 flex justify-end">
                <GovButton
                    type="submit"
                    class="ms-4"
                    :loading="form.processing"
                >
                    Konfirmasi
                </GovButton>
            </div>
        </form>
    </GuestLayout>
</template>
