export interface QuestAuditBatch {
    id:string;world:string;kind:string;status:string;error:string|null;snapshot_id:string|null;done:number;total:number;failed:number;
    snapshot?:QuestAuditBatch|null;
    tasks:{id:number;task_key:string;kind:string;status:string;cursor:{rows?:number;page?:number;processed_states?:number;queued_states?:number};attempts:number;error:string|null;context?:Record<string, unknown>}[];tasks_hidden?:number;
}
