import { afterEach, describe, expect, it, vi } from 'vitest';
import { useUiStore } from '@/store/ui';
import { createReturnFocus, focusBackTo, focusOriginNow, whenRendered } from './focusOrigin';

/** A button on the page, focused. */
function focused(name: string): HTMLButtonElement {
  const button = document.createElement('button');
  button.textContent = name;
  document.body.append(button);
  button.focus();
  return button;
}

afterEach(() => {
  document.body.replaceChildren();
  useUiStore.setState(useUiStore.getInitialState());
});

describe('focusOrigin', () => {
  it('names the focused element, or the one before the palette while the palette is open', () => {
    const trigger = focused('Liste');
    expect(focusOriginNow()).toBe(trigger);

    useUiStore.getState().openPalette();
    focused('Palette');
    expect(focusOriginNow()).toBe(trigger);
  });

  it('gives the focus back to the origin while it is on the page, else to the focus origin, else to main', () => {
    const main = document.createElement('main');
    main.id = 'main';
    document.body.append(main);
    const trigger = focused('Liste');
    expect(focusBackTo(trigger)).toBe(trigger);
    expect(focusBackTo(document.body)).toBe(main);

    trigger.remove();
    expect(focusBackTo(trigger)).toBe(main);
    const heading = document.createElement('h1');
    heading.setAttribute('data-focus-origin', '');
    document.body.append(heading);
    expect(focusBackTo(null)).toBe(heading);
  });

  it('takes the origin of the create dialog when it is asked for, before the palette when it came from there', () => {
    const trigger = focused('Liste');
    useUiStore.getState().openPalette();
    const field = focused('Palette');
    // "Neues Item" runs while the palette is open, which closes after it
    useUiStore.getState().openCreate();
    useUiStore.getState().setPaletteOpen(false);
    field.remove();
    expect(createReturnFocus.current).toBe(trigger);

    useUiStore.getState().closeCreate();
    const button = focused('Neues Item');
    useUiStore.getState().openCreate();
    expect(createReturnFocus.current).toBe(button);
  });
});

describe('whenRendered', () => {
  const frames = () => {
    const queue: FrameRequestCallback[] = [];
    vi.spyOn(window, 'requestAnimationFrame').mockImplementation((callback) => queue.push(callback));
    return () => queue.shift()?.(0);
  };

  afterEach(() => vi.restoreAllMocks());

  it('hands over the element once it is there, looking once a frame, and names the last look', () => {
    const next = frames();
    const looks: boolean[] = [];
    const take = vi.fn();
    const element = document.createElement('button');
    whenRendered((last) => (looks.push(last), looks.length === 3 ? element : null), take, () => true);
    expect(looks).toEqual([]);
    next();
    next();
    next();
    expect(take).toHaveBeenCalledWith(element);
    expect(looks).toEqual([false, false, false]);
  });

  it('gives up after twelve more frames, the last look told so, and stops once it no longer holds', () => {
    const next = frames();
    const looks: boolean[] = [];
    whenRendered((last) => (looks.push(last), null), vi.fn(), () => true);
    for (let frame = 0; frame < 20; frame++) next();
    expect(looks).toHaveLength(13);
    expect(looks.at(-1)).toBe(true);

    let still = true;
    const find = vi.fn(() => null);
    whenRendered(find, vi.fn(), () => still);
    next();
    still = false;
    next();
    expect(find).toHaveBeenCalledTimes(1);
  });
});
