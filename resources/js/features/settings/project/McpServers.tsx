/*
 * Project → Agenten → MCP-Server (spec MCP-Server 5, WEBU-136): one switch per active server of the organisation (and
 * per inactive one the project still has on), with its name, kind and host or command. A switch applies at once, apart
 * from the form above it. Only org admins switch (a project admin may be anybody who made a project); project admins
 * see the servers and the sentence who switches. Without a server: a line, with the way to the catalog for org admins.
 */

import { Link } from '@inertiajs/react';
import { Switch } from '@/components/ui/Switch';
import { toast } from '@/components/ui/toast';
import { useProjectMcpServers, useSetProjectMcpServers } from '@/hooks/mcpServers';
import { useSettle } from '@/hooks/mutation';
import { notifyError } from '@/lib/errors';
import { t } from '@/lib/i18n';
import { paths } from '@/lib/links';
import { usePermissions } from '@/lib/permissions';
import type { ProjectMcpServer } from '@/types';
import { Badge, Loaded, RowsSkeleton, SettingsCard } from '../frame/parts';

const linkClass = 'font-medium text-accent-text underline-offset-2 hover:underline';

export function McpServers({ projectId }: { projectId: string }) {
  const servers = useProjectMcpServers(projectId);
  const save = useSetProjectMcpServers();
  const settle = useSettle();
  const { can } = usePermissions();
  const orgAdmin = can('org.manage');

  function toggle(list: ProjectMcpServer[], server: ProjectMcpServer, on: boolean) {
    const ids = list.filter((entry) => entry.enabled && entry.id !== server.id).map((entry) => entry.id);
    settle(save.mutateAsync({ projectId, ids: on ? [...ids, server.id] : ids }), {
      onSuccess: () => toast({ title: t(on ? 'settings.project.agents.mcp.switched_on' : 'settings.project.agents.mcp.switched_off', { name: server.name }), tone: 'success' }),
      onError: (error) => notifyError(t('settings.project.agents.mcp.not_saved'), error, () => toggle(list, server, on)),
    });
  }

  return (
    <SettingsCard title={t('settings.project.agents.mcp.title')} description={t('settings.project.agents.mcp.description')}>
      <p className="max-w-[65ch] text-sm text-pretty text-muted">{t('settings.project.agents.mcp.who')}</p>
      <Loaded queries={[servers]} failure={t('settings.project.agents.mcp.load_failed')} skeleton={<RowsSkeleton rows={2} label={t('settings.project.agents.mcp.loading')} />}>
        {() => {
          const list = servers.data!;
          // while a change is on its way the switches show it and take no other (a disabled switch would lose the focus)
          const pending = save.isPending ? new Set(save.variables.ids) : null;
          if (list.length === 0) {
            return (
              <p className="max-w-[65ch] text-sm text-pretty text-muted">
                {`${t('settings.project.agents.mcp.empty')} `}
                {orgAdmin && (
                  <Link href={paths.settings('mcp-servers')} className={linkClass}>
                    {t('settings.project.agents.mcp.empty_link')}
                  </Link>
                )}
              </p>
            );
          }
          return (
            <ul className="flex flex-col divide-y divide-line">
              {list.map((server) => {
                const http = server.kind === 'http';
                const id = `project-mcp-${server.id}`;
                return (
                  <li key={server.id} className="flex items-start justify-between gap-4 py-3 first:pt-0 last:pb-0">
                    <div id={id} className="min-w-0">
                      <p className="flex flex-wrap items-center gap-2">
                        <span className="text-ui font-semibold break-words text-ink">{server.name}</span>
                        <Badge>{t(http ? 'settings.mcp_servers.kind.http' : 'settings.mcp_servers.kind.local')}</Badge>
                      </p>
                      <p className="mt-0.5 text-sm text-muted">
                        {`${t(http ? 'settings.mcp_servers.host' : 'settings.mcp_servers.command')}: `}
                        <span className="font-mono break-all text-ink" translate="no">
                          {http ? server.host : server.command}
                        </span>
                      </p>
                      {!server.active && <p className="mt-1 text-sm font-medium text-ink">{t('settings.project.agents.mcp.inactive')}</p>}
                    </div>
                    <Switch
                      label={<span className="sr-only">{server.name}</span>}
                      className="min-w-11 justify-center md:min-w-0"
                      aria-describedby={id}
                      checked={pending ? pending.has(server.id) : server.enabled}
                      disabled={!orgAdmin}
                      onCheckedChange={(on) => pending || toggle(list, server, on)}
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
