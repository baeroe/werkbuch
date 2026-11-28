/*
 * The five switchable automations of the organisation (spec 4.13, A346, WEBU-73): they hold for every project. The list
 * always holds five, one per key; a key nobody saved yet has no id (`Automation.id` is `null`), so an automation is
 * identified by its key. `saveAutomation` puts to the key and sends `enabled` and `settings` only.
 */

import type { Automation, AutomationKey, AutomationSettings } from '@/types';
import type { Page } from './client';
import { get, one, put } from './http';

export interface AutomationInput {
  key: AutomationKey;
  enabled: boolean;
  settings: AutomationSettings;
}

/** The five of the organisation; the answer is a plain list without paging, so it is one `Page` of exactly what came. */
export async function listAutomations(): Promise<Page<Automation>> {
  const { data } = await get<{ data: Automation[] }>('/automations');
  return { items: data, next_cursor: null, total: data.length };
}

export function saveAutomation({ key, ...input }: AutomationInput): Promise<Automation> {
  return one(put<{ data: Automation }>(`/automations/${key}`, input));
}
