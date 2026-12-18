/*
 * The projects of a bot, kept at the bot (WEBU-273): all projects, also the ones created or restored later, or exactly the
 * projects ticked here (none ticked is none), with the role the bot gets there. Archived projects are not listed: saving
 * leaves them as they are.
 */

import { useState } from 'react';
import { Checkbox } from '@/components/ui/Checkbox';
import { FormDialog } from '@/components/ui/FormDialog';
import { Select } from '@/components/ui/Select';
import { Switch } from '@/components/ui/Switch';
import { toast } from '@/components/ui/toast';
import { useSettle } from '@/hooks/mutation';
import { useProjects } from '@/hooks/projects';
import { useBotProjects, useSaveBotProjects } from '@/hooks/users';
import { noticeOf } from '@/lib/errors';
import { intlLocale, t } from '@/lib/i18n';
import type { BotProjects, Project, ProjectRole, User } from '@/types';
import { Loaded } from '../../frame/parts';

const ROLES: ProjectRole[] = ['admin', 'member', 'viewer'];

type Props = { open: boolean; onOpenChange: (open: boolean) => void; bot: User };

export function BotProjectsDialog({ open, onOpenChange, bot }: Props) {
  const current = useBotProjects(open ? bot.id : null);
  const projects = useProjects({}, { enabled: open });
  return (
    <Loaded queries={[current, projects]} failure={t('settings.bots.projects.load_failed')} skeleton={null}>
      {() => <Form open={open} onOpenChange={onOpenChange} bot={bot} current={current.data!} projects={projects.data!.items} />}
    </Loaded>
  );
}

function Form({ open, onOpenChange, bot, current, projects }: Props & { current: BotProjects; projects: Project[] }) {
  const settle = useSettle();
  const save = useSaveBotProjects();
  const [all, setAll] = useState(current.all);
  const [role, setRole] = useState<ProjectRole>(current.role);
  const [chosen, setChosen] = useState(() => new Set(current.project_ids));
  const collator = new Intl.Collator(intlLocale());
  const sorted = projects.filter((project) => project.archived_at === null).sort((a, b) => collator.compare(a.name, b.name));

  function toggle(id: string, on: boolean) {
    const next = new Set(chosen);
    if (on) next.add(id);
    else next.delete(id);
    setChosen(next);
  }

  function submit() {
    const input = { all, role, project_ids: all ? [] : sorted.filter((project) => chosen.has(project.id)).map((project) => project.id) };
    settle(save.mutateAsync({ botId: bot.id, input }), {
      onSuccess: () => {
        toast({ title: t('settings.bots.projects.saved', { name: bot.name }), tone: 'success' });
        onOpenChange(false);
      },
    });
  }

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      title={t('settings.bots.projects.title', { name: bot.name })}
      description={t('settings.bots.projects.description')}
      submitLabel={t('settings.frame.save')}
      pending={save.isPending}
      notice={noticeOf(save.error, ['all', 'role', 'project_ids'])}
      onSubmit={submit}
    >
      <div className="flex flex-col gap-1">
        <Switch label={t('settings.bots.projects.all')} aria-describedby="bot-projects-all-hint" checked={all} onCheckedChange={setAll} />
        <p id="bot-projects-all-hint" className="pl-12 text-sm text-pretty text-muted">
          {t('settings.bots.projects.all_hint')}
        </p>
      </div>
      {!all && (
        <fieldset className="flex flex-col gap-2">
          <legend className="mb-1 text-ui font-medium text-ink">{t('settings.bots.projects.choose')}</legend>
          {sorted.length === 0 && <p className="text-sm text-muted">{t('settings.bots.projects.none')}</p>}
          {sorted.map((project) => (
            <Checkbox key={project.id} label={`${project.identifier} ${project.name}`} checked={chosen.has(project.id)} onCheckedChange={(on) => toggle(project.id, on)} />
          ))}
        </fieldset>
      )}
      <Select
        label={t('settings.bots.projects.role')}
        hint={t('settings.bots.projects.role_hint')}
        value={role}
        options={ROLES.map((value) => ({ value, label: t(`roles.project.${value}`) }))}
        onValueChange={(value) => value && setRole(value as ProjectRole)}
      />
    </FormDialog>
  );
}
