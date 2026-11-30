<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Bot, Palette, ShieldCheck, UserRound, Users, Network, Mail, HardDrive, KeyRound } from '@lucide/vue';
import { useLocalization } from '@/composables/useLocalization';
import { index as encryptedSharingDemo } from '@/routes/settings/encrypted-sharing-demo';
import { index as trustedRecipients } from '@/routes/settings/trusted-recipients';
import { index as sharingDevices } from '@/routes/settings/sharing-devices';
import { edit as editOfflineStorage } from '@/routes/settings/offline-storage';
import { toUrl } from '@/lib/utils';
import type { TranslationKey } from '@/lib/localization.js';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { edit as editAppearance } from '@/routes/appearance';
import { edit as editProfile } from '@/routes/profile';
import { edit as editSecurity } from '@/routes/security';
import { settings as telegramSettings } from '@/routes/telegram';
import type { NavItem } from '@/types';
import { index as usersIndex } from '@/routes/settings/users';
import { index as connectionsIndex } from '@/routes/settings/connections';
import { index as proxiesIndex } from '@/routes/settings/proxies';

const page = usePage();
const { t } = useLocalization();
const sidebarNavItems = computed<(NavItem & { icon: NonNullable<NavItem['icon']> })[]>(() => [
    {
        title: 'Profile',
        href: editProfile(),
        icon: UserRound,
    },
    {
        title: 'Security',
        href: editSecurity(),
        icon: ShieldCheck,
    },
    {
        title: 'Sharing devices',
        href: sharingDevices(),
        icon: KeyRound,
    },
    {
        title: 'Trusted recipients',
        href: trustedRecipients(),
        icon: ShieldCheck,
    },
    {
        title: 'Encrypted sharing demo',
        href: encryptedSharingDemo(),
        icon: KeyRound,
    },
    {
        title: 'Appearance',
        href: editAppearance(),
        icon: Palette,
    },
    {
        title: 'Offline Storage & Sync',
        href: editOfflineStorage(),
        icon: HardDrive,
    },
    {
        title: 'Telegram',
        href: telegramSettings(),
        icon: Bot,
    },
    ...(page.props.auth.user.is_super_admin === true ? [
        { title: 'Users', href: usersIndex(), icon: Users },
        { title: 'Email / SMTP', href: '/settings/mail', icon: Mail },
        { title: 'Connections', href: connectionsIndex(), icon: Network },
        { title: 'Proxies', href: proxiesIndex(), icon: Network },
    ] : []),
]);

const { isCurrentOrParentUrl } = useCurrentUrl();
</script>

<template>
    <div class="w-full min-w-0">
        <div class="mb-6 space-y-1">
            <h1 class="text-2xl font-semibold tracking-tight">{{ t('Settings') }}</h1>
            <p class="text-muted-foreground text-sm">
                {{ t('Manage your profile, security and workspace preferences.') }}
            </p>
        </div>

        <div class="flex flex-col gap-6 lg:flex-row lg:gap-6">
            <aside class="w-full lg:w-48 lg:shrink-0">
                <nav
                    class="flex flex-col space-y-1 space-x-0"
                    :aria-label="t('Settings')"
                >
                    <Link
                        v-for="item in sidebarNavItems"
                        :key="toUrl(item.href)"
                        :href="item.href"
                        class="text-muted-foreground hover:bg-accent hover:text-accent-foreground data-active:border-primary data-active:text-primary flex items-center gap-2.5 rounded-lg border border-transparent px-3 py-2 text-sm leading-none font-medium transition-colors data-active:border"
                        :data-active="isCurrentOrParentUrl(item.href)"
                    >
                        <component :is="item.icon" class="size-4" />
                        {{ t(item.title as TranslationKey) }}
                    </Link>
                </nav>
            </aside>

            <div
                class="border-border/70 hidden self-stretch border-l lg:order-none lg:block"
            />

            <div class="@container/settings min-w-0 flex-1">
                <section class="space-y-8">
                    <slot />
                </section>
            </div>
        </div>
    </div>
</template>
