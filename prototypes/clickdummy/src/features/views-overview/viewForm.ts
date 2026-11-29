/*
 * What the overview and the dialog "Neue View" know about the make-up of a view (spec 4.11): the icons a view can get
 * and the display a new view starts with. A view has no layout of its own (WEBU-68): each list remembers the one it was
 * last shown in.
 */

import type { ViewInput } from '@/api/views';
import type { GroupBy } from '@/types';

const GROUPS: Record<Exclude<GroupBy, 'none'>, string> = {
  state: 'Status',
  category: 'Kategorie',
  assignee: 'Assignee',
  priority: 'Priorität',
  type: 'Typ',
  label: 'Label',
  project: 'Projekt',
  parent: 'Eltern-Item',
};

/** "nach Projekt gruppiert", or "nicht gruppiert". */
export const groupingText = (groupBy: GroupBy): string => (groupBy === 'none' ? 'nicht gruppiert' : `nach ${GROUPS[groupBy]} gruppiert`);

/** The icons the dialog offers (Lucide names, see `VIEW_ICONS`), with the name a person reads. */
export const ICON_OPTIONS: { value: string; label: string }[] = [
  { value: 'layers', label: 'Ebenen' },
  { value: 'list-todo', label: 'Aufgabenliste' },
  { value: 'square-check', label: 'Haken' },
  { value: 'bug', label: 'Käfer' },
  { value: 'zap', label: 'Blitz' },
  { value: 'calendar-clock', label: 'Kalender' },
  { value: 'route', label: 'Route' },
  { value: 'building-2', label: 'Gebäude' },
  { value: 'user-round-check', label: 'Person' },
  { value: 'octagon-alert', label: 'Warnung' },
  { value: 'eye', label: 'Auge' },
  { value: 'flag', label: 'Flagge' },
  { value: 'rocket', label: 'Rakete' },
  { value: 'target', label: 'Ziel' },
];

/** The fields every list shows by default; a timeline needs only the title. */
const FIELDS = ['key', 'title', 'state', 'assignee', 'priority', 'due_date'];

/** A new view shows all items by status in the manual order. */
export function newView(name: string, icon: string): ViewInput {
  return {
    name,
    icon,
    filter: { version: 1, conditions: [] },
    display: {
      layout: 'list',
      group_by: 'state',
      sort: { field: 'rank', direction: 'asc' },
      fields: [...FIELDS],
      show_sub_items: true,
    },
  };
}
