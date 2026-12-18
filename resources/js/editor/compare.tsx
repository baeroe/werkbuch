/*
 * Two pictures to compare, before and after (WEBU-270, spec of 2026-12-18, section 10): the block `compare` of the
 * server (`App\RichText\Nodes\CompareImages`): `beforeAttachmentId`, `beforeAlt`, `afterAttachmentId`, `afterAlt`, no
 * content. The caption of a side is its alternative text too; without one it reads „Vorher“ or „Nachher“.
 * - Reading: a divider over both pictures, a `slider` (←/→ move it, Home/End go to the ends; a click or a drag puts it
 *   there). „Umschalten per Klick“ shows one picture at a time instead: a click, Space or Enter shows the other one.
 *   The reader chooses, the author never does.
 * - Editing: the editor shows the block as it reads; „Bearbeiten“ opens its sides (a block that misses a picture is
 *   open from the start). Each side chooses a picture (the button opens the file choice) or takes one dropped on it,
 *   uploads it (uploads.ts) and has a field for its caption. Inserted from the `/` menu (slashMenu.tsx) with both
 *   captions.
 * - A block that misses a picture is a draft of the editor: what the editor reports to its form leaves it out
 *   (`withoutHalfCompares`), so no form saves it (the server would refuse it), and the block says what it misses.
 */

import { mergeAttributes, Node, NodeViewWrapper, ReactNodeViewRenderer, type ReactNodeViewProps } from '@tiptap/react';
import { ImageIcon, ImageOff } from 'lucide-react';
import { useState, type KeyboardEvent, type PointerEvent, type ReactNode } from 'react';
import { toast } from '@/components/ui/toast';
import { useAttachment } from '@/hooks/attachments';
import { t, type TranslationKey } from '@/lib/i18n';
import type { RichText } from '@/types';
import type { EditorEnvRef } from './EditorEnv';
import { IMAGE_TYPES, pickFiles, uploadImage } from './uploads';

export const SIDES = ['before', 'after'] as const;
type Side = (typeof SIDES)[number];

/** How far an arrow key moves the divider, in percent. */
const STEP = 5;

/** What the side of a block is called when it has no caption of its own. */
const captionOf = (alt: unknown, side: Side): string => (typeof alt === 'string' && alt !== '' ? alt : t(side === 'before' ? 'richtext.compare.before' : 'richtext.compare.after'));

/** A new block, both captions in the language of the page, waiting for its pictures. */
export function newCompare(): RichText {
  return { type: 'compare', attrs: { beforeAttachmentId: null, beforeAlt: captionOf(null, 'before'), afterAttachmentId: null, afterAlt: captionOf(null, 'after') } };
}

const isHalf = (node: RichText): boolean => node.type === 'compare' && SIDES.some((side) => !node.attrs?.[`${side}AttachmentId`]);

/**
 * The document without the blocks that miss a picture: what the editor reports (see above). A quote or a cell whose only
 * block that was keeps an empty paragraph: the server needs a block there, and the block took the place of that line.
 */
export function withoutHalfCompares(doc: RichText): RichText {
  if (!doc.content) return doc;
  const content = doc.content.filter((node) => !isHalf(node)).map(withoutHalfCompares);
  return { ...doc, content: content.length === 0 && doc.type !== 'doc' ? [{ type: 'paragraph' }] : content };
}

/* ---------------------------------------------------------------------------- reading */

/** One picture of a block, or the box that says it loads or is not there. */
function Picture({ id, alt }: { id: string | null; alt: string }) {
  const query = useAttachment(id);
  const attachment = query.data;
  const [broken, setBroken] = useState<string | null>(null);
  const src = attachment ? (attachment.preview_url ?? attachment.url) : null;
  if (src !== null && src !== broken) return <img src={src} alt={alt} draggable={false} onError={() => setBroken(src)} />;
  const loading = query.isPending && id !== null;
  return (
    <span className="rt-image-missing" aria-busy={loading || undefined}>
      {loading ? <ImageIcon aria-hidden="true" /> : <ImageOff aria-hidden="true" />}
      {`${alt}: ${t(loading ? 'editor.image.loading' : 'editor.image.unavailable')}`}
    </span>
  );
}

/** The two pictures with a divider, or one at a time (see above). */
function Viewer({ ids, captions, extra }: { ids: Record<Side, string | null>; captions: Record<Side, string>; extra?: ReactNode }) {
  const [toggle, setToggle] = useState(false);
  const [at, setAt] = useState(50);
  const [shown, setShown] = useState<Side>('before');
  const move = (next: number) => setAt(Math.min(100, Math.max(0, Math.round(next))));

  const keys = (event: KeyboardEvent) => {
    const next = { ArrowLeft: at - STEP, ArrowDown: at - STEP, ArrowRight: at + STEP, ArrowUp: at + STEP, Home: 0, End: 100 }[event.key];
    if (next === undefined) return;
    event.preventDefault();
    move(next);
  };
  const point = (event: PointerEvent<HTMLDivElement>) => {
    const box = event.currentTarget.getBoundingClientRect();
    if (box.width > 0) move(((event.clientX - box.left) / box.width) * 100);
  };

  const other: Side = shown === 'before' ? 'after' : 'before';
  return (
    <figure className="rt-compare-view">
      {toggle ? (
        <button type="button" className="rt-compare-stage" title={t('editor.compare.show', { name: captions[other] })} onClick={() => setShown(other)}>
          <Picture id={ids[shown]} alt={captions[shown]} />
          <span className="rt-compare-badge" aria-hidden="true">
            {captions[shown]}
          </span>
        </button>
      ) : (
        <div
          className="rt-compare-stage"
          onPointerDown={(event) => {
            if (event.button !== 0) return;
            event.currentTarget.setPointerCapture(event.pointerId);
            point(event);
            event.currentTarget.querySelector<HTMLElement>('[role="slider"]')!.focus();
            // the slider keeps the focus
            event.preventDefault();
          }}
          onPointerMove={(event) => event.currentTarget.hasPointerCapture(event.pointerId) && point(event)}
        >
          <Picture id={ids.before} alt={captions.before} />
          <span className="rt-compare-after" style={{ clipPath: `inset(0 0 0 ${at}%)` }}>
            <Picture id={ids.after} alt={captions.after} />
          </span>
          <span
            role="slider"
            tabIndex={0}
            className="rt-compare-handle"
            style={{ left: `${at}%` }}
            aria-label={t('editor.compare.slider', { before: captions.before, after: captions.after })}
            aria-valuemin={0}
            aria-valuemax={100}
            aria-valuenow={at}
            aria-valuetext={t('editor.compare.slider_value', { percent: at })}
            aria-orientation="horizontal"
            onKeyDown={keys}
          />
        </div>
      )}
      <figcaption className="rt-compare-caption">
        <span>{captions.before}</span>
        <span className="rt-compare-tools">
          <button type="button" className="rt-compare-mode" aria-pressed={toggle} onClick={() => setToggle(!toggle)}>
            {t('editor.compare.mode_toggle')}
          </button>
          {extra}
        </span>
        <span>{captions.after}</span>
      </figcaption>
    </figure>
  );
}

/* ---------------------------------------------------------------------------- editing */

interface EditSideProps {
  side: Side;
  props: ReactNodeViewProps;
  env: EditorEnvRef;
}

/** A side being edited: its picture (or where one goes), a button to choose it and its caption. */
function EditSide({ side, props: { node, editor, updateAttributes }, env }: EditSideProps) {
  const id = (node.attrs[`${side}AttachmentId`] as string | null) ?? null;
  const caption = captionOf(node.attrs[`${side}Alt`], side);
  const [text, setText] = useState(typeof node.attrs[`${side}Alt`] === 'string' ? (node.attrs[`${side}Alt`] as string) : '');
  const [progress, setProgress] = useState<number | null>(null);

  const upload = (file: File) => {
    if (!IMAGE_TYPES.includes(file.type)) {
      toast({ title: t('editor.compare.not_image', { name: file.name }), tone: 'error' });
      return;
    }
    setProgress(0);
    void uploadImage(editor, file, env.current, setProgress, () => upload(file)).then((attachment) => {
      setProgress(null);
      // the block may have gone meanwhile; then the picture goes into no text (uploads.ts)
      if (attachment && !editor.isDestroyed) updateAttributes({ [`${side}AttachmentId`]: attachment.id });
    });
  };

  return (
    <div
      className="rt-compare-side"
      data-compare-own=""
      onDragOver={(event) => event.dataTransfer.types.includes('Files') && event.preventDefault()}
      onDrop={(event) => {
        const file = event.dataTransfer.files[0];
        if (file === undefined) return;
        event.preventDefault();
        upload(file);
      }}
    >
      <div className="rt-compare-slot">
        {progress !== null ? (
          <span className="rt-upload">
            <span className="rt-upload-label">{t('editor.upload.image', { name: caption })}</span>
            <span className="rt-upload-bar" role="progressbar" aria-label={t('editor.upload.image', { name: caption })} aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.round(progress * 100)}>
              <span className="rt-upload-fill" style={{ width: `${Math.round(progress * 100)}%` }} />
            </span>
          </span>
        ) : id !== null ? (
          <Picture id={id} alt={caption} />
        ) : (
          <span className="rt-compare-empty">{t('editor.compare.drop')}</span>
        )}
      </div>
      <button type="button" className="rt-compare-choose" onClick={() => pickFiles(editor, (files) => files[0] && upload(files[0]), IMAGE_TYPES.join(','))}>
        {t(id === null ? 'editor.compare.choose' : 'editor.compare.replace', { name: caption })}
      </button>
      <label className="rt-compare-field">
        <span>{t(side === 'before' ? 'editor.compare.caption_before' : 'editor.compare.caption_after')}</span>
        <input
          value={text}
          placeholder={captionOf(null, side)}
          onChange={(event) => {
            setText(event.target.value);
            updateAttributes({ [`${side}Alt`]: event.target.value.trim() === '' ? null : event.target.value });
          }}
        />
      </label>
    </div>
  );
}

function CompareView(props: ReactNodeViewProps & { env: EditorEnvRef }) {
  const { node, editor, env } = props;
  const ids = { before: (node.attrs.beforeAttachmentId as string | null) ?? null, after: (node.attrs.afterAttachmentId as string | null) ?? null };
  const captions = { before: captionOf(node.attrs.beforeAlt, 'before'), after: captionOf(node.attrs.afterAlt, 'after') };
  const half = ids.before === null || ids.after === null;
  // a block that misses a picture opens for editing; a whole one reads like everywhere else until asked
  const [editing, setEditing] = useState(half);
  const toggle = (label: TranslationKey) => (
    <button type="button" className="rt-compare-choose" onClick={() => setEditing(!editing)}>
      {t(label)}
    </button>
  );
  return (
    <NodeViewWrapper className="rt-compare" data-drag-handle="">
      {editor.isEditable && (editing || half) ? (
        <div data-compare-own="">
          <div className="rt-compare-edit">
            {SIDES.map((side) => (
              <EditSide key={side} side={side} props={props} env={env} />
            ))}
          </div>
          {half ? <p className="rt-compare-hint">{t('editor.compare.incomplete')}</p> : <div className="rt-compare-hint">{toggle('editor.compare.done')}</div>}
        </div>
      ) : (
        <div data-compare-own="">
          <Viewer ids={ids} captions={captions} extra={editor.isEditable ? toggle('editor.compare.edit') : undefined} />
        </div>
      )}
    </NodeViewWrapper>
  );
}

const attribute = (name: string, html: string) => ({
  default: null,
  parseHTML: (element: HTMLElement) => element.getAttribute(html),
  renderHTML: (attributes: Record<string, unknown>) => (typeof attributes[name] === 'string' ? { [html]: attributes[name] } : {}),
});

/** The block of the document; the editor's environment comes in by closure (EditorEnv.tsx), uploads need it. */
export function compareExtension(env: EditorEnvRef) {
  return Node.create({
    name: 'compare',
    group: 'block',
    atom: true,
    selectable: true,
    draggable: true,
    addAttributes() {
      return {
        beforeAttachmentId: attribute('beforeAttachmentId', 'data-before-attachment-id'),
        beforeAlt: attribute('beforeAlt', 'data-before-alt'),
        afterAttachmentId: attribute('afterAttachmentId', 'data-after-attachment-id'),
        afterAlt: attribute('afterAlt', 'data-after-alt'),
      };
    },
    parseHTML() {
      return [{ tag: 'div[data-type="compare"]' }];
    },
    renderHTML({ HTMLAttributes }) {
      return ['div', mergeAttributes({ 'data-type': 'compare' }, HTMLAttributes)];
    },
    addNodeView: () =>
      ReactNodeViewRenderer((props: ReactNodeViewProps) => <CompareView {...props} env={env} />, {
        // the slider, the buttons, the fields and dropping on a side are the block's own; ProseMirror keeps the rest
        stopEvent: ({ event }) => event.target instanceof Element && event.target.closest('[data-compare-own]') !== null,
      }),
  });
}
