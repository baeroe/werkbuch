import { addRelation, removeRelation } from '@/api/relations';
import { useScopedMutation } from './mutation';

/** Variables: `{ source_id, type_id, target_id }`: the source "blockiert" the target. Both ends change and get an entry in their history. */
export function useAddRelation() {
  return useScopedMutation(({ source_id, type_id, target_id }: { source_id: string; type_id: string; target_id: string }) => addRelation(source_id, type_id, target_id));
}

/** Variable: the relation id. */
export function useRemoveRelation() {
  return useScopedMutation(removeRelation);
}
