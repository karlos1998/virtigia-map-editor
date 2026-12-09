export interface IntegrityResource {
    kind: string;
    item_id: number | null;
    quantity: number;
}

export interface IntegrityIssue {
    fingerprint: string;
    title: string;
    message: string;
    suggestion: string;
    node_id: number;
    option_id: number | null;
    edge_id: number | null;
    target_node_id: number | null;
    option_label: string;
    source_text: string | null;
    target_text: string | null;
    consumed: IntegrityResource[];
    later_requirements: IntegrityResource[];
    checked_before_payment: IntegrityResource[];
    path_edge_ids: number[];
}

export interface DialogIntegrity {
    available: boolean;
    scope: string;
    item_names?: Record<number, string>;
    reports: { dialog_id: number; name: string; version: number; complete: boolean; checked_at: string; issues: IntegrityIssue[] }[];
}
