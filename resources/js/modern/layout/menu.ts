import { defineStore } from 'pinia';

export const useModernMenuStore = defineStore('modern-menu', {
    state: () => ({
        compact: false,
        workspaceCompact: window.matchMedia('(max-width: 1279px)').matches,
    }),
    persist: true,
});

type MenuEntry = { label: string; icon: string; route?: string; url?: string };
type MenuGroup = { label: string; entries: MenuEntry[] };

export const mainGroups: MenuGroup[] = [
    {
        label: 'Edycja',
        entries: [
            { label: 'Mapy', icon: 'pi-map', route: 'maps.index' },
            { label: 'Bazowe NPC', icon: 'pi-user', route: 'base-npcs.index' },
            { label: 'Rozmieszczone NPC', icon: 'pi-users', route: 'npcs.index' },
            { label: 'Dialogi NPC', icon: 'pi-comments', route: 'dialogs.index' },
            { label: 'Problemy z questami', icon: 'pi-exclamation-triangle', route: 'quest-safety.index' },
            { label: 'Sklepy', icon: 'pi-shop', route: 'shops.index' },
            { label: 'Hotele', icon: 'pi-building', route: 'hotels.index' },
            { label: 'Bazowe przedmioty', icon: 'pi-box', route: 'base-items.index' },
            { label: 'Duplikaty przedmiotów', icon: 'pi-clone', route: 'base-items.duplicates.index' },
            { label: 'Książki', icon: 'pi-book', route: 'books.index' },
            { label: 'Pliki audio', icon: 'pi-volume-up', route: 'audios.index' },
            { label: 'Odnawialne przedmioty', icon: 'pi-refresh', route: 'renewable-items.index' },
            { label: 'Questy', icon: 'pi-list-check', route: 'quests.index' },
        ],
    },
    {
        label: 'Świat',
        entries: [
            { label: 'Gatunki mobów', icon: 'pi-tags', route: 'mob-species.index' },
            { label: 'Miejsca odrodzenia', icon: 'pi-map-marker', route: 'respawn-points.index' },
            { label: 'Punkty startowe profesji', icon: 'pi-user-plus', route: 'spawn-points.index' },
            { label: 'Przejścia na tytanów', icon: 'pi-directions', route: 'titan-doors.index' },
            { label: 'Kalendarze nagród', icon: 'pi-calendar', route: 'reward-calendars.index' },
            { label: 'Mapa świata', icon: 'pi-globe', route: 'maps.world' },
            { label: 'Ciosy specjalne', icon: 'pi-bolt', route: 'special-attacks.index' },
            { label: 'Liczniki dialogowe', icon: 'pi-hashtag', route: 'dialog-counters.index' },
            { label: 'Trasy i checkpointy', icon: 'pi-flag', route: 'map-tracks.index' },
            { label: 'Wydarzenia sezonowe', icon: 'pi-calendar-clock', route: 'seasonal-events.index' },
            { label: 'Generator dla forum', icon: 'pi-megaphone', route: 'base-npcs.forum-generator.create' },
        ],
    },
    {
        label: 'Zaawansowane',
        entries: [
            { label: 'Logi zmian', icon: 'pi-history', route: 'activity-logs.index' },
            { label: 'Commity AI', icon: 'pi-sparkles', route: 'ai-change-sets.index' },
            { label: 'Statystyki MCP', icon: 'pi-chart-line', route: 'mcp-analytics.index' },
            { label: 'Tokeny API', icon: 'pi-key', route: 'api-tokens.index' },
            { label: 'Swagger API', icon: 'pi-code', url: '/api/docs' },
            { label: 'Informacje o świecie', icon: 'pi-info-circle', route: 'world-info.index' },
            { label: 'Użytkownicy', icon: 'pi-id-card', route: 'users.index' },
            { label: 'Problemy z assetami', icon: 'pi-image', route: 'problem-assets.index' },
            { label: 'Batche', icon: 'pi-play-circle', route: 'batches.index' },
        ],
    },
];

export const administrationGroup: MenuGroup = {
    label: 'Administracja',
    entries: [
        { label: 'Grafiki i pliki S3', icon: 'pi-images', route: 'administration.assets.index' },
        { label: 'Dump bazy danych', icon: 'pi-database', route: 'administration.database-dumps.index' },
        { label: 'Analiza questów', icon: 'pi-search', route: 'administration.quest-analysis.index' },
        { label: 'Szablony światów', icon: 'pi-sitemap', route: 'administration.world-templates.index' },
    ],
};
