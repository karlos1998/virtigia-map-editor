export interface SafetyPoint { map_id: number; x: number; y: number }
export interface SafetyMap { id: number; name: string; width: number; height: number; collision: string; npcs: {id:number;name:string;category:string;type:number;x:number;y:number}[] }
export interface SafetyIssue {
    id: number; quest_id: number; dialog_id: number | null; code: string; certainty: string; severity: string;
    status: string; is_present: boolean; first_seen_at: string; last_seen_at: string;
    payload: { title: string; message: string; suggestion?: string; step_id?: number; node_id?: number; position?: SafetyPoint;
        before?: {items: Record<number,number>; position: SafetyPoint; profession:string; level:number};
        after?: {items: Record<number,number>; position: SafetyPoint};
        trace: Record<string,unknown>[]; routes: unknown[]; assumptions: string[];
        return_diagnostics?: {npc_id:number;name:string;target:SafetyPoint;entry:SafetyPoint|null;blocking_npcs:Record<number,string>;path_ignoring_npcs:{x:number;y:number}[];route:{status:string;path:{x:number;y:number}[]}}[];
    };
    history?: {from_status:string|null;to_status:string;note:string|null;user_id:number|null;created_at:string}[];
}
export interface SafetyReport {quest_id:number;checked_at:string;fresh:boolean;report:{status:string;complete:boolean;version:number;uncertainty:string[];metrics:Record<string,number>;maps?:Record<number,SafetyMap>;model?:unknown;limits?:unknown}}
export interface QuestSafety {available:boolean;state:unknown;reports:SafetyReport[];issues:SafetyIssue[];batches?:import('./QuestAuditBatch.resource').QuestAuditBatch[]}

export interface QuestSafetyBadge { available: boolean; open_issues: number; status: string | null; fresh: boolean }
