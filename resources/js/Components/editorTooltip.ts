import type {DirectiveBinding} from 'vue';
import {ToolTipDirective} from 'virtigia-tips';

function withItemPreview(binding: DirectiveBinding): DirectiveBinding {
    const item = binding.value;
    if (!binding.modifiers.item || !item) {
        return binding;
    }

    const outfit = item.attributes?.useOutfit;
    return {
        ...binding,
        value: {
            ...item,
            price: item.stack_value ?? item.price,
            attributes: outfit && 'outfit_url' in item
                ? {...item.attributes, useOutfit: {...outfit, src: item.outfit_url}}
                : item.attributes,
        },
    };
}

export const editorTooltip = {
    ...ToolTipDirective,
    mounted(element: HTMLElement, binding: DirectiveBinding) {
        ToolTipDirective.mounted(element, withItemPreview(binding));
    },
    updated(element: HTMLElement, binding: DirectiveBinding) {
        ToolTipDirective.updated(element, withItemPreview(binding));
    },
};
