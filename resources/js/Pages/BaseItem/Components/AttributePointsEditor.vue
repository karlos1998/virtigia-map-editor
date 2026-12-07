<script setup lang="ts">
import { ref, onMounted, computed, watch } from 'vue';
import axios from 'axios';
import { useToast } from 'primevue';
import MultiSelect from 'primevue/multiselect';
import InputNumber from 'primevue/inputnumber';
import Button from 'primevue/button';
import ProgressSpinner from 'primevue/progressspinner';
import Checkbox from 'primevue/checkbox';
import InputText from 'primevue/inputtext';
import Calendar from 'primevue/calendar';
import Dropdown from 'primevue/dropdown';
import Textarea from 'primevue/textarea';
import InputSwitch from 'primevue/inputswitch';
import {
    additionalAttributes,
    booleanAttributes,
    commonOwnershipAttributes,
    descriptionAttribute,
    type AdditionalAttribute,
    type AdditionalAttributeType,
} from '../AttributeOptions';
import {
    isAttributeAllowedForCategory,
    RAW_ATTRIBUTE_TO_ATTACK_ELEMENT,
    RAW_ATTRIBUTE_TO_ATTRIBUTE_POINT,
    RAW_ATTRIBUTE_TO_MANUAL_ATTRIBUTE_POINT,
    type AttributeCategoryGroup,
} from '../AttributeCategoryRules';
import type { LegendaryBonusOption } from './BaseItemAdvancedFilters.vue';

/*
|--------------------------------------------------------------------------
| Types & Interfaces
|--------------------------------------------------------------------------
*/

interface AttributePoint {
    name: string;
    type: string;
    description: string;
}

interface AttackElement {
    name: string;
    description: string;
}

interface AttributeData {
    attributePoints: AttributePoint[];
    manualAttributePoints: AttributePoint[];
    attackElements: AttackElement[];
}

interface BonusValidationResult {
    expected: number;
    actual: number;
    isValid: boolean;
    severity: 'info' | 'warn' | 'error';
    message: string;
}

interface LegendaryBonusRow {
    type: string;
    value: number;
}

interface IncompatibleAttribute {
    key: string;
    label: string;
    group: string;
}

/*
|--------------------------------------------------------------------------
| Component Setup
|--------------------------------------------------------------------------
*/

const form = defineModel<any>({ default: () => ({}) });
const props = defineProps<{
    baseItem: any;
    legendaryBonusOptions: LegendaryBonusOption[];
}>();

const emit = defineEmits<{
    scaleResultChanged: [result: any];
}>();

/*
|--------------------------------------------------------------------------
| Reactive State
|--------------------------------------------------------------------------
*/

const toast = useToast();
const isLoading = ref(true);
const isCalculating = ref(false);
const scaleResult = ref<any>(null);
const showIncompatibleAttributes = ref(false);
const attributeData = ref<AttributeData>({
    attributePoints: [],
    manualAttributePoints: [],
    attackElements: []
});

// Professions options for multiselect
const professionOptions = [
    { value: 'b', label: 'Tancerz ostrzy' },
    { value: 't', label: 'Tropiciel' },
    { value: 'w', label: 'Wojownik' },
    { value: 'p', label: 'Paladyn' },
    { value: 'h', label: 'Łowca' },
    { value: 'm', label: 'Mag' }
];

const selectedProfessions = ref(
    form.value?.attributes?.needProfessions ||
    props.baseItem?.attributes?.needProfessions ||
    []
);

const selectedLevel = ref(
    form.value?.attributes?.needLevel ||
    props.baseItem?.attributes?.needLevel ||
    1
);

const selectedAttackElements = ref(
    getSelectableAttackElementValues(
        form.value?.attributes?.needAttackElements ||
        props.baseItem?.attributes?.needAttackElements ||
        []
    )
);

/**
 * Legendary bonuses as `legendaryBonuses: [{type, value}]`; an item can have several, each type at most once.
 * Items saved before the change still carry `legendaryBon: [type, value]`, read here once.
 */
function initialLegendaryBonuses(attributes: any): LegendaryBonusRow[] {
    if (Array.isArray(attributes?.legendaryBonuses)) {
        return attributes.legendaryBonuses.map((bonus: any) => ({ type: String(bonus.type), value: Number(bonus.value) }));
    }
    if (Array.isArray(attributes?.legendaryBon) && attributes.legendaryBon.length >= 2) {
        return [{ type: String(attributes.legendaryBon[0]), value: Number(attributes.legendaryBon[1]) }];
    }
    return [];
}

const legendaryBonusRows = ref<LegendaryBonusRow[]>(
    initialLegendaryBonuses(form.value?.attributes ?? props.baseItem?.attributes)
);

const legendaryBonusTypeOptions = (row: LegendaryBonusRow) => props.legendaryBonusOptions.filter(option =>
    option.value === row.type || !legendaryBonusRows.value.some(other => other.type === option.value));

const canAddLegendaryBonus = computed(() => legendaryBonusRows.value.length < props.legendaryBonusOptions.length);

const addLegendaryBonus = () => {
    const option = props.legendaryBonusOptions.find(candidate =>
        !legendaryBonusRows.value.some(row => row.type === candidate.value));
    if (option) {
        legendaryBonusRows.value.push({ type: option.value, value: option.bonus_value });
    }
};

const changeLegendaryBonusType = (row: LegendaryBonusRow, type: string) => {
    row.type = type;
    row.value = props.legendaryBonusOptions.find(option => option.value === type)?.bonus_value ?? row.value;
};

const removeLegendaryBonus = (index: number) => {
    legendaryBonusRows.value.splice(index, 1);
};

/*
|--------------------------------------------------------------------------
| Computed Properties
|--------------------------------------------------------------------------
*/

/**
 * Calculate total attribute points used across all categories
 * Note: Manual attribute points are NOT counted towards bonus validation limit
 */
const totalPointsUsed = computed(() => {
    let total = 0;

    // Count ONLY regular attribute points for bonus validation
    // Manual attribute points don't count towards the limit
    attributeData.value.attributePoints.forEach(attr => {
        const value = getAttributeValue(attr.name, false);
        if (typeof value === 'number') {
            total += value;
        }
    });

    // Manual attribute points are excluded from bonus validation
    // but we'll create a separate computed for display purposes

    return total;
});

/**
 * Validate bonus count according to item rules
 */
const bonusValidation = computed((): BonusValidationResult => {
    const totalBonuses = totalPointsUsed.value;
    const expectedBonuses = getExpectedBonusCount();

    const difference = Math.abs(totalBonuses - expectedBonuses);
    let severity: 'info' | 'warn' | 'error' = 'info';
    let message = '';

    if (totalBonuses === expectedBonuses) {
        severity = 'info';
        message = 'Liczba bonusów jest zgodna z konwencją';
    } else if (difference <= 2) {
        severity = 'warn';
        message = `Liczba bonusów różni się od konwencji o ${difference}`;
    } else {
        severity = 'error';
        message = `Liczba bonusów znacznie odbiega od konwencji (różnica: ${difference})`;
    }

    return {
        expected: expectedBonuses,
        actual: totalBonuses,
        isValid: totalBonuses === expectedBonuses,
        severity,
        message
    };
});

/**
 * Get profession labels for display
 */
const selectedProfessionLabels = computed(() => {
    return selectedProfessions.value
        .map((prof: string) => professionOptions.find(option => option.value === prof)?.label || prof)
        .join(', ') || 'brak';
});

/**
 * Validate profession selection - at least one profession must be selected
 */
const professionValidation = computed(() => {
    const isValid = selectedProfessions.value.length > 0;
    return {
        isValid,
        message: isValid
            ? `Wybrano profesje: ${selectedProfessionLabels.value}`
            : 'Musisz wybrać co najmniej jedną profesję'
    };
});

/**
 * Get attack element labels for display
 */
const selectedAttackElementLabels = computed(() => {
    return selectedAttackElements.value
        .map((attackElement: string) => attributeData.value.attackElements.find(option => option.name === attackElement)?.description || attackElement)
        .join(', ') || 'brak';
});

/**
 * Get count of enabled boolean attributes
 */
const enabledBooleanAttributesCount = computed(() => {
    return booleanAttributes.filter(attr => getBooleanAttributeValue(attr.key)).length;
});

const itemCategory = computed(() => props.baseItem?.category || null);

const visibleAttributePoints = computed(() => {
    return attributeData.value.attributePoints.filter(attr => shouldShowAttribute('attributePoint', attr.name, isAttributePointActive(attr.name)));
});

const visibleManualAttributePoints = computed(() => {
    return attributeData.value.manualAttributePoints.filter(attr => shouldShowAttribute('manualAttributePoint', attr.name, isManualAttributeActive(attr.name)));
});

const visibleAttackElements = computed(() => {
    return attributeData.value.attackElements.filter(attr => shouldShowAttribute('attackElement', attr.name, selectedAttackElements.value.includes(attr.name)));
});

const visibleBooleanAttributes = computed(() => {
    const commonAttributeKeys = new Set(commonOwnershipAttributes.map(attribute => attribute.key));

    return booleanAttributes.filter(attr => {
        return !commonAttributeKeys.has(attr.key)
            && shouldShowAttribute('booleanAttribute', attr.key, getBooleanAttributeValue(attr.key));
    });
});

const visibleAdditionalAttributes = computed(() => {
    return additionalAttributes.filter(attr => {
        return attr.key !== descriptionAttribute.key
            && shouldShowAttribute('additionalAttribute', attr.key, isAdditionalAttributeActive(attr));
    });
});

const incompatibleActiveAttributes = computed<IncompatibleAttribute[]>(() => {
    const items: IncompatibleAttribute[] = [];
    const seen = new Set<string>();

    const add = (group: string, key: string, label: string) => {
        const id = `${group}:${key}`;
        if (!seen.has(id)) {
            seen.add(id);
            items.push({group, key, label});
        }
    };

    attributeData.value.attributePoints.forEach(attr => {
        if (isAttributePointActive(attr.name) && !isAttributeAllowed('attributePoint', attr.name)) {
            add('Punkty atrybutów', attr.name, getAttributePointLabel(attr.name));
        }
    });

    attributeData.value.manualAttributePoints.forEach(attr => {
        if (isManualAttributeActive(attr.name) && !isAttributeAllowed('manualAttributePoint', attr.name)) {
            add('Manualne punkty', attr.name, getManualAttributePointLabel(attr.name));
        }
    });

    selectedAttackElements.value.forEach(attackElement => {
        if (!isAttributeAllowed('attackElement', attackElement)) {
            add('Elementy ataku', attackElement, getAttackElementLabel(attackElement));
        }
    });

    booleanAttributes.forEach(attr => {
        if (getBooleanAttributeValue(attr.key) && !isAttributeAllowed('booleanAttribute', attr.key)) {
            add('Atrybuty logiczne', attr.key, attr.label);
        }
    });

    additionalAttributes.forEach(attr => {
        if (isAdditionalAttributeActive(attr) && !isAttributeAllowed('additionalAttribute', attr.key)) {
            add('Dodatkowe atrybuty', attr.key, attr.label);
        }
    });

    const attributes = form.value?.attributes ?? {};
    Object.entries(RAW_ATTRIBUTE_TO_ATTRIBUTE_POINT).forEach(([attributeKey, attributePointKey]) => {
        if (hasFilledAttributeValue(attributes[attributeKey]) && !isAttributeAllowed('attributePoint', attributePointKey)) {
            add('Atrybuty JSON', attributeKey, `${attributeKey} -> ${getAttributePointLabel(attributePointKey)}`);
        }
    });
    Object.entries(RAW_ATTRIBUTE_TO_MANUAL_ATTRIBUTE_POINT).forEach(([attributeKey, manualAttributePointKey]) => {
        if (hasFilledAttributeValue(attributes[attributeKey]) && !isAttributeAllowed('manualAttributePoint', manualAttributePointKey)) {
            add('Atrybuty JSON', attributeKey, `${attributeKey} -> ${getManualAttributePointLabel(manualAttributePointKey)}`);
        }
    });
    Object.entries(RAW_ATTRIBUTE_TO_ATTACK_ELEMENT).forEach(([attributeKey, attackElement]) => {
        if (hasFilledAttributeValue(attributes[attributeKey]) && !isAttributeAllowed('attackElement', attackElement)) {
            add('Atrybuty JSON', attributeKey, `${attributeKey} -> ${getAttackElementLabel(attackElement)}`);
        }
    });

    return items;
});

const incompatibleAttributesPreview = computed(() => {
    const visibleItems = incompatibleActiveAttributes.value.slice(0, 8).map(attr => `${attr.group}: ${attr.label}`);
    const restCount = incompatibleActiveAttributes.value.length - visibleItems.length;

    return restCount > 0
        ? `${visibleItems.join(', ')} oraz ${restCount} więcej`
        : visibleItems.join(', ');
});

/*
|--------------------------------------------------------------------------
| Helper Functions
|--------------------------------------------------------------------------
*/

/**
 * Get current value for a specific attribute
 */
function getAttributeValue(attributeName: string, isManual: boolean = false): number {
    if (isManual) {
        return form.value?.manual_attribute_points?.[attributeName] || 0;
    }
    return form.value?.attribute_points?.[attributeName] || 0;
}

function isAttributeAllowed(group: AttributeCategoryGroup, key: string): boolean {
    return isAttributeAllowedForCategory(group, key, itemCategory.value);
}

function shouldShowAttribute(group: AttributeCategoryGroup, key: string, isActive: boolean): boolean {
    return showIncompatibleAttributes.value || isAttributeAllowed(group, key) || isActive;
}

function isAttributePointActive(attributeName: string): boolean {
    return getAttributeValue(attributeName, false) !== 0;
}

function isAttributeIncompatible(group: AttributeCategoryGroup, key: string): boolean {
    return !isAttributeAllowed(group, key);
}

function getAttributePointLabel(attributeName: string): string {
    const attr = attributeData.value.attributePoints.find(option => option.name === attributeName);
    return attr?.description || attr?.name || attributeName;
}

function getManualAttributePointLabel(attributeName: string): string {
    const attr = attributeData.value.manualAttributePoints.find(option => option.name === attributeName);
    return attr?.description || attr?.name || attributeName;
}

function getAttackElementLabel(attackElement: string): string {
    return attributeData.value.attackElements.find(option => option.name === attackElement)?.description || attackElement;
}

function getAttributePointCardClass(attributeName: string): Array<string | Record<string, boolean>> {
    const isActive = isAttributePointActive(attributeName);
    const isIncompatible = isAttributeIncompatible('attributePoint', attributeName);

    return [
        'flex items-center justify-between p-4 border rounded-lg hover:shadow-md transition-all duration-200',
        {
            'bg-orange-50 border-orange-400 ring-1 ring-orange-300 dark:bg-orange-950 dark:border-orange-800 dark:ring-orange-800': isActive && isIncompatible,
            'bg-blue-50 border-blue-200 dark:bg-blue-950 dark:border-blue-800': isActive && !isIncompatible,
            'border-orange-200 dark:border-orange-800': !isActive && isIncompatible,
            'border-surface': !isActive && !isIncompatible,
        },
    ];
}

function getManualAttributeCardClass(attributeName: string): Array<string | Record<string, boolean>> {
    const isActive = isManualAttributeActive(attributeName);
    const isIncompatible = isAttributeIncompatible('manualAttributePoint', attributeName);

    return [
        'flex flex-col p-4 border rounded-lg hover:shadow-md transition-all duration-200',
        {
            'bg-orange-50 border-orange-400 ring-1 ring-orange-300 dark:bg-orange-950 dark:border-orange-800 dark:ring-orange-800': isActive && isIncompatible,
            'bg-emerald-100 border-emerald-300 ring-1 ring-emerald-300 dark:bg-emerald-950 dark:border-emerald-800 dark:ring-emerald-800': isActive && !isIncompatible,
            'border-orange-200 dark:border-orange-800': !isActive && isIncompatible,
            'border-surface': !isActive && !isIncompatible,
        },
    ];
}

function getBooleanAttributeCardClass(attributeKey: string): Array<string | Record<string, boolean>> {
    const isActive = getBooleanAttributeValue(attributeKey);
    const isIncompatible = isAttributeIncompatible('booleanAttribute', attributeKey);

    return [
        'flex items-center justify-between p-4 border rounded-lg hover:shadow-md transition-all duration-200 active:ring-2 active:ring-blue-400 cursor-pointer',
        {
            'bg-orange-50 border-orange-400 ring-1 ring-orange-300 dark:bg-orange-950 dark:border-orange-800 dark:ring-orange-800': isActive && isIncompatible,
            'bg-blue-100 border-blue-200 dark:bg-blue-950 dark:border-blue-800': isActive && !isIncompatible,
            'border-orange-200 dark:border-orange-800': !isActive && isIncompatible,
            'border-surface': !isActive && !isIncompatible,
        },
    ];
}

function getAdditionalAttributeCardClass(attribute: AdditionalAttribute): Array<string | Record<string, boolean>> {
    const isActive = isAdditionalAttributeActive(attribute);
    const isIncompatible = isAttributeIncompatible('additionalAttribute', attribute.key);

    return [
        'flex flex-col p-4 border rounded-lg hover:shadow-md transition-all duration-200',
        {
            'bg-orange-50 border-orange-400 ring-1 ring-orange-300 dark:bg-orange-950 dark:border-orange-800 dark:ring-orange-800': isActive && isIncompatible,
            'bg-amber-100 border-amber-300 ring-1 ring-amber-300 dark:bg-amber-950 dark:border-amber-800 dark:ring-amber-800': isActive && !isIncompatible,
            'border-orange-200 dark:border-orange-800': !isActive && isIncompatible,
            'border-surface': !isActive && !isIncompatible,
        },
    ];
}

/**
 * Update attribute value in the form data
 */
function updateAttributeValue(attributeName: string, value: number, isManual: boolean = false): void {
    if (isManual) {
        if (!form.value.manual_attribute_points) {
            form.value.manual_attribute_points = {};
        }
        form.value.manual_attribute_points[attributeName] = value;
    } else {
        if (!form.value.attribute_points) {
            form.value.attribute_points = {};
        }
        form.value.attribute_points[attributeName] = value;
    }
}

/**
 * Get current value for a boolean attribute
 */
function getBooleanAttributeValue(attributeKey: string): boolean {
    return Boolean(form.value?.attributes?.[attributeKey]);
}

/**
 * Update boolean attribute value in the form data
 */
function updateBooleanAttribute(attributeKey: string, value: boolean): void {
    if (!form.value.attributes) {
        form.value.attributes = {};
    }
    // Modify existing attributes object in place instead of reassigning
    form.value.attributes[attributeKey] = value;
}

/**
 * Update additional attribute value in the form data
 */
function updateAdditionalAttribute(attributeKey: string, value: number | string | Date | null | string[] | Array<number | null>): void {
    if (!form.value.attributes) {
        form.value.attributes = {};
    }

    let finalValue = value;
    if (value instanceof Date) {
        finalValue = Math.floor(value.getTime() / 1000);
    }
    if (getAdditionalAttributeConfig(attributeKey)?.type === 'decimal') {
        finalValue = normalizeDecimalAttribute(value);
    }

    // Modify existing attributes object in place instead of reassigning
    if ((attributeKey === 'healChanceAfterFight' && Array.isArray(finalValue) && finalValue.every(item => item === null || item === ''))
        || (attributeKey === 'combatSelfHeal' && !finalValue)) {
        delete form.value.attributes[attributeKey];
    } else {
        form.value.attributes[attributeKey] = finalValue;
    }

    calculateScaleAttributes();
}

/**
 * Get additional attribute value - converts unix timestamp to Date if needed
 */
function getAdditionalAttributeValue(attributeKey: string, type: AdditionalAttributeType): number | string | Date | string[] | Array<number | null> | null {
    const value = form.value?.attributes?.[attributeKey];

    if (value === null || value === undefined) {
        if (type === 'array') {
            const attr = additionalAttributes.find(a => a.key === attributeKey);
            return attr?.arraySize ? new Array(attr.arraySize).fill(null) : [];
        }
        return type === 'int' || type === 'decimal' ? 0 : type === 'string' || type === 'text' ? '' : type === 'multiselect' ? [] : null;
    }

    if (type === 'timestamp' && typeof value === 'number') {
        return new Date(value * 1000);
    }

    if (type === 'decimal') {
        return normalizeDecimalAttribute(value);
    }

    return value;
}

function getAdditionalAttributeConfig(attributeKey: string): AdditionalAttribute | undefined {
    return additionalAttributes.find(attr => attr.key === attributeKey);
}

function normalizeDecimalAttribute(value: unknown): number {
    const numericValue = typeof value === 'number'
        ? value
        : typeof value === 'string'
            ? Number(value.replace(',', '.'))
            : 0;

    if (!Number.isFinite(numericValue)) {
        return 0;
    }

    return Math.round(Math.max(0, numericValue) * 1000) / 1000;
}

/**
 * Get additional attribute value as integer
 */
function getAdditionalAttributeValueAsInt(attributeKey: string): number {
    const value = getAdditionalAttributeValue(attributeKey, 'int');
    return typeof value === 'number' ? value : 0;
}

function getAdditionalAttributeValueAsDecimal(attributeKey: string): number {
    const value = getAdditionalAttributeValue(attributeKey, 'decimal');
    return typeof value === 'number' ? value : 0;
}

/**
 * Get additional attribute value as string
 */
function getAdditionalAttributeValueAsString(attributeKey: string): string {
    const value = getAdditionalAttributeValue(attributeKey, 'string');
    return typeof value === 'string' ? value : '';
}

/**
 * Get additional attribute value as text
 */
function getAdditionalAttributeValueAsText(attributeKey: string): string {
    const value = getAdditionalAttributeValue(attributeKey, 'text');
    return typeof value === 'string' ? value : '';
}

/**
 * Get additional attribute value as Date
 */
function getAdditionalAttributeValueAsDate(attributeKey: string): Date | null {
    const value = getAdditionalAttributeValue(attributeKey, 'timestamp');
    return value instanceof Date ? value : null;
}

/**
 * Get array constraints for specific array attribute and index
 */
function getArrayConstraint(attributeKey: string, index: number, constraint: 'min' | 'max'): number | undefined {
    const attr = additionalAttributes.find(a => a.key === attributeKey);
    if (!attr || !attr.arrayConstraints || index >= attr.arrayConstraints.length) {
        return undefined;
    }
    return attr.arrayConstraints[index][constraint];
}

/**
 * Get additional attribute value as array
 */
function getAdditionalAttributeValueAsArray(attributeKey: string): Array<number | null> {
    const value = getAdditionalAttributeValue(attributeKey, 'array');
    return Array.isArray(value) ? value as Array<number | null> : [];
}

function isDeepWoundAttackElement(attackElement: string | AttackElement): boolean {
    return (typeof attackElement === 'string' ? attackElement : attackElement.name) === 'DEEP_WOUND';
}

function getSelectableAttackElementValues(attackElements: unknown): string[] {
    if (!Array.isArray(attackElements)) {
        return [];
    }

    return attackElements.filter((attackElement): attackElement is string => {
        return typeof attackElement === 'string' && !isDeepWoundAttackElement(attackElement);
    });
}

function getSelectableAttackElementOptions(attackElements: AttackElement[] = []): AttackElement[] {
    return attackElements.filter(attackElement => !isDeepWoundAttackElement(attackElement));
}

function isManualAttributeActive(attributeName: string): boolean {
    return getAttributeValue(attributeName, true) !== 0;
}

function hasFilledAttributeValue(value: unknown): boolean {
    if (value === null || value === undefined) {
        return false;
    }

    if (typeof value === 'number') {
        return value !== 0;
    }

    if (typeof value === 'string') {
        return value.trim() !== '';
    }

    if (Array.isArray(value)) {
        return value.some(item => hasFilledAttributeValue(item));
    }

    if (value instanceof Date) {
        return true;
    }

    return Boolean(value);
}

function isAdditionalAttributeActive(attribute: AdditionalAttribute): boolean {
    return hasFilledAttributeValue(form.value?.attributes?.[attribute.key]);
}

/**
 * Build API parameters from current form state and base item data
 */
function buildApiParameters(): Record<string, any> {
    const params: Record<string, any> = {};

    // Add base item parameters with proper defaults
    // Level from attributes.needLevel, default to 1 if not present
    params.lvl = selectedLevel.value;

    // Category from main baseItem.category (not from attributes)
    if (props.baseItem?.category) {
        params.itemCategory = props.baseItem.category;
    }

    // Rarity from main baseItem.rarity (not from attributes)
    if (props.baseItem?.rarity) {
        params.rarity = props.baseItem.rarity;
    }

    // Professions from selectedProfessions, default to empty string
    if (selectedProfessions.value.length > 0) {
        params.itemProfessions = selectedProfessions.value.join(',');
    } else {
        params.itemProfessions = '';
    }


    // Attack elements from selectedAttackElements, default to empty string
    const attackElements = getSelectableAttackElementValues(selectedAttackElements.value);
    if (attackElements.length > 0) {
        params.attackElements = attackElements.join(',');
    } else {
        params.attackElements = '';
    }

    // Add attribute points (only values !== 0)
    [form.value?.attribute_points, form.value?.manual_attribute_points]
        .filter(Boolean)
        .forEach(attributeSet => {
            Object.entries(attributeSet).forEach(([key, value]) => {
                if (typeof value === 'number' && value !== 0) {
                    params[key] = value;
                }
            });
        });

    return params;
}

/**
 * Check if parameters contain any attribute points (not just base item data)
 */
function hasAttributeParameters(params: Record<string, any>): boolean {
    const baseItemKeys = ['lvl', 'itemCategory', 'itemProfessions', 'rarity'];

    return Object.entries(params).some(([key, value]) => {
        if (key === 'attackElements') {
            return typeof value === 'string' ? value.trim() !== '' : Array.isArray(value) && value.length > 0;
        }

        return !baseItemKeys.includes(key);
    });
}

/**
 * Get expected bonus count
 */
function getExpectedBonusCount(): number {
    // Category and rarity are in main baseItem object, not in attributes
    const category = props.baseItem?.category;
    const rarity = props.baseItem?.rarity;

    if (!category || !rarity) {
        return 0;
    }

    let baseBonuses = 0;

    // 2.1 Zbroje, bronie jednoręczne, półtoręczne, dwuręczne, dystansowe i pomocnicze, kołczany, różdżki, orby i tarcze
    if (['armors', 'oneHanded', 'halfHanded', 'twoHanded', 'distances', 'auxiliary', 'wands', 'shields'].includes(category)) {
        switch (rarity) {
            case 'common':
                baseBonuses = 1;
                break;
            case 'unique':
                baseBonuses = 3;
                break;
            case 'heroic':
                baseBonuses = 6;
                break;
            case 'upgraded':
                baseBonuses = 7;
                break;
            case 'legendary':
                baseBonuses = 9;
                break;
            default:
                baseBonuses = 1;
                break;
        }
    }
    // 2.2 Strzały
    else if (category === 'arrows') {
        switch (rarity) {
            case 'common':
                baseBonuses = 2;
                break;
            case 'unique':
                baseBonuses = 4;
                break;
            case 'heroic':
                baseBonuses = 8;
                break;
            case 'upgraded':
                baseBonuses = 8;
                break;
            case 'legendary':
                baseBonuses = 12;
                break;
            default:
                baseBonuses = 2;
                break;
        }
    }
    // 2.3 Hełmy, rękawice, buty
    else if (['helmets', 'gloves', 'boots'].includes(category)) {
        switch (rarity) {
            case 'common':
                baseBonuses = 1;
                break;
            case 'unique':
                baseBonuses = 4;
                break;
            case 'heroic':
            case 'upgraded':
                baseBonuses = 8;
                break;
            case 'legendary':
                baseBonuses = 12;
                break;
            default:
                baseBonuses = 1;
                break;
        }
    }
    // 2.4 Pierścienie
    else if (category === 'rings') {
        switch (rarity) {
            case 'common':
                baseBonuses = 5;
                break;
            case 'unique':
                baseBonuses = 9;
                break;
            case 'heroic':
            case 'upgraded':
                baseBonuses = 13;
                break;
            case 'legendary':
                baseBonuses = 17;
                break;
            default:
                baseBonuses = 5;
                break;
        }
    }
    // 2.5 Naszyjniki
    else if (category === 'necklaces') {
        switch (rarity) {
            case 'common':
                baseBonuses = 6;
                break;
            case 'unique':
                baseBonuses = 10;
                break;
            case 'heroic':
            case 'upgraded':
                baseBonuses = 14;
                break;
            case 'legendary':
                baseBonuses = 18;
                break;
            default:
                baseBonuses = 6;
                break;
        }
    }
    // 2.6 Błogosławieństwa
    else if (category === 'blessings') {
        switch (rarity) {
            case 'common':
                baseBonuses = 2;
                break;
            case 'unique':
                baseBonuses = 3;
                break;
            case 'heroic':
            case 'upgraded':
            case 'legendary':
                baseBonuses = 4;
                break;
            default:
                baseBonuses = 2;
                break;
        }
    }
    // Other categories - use generic rules
    else {
        switch (rarity) {
            case 'common':
                baseBonuses = 1;
                break;
            case 'unique':
                baseBonuses = 3;
                break;
            case 'heroic':
                baseBonuses = 6;
                break;
            case 'upgraded':
                baseBonuses = 7;
                break;
            case 'legendary':
                baseBonuses = 9;
                break;
            default:
                baseBonuses = 1;
                break;
        }
    }

    // 2.7 Dodatkowe modyfikatory
    let additionalBonuses = 0;

    // Check for special modifiers (these would need to be added to baseItem data)
    // For now, we'll assume standard items without special modifiers
    // In the future, you could add fields like:
    // - isTitanLoot: boolean
    // - isFromBarter: boolean
    // - isQuestReward: boolean
    // - isFromLimitedAuction: boolean
    // - isCursed: boolean

    return baseBonuses + additionalBonuses;
}

/*
|--------------------------------------------------------------------------
| API Functions
|--------------------------------------------------------------------------
*/

/**
 * Fetch available attribute points from API
 */
async function fetchAttributePoints(): Promise<void> {
    try {
        isLoading.value = true;
        const response = await axios.get('/api/base-items/attribute-points');
        attributeData.value = {
            ...response.data,
            attackElements: getSelectableAttackElementOptions(response.data?.attackElements ?? [])
        };
        selectedAttackElements.value = getSelectableAttackElementValues(selectedAttackElements.value);
    } catch (error) {
        console.error('Error fetching attribute points:', error);
        toast.add({
            severity: 'error',
            summary: 'Błąd',
            detail: 'Nie udało się pobrać punktów atrybutów',
            life: 3000
        });
    } finally {
        isLoading.value = false;
    }
}

/**
 * Calculate scaled attributes based on current form state
 */
async function calculateScaleAttributes(): Promise<void> {
    try {
        isCalculating.value = true;

        // Check profession validation first
        if (!professionValidation.value.isValid) {
            toast.add({
                severity: 'warn',
                summary: 'Walidacja',
                detail: 'Musisz wybrać co najmniej jedną profesję przed obliczeniem atrybutów',
                life: 3000
            });
            scaleResult.value = null;
            emit('scaleResultChanged', null);
            return;
        }

        const params = buildApiParameters();

        if (hasAttributeParameters(params)) {
            const response = await axios.get('/api/base-items/scale-attributes', { params });
            scaleResult.value = {...response.data, needProfessions: selectedProfessions.value, needLevel: selectedLevel.value};
            emit('scaleResultChanged', scaleResult.value);

            console.log('Scale attributes request:', params);
            console.log('Scale attributes response:', response.data);
        } else {
            scaleResult.value = null;
            emit('scaleResultChanged', null);
        }
    } catch (error) {
        console.error('Error calculating scale attributes:', error);
        scaleResult.value = null;
        emit('scaleResultChanged', null);
        toast.add({
            severity: 'error',
            summary: 'Błąd',
            detail: 'Nie udało się obliczyć przeskalowanych atrybutów',
            life: 3000
        });
    } finally {
        isCalculating.value = false;
    }
}

async function loadReverseAttributes() {
    if (!props.baseItem?.reverse_attributes) {
        return;
    }

    const reverseData = props.baseItem.reverse_attributes;

    if(reverseData.needProfessions) {
        selectedProfessions.value = reverseData.needProfessions
    }

    if(reverseData.needLevel) {
        selectedLevel.value = reverseData.needLevel
    }

    // Set attribute points
    if (reverseData.attributePoints) {
        form.value.attribute_points = {...reverseData.attributePoints};
    }

    // Set manual attribute points
    if (reverseData.manualAttributePoints) {
        form.value.manual_attribute_points = {...reverseData.manualAttributePoints};
    }

    // Set attack elements if present
    if (reverseData.attackElements && Array.isArray(reverseData.attackElements)) {
        selectedAttackElements.value = getSelectableAttackElementValues(reverseData.attackElements);
    }

    // await calculateScaleAttributes();
}

/*
|--------------------------------------------------------------------------
| User Actions
|--------------------------------------------------------------------------
*/

/**
 * Reset all attribute points to 0
 */
async function resetAttributePoints(): Promise<void> {
    if (!form.value.attribute_points) {
        return;
    }

    // Reset all attribute points to 0
    Object.keys(form.value.attribute_points).forEach(key => {
        form.value.attribute_points[key] = 0;
    });

    // Recalculate after reset
    await calculateScaleAttributes();

    toast.add({
        severity: 'success',
        summary: 'Reset',
        detail: 'Punkty atrybutów zostały zresetowane',
        life: 3000
    });
}

/**
 * Increment attribute value and recalculate
 */
async function incrementAttribute(attributeName: string, isManual: boolean = false): Promise<void> {
    const currentValue = getAttributeValue(attributeName, isManual);
    updateAttributeValue(attributeName, currentValue + 1, isManual);
    await calculateScaleAttributes();
}

/**
 * Decrement attribute value and recalculate
 */
async function decrementAttribute(attributeName: string, isManual: boolean = false): Promise<void> {
    const currentValue = getAttributeValue(attributeName, isManual);
    updateAttributeValue(attributeName, currentValue - 1, isManual);
    await calculateScaleAttributes();
}

/*
|--------------------------------------------------------------------------
| Lifecycle
|--------------------------------------------------------------------------
*/

onMounted(() => {
    fetchAttributePoints();
});

watch(selectedProfessions, async () => {

    // Save to form data - preserve existing attributes by modifying in place
    if (!form.value.attributes) {
        form.value.attributes = {};
    }
    // Modify existing attributes object in place instead of reassigning
    form.value.attributes.needProfessions = selectedProfessions.value;


    await calculateScaleAttributes();
});

watch(selectedLevel, async () => {

    // Save to form data - preserve existing attributes by modifying in place
    if (!form.value.attributes) {
        form.value.attributes = {};
    }
    // Modify existing attributes object in place instead of reassigning
    form.value.attributes.needLevel = selectedLevel.value;


    await calculateScaleAttributes();
});

watch(selectedAttackElements, async () => {
    const attackElements = getSelectableAttackElementValues(selectedAttackElements.value);
    if (
        attackElements.length !== selectedAttackElements.value.length ||
        attackElements.some((attackElement, index) => attackElement !== selectedAttackElements.value[index])
    ) {
        selectedAttackElements.value = attackElements;
        return;
    }

    // Save to form data - preserve existing attributes by modifying in place
    if (!form.value.attributes) {
        form.value.attributes = {};
    }
    // Modify existing attributes object in place instead of reassigning
    form.value.attributes.needAttackElements = attackElements;


    await calculateScaleAttributes();
});

watch(legendaryBonusRows, async () => {
    if (!form.value.attributes) {
        form.value.attributes = {};
    }

    // Modify existing attributes object in place instead of reassigning
    delete form.value.attributes.legendaryBon;
    form.value.attributes.legendaryBonuses = legendaryBonusRows.value.length
        ? legendaryBonusRows.value.map(row => ({ type: row.type, value: Number(row.value) || 0 }))
        : null;

    await calculateScaleAttributes();
}, { deep: true });

/*
|--------------------------------------------------------------------------
| Template
|--------------------------------------------------------------------------
*/

</script>

<template>
    <!-- Header Section -->
    <header class="mb-6">
        <h3 class="text-xl font-bold text-color">Kalkulator Punktów Atrybutów</h3>

        <!-- Summary Info -->
        <div class="mt-4 p-3 bg-blue-50 dark:bg-blue-950 rounded-lg space-y-3">
            <div class="flex justify-between items-center">
                <div>
                    <div class="font-semibold text-blue-800 dark:text-blue-300">
                        Punkty atrybutów: {{ totalPointsUsed }}
                    </div>
                    <div class="text-xs text-muted-color mt-1">
                        Poziom: {{ selectedLevel }} |
                        Kategoria: {{ props.baseItem?.category || 'brak' }} |
                        Rzadkość: {{ props.baseItem?.rarity || 'brak' }} |
                        Profesje: {{ selectedProfessionLabels }} |
                        Elementy ataku: {{ selectedAttackElementLabels }} |
                        Atrybuty logiczne: {{ enabledBooleanAttributesCount }}
                    </div>
                </div>
                <div class="flex gap-2">
                    <div v-if="isCalculating" class="flex items-center text-sm text-muted-color">
                        <ProgressSpinner style="width: 16px; height: 16px;"/>
                        <span class="ml-2">Obliczanie...</span>
                    </div>
                    <Button
                        v-if="props.baseItem?.reverse_attributes"
                        @click="loadReverseAttributes"
                        icon="pi pi-bolt"
                        severity="info"
                        size="small"
                        label="Debug: Wczytaj reverse attributes"
                    />
                </div>
            </div>

            <div class="flex flex-wrap items-center gap-3 rounded-lg border border-blue-100 dark:border-blue-800 bg-[var(--surface-hover)] p-3">
                <div class="flex items-center gap-3">
                    <InputSwitch v-model="showIncompatibleAttributes" />
                    <span class="text-sm font-medium text-muted-color">Pokaż niepasujące atrybuty</span>
                </div>
            </div>

            <div
                v-if="incompatibleActiveAttributes.length > 0"
                class="rounded-lg border border-red-300 dark:border-red-800 bg-red-100 dark:bg-red-950 p-3 text-sm text-red-800 dark:text-red-300"
            >
                <div class="flex items-start gap-2">
                    <i class="pi pi-exclamation-triangle mt-0.5"></i>
                    <div>
                        <div class="font-semibold">
                            Ten item ma aktywne atrybuty niepasujące do kategorii {{ props.baseItem?.category || 'brak' }}
                        </div>
                        <div class="mt-1">
                            {{ incompatibleAttributesPreview }}
                        </div>
                    </div>
                </div>
            </div>

            <!-- Bonus Validation -->
            <div v-if="bonusValidation.expected > 0"
                 :class="{
                         'bg-green-100 border border-green-200 text-green-800 dark:bg-green-950 dark:border-green-800 dark:text-green-300': bonusValidation.severity === 'info',
                         'bg-yellow-100 border border-yellow-200 text-yellow-800 dark:bg-yellow-950 dark:border-yellow-800 dark:text-yellow-300': bonusValidation.severity === 'warn',
                         'bg-red-100 border border-red-200 text-red-800 dark:bg-red-950 dark:border-red-800 dark:text-red-300': bonusValidation.severity === 'error'
                     }"
                 class="p-3 rounded-lg">
                <div class="flex items-center justify-between">
                    <div class="flex items-center gap-2">
                        <i v-if="bonusValidation.severity === 'info'" class="pi pi-check-circle"></i>
                        <i v-else-if="bonusValidation.severity === 'warn'" class="pi pi-exclamation-triangle"></i>
                        <i v-else class="pi pi-times-circle"></i>
                        <span class="font-medium">{{ bonusValidation.message }}</span>
                    </div>
                    <div class="text-sm">
                        Oczekiwane: {{ bonusValidation.expected }} | Aktualne: {{ bonusValidation.actual }}
                    </div>
                </div>
            </div>
        </div>

        <!-- Profession Selection and Level -->
        <div class="mt-4 p-3 bg-blue-50 dark:bg-blue-950 rounded-lg">
            <div class="grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
                <!-- Profession Selection -->
                <div>
                    <div class="font-semibold text-blue-800 dark:text-blue-300 mb-2">Profesje:</div>
                    <MultiSelect v-model="selectedProfessions" :options="professionOptions"
                                 optionLabel="label" optionValue="value"
                                 placeholder="Wybierz profesje"
                                 :class="['w-full', { 'p-invalid': !professionValidation.isValid }]" />

                    <!-- Profession Validation -->
                    <div v-if="!professionValidation.isValid" class="mt-2">
                        <div class="bg-red-100 dark:bg-red-950 border border-red-200 dark:border-red-800 text-red-800 dark:text-red-300 p-2 rounded text-sm">
                            <div class="flex items-center gap-2">
                                <i class="pi pi-times-circle"></i>
                                <span class="font-medium">{{ professionValidation.message }}</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Attack Element Selection -->
                <div>
                    <div class="font-semibold text-blue-800 dark:text-blue-300 mb-2">Elementy ataku:</div>
                    <MultiSelect v-model="selectedAttackElements" :options="visibleAttackElements"
                                 optionLabel="description" optionValue="name"
                                 placeholder="Wybierz elementy ataku"
                                 class="w-full"/>
                </div>

                <!-- Level Selection -->
                <div>
                    <div class="font-semibold text-blue-800 dark:text-blue-300 mb-2">Poziom:</div>
                    <InputNumber v-model="selectedLevel" showButtons buttonLayout="horizontal" :min="1" :max="1000"
                                 class="w-full" />
                </div>

                <!-- Legendary Bonus Selection -->
                <div>
                    <div class="font-semibold text-blue-800 dark:text-blue-300 mb-2">Bonusy legendarne:</div>
                    <div class="space-y-2">
                        <div v-for="(row, index) in legendaryBonusRows" :key="row.type" class="flex items-center gap-2">
                            <Dropdown :model-value="row.type" :options="legendaryBonusTypeOptions(row)" optionLabel="label"
                                      optionValue="value" class="flex-1 min-w-0"
                                      @update:model-value="changeLegendaryBonusType(row, $event)"/>
                            <InputNumber v-model="row.value" :min="0" :max="1000" inputClass="w-16" suffix="%"/>
                            <Button icon="pi pi-trash" severity="danger" text rounded size="small"
                                    aria-label="Usuń bonus" @click="removeLegendaryBonus(index)"/>
                        </div>
                        <p v-if="!legendaryBonusRows.length" class="text-sm text-muted-color m-0">Brak bonusu legendarnego.</p>
                        <Button icon="pi pi-plus" label="Dodaj bonus" size="small" outlined
                                :disabled="!canAddLegendaryBonus" @click="addLegendaryBonus"/>
                    </div>
                </div>
            </div>
        </div>

    </header>

    <!-- Loading State -->
    <div v-if="isLoading" class="flex justify-center items-center py-12">
        <ProgressSpinner />
        <span class="ml-3 text-muted-color">Ładowanie atrybutów...</span>
    </div>

    <!-- Attribute Editors -->
    <div v-else class="space-y-8">
        <!-- Regular Attribute Points -->
        <section>
            <h4 class="text-lg font-semibold mb-4 text-blue-600 dark:text-blue-300 border-b border-blue-200 dark:border-blue-800 pb-2 flex justify-between items-center">
                Punkty Atrybutów
                <Button @click="resetAttributePoints" icon="pi pi-refresh" severity="success" size="small" text
                        rounded class="h-8 ml-2" label="Resetuj" />
            </h4>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                <div
                    v-for="attr in visibleAttributePoints"
                    :key="attr.name"
                    :class="getAttributePointCardClass(attr.name)"
                >
                    <div class="flex-1 min-w-0">
                        <div class="font-medium text-sm text-color truncate">{{ attr.name }}</div>
                        <div class="text-xs text-muted-color mt-1">{{ attr.description }}</div>
                    </div>
                    <div class="flex items-center gap-3 ml-4">
                        <Button
                            @click="decrementAttribute(attr.name, false)"
                            icon="pi pi-minus"
                            severity="danger"
                            size="small"
                            text
                            rounded
                            class="w-8 h-8"
                        />
                        <div class="min-w-[2rem] text-center font-mono text-sm font-semibold">
                            {{ getAttributeValue(attr.name, false) }}
                        </div>
                        <Button
                            @click="incrementAttribute(attr.name, false)"
                            icon="pi pi-plus"
                            severity="success"
                            size="small"
                            text
                            rounded
                            class="w-8 h-8"
                        />
                    </div>
                </div>
            </div>
        </section>

        <!-- Manual Attribute Points -->
        <section>
            <h4 class="text-lg font-semibold mb-4 text-green-600 dark:text-green-300 border-b border-green-200 dark:border-green-800 pb-2">
                Manualne Punkty Atrybutów
            </h4>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                <div
                    v-for="attr in visibleManualAttributePoints"
                    :key="attr.name"
                    :class="getManualAttributeCardClass(attr.name)"
                >
                    <div class="mb-3">
                        <div class="font-medium text-sm text-color">{{ attr.name }}</div>
                        <div class="text-xs text-muted-color mt-1">{{ attr.description }}</div>
                    </div>
                    <InputNumber
                        :model-value="getAttributeValue(attr.name, true)"
                        @update:model-value="(value: number | null) => updateAttributeValue(attr.name, value || 0, true)"
                        @input="calculateScaleAttributes"
                        showButtons
                        buttonLayout="horizontal"
                        class="w-full"
                    />
                </div>
            </div>
        </section>

        <!-- Boolean Attributes -->
        <section>
            <h4 class="text-lg font-semibold mb-4 text-blue-600 dark:text-blue-300 border-b border-blue-200 dark:border-blue-800 pb-2 flex justify-between items-center">
                Atrybuty logiczne
            </h4>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                <div
                    v-for="attr in visibleBooleanAttributes"
                    :key="attr.key"
                    :class="getBooleanAttributeCardClass(attr.key)"
                    @click="updateBooleanAttribute(attr.key, !getBooleanAttributeValue(attr.key))"
                >
                    <div class="flex-1 min-w-0">
                        <div class="font-medium text-sm text-color truncate">{{ attr.label }}</div>
                    </div>
                    <div class="flex items-center gap-3 ml-4">
                        <Checkbox
                            :modelValue="getBooleanAttributeValue(attr.key)"
                            :binary="true"
                            class="mr-2"
                            style="pointer-events: none"
                        />
                    </div>
                </div>
            </div>
        </section>

        <!-- Additional Attributes -->
        <section>
            <h4 class="text-lg font-semibold mb-4 text-blue-600 dark:text-blue-300 border-b border-blue-200 dark:border-blue-800 pb-2 flex justify-between items-center">
                Dodatkowe Atrybuty
            </h4>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                <div
                    v-for="attr in visibleAdditionalAttributes"
                    :key="attr.key"
                    :class="getAdditionalAttributeCardClass(attr)"
                >
                    <div class="mb-3">
                        <div class="font-medium text-sm text-color">{{ attr.label }}</div>
                    </div>
                    <template v-if="attr.type === 'int'">
                        <InputNumber
                            :model-value="getAdditionalAttributeValueAsInt(attr.key)"
                            :min="attr.key === 'combatSelfHeal' ? 0 : undefined"
                            :max="attr.key === 'combatSelfHeal' ? 100 : undefined"
                            @update:model-value="(value: number | null) => updateAdditionalAttribute(attr.key, value || 0)"
                            showButtons
                            buttonLayout="horizontal"
                            class="w-full"
                        />
                    </template>
                    <template v-else-if="attr.type === 'decimal'">
                        <InputNumber
                            :model-value="getAdditionalAttributeValueAsDecimal(attr.key)"
                            @update:model-value="(value: number | null) => updateAdditionalAttribute(attr.key, value ?? 0)"
                            showButtons
                            buttonLayout="horizontal"
                            class="w-full"
                            :min="0"
                            :step="0.001"
                            :minFractionDigits="0"
                            :maxFractionDigits="3"
                            :useGrouping="false"
                        />
                    </template>
                    <template v-else-if="attr.type === 'string'">
                        <InputText
                            :model-value="getAdditionalAttributeValueAsString(attr.key)"
                            @update:model-value="(value: string) => updateAdditionalAttribute(attr.key, value)"
                            class="w-full"
                            :placeholder="attr.placeholder"
                        />
                    </template>
                    <template v-else-if="attr.type === 'text'">
                        <Textarea
                            :model-value="getAdditionalAttributeValueAsText(attr.key)"
                            @update:model-value="(value: string) => updateAdditionalAttribute(attr.key, value)"
                            class="w-full"
                            :placeholder="attr.placeholder"
                        />
                    </template>
                    <template v-else-if="attr.type === 'timestamp'">
                        <Calendar
                            :model-value="getAdditionalAttributeValueAsDate(attr.key)"
                            @update:model-value="(value: Date | null) => updateAdditionalAttribute(attr.key, value)"
                            class="w-full"
                            :showTime="attr.showTime"
                            :dateFormat="attr.dateFormat"
                        />
                    </template>
                    <template v-else-if="attr.type === 'multiselect'">
                        <MultiSelect
                            :model-value="getAdditionalAttributeValue(attr.key, attr.type)"
                            @update:model-value="(value: string[]) => updateAdditionalAttribute(attr.key, value)"
                            :options="attr.options"
                            optionLabel="label"
                            optionValue="value"
                            class="w-full"
                        />
                    </template>
                    <template v-else-if="attr.type === 'array'">
                        <div class="flex flex-wrap gap-2">
                            <InputNumber
                                v-for="(item, index) in getAdditionalAttributeValueAsArray(attr.key)"
                                :key="index"
                                :model-value="item"
                                @update:model-value="(value: number | null) => {
                                    const arrayValue = [...getAdditionalAttributeValueAsArray(attr.key)];
                                    arrayValue[index] = value;
                                    updateAdditionalAttribute(attr.key, arrayValue);
                                }"
                                showButtons
                                buttonLayout="horizontal"
                                class="w-full"
                                :min="getArrayConstraint(attr.key, index, 'min')"
                                :max="getArrayConstraint(attr.key, index, 'max')"
                                :placeholder="index === 0 ? 'Szansa % (1-99)' : 'Wartość'"
                            />
                        </div>
                    </template>
                </div>
            </div>
        </section>
    </div>
</template>

<style scoped>
/* Custom scrollbar for debug sections */
pre {
    scrollbar-width: thin;
    scrollbar-color: #cbd5e0 #f7fafc;
}

pre::-webkit-scrollbar {
    height: 6px;
    width: 6px;
}

pre::-webkit-scrollbar-track {
    background: #f7fafc;
    border-radius: 3px;
}

pre::-webkit-scrollbar-thumb {
    background: #cbd5e0;
    border-radius: 3px;
}

pre::-webkit-scrollbar-thumb:hover {
    background: #a0aec0;
}
</style>
