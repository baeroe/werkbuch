/*
 * A comment in the activity (spec 4.10, port of the clickdummy): avatar, name (a bot with "Bot"), when, "bearbeitet"
 * with the moment of the edit as tooltip, the text and the reactions; an `article` named "Kommentar von <Name>".
 * - Its actions: "Bearbeiten" only for its author, "Löschen" for its author and project admins (`item.delete` stands in
 *   for the project role admin, A241). An archived item or project takes neither (A240), and no reaction either.
 * - "Antworten" at a comment of someone else, for whoever may comment: opens the composer with the author's mention at
 *   the end of the draft (WEBU-214); an author `@` would not offer (unknown, deactivated, no member) gets no mention.
 * - Editing happens in place (`CommentEditor`); an edit waiting as a draft opens the editor again.
 * - Deleting waits for its undo toast (5 s, mod+z): the card goes at once, the focus moves on to the next card below
 *   (the older one: the activity stands newest first), else to the one above, else to the composer on top, the
 *   `DELETE` follows; a failure brings the card back and offers to try again. The cards hidden that
 *   way are the module's (`useHiddenComments`), so a view opened again meanwhile leaves them out too.
 */

import { Ellipsis, Pencil, Reply, Trash2 } from 'lucide-react';
import { useCallback, useRef, useState, useSyncExternalStore } from 'react';
import { ApiError } from '@/api/client';
import { archivedReason, useUserMap } from '@/components/fields/itemData';
import { Avatar } from '@/components/ui/Avatar';
import { Button } from '@/components/ui/Button';
import { IconButton } from '@/components/ui/IconButton';
import { Menu, MenuContent, MenuItem, MenuTrigger } from '@/components/ui/Menu';
import { Tooltip } from '@/components/ui/Tooltip';
import { RichTextView } from '@/editor/RichTextView';
import { useDeleteComment } from '@/hooks/comments';
import { useOrganization } from '@/hooks/organization';
import { useCurrentUser } from '@/hooks/users';
import { commentEditDraft, drafts } from '@/lib/drafts';
import { t } from '@/lib/i18n';
import { usePermissions } from '@/lib/permissions';
import { runWithUndo } from '@/lib/undo';
import type { Comment, WorkItem } from '@/types';
import { Actor, When } from '../activity/EventLine';
import { formatMoment } from '../activity/when';
import { focusWhenLost } from '@/lib/focusOrigin';
import { CommentEditor, hasEditDraft } from './CommentEditor';
import { Reactions } from './Reactions';
import { showRun } from '../agents/runFocus';
import { useDetail } from '../shared';

/* ------------------------------------------------------------------ hidden cards */

/** Comments deleted while their undo toast stands (and after: a deleted comment never comes back). */
let hidden: ReadonlySet<string> = new Set();
const listeners = new Set<() => void>();

function setHidden(id: string, on: boolean): void {
  if (hidden.has(id) === on) return;
  const next = new Set(hidden);
  if (on) next.add(id);
  else next.delete(id);
  hidden = next;
  listeners.forEach((listener) => listener());
}

/** The ids of the comments a deletion took off the screen. */
export function useHiddenComments(): ReadonlySet<string> {
  const subscribe = useCallback((listener: () => void) => {
    listeners.add(listener);
    return () => listeners.delete(listener);
  }, []);
  return useSyncExternalStore(subscribe, () => hidden);
}

/* ------------------------------------------------------------------------- card */

export function CommentCard({ comment, item, runIds }: { comment: Comment; item: WorkItem; runIds?: ReadonlySet<string> }) {
  const me = useCurrentUser()?.id;
  const { actions } = useDetail();
  const users = useUserMap();
  const { reason, can } = usePermissions();
  const remove = useDeleteComment();
  const timeZone = useOrganization().data.timezone;
  const [editing, setEditing] = useState(() => hasEditDraft(comment.id));
  const card = useRef<HTMLElement>(null);
  const actionsButton = useRef<HTMLButtonElement>(null);
  const author = users.get(comment.author_id);
  const run = comment.run_id
    ? { id: comment.run_id, label: t('items.comments.from_run') }
    : comment.steered_run_id
      ? { id: comment.steered_run_id, label: t('items.comments.steered') }
      : null;
  const name = author?.name ?? t('items.fields.property.unknown_person');

  const denied = item.archived_at !== null ? archivedReason(item.key) : reason('item.comment', item.project_id);
  const own = comment.author_id === me;
  const canEdit = own && denied === null;
  const canDelete = denied === null && (own || can('item.delete', item.project_id));
  const canReply = !own && denied === null;

  const stopEditing = () => {
    setEditing(false);
    // the editor goes away: the focus returns to the comment's actions
    focusWhenLost(() => actionsButton.current);
  };

  function deleteIt() {
    const list = card.current?.closest('ol');
    const cards = Array.from(list?.querySelectorAll<HTMLElement>('[data-comment-card]') ?? []);
    const index = cards.indexOf(card.current!);
    // newest first: the next card below is the older one, else the one above
    const neighbours = [cards[index + 1], cards[index - 1]];
    const section = card.current?.closest('section');
    setHidden(comment.id, true);
    // the card and its menu go: the focus moves on to a neighbour, else to the composer
    focusWhenLost(
      () =>
        neighbours.find((neighbour) => neighbour?.isConnected) ??
        section?.querySelector<HTMLElement>('[aria-keyshortcuts="M"], [data-comment-composer] [contenteditable="true"]'),
    );
    const back = () => setHidden(comment.id, false);
    runWithUndo({
      label: t('items.comments.deleted'),
      undo: back,
      failureTitle: t('items.comments.delete_failed'),
      run: async () => {
        try {
          await remove.mutateAsync(comment.id);
        } catch (error) {
          // deleted elsewhere meanwhile: gone either way (F26)
          if (!(error instanceof ApiError && error.status === 404)) {
            back();
            throw error;
          }
        }
        setHidden(comment.id, true);
        drafts.set(commentEditDraft(comment.id), null);
      },
    });
  }

  return (
    <li className="relative flex gap-2.5">
      {author ? <Avatar user={author} size="sm" decorative /> : <span className="size-5 shrink-0 rounded-full bg-line" aria-hidden="true" />}
      <article
        ref={card}
        tabIndex={-1}
        data-comment-card=""
        aria-label={t('items.comments.card', { name })}
        className="min-w-0 flex-1 rounded-ctl border border-line bg-surface p-3 shadow-elev-1"
      >
        <header className="flex min-w-0 flex-wrap items-baseline gap-x-2 text-ui">
          <span className="min-w-0">
            <Actor user={author} />
          </span>
          <When iso={comment.created_at} />
          {comment.edited_at && (
            <Tooltip content={formatMoment(comment.edited_at, timeZone)}>
              <span className="text-sm text-muted">
                {t('items.comments.edited')}
                {/* the moment for the keyboard and screen readers too, not only in the tooltip (F26) */}
                <time dateTime={comment.edited_at} className="sr-only">
                  {' '}
                  {formatMoment(comment.edited_at, timeZone)}
                </time>
              </span>
            </Tooltip>
          )}
          {run && runIds?.has(run.id) && (
            // a comment of a bot from a run (its answer or written through its token), or of a person that steered one: jumps to the run's line in the activity (spec 10.6)
            <button
              type="button"
              onClick={() => showRun(run.id)}
              className="inline-flex min-h-11 cursor-pointer items-center rounded-chip text-sm text-muted underline-offset-2 hover:text-ink hover:underline md:min-h-0"
            >
              {run.label}
            </button>
          )}
          {comment.steered_run_id && !runIds?.has(comment.steered_run_id) && (
            // the run that took the comment is not on the page (not loaded, gone): the note without a jump
            <span className="inline-flex min-h-11 items-center text-sm text-muted md:min-h-0">{t('items.comments.steered')}</span>
          )}
          {(canReply || canEdit || canDelete) && !editing && (
            <span className="ml-auto flex items-center gap-1 self-center">
              {canReply && (
                <Button variant="ghost" size="sm" icon={Reply} aria-label={t('items.comments.reply_to', { name })} onClick={() => actions.current.writeComment?.(author)}>
                  {t('items.comments.reply')}
                </Button>
              )}
              {(canEdit || canDelete) && (
                <Menu>
                  <MenuTrigger render={<IconButton ref={actionsButton} icon={Ellipsis} size="sm" label={t('items.comments.actions', { name })} tooltip={false} />} />
                  <MenuContent align="end">
                    {canEdit && (
                      <MenuItem icon={Pencil} onClick={() => setEditing(true)}>
                        {t('items.comments.edit')}
                      </MenuItem>
                    )}
                    {canDelete && (
                      <MenuItem icon={Trash2} danger onClick={deleteIt}>
                        {t('items.comments.delete')}
                      </MenuItem>
                    )}
                  </MenuContent>
                </Menu>
              )}
            </span>
          )}
        </header>
        {editing ? (
          <CommentEditor comment={comment} projectId={item.project_id} onDone={stopEditing} />
        ) : (
          <>
            <RichTextView value={comment.body_json} preset="comment" className="mt-1" />
            <Reactions comment={comment} canReact={denied === null} />
          </>
        )}
      </article>
    </li>
  );
}
