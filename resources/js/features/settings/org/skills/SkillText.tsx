/*
 * A description and a text of a skill to read (a version, a proposal, the valid state): the text as the Markdown it is,
 * the way the agent reads it.
 */

import { t } from '@/lib/i18n';

export function SkillText({ description, body }: { description: string; body: string }) {
  return (
    <dl className="flex flex-col gap-2 text-ui">
      <dt className="text-sm font-medium text-muted">{t('settings.skills.dialog.description_label')}</dt>
      <dd className="text-pretty whitespace-pre-line text-ink">{description}</dd>
      <dt className="text-sm font-medium text-muted">{t('settings.skills.dialog.body')}</dt>
      <dd>
        <pre className="max-h-72 overflow-y-auto overscroll-contain rounded-ctl border border-line bg-sunken px-3 py-2 font-mono text-sm leading-relaxed break-words whitespace-pre-wrap text-ink md:max-h-[min(22rem,48dvh)]">
          {body}
        </pre>
      </dd>
    </dl>
  );
}
