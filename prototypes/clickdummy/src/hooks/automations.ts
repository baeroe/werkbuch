import { useQuery } from '@tanstack/react-query';
import { listAutomations, saveAutomation } from '@/api/automations';
import { qk } from './keys';
import { useApiMutation } from './mutation';

/** The automations of the organization (WEBU-73). */
export function useAutomations() {
  return useQuery({ queryKey: qk.automations.list(), queryFn: () => listAutomations() });
}

export function useSaveAutomation() {
  return useApiMutation(saveAutomation, [qk.automations.all]);
}
