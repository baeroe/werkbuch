/*
 * An open proposal of an agent (WEBU-169, spec Skills 5): who proposed it, from which item and why, the proposed
 * description and text next to the valid version (one below the other on a phone). From here an org admin approves it
 * ("Freigeben": it becomes the next version, or a new active skill switched on in the project of its run), takes it
 * over with changes (the form opens with the proposed text) or rejects it with a reason, which goes as a comment to the
 * item the proposal came from. Rejecting asks for the reason in the same dialog.
 */

import { Link } from '@inertiajs/react';
import { Check, PencilLine, X } from 'lucide-react';
import { useState, type RefObject } from 'react';
import { useUserMap } from '@/components/fields/itemData';
import { Button } from '@/components/ui/Button';
import { Dialog } from '@/components/ui/Dialog';
import { ErrorState } from '@/components/ui/ErrorState';
import { Skeleton, SkeletonGroup } from '@/components/ui/Skeleton';
import { Textarea } from '@/components/ui/Textarea';
import { toast } from '@/components/ui/toast';
import { formatMoment } from '@/features/item-detail/activity/when';
import { useSettle } from '@/hooks/mutation';
import { useItemRef } from '@/hooks/richText';
import { useApproveSkillProposal, useRejectSkillProposal, useSkill, useSkillProposal } from '@/hooks/skills';
import { isTransient, notifyError } from '@/lib/errors';
import { t } from '@/lib/i18n';
import { paths } from '@/lib/links';
import { useSharedProps } from '@/lib/page';
import type { Skill, SkillProposal } from '@/types';
import { fieldMessage } from '../../frame/form';
import { SkillText } from './SkillText';

const linkClass = 'font-medium text-accent-text underline-offset-2 hover:underline';

type ProposalDialogProps = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** The proposal as the list has it (without its text). */
  proposal: SkillProposal;
  /** `false` once the proposal went over to the form: the form keeps the focus. */
  finalFocus?: RefObject<HTMLElement | null> | false;
  /** "Mit Änderungen übernehmen": the proposal with its text, and the skill it changes (null: a new one). */
  onTakeOver: (proposal: SkillProposal, skill: Skill | null) => void;
};

/** The item the proposal came from, by its key; nothing while it loads or when the person does not see it. */
function ItemLink({ id }: { id: string }) {
  const item = useItemRef(id);
  return item.data ? (
    <Link href={paths.item(item.data.key)} className={linkClass}>
      {`${item.data.key} ${item.data.title}`}
    </Link>
  ) : (
    <span className="text-muted">{t('settings.skills.proposal.unknown_item')}</span>
  );
}

export function ProposalDialog({ open, onOpenChange, proposal: listed, finalFocus, onTakeOver }: ProposalDialogProps) {
  const proposal = useSkillProposal(listed.id);
  const valid = useSkill(listed.skill_id);
  const approve = useApproveSkillProposal();
  const reject = useRejectSkillProposal();
  const settle = useSettle();
  const users = useUserMap();
  const timeZone = useSharedProps().organization.timezone;
  const [rejecting, setRejecting] = useState(false);
  const [reason, setReason] = useState('');
  const [attempted, setAttempted] = useState(false);

  const name = valid.data?.name ?? listed.name ?? '';
  const loaded = proposal.data && (listed.skill_id === null || valid.data);
  const failed = proposal.isError || valid.isError;
  const busy = approve.isPending || reject.isPending;

  function approveIt() {
    settle(approve.mutateAsync({ id: listed.id }), {
      onSuccess: (skill) => {
        onOpenChange(false);
        toast({ title: t('settings.skills.proposal.approved', { name: skill.name }), tone: 'success' });
      },
      onError: (error) => notifyError(t('settings.skills.proposal.not_approved'), error, approveIt),
    });
  }

  function rejectIt() {
    setAttempted(true);
    if (reason.trim() === '') {
      document.getElementById('skill-reject-reason')?.focus();
      return;
    }
    settle(reject.mutateAsync({ id: listed.id, reason: reason.trim() }), {
      onSuccess: () => {
        onOpenChange(false);
        toast({ title: t('settings.skills.proposal.rejected', { name }), tone: 'success' });
      },
      onError: (error) => {
        if (isTransient(error)) notifyError(t('settings.skills.proposal.not_rejected'), error, rejectIt);
      },
    });
  }

  const refusal = reject.error && !isTransient(reject.error) ? reject.error : null;
  const reasonError = attempted && reason.trim() === '' ? t('settings.skills.proposal.reason_required') : fieldMessage(refusal, 'reason');

  let body;
  if (failed && !loaded) {
    body = (
      <ErrorState
        title={t('settings.skills.proposal.load_failed')}
        description={(proposal.error ?? valid.error)?.message || t('errors.no_answer')}
        onRetry={() => {
          void proposal.refetch();
          if (listed.skill_id) void valid.refetch();
        }}
        retrying={proposal.isFetching || valid.isFetching}
      />
    );
  } else if (!loaded) {
    body = (
      <SkeletonGroup label={t('settings.skills.proposal.loading')} className="flex flex-col gap-2">
        <Skeleton className="h-4 w-1/2" />
        <Skeleton className="h-24 w-full" />
        <Skeleton className="h-48 w-full" />
      </SkeletonGroup>
    );
  } else {
    const agent = users.get(listed.proposed_by)?.name ?? t('wiki.home.unknown_person');
    body = (
      <div className="flex flex-col gap-4">
        <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-ui">
          <dt className="text-muted">{t('settings.skills.proposal.by')}</dt>
          <dd className="text-ink">{`${agent} · ${formatMoment(listed.created_at, timeZone)}`}</dd>
          {listed.work_item_id && (
            <>
              <dt className="text-muted">{t('settings.skills.proposal.item')}</dt>
              <dd className="min-w-0 break-words">
                <ItemLink id={listed.work_item_id} />
              </dd>
            </>
          )}
          <dt className="text-muted">{t('settings.skills.proposal.reason')}</dt>
          <dd className="text-pretty whitespace-pre-line text-ink">{listed.reason}</dd>
        </dl>
        {rejecting && (
          <Textarea
            id="skill-reject-reason"
            label={t('settings.skills.proposal.reject_reason')}
            hint={t('settings.skills.proposal.reject_hint')}
            maxLength={1000}
            autoFocus
            value={reason}
            error={reasonError}
            onChange={(event) => setReason(event.target.value)}
          />
        )}
        <div className="grid gap-4 md:grid-cols-2">
          <section aria-labelledby="skill-proposal-new" className="min-w-0 rounded-card border border-accent/40 bg-surface px-4 py-3 shadow-elev-1">
            <h3 id="skill-proposal-new" className="mb-2 font-display text-md font-bold tracking-title text-ink">
              {t('settings.skills.proposal.proposed')}
            </h3>
            <SkillText description={proposal.data!.description} body={proposal.data!.body!} />
          </section>
          <section aria-labelledby="skill-proposal-valid" className="min-w-0 rounded-card border border-line bg-surface px-4 py-3 shadow-elev-1">
            <h3 id="skill-proposal-valid" className="mb-2 font-display text-md font-bold tracking-title text-ink">
              {valid.data ? t('settings.skills.proposal.valid', { number: valid.data.version }) : t('settings.skills.proposal.valid_none')}
            </h3>
            {valid.data ? <SkillText description={valid.data.description} body={valid.data.body!} /> : <p className="text-ui text-pretty text-muted">{t('settings.skills.proposal.new_skill')}</p>}
          </section>
        </div>
      </div>
    );
  }

  const blocked = loaded ? null : t('settings.skills.proposal.loading');
  const footer = rejecting ? (
    <>
      <Button variant="ghost" onClick={() => setRejecting(false)}>
        {t('settings.skills.proposal.back')}
      </Button>
      <Button variant="danger" icon={X} pending={reject.isPending} onClick={() => busy || rejectIt()}>
        {t('settings.skills.proposal.reject')}
      </Button>
    </>
  ) : (
    <>
      <Button variant="ghost" icon={X} disabledReason={blocked} onClick={() => setRejecting(true)}>
        {t('settings.skills.proposal.reject')}
      </Button>
      <Button variant="secondary" icon={PencilLine} disabledReason={blocked} onClick={() => onTakeOver(proposal.data!, valid.data ?? null)}>
        {t('settings.skills.proposal.take_over')}
      </Button>
      <Button variant="primary" icon={Check} pending={approve.isPending} disabledReason={blocked} onClick={() => busy || approveIt()}>
        {t('settings.skills.proposal.approve')}
      </Button>
    </>
  );

  return (
    <Dialog open={open} onOpenChange={onOpenChange} size="xl" finalFocus={finalFocus} title={t('settings.skills.proposal.title', { name })} description={t('settings.skills.proposal.description')} footer={footer}>
      {body}
    </Dialog>
  );
}
