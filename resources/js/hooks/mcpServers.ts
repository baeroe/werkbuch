import { useQuery } from '@tanstack/react-query';
import { deleteMcpServer, listMcpServers, listProjectMcpServers, saveMcpServer, setProjectMcpServers } from '@/api/mcpServers';
import { qk } from './keys';
import { useApiMutation } from './mutation';

/** Every MCP server of the organisation (all pages). */
export function useMcpServers() {
  return useQuery({ queryKey: qk.mcpServers.list({ pages: 'all' }), queryFn: listMcpServers });
}

/** Variable: a `McpServerInput` (no `id` creates). The answer holds the address, so it leaves the cache with its dialog. */
export function useSaveMcpServer() {
  return useApiMutation(saveMcpServer, [qk.mcpServers.all], { gcTime: 0 });
}

/** Variable: the server id. */
export function useDeleteMcpServer() {
  return useApiMutation(deleteMcpServer, [qk.mcpServers.all]);
}

/** The MCP servers of a project; under `qk.mcpServers`, so a change in the catalog reloads them as well. */
export function useProjectMcpServers(projectId: string) {
  return useQuery({ queryKey: qk.mcpServers.list({ project: projectId }), queryFn: () => listProjectMcpServers(projectId) });
}

/** Variables: `{ projectId, ids }`; the switched-on servers as a whole. */
export function useSetProjectMcpServers() {
  return useApiMutation(setProjectMcpServers, [qk.mcpServers.all]);
}
