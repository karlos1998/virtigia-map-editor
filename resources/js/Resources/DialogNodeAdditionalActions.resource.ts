import {DialogNodeAdditionalAction} from "@/types/DialogNodeAdditionalAction";

export type DialogRewardBinding = 'none' | 'boundToOwner' | 'permanentlyBounded';

export type DialogNodeAdditionalActionsResource = Partial<Record<DialogNodeAdditionalAction, {
    value: string | null;
    duration?: number;
} | {
    value: number | number[] | null;
    value2?: number | number[];
    bindings?: DialogRewardBinding[];
    duration?: number;
    scale?: boolean;
}>>
