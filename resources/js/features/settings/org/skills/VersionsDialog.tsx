/*
 * The versions of a skill (WEBU-169, spec Skills 4), like the versions of a wiki page: who saved each (and who approved
 * it, when it came from a proposal) and when, the description and text of the chosen one to read, and "Diese Version
 * wiederherstellen", which makes the old content the valid state as a new version. The newest version is the valid one
 * and cannot be restored. No comparison of two versions.
 */

import { RotateCcw } from 'lucide-react';
import { useId, useState } from 'react';
import { useUserMap } from '@/components/fields/itemData';
import { Button } from '@/components/ui/Button';
import { Chip } from '@/components/ui/Chip';
import { cx } from '@/components/ui/cx';
import { Dialog, DialogClose } from '@/components/ui/Dialog';
import { ErrorState } from '@/components/ui/ErrorState';
import { Skeleton, SkeletonGroup } from '@/components/ui/Skeleton';
import { toast } from '@/components/ui/toast';
import { formatMoment } from '@/features/item-detail/activity/when';
import { useSettle } from '@/hooks/mutation';
import { useRestoreSkillVersion, useSkillVersion, useSkillVersions } from '@/hooks/skills';
import { notifyError } from '@/lib/errors';
import { t } from '@/lib/i18n';
import { useSharedProps } from '@/lib/page';
import type { Skill, SkillVersion } from '@/types';
import { SkillText } from './SkillText';

function TextSkeleton({ label }: { label: string }) {
  return (
    <SkeletonGroup label={label} className="flex flex-col gap-2">
      <Skeleton className="h-4 w-full" />
      <Skeleton className="h-4 w-11/12" />
      <Skeleton className="h-4 w-3/4" />
    </SkeletonGroup>
  );
}

/** The text of the chosen version, read on its own. */
function VersionText({ skill, version }: { skill: Skill; version: SkillVersion }) {
  const text = useSkillVersion(skill.id, version.id);
  if (text.isError && !text.data) {
    return <ErrorState title={t('settings.skills.versions_dialog.text_failed')} description={text.error.message || t('errors.no_answer')} onRetry={() => void text.refetch()} retrying={text.isFetching} />;
  }
  if (!text.data) return <TextSkeleton label={t('settings.skills.versions_dialog.text_loading')} />;
  return <SkillText description={text.data.description!} body={text.data.body!} />;
}

export function VersionsDialog({ skill, open, onOpenChange }: { skill: Skill; open: boolean; onOpenChange: (open: boolean) => void }) {
  const versions = useSkillVersions(skill.id);
  const restore = useRestoreSkillVersion();
  const settle = useSettle();
  const users = useUserMap();
  const timeZone = useSharedProps().organization.timezone;
  const name = useId();
  const list = versions.data?.items ?? [];
  const [chosenId, setChosenId] = useState<string | null>(null);
  const chosen = list.find((version) => version.id === chosenId) ?? list[0];
  const current = list[0];
  const person = (id: string) => users.get(id)?.name ?? t('wiki.home.unknown_person');

  function restoreChosen(version: SkillVersion) {
    settle(restore.mutateAsync({ skillId: skill.id, versionId: version.id }), {
      onSuccess: () => {
        toast({ title: t('settings.skills.versions_dialog.restored', { number: version.version, name: skill.name }), tone: 'success' });
        onOpenChange(false);
      },
      onError: (error) => notifyError(t('settings.skills.versions_dialog.restore_failed', { number: version.version }), error, () => restoreChosen(version)),
    });
  }

  const label = (version: SkillVersion) => {
    const parts = { number: version.version, author: person(version.author_id), time: formatMoment(version.created_at, timeZone) };
    return version === current ? t('settings.skills.versions_dialog.option_current', parts) : t('settings.skills.versions_dialog.option', parts);
  };

  let body;
  if (versions.isError && !versions.data) {
    body = <ErrorState title={t('settings.skills.versions_dialog.failed')} description={versions.error.message || t('errors.no_answer')} onRetry={() => void versions.refetch()} retrying={versions.isFetching} />;
  } else if (!chosen) {
    body = <TextSkeleton label={t('settings.skills.versions_dialog.loading')} />;
  } else {
    body = (
      <div className="grid gap-4 md:grid-cols-[14rem_minmax(0,1fr)]">
        <div role="radiogroup" aria-label={t('settings.skills.versions_dialog.choose')} className="flex max-h-60 flex-col gap-1 overflow-y-auto overscroll-contain md:max-h-[min(26rem,55dvh)]">
          {list.map((version) => (
            <label
              key={version.id}
              className={cx(
                'flex min-h-11 cursor-pointer items-start gap-2.5 rounded-ctl px-3 py-2 transition-colors duration-120 hover:bg-hover',
                'has-[:checked]:bg-raised has-[:checked]:shadow-elev-1 has-[:checked]:ring-1 has-[:checked]:ring-line-input has-[:checked]:ring-inset',
              )}
            >
              <input
                type="radio"
                name={name}
                value={version.id}
                checked={chosen.id === version.id}
                onChange={() => setChosenId(version.id)}
                aria-label={label(version)}
                className="mt-0.5 size-4 shrink-0 accent-[var(--accent)]"
              />
              <span className="flex min-w-0 flex-col">
                <span className="flex items-center gap-2 text-ui font-semibold text-ink">
                  {t('settings.skills.version', { number: version.version })}
                  {version === current && <Chip className="h-5">{t('settings.skills.versions_dialog.current')}</Chip>}
                </span>
                <span className="truncate text-sm text-muted">{person(version.author_id)}</span>
                {version.approved_by && <span className="truncate text-sm text-muted">{t('settings.skills.versions_dialog.approved_by', { name: person(version.approved_by) })}</span>}
                <span className="text-sm text-muted tabular-nums">{formatMoment(version.created_at, timeZone)}</span>
              </span>
            </label>
          ))}
        </div>
        <section aria-label={t('settings.skills.versions_dialog.preview')} className="min-w-0 rounded-card border border-line bg-surface px-4 py-3 shadow-elev-1">
          <VersionText key={chosen.id} skill={skill} version={chosen} />
        </section>
      </div>
    );
  }

  return (
    <Dialog
      open={open}
      onOpenChange={onOpenChange}
      size="lg"
      title={t('settings.skills.versions_dialog.title', { name: skill.name })}
      description={t('settings.skills.versions_dialog.description')}
      footer={
        <>
          <DialogClose render={<Button variant="ghost">{t('common.close')}</Button>} />
          {chosen && (
            <Button variant="primary" icon={RotateCcw} pending={restore.isPending} disabledReason={chosen === current ? t('settings.skills.versions_dialog.is_current') : null} onClick={() => restore.isPending || restoreChosen(chosen)}>
              {t('settings.skills.versions_dialog.restore')}
            </Button>
          )}
        </>
      }
    >
      {body}
    </Dialog>
  );
}
