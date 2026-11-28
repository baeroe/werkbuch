/* Rules the automation settings need to know (spec 4.13): the days a nightly automation waits. */

/** The most days a nightly automation waits (`AutomationKey::MAX_DAYS`); the least is 1. */
export const MAX_DAYS = 3650;

/** A number of days as typed: a whole number from 1 to `MAX_DAYS`. Null for anything else. */
export function parseDays(text: string): number | null {
  const trimmed = text.trim();
  if (!/^\d{1,4}$/.test(trimmed)) return null;
  const days = Number(trimmed);
  return days >= 1 && days <= MAX_DAYS ? days : null;
}
