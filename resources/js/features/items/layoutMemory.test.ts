import { act, renderHook } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { drafts } from '@/lib/drafts';
import type { Display } from '@/types';
import { displayKey, layoutKey, readDisplay, readLayout, useRememberedDisplay, useRememberedLayout, writeDisplay, writeLayout } from './layoutMemory';

afterEach(() => {
  vi.restoreAllMocks();
  drafts.clear();
});

describe('the remembered layout of a list (WEBU-68)', () => {
  it('keeps a layout per person and list in the storage', () => {
    const key = layoutKey('u_lene', 'project:p_web');
    expect(key).toBe('werkbuch.layout.u_lene.project:p_web');
    expect(readLayout(key)).toBeNull();

    writeLayout(key, 'board');
    expect(readLayout(key)).toBe('board');
    expect(window.localStorage.getItem(key)).toBe('board');
    expect(readLayout(layoutKey('u_mara', 'project:p_web'))).toBeNull();
  });

  it('reads nothing it does not know as a layout', () => {
    window.localStorage.setItem(layoutKey('u_lene', 'my'), 'gallery');
    expect(readLayout(layoutKey('u_lene', 'my'))).toBeNull();
  });

  it('keeps the layout for the visit when the storage fails, and forgets it with the person', () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => {
      throw new Error('denied');
    });
    vi.spyOn(Storage.prototype, 'setItem').mockImplementation(() => {
      throw new Error('quota');
    });
    const key = layoutKey('u_lene', 'created');
    writeLayout(key, 'table');
    expect(readLayout(key)).toBe('table');

    drafts.clear();
    expect(readLayout(key)).toBeNull();
  });

  it('tells a list when its layout changes; a list without a key reads none', () => {
    const key = layoutKey('u_lene', 'subscribed');
    const { result } = renderHook(() => useRememberedLayout(key));
    expect(result.current).toBeNull();
    act(() => writeLayout(key, 'timeline'));
    expect(result.current).toBe('timeline');
    // the same again tells nobody
    act(() => writeLayout(key, 'timeline'));
    expect(result.current).toBe('timeline');
    expect(renderHook(() => useRememberedLayout(null)).result.current).toBeNull();
  });
});

describe('the remembered display of a list (WEBU-92)', () => {
  const shown: Display = { layout: 'board', group_by: 'priority', sort: { field: 'due_date', direction: 'desc' }, fields: ['key', 'state'], show_sub_items: false, hide_empty: true, hidden_groups: ['urgent', 'none'] };

  it('keeps the display but the layout per person and list, in the form of the address', () => {
    const key = displayKey('u_lene', 'project:p_web');
    expect(key).toBe('werkbuch.display.u_lene.project:p_web');
    expect(readDisplay(key)).toBeNull();

    writeDisplay(key, shown);
    expect(window.localStorage.getItem(key)).toBe('group=priority&sort=due_date%3Adesc&fields=key%2Cstate&sub=0&empty=0&hidden=urgent%2Cnone');
    const { layout: _layout, ...rest } = shown;
    expect(readDisplay(key)).toEqual(rest);
    expect(readDisplay(displayKey('u_mara', 'project:p_web'))).toBeNull();
  });

  it('leaves out what it cannot read', () => {
    window.localStorage.setItem(displayKey('u_lene', 'my'), 'group=nonsense&sub=1');
    expect(readDisplay(displayKey('u_lene', 'my'))).toEqual({ show_sub_items: true });
  });

  it('tells a list when its display changes, and forgets it with the person', () => {
    const key = displayKey('u_lene', 'created');
    const { result } = renderHook(() => useRememberedDisplay(key));
    expect(result.current).toBeNull();
    act(() => writeDisplay(key, shown));
    expect(result.current).toMatchObject({ group_by: 'priority', hide_empty: true });
    // the module store forgets; what is stored belongs to the person of its key
    window.localStorage.clear();
    act(() => drafts.clear());
    expect(result.current).toBeNull();
    expect(renderHook(() => useRememberedDisplay(null)).result.current).toBeNull();
  });
});
