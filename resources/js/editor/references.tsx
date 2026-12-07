/*
 * References in rich text (spec 4.16): `#` searches the items and wiki pages the reader sees (`GET /search`, A230)
 * and stores a `reference` node with the id and the kind only (`{id, kind: 'item' | 'page'}`): no key, no title, so a
 * text never names an item or a page to a reader who may not see it (A229). A reference is resolved when it shows
 * (`useItemRef` and `usePageRef`, one `GET /references` for every reference of a tick): an item with the type and the
 * key it has now and its title (WEBU-147), a link to the item; a page with its emoji and the title it has now, a
 * link into the wiki of its project; "verborgen" for what the reader does not see (or what is gone), "…" while it loads.
 * Without a project there is no `#`.
 *
 * A reference is a link while reading and in an editor alike (WEBU-38): a plain click opens an item in the preview,
 * as a row of a list does, and a page as the page; a click with a modifier or the middle button leaves it to the
 * browser (a new tab). In a modal dialog a plain click only selects a reference of an editor and takes a reference read
 * there to its page: a preview or a visit would happen behind the dialog. In an editor the link is no tab stop: the arrows select the reference (`selectable`) and Enter opens it
 * (`OpenSelectedKey`, nodes.tsx), Backspace and Delete remove it, a click beside it places the cursor.
 */

import { Link } from '@inertiajs/react';
import { useQueryClient } from '@tanstack/react-query';
import Mention from '@tiptap/extension-mention';
import { NodeViewWrapper, ReactNodeViewRenderer, useEditorState, type ReactNodeViewProps } from '@tiptap/react';
import { EyeOff } from 'lucide-react';
import { useLayoutEffect, useRef, type MouseEvent, type ReactNode } from 'react';
import { isGone } from '@/api/client';
import { isPlainClick } from '@/components/items/ItemLink';
import { TypeGlyph } from '@/components/fields/TypeGlyph';
import { PageGlyph } from '@/features/wiki/PageGlyph';
import { useProjects } from '@/hooks/projects';
import { primeItemRef, primePageRef, useItemRef, usePageRef } from '@/hooks/richText';
import { qk } from '@/hooks/keys';
import { useSearch } from '@/hooks/search';
import { useWorkItemTypes } from '@/hooks/workItemTypes';
import { t } from '@/lib/i18n';
import { paths } from '@/lib/links';
import { useUiStore } from '@/store/ui';
import type { EditorEnvRef } from './EditorEnv';
import { Glued } from './glued';
import { fitsAt } from './mentions';
import { popupRenderer, SuggestionMenu, useAsked, type PopupProps, type SuggestionEntry } from './suggestions';

/** As many hits of each kind as the list shows. */
export const MAX_ITEMS = 6;

/** What the list asks the search for: items and pages, six of each. */
const SEARCH = { types: ['items' as const, 'pages' as const], limit: MAX_ITEMS };

function ReferenceSuggestions({ suggestion, ref }: PopupProps) {
  const typed = suggestion.query.trim();
  const asked = useAsked(typed, (q) => qk.search.list({ q, ...SEARCH }));
  const search = useSearch(asked, SEARCH);
  const types = useWorkItemTypes().data?.items;
  const projects = useProjects({ include_archived: true }).data?.items;
  const client = useQueryClient();
  // only an answer to what is typed now may be taken (T16-I1): a quick "#WEB-47" + Enter never refers to WEB-4
  const fresh = asked === typed && search.isSuccess && !search.isPlaceholderData;
  const failed = asked === typed && search.isError;
  const stale = typed !== '' && !fresh && !failed;
  const items = typed === '' || failed ? [] : (search.data?.items ?? []);
  const pages = typed === '' || failed ? [] : (search.data?.pages ?? []);

  const itemEntries: SuggestionEntry[] = items.map((item) => {
    const type = types?.find((entry) => entry.id === item.type_id);
    return {
      key: item.id,
      content: (
        <>
          {type ? <TypeGlyph type={type} /> : <span className="size-4 shrink-0" />}
          <span translate="no" className="w-16 shrink-0 text-sm font-semibold text-muted tabular-nums">
            {item.key}
          </span>
          <span className="min-w-0 flex-1 truncate">{item.title}</span>
        </>
      ),
      pick: () => {
        // the new reference shows its key at once, without asking the server
        primeItemRef(item, client);
        suggestion.command({ id: item.id, kind: 'item' });
      },
    };
  });

  const pageEntries: SuggestionEntry[] = pages.map((page) => {
    const project = projects?.find((entry) => entry.id === page.project_id);
    return {
      key: page.id,
      content: (
        <>
          <span className="inline-flex size-4 shrink-0 items-center justify-center">
            <PageGlyph emoji={page.emoji} />
          </span>
          <span className="min-w-0 flex-1 truncate">{page.title}</span>
          {project && (
            <span translate="no" className="shrink-0 text-sm text-muted">
              {t('wiki.place', { identifier: project.identifier })}
            </span>
          )}
        </>
      ),
      pick: () => {
        // the new reference shows its title at once, without asking the server
        primePageRef(page, client);
        suggestion.command({ id: page.id, kind: 'page' });
      },
    };
  });

  const status =
    typed === ''
      ? t('editor.reference.hint')
      : failed
        ? t('editor.reference.failed')
        : stale
          ? t('editor.reference.searching')
          : t('editor.reference.none', { query: typed });
  // the items first, the pages below them, each kind under its heading (an empty kind shows none)
  const sections = [
    { label: t('editor.reference.items'), entries: itemEntries },
    { label: t('editor.reference.pages'), entries: pageEntries },
  ];
  return <SuggestionMenu ref={ref} editor={suggestion.editor} label={t('editor.reference.label')} sections={sections} status={status} stale={stale} />;
}

/** What the reader does not see, or what is gone: "verborgen" only, no key, no title. */
function HiddenReference() {
  return (
    <span className="rt-ref rt-ref-hidden">
      <EyeOff aria-hidden="true" />
      {t('editor.reference.hidden')}
    </span>
  );
}

/** A reference that is no link: while it loads and when it failed. */
function Loading({ failed }: { failed: boolean }) {
  return <span className="rt-ref">{failed ? t('editor.reference.unknown') : '…'}</span>;
}

/** Whether an element stands in a modal dialog: a preview or a visit from there would happen behind it. */
const inDialog = (element: Element): boolean => element.closest('[role="dialog"], [role="alertdialog"]') !== null;

/**
 * The link of a reference, while reading and in an editor (WEBU-38). `onOpen` takes a plain click over (the preview of
 * an item); without it, or with a modifier, the link does what links do. In a modal dialog a plain click neither opens
 * a preview nor loads a page behind it: in an editor there (the dialog to create an item stays open over visits) it
 * only selects the reference, while reading there (the versions of a page) it goes to the page of the item. `label`
 * names the link for screen readers in full: a visually hidden span after the text would be read with a space before
 * its comma (Chrome sets a positioned element apart).
 */
function Shown({
  href,
  editable,
  label,
  onOpen,
  children,
}: {
  href: string;
  editable: boolean;
  label?: string;
  onOpen?: () => void;
  children: ReactNode;
}) {
  const link = useRef<HTMLElement | null>(null);
  // in an editor the browser would drag the address into the text: ProseMirror takes `draggable` off the link after a
  // mousedown on the selected node, so it is set again after every render; while reading a link may be dragged
  useLayoutEffect(() => {
    if (editable && link.current) link.current.draggable = false;
  });
  return (
    <Link
      ref={link}
      href={href}
      // a title wraps like text (WEBU-14, WEBU-147); a key stays in one piece
      className="rt-ref rt-ref-flow"
      aria-label={label}
      // in an editor the arrows select the reference and Enter opens it: a tab stop per reference would only stand
      // between the text and the next control
      tabIndex={editable ? -1 : undefined}
      draggable={editable ? false : undefined}
      onClick={(event: MouseEvent) => {
        if (!isPlainClick(event)) return;
        if (inDialog(event.currentTarget)) {
          // a prevented click is one Inertia leaves alone: in an editor of a dialog it only selects
          if (editable) event.preventDefault();
          return;
        }
        if (!onOpen) return;
        event.preventDefault();
        onOpen();
      }}
    >
      <span className="contents" draggable={editable ? false : undefined}>
        {children}
      </span>
    </Link>
  );
}

/** An item as the reader sees it now: its type and key in one piece, then its title, wrapping like text (WEBU-147). */
function ItemReference({ id, editable }: { id: string; editable: boolean }) {
  const reference = useItemRef(id);
  const types = useWorkItemTypes().data?.items;
  const item = reference.data;
  if (isGone(reference.error)) return <HiddenReference />;
  if (!item) return <Loading failed={reference.isError} />;
  const type = types?.find((entry) => entry.id === item.type_id);
  return (
    <Shown href={paths.item(item.key)} editable={editable} onOpen={() => useUiStore.getState().openPeek(item.id)}>
      <span className="rt-glued" translate="no">
        {type && <TypeGlyph type={type} className="size-3" />}
        {item.key}
      </span>{' '}
      <span className="rt-ref-title">{item.title}</span>
    </Shown>
  );
}

/** A page as the reader sees it now: its emoji (or the page glyph) and its title, a link into the wiki of its project. */
function PageReference({ id, editable }: { id: string; editable: boolean }) {
  const reference = usePageRef(id);
  const projects = useProjects({ include_archived: true }).data?.items;
  const page = reference.data;
  if (isGone(reference.error)) return <HiddenReference />;
  if (!page) return <Loading failed={reference.isError} />;
  // until the projects are there the project's id leads to the same wiki (the server answers with the identifier)
  const known = projects?.find((project) => project.id === page.project_id)?.identifier;
  const identifier = known ?? page.project_id;
  // which wiki, for screen readers: a page reads apart from a link of the same name (T18-M2)
  const label = known ? `${page.title}, ${t('wiki.place', { identifier: known })}` : undefined;
  return (
    <Shown href={paths.wiki(identifier, page.id)} editable={editable} label={label}>
      <Glued glyph={<PageGlyph emoji={page.emoji} className="" />} text={page.title} />
    </Shown>
  );
}

/** A reference as the reader sees it now, by its kind. */
function ReferenceView({ node, editor }: ReactNodeViewProps) {
  const id = String(node.attrs.id ?? '');
  // follows a change of `readOnly` at once (the editor marks it with a transaction), not only on the next render
  const editable = useEditorState({ editor, selector: ({ editor: current }) => current.isEditable });
  return (
    <NodeViewWrapper as="span" className="rt-ref-wrap">
      {node.attrs.kind === 'page' ? <PageReference id={id} editable={editable} /> : <ItemReference id={id} editable={editable} />}
    </NodeViewWrapper>
  );
}

/** `#` items and pages the reader sees: stores the id and the kind, never a label (A229). */
export function referenceExtension(env: EditorEnvRef) {
  return Mention.extend({
    name: 'reference',
    // the arrows select a reference, so Enter can open it (WEBU-38); a mention stays a stretch of text
    selectable: true,
    addAttributes() {
      return {
        ...this.parent?.(),
        // never stored: a label would name the item or page to every later reader (App\RichText\Schema)
        label: { default: null, parseHTML: () => null, renderHTML: () => ({}) },
        mentionSuggestionChar: { default: '#', parseHTML: () => '#', renderHTML: () => ({}) },
        kind: {
          default: 'item',
          parseHTML: (element: HTMLElement) => element.getAttribute('data-kind') ?? 'item',
          renderHTML: (attributes: Record<string, unknown>) => ({ 'data-kind': attributes.kind }),
        },
      };
    },
    addNodeView: () => ReactNodeViewRenderer(ReferenceView, { as: 'span' }),
  }).configure({
    // a reference has no text of its own (`Document::toText`)
    renderText: () => '',
    renderHTML: ({ options }) => ['span', options.HTMLAttributes],
    suggestion: {
      char: '#',
      items: () => [],
      allow: ({ state, range }) => env.current.projectId !== null && fitsAt(state, range.from, 'reference'),
      render: popupRenderer(ReferenceSuggestions, env, {}),
    },
  });
}
