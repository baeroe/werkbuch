/*
 * The picker every field editor is built from: a trigger that shows the value, and a list on strong tracing paper with
 * a search field on top (Base UI Combobox with the input inside the popup). Typing filters (or, with `onQueryChange`,
 * asks the server, which narrows the list itself), the arrows move, Enter chooses, Escape closes and gives the focus
 * back to the trigger.
 *
 * Looks of the trigger:
 * - `field`: a value in the fields of the detail panel (moodboard), a ghost button
 * - `chip`: inline in a list row
 * - `avatar`: the assignee of a row, only the avatar
 * - `bare`: no frame of its own, for content that brings its own chips (the labels of a row)
 * - `form`: a field of a dialog, with the writing line and a chevron
 * Without the right to change the item the trigger is read-only: still focusable, at full contrast, and its tooltip
 * says why (`disabledReason`).
 */

import { Combobox } from '@base-ui/react/combobox';
import { Check, ChevronDown, LoaderCircle, RotateCw, Search } from 'lucide-react';
import { useEffectEvent, useId, useLayoutEffect, useRef, useState, type ReactElement, type ReactNode, type Ref } from 'react';
import { Button } from '@/components/ui/Button';
import { cx } from '@/components/ui/cx';
import { ariaKeyshortcuts } from '@/components/ui/Kbd';
import { Skeleton, SkeletonGroup } from '@/components/ui/Skeleton';
import { fieldClass, fieldMinSize, keptSide, optionClass, popupFocus, popupSurface } from '@/components/ui/styles';
import { Tooltip } from '@/components/ui/Tooltip';
import { intlLocale, t } from '@/lib/i18n';

export interface PickerOption {
  value: string;
  label: string;
  /** 16 px slot before the label (status icon, avatar, tone dot …); decorative, the label says it. */
  icon?: ReactNode;
  /** Muted word after the label, e.g. "Bot". Part of the option's name. */
  hint?: string;
  /** More words that find the option: an item's key, a person's handle. */
  keywords?: string[];
  disabled?: boolean;
}

export type PickerLook = 'field' | 'chip' | 'avatar' | 'bare' | 'form';

/** What the list shows instead of options while they load or after they failed. */
export interface PickerLoad {
  isLoading: boolean;
  error: Error | null;
  retry: () => void;
  retrying: boolean;
}

const LOOKS: Record<Exclude<PickerLook, 'form'>, string> = {
  // the ghost button of the moodboard's panel; 44 px tall on phones, taller when its chips wrap
  field: '-mx-2 min-h-11 max-w-[calc(100%+1rem)] gap-1.5 rounded-ctl px-2 text-ui md:min-h-7',
  chip: 'h-6 max-w-full gap-1 rounded-chip border border-line bg-surface px-1.5 text-sm',
  avatar: 'size-6 justify-center rounded-full',
  bare: 'min-h-6 max-w-full flex-wrap gap-1 rounded-chip',
};

const HOVER: Record<PickerLook, string> = {
  field: 'hover:bg-hover data-popup-open:bg-hover',
  chip: 'hover:border-line-input data-popup-open:border-line-input',
  avatar: 'hover:bg-hover data-popup-open:bg-hover',
  bare: 'hover:bg-hover data-popup-open:bg-hover',
  form: '',
};

/** The class of a trigger in a look; the date fields use it for their popover triggers too. */
export function triggerClass(
  look: PickerLook,
  { readOnly = false, invalid = false, className }: { readOnly?: boolean; invalid?: boolean; className?: string } = {},
): string {
  return cx(
    'inline-flex min-w-0 shrink-0 items-center text-ink transition-colors duration-120 select-none',
    // read-only form fields sit in the sunken colour without the writing line: a value, not a field to fill in
    look === 'form' ? cx(readOnly ? 'rounded-ctl border border-line bg-sunken' : fieldClass(invalid), fieldMinSize, 'w-full gap-2 text-left') : LOOKS[look],
    readOnly ? 'cursor-default' : cx('cursor-pointer', HOVER[look]),
    className,
  );
}

/** The spinner of a change on its way (`aria-busy` on the trigger says it to screen readers). */
export function PendingMark() {
  return <LoaderCircle className="size-3.5 shrink-0 animate-spin text-muted" aria-hidden="true" />;
}

/** "Status ändern" with the shortcut, or the reason why it is read-only; no tooltip without content. */
export function withTooltip(trigger: ReactElement, content: string | null, shortcut?: string) {
  if (!content) return trigger;
  return (
    <Tooltip content={content} shortcut={shortcut}>
      {trigger}
    </Tooltip>
  );
}

type ReadOnlyTriggerProps = {
  look: PickerLook;
  className?: string;
  /** The accessible name: "Status: In Progress". */
  name: string;
  reason: string;
  children: ReactNode;
  tabIndex?: number;
  id?: string;
  /** Props that follow the focus across a swap between this trigger and the picker's own. */
  swap?: SwapProps;
  /** More descriptions after the reason, by id (the hint of a field). */
  describedBy?: string;
};

type SwapProps = { 'data-picker-trigger': string; onFocus: () => void; onBlur: () => void };

/** Where the focus of a field can be besides its trigger: the open popup (a list, a calendar). */
export type PopupFocusProps = { onFocus: () => void; onBlur: () => void };

/**
 * The focus across a swap between the read-only trigger and the trigger of a picker or a calendar: the rights may
 * arrive after the first render (or go), and the focus stays on the trigger. It counts as the field's on the trigger
 * (`swap`) and in its open popup (`popup`, React's focus events bubble out of the portal), so a popup that goes with
 * the rights hands the focus to the read-only trigger. A popup that goes with the rights goes without saying so:
 * `onReadOnly` closes the field's open state then, so it does not open again (and take the focus) when they come back.
 */
export function useFocusSwap(readOnly: boolean, onReadOnly?: () => void): { swap: SwapProps; popup: PopupFocusProps } {
  const swapId = useId();
  const hadFocus = useRef(false);
  const holds = { onFocus: () => (hadFocus.current = true), onBlur: () => (hadFocus.current = false) };
  const wasReadOnly = useRef(readOnly);
  const turnedReadOnly = useEffectEvent(() => onReadOnly?.());
  useLayoutEffect(() => {
    if (wasReadOnly.current === readOnly) return;
    wasReadOnly.current = readOnly;
    if (readOnly) turnedReadOnly();
    if (hadFocus.current) document.querySelector<HTMLElement>(`[data-picker-trigger="${swapId}"]`)?.focus();
  }, [readOnly, swapId]);
  return { swap: { 'data-picker-trigger': swapId, ...holds }, popup: holds };
}

/** The value as a trigger that does nothing but say why (tooltip and description). */
export function ReadOnlyTrigger({ look, className, name, reason, children, tabIndex, id, swap, describedBy }: ReadOnlyTriggerProps) {
  const reasonId = useId();
  return withTooltip(
    <button
      type="button"
      id={id}
      aria-label={name}
      aria-disabled="true"
      aria-describedby={describedBy ? `${reasonId} ${describedBy}` : reasonId}
      {...swap}
      tabIndex={tabIndex}
      className={triggerClass(look, { readOnly: true, className })}
    >
      {children}
      <span id={reasonId} hidden>
        {reason}
      </span>
    </button>,
    reason,
  );
}

/** Rows a list shows at once; longer lists (the items of a project) are narrowed by typing instead of virtualized. */
const LIMIT = 50;

const matches = (option: PickerOption, query: string): boolean => {
  const locale = intlLocale();
  const haystack = [option.label, option.hint, ...(option.keywords ?? [])].join(' ').toLocaleLowerCase(locale);
  return query
    .toLocaleLowerCase(locale)
    .split(/\s+/)
    .filter(Boolean)
    .every((term) => haystack.includes(term));
};

type Choice =
  | { multiple?: false; value: string | null; onValueChange: (value: string) => void }
  | { multiple: true; value: string[]; onValueChange: (values: string[]) => void };

export type PickerProps = Choice & {
  /** The field: "Status", "Assignee". The trigger is named "<label>: <displayText>", the list "<label> wählen". */
  label: string;
  /** What the trigger shows. */
  display: ReactNode;
  /** The value in words, for the trigger's name: "In Progress", "Nicht zugewiesen". */
  displayText: string;
  look?: PickerLook;
  options: PickerOption[];
  /** Placeholder of the search field, e.g. "Status suchen …". */
  placeholder: string;
  /** Shown when nothing matches (or there is nothing to choose). */
  emptyText?: string;
  /** Loading and error of the options. */
  load?: PickerLoad;
  /** Not allowed: the trigger is read-only and says why. */
  disabledReason?: string | null;
  /** A change is on its way. */
  pending?: boolean;
  /** The shortcut that does the same (keys of a catalog entry), for the tooltip and aria-keyshortcuts. */
  shortcut?: string;
  id?: string;
  /** Ids of the hint or error under the field (aria-describedby). */
  describedBy?: string;
  /** Form look: the frame and writing line in the danger colour. */
  invalid?: boolean;
  /** Rows set -1: the row is the tab stop, the shortcuts change its fields. */
  tabIndex?: number;
  open?: boolean;
  onOpenChange?: (open: boolean) => void;
  /**
   * What is typed in the search field, for a list the server narrows (an item found by key or title); '' on closing.
   * The list then shows the options as they come, without narrowing them by the typed text again: the server also
   * finds what the text does not spell (a former key, a word of the description, a typo).
   */
  onQueryChange?: (query: string) => void;
  defaultOpen?: boolean;
  /** false: the page stays usable while the list is open. */
  modal?: boolean;
  /** Keep the list below the trigger even without room. */
  keepSide?: boolean;
  /** The trigger, e.g. to give it the focus back after a follow-up dialog. */
  triggerRef?: Ref<HTMLButtonElement>;
  /**
   * Whether the trigger takes the focus back when the list closes (yes by default). No while a follow-up question
   * opens with the choice: the question takes the focus and gives it back to the trigger itself.
   */
  returnFocus?: () => boolean;
  /** Extra classes of the trigger. */
  className?: string;
};

export function Picker(props: PickerProps) {
  const {
    label,
    display,
    displayText,
    look = 'field',
    options,
    placeholder,
    emptyText = t('items.fields.picker.empty'),
    load,
    disabledReason,
    pending = false,
    shortcut,
    id,
    describedBy,
    invalid = false,
    tabIndex,
    open,
    onOpenChange,
    onQueryChange,
    defaultOpen,
    modal,
    keepSide,
    triggerRef,
    returnFocus,
    className,
  } = props;
  const name = t('items.fields.picker.name', { label, value: displayText });
  // a list that starts open leaves the focus where it is that first time
  const startsOpen = useRef(Boolean(defaultOpen));
  // what is typed in the search field, for the note under a long list
  const [query, setQuery] = useState('');
  const content = (
    <>
      {display}
      {pending && <PendingMark />}
      {look === 'form' && <ChevronDown className="ml-auto size-4 shrink-0 text-muted transition-transform duration-160 group-data-popup-open:rotate-180" aria-hidden="true" />}
    </>
  );

  // whether an uncontrolled list is open, and whether it may start open: only the first time, never after the rights
  // went (the list then mounts anew)
  const opened = useRef(Boolean(defaultOpen));
  const [startOpen, setStartOpen] = useState(defaultOpen);
  const changeOpen = (next: boolean) => {
    opened.current = next;
    if (!next) {
      setQuery('');
      onQueryChange?.('');
    }
    onOpenChange?.(next);
  };

  // the rights may arrive after the first render: the read-only trigger gives way to the picker (or back) and the focus
  // stays on the trigger; a list open when they go is closed, so it stays closed when they come back
  const { swap, popup } = useFocusSwap(Boolean(disabledReason), () => {
    setStartOpen(false);
    if (open ?? opened.current) changeOpen(false);
  });

  if (disabledReason) {
    return (
      <ReadOnlyTrigger look={look} className={className} name={name} reason={disabledReason} tabIndex={tabIndex} id={id} swap={swap}>
        {content}
      </ReadOnlyTrigger>
    );
  }

  const chosen = props.multiple ? options.filter((option) => props.value.includes(option.value)) : options.filter((option) => option.value === props.value);
  // the matches of what is typed: the list shows the first LIMIT of them
  const narrowed = onQueryChange !== undefined;
  const found = query.trim() === '' || narrowed ? options.length : options.filter((option) => matches(option, query)).length;
  const body = load?.isLoading ? (
    <SkeletonGroup label={t('items.fields.picker.loading')} className="flex flex-col gap-3.5 px-3 py-3">
      <Skeleton className="h-3.5 w-2/3" />
      <Skeleton className="h-3.5 w-1/2" />
      <Skeleton className="h-3.5 w-3/5" />
    </SkeletonGroup>
  ) : load?.error ? (
    <div role="alert" className="m-1.5 flex flex-col items-start gap-2 rounded-ctl bg-danger-soft px-3 py-2.5 text-ui text-ink">
      <p className="text-pretty">{t('items.fields.picker.failed', { message: load.error.message })}</p>
      <Button variant="secondary" size="sm" icon={RotateCw} pending={load.retrying} onClick={load.retry}>
        {t('common.retry')}
      </Button>
    </div>
  ) : (
    <>
      <Combobox.Empty className="px-3 py-2.5 text-ui text-pretty text-muted empty:hidden">{emptyText}</Combobox.Empty>
      <Combobox.List className={cx('overflow-y-auto overscroll-contain p-1 empty:p-0', keepSide ? 'max-h-72' : 'max-h-[min(18rem,calc(var(--available-height)-3rem))]')}>
        {(option: PickerOption) => (
          <Combobox.Item key={option.value} value={option} disabled={option.disabled} className={optionClass}>
            {option.icon && (
              <span className="inline-flex size-4 shrink-0 items-center justify-center" aria-hidden="true">
                {option.icon}
              </span>
            )}
            <span className="min-w-0 flex-1 truncate">{option.label}</span>
            {option.hint && <span className="shrink-0 text-sm text-muted">{option.hint}</span>}
            <Combobox.ItemIndicator className="inline-flex shrink-0 text-accent-text">
              <Check className="size-4" aria-hidden="true" />
            </Combobox.ItemIndicator>
          </Combobox.Item>
        )}
      </Combobox.List>
    </>
  );

  return (
    <Combobox.Root
      items={options}
      multiple={props.multiple}
      value={props.multiple ? chosen : (chosen[0] ?? null)}
      onValueChange={(next: PickerOption | PickerOption[] | null) => {
        if (props.multiple) props.onValueChange(((next as PickerOption[] | null) ?? []).map((option) => option.value));
        // choosing the current value again changes nothing
        else if (next && !Array.isArray(next) && next.value !== props.value) props.onValueChange(next.value);
      }}
      itemToStringLabel={(option: PickerOption) => option.label}
      isItemEqualToValue={(option: PickerOption, other: PickerOption) => option.value === other.value}
      filter={narrowed ? null : (option: PickerOption, text: string) => matches(option, text)}
      limit={LIMIT}
      autoHighlight
      open={open}
      onOpenChange={changeOpen}
      onInputValueChange={(next) => {
        setQuery(next);
        onQueryChange?.(next);
      }}
      defaultOpen={startOpen}
      modal={modal}
    >
      {withTooltip(
        <Combobox.Trigger
          ref={triggerRef}
          id={id}
          aria-label={name}
          aria-describedby={describedBy}
          aria-busy={pending || undefined}
          aria-invalid={invalid || undefined}
          aria-keyshortcuts={shortcut ? ariaKeyshortcuts(shortcut) : undefined}
          tabIndex={tabIndex}
          {...swap}
          className={cx('group', triggerClass(look, { invalid, className }))}
        >
          {content}
        </Combobox.Trigger>,
        shortcut ? t('items.fields.picker.change', { label }) : null,
        shortcut,
      )}
      <Combobox.Portal>
        <Combobox.Positioner align="start" sideOffset={6} collisionAvoidance={keepSide ? keptSide : undefined} className="z-50 outline-none">
          <Combobox.Popup
            {...popupFocus}
            {...popup}
            initialFocus={() => {
              if (!startsOpen.current) return true;
              startsOpen.current = false;
              return false;
            }}
            finalFocus={() => returnFocus?.() ?? true}
            aria-label={t('items.fields.picker.choose', { label })}
            className={cx(popupSurface, 'flex w-72 max-w-[var(--available-width)] flex-col overflow-hidden')}
          >
            {/* the writing line of the search field turns to the focus colour while it has the focus */}
            <div className="flex shrink-0 items-center gap-2 border-b border-edge px-3 focus-within:shadow-[inset_0_-2px_0_var(--focus-ring)]">
              <Search className="size-4 shrink-0 text-muted" aria-hidden="true" />
              <Combobox.Input
                name="picker-query"
                placeholder={placeholder}
                aria-label={placeholder}
                data-focus-ring="none"
                autoComplete="off"
                spellCheck={false}
                className="h-11 min-w-0 flex-1 bg-transparent text-input text-ink outline-none placeholder:text-muted md:h-9 md:text-ui"
              />
            </div>
            {body}
            {found > LIMIT && !load?.isLoading && !load?.error && (
              <p className="border-t border-edge px-3 py-2 text-sm text-pretty text-muted">{t('items.fields.picker.limit', { limit: LIMIT, found })}</p>
            )}
          </Combobox.Popup>
        </Combobox.Positioner>
      </Combobox.Portal>
    </Combobox.Root>
  );
}

/** What every field editor passes on to its picker: look, shortcut hint, open state, tab stop. */
export type PickerExtras = Pick<PickerProps, 'look' | 'shortcut' | 'open' | 'onOpenChange' | 'defaultOpen' | 'modal' | 'keepSide' | 'tabIndex' | 'id'>;
