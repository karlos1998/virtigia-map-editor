import type { Component, InjectionKey } from 'vue';

/** Ramka strony dostarczana przez plik wejściowy wyglądu (Classic albo Modern). */
export const editorLayoutKey: InjectionKey<Component> = Symbol('editor-layout');
