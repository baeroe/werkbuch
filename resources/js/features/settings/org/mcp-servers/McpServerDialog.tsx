/*
 * Creating and changing an MCP server (spec MCP-Server 4): name, short name, kind (fixed once created), then the address
 * and headers of an HTTP server or the command, arguments (one per line, no shell) and environment variables of a local
 * one, and whether it is on. The form never shows a stored value of a header or variable: their rows come back with the
 * name and an empty value, and an empty value keeps the stored one. A missing field is said before anything is sent; a
 * refusal of the server stands at its field (a row's at its row), one without a field on top, and a server that did not
 * answer is a toast with "Erneut versuchen".
 */

import { Plus, ShieldAlert, X } from 'lucide-react';
import { useEffect, useRef, useState, type RefObject } from 'react';
import type { McpServerInput, McpServerValue } from '@/api/mcpServers';
import { Banner } from '@/components/ui/Banner';
import { Button } from '@/components/ui/Button';
import { FormDialog } from '@/components/ui/FormDialog';
import { IconButton } from '@/components/ui/IconButton';
import { Input } from '@/components/ui/Input';
import { SegmentedControl } from '@/components/ui/SegmentedControl';
import { labelClass } from '@/components/ui/styles';
import { Switch } from '@/components/ui/Switch';
import { Textarea } from '@/components/ui/Textarea';
import { toast } from '@/components/ui/toast';
import { useSaveMcpServer } from '@/hooks/mcpServers';
import { useSettle } from '@/hooks/mutation';
import { isTransient, notifyError } from '@/lib/errors';
import { t } from '@/lib/i18n';
import type { McpServer, McpServerKind } from '@/types';
import { fieldMessage, noticeOf } from '../../frame/form';

/** At most this many headers or variables (`McpServerInput::MAX_VALUES`). */
const MAX_VALUES = 10;

/** A row of the headers or variables; `stored`: the server has a value under this name, an empty value keeps it. */
type Row = { key: number; name: string; value: string; stored: boolean };

type McpServerDialogProps = {
  open: boolean;
  onOpenChange: (open: boolean) => void;
  /** The server to change; null creates one. */
  server: McpServer | null;
  /** Where the focus goes when the form closes. */
  finalFocus?: RefObject<HTMLElement | null>;
};

export function McpServerDialog({ open, onOpenChange, server, finalFocus }: McpServerDialogProps) {
  const settle = useSettle();
  const save = useSaveMcpServer();
  const nextKey = useRef(0);
  const rowOf = (name: string, stored: boolean): Row => ({ key: nextKey.current++, name, value: '', stored });

  const [name, setName] = useState(server?.name ?? '');
  const [slug, setSlug] = useState(server?.slug ?? '');
  const [kind, setKind] = useState<McpServerKind>(server?.kind ?? 'http');
  const [url, setUrl] = useState(server?.url ?? '');
  const [command, setCommand] = useState(server?.command ?? '');
  const [args, setArgs] = useState((server?.args ?? []).join('\n'));
  const [rows, setRows] = useState<Row[]>(() => (server?.value_names ?? []).map((entry) => rowOf(entry, true)));
  const [active, setActive] = useState(server?.active ?? true);
  const [attempted, setAttempted] = useState(false);
  // the rows as they were sent: the server names a row by its place in that list (`headers.2.value`)
  const [sent, setSent] = useState<number[]>([]);
  // "Try again" of a toast sends the form as it is by then, not as it was when the toast came up
  const latest = useRef<() => void>(() => {});

  const http = kind === 'http';
  const field = http ? 'headers' : 'env';
  const target = http ? url : command;
  const refusal = save.error && !isTransient(save.error) ? save.error : null;
  const rowPaths = sent.flatMap((_, index) => [`${field}.${index}.name`, `${field}.${index}.value`]);
  const placed = ['name', 'slug', 'url', 'command', 'args', 'headers', 'env', ...rowPaths];

  const nameError = attempted && name.trim() === '' ? t('settings.mcp_servers.dialog.name_required') : fieldMessage(refusal, 'name');
  const slugError = attempted && slug.trim() === '' ? t('settings.mcp_servers.dialog.slug_required') : fieldMessage(refusal, 'slug');
  const targetError = attempted && target.trim() === '' ? t(http ? 'settings.mcp_servers.dialog.url_required' : 'settings.mcp_servers.dialog.command_required') : fieldMessage(refusal, http ? 'url' : 'command');
  const rowError = (row: Row, part: 'name' | 'value') => (sent.includes(row.key) ? fieldMessage(refusal, `${field}.${sent.indexOf(row.key)}.${part}`) : undefined);

  const change = (key: number, patch: Partial<Row>) => setRows((current) => current.map((row) => (row.key === key ? { ...row, ...patch } : row)));

  function submit() {
    setAttempted(true);
    const missing = name.trim() === '' ? 'mcp-name' : slug.trim() === '' ? 'mcp-slug' : target.trim() === '' ? 'mcp-target' : null;
    if (missing) {
      document.getElementById(missing)?.focus();
      return;
    }
    // a row without name and value is an empty line of the form, not an entry
    const filled = rows.filter((row) => row.name.trim() !== '' || row.value !== '');
    const values: McpServerValue[] = filled.map((row) => ({ name: row.name.trim(), value: row.value === '' ? null : row.value }));
    setSent(filled.map((row) => row.key));
    const input: McpServerInput = {
      name,
      slug,
      kind,
      active,
      url: http ? url : null,
      headers: http ? values : null,
      command: http ? null : command,
      args: http ? null : args.split('\n').filter((line) => line.trim() !== ''),
      env: http ? null : values,
    };
    settle(save.mutateAsync(server ? { id: server.id, ...input } : input), {
      onSuccess: (saved) => {
        // the answer holds the address; it leaves the cache with the dialog (gcTime 0)
        save.reset();
        onOpenChange(false);
        toast({ title: t('settings.mcp_servers.dialog.saved', { name: saved.name }), tone: 'success' });
      },
      onError: (error) => {
        if (isTransient(error)) notifyError(t('settings.mcp_servers.dialog.not_saved'), error, () => latest.current());
      },
    });
  }

  useEffect(() => {
    latest.current = submit;
  });

  const valuesLabel = t(http ? 'settings.mcp_servers.headers' : 'settings.mcp_servers.env');
  const valuesError = fieldMessage(refusal, field);

  return (
    <FormDialog
      open={open}
      onOpenChange={onOpenChange}
      size="lg"
      title={server ? t('settings.mcp_servers.dialog.edit_title', { name: server.name }) : t('settings.mcp_servers.dialog.new_title')}
      description={t('settings.mcp_servers.dialog.description')}
      submitLabel={server ? t('settings.frame.save') : t('settings.mcp_servers.dialog.submit_create')}
      pending={save.isPending}
      notice={noticeOf(refusal, placed)}
      finalFocus={finalFocus}
      onSubmit={submit}
    >
      <Banner icon={ShieldAlert} title={t('settings.mcp_servers.dialog.readable.title')}>
        <p>{t('settings.mcp_servers.dialog.readable.body')}</p>
        {!http && <p className="mt-1">{t('settings.mcp_servers.dialog.local_note')}</p>}
      </Banner>
      <div className="grid gap-4 sm:grid-cols-2">
        <Input id="mcp-name" name="name" label={t('settings.mcp_servers.dialog.name')} autoComplete="off" value={name} error={nameError} onChange={(event) => setName(event.target.value)} />
        <Input
          id="mcp-slug"
          name="slug"
          label={t('settings.mcp_servers.slug')}
          hint={t('settings.mcp_servers.dialog.slug_hint', { prefix: `mcp__${slug.trim() || 'analytics'}__…` })}
          autoComplete="off"
          autoCapitalize="none"
          spellCheck={false}
          translate="no"
          value={slug}
          error={slugError}
          onChange={(event) => setSlug(event.target.value)}
        />
      </div>
      <div className="flex flex-col gap-1.5">
        <span className={labelClass} aria-hidden="true">
          {t('settings.mcp_servers.dialog.kind')}
        </span>
        <SegmentedControl
          label={t('settings.mcp_servers.dialog.kind')}
          value={kind}
          onValueChange={setKind}
          options={(['http', 'local'] as const).map((value) => ({ value, label: t(`settings.mcp_servers.kind.${value}`), disabled: server !== null && value !== server.kind }))}
          className="self-start"
        />
        <p className="text-sm text-muted">{t(server ? 'settings.mcp_servers.dialog.kind_fixed' : 'settings.mcp_servers.dialog.kind_hint')}</p>
      </div>
      {http ? (
        <Input
          id="mcp-target"
          name="url"
          label={t('settings.mcp_servers.dialog.url')}
          hint={t('settings.mcp_servers.dialog.url_hint')}
          inputMode="url"
          autoComplete="off"
          autoCapitalize="none"
          spellCheck={false}
          translate="no"
          placeholder="https://mcp.example.com/mcp"
          value={url}
          error={targetError}
          onChange={(event) => setUrl(event.target.value)}
        />
      ) : (
        <div className="grid gap-4 sm:grid-cols-2">
          <Input
            id="mcp-target"
            name="command"
            label={t('settings.mcp_servers.command')}
            hint={t('settings.mcp_servers.dialog.command_hint')}
            autoComplete="off"
            autoCapitalize="none"
            spellCheck={false}
            translate="no"
            placeholder="npx"
            value={command}
            error={targetError}
            onChange={(event) => setCommand(event.target.value)}
          />
          <Textarea
            id="mcp-args"
            name="args"
            label={t('settings.mcp_servers.dialog.args')}
            hint={t('settings.mcp_servers.dialog.args_hint')}
            autoComplete="off"
            autoCapitalize="none"
            spellCheck={false}
            translate="no"
            placeholder={'-y\n@example/mcp-server@1.2.3'}
            value={args}
            error={fieldMessage(refusal, 'args')}
            onChange={(event) => setArgs(event.target.value)}
          />
        </div>
      )}
      <fieldset className="flex min-w-0 flex-col gap-2" aria-describedby="mcp-values-hint">
        <legend className={labelClass}>{valuesLabel}</legend>
        <p id="mcp-values-hint" className="text-sm text-muted">
          {t(http ? 'settings.mcp_servers.dialog.headers_hint' : 'settings.mcp_servers.dialog.env_hint')}
        </p>
        {rows.map((row, index) => {
          const position = { n: index + 1 };
          return (
            <div key={row.key} className="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] items-start gap-2">
              <Input
                aria-label={t('settings.mcp_servers.dialog.value_name', position)}
                autoComplete="off"
                autoCapitalize="none"
                spellCheck={false}
                translate="no"
                placeholder={http ? 'Authorization' : 'API_KEY'}
                value={row.name}
                error={rowError(row, 'name')}
                onChange={(event) => change(row.key, { name: event.target.value })}
              />
              <Input
                type="password"
                aria-label={t('settings.mcp_servers.dialog.value', position)}
                autoComplete="new-password"
                placeholder={row.stored ? t('settings.mcp_servers.dialog.value_kept') : ''}
                value={row.value}
                error={rowError(row, 'value')}
                onChange={(event) => change(row.key, { value: event.target.value })}
              />
              <IconButton
                icon={X}
                label={t('settings.mcp_servers.dialog.remove_value', position)}
                className="mt-1"
                onClick={() => setRows((current) => current.filter((entry) => entry.key !== row.key))}
              />
            </div>
          );
        })}
        {valuesError && <p className="text-sm font-medium text-danger">{valuesError}</p>}
        <Button
          variant="secondary"
          icon={Plus}
          className="self-start"
          disabledReason={rows.length >= MAX_VALUES ? t('settings.mcp_servers.dialog.values_full', { max: MAX_VALUES }) : null}
          onClick={() => setRows((current) => [...current, rowOf('', false)])}
        >
          {t(http ? 'settings.mcp_servers.dialog.add_header' : 'settings.mcp_servers.dialog.add_env')}
        </Button>
      </fieldset>
      <Switch label={t('settings.mcp_servers.dialog.active')} checked={active} onCheckedChange={setActive} />
    </FormDialog>
  );
}
