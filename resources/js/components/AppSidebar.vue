<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import {
    HardDrive,
    Share2,
    FileUp,
    Users,
    BookOpen,
    Files,
    Folder,
    Trash2,
    FolderGit2,
    FolderSearch,
    Star,
    Clock,
    Pin,
    FolderOpen,
    Bookmark,
    LayoutGrid,
    Music2,
    ListMusic,
    Tags,
} from '@lucide/vue';
import { computed } from 'vue';
import AppLogo from '@/components/AppLogo.vue';
import NavFooter from '@/components/NavFooter.vue';
import NavMain from '@/components/NavMain.vue';
import NavUser from '@/components/NavUser.vue';
import WorkspaceNotifications from '@/components/WorkspaceNotifications.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarGroupContent,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { dashboard, documentation, storageDashboard } from '@/routes';
import { index as sharedPlaylistsIndex } from '@/routes/shared-playlists';
import { index as mediaIndex } from '@/routes/media';
import { index as filesIndex } from '@/routes/files';
import { index as organizerIndex } from '@/routes/file-organizer';
import { emptyOrganization, type Organization } from '@/lib/personalOrganization';
import { index as workspacesIndex } from '@/routes/workspaces';
import { index as fileRequestsIndex } from '@/routes/file-requests';
import { index as sharesIndex } from '@/routes/shares';
import { index as tagsIndex } from '@/routes/tags';
import { connections as telegramConnections } from '@/routes/telegram';
import { useLocalization } from '@/composables/useLocalization';
import type { NavItem } from '@/types';
import type { SavedFileView } from '@/lib/savedFileViews';

const page = usePage();
const { t, direction } = useLocalization();
const isFileManager = computed(() => page.component === 'files/Index');
const isOrganizer = computed(() => page.component === 'files/Organizer');
const organization = computed(() => (page.props.organization as Organization|undefined) ?? emptyOrganization());
const pinnedLocations = computed<NavItem[]>(() => organization.value.pins.map(folder=>({title:folder.path,href:filesIndex({query:{directory_id:folder.id}}),icon:Pin})));
const collectionLocations = computed<NavItem[]>(() => organization.value.collections.map(collection=>({title:collection.name,href:organizerIndex({query:{view:'collection',collection_id:collection.id}}),icon:FolderOpen})));
const storageChats = computed(() => (page.props.storageChats ?? []) as {
    id: number;
    name: string;
    chat_title: string | null;
    avatar_url: string | null;
}[]);
const folderItems = computed<NavItem[]>(() => {
    const directories = (page.props.directories ?? []) as {
        id: number;
        name: string;
    }[];
    return directories.map((directory) => ({
        title: directory.name,
        href: filesIndex({ query: { directory_id: directory.id } }),
        icon: Folder,
    }));
});
const savedViews = computed(() => (page.props.saved_views ?? []) as SavedFileView[]);
const savedLocations = computed<NavItem[]>(() => savedViews.value.map(view => ({
    title: view.name,
    href: filesIndex({ query: { saved_search_id: view.id } }),
    icon: view.kind === 'smart_folder' ? FolderSearch : Bookmark,
})));
const fileLocations = computed<NavItem[]>(() => [
    { title: t('All files'), href: filesIndex(), icon: Files },
    { title: t('Favorites'), href: organizerIndex({query:{view:'favorites'}}), icon: Star },
    { title: t('Recent files'), href: organizerIndex({query:{view:'recent'}}), icon: Clock },
    {
        title: t('Trash'),
        href: filesIndex({ query: { trash: 1 } }),
        icon: Trash2,
    },
]);

const dashboardUrl = dashboard().url;

const mainNavItems = computed<NavItem[]>(() => [
    {
        title: t('Dashboard'),
        href: dashboardUrl,
        icon: LayoutGrid,
    },
    {
        title: t('File Manager'),
        href: filesIndex(),
        icon: Files,
        children: storageChats.value.map((chat) => ({
            id: chat.id,
            title: chat.chat_title || chat.name,
            href: filesIndex({ query: { telegram_connection_id: chat.id } }),
            avatarUrl: chat.avatar_url,
        })),
    },
    {
        title: t('Media Player'),
        href: mediaIndex(),
        icon: Music2,
    },
    {
        title: t('Tags'),
        href: tagsIndex(),
        icon: Tags,
    },
    {
        title: t('Shared playlists'),
        href: sharedPlaylistsIndex(),
        icon: ListMusic,
    },
    {
        title: t('Sharing'),
        href: sharesIndex(),
        icon: Share2,
    },
    {
        title: t('File requests'),
        href: fileRequestsIndex(),
        icon: FileUp,
    },
    {
        title: t('Workspaces'),
        href: workspacesIndex(),
        icon: Users,
    },
    {
        title: t('Storage overview'),
        href: storageDashboard(),
        icon: HardDrive,
    },
    {
        title: t('Storage Chats'),
        href: telegramConnections(),
        icon: HardDrive,
    },
]);

const footerNavItems = computed<NavItem[]>(() => [
    {
        title: t('Repository'),
        href: 'https://github.com/jamasb-morteza/roxifile',
        external: true,
        icon: FolderGit2,
    },
    {
        title: t('Documentation'),
        href: documentation(),
        icon: BookOpen,
    },
]);
</script>

<template>
    <Sidebar
        :key="direction"
        :side="direction === 'rtl' ? 'right' : 'left'"
        collapsible="icon"
        variant="inset"
    >
        <SidebarHeader>
            <SidebarMenu>
                <SidebarMenuItem>
                    <SidebarMenuButton size="lg" as-child>
                        <Link :href="dashboardUrl">
                            <AppLogo />
                        </Link>
                    </SidebarMenuButton>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarHeader>

        <SidebarContent>
            <NavMain :items="mainNavItems" />
            <template v-if="isFileManager || isOrganizer">
                <SidebarGroup>
                    <SidebarGroupLabel>{{ t('Locations') }}</SidebarGroupLabel>
                    <SidebarGroupContent>
                        <NavMain :items="fileLocations" />
                    </SidebarGroupContent>
                </SidebarGroup>
                <SidebarGroup v-if="pinnedLocations.length">
                    <SidebarGroupLabel>{{ t('Pinned locations') }}</SidebarGroupLabel>
                    <SidebarGroupContent><NavMain :items="pinnedLocations" /></SidebarGroupContent>
                </SidebarGroup>
                <SidebarGroup v-if="collectionLocations.length">
                    <SidebarGroupLabel>{{ t('Collections') }}</SidebarGroupLabel>
                    <SidebarGroupContent><NavMain :items="collectionLocations" /></SidebarGroupContent>
                </SidebarGroup>
                <SidebarGroup v-if="savedLocations.length">
                    <SidebarGroupLabel>{{ t('Smart folders & saved searches') }}</SidebarGroupLabel>
                    <SidebarGroupContent><NavMain :items="savedLocations" /></SidebarGroupContent>
                </SidebarGroup>
                <SidebarGroup v-if="isFileManager">
                    <SidebarGroupLabel>{{
                        t('Folders in this location')
                    }}</SidebarGroupLabel>
                    <SidebarGroupContent>
                        <NavMain
                            v-if="folderItems.length"
                            :items="folderItems"
                        />
                        <p
                            v-else
                            class="text-muted-foreground px-2 py-3 text-xs group-data-[collapsible=icon]:hidden"
                        >
                            {{
                                t(
                                    'No folders yet. Create one to organize your files.',
                                )
                            }}
                        </p>
                    </SidebarGroupContent>
                </SidebarGroup>
            </template>
        </SidebarContent>

        <SidebarFooter>
            <SidebarMenu v-if="page.props.auth.user?.email_verified_at">
                <SidebarMenuItem><WorkspaceNotifications :key="page.props.auth.user.id" :user-id="page.props.auth.user.id" /></SidebarMenuItem>
            </SidebarMenu>
            <NavFooter :items="footerNavItems" />
            <NavUser />
        </SidebarFooter>
    </Sidebar>
    <slot />
</template>
