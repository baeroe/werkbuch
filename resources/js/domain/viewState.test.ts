import { describe, expect, it } from 'vitest';
import type { Display, Filter, View } from '@/types';
import { applyViewState, decodeViewState, encodeViewState, hasUnsavedChanges, OPEN_CATEGORIES, presetState, scopeConditions, viewStateOf } from './viewState';

const filter: Filter = {
  version: 1,
  conditions: [
    { field: 'state_category', op: 'in', value: ['unstarted', 'started'] },
    { field: 'assignee', op: 'is', value: 'me' },
    { field: 'due_date', op: 'before', value: { relative: '+7d' } },
    { field: 'property:effort', op: 'between', value: [1.5, 8] },
    { field: 'blocked', op: 'is', value: true },
    { field: 'title', op: 'contains', value: 'Formular & Mail = „doppelt“' },
    { field: 'due_date', op: 'overdue' },
  ],
};

const display: Display = {
  layout: 'table',
  group_by: 'assignee',
  sort: { field: 'property:effort', direction: 'desc' },
  fields: ['key', 'title', 'state', 'property:customer'],
  show_sub_items: false,
};

const nordlicht: View = {
  id: 'v_nordlicht',
  name: 'Studio Nordlicht',
  icon: 'building-2',
  filter: { version: 1, conditions: [{ field: 'property:customer', op: 'is', value: 'opt_nordlicht' }] },
  display: { group_by: 'none', sort: { field: 'key', direction: 'asc' }, fields: ['key', 'title', 'state'], show_sub_items: true },
  created_by: 'u_theo',
  created_at: '2026-10-01T09:15:00.000Z',
  updated_at: '2026-10-01T09:15:00.000Z',
};

describe('the view state in the URL', () => {
  it('encode/decode round-trips filter and display', () => {
    const search = encodeViewState({ filter, display });
    // the layout is the list's own, remembered and never written (WEBU-68)
    const { layout: _layout, ...written } = display;
    expect(decodeViewState(search)).toEqual({ filter, display: written });
    // location.search starts with "?"
    expect(decodeViewState(`?${search}`)).toEqual({ filter, display: written });
  });

  it('keeps the layout readable as ?layout=board, as shared links write it, but never writes it (WEBU-68)', () => {
    expect(decodeViewState('?layout=board')).toEqual({ display: { layout: 'board' } });
    expect(new URLSearchParams(encodeViewState({ display: { layout: 'board' } })).get('layout')).toBeNull();
  });

  it('writes only what differs from the base, and nothing when nothing does', () => {
    const base = viewStateOf(nordlicht);
    expect(encodeViewState(base, base)).toBe('');

    expect(encodeViewState({ filter: base.filter, display: { ...base.display, layout: 'board' } }, base)).toBe('');
    const search = new URLSearchParams(encodeViewState({ filter: base.filter, display: { ...base.display, group_by: 'priority' } }, base));
    expect([...search.keys()]).toEqual(['group']);

    const emptied = new URLSearchParams(encodeViewState({ filter: { version: 1, conditions: [] }, display: base.display }, base));
    expect(emptied.get('filter')).toBe('[]');
    expect(applyViewState(base, decodeViewState(emptied.toString())).filter.conditions).toEqual([]);
  });

  it('writes hide_empty as ?empty=0, reads it back and counts a missing one as false (WEBU-79)', () => {
    const base = viewStateOf(nordlicht);
    const hiding = { filter: base.filter, display: { ...base.display, hide_empty: true } };
    expect(encodeViewState(hiding, base)).toBe('empty=0');
    expect(decodeViewState('?empty=0')).toEqual({ display: { hide_empty: true } });
    expect(decodeViewState('?empty=1')).toEqual({ display: { hide_empty: false } });
    expect(decodeViewState('?empty=maybe')).toEqual({});
    expect(hasUnsavedChanges(base, hiding)).toBe(true);
    expect(hasUnsavedChanges(base, { filter: base.filter, display: { ...base.display, hide_empty: false } })).toBe(false);
    expect(encodeViewState({ filter: base.filter, display: { ...base.display, hide_empty: false } }, base)).toBe('');
    expect(encodeViewState({ display: { hide_empty: false } }, applyViewState(base, { display: { hide_empty: true } }))).toBe('empty=1');
  });

  it('writes show_deferred as ?deferred=1, reads it back and counts a missing one as false (WEBU-141)', () => {
    const base = viewStateOf(nordlicht);
    const showing = { filter: base.filter, display: { ...base.display, show_deferred: true } };
    expect(encodeViewState(showing, base)).toBe('deferred=1');
    expect(decodeViewState('?deferred=1')).toEqual({ display: { show_deferred: true } });
    expect(decodeViewState('?deferred=0')).toEqual({ display: { show_deferred: false } });
    expect(decodeViewState('?deferred=yes')).toEqual({});
    expect(hasUnsavedChanges(base, showing)).toBe(true);
    expect(hasUnsavedChanges(base, { filter: base.filter, display: { ...base.display, show_deferred: false } })).toBe(false);
    expect(encodeViewState({ display: { show_deferred: false } }, applyViewState(base, { display: { show_deferred: true } }))).toBe('deferred=0');
  });

  it('writes hide_blocked as ?blocked=0, reads it back and counts a missing one as false (WEBU-196)', () => {
    const base = viewStateOf(nordlicht);
    const hiding = { filter: base.filter, display: { ...base.display, hide_blocked: true } };
    expect(encodeViewState(hiding, base)).toBe('blocked=0');
    expect(decodeViewState('?blocked=0')).toEqual({ display: { hide_blocked: true } });
    expect(decodeViewState('?blocked=1')).toEqual({ display: { hide_blocked: false } });
    expect(decodeViewState('?blocked=yes')).toEqual({});
    expect(hasUnsavedChanges(base, hiding)).toBe(true);
    expect(hasUnsavedChanges(base, { filter: base.filter, display: { ...base.display, hide_blocked: false } })).toBe(false);
    expect(encodeViewState({ display: { hide_blocked: false } }, applyViewState(base, { display: { hide_blocked: true } }))).toBe('blocked=1');
  });

  it('writes the hidden columns as ?hidden=, also none, and reads them back (WEBU-140)', () => {
    const base = viewStateOf({ ...nordlicht, display: { ...nordlicht.display, group_by: 'state', hidden_groups: ['s_backlog'] } });
    const more = { filter: base.filter, display: { ...base.display, hidden_groups: ['s_backlog', 's_done'] } };
    expect(encodeViewState(more, base)).toBe('hidden=s_backlog%2Cs_done');
    expect(applyViewState(base, decodeViewState(encodeViewState(more, base))).display.hidden_groups).toEqual(['s_backlog', 's_done']);
    expect(hasUnsavedChanges(base, more)).toBe(true);
    // the order changes nothing
    expect(hasUnsavedChanges(base, { filter: base.filter, display: { ...base.display, hidden_groups: ['s_backlog', 's_backlog'] } })).toBe(false);

    // a view that hides columns shows them all through the address
    const none = { filter: base.filter, display: { ...base.display, hidden_groups: [] } };
    expect(encodeViewState(none, base)).toBe('hidden=');
    expect(decodeViewState('?hidden=')).toEqual({ display: { hidden_groups: [] } });
    expect(applyViewState(base, decodeViewState('?hidden=')).display.hidden_groups).toEqual([]);
    expect(hasUnsavedChanges(base, none)).toBe(true);

    // none and missing are the same; empty and too long keys and doubles fall out
    expect(hasUnsavedChanges(viewStateOf(nordlicht), { ...viewStateOf(nordlicht), display: { ...viewStateOf(nordlicht).display, hidden_groups: [] } })).toBe(false);
    expect(decodeViewState(`?hidden=a,,a,${'k'.repeat(65)},none`)).toEqual({ display: { hidden_groups: ['a', 'none'] } });
  });

  it('hides no column of another grouping than the base unless the address names some (WEBU-140)', () => {
    const base = viewStateOf({ ...nordlicht, display: { ...nordlicht.display, group_by: 'state', hidden_groups: ['s_backlog'] } });
    expect(applyViewState(base, decodeViewState('?group=priority')).display.hidden_groups).toEqual([]);
    expect(applyViewState(base, decodeViewState('?group=priority&hidden=urgent')).display.hidden_groups).toEqual(['urgent']);
    expect(applyViewState(base, decodeViewState('?group=state')).display.hidden_groups).toEqual(['s_backlog']);
    expect(applyViewState(base, decodeViewState('?sort=key:desc')).display.hidden_groups).toEqual(['s_backlog']);
  });

  it('leaves out what it cannot read instead of failing', () => {
    expect(decodeViewState('?filter=%7Bnot-json&layout=cube&group=colour&sort=&sub=maybe')).toEqual({});
    expect(decodeViewState('?filter=[{"field":"priority","op":"unknown"},{"field":"priority","op":"in","value":["urgent"]},42]')).toEqual({
      filter: { version: 1, conditions: [{ field: 'priority', op: 'in', value: ['urgent'] }] },
    });
    expect(decodeViewState('?fields=&sort=due_date')).toEqual({ display: { fields: [], sort: { field: 'due_date', direction: 'asc' } } });
  });
});

describe('unsaved changes', () => {
  it('a view with changed filter reports unsaved changes', () => {
    const saved = viewStateOf(nordlicht);
    expect(hasUnsavedChanges(saved, saved)).toBe(false);

    const changed = { ...saved, filter: { version: 1 as const, conditions: [...saved.filter.conditions, { field: 'priority', op: 'in' as const, value: ['urgent'] }] } };
    expect(hasUnsavedChanges(saved, changed)).toBe(true);

    // the same way through the URL, as the screen reads it back
    const shown = applyViewState(saved, decodeViewState(encodeViewState(changed, saved)));
    expect(hasUnsavedChanges(saved, shown)).toBe(true);
    expect(hasUnsavedChanges(saved, applyViewState(saved, decodeViewState('')))).toBe(false);
  });

  it('a changed display is an unsaved change as well', () => {
    const saved = viewStateOf(nordlicht);
    expect(hasUnsavedChanges(saved, { ...saved, display: { ...saved.display, group_by: 'priority' } })).toBe(true);
    // the layout is no part of a view (WEBU-68)
    expect(hasUnsavedChanges(saved, { ...saved, display: { ...saved.display, layout: 'board' } })).toBe(false);
    expect(hasUnsavedChanges(saved, { ...saved, display: { ...saved.display, fields: ['title', 'key', 'state'] } })).toBe(true);
  });

  it('the same conditions in another order or spelling are no change', () => {
    const saved = viewStateOf(nordlicht);
    const respelled = {
      ...saved,
      filter: { version: 1 as const, conditions: [{ field: 'property:customer', op: 'in' as const, value: ['opt_nordlicht'] }] },
    };
    expect(hasUnsavedChanges(saved, respelled)).toBe(false);

    const a = { ...saved, filter: { version: 1 as const, conditions: [...filter.conditions] } };
    const b = { ...saved, filter: { version: 1 as const, conditions: [...filter.conditions].reverse().map((condition) => (condition.field === 'state_category' ? { ...condition, value: ['started', 'unstarted'] } : condition)) } };
    expect(hasUnsavedChanges(a, b)).toBe(false);
  });

  it('a view does not change by being shown: the base of a view is its saved state', () => {
    const base = viewStateOf(nordlicht);
    expect(base.filter).toEqual(nordlicht.filter);
    expect(base.display).toEqual({ ...nordlicht.display, layout: 'list' });
    // a copy: changing what is shown never touches the cached view
    expect(base.filter).not.toBe(nordlicht.filter);
  });
});

describe('the built-in lists', () => {
  it('"Meine Items" starts with the open items and the project list with no condition', () => {
    expect(presetState('my').filter.conditions).toEqual([{ field: 'state_category', op: 'in', value: ['backlog', 'unstarted', 'started'] }]);
    expect(presetState('project').filter.conditions).toEqual([]);
    expect(presetState('project').display.layout).toBe('list');
  });

  it('"Created" and "Subscribed" start without a condition and sort by what matters there', () => {
    expect(presetState('created')).toMatchObject({ filter: { conditions: [] }, display: { group_by: 'category', sort: { field: 'created_at', direction: 'desc' } } });
    expect(presetState('subscribed')).toMatchObject({ filter: { conditions: [] }, display: { sort: { field: 'updated_at', direction: 'desc' } } });
    expect(presetState('my').display.fields).not.toContain('assignee');
    expect(OPEN_CATEGORIES).toEqual(['backlog', 'unstarted', 'started']);
  });
});

describe('the scope of the built-in lists', () => {
  it('holds the project of the project list, and nothing without one', () => {
    expect(scopeConditions('project', 'p_web')).toEqual([{ field: 'project', op: 'is', value: 'p_web' }]);
    expect(scopeConditions('project')).toEqual([]);
  });

  it('holds "assigned to me", "created by me" and "subscribed"', () => {
    expect(scopeConditions('my')).toEqual([{ field: 'assignee', op: 'is', value: 'me' }]);
    expect(scopeConditions('created')).toEqual([{ field: 'created_by', op: 'is', value: 'me' }]);
    expect(scopeConditions('subscribed')).toEqual([{ field: 'subscribed', op: 'is', value: true }]);
  });

  it('holds nothing for a saved view', () => {
    expect(scopeConditions('view', 'p_web')).toEqual([]);
  });
});
