<script setup>
import GovButton from '@/Components/UI/GovButton.vue';
import GovInput from '@/Components/UI/GovInput.vue';
import { useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const passwordInput = ref(null);
const currentPasswordInput = ref(null);

const form = useForm({
    current_password: '',
    password: '',
    password_confirmation: '',
});

const updatePassword = () => {
    form.put(route('password.update'), {
        preserveScroll: true,
        onSuccess: () => form.reset(),
        onError: () => {
            if (form.errors.password) {
                form.reset('password', 'password_confirmation');
                passwordInput.value.focus();
            }
            if (form.errors.current_password) {
                form.reset('current_password');
                currentPasswordInput.value.focus();
            }
        },
    });
};
</script>

<template>
    <section>
        <header>
            <h2 class="text-base font-medium text-ink">
                Perbarui Kata Sandi
            </h2>

            <p class="mt-1 text-sm text-ink-secondary">
                Pastikan akun Anda menggunakan kata sandi yang panjang dan acak agar tetap aman.
            </p>
        </header>

        <form @submit.prevent="updatePassword" class="mt-6 space-y-5">
            <GovInput
                id="current_password"
                ref="currentPasswordInput"
                v-model="form.current_password"
                label="Kata Sandi Saat Ini"
                type="password"
                :error="form.errors.current_password"
                autocomplete="current-password"
            />

            <GovInput
                id="password"
                ref="passwordInput"
                v-model="form.password"
                label="Kata Sandi Baru"
                type="password"
                :error="form.errors.password"
                autocomplete="new-password"
            />

            <GovInput
                id="password_confirmation"
                v-model="form.password_confirmation"
                label="Konfirmasi Kata Sandi"
                type="password"
                :error="form.errors.password_confirmation"
                autocomplete="new-password"
            />

            <div class="flex items-center gap-4">
                <GovButton type="submit" :loading="form.processing">Simpan</GovButton>

                <Transition
                    enter-active-class="transition ease-unslop duration-150"
                    enter-from-class="opacity-0"
                    leave-active-class="transition ease-unslop duration-150"
                    leave-to-class="opacity-0"
                >
                    <p
                        v-if="form.recentlySuccessful"
                        class="text-sm text-ink-secondary"
                    >
                        Tersimpan.
                    </p>
                </Transition>
            </div>
        </form>
    </section>
</template>
