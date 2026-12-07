<script setup>
import GovButton from '@/Components/UI/GovButton.vue';
import GovInput from '@/Components/UI/GovInput.vue';
import { useForm, usePage } from '@inertiajs/vue3';

defineProps({
    mustVerifyEmail: {
        type: Boolean,
    },
    status: {
        type: String,
    },
});

const user = usePage().props.auth.user;

const form = useForm({
    name: user.name,
    email: user.email ?? '',
});
</script>

<template>
    <section>
        <header>
            <h2 class="text-base font-medium text-ink">
                Informasi Profil
            </h2>

            <p class="mt-1 text-sm text-ink-secondary">
                Perbarui informasi profil dan alamat email akun Anda.
            </p>
        </header>

        <form
            @submit.prevent="form.patch(route('profile.update'))"
            class="mt-6 space-y-5"
        >
            <GovInput
                id="name"
                v-model="form.name"
                label="Nama Lengkap"
                type="text"
                :error="form.errors.name"
                required
                autofocus
                autocomplete="name"
            />

            <GovInput
                id="email"
                v-model="form.email"
                label="Alamat Email"
                type="email"
                :error="form.errors.email"
                autocomplete="username"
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
