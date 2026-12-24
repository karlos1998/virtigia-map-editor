import { definePreset } from '@primevue/themes';
import Aura from '@primevue/themes/aura';

/** Paleta pergaminu, brązu i złota z Margatron Modern. */
export const modernPreset = definePreset(Aura, {
    semantic: {
        primary: {
            50: '#fdf8e9', 100: '#f8edca', 200: '#f0dda0', 300: '#e8cc7c', 400: '#e2c47d', 500: '#d0a94f',
            600: '#ab8338', 700: '#83622b', 800: '#5c4520', 900: '#3f2f18', 950: '#281d0e',
        },
        colorScheme: {
            dark: {
                surface: {
                    0: '#fff8e8', 50: '#f7efdd', 100: '#efe2c4', 200: '#e0cda3', 300: '#cbb48a', 400: '#b3a083', 500: '#8b775c',
                    600: '#654e40', 700: '#4d3b2e', 800: '#392a1f', 900: '#281c14', 950: '#170f0a',
                },
                text: { color: '#ecdfc3', hoverColor: '#fff3d4', mutedColor: '#b3a083', hoverMutedColor: '#cbb48a' },
            },
        },
    },
});
