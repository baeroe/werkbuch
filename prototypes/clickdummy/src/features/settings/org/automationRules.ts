/* The days of Auto-Archive and Auto-Close as typed (spec 4.13): a whole number from 1 to 3650 as the app takes them. */

export const MAX_DAYS = 3650;

/** A number of days as typed: a whole number from 1 to `MAX_DAYS`. Null for anything else. */
export function parseDays(text: string): number | null {
  const trimmed = text.trim();
  if (!/^\d+$/.test(trimmed)) return null;
  const days = Number(trimmed);
  return days >= 1 && days <= MAX_DAYS ? days : null;
}
