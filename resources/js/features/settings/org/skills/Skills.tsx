/*
 * Settings → Skills (WEBU-169, spec Skills 4 and 5, org admins): the procedures agents read when their description fits
 * the work. Proposed new skills of agents stand on top ("Vorgeschlagen"), then every skill with its state, version and a
 * mark for an open proposal. Creating and changing go through one form; the versions and a proposal open their own
 * dialog. "Mit Änderungen übernehmen" closes the proposal and opens the form with its text. Removing takes the card
 * away at once with five seconds to undo (⌘Z). Members are told "Nur für Admins" by the frame and load nothing.
 */

import { BookMarked, CircleCheck, CirclePause, Eye, History, Lightbulb, Pencil, Plus, Trash2 } from 'lucide-react';
import { useId, useRef, useState, type ReactNode } from 'react';
import { Button } from '@/components/ui/Button';
import { EmptyState } from '@/components/ui/EmptyState';
import { useDeleteSkill, useOpenSkillProposals, useSkills } from '@/hooks/skills';
import { t } from '@/lib/i18n';
import type { Skill, SkillProposal } from '@/types';
import { Badge, Loaded, RowsSkeleton, SectionHeader } from '../../frame/parts';
import { useDialogRound } from '../../frame/useDialogRound';
import { useRemoval } from '../../frame/useRemoval';
import type { SectionProps } from '../sections';
import { ProposalDialog } from './ProposalDialog';
import { SkillDialog, type SkillDialogTarget } from './SkillDialog';
import { VersionsDialog } from './VersionsDialog';

type CardProps = {
  name: string;
  description: string;
  badges: ReactNode;
  actions: ReactNode;
};

function Card({ name, description, badges, actions }: CardProps) {
  // never built from the name: a skill may be called `name` or `body`, like the fields of the forms
  const titleId = useId();
  return (
    <article aria-labelledby={titleId} className="flex flex-col gap-2 rounded-card border border-line bg-surface p-4 shadow-elev-1">
      <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
        <div className="flex min-w-0 flex-1 basis-64 flex-wrap items-center gap-2">
          <h3 id={titleId} className="font-mono text-md font-semibold break-all text-ink" translate="no">
            {name}
          </h3>
          {badges}
        </div>
        <div className="flex flex-wrap items-center gap-2">{actions}</div>
      </div>
      <p className="max-w-[70ch] text-ui text-pretty whitespace-pre-line text-muted">{description}</p>
    </article>
  );
}

export default function Skills(_props: SectionProps) {
  const skills = useSkills();
  const proposals = useOpenSkillProposals();
  const remove = useDeleteSkill();
  const { hidden, remove: removeWithUndo } = useRemoval();
  const form = useDialogRound<SkillDialogTarget>();
  const versions = useDialogRound<Skill>();
  const review = useDialogRound<SkillProposal>();
  // the round of the proposal handed over to the form: closing it must not take the focus back from the form
  const [handedOver, setHandedOver] = useState(-1);

  // the button in the header stays when the list changes; the one of the empty state goes with it
  const create = useRef<HTMLButtonElement>(null);
  const createButton = (ref?: typeof create) => (
    <Button ref={ref} variant="primary" icon={Plus} onClick={() => form.show()}>
      {t('settings.skills.create')}
    </Button>
  );
  const reviewButton = (proposal: SkillProposal, name: string) => (
    <Button variant="secondary" icon={Eye} aria-label={t('settings.skills.review_named', { name })} onClick={() => review.show(proposal)}>
      {t('settings.skills.review')}
    </Button>
  );

  return (
    <div className="flex flex-col gap-4">
      <SectionHeader title={t('settings.org.section.skills')} description={t('settings.skills.description')} actions={createButton(create)} />
      <Loaded queries={[skills, proposals]} failure={t('settings.skills.load_failed')} skeleton={<RowsSkeleton rows={3} label={t('settings.skills.loading')} />}>
        {() => {
          const open = proposals.data!.items;
          const proposed = open.filter((proposal) => proposal.skill_id === null);
          const shown = skills.data!.items.filter((skill) => !hidden.has(skill.id));
          if (shown.length === 0 && proposed.length === 0) {
            return <EmptyState icon={BookMarked} title={t('settings.skills.empty.title')} description={t('settings.skills.empty.description')} actions={createButton()} />;
          }
          return (
            <ul className="flex flex-col gap-3">
              {proposed.map((proposal) => (
                <li key={proposal.id}>
                  <Card
                    name={proposal.name!}
                    description={proposal.description}
                    badges={
                      <Badge tone="accent" icon={Lightbulb}>
                        {t('settings.skills.state.proposed')}
                      </Badge>
                    }
                    actions={reviewButton(proposal, proposal.name!)}
                  />
                </li>
              ))}
              {shown.map((skill) => {
                const proposal = open.find((entry) => entry.skill_id === skill.id);
                return (
                  <li key={skill.id}>
                    <Card
                      name={skill.name}
                      description={skill.description}
                      badges={
                        <>
                          {skill.active ? <Badge icon={CircleCheck}>{t('settings.skills.state.active')}</Badge> : <Badge icon={CirclePause}>{t('settings.skills.state.off')}</Badge>}
                          <Badge tone="quiet">{t('settings.skills.version', { number: skill.version })}</Badge>
                          {proposal && (
                            <Badge tone="accent" icon={Lightbulb}>
                              {t('settings.skills.open_proposal')}
                            </Badge>
                          )}
                        </>
                      }
                      actions={
                        <>
                          {proposal && reviewButton(proposal, skill.name)}
                          <Button variant="ghost" icon={Pencil} aria-label={t('settings.skills.edit_named', { name: skill.name })} onClick={() => form.show({ skill, proposal: null })}>
                            {t('settings.skills.edit')}
                          </Button>
                          <Button variant="ghost" icon={History} aria-label={t('settings.skills.versions_named', { name: skill.name })} onClick={() => versions.show(skill)}>
                            {t('settings.skills.versions')}
                          </Button>
                          <Button
                            variant="ghost"
                            icon={Trash2}
                            aria-label={t('settings.skills.delete_named', { name: skill.name })}
                            onClick={() =>
                              removeWithUndo({
                                id: skill.id,
                                label: t('settings.skills.deleted', { name: skill.name }),
                                failureTitle: t('settings.skills.not_deleted', { name: skill.name }),
                                run: () => remove.mutateAsync(skill.id),
                                fallback: create.current,
                              })
                            }
                          >
                            {t('settings.skills.delete')}
                          </Button>
                        </>
                      }
                    />
                  </li>
                );
              })}
            </ul>
          );
        }}
      </Loaded>
      <SkillDialog key={`form-${form.round}`} open={form.open} onOpenChange={form.setOpen} target={form.target} finalFocus={form.returnFocus(create)} />
      {versions.target && <VersionsDialog key={`versions-${versions.round}`} open={versions.open} onOpenChange={versions.setOpen} skill={versions.target} />}
      {review.target && (
        <ProposalDialog
          key={`review-${review.round}`}
          open={review.open}
          onOpenChange={review.setOpen}
          proposal={review.target}
          finalFocus={handedOver === review.round ? false : review.returnFocus(create)}
          onTakeOver={(proposal, skill) => {
            setHandedOver(review.round);
            review.setOpen(false);
            form.show({ skill, proposal });
          }}
        />
      )}
    </div>
  );
}
