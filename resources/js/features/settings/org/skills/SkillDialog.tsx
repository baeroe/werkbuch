/*
 * Creating and changing a skill (WEBU-169, spec Skills 4): name (fixed once created), description, text in Markdown and
 * whether it is on. Changing reads the valid text first; a new description or text is the next version. Opened from a
 * proposal ("Mit Änderungen übernehmen") it starts with the proposed description and text, and saving approves the
 * proposal with them. A missing field is said before anything is sent; a refusal of the server stands at its field, one
 * without a field on top, and a server that did not answer is a toast with "Erneut versuchen".
 */

import { useEffect, useRef, useState, type RefObject } from 'react';
import { FormDialog } from '@/components/ui/FormDialog';
import { Input } from '@/components/ui/Input';
import { Skeleton, SkeletonGroup } from '@/components/ui/Skeleton';
import { Switch } from '@/components/ui/Switch';
import { Textarea } from '@/components/ui/Textarea';
import { toast } from '@/components/ui/toast';
import { useSettle } from '@/hooks/mutation';
import { useApproveSkillProposal, useSaveSkill, useSkill } from '@/hooks/skills';
import { isTransient, notifyError } from '@/lib/errors';
import { t, type TranslationKey } from '@/lib/i18n';
import type { Skill, SkillProposal } from '@/types';
import { fieldMessage, noticeOf } from '../../frame/form';

/** What the form is about: a skill to change, a proposal (with its text) to take over with changes, or nothing (a new skill). */
export type SkillDialogTarget = { skill: Skill | null; proposal: SkillProposal | null };

type Fields = { name: string; description: string; body: string; active: boolean };

type SkillDialogProps = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  target: SkillDialogTarget | null;
  /** Where the focus goes when the form closes. */
  finalFocus?: RefObject<HTMLElement | null>;
};

export function SkillDialog({ open, onOpenChange, target, finalFocus }: SkillDialogProps) {
  const settle = useSettle();
  const skill = target?.skill ?? null;
  const proposal = target?.proposal ?? null;
  // the valid text of the skill to change; a proposal brings its own
  const full = useSkill(skill && !proposal ? skill.id : null);
  const save = useSaveSkill();
  const approve = useApproveSkillProposal();
  const mutation = proposal ? approve : save;

  const initial: Fields | null = proposal
    ? { name: skill?.name ?? proposal.name!, description: proposal.description, body: proposal.body!, active: skill?.active ?? true }
    : skill
      ? full.data
        ? { name: skill.name, description: full.data.description, body: full.data.body!, active: full.data.active }
        : null
      : { name: '', description: '', body: '', active: true };
  const [changes, setChanges] = useState<Partial<Fields>>({});
  const fields = initial && { ...initial, ...changes };
  const change = (patch: Partial<Fields>) => setChanges((current) => ({ ...current, ...patch }));

  const [attempted, setAttempted] = useState(false);
  // "Try again" of a toast sends the form as it is by then
  const latest = useRef<() => void>(() => {});
  const refusal = mutation.error && !isTransient(mutation.error) ? mutation.error : null;
  const missing = (value: string | undefined, key: TranslationKey) => (attempted && value?.trim() === '' ? t(key) : undefined);
  const nameError = missing(fields?.name, 'settings.skills.dialog.name_required') ?? fieldMessage(refusal, 'name');
  const descriptionError = missing(fields?.description, 'settings.skills.dialog.description_required') ?? fieldMessage(refusal, 'description');
  const bodyError = missing(fields?.body, 'settings.skills.dialog.body_required') ?? fieldMessage(refusal, 'body');

  function submit() {
    if (!fields) return;
    setAttempted(true);
    const empty = fields.name.trim() === '' ? 'skill-name' : fields.description.trim() === '' ? 'skill-description' : fields.body.trim() === '' ? 'skill-body' : null;
    if (empty) {
      document.getElementById(empty)?.focus();
      return;
    }
    const call = proposal
      ? approve.mutateAsync({ id: proposal.id, description: fields.description, body: fields.body })
      : save.mutateAsync({ id: skill?.id, name: skill ? undefined : fields.name.trim(), description: fields.description, body: fields.body, active: fields.active });
    settle(call, {
      onSuccess: (saved) => {
        onOpenChange(false);
        toast({ title: t(proposal ? 'settings.skills.proposal.approved' : 'settings.skills.dialog.saved', { name: saved.name }), tone: 'success' });
      },
      onError: (error) => {
        if (isTransient(error)) notifyError(t('settings.skills.dialog.not_saved'), error, () => latest.current());
      },
    });
  }

  useEffect(() => {
    latest.current = submit;
  });

  const title = proposal
    ? t('settings.skills.dialog.take_over_title', { name: initial!.name })
    : skill
      ? t('settings.skills.dialog.edit_title', { name: skill.name })
      : t('settings.skills.dialog.new_title');

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      size="lg"
      title={title}
      description={t(proposal ? 'settings.skills.dialog.take_over_description' : 'settings.skills.dialog.description')}
      submitLabel={proposal ? t('settings.skills.proposal.approve') : skill ? t('settings.frame.save') : t('settings.skills.dialog.submit_create')}
      pending={mutation.isPending}
      notice={noticeOf(refusal, ['name', 'description', 'body', 'active'])}
      submitDisabledReason={fields ? null : t('settings.skills.dialog.loading')}
      finalFocus={finalFocus}
      onSubmit={submit}
    >
      {!fields ? (
        full.isError ? (
          <p role="alert" className="text-ui text-danger">
            {t('settings.skills.dialog.load_failed')}
          </p>
        ) : (
          <SkeletonGroup label={t('settings.skills.dialog.loading')} className="flex flex-col gap-3">
            <Skeleton className="h-9 w-full" />
            <Skeleton className="h-24 w-full" />
            <Skeleton className="h-48 w-full" />
          </SkeletonGroup>
        )
      ) : (
        <>
          <Input
            id="skill-name"
            name="name"
            label={t('settings.skills.dialog.name')}
            hint={t(skill || proposal ? 'settings.skills.dialog.name_fixed' : 'settings.skills.dialog.name_hint')}
            autoComplete="off"
            autoCapitalize="none"
            spellCheck={false}
            translate="no"
            readOnly={Boolean(skill || proposal)}
            value={fields.name}
            error={nameError}
            onChange={(event) => change({ name: event.target.value })}
          />
          <Textarea
            id="skill-description"
            name="description"
            label={t('settings.skills.dialog.description_label')}
            hint={t('settings.skills.dialog.description_hint')}
            maxLength={1000}
            value={fields.description}
            error={descriptionError}
            onChange={(event) => change({ description: event.target.value })}
          />
          <Textarea
            id="skill-body"
            name="body"
            label={t('settings.skills.dialog.body')}
            hint={t('settings.skills.dialog.body_hint')}
            rows={12}
            maxLength={20000}
            spellCheck
            value={fields.body}
            error={bodyError}
            onChange={(event) => change({ body: event.target.value })}
          />
          {!proposal && <Switch label={t('settings.skills.dialog.active')} checked={fields.active} onCheckedChange={(active) => change({ active })} />}
        </>
      )}
    </FormDialog>
  );
}
