/*
 * The layouts that scroll in a box of their own (board, table, timeline) fill the window below where they start: the page
 * is no higher than the window, and only the layout scrolls (WEBU-106, WEBU-154). `FILL_WINDOW` on the outer box of a
 * layout takes back the bottom padding of `main` (Shell, `--main-pb`) but 1rem; `fillHeight` is the height of a box that
 * starts at `top` (in the document, `useDocumentTop`) and ends 1rem above the bottom of the window, at least `least`.
 * Where `least` holds, the window is too low for the layout and the page scrolls.
 */
export const FILL_WINDOW = 'mb-[calc(1rem-var(--main-pb))]';

export const fillHeight = (top: number, least: string): string => `max(${least}, calc(100dvh - ${top}px - 1rem))`;
