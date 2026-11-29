/*
 * The switchable automations of the organization (spec 4.13, WEBU-73/76: one switch each for every project). Neither
 * the daily jobs (auto-archive, auto-close) nor the clock run in the prototype; "assignee on start" and "close the
 * parent" take effect on every move of an item. Auto-close moves into the first Canceled status of each project's
 * workflow and leaves a project without one alone.
 */

import type { Automation } from '@/types';
import { requireOrgAdmin } from './access';
import { FieldErrors, paginate, read, write, type Page } from './client';

export type AutomationInput = Omit<Automation, 'id'> & { id?: string };

export function listAutomations(): Promise<Page<Automation>> {
  return read(({ db }) => paginate(db.automations));
}

/** Switches an automation on or off and sets its days (org admins). */
export function saveAutomation(input: AutomationInput): Promise<Automation> {
  return write(({ db, me }) => {
    requireOrgAdmin(me, 'Automatisierungen ändern nur Org-Admins.');
    const errors = new FieldErrors();
    const daily = input.key === 'auto_archive' || input.key === 'auto_close';
    if (daily && !(Number.isInteger(input.settings.days) && (input.settings.days ?? 0) >= 1 && (input.settings.days ?? 0) <= 3650)) {
      errors.add('settings.days', 'Die Tage sind eine ganze Zahl von 1 bis 3650.');
    }
    errors.throwIfAny();

    const existing = db.automations.find((automation) => automation.key === input.key);
    const automation: Automation = { id: existing?.id ?? `au_${input.key}`, key: input.key, enabled: input.enabled, settings: daily ? { days: input.settings.days } : {} };
    if (existing) db.automations[db.automations.indexOf(existing)] = automation;
    else db.automations.push(automation);
    return automation;
  });
}
