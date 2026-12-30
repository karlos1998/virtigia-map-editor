export type MenuEntry = { label: string; route?: string; url?: string };
export type MenuGroup = { label: string; entries: MenuEntry[] };

export const mainGroups: MenuGroup[] = [
    {
        label: 'Świat',
        entries: [
            { label: 'Mapy', route: 'maps.index' },
            { label: 'Mapa świata', route: 'maps.world' },
            { label: 'Miejsca odrodzenia', route: 'respawn-points.index' },
            { label: 'Punkty startowe profesji', route: 'spawn-points.index' },
            { label: 'Przejścia na tytanów', route: 'titan-doors.index' },
            { label: 'Trasy i checkpointy', route: 'map-tracks.index' },
            { label: 'Odnawialne przedmioty', route: 'renewable-items.index' },
        ],
    },
    {
        label: 'Postacie',
        entries: [
            { label: 'Bazowe NPC', route: 'base-npcs.index' },
            { label: 'Rozmieszczone NPC', route: 'npcs.index' },
            { label: 'Gatunki mobów', route: 'mob-species.index' },
            { label: 'Ciosy specjalne', route: 'special-attacks.index' },
            { label: 'Sklepy', route: 'shops.index' },
            { label: 'Hotele', route: 'hotels.index' },
            { label: 'Generator dla forum', route: 'base-npcs.forum-generator.create' },
        ],
    },
    {
        label: 'Przedmioty',
        entries: [
            { label: 'Bazowe przedmioty', route: 'base-items.index' },
            { label: 'Duplikaty przedmiotów', route: 'base-items.duplicates.index' },
            { label: 'Książki', route: 'books.index' },
            { label: 'Kalendarze nagród', route: 'reward-calendars.index' },
            { label: 'Pliki audio', route: 'audios.index' },
        ],
    },
    {
        label: 'Fabuła',
        entries: [
            { label: 'Dialogi', route: 'dialogs.index' },
            { label: 'Questy', route: 'quests.index' },
            { label: 'Problemy z questami', route: 'quest-safety.index' },
            { label: 'Liczniki dialogowe', route: 'dialog-counters.index' },
            { label: 'Wydarzenia sezonowe', route: 'seasonal-events.index' },
        ],
    },
];

export const advancedGroup: MenuGroup = {
    label: 'Zaawansowane',
    entries: [
        { label: 'Logi zmian', route: 'activity-logs.index' },
        { label: 'Commity AI', route: 'ai-change-sets.index' },
        { label: 'Statystyki MCP', route: 'mcp-analytics.index' },
        { label: 'Tokeny API', route: 'api-tokens.index' },
        { label: 'Swagger API', url: '/api/docs' },
        { label: 'Informacje o świecie', route: 'world-info.index' },
        { label: 'Użytkownicy', route: 'users.index' },
        { label: 'Problemy z assetami', route: 'problem-assets.index' },
        { label: 'Batche', route: 'batches.index' },
    ],
};

export const administrationGroup: MenuGroup = {
    label: 'Administracja',
    entries: [
        { label: 'Grafiki i pliki S3', route: 'administration.assets.index' },
        { label: 'Dump bazy danych', route: 'administration.database-dumps.index' },
        { label: 'Analiza questów', route: 'administration.quest-analysis.index' },
        { label: 'Szablony światów', route: 'administration.world-templates.index' },
    ],
};
