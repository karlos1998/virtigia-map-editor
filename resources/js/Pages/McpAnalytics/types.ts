export type Summary = { calls: number; users: number; errors: number; avg_ms: number; bytes: number; operations: number };
export type Breakdown = { calls: number; errors: number; avg_ms: number; bytes: number; operations: number };
export type Analytics = {
    filters: { days: number; world: string; user_id: number | null; tool: string | null; from: string; to: string };
    summary: Summary;
    previous: Summary;
    recorded_since: string | null;
    daily: { date: string; calls: number; errors: number; operations: number }[];
    users: (Breakdown & { user_id: number; name: string })[];
    tools: (Breakdown & { tool: string })[];
    categories: { category: string; calls: number }[];
    complexity: { level: string; calls: number }[];
    change_sets: Record<string, number>;
    recent_change_sets: { id: string; title: string; status: string; user: { name: string } | null }[];
    recent_calls: {
        id: number;
        tool: string;
        world: string | null;
        succeeded: boolean;
        duration_ms: number;
        argument_bytes: number;
        input_fields: number;
        operation_count: number;
        targets: Record<string, number[]> | null;
        change_set_id: string | null;
        user: { name: string } | null;
        created_at: string;
    }[];
};

export type Overview = Pick<Analytics, 'filters' | 'summary' | 'previous' | 'recorded_since' | 'change_sets'>;
