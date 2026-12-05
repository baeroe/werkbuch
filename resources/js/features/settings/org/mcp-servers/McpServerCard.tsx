/*
 * One MCP server in the list (spec MCP-Server 4): its name, whether it is on, its kind, the name the agent knows it by,
 * the host or the command, the names of its headers or variables (never a value) and the day it was made, with the
 * way to the form and to removing it.
 */

import { CircleCheck, CirclePause, Pencil, Trash2 } from 'lucide-react';
import { Button } from '@/components/ui/Button';
import { Chip } from '@/components/ui/Chip';
import { t } from '@/lib/i18n';
import type { McpServer } from '@/types';
import { formatDateTime, useOrgZone } from '../../frame/format';
import { Badge } from '../../frame/parts';

type McpServerCardProps = {
  server: McpServer;
  onEdit: () => void;
  onDelete: () => void;
};

export function McpServerCard({ server, onEdit, onDelete }: McpServerCardProps) {
  const zone = useOrgZone();
  const titleId = `mcp-server-${server.id}`;
  const http = server.kind === 'http';
  const valuesLabel = t(http ? 'settings.mcp_servers.headers' : 'settings.mcp_servers.env');

  return (
    <article aria-labelledby={titleId} className="flex flex-col gap-3 rounded-card border border-line bg-surface p-4 shadow-elev-1">
      <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
        <div className="flex min-w-0 flex-1 basis-64 flex-wrap items-center gap-2">
          <h3 id={titleId} className="font-display text-lg font-bold tracking-title break-words text-ink">
            {server.name}
          </h3>
          {server.active ? <Badge icon={CircleCheck}>{t('settings.mcp_servers.state.active')}</Badge> : <Badge icon={CirclePause}>{t('settings.mcp_servers.state.off')}</Badge>}
          <Badge>{t(http ? 'settings.mcp_servers.kind.http' : 'settings.mcp_servers.kind.local')}</Badge>
        </div>
        <div className="flex flex-wrap items-center gap-2">
          <Button variant="ghost" icon={Pencil} aria-label={t('settings.mcp_servers.edit_named', { name: server.name })} onClick={onEdit}>
            {t('settings.mcp_servers.edit')}
          </Button>
          <Button variant="ghost" icon={Trash2} aria-label={t('settings.mcp_servers.delete_named', { name: server.name })} onClick={onDelete}>
            {t('settings.mcp_servers.delete')}
          </Button>
        </div>
      </div>

      <dl className="grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-ui">
        <dt className="text-muted">{t('settings.mcp_servers.slug')}</dt>
        <dd className="font-mono break-all text-ink" translate="no">
          {server.slug}
        </dd>
        <dt className="text-muted">{t(http ? 'settings.mcp_servers.host' : 'settings.mcp_servers.command')}</dt>
        <dd className="font-mono break-all text-ink" translate="no">
          {http ? server.host : server.command}
        </dd>
        {server.value_names.length > 0 && (
          <>
            <dt className="text-muted">{valuesLabel}</dt>
            <dd className="min-w-0">
              <ul aria-label={valuesLabel} className="flex flex-wrap gap-1.5">
                {server.value_names.map((name) => (
                  <li key={name} translate="no">
                    <Chip>{name}</Chip>
                  </li>
                ))}
              </ul>
            </dd>
          </>
        )}
        <dt className="text-muted">{t('settings.mcp_servers.created_at')}</dt>
        <dd className="text-ink">{formatDateTime(server.created_at, zone)}</dd>
      </dl>
    </article>
  );
}
