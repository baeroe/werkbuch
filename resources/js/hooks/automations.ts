/*
 * The automations of the organisation (`@/api/automations`): always five, one per key, for every project. Switching one
 * waits for the server and makes the automations stale. Each call carries the mutation key of its key
 * (`qk.automations.save(key)`), so a screen can hold one key's control while its call runs (one at a time per key) and
 * leave the others alone.
 */

import { useQuery } from '@tanstack/react-query';
import { listAutomations, saveAutomation } from '@/api/automations';
import type { AutomationKey, AutomationSettings } from '@/types';
import { qk } from './keys';
import { useApiMutation } from './mutation';

export function useAutomations() {
  return useQuery({ queryKey: qk.automations.list(), queryFn: listAutomations });
}

/** Variables: `{ enabled, settings }` of the automation `key`. */
export function useSaveAutomation(key: AutomationKey) {
  return useApiMutation(
    (input: { enabled: boolean; settings: AutomationSettings }) => saveAutomation({ key, ...input }),
    [qk.automations.all],
    { mutationKey: qk.automations.save(key) },
  );
}
