/*
 * Copying text the page shows. `navigator.clipboard.writeText` rejects when the page is not focused or the browser says
 * no, and is missing without a secure context: then the text is selected, so the copy shortcut can take it.
 */

/** Selects everything in an element, or the value of an input or a textarea. */
function selectAll(target: HTMLElement): void {
  if (target instanceof HTMLInputElement || target instanceof HTMLTextAreaElement) {
    target.focus();
    target.select();
    return;
  }
  const selection = window.getSelection();
  if (!selection) return;
  selection.removeAllRanges();
  const range = document.createRange();
  range.selectNodeContents(target);
  selection.addRange(range);
}

/** Writes `text` to the clipboard; when that fails, selects the content of `target` and says `selected`. */
export async function copyOrSelect(text: string, target: HTMLElement | null): Promise<'copied' | 'selected'> {
  try {
    if (!navigator.clipboard) throw new Error('no clipboard');
    await navigator.clipboard.writeText(text);
    return 'copied';
  } catch {
    if (target) selectAll(target);
    return 'selected';
  }
}
