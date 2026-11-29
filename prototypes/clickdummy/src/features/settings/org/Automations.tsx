/*
 * Organisation → Automatisierungen (spec 4.13, WEBU-73/76: one switch each for every project, no longer per project):
 * five switches with their days. A switch applies at once; the days of Auto-Archive and Auto-Close apply when the field
 * is left or on Enter. Automations act as the default bot, keep to the allowed transitions and appear in the history with
 * their reason. Auto-Close moves into the first Canceled status of each project's workflow and leaves a project without
 * one alone. Members read.
 */

import { useId, useRef, useState, type KeyboardEvent } from 'react';
import { Input } from '@/components/ui/Input';
import { Switch } from '@/components/ui/Switch';
import { toast } from '@/components/ui/toast';
import { useAutomations, useSaveAutomation } from '@/hooks/automations';
import { notifyError } from '@/lib/errors';
import type { Automation, AutomationKey } from '@/types';
import { fieldErrors } from '../project/form';
import { RuledList, RuledRow, SettingsCard, SettingsError, SettingsSkeleton } from '../project/SettingsParts';
import { ReadOnlyNotice } from './access';
import { parseDays } from './automationRules';
import { SectionHeader } from './parts';
import type { SectionProps } from './sections';

interface Definition {
  key: AutomationKey;
  title: string;
  description: string;
}

const DEFINITIONS: Definition[] = [
  {
    key: 'auto_archive',
    title: 'Auto-Archiv',
    description: 'Archiviert Items, die seit der eingestellten Zeit geschlossen sind. Läuft jede Nacht, ohne jemanden zu benachrichtigen.',
  },
  {
    key: 'auto_close',
    title: 'Auto-Close',
    description:
      'Setzt Items in Backlog oder Todo, die lange nicht geändert wurden, in den ersten Canceled-Status des Workflows ihres Projekts und schreibt einen Kommentar dazu. Ein Projekt ohne Canceled-Status und Items, deren Übergang nicht erlaubt ist, übergeht Auto-Close. Läuft jede Nacht, ohne jemanden zu benachrichtigen.',
  },
  {
    key: 'close_parent',
    title: 'Eltern schließen',
    description:
      'Sind alle Kinder eines Items geschlossen und mindestens eines davon Completed, geht das Eltern-Item in den ersten Completed-Status, zu dem der Übergang erlaubt ist. Wirkt nach oben weiter.',
  },
  {
    key: 'assign_on_start',
    title: 'Assignee beim Start',
    description: 'Startet eine Person ein Item ohne Assignee, wird sie Assignee. Bots lösen das nicht aus.',
  },
  {
    key: 'link_references',
    title: 'Erwähnte Items verknüpfen',
    description: 'Nennt ein Text eines Items (Beschreibung, Kommentar) ein anderes Item per #, entsteht eine Relation „verwandt mit“. Standardmäßig an.',
  },
];

const DEFAULT_DAYS: Partial<Record<AutomationKey, number>> = { auto_archive: 30, auto_close: 90 };
const DAYS_TEXT = 'Die Tage sind eine ganze Zahl von 1 bis 3650.';

export default function Automations({ readOnlyReason }: SectionProps) {
  return (
    <>
      <SectionHeader title="Automatisierungen" description="Gelten für jedes Projekt der Organisation." />
      {readOnlyReason && <ReadOnlyNotice reason={readOnlyReason} />}
      <AutomationList canManage={readOnlyReason === null} />
    </>
  );
}

function AutomationList({ canManage }: { canManage: boolean }) {
  const automations = useAutomations();

  if (automations.isPending) return <SettingsSkeleton rows={5} label="Automatisierungen werden geladen …" />;
  if (automations.isError) {
    return <SettingsError title="Die Automatisierungen konnten nicht geladen werden" error={automations.error} retrying={automations.isFetching} onRetry={() => void automations.refetch()} />;
  }

  return (
    <SettingsCard
      flush
      title="Automatisierungen"
      description="Sie handeln als der Standard-Bot, halten sich an die erlaubten Übergänge und stehen in der History mit ihrem Grund, etwa „Automatisierung: Auto-Archiv“."
    >
      <RuledList label="Automatisierungen">
        {DEFINITIONS.map((definition) => {
          const stored = automations.data.items.find((entry) => entry.key === definition.key);
          return (
            <AutomationRow
              key={definition.key}
              definition={definition}
              canManage={canManage}
              automation={stored ?? { id: '', key: definition.key, enabled: definition.key === 'link_references', settings: {} }}
            />
          );
        })}
      </RuledList>
    </SettingsCard>
  );
}

type RowProps = {
  definition: Definition;
  canManage: boolean;
  automation: Automation;
};

function AutomationRow({ definition, canManage, automation }: RowProps) {
  const descriptionId = useId();
  const save = useSaveAutomation();
  const { key, title } = definition;
  const settings = automation.settings;

  // what the switch shows while the call runs: the new state at once
  const enabled = (save.isPending && save.variables ? save.variables.enabled : automation.enabled);

  const [typedDays, setTypedDays] = useState<string | null>(null);
  const [problems, setProblems] = useState<{ days?: string }>({});
  // The days on their way to the server. Enter commits, and the blur that follows it (Tab, a click away) commits the same
  // text again while the first save has not come back: that second one is the same commit, not a second save and toast.
  const committing = useRef<number | null>(null);
  const savedDays = settings.days ?? DEFAULT_DAYS[key];
  const shownDays = typedDays ?? String(savedDays ?? '');

  /** Saves the automation with a change; true when the server took it. */
  async function persist(change: { enabled?: boolean; days?: number }, done: string): Promise<boolean> {
    const next: Automation = {
      ...automation,
      enabled: change.enabled ?? automation.enabled,
      settings: {
        ...settings,
        ...(savedDays !== undefined || change.days !== undefined ? { days: change.days ?? savedDays } : {}),
      },
    };
    try {
      await save.mutateAsync(next);
      setProblems({});
      toast({ title: done, tone: 'success' });
      return true;
    } catch (error) {
      const fields = fieldErrors(error);
      if (fields['settings.days']) setProblems({ days: fields['settings.days'] });
      else notifyError(`${title} nicht gespeichert`, error, () => void persist(change, done));
      return false;
    }
  }

  async function commitDays() {
    if (typedDays === null) return;
    const days = parseDays(typedDays);
    if (days === null) {
      setProblems({ days: DAYS_TEXT });
      return;
    }
    if (days === savedDays) {
      setTypedDays(null);
      setProblems({});
      return;
    }
    if (committing.current === days) return;
    committing.current = days;
    try {
      // what was typed meanwhile stays: only the text that was just saved gives way to the saved value
      if (await persist({ days }, `${title} gespeichert`)) setTypedDays((current) => (current !== null && parseDays(current) === days ? null : current));
    } finally {
      // not when other days were committed meanwhile: that one is still on its way
      if (committing.current === days) committing.current = null;
    }
  }

  function onDaysKeyDown(event: KeyboardEvent<HTMLInputElement>) {
    if (event.key !== 'Enter') return;
    event.preventDefault();
    void commitDays();
  }

  return (
    <RuledRow className="flex flex-col gap-3">
      <div className="flex items-start gap-4">
        <div className="min-w-0 flex-1">
          <h3 className="text-md font-semibold text-ink">{title}</h3>
          <p id={descriptionId} className="mt-0.5 max-w-[65ch] text-ui text-pretty text-muted">
            {definition.description}
          </p>
        </div>
        <Switch
          label={<span className="sr-only">{title}</span>}
          // a hit area of 44 px on the phone, in width as well
          className="min-w-11 justify-center md:min-w-0"
          aria-describedby={descriptionId}
          checked={enabled}
          disabled={!canManage}
          onCheckedChange={(on) => void persist({ enabled: on }, `${title} ${on ? 'eingeschaltet' : 'ausgeschaltet'}`)}
        />
      </div>
      {enabled && (key === 'auto_archive' || key === 'auto_close') && (
        <div className="grid items-start gap-4 md:max-w-sm">
          <Input
            label={key === 'auto_archive' ? 'Tage nach dem Schließen' : 'Tage ohne Änderung'}
            hint={key === 'auto_archive' ? 'So lange bleibt ein Item geschlossen, bevor es archiviert wird.' : 'So lange darf ein Item in Backlog oder Todo ruhen.'}
            name="days"
            inputMode="numeric"
            autoComplete="off"
            spellCheck={false}
            value={shownDays}
            readOnly={!canManage}
            className={canManage ? undefined : 'bg-sunken! shadow-none!'}
            error={problems.days}
            onChange={(event) => {
              setTypedDays(event.target.value);
              setProblems((current) => ({ ...current, days: undefined }));
            }}
            onBlur={() => void commitDays()}
            onKeyDown={onDaysKeyDown}
          />
        </div>
      )}
    </RuledRow>
  );
}
