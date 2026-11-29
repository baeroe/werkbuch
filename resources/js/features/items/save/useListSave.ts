/*
 * Saving what a list shows (spec 4.11): `save()` replaces the open view with it (`PUT`, the creator and org admins),
 * `saveAs(name, icon)` makes a new view of the team from it. What goes to the server is what the list asks for:
 * unfinished conditions of the filter bar stay out, a field or sort on a property that is gone is dropped (P2, the
 * server would refuse it). A built-in list hands over its scope (`scopeConditions`: the project, "mir zugewiesen",
 * "von mir erstellt", "beobachtet"), so the new view shows the same items (P28). The screen says what happened.
 *
 * A condition on a field that is gone (a deleted property) stays in the filter: dropped, it would mean "every item"
 * instead of "none". The server refuses it (422), so nothing is sent: `blocked` says why and how to get on (the × of
 * the chip "Unbekanntes Feld"). Whether a property is gone is known once the properties are loaded.
 */

import type { ViewState } from '@/domain/viewState';
import { useProperties } from '@/hooks/properties';
import { useCurrentUser } from '@/hooks/users';
import { useSaveView } from '@/hooks/views';
import { t } from '@/lib/i18n';
import type { Condition, Filter, View } from '@/types';
import { savableDisplay } from '../display/options';
import { fieldDef, isComplete, PROPERTY_PREFIX } from '../filter/fieldOps';
import { layoutKey, writeLayout } from '../layoutMemory';

export interface ListSave {
  /** The view (a view list only) with what the list shows; answers the saved view. */
  save(): Promise<View>;
  saving: boolean;
  /** A new view of what the list shows, its scope included; answers it. */
  saveAs(name: string, icon: string): Promise<View>;
  creating: boolean;
  /** Why neither may be sent (a condition on a field that is gone, properties still loading), or null. */
  blocked: string | null;
}

export function useListSave({ view, state, scope }: { view?: View; state: ViewState; scope: Condition[] }): ListSave {
  const loaded = useProperties();
  const me = useCurrentUser();
  const properties = loaded.data?.items;
  const update = useSaveView();
  const create = useSaveView();

  const conditions = state.filter.conditions.filter(isComplete);
  const display = savableDisplay(state.display, properties);
  const gone = conditions.some((condition) => (properties !== undefined || !condition.field.startsWith(PROPERTY_PREFIX)) && fieldDef(condition.field, properties ?? []) === null);

  // a sort or field on a property is kept or dropped by what the properties say: until they are there, nothing is sent (T17-M8)
  const waiting = loaded.isPending && (state.display.sort.field.startsWith(PROPERTY_PREFIX) || state.display.fields.some((field) => field.startsWith(PROPERTY_PREFIX)));

  return {
    // only a view list offers "Speichern"
    save: () => update.mutateAsync({ id: view!.id, name: view!.name, icon: view!.icon, filter: { version: 1, conditions }, display }),
    saving: update.isPending,
    saveAs: (name, icon) => {
      const filter: Filter = { version: 1, conditions: [...scope, ...conditions] };
      // the layout is the list's own (A798), not saved with the view: the new view starts as the list shown
      return create.mutateAsync({ name, icon, filter, display }).then((saved) => {
        if (me) writeLayout(layoutKey(me.id, `view:${saved.id}`), state.display.layout);
        return saved;
      });
    },
    creating: create.isPending,
    blocked: gone ? t('items.save.field_gone') : waiting ? t('items.save.properties_loading') : null,
  };
}
