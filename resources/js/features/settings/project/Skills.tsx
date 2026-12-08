/*
 * Project → Agenten → Skills (WEBU-169, spec Skills 6): one switch per active skill of the organisation (and per inactive
 * one the project still has on), with its name and description; never the text. A switch applies at once, apart from
 * the form above it, for every run of every agent in the project. Org admins and the admins of the project switch.
 * Without a skill: a line, with the way to the catalog for org admins.
 */

import { Link } from '@inertiajs/react';
import { Switch } from '@/components/ui/Switch';
import { toast } from '@/components/ui/toast';
import { useSettle } from '@/hooks/mutation';
import { useProjectSkills, useSetProjectSkills } from '@/hooks/skills';
import { notifyError } from '@/lib/errors';
import { t } from '@/lib/i18n';
import { paths } from '@/lib/links';
import { usePermissions } from '@/lib/permissions';
import type { ProjectSkill } from '@/types';
import { Loaded, RowsSkeleton, SettingsCard } from '../frame/parts';

const linkClass = 'font-medium text-accent-text underline-offset-2 hover:underline';

export function Skills({ projectId }: { projectId: string }) {
  const skills = useProjectSkills(projectId);
  const save = useSetProjectSkills();
  const settle = useSettle();
  const orgAdmin = usePermissions().can('org.manage');

  function toggle(list: ProjectSkill[], skill: ProjectSkill, on: boolean) {
    const ids = list.filter((entry) => entry.enabled && entry.id !== skill.id).map((entry) => entry.id);
    settle(save.mutateAsync({ projectId, ids: on ? [...ids, skill.id] : ids }), {
      onSuccess: () => toast({ title: t(on ? 'settings.project.agents.skills.switched_on' : 'settings.project.agents.skills.switched_off', { name: skill.name }), tone: 'success' }),
      onError: (error) => notifyError(t('settings.project.agents.skills.not_saved'), error, () => toggle(list, skill, on)),
    });
  }

  return (
    <SettingsCard title={t('settings.project.agents.skills.title')} description={t('settings.project.agents.skills.description')}>
      <Loaded queries={[skills]} failure={t('settings.project.agents.skills.load_failed')} skeleton={<RowsSkeleton rows={2} label={t('settings.project.agents.skills.loading')} />}>
        {() => {
          const list = skills.data!;
          // while a change is on its way the switches show it and take no other (a disabled switch would lose the focus)
          const pending = save.isPending ? new Set(save.variables.ids) : null;
          if (list.length === 0) {
            return (
              <p className="max-w-[65ch] text-sm text-pretty text-muted">
                {`${t('settings.project.agents.skills.empty')} `}
                {orgAdmin && (
                  <Link href={paths.settings('skills')} className={linkClass}>
                    {t('settings.project.agents.skills.empty_link')}
                  </Link>
                )}
              </p>
            );
          }
          return (
            <ul className="flex flex-col divide-y divide-line">
              {list.map((skill) => {
                const id = `project-skill-${skill.id}`;
                return (
                  <li key={skill.id} className="flex items-start justify-between gap-4 py-3 first:pt-0 last:pb-0">
                    <div id={id} className="min-w-0">
                      <p className="font-mono text-ui font-semibold break-all text-ink" translate="no">
                        {skill.name}
                      </p>
                      <p className="mt-0.5 max-w-[65ch] text-sm text-pretty text-muted">{skill.description}</p>
                      {!skill.active && <p className="mt-1 text-sm font-medium text-ink">{t('settings.project.agents.skills.inactive')}</p>}
                    </div>
                    <Switch
                      label={<span className="sr-only">{skill.name}</span>}
                      className="min-w-11 justify-center md:min-w-0"
                      aria-describedby={id}
                      checked={pending ? pending.has(skill.id) : skill.enabled}
                      onCheckedChange={(on) => pending || toggle(list, skill, on)}
                    />
                  </li>
                );
              })}
            </ul>
          );
        }}
      </Loaded>
    </SettingsCard>
  );
}
