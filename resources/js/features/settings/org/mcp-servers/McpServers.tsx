/*
 * Settings → MCP-Server (spec MCP-Server 4, org admins): the servers the agents of a project may use, one card each,
 * "MCP-Server anlegen" above them and in the empty state. Removing takes the card away at once with five seconds to
 * undo (⌘Z). Members are told "Nur für Admins" by the frame and load nothing.
 */

import { Plug, Plus } from 'lucide-react';
import { useRef } from 'react';
import { Button } from '@/components/ui/Button';
import { EmptyState } from '@/components/ui/EmptyState';
import { useDeleteMcpServer, useMcpServers } from '@/hooks/mcpServers';
import { t } from '@/lib/i18n';
import type { McpServer } from '@/types';
import { Loaded, RowsSkeleton, SectionHeader } from '../../frame/parts';
import { useDialogRound } from '../../frame/useDialogRound';
import { useRemoval } from '../../frame/useRemoval';
import type { SectionProps } from '../sections';
import { McpServerCard } from './McpServerCard';
import { McpServerDialog } from './McpServerDialog';

export default function McpServers(_props: SectionProps) {
  const servers = useMcpServers();
  const remove = useDeleteMcpServer();
  const { hidden, remove: removeWithUndo } = useRemoval();
  const dialog = useDialogRound<McpServer>();

  // the button in the header stays when the list changes; the one of the empty state goes with it
  const create = useRef<HTMLButtonElement>(null);
  const createButton = (ref?: typeof create) => (
    <Button ref={ref} variant="primary" icon={Plus} onClick={() => dialog.show()}>
      {t('settings.mcp_servers.create')}
    </Button>
  );

  return (
    <div className="flex flex-col gap-4">
      <SectionHeader title={t('settings.org.section.mcp_servers')} description={t('settings.mcp_servers.description')} actions={createButton(create)} />
      <Loaded queries={[servers]} failure={t('settings.mcp_servers.load_failed')} skeleton={<RowsSkeleton rows={3} label={t('settings.mcp_servers.loading')} />}>
        {() => {
          const shown = (servers.data?.items ?? []).filter((server) => !hidden.has(server.id));
          if (shown.length === 0) {
            return <EmptyState icon={Plug} title={t('settings.mcp_servers.empty.title')} description={t('settings.mcp_servers.empty.description')} actions={createButton()} />;
          }
          return (
            <ul className="flex flex-col gap-3">
              {shown.map((server) => (
                <li key={server.id}>
                  <McpServerCard
                    server={server}
                    onEdit={() => dialog.show(server)}
                    onDelete={() =>
                      removeWithUndo({
                        id: server.id,
                        label: t('settings.mcp_servers.deleted', { name: server.name }),
                        failureTitle: t('settings.mcp_servers.not_deleted', { name: server.name }),
                        run: () => remove.mutateAsync(server.id),
                        fallback: create.current,
                      })
                    }
                  />
                </li>
              ))}
            </ul>
          );
        }}
      </Loaded>
      <McpServerDialog key={dialog.round} open={dialog.open} onOpenChange={dialog.setOpen} server={dialog.target} finalFocus={dialog.returnFocus(create)} />
    </div>
  );
}
