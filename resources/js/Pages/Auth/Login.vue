<script setup>
import Checkbox from '@/Components/Checkbox.vue';
import GuestLayout from '@/Layouts/GuestLayout.vue';
import InputError from '@/Components/InputError.vue';
import InputLabel from '@/Components/InputLabel.vue';
import PrimaryButton from '@/Components/PrimaryButton.vue';
import PasswordInput from '@/Components/PasswordInput.vue';
import TextInput from '@/Components/TextInput.vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ref, onMounted } from 'vue';
import { CheckCircle2 } from 'lucide-vue-next';
import { useRecaptcha } from '@/Composables/useRecaptcha';

const props = defineProps({
    canResetPassword: {
        type: Boolean,
    },
    status: {
        type: String,
    },
    recaptchaSiteKey: {
        type: String,
        default: '',
    },
    recaptchaType: {
        type: String,
        default: 'v2',
    },
});

const { render: renderRecaptcha, token: recaptchaToken, reset: resetRecaptcha } = useRecaptcha(
    props.recaptchaSiteKey,
    props.recaptchaType,
);

const recaptchaContainer = ref(null);
const isV2 = () => props.recaptchaType === 'v2' && !!props.recaptchaSiteKey;

onMounted(async () => {
    if (isV2() && recaptchaContainer.value) {
        await renderRecaptcha(recaptchaContainer.value);
    }
});

const form = useForm({
    email: '',
    password: '',
    remember: false,
    g_recaptcha: '',
});

const submit = async () => {
    form.clearErrors('g_recaptcha');
    form.g_recaptcha = await recaptchaToken('login');

    // O token da caixinha é de uso único e só existe depois do clique.
    if (isV2() && !form.g_recaptcha) {
        form.setError('g_recaptcha', 'Confirme que você não é um robô.');
        return;
    }

    form.post(route('login'), {
        onFinish: () => {
            form.reset('password');
            // O token anterior já foi gasto: libera uma nova tentativa.
            resetRecaptcha();
        },
    });
};
</script>

<template>
    <GuestLayout>
        <Head :title="$t('Sign in')" />

        <div class="mb-8">
            <h2 class="text-2xl font-bold tracking-tight text-gray-900">{{ $t('Welcome back') }}</h2>
            <p class="mt-2 text-sm text-gray-500">
                {{ $t('Please enter your details to sign in.') }}
            </p>
        </div>

        <div
            v-if="status"
            role="status"
            class="mb-6 flex items-start gap-3 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3.5"
        >
            <CheckCircle2 class="w-5 h-5 text-emerald-600 shrink-0 mt-0.5" />
            <p class="text-sm font-semibold text-emerald-800 leading-snug">{{ $t(status) }}</p>
        </div>

        <form @submit.prevent="submit" class="space-y-6">
            <div class="space-y-5">
                <div>
                    <InputLabel for="email" :value="$t('Email address')" class="text-xs font-bold uppercase tracking-wide text-gray-500 mb-2" />
                    <TextInput
                        id="email"
                        type="email"
                        class="mt-1 block w-full px-4 py-3 bg-white border-gray-200 focus:border-blue-500 focus:ring-blue-500 rounded-xl text-sm placeholder-gray-300 transition-all font-medium"
                        v-model="form.email"
                        required
                        autofocus
                        autocomplete="username"
                        :placeholder="$t('name@company.com')"
                    />
                    <InputError class="mt-2" :message="form.errors.email" />
                </div>

                <div>
                    <InputLabel for="password" :value="$t('Password')" class="text-xs font-bold uppercase tracking-wide text-gray-500 mb-2" />
                    <PasswordInput
                        id="password"
                        class="mt-1 block w-full px-4 py-3 bg-white border-gray-200 focus:border-blue-500 focus:ring-blue-500 rounded-xl text-sm placeholder-gray-300 transition-all font-medium"
                        v-model="form.password"
                        required
                        autocomplete="current-password"
                        placeholder="••••••••"
                    />
                    <InputError class="mt-2" :message="form.errors.password" />
                </div>
            </div>

            <div class="flex items-center justify-between mt-6">
                <label class="flex items-center cursor-pointer group">
                    <Checkbox name="remember" v-model:checked="form.remember" class="w-4 h-4 rounded border-gray-300 text-blue-600 focus:ring-blue-500 transition-all" />
                    <span class="ms-2 text-xs font-medium text-gray-500 group-hover:text-gray-900 transition-colors">{{ $t('Remember me') }}</span>
                </label>

                <Link
                    v-if="canResetPassword"
                    :href="route('password.request')"
                    class="text-xs font-bold text-blue-600 hover:text-blue-800 transition-colors"
                >
                    {{ $t('Forgot password?') }}
                </Link>
            </div>

            <div v-if="isV2()" class="mt-5 flex justify-center">
                <div ref="recaptchaContainer"></div>
            </div>

            <InputError class="mt-4" :message="form.errors.g_recaptcha" />

            <p v-if="recaptchaSiteKey && recaptchaType === 'v3'" class="mt-3 text-center text-[10px] text-gray-400">
                {{ $t('This site is protected by reCAPTCHA.') }}
            </p>

            <div class="mt-4">
                <PrimaryButton
                    class="w-full justify-center py-3.5 bg-blue-600 hover:bg-blue-700 focus:bg-blue-700 active:bg-blue-800 rounded-xl text-sm font-bold tracking-wide shadow-lg shadow-blue-100 transition-all"
                    :class="{ 'opacity-75 cursor-not-allowed': form.processing }"
                    :disabled="form.processing"
                    :processing="form.processing"
                >
                    {{ $t('Sign in') }}
                </PrimaryButton>
            </div>

            <p class="mt-8 text-center text-xs text-gray-500">
                {{ $t("Don't have an account?") }}
                <Link :href="route('register')" class="font-bold text-blue-600 hover:text-blue-800 transition-colors">{{ $t('Sign up') }}</Link>
            </p>
        </form>
    </GuestLayout>
</template>
